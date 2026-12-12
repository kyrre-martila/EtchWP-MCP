<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;

/** A permission-aware native expression/query subset, not PHP or a replacement evaluator. */
final class DynamicPolicy
{
    public static function expression(string $expression, ?string $postType = null): void
    {
        if (strlen($expression) > 1024 || !preg_match('/\A([a-zA-Z_]\w*)\.([a-zA-Z0-9_]+(?:\.[a-zA-Z0-9_]+)*?)((?:\.[a-zA-Z]+\([^()]*\)){0,8})\z/', $expression, $match)) {
            throw new InvalidArgumentException('Use a native public-data path with at most eight verified literal modifiers.');
        }
        $root = $match[1];
        $path = $match[2];
        preg_match_all('/\.([a-zA-Z]+)\(([^()]*)\)/', $match[3], $modifiers, PREG_SET_ORDER);
        foreach ($modifiers as $modifier) {
            if (!self::validModifier($modifier[1], $modifier[2])) {
                throw new InvalidArgumentException('Only verified pure modifiers with bounded literal arguments are authored.');
            }
        }
        if (in_array($root, ['user', 'auth', 'options', 'url', 'wp', 'request', 'global'], true) || str_contains($path, '__') || preg_match('/(?:^|\.)_/', $path)) {
            throw new InvalidArgumentException('Private/global account paths are not supported.');
        }
        if ($root === 'props') {
            return;
        }
        if ($root === 'site') {
            if (!in_array($path, ['name', 'description', 'home_url', 'url', 'language', 'locale', 'currentDate'], true)) {
                throw new InvalidArgumentException('Unsupported public site field.');
            }
            return;
        }
        if (str_starts_with($path, 'meta.')) {
            $field = explode('.', $path)[1];
            if ($postType !== null) {
                if ($postType === '' || !get_post_type_object($postType)) {
                    throw new InvalidArgumentException('Metadata source post type cannot be established; access refused.');
                }
                $definition = get_registered_meta_keys('post', $postType)[$field] ?? get_registered_meta_keys('post', '')[$field] ?? null;
                // Native administrators can author unregistered fields, but explicit privacy and REST projections still apply.
                if (!$definition && current_user_can('edit_posts') && current_user_can('manage_options') && !is_protected_meta($field, 'post')) {
                    return;
                }
                if (!$definition || empty($definition['show_in_rest']) || is_protected_meta($field, 'post')) {
                    throw new InvalidArgumentException('Dynamic metadata must be explicitly registered for REST exposure on the source post type.');
                }
                $type = $definition['type'] ?? 'string';
                $schema = is_array($definition['show_in_rest']) ? ($definition['show_in_rest']['schema'] ?? []) : [];
                $type = $schema['type'] ?? $type;
                self::rawMetadataSchema($definition, $schema);
                if (!in_array($type, ['string', 'number', 'integer', 'boolean'], true) && !($type === 'array' && in_array($schema['items']['type'] ?? '', ['string', 'number', 'integer', 'boolean'], true))) {
                    throw new InvalidArgumentException('Native raw metadata cannot enforce object/sub-property REST projections. Use explicitly public scalar fields or scalar-array schemas.');
                }
            }
            return;
        }
        if (!in_array($path, ['id', 'title', 'name', 'slug', 'excerpt', 'date', 'modified', 'type', 'permalink', 'permalink.full', 'permalink.relative', 'featuredImage', 'thumbnail', 'image.url', 'image.alt', 'image.width', 'image.height', 'count', 'length'], true)) {
            throw new InvalidArgumentException('Unsupported public dynamic field; inspect the catalogue.');
        }
    }

    /** Etch reads raw values and cannot apply REST-only redaction or validation. */
    private static function rawMetadataSchema(array $definition, array $schema): void
    {
        $rest = is_array($definition['show_in_rest']) ? $definition['show_in_rest'] : [];
        if (isset($rest['prepare_callback'])) {
            throw new InvalidArgumentException('Raw dynamic metadata cannot enforce a REST preparation callback.');
        }
        if (isset($schema['context']) && (!is_array($schema['context']) || !in_array('view', $schema['context'], true))) {
            throw new InvalidArgumentException('Dynamic metadata requires public view-context exposure.');
        }
        $allowed = ['type', 'items', 'title', 'description', 'default', 'context', 'readonly'];
        if (array_diff(array_keys($schema), $allowed)) {
            throw new InvalidArgumentException('Raw dynamic metadata cannot enforce REST schema validation or projections.');
        }
        if (isset($schema['items'])) {
            if (!is_array($schema['items'])) {
                throw new InvalidArgumentException('A verified scalar-array metadata schema is required.');
            }
            self::rawMetadataSchema(['show_in_rest' => true], $schema['items']);
        }
    }

