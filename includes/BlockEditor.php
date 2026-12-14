<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;

/** Edits WordPress parsed blocks; temporary handles never enter serialized content. */
final class BlockEditor
{
    public const MAX_BYTES = 1048576;
    private array $tree;
    private array $refs = [];
    private int $serial = 0;
    private array $original = [];
    private array $existingViolations = [];

    public function __construct(string $content)
    {
        if (strlen($content) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Page exceeds the 1 MiB editing limit.');
        }
        $this->tree = parse_blocks($content);
        $count = 0;
        $this->identify($this->tree, 0, $count);
        $this->existingViolations = $this->hierarchyViolations();
    }

    private function identify(array &$blocks, int $depth, int &$count): void
    {
        if ($depth > 32) {
            throw new InvalidArgumentException('Maximum nesting depth is 32.');
        }
        foreach ($blocks as &$block) {
            if (++$count > 2000) {
                throw new InvalidArgumentException('Maximum block count is 2000.');
            }
            $source = $block['_handle'] ?? null;
            $block['_handle'] = ++$this->serial;
            $this->original[$block['_handle']] = $source === null ? $block['attrs'] : $this->original[$source];
            $this->identify($block['innerBlocks'], $depth + 1, $count);
        }
    }

    public function apply(array $operations): array
    {
        if (!$operations || count($operations) > 100 || strlen(wp_json_encode($operations)) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Supply 1–100 operations, at most 1 MiB.');
        }
        $summary = [];
        foreach ($operations as $op) {
            $beforeScripts = $this->tree;
            $kind = $op['op'] ?? '';
            $allowed = match ($kind) {
                'insert' => ['op', 'parent', 'index', 'block', 'as'],
                'replace-node' => ['op', 'target', 'block', 'as'],
                'update' => ['op', 'target', 'patch'],
                'move', 'duplicate' => ['op', 'target', 'parent', 'index', 'as'],
                'remove' => ['op', 'target'],
                'replace' => ['op', 'blocks'],
                default => throw new InvalidArgumentException('Unknown operation.'),
            };
            if (array_diff(array_keys($op), $allowed)) {
                throw new InvalidArgumentException('Unknown operation field.');
            }
            if ($kind === 'replace') {
                $blocks = $op['blocks'] ?? null;
                if (!is_array($blocks) || !array_is_list($blocks)) {
                    throw new InvalidArgumentException('replace requires a blocks array.');
                }
                $blocks = array_map([self::class, 'normalizeScripts'], $blocks);
                foreach ($blocks as $block) {
                    self::validateNew($block);
                }
                $this->tree = $blocks;
                $count = 0;
                $this->identify($this->tree, 0, $count);
            } elseif ($kind === 'insert') {
                $block = $op['block'] ?? [];
                $block = self::normalizeScripts($block);
                self::validateNew($block);
                $blocks = [$block];
                $count = 0;
                $this->identify($blocks, 0, $count);
                $this->insert($op, $blocks[0]);
            } else {
                $path = $this->resolve($op['target'] ?? null);
                $block = $this->at($path);
                if (in_array($kind, ['move', 'duplicate', 'remove', 'replace-node'], true) && ScriptPolicy::effectiveInventory([$block])) {
                    ScriptPolicy::requirePermission();
                }
                if ($kind === 'replace-node') {
                    $replacement = $op['block'] ?? [];
                    $replacement = self::normalizeScripts($replacement);
                    self::validateNew($replacement);
                    $replacementList = [$replacement];
                    $count = 0;
                    $this->identify($replacementList, 0, $count);
                    $node =& $this->at($path);
                    $node = $replacementList[0];
                    if (isset($op['as'])) {
                        if (!is_string($op['as']) || !preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,63}\z/', $op['as']) || isset($this->refs[$op['as']])) {
                            throw new InvalidArgumentException('Batch reference names must be unique identifiers.');
                        }
                        $this->refs[$op['as']] = $node['_handle'];
                    }
                    unset($node);
                } elseif ($kind === 'update') {
                    $patch = $op['patch'] ?? null;
                    if (!is_array($patch) || ($patch && array_is_list($patch))) {
                        throw new InvalidArgumentException('Patch must be a native block attribute object.');
                    }
                    $attrs = $block['attrs'];
                    foreach ($patch as $key => $value) {
                        // Attribute patches merge; null removes an HTML attribute.
                        if ($key === 'attributes') {
                            if (!is_array($value)) {
                                throw new InvalidArgumentException('attributes must be an object.');
                            }
                            $attrs[$key] = (array) ($attrs[$key] ?? []);
                            foreach ($value as $attr => $val) {
                                if ($val === null) {
                                    unset($attrs[$key][$attr]);
                                } else {
                                    $attrs[$key][$attr] = $val;
                                }
                            }
                        } else {
                            if ($key === 'script' && str_starts_with($block['blockName'] ?? '', 'etch/') && $value === null) {
                                ScriptPolicy::requirePermission();
                                unset($attrs[$key]);
                            } else {
                                $attrs[$key] = $key === 'script' && str_starts_with($block['blockName'] ?? '', 'etch/') ? ScriptPolicy::normalize($value) : $value;
                            }
                        }
                    }
                    $this->validateResult($block, $attrs);
                    $node =& $this->at($path);
                    $node['attrs'] = $attrs;
                    unset($node);
                } elseif ($kind === 'remove') {
                    $this->remove($path);
                } else {
                    $parent = $this->resolve($op['parent'] ?? [], true);
                    if ($kind === 'move' && array_slice($parent, 0, count($path)) === $path) {
                        throw new InvalidArgumentException('Cannot move a block into itself or a descendant.');
                    }
                    // Resolve destination identity before removal changes any paths.
                    $parentHandle = $parent ? $this->at($parent)['_handle'] : null;
                    if ($kind === 'move') {
                        $this->remove($path);
                    } else {
                        $blocks = [$block];
                        $count = 0;
                        $this->identify($blocks, 0, $count);
                        $block = $blocks[0];
                    }
                    $op['parent'] = $parentHandle === null ? [] : $this->find($parentHandle, $this->tree);
                    $this->insert($op, $block);
                }
            }
            if (array_diff_key($this->hierarchyViolations(), $this->existingViolations)) {
                throw new InvalidArgumentException('The operation creates an invalid HTML hierarchy or nested interactive content.');
            }
            ScriptPolicy::requireForChange($beforeScripts, $this->tree);
            $summary[] = ['op' => $kind];
            $content = $this->content();
            if (strlen($content) > self::MAX_BYTES) {
                throw new InvalidArgumentException('Result exceeds 1 MiB.');
            }
            // Validate aggregate limits after every operation, including duplicated subtrees.
            $count = 0;
            self::limits($this->tree, 0, $count);
        }
        return $summary;
    }

    private static function limits(array $blocks, int $depth, int &$count): void
    {
        if ($depth > 32) {
            throw new InvalidArgumentException('Maximum nesting depth is 32.');
        }
        foreach ($blocks as $block) {
            if (++$count > 2000) {
                throw new InvalidArgumentException('Maximum block count is 2000.');
            }
            self::limits($block['innerBlocks'], $depth + 1, $count);
        }
    }

    public function content(): string
    {
        return serialize_blocks($this->tree);
    }

    private function resolve(mixed $address, bool $root = false): array
    {
        if (is_string($address) && isset($this->refs[$address])) {
            $address = $this->find($this->refs[$address], $this->tree);
        }
        if (!is_array($address) || !array_is_list($address) || (!$root && !$address) || count($address) > 33) {
            throw new InvalidArgumentException('Use a block path or an earlier batch reference.');
        }
        foreach ($address as $index) {
            if (!is_int($index) || $index < 0) {
                throw new InvalidArgumentException('Block paths contain nonnegative integer indices.');
            }
        }
        if ($address) {
            $this->at($address);
        }
        return $address;
    }

    private function find(int $handle, array $blocks, array $prefix = []): ?array
    {
        foreach ($blocks as $i => $block) {
            $path = [...$prefix, $i];
            if ($block['_handle'] === $handle) {
                return $path;
            }
            $found = $this->find($handle, $block['innerBlocks'], $path);
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    }

    private function &at(array $path): array
    {
        $blocks =& $this->tree;
        foreach ($path as $position => $index) {
            if (!isset($blocks[$index])) {
                throw new InvalidArgumentException('Block path does not exist.');
            }
            $node =& $blocks[$index];
            if ($position < count($path) - 1) {
                $blocks =& $node['innerBlocks'];
            }
        }
        return $node;
    }

    private function remove(array $path): void
    {
        $index = array_pop($path);
        if (!$path) {
            array_splice($this->tree, $index, 1);
            return;
        }
        $parent =& $this->at($path);
        $slot = self::slot($parent, $index);
        array_splice($parent['innerBlocks'], $index, 1);
        array_splice($parent['innerContent'], $slot, 1);
    }

    private static function slot(array $parent, int $index): int
    {
        $child = 0;
        foreach ($parent['innerContent'] as $slot => $chunk) {
            if ($chunk === null && $child++ === $index) {
                return $slot;
            }
        }
        return count($parent['innerContent']);
    }

    private function insert(array $op, array $block): void
    {
        $path = $this->resolve($op['parent'] ?? [], true);
        if ($path) {
            $parent =& $this->at($path);
            if (in_array($parent['attrs']['tag'] ?? '', self::VOID_TAGS, true)) {
                throw new InvalidArgumentException('Void HTML elements cannot serialize children.');
            }
            $blocks =& $parent['innerBlocks'];
        } else {
            $blocks =& $this->tree;
        }
        $index = $op['index'] ?? count($blocks);
        if (!is_int($index) || $index < 0 || $index > count($blocks)) {
            throw new InvalidArgumentException('Insertion index is outside the child list.');
        }
        if (isset($parent)) {
            $slot = self::slot($parent, $index);
            array_splice($parent['innerContent'], $slot, 0, [null]);
        }
        array_splice($blocks, $index, 0, [$block]);
        if (isset($op['as'])) {
            $ref = $op['as'];
            if (!is_string($ref) || !preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,63}\z/', $ref) || isset($this->refs[$ref])) {
                throw new InvalidArgumentException('Batch reference names must be unique identifiers.');
            }
            $this->refs[$ref] = $block['_handle'];
        }
    }

    private static function normalizeScripts(array $block): array
    {
        if (str_starts_with($block['blockName'] ?? '', 'etch/') && array_key_exists('script', $block['attrs'] ?? [])) {
            $block['attrs']['script'] = ScriptPolicy::normalize($block['attrs']['script']);
        }
        $block['innerBlocks'] = array_map([self::class, 'normalizeScripts'], $block['innerBlocks'] ?? []);
        return $block;
    }

    private static function validateNew(array $block, int $depth = 0): void
    {
        if ($depth > 32 || array_diff(array_keys($block), ['blockName', 'attrs', 'innerBlocks', 'innerHTML', 'innerContent'])) {
            throw new InvalidArgumentException('Invalid parsed block shape or nesting depth.');
        }
        $name = $block['blockName'] ?? null;
        $freeform = array_key_exists('blockName', $block) && $name === null && empty($block['attrs']) && empty($block['innerBlocks']);
        if (
            (!$freeform && (!is_string($name) || !preg_match('~^[a-z0-9-]+/[a-z0-9-]+$~D', $name))) ||
            !is_array($block['attrs'] ?? null) || !is_array($block['innerBlocks'] ?? null) || !array_is_list($block['innerBlocks']) ||
            !is_string($block['innerHTML'] ?? null) || !is_array($block['innerContent'] ?? null) || !array_is_list($block['innerContent'])
        ) {
            throw new InvalidArgumentException('Supply a complete native parsed block.');
        }
        CoreBlocks::markup($block);
        if (!$freeform) {
            self::validateAttrs($name, $block['attrs']);
        }
        foreach ($block['innerBlocks'] as $child) {
            self::validateNew($child, $depth + 1);
        }
    }

    /** Validate authored changes against the resulting state, retaining untouched native data. */
    private function validateResult(array $block, array $attrs): void
    {
        $original = $this->original[$block['_handle']];
        if ($block['blockName'] === null && $attrs) {
            throw new InvalidArgumentException('Freeform markup has no serialized attribute object.');
        }
        if ($block['blockName'] === 'etch/svg') {
            $before = $original;
            $after = $attrs;
            unset($before['script'], $after['script']);
            if ($before !== $after) {
                self::validateSvg($attrs);
            } elseif (array_key_exists('script', $attrs) && ($attrs['script'] !== ($original['script'] ?? null))) {
                ScriptPolicy::validate($attrs['script']);
            }
            return;
        }
        if (NativeBlocks::special($block['blockName'])) {
            NativeBlocks::attributes($block['blockName'], $attrs);
            return;
        }
        $changed = [];
        foreach ($attrs as $key => $value) {
            if (!array_key_exists($key, $original) || $value !== $original[$key]) {
                $changed[$key] = $value;
            }
        }
        if (!in_array($block['blockName'], ['etch/element', 'etch/dynamic-element', 'etch/text'], true)) {
            self::validateAttrs($block['blockName'] ?? '', $changed, true);
            return;
        }
        $html = (array) ($attrs['attributes'] ?? []);
        $oldHtml = (array) ($original['attributes'] ?? []);
        if (isset($changed['attributes'])) {
            unset($changed['attributes']);
            if (count($html) > max(100, count($oldHtml))) {
                throw new InvalidArgumentException('Result has too many HTML attributes.');
            }
            foreach ($html as $key => $value) {
                if (!array_key_exists($key, $oldHtml) || $value !== $oldHtml[$key]) {
                    self::validateAttributes([$key => $value], self::attributeTag($block['blockName'], $attrs, $attrs['tag'] ?? 'div'));
                }
            }
        }
        if ($block['blockName'] === 'etch/text' && isset($changed['content'])) {
            self::validateText($changed['content']);
            unset($changed['content']);
        }
        self::validateAttrs($block['blockName'], $changed, true);
        // A tag change can activate retained attributes. Unknown attrs and unchanged
        // expressions stay opaque unless this change gives a URL/media field new meaning.
        if (($attrs['tag'] ?? 'div') !== ($original['tag'] ?? 'div')) {
            foreach ($html as $key => $value) {
                $newTag = $attrs['tag'] ?? 'div';
                if (($key === 'src' && in_array($newTag, ['img', 'iframe'], true)) || ($key === 'href' && $newTag === 'a')) {
                    self::validateAttributes([$key => $value], $newTag);
                }
            }
        }
    }

    /** Report constraints by native node identity; existing unrelated violations are grandfathered. */
    private function hierarchyViolations(): array
    {
        $violations = [];
        $visitMarkup = function (string $html, array &$stack, string $id, string $owner) use (&$visit, &$violations): void {
            $processor = new \WP_HTML_Tag_Processor($html);
            $index = 0;
            while ($processor->next_token()) {
                $type = $processor->get_token_type();
                if ($type !== '#tag' && ($type !== '#text' || trim($processor->get_modifiable_text()) === '')) {
                    continue;
                }
                $tag = $type === '#tag' ? strtolower($processor->get_tag()) : null;
                if ($type === '#tag' && $processor->is_tag_closer()) {
                    if ($stack && end($stack)['tag'] === $tag && (end($stack)['owner'] ?? null) === $owner) {
                        array_pop($stack);
                    } else {
                        $violations[wp_json_encode(['html-close', $id, $index++, $tag, $stack])] = true;
                    }
                    continue;
                }
                $attributes = [];
                foreach ($type === '#tag' ? ($processor->get_attribute_names_with_prefix('') ?? []) : [] as $key) {
                    $attributes[$key] = $processor->get_attribute($key);
                }
                $rich = ['blockName' => $tag === null ? 'etch/text' : 'etch/element',
                    'attrs' => $tag === null ? ['content' => ''] : ['tag' => $tag, 'attributes' => $attributes],
                    '_handle' => $id . ':html:' . $index++, 'innerBlocks' => [], 'innerContent' => []];
                $visit([$rich], $stack);
                if ($tag !== null && !in_array($tag, self::VOID_TAGS, true)) {
                    $stack[] = ['id' => $rich['_handle'], 'tag' => $tag, 'owner' => $owner];
                }
            }
        };
        $visit = function (array $nodes, array $ancestors) use (&$visit, &$visitMarkup, &$violations): void {
            foreach ($nodes as $node) {
                $tag = in_array($node['blockName'], ['etch/element', 'etch/dynamic-element'], true) ? ($node['attrs']['tag'] ?? 'div') : null;
                $html = (array) ($node['attrs']['attributes'] ?? []);
                // Etch control blocks render their children without an HTML wrapper.
                $transparent = in_array($node['blockName'], ['etch/loop', 'etch/condition'], true);
                $insideSvg = in_array('svg', array_column($ancestors, 'tag'), true) && !in_array('foreignObject', array_column($ancestors, 'tag'), true) && !in_array('foreignobject', array_column($ancestors, 'tag'), true);
                $id = (string) $node['_handle'];
                $parent = $ancestors ? $ancestors[count($ancestors) - 1] : null;
                $fail = static function (string $rule, ?array $other) use (&$violations, $id, $tag): void {
                    $violations[wp_json_encode([$rule, $other['id'] ?? 'root', $other['tag'] ?? '', $id, $tag])] = true;
                };
                if ($parent && in_array($parent['tag'], self::VOID_TAGS, true)) {
                    $fail('void-child', $parent);
                }
                if ($tag === 'li' && (!$parent || !in_array($parent['tag'], ['ul', 'ol', 'menu'], true))) {
                    $fail('list-item-parent', $parent);
                }
                if ($parent && in_array($parent['tag'], ['ul', 'ol'], true) && $tag !== 'li' && !$transparent && !CoreBlocks::supports($node['blockName'])) {
                    $fail('list-child', $parent);
                }
                foreach ($ancestors as $ancestor) {
                    $isText = $node['blockName'] === 'etch/text';
                    if (
                        in_array($ancestor['tag'], ['p', 'span', 'strong', 'em', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'button'], true) &&
                        !$isText && !$transparent && !$insideSvg && !CoreBlocks::supports($node['blockName']) && !in_array($tag, self::PHRASING_TAGS, true)
                    ) {
                        $fail('phrasing', $ancestor);
                    }
                    $interactive = in_array($tag, ['button', 'select', 'textarea', 'label', 'iframe', 'embed', 'details'], true) ||
                        ($tag === 'a' && array_key_exists('href', $html)) ||
                        ($tag === 'input' && ($html['type'] ?? '') !== 'hidden') ||
                        (in_array($tag, ['audio', 'video'], true) && array_key_exists('controls', $html)) ||
                        ($tag === 'img' && array_key_exists('usemap', $html));
                    if (in_array($ancestor['tag'], ['a', 'button'], true) && ($interactive || array_key_exists('tabindex', $html) || $tag === 'a' && $ancestor['tag'] === 'a')) {
                        $fail('interactive', $ancestor);
                    }
                }
                $context = ($transparent || CoreBlocks::supports($node['blockName'])) ? $ancestors : [...$ancestors, ['id' => $id, 'tag' => $tag]];
                $childIndex = 0;
                foreach ($node['innerContent'] ?? [] as $slot => $chunk) {
                    if ($chunk === null) {
                        $visit([$node['innerBlocks'][$childIndex++]], $context);
                    } elseif (is_string($chunk)) {
                        $visitMarkup($chunk, $context, $id . ':slot:' . $slot, $id);
                    }
                }
                if ($node['blockName'] === 'etch/text') {
                    $context = $ancestors;
                    $visitMarkup($node['attrs']['content'] ?? '', $context, $id . ':text', $id . ':text');
                    if (count($context) > count($ancestors)) {
                        $violations[wp_json_encode(['html-unclosed', $id, $context])] = true;
                    }
                } elseif (count($context) > count($ancestors) + (($transparent || CoreBlocks::supports($node['blockName'])) ? 0 : 1)) {
                    $violations[wp_json_encode(['html-unclosed', $id, $context])] = true;
                }
            }
        };
        $visit($this->tree, []);
        return $violations;
    }

    private const PHRASING_TAGS = ['a', 'abbr', 'audio', 'b', 'bdi', 'bdo', 'br', 'button', 'canvas', 'cite', 'code', 'data', 'datalist', 'del', 'dfn', 'em', 'embed', 'i', 'iframe', 'img', 'input', 'ins', 'kbd', 'label', 'map', 'mark', 'meter', 'noscript', 'object', 'output', 'picture', 'progress', 'q', 'ruby', 's', 'samp', 'select', 'slot', 'small', 'span', 'strong', 'sub', 'sup', 'svg', 'template', 'textarea', 'time', 'u', 'var', 'video', 'wbr'];

    private const VOID_TAGS = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];

    private static function validateText(mixed $content): void
    {
        if (!is_string($content) || wp_kses_post($content) !== $content) {
            throw new InvalidArgumentException('Text must contain WordPress-safe rich HTML.');
        }
    }

    private static function validateAttrs(string $name, array $attrs, bool $patch = false): void
    {
        if ($name === 'etch/svg') {
            self::validateSvg($attrs);
            return;
        }
        if (NativeBlocks::special($name)) {
            NativeBlocks::attributes($name, $attrs);
            return;
        }
        if (str_starts_with($name, 'etch/') && array_key_exists('script', $attrs)) {
            ScriptPolicy::validate($attrs['script']);
        }
        if (!in_array($name, ['etch/element', 'etch/dynamic-element', 'etch/text'], true)) {
            return;
        }
        if ($name === 'etch/text') {
            if (!$patch || array_key_exists('content', $attrs)) {
                self::validateText($attrs['content'] ?? null);
            }
            return;
        }
        $tag = array_key_exists('tag', $attrs) ? $attrs['tag'] : 'div';
        $tag = self::validateTag($tag);
        if (array_key_exists('attributes', $attrs)) {
            $tag = self::attributeTag($name, $attrs, $tag);
            self::validateAttributes($attrs['attributes'], $tag);
        }
        if (array_key_exists('styles', $attrs)) {
            if (!is_array($attrs['styles']) || !array_is_list($attrs['styles']) || count($attrs['styles']) > 100) {
                throw new InvalidArgumentException('styles must be a list of existing Etch style IDs.');
            }
            if (array_filter($attrs['styles'], static fn ($id): bool => !is_string($id))) {
                throw new InvalidArgumentException('Style references must be strings.');
            }
        }
    }

    private static function validateTag(mixed $tag): string
    {
        if (!is_string($tag) || !preg_match('/^[a-z][a-z0-9-]*$/iD', trim($tag))) {
            throw new InvalidArgumentException('Invalid HTML tag name.');
        }
        $tag = strtolower(trim($tag));
        if (in_array($tag, ['script', 'style', 'base', 'meta', 'object', 'embed', 'link'], true)) {
            throw new InvalidArgumentException('Document-level resources and executable elements require their dedicated authoring path.');
        }
        if (!isset(wp_kses_allowed_html('post')[$tag]) && !current_user_can('unfiltered_html')) {
            throw new InvalidArgumentException('This element requires WordPress unfiltered_html.');
        }
        return $tag;
    }

    private static function attributeTag(string $name, array $attrs, string $tag): string
    {
        if ($name !== 'etch/dynamic-element' || !isset($attrs['attributes']['tag'])) {
            return $tag;
        }
        $override = $attrs['attributes']['tag'];
        if (is_string($override) && strpbrk($override, '{[') !== false) {
            // Etch blocks two dynamically resolved tags, but a dynamic tag can still activate other raw HTML sinks.
            ScriptPolicy::requirePermission();
            return $tag;
        }
        return self::validateTag($override);
    }

    /** Author only bounded, static native SVG sources; never fetch arbitrary URLs. */
    private static function validateSvg(array $attrs): void
    {
        if (($attrs['tag'] ?? 'svg') !== 'svg' || !is_array($attrs['attributes'] ?? null)) {
            throw new InvalidArgumentException('SVG requires native SVG attributes.');
        }
        $html = $attrs['attributes'];
        $src = $html['src'] ?? null;
        $src = is_int($src) ? (string) $src : $src;
        if (!is_string($src) || strlen($src) > 90000) {
            throw new InvalidArgumentException('SVG requires a bounded static source.');
        }
        $prefix = 'data:image/svg+xml;base64,';
        if (str_starts_with($src, $prefix)) {
            if (!current_user_can('unfiltered_html')) {
                throw new InvalidArgumentException('WordPress filters data URI block attributes for this user. Choose a readable SVG attachment.');
            }
            $encoded = substr($src, strlen($prefix));
            $svg = base64_decode($encoded, true);
            if ($svg === false || strlen($svg) > 65536 || preg_match('/<!DOCTYPE|<!ENTITY|\x00/i', $svg) || !class_exists(\Etch\Svg::class) || !class_exists(\DOMDocument::class)) {
                throw new InvalidArgumentException('Invalid or unsupported inline SVG.');
            }
            $doc = new \DOMDocument();
            if (!$doc->loadXML($svg, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $doc->documentElement->localName !== 'svg' || $doc->documentElement->namespaceURI !== 'http://www.w3.org/2000/svg') {
                throw new InvalidArgumentException('SVG requires a valid SVG XML root.');
            }
            $safe = \Etch\Svg::sanitize_svg_uploads($svg);
            if (!is_string($safe) || !str_contains($safe, '<svg')) {
                throw new InvalidArgumentException('Native SVG sanitization failed.');
            }
        } elseif (!ctype_digit($src) || (string) (int) $src !== $src || get_post_mime_type((int) $src) !== 'image/svg+xml' || !current_user_can('read_post', (int) $src)) {
            throw new InvalidArgumentException('SVG sources must be inline data or authorized SVG attachments.');
        } else {
            $url = wp_get_attachment_url((int) $src);
            $uploads = wp_get_upload_dir();
            $file = get_attached_file((int) $src);
            $real = is_string($file) ? realpath($file) : false;
            $base = realpath($uploads['basedir']);
            if (!is_string($url) || !str_starts_with($url, rtrim($uploads['baseurl'], '/') . '/') || !$real || !$base || !str_starts_with($real, $base . DIRECTORY_SEPARATOR) || !is_file($real) || !is_readable($real) || strtolower(pathinfo($real, PATHINFO_EXTENSION)) !== 'svg' || filesize($real) >= 1048576 || $url !== rtrim($uploads['baseurl'], '/') . '/' . str_replace(DIRECTORY_SEPARATOR, '/', substr($real, strlen($base) + 1))) {
                throw new InvalidArgumentException('SVG attachment must be a local uploads file.');
            }
        }
        unset($html['src'], $html['stripColors']);
        // Etch interpolates wrapper attributes into a preg_replace replacement after SVG sanitization.
        foreach ($html as $value) {
            if (is_string($value) && strpbrk($value, '$\\{[') !== false) {
                throw new InvalidArgumentException('SVG wrapper values must be literal and cannot use replacement metacharacters.');
            }
        }
        self::validateAttributes($html, 'svg');
        unset($attrs['attributes'], $attrs['tag']);
        self::validateAttrs('etch/element', $attrs);
    }

    public static function validateElement(array $attrs): void
    {
        self::validateAttrs('etch/element', $attrs);
    }

    private static function validateAttributes(mixed $attributes, string $tag): void
    {
        if (!is_array($attributes) || count($attributes) > 100) {
            throw new InvalidArgumentException('attributes must be an object with at most 100 entries.');
        }
        if (strtolower($tag) === 'iframe' && !current_user_can('unfiltered_html')) {
            throw new InvalidArgumentException('Iframe authoring requires unfiltered_html.');
        }
        foreach ($attributes as $key => $value) {
            if ($value === null) {
                continue;
            }
            if (
                !is_string($key) || !preg_match('/\A[a-z_:@][a-z0-9_.:@-]*\z/i', $key) || (preg_match('/\A(?:on|srcdoc\z|xmlns)/i', $key) && !(strtolower($tag) === 'svg' && $key === 'xmlns' && $value === 'http://www.w3.org/2000/svg')) ||
                !is_scalar($value) || strlen((string) $value) > 8192 || preg_match('/[\x00-\x1f\x7f]/', (string) $value)
            ) {
                throw new InvalidArgumentException('Unsupported HTML attribute, value or dynamic expression.');
            }
            if ((str_starts_with($key, '@') || str_starts_with(strtolower($key), 'x-') || str_starts_with($key, ':')) && !current_user_can('unfiltered_html')) {
                throw new InvalidArgumentException('Executable framework attributes require WordPress unfiltered_html.');
            }
            if (strtolower($key) === 'style' && rtrim(safecss_filter_attr((string) $value), ';') !== rtrim(trim((string) $value), ';')) {
                throw new InvalidArgumentException('Unsafe CSS declarations.');
            }
            if (in_array(strtolower($key), wp_kses_uri_attributes(), true)) {
                // Etch sanitizes the resolved URL. Check only the protocol supplied literally here.
                $literal = preg_replace('/\{[^{}]*\}/', 'etch-expression', (string) $value);
                if (wp_kses_bad_protocol($literal, wp_allowed_protocols()) !== $literal) {
                    throw new InvalidArgumentException('Unsafe URL.');
                }
            }
        }
    }
}