    private static function validModifier(string $method, string $args): bool
    {
        $registry = \Etch\Blocks\Global\Utilities\Modifiers::class;
        $parser = \Etch\Blocks\Global\Utilities\ModifierParser::class;
        $processor = \Etch\Blocks\Global\Utilities\DynamicContentProcessor::class;
        if (current_user_can('edit_posts') && current_user_can('manage_options') && is_callable([$registry, 'has_modifier']) && is_callable([$parser, 'split_args']) && is_callable([$processor, 'infer_literal'])) {
            // Decoding can reintroduce markup after validation; applyData evaluates additional expressions.
            if (in_array($method, ['applyData', 'htmlDecode'], true) || !$registry::has_modifier($method)) {
                return false;
            }
            if (in_array($method, ['truncateChars', 'truncateWords'], true) && (!ctype_digit($args) || (int) $args < 1 || (int) $args > 1000)) {
                return false;
            }
            if (in_array($method, ['round', 'numberFormat'], true) && $args !== '' && (!ctype_digit($args) || (int) $args > 6)) {
                return false;
            }
            foreach ($parser::split_args($args) as $argument) {
                if ((is_numeric(trim($argument)) && !is_finite((float) trim($argument))) || !($processor::infer_literal(trim($argument))['resolved'] ?? false)) {
                    return false;
                }
            }
            return true;
        }
        $noArgs = ['toUpperCase', 'toLowerCase', 'trim', 'ltrim', 'rtrim', 'length', 'toSlug', 'toString', 'toBool', 'stripTags', 'htmlEncode', 'urlEncode', 'toInt', 'ceil', 'floor', 'round', 'isTruthy', 'isFalsy'];
        if ($args === '' && in_array($method, $noArgs, true)) {
            return true;
        }
        if (in_array($method, ['truncateChars', 'truncateWords'], true)) {
            return ctype_digit($args) && (int) $args >= 1 && (int) $args <= 1000;
        }
        if (in_array($method, ['round', 'numberFormat'], true)) {
            return ctype_digit($args) && (int) $args <= 6;
        }
        if (in_array($method, ['add', 'subtract', 'multiply', 'divide', 'mod', 'less', 'lessOrEqual', 'greater', 'greaterOrEqual', 'equal'], true)) {
            return (bool) preg_match('/\A-?\d{1,7}(?:\.\d{1,6})?\z/', $args) && abs((float) $args) <= 1000000;
        }
        if ($method === 'dateFormat') {
            return (bool) preg_match('/\A(?:\x27[a-zA-Z0-9 .,:\/\\\\-]{1,64}\x27|"[a-zA-Z0-9 .,:\/\\\\-]{1,64}")\z/', $args);
        }
        return false;
    }

    public static function text(string $text): string
    {
        return preg_replace_callback('/\{([^{}]+)\}/', static function (array $match): string {
            try {
                self::expression($match[1]);
                return 'Dynamic value';
            } catch (InvalidArgumentException $error) {
                return $match[0]; // Preliminary syntax check only; final document validation checks every token in context.
            }
        }, $text);
    }

    /** Validate every use, including existing tokens: location is part of its trust context. */
    public static function document(array $blocks, string $postType, string $original = '', array $aliases = [], int $depth = 0, ?int &$budget = null, ?array $presets = null): void
    {
        $budget ??= 10000;
        $presets ??= (array) get_option('etch_loops', []);
        if ($depth > 32 || ($budget -= count($blocks)) < 0) {
            throw new InvalidArgumentException('Dynamic document graph exceeds its depth/node budget.');
        }
        foreach ($blocks as $block) {
            $attrs = $block['attrs'] ?? [];
            if (!empty($attrs['metadata']['bindings'])) {
                throw new InvalidArgumentException('Existing core block bindings require verified public source context before reuse or mutation.');
            }
            $literalCore = CoreBlocks::supports($block['blockName'] ?? '');
            if ($literalCore) {
                CoreBlocks::verifyRenderer($block['blockName']);
            }
            // These native presentation renderers do not evaluate Etch expressions. Bindings remain separately guarded.
            if (!$literalCore) {
                $expressionAttrs = $attrs;
                if (($block['blockName'] ?? '') === 'etch/condition') {
                    unset($expressionAttrs['condition'], $expressionAttrs['conditionString']); // Native operands distinguish literal values from source paths.
                }
                self::values($expressionAttrs, $postType, $aliases);
            }
            // Loop parameters and targets resolve in the PARENT scope, before the item exists.
            if (!$literalCore && preg_match('/\{\s*[a-zA-Z_]\w*\s*\./', $block['innerHTML'] ?? '')) {
                self::values($block['innerHTML'], $postType, $aliases);
            }
            foreach ($attrs['loopParams'] ?? [] as $key => $value) {
                if (!preg_match('/\A\$[a-zA-Z_]\w*\z/', (string) $key)) {
                    throw new InvalidArgumentException('Loop parameter keys require a $ prefix; bare keys can replace native literal security fields.');
                }
                if (!is_string($value)) {
                    continue;
                }
                $path = trim($value);
                if (preg_match('/\A(?:\x27[^\x27]*\x27|"[^"]*")\z/', $path)) {
                    continue; // Complete native string literal, not an executable fallback chain.
                }
                // Public paths may use the same verified pure literal modifiers as dynamic text.
                if (preg_match('/\A[a-zA-Z_]\w*\./', $path)) {
                    self::path($path, $postType, $aliases);
                    continue;
                }
                if (preg_match('/[{}()\[\]?&|]/', $path)) {
                    throw new InvalidArgumentException('Unverified native loop parameter expression.');
                }
                if (preg_match('/\A[a-zA-Z_]\w*\s*\./', $path)) {
                    self::path($path, $postType, $aliases);
                } elseif (array_key_exists($path, $aliases) || in_array($path, ['this', 'props', 'site', 'user', 'options', 'request', 'url', 'global', 'archive', 'term', 'taxonomy', 'environment', 'auth', 'wp'], true)) {
                    throw new InvalidArgumentException('Whole dynamic source objects cannot be passed as query parameters. Select a validated public field.');
                }
            }
            if (!empty($attrs['target'])) {
                self::path($attrs['target'], $postType, $aliases);
            }
            if (isset($attrs['condition'])) {
                self::conditionPaths($attrs['condition'], $postType, $aliases);
            }
            if (!empty($attrs['conditionString']) && (($block['blockName'] ?? '') !== 'etch/condition' || !is_string($attrs['conditionString']) || !ConditionFormat::matches($attrs['conditionString'], $attrs['condition'] ?? []))) {
                throw new InvalidArgumentException('conditionString must match its verified canonical structured condition. Inspect dynamic mode condition to generate the pair.');
            }
            $scope = $aliases;
            if (($block['blockName'] ?? '') === 'etch/loop') {
                $item = $attrs['itemId'] ?? 'item';
                $index = $attrs['indexId'] ?? null;
                if (in_array($item, ['this', 'props', 'site', 'user', 'options', 'url'], true) || $index !== null && ($index === $item || in_array($index, ['this', 'props', 'site', 'user', 'options', 'url'], true))) {
                    throw new InvalidArgumentException('Loop aliases cannot shadow native roots or each other.');
                }
                $preset = $presets[$attrs['loopId'] ?? ''] ?? null;
                if (!empty($attrs['loopId']) && !$preset) {
                    throw new InvalidArgumentException('Loop source context cannot be established.');
                }
                if ($preset) {
                    self::preset($preset);
                    self::values($preset['config']['data'] ?? [], $postType, $aliases);
                }
                $scope[$item] = ($preset['config']['type'] ?? '') === 'wp-query' ? $preset['config']['args']['post_type'] : '';
                if ($index !== null) {
                    $scope[$index] = '';
                }
            }
            if (in_array($block['blockName'] ?? '', ['core/block', 'core/navigation'], true)) {
                $pattern = get_post($attrs['ref'] ?? 0);
                if ($pattern) {
                    if (!in_array($pattern->post_type, ['wp_block', 'wp_navigation'], true) || $pattern->post_status !== 'publish' || !current_user_can('read_post', $pattern->ID)) {
                        throw new InvalidArgumentException('Referenced native pattern is unavailable or unauthorized.');
                    }
                    self::document(parse_blocks($pattern->post_content), $postType, '', $aliases, $depth + 1, $budget, $presets);
                }
            }
            if (($block['blockName'] ?? '') === 'core/template-part') {
                $part = get_block_template(($attrs['theme'] ?? get_stylesheet()) . '//' . ($attrs['slug'] ?? ''), 'wp_template_part');
                if ($part) {
                    self::document(parse_blocks($part->content), $postType, '', $aliases, $depth + 1, $budget, $presets);
                }
            }
            if (($block['blockName'] ?? '') === 'etch/component') {
                $ref = $attrs['ref'] ?? 0;
                $component = get_post($ref);
                if ($component) {
                    NativeBlocks::attributes('etch/component', $attrs);
                    $definitions = get_post_meta($ref, 'etch_component_properties', true) ?: [];
                    self::propertyValues($definitions, $attrs['attributes'] ?? [], $postType, $aliases, $presets);
                    // Native ComponentBlock clears parent non-global aliases for its body.
                    self::document(parse_blocks($component->post_content), $postType, '', [], $depth + 1, $budget, $presets);
                }
            }
            // Native WordPress query/post-context providers can change the global post.
            // Their result type is outside the authored Etch query contract: fail closed for this.meta.
            $type = \WP_Block_Type_Registry::get_instance()->get_registered($block['blockName'] ?? '');
            $changesPost = in_array($block['blockName'] ?? '', ['core/query', 'core/post-template'], true) || array_intersect(array_keys($type->provides_context ?? []), ['postId', 'postType']);
            // Slot content otherwise retains the parent's native source context.
            self::document($block['innerBlocks'] ?? [], $changesPost ? '' : $postType, '', $scope, $depth + 1, $budget, $presets);
        }
    }

    private static function path(string $expression, string $postType, array $aliases): void
    {
        $root = explode('.', $expression)[0];
        if (!in_array($root, ['this', 'props', 'site'], true) && !array_key_exists($root, $aliases)) {
            throw new InvalidArgumentException('Dynamic root is not defined in this source scope.');
        }
        $source = $root === 'this' ? $postType : ($aliases[$root] ?? '');
        // null is only for preliminary syntax checks; empty means an unknown runtime source.
        self::expression($expression, $source);
    }

    public static function values(mixed $value, string $postType, array $aliases = [], int $depth = 0): void
    {
        if ($depth > 32) {
            throw new InvalidArgumentException('Dynamic value nesting exceeds budget.');
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                self::values($item, $postType, $aliases, $depth + 1);
            }
        } elseif (is_string($value)) {
            preg_match_all('/\{([^{}]+)\}/', $value, $matches);
            foreach ($matches[1] as $expression) {
                self::path($expression, $postType, $aliases);
            }
        }
    }

    private static function conditionPaths(array $condition, string $postType, array $aliases): void
    {
        self::condition($condition);
        foreach (['leftHand', 'rightHand'] as $side) {
            $value = $condition[$side] ?? null;
            if (is_array($value)) {
                self::conditionPaths($value, $postType, $aliases);
            } elseif (is_string($value) && !self::conditionLiteral($value)) {
                self::path($value, $postType, $aliases);
            }
        }
    }

    public static function propertyValues(array $definitions, array $attributes, string $postType, array $aliases = [], ?array $presets = null, int $depth = 0, ?int &$budget = null): void
    {
        $budget ??= 10000;
        if ($depth > 16 || ($budget -= count($definitions)) < 0 || strlen(wp_json_encode($definitions)) > 65536) {
            throw new InvalidArgumentException('Component property context exceeds its budget.');
        }
        $presets ??= (array) get_option('etch_loops', []);
        self::values($attributes, $postType, $aliases);
        foreach ($definitions as $definition) {
            if (!is_array($definition) || !is_string($definition['key'] ?? null) || !is_array($definition['type'] ?? null) || isset($definition['properties']) && !is_array($definition['properties'])) {
                throw new InvalidArgumentException('Native component property definition cannot be verified.');
            }
            // Native renderer resolves defaults even when the instance overrides them.
            self::values($definition['default'] ?? null, $postType, $aliases);
            if (($definition['type']['primitive'] ?? '') === 'string' && ($definition['type']['specialized'] ?? '') === 'array') {
                foreach ([$definition['default'] ?? null, $attributes[$definition['key']] ?? null] as $value) {
                    if ($value === null || $value === '' || is_array($value)) {
                        continue;
                    }
                    $preset = $presets[$value] ?? null;
                    foreach ($presets as $candidate) {
                        if (($candidate['key'] ?? null) === $value) {
                            $preset = $candidate;
                        }
                    }
                    if (!$preset) {
                        throw new InvalidArgumentException('Loop property source must be a verified literal native preset or literal array.');
                    }
                    self::preset($preset);
                }
            }
            if (isset($definition['properties'])) {
                $specialized = $definition['type']['specialized'] ?? '';
                // Native groups/repeaters resolve children against their local values, not the outer map.
                if (($definition['type']['primitive'] ?? '') === 'object' && $specialized === 'group' || ($definition['type']['primitive'] ?? '') === 'array' && $specialized === 'repeater') {
                    $localValues = [$definition['default'] ?? [], $attributes[$definition['key']] ?? []];
                    foreach ($localValues as $local) {
                        if (!is_array($local)) {
                            throw new InvalidArgumentException('Use structured native group/repeater values so nested sources can be verified.');
                        }
                        $rows = $specialized === 'repeater' ? $local : [$local];
                        foreach ($rows ?: [[]] as $row) {
                            self::propertyValues($definition['properties'], is_array($row) ? $row : [], $postType, $aliases, $presets, $depth + 1, $budget);
                        }
                    }
                } else {
                    self::propertyValues($definition['properties'], $attributes, $postType, $aliases, $presets, $depth + 1, $budget);
                }
            }
        }
    }

    /** Unknown/generic hierarchy contexts must never authorize post metadata access. */
    public static function sourceType(string $slug): string
    {
        if ($slug === 'page' || str_starts_with($slug, 'page-')) {
            return 'page';
        }
        $types = get_post_types([], 'names');
        usort($types, static fn($a, $b): int => strlen($b) <=> strlen($a));
        foreach ($types as $type) {
            if ($slug === 'single-' . $type || str_starts_with($slug, 'single-' . $type . '-')) {
                return $type;
            }
        }
        return '';
    }

    public static function attribute(string $key, string $value): bool
    {
        if (!preg_match('/\A(?:class|id|title|role|href|src|alt|aria-[a-z-]+|data-[a-z-]+)\z/', $key) || !preg_match('/\A\{([^{}]+)\}\z/', $value, $match)) {
            return false;
        }
        self::expression($match[1]);
        // Native Etch guards script URLs and escapes attributes at render time.
        // Document validation still checks metadata registration and source scope.
        if (in_array($key, ['src', 'href'], true) && !preg_match('/\A(?:this|[a-zA-Z_][a-zA-Z0-9_]*)\.(?:permalink\.(?:full|relative)|featuredImage|thumbnail|image\.url|meta\.[a-zA-Z0-9_]+)\z/', $match[1])) {
            throw new InvalidArgumentException('Dynamic URLs require public permalink, image or registered metadata paths.');
        }
        return true;
    }

    public static function block(string $name, array $attrs): void
    {
        if ($name === 'etch/dynamic-image') {
            if (($attrs['tag'] ?? 'img') !== 'img') {
                throw new InvalidArgumentException('Dynamic image tag is img.');
            }
            BlockEditor::validateElement($attrs + ['tag' => 'img']);
            return;
        }
        if ($name === 'etch/condition') {
            if (array_diff(array_keys($attrs), ['condition', 'conditionString']) || !is_array($attrs['condition'] ?? null)) {
                throw new InvalidArgumentException('Author a native structured condition with an optional matching canonical conditionString.');
            }
            self::condition($attrs['condition']);
            if (!empty($attrs['conditionString']) && (!is_string($attrs['conditionString']) || !ConditionFormat::matches($attrs['conditionString'], $attrs['condition']))) {
                throw new InvalidArgumentException('Native conditionString does not match its canonical structured condition.');
            }
            return;
        }
        if (array_diff(array_keys($attrs), ['target', 'itemId', 'indexId', 'loopId', 'loopParams'])) {
            throw new InvalidArgumentException('Unsupported loop block attributes.');
        }
        foreach (['itemId', 'indexId'] as $key) {
            if (isset($attrs[$key]) && !preg_match('/\A[a-zA-Z][a-zA-Z0-9_]*\z/', $attrs[$key])) {
                throw new InvalidArgumentException('Loop context keys must be identifiers.');
            }
        }
        if (!empty($attrs['loopId'])) {
            $preset = get_option('etch_loops', [])[$attrs['loopId']] ?? null;
            if (!$preset) {
                throw new InvalidArgumentException('Unknown native loopId.');
            }
            self::preset($preset);
            if (($preset['config']['type'] ?? '') === 'main-query' && array_filter($attrs['loopParams'] ?? [], static fn($value, $key): bool => !in_array(ltrim((string) $key, '$'), ['count', 'orderby', 'order', 'offset'], true) || !is_scalar($value), ARRAY_FILTER_USE_BOTH)) {
                throw new InvalidArgumentException('Main-query parameters are limited to literal native paging/sorting keys.');
            }
            if (!empty($attrs['target'])) {
                throw new InvalidArgumentException('Preset loops use explicit loopId; target modifiers are outside the safe subset.');
            }
        } else {
            self::expression($attrs['target'] ?? '');
        }
        foreach ($attrs['loopParams'] ?? [] as $key => $value) {
            if (is_string($value) && str_contains($value, '{')) {
                throw new InvalidArgumentException('Native loopParams use raw expression paths, not brace-interpolated templates.');
            }
            if (is_string($value) && preg_match('/\A[a-zA-Z_]\w*\./', $value)) {
                self::expression($value);
            }
            if (!preg_match('/\A\$[a-zA-Z_]\w*\z/', (string) $key)) {
                throw new InvalidArgumentException('Native loop parameter names require a $ prefix.');
            }
            if (($preset['config']['type'] ?? '') === 'main-query') {
                $key = ltrim((string) $key, '$');
                if ($key === 'count' && (!is_int($value) || $value < 1 || $value > (current_user_can('edit_posts') && current_user_can('manage_options') ? 500 : 50)) || $key === 'offset' && (!is_int($value) || $value < 0 || $value > 10000) || $key === 'order' && !in_array($value, ['ASC', 'DESC'], true) || $key === 'orderby' && !in_array($value, ['date', 'title', 'modified', 'ID', 'menu_order'], true)) {
                    throw new InvalidArgumentException('Unsafe main-query paging/sorting parameter.');
                }
            }
        }
        NativeBlocks::safeValue($attrs['loopParams'] ?? []);
    }

    public static function conditionPair(array $condition, string $postType = ''): array
    {
        self::conditionPaths($condition, $postType, []);
        $pair = ConditionFormat::pair($condition);
        self::conditionPaths($pair['condition'], $postType, []);
        return $pair;
    }

    private static function conditionLiteral(string $value): bool
    {
        // Native ConditionEvaluator normalizes these sequences before resolving the operand.
        // Refuse ambiguous spellings instead of authorizing a different raw metadata key.
        if (strlen($value) > 4096 || str_contains($value, 'u0022') || str_contains($value, '&#8217;')) {
            throw new InvalidArgumentException('Use canonical condition operands without native quote-normalization aliases.');
        }
        $literal = \Etch\Blocks\Global\Utilities\DynamicContentProcessor::class;
        $fallback = \Etch\Blocks\Global\Utilities\FallbackChain::class;
        if (!is_callable([$literal, 'infer_literal']) || !is_callable([$fallback, 'find'])) {
            return false; // Older/fixture contracts retain expression-only conditions.
        }
        if ($fallback::find($value) !== null) {
            throw new InvalidArgumentException('Condition fallback chains need a separately verified public-source contract.');
        }
        return ($literal::infer_literal($value)['resolved'] ?? false) === true;
    }

    private static function condition(array $condition, int $depth = 0): void
    {
        if ($depth > 8 || array_diff(array_keys($condition), ['operator', 'leftHand', 'rightHand']) || !in_array($condition['operator'] ?? '', ['isTruthy', 'isFalsy', '==', '===', '!=', '!==', '>', '<', '>=', '<=', '&&', '||'], true)) {
            throw new InvalidArgumentException('Invalid or excessive native condition.');
        }
        foreach (['leftHand', 'rightHand'] as $side) {
            $value = $condition[$side] ?? null;
            if (is_array($value)) {
                self::condition($value, $depth + 1);
            } elseif (is_string($value) && !self::conditionLiteral($value)) {
                self::expression($value);
            } elseif ($value !== null && !is_scalar($value)) {
                throw new InvalidArgumentException('Invalid condition operand.');
            }
        }
    }

    public static function preset(array $preset): void
    {
        if (!is_string($preset['name'] ?? null) || !preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,63}\z/', $preset['key'] ?? '') || !is_array($preset['config'] ?? null)) {
            throw new InvalidArgumentException('Native loop presets need name, key and config.');
        }
        $config = $preset['config'];
        $type = $config['type'] ?? '';
        if ($type === 'json') {
            if (!is_array($config['data'] ?? null) || count($config['data']) > 100) {
                throw new InvalidArgumentException('JSON loops contain at most 100 bounded items.');
            }
            NativeBlocks::safeValue($config['data']);
            return;
        }
        if ($type === 'wp-users') {
            if (!current_user_can('manage_options') || !current_user_can('edit_posts')) {
                throw new InvalidArgumentException('Native user loops require administrator authoring permissions.');
            }
            $args = $config['args'] ?? [];
            if (!is_array($args) || array_diff(array_keys($args), ['include', 'number', 'orderby', 'order'])) {
                throw new InvalidArgumentException('User loops support explicit inclusion and bounded sorting only.');
            }
            $include = $args['include'] ?? null;
            if (!(is_string($include) && preg_match('/\A\$[a-zA-Z_]\w*\z/', $include)) && (!is_array($include) || !$include || count($include) > 50 || array_filter($include, static fn($id): bool => !is_int($id) || $id < 1))) {
                throw new InvalidArgumentException('User loops require positive user IDs or a native parameter.');
            }
            if (!is_int($args['number'] ?? null) || $args['number'] < 1 || $args['number'] > 50 || !in_array($args['orderby'] ?? 'include', ['include', 'display_name', 'ID'], true) || !in_array($args['order'] ?? 'ASC', ['ASC', 'DESC'], true)) {
                throw new InvalidArgumentException('User loops require bounded page size and supported sorting.');
            }
            return;
        }
        if (!in_array($type, ['wp-query', 'wp-terms', 'main-query'], true)) {
            throw new InvalidArgumentException('Public post, term, main-query and JSON loops are supported. User/private query families are not exposed.');
        }
        $args = $config['args'] ?? [];
        if (!is_array($args)) {
            throw new InvalidArgumentException('Native query args must be an object.');
        }
        if ($type === 'main-query' && array_diff(array_keys($args), ['posts_per_page', 'paged', 'orderby', 'order', 'offset'])) {
            throw new InvalidArgumentException('Main-query presets can only adjust bounded paging/sorting, preserving native WordPress visibility.');
        }
        $allowed = $type === 'wp-terms' ? ['taxonomy', 'number', 'hide_empty', 'orderby', 'order', 'parent', 'include', 'exclude', 'search', 'offset'] :
            ['post_type', 'post_status', 'has_password', 'posts_per_page', 'paged', 'offset', 'orderby', 'order', 'post_parent', 'post__in', 'post__not_in', 's', 'tax_query', 'meta_query', 'meta_key', 'ignore_sticky_posts'];
        if (array_diff(array_keys($args), $allowed)) {
            throw new InvalidArgumentException('Unsupported query arguments. No SQL clauses, callbacks or arbitrary query variables are exposed.');
        }
        if ($type === 'wp-query') {
            $postType = $args['post_type'] ?? '';
            $object = is_string($postType) ? get_post_type_object($postType) : null;
            if (!$object || !$object->public || ($args['post_status'] ?? '') !== 'publish' || ($args['has_password'] ?? null) !== false) {
                throw new InvalidArgumentException('Post loops require a public post_type, post_status:publish and has_password:false.');
            }
            foreach (['meta_query', 'tax_query'] as $group) {
                if (isset($args[$group])) {
                    self::clauses($args[$group], $group, $postType);
                }
            }
            if (isset($args['meta_key'])) {
                self::expression('item.meta.' . $args['meta_key'], $postType);
            }
        }
        if ($type === 'wp-terms') {
            $taxonomy = get_taxonomy($args['taxonomy'] ?? '');
            if (!$taxonomy || !$taxonomy->public) {
                throw new InvalidArgumentException('Term loops require a public taxonomy.');
            }
        }
        if ($type === 'main-query') {
            foreach ($args as $field => $value) {
                if (is_string($value) && preg_match('/\A\$[a-zA-Z_]\w*\s*\?\?\s*(\d+|\x27[A-Za-z]+\x27)\z/', $value, $fallback)) {
                    $args[$field] = ctype_digit($fallback[1]) ? (int) $fallback[1] : trim($fallback[1], "'");
                }
            }
        }
        foreach (['post__in', 'post__not_in', 'include', 'exclude'] as $list) {
            if (isset($args[$list]) && !(is_string($args[$list]) && preg_match('/\A\$[a-zA-Z_]\w*\z/', $args[$list]))) {
                if (!is_array($args[$list]) || count($args[$list]) > 50 || array_filter($args[$list], static fn($id): bool => !is_int($id) || $id < 1)) {
                    throw new InvalidArgumentException('Relationship/include filters require at most 50 positive IDs or a native $parameter.');
                }
            }
        }
        foreach (['posts_per_page', 'number'] as $limit) {
            if (isset($args[$limit]) && (!is_int($args[$limit]) || $args[$limit] < 1 || $args[$limit] > (current_user_can('edit_posts') && current_user_can('manage_options') ? 500 : 50))) {
                throw new InvalidArgumentException('Query page size exceeds the authoring limit.');
            }
        }
        if ($type === 'wp-query' && !isset($args['posts_per_page']) || $type === 'wp-terms' && !isset($args['number'])) {
            throw new InvalidArgumentException('An explicit bounded query page size is required.');
        }
        foreach (['paged', 'offset'] as $field) {
            if (isset($args[$field]) && (!is_int($args[$field]) || $args[$field] < 0 || $args[$field] > 10000)) {
                throw new InvalidArgumentException('Query pagination exceeds bounds.');
            }
        }
        if (isset($args['order']) && !in_array($args['order'], ['ASC', 'DESC'], true)) {
            throw new InvalidArgumentException('Invalid query sort order.');
        }
        if (isset($args['orderby']) && !in_array($args['orderby'], ['date', 'modified', 'title', 'ID', 'menu_order', 'meta_value', 'meta_value_num', 'name', 'slug', 'count', 'term_id'], true)) {
            throw new InvalidArgumentException('Unsupported query sort field.');
        }
    }

    private static function clauses(array $clauses, string $kind, string $postType, int $depth = 0): void
    {
        if ($depth > 4 || count($clauses) > 20) {
            throw new InvalidArgumentException('Query clause budget exceeded.');
        }
        foreach ($clauses as $key => $clause) {
            if ($key === 'relation') {
                if (!in_array($clause, ['AND', 'OR'], true)) {
                    throw new InvalidArgumentException('Invalid clause relation.');
                }
                continue;
            }
            if (!is_array($clause)) {
                throw new InvalidArgumentException('Query clauses must be native objects.');
            }
            if (!isset($clause[$kind === 'meta_query' ? 'key' : 'taxonomy'])) {
                self::clauses($clause, $kind, $postType, $depth + 1);
                continue;
            }
            if ($kind === 'meta_query') {
                self::expression('item.meta.' . $clause['key'], $postType);
                if (array_diff(array_keys($clause), ['key', 'value', 'compare', 'type']) || !in_array($clause['compare'] ?? '=', ['=', '!=', 'IN', 'NOT IN', 'EXISTS', 'NOT EXISTS', '>', '>=', '<', '<=', 'BETWEEN', 'LIKE'], true)) {
                    throw new InvalidArgumentException('Unsupported metadata filter.');
                }
            } else {
                $taxonomy = get_taxonomy($clause['taxonomy']);
                if (!$taxonomy || !$taxonomy->public || array_diff(array_keys($clause), ['taxonomy', 'terms', 'field', 'operator', 'include_children'])) {
                    throw new InvalidArgumentException('Unsupported taxonomy filter.');
                }
            }
        }
    }
}
