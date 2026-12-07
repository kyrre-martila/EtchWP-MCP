<?php

declare(strict_types=1);

namespace EtchWpMcp;

use Automatic_CSS\API;
use Automatic_CSS\Model\Database_Settings;
use Automatic_CSS\Model\Config\UI;
use InvalidArgumentException;
use WP_Error;

/** Native ACSS configuration. Generated files are inspected, never directly written. */
final class AcssAbilities
{
    private const VALIDATOR_HASH = '720561810ce10944366e672adaee04b9e6014c5d5908feaf3450e2a607d0e6cc';

    public static function register(): void
    {
        foreach (['inspect-acss', 'manage-acss'] as $name) {
            $read = $name === 'inspect-acss';
            wp_register_ability('etchwp-mcp/' . $name, ['label' => ucwords(str_replace('-', ' ', $name)), 'category' => 'etchwp-mcp',
                'description' => $read ? 'Inspect native ACSS settings/schema, class/token/recipe catalogue, generated-file status and recovery metadata. Requires manage_options. No generated-file writes.' : 'Update supported native ACSS settings, custom CSS/SCSS, apply reviewed recipe batches or regenerate using native APIs, with revisions, pure dry-run validation and recovery. Native compilation runs only on apply; partial failures are reported. See guide.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'mode' => ['type' => 'string', 'enum' => ['settings', 'classes', 'variables', 'recipes', 'status', 'snapshots', 'raw']],
                    'id' => ['type' => 'string', 'maxLength' => 200], 'search' => ['type' => 'string', 'maxLength' => 200],
                    'page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10000],
                    'expected_revision' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                    'action' => ['type' => 'string', 'enum' => ['update', 'regenerate', 'restore', 'apply-recipes']],
                    'recipes' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 25, 'items' => ['type' => 'object', 'required' => ['id', 'sha256', 'format'], 'additionalProperties' => false, 'properties' => [
                        'id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200], 'sha256' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'], 'format' => ['type' => 'string', 'enum' => ['declarations', 'rules', 'value']],
                        'selector' => ['type' => 'string', 'maxLength' => 2048], 'property' => ['type' => 'string', 'maxLength' => 100],
                    ]]],
                    'raw' => ['type' => 'boolean'],
                    'settings' => ['type' => 'object'], 'dry_run' => ['type' => 'boolean'],
                    'snapshot_id' => ['type' => 'string', 'maxLength' => 64], 'acknowledge_global_effect' => ['type' => 'boolean'],
                ], 'required' => $read ? [] : ['action', 'expected_revision', 'acknowledge_global_effect'], 'additionalProperties' => false],
                'output_schema' => ['type' => 'object'], 'permission_callback' => [self::class, 'canUse'],
                'execute_callback' => [self::class, $read ? 'inspect' : 'manage'],
                'meta' => ['public' => false, 'mcp' => ['public' => true, 'type' => 'tool'], 'annotations' => ['readonly' => $read, 'destructive' => !$read, 'idempotent' => $read]]]);
        }
    }

    public static function canUse(): bool
    {
        return StyleAbilities::canWrite();
    }

    private static function schema(): array
    {
        if (!defined('ACSS_PLUGIN_FILE') || !is_callable([API::class, 'update_settings']) || !is_callable([Database_Settings::class, 'get_instance']) || !class_exists(UI::class)) {
            throw new InvalidArgumentException('ACSS native settings capabilities are unavailable. Other MCP abilities remain available.');
        }
        $schema = (new UI())->get_all_settings();
        if (!is_array($schema) || !$schema) {
            throw new InvalidArgumentException('ACSS schema contract could not be verified.');
        }
        return $schema;
    }

    private static function state(): array
    {
        wp_cache_delete('automatic_css_settings', 'options');
        wp_cache_delete('alloptions', 'options');
        $state = get_option('automatic_css_settings', []);
        if (!is_array($state) || strlen(wp_json_encode($state)) > 1048576) {
            throw new InvalidArgumentException('ACSS settings exceed the bounded configuration contract.');
        }
        return $state;
    }

    private static function assets(): array
    {
        $directory = wp_get_upload_dir()['basedir'] . '/automatic-css/';
        $files = [];
        foreach (['automatic.css', 'automatic-variables.css', 'automatic-tokens.css', 'automatic-custom-css.css'] as $file) {
            $path = $directory . $file;
            $files[$file] = ['exists' => is_readable($path), 'bytes' => is_readable($path) ? filesize($path) : 0,
                'sha256' => is_readable($path) ? hash_file('sha256', $path) : null];
        }
        return $files;
    }

    public static function inspect(mixed $input): array|WP_Error
    {
        $input = (array) $input;
        try {
            if (!self::canUse()) {
                throw new InvalidArgumentException('Native ACSS permissions denied.');
            }
            $schema = self::schema();
            $state = self::state();
            $revision = StyleAbilities::fingerprint($state);
            if (isset($input['expected_revision']) && !hash_equals($revision, $input['expected_revision'])) {
                return self::conflict($revision);
            }
            $mode = $input['mode'] ?? 'settings';
            if ($mode === 'recipes') {
                return self::inspectRecipes($input, $revision);
            }
            if ($mode === 'status') {
                return ['revision' => $revision, 'files' => self::assets(), 'last_attempt' => get_option('etchwp_mcp_acss_generation', null),
                    'note' => 'File existence/checksums do not prove browser cache freshness or visual correctness. Native regeneration runs only on explicit apply.'];
            }
            if ($mode === 'snapshots') {
                $items = [];
                foreach (get_option('etchwp_mcp_acss_recovery', []) as $id => $snapshot) {
                    $items[] = ['snapshot_id' => $id, 'created_gmt' => $snapshot['created_gmt'], 'revision' => StyleAbilities::fingerprint($snapshot['state']), 'generation_verified_before' => $snapshot['generation_verified_before'] ?? false];
                }
                return ['revision' => $revision, 'items' => $items];
            }
            // Unknown settings are retained for native persistence, not exported. Future
            // provider data may contain credentials and has no audited public schema.
            $visibleSchema = array_filter($schema, static fn($definition, $id): bool => ($definition['type'] ?? '') !== 'hidden' && !preg_match('/(?:^|[-_])(?:licen[cs]e|password|secret|credentials?|api[-_]?key|access[-_]?token|refresh[-_]?token)(?:$|[-_])/i', $id), ARRAY_FILTER_USE_BOTH);
            $items = [];
            if (in_array($mode, ['classes', 'variables'], true)) {
                [$classes, $variables] = StyleOwnership::catalogue();
                foreach (array_keys($mode === 'classes' ? $classes : $variables) as $id) {
                    $items[] = ['id' => $mode === 'variables' ? '--' . ltrim($id, '-') : $id, 'ownership' => 'Automatic.css', 'availability' => 'Catalogue includes current generated and potential framework entries; inspect configuration/status for active output.'];
                }
            } else {
                foreach ($visibleSchema as $id => $definition) {
                    $items[] = ['id' => $id, 'value' => $state[$id] ?? null, 'schema' => $definition];
                }
            }
            $items = array_values(array_filter($items, static fn(array $item): bool => (!isset($input['id']) || $item['id'] === $input['id']) && (!isset($input['search']) || stripos(wp_json_encode($item), $input['search']) !== false)));
            $page = $input['page'] ?? 1;
            if ($mode === 'raw') {
                $bytes = wp_json_encode(['settings' => array_intersect_key($state, $visibleSchema), 'schema' => $visibleSchema, 'omitted_setting_count' => count(array_diff_key($state, $visibleSchema)), 'scope' => 'Audited editable design settings only. Unknown/internal values are preserved but never exported.']);
                return ['revision' => $revision, 'encoding' => 'base64', 'content' => base64_encode(substr($bytes, ($page - 1) * 32768, 32768)), 'has_more' => strlen($bytes) > $page * 32768, 'sha256' => hash('sha256', $bytes)];
            }
            $slice = array_slice($items, ($page - 1) * 25, 25);
            if (strlen(wp_json_encode($slice)) > 131072) {
                throw new InvalidArgumentException('ACSS records exceed 128 KiB; select id or use raw chunks. No data was truncated.');
            }
            return ['revision' => $revision, 'items' => $slice, 'page' => $page, 'per_page' => 25, 'total' => count($items), 'has_more' => count($items) > $page * 25];
        } catch (\Throwable $error) {
            return new WP_Error('etchwp_mcp_acss_read', $error instanceof InvalidArgumentException ? $error->getMessage() : 'ACSS native read failed. Inspect compatibility and native dashboard.');
        }
    }

    private static function recipes(): array
    {
        if (!is_callable([API::class, 'get_all_recipes'])) {
            throw new InvalidArgumentException('Native ACSS recipe API is unavailable; other ACSS modes remain available.');
        }
        $recipes = API::get_all_recipes();
        if (!is_array($recipes) || count($recipes) > 10000 || strlen(wp_json_encode($recipes)) > 8388608) {
            throw new InvalidArgumentException('Native recipe catalogue exceeds its verified 10000-entry/8 MiB contract.');
        }
        foreach ($recipes as $id => $source) {
            if (!is_string($id) || strlen($id) > 200 || !is_string($source)) {
                throw new InvalidArgumentException('Native recipe representations must be named expansion strings.');
            }
        }
        return $recipes;
    }

    private static function inspectRecipes(array $input, string $revision): array
    {
        $recipes = self::recipes();
        if (isset($input['id'])) {
            $source = $recipes[$input['id']] ?? null;
            if ($source === null) {
                throw new InvalidArgumentException('Native recipe ID does not exist.');
            }
            $item = ['id' => $input['id'], 'expansion' => $source, 'recipe_sha256' => hash('sha256', $source), 'contains_root_placeholder' => str_contains($source, '%root%'), 'source' => 'Automatic_CSS\\API::get_all_recipes'];
            $result = NativeResource::document($item, array_replace($input, ['mode' => !empty($input['raw']) ? 'raw' : 'document']));
            $result['recipe_document_revision'] = $result['revision'];
            $result['revision'] = $revision;
            return $result;
        }
        $items = [];
        foreach ($recipes as $id => $source) {
            if (!isset($input['search']) || stripos($id . ' ' . $source, $input['search']) !== false) {
                $items[] = ['id' => $id, 'bytes' => strlen($source), 'recipe_sha256' => hash('sha256', $source), 'contains_root_placeholder' => str_contains($source, '%root%')];
            }
        }
        $page = $input['page'] ?? 1;
        return ['revision' => $revision, 'items' => array_slice($items, ($page - 1) * 25, 25), 'total' => count($items), 'has_more' => count($items) > $page * 25, 'page' => $page, 'per_page' => 25, 'application' => 'Inspect a recipe ID, review its expansion and SHA256, then apply-recipes with explicit CSS placement. Native snippets may require editing; no script/HTML execution is provided.'];
    }

    private static function recipePatch(array $requests, array $before): array
    {
        if (!$requests || count($requests) > 25) {
            throw new InvalidArgumentException('Apply 1–25 reviewed recipes per native SCSS update.');
        }
        $catalogue = self::recipes();
        $css = $before['custom-global-css'] ?? '';
        if (!is_string($css)) {
            throw new InvalidArgumentException('Existing native custom SCSS is not a verified string.');
        }
        foreach ($requests as $request) {
            $source = $catalogue[$request['id']] ?? null;
            if (!is_string($source) || !hash_equals(hash('sha256', $source), $request['sha256'] ?? '')) {
                throw new InvalidArgumentException('Native recipe is missing or changed. Reinspect and review its current SHA256.');
            }
            $format = $request['format'] ?? '';
            $selector = $request['selector'] ?? '';
            $property = $request['property'] ?? '';
            $root = str_contains($source, '%root%');
            if (!in_array($format, ['declarations', 'rules', 'value'], true) || $root && $format !== 'rules' || $format !== 'value' && $property !== '') {
                throw new InvalidArgumentException('Choose explicit recipe placement: declarations/rules/value. Root placeholders require rules; property is only for value snippets.');
            }
            if ($format !== 'rules' || $root) {
                CssValidator::selector($selector);
            } elseif ($selector !== '') {
                throw new InvalidArgumentException('A complete rules recipe without a root placeholder does not consume a selector. Review its global selectors.');
            }
            $code = $source;
            if ($format === 'declarations') {
                $code = $selector . " {\n" . $source . "\n}";
            } elseif ($format === 'value') {
                if (!preg_match('/\A(?:--[a-zA-Z_][a-zA-Z0-9_-]*|-?[a-zA-Z][a-zA-Z-]*)\z/', $property)) {
                    throw new InvalidArgumentException('Value snippets require a plain CSS property/custom-property identifier.');
                }
                $code = $selector . " {\n" . $property . ': ' . $source . ";\n}";
            } elseif ($root) {
                $code = str_replace('%root%', $selector, $source);
            }
            $inspection = CssValidator::inspectionText($code);
            if (str_contains($code, '</') || str_contains($code, '<?') || preg_match('/(?:javascript|vbscript|file|filesystem)\s*:|expression\s*\(|(?:-moz-binding|behavior)\s*:/i', $inspection) || preg_match('/%[a-zA-Z][a-zA-Z0-9_-]*%|@slot@|\[breakpoint-[^]]+\]/', $code)) {
                throw new InvalidArgumentException('Recipe contains unsafe content or unresolved editor placeholders. Use a reviewed CSS/SCSS expansion only.');
            }
            $marker = '/* etchwp-mcp recipe ' . hash('sha256', wp_json_encode([$request['id'], $request['sha256'], $format, $selector, $property])) . ' */';
            if (str_contains($css, $marker)) {
                throw new InvalidArgumentException('This exact recipe placement is already present. Inspect native custom-global-css to edit or remove it.');
            }
            $css .= "\n" . $marker . "\n" . $code . "\n";
            if (strlen($css) > 262144) {
                throw new InvalidArgumentException('Combined native custom SCSS exceeds 256 KiB.');
            }
        }
        return ['custom-global-css' => $css];
    }

    private static function validate(array $values, array $schema, array $patch): array
    {
        foreach ($patch as $id => $value) {
            if (!isset($schema[$id]) || ($schema[$id]['type'] ?? '') === 'hidden') {
                throw new InvalidArgumentException('Unknown or internal ACSS setting: ' . $id); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception is internal validation data, not HTML output; escape at the rendering boundary.
            }
            if (!is_null($value) && !is_scalar($value) || is_string($value) && strlen($value) > 262144) {
                throw new InvalidArgumentException('Supported ACSS settings use bounded scalar values.');
            }
            $type = $schema[$id]['type'] ?? '';
            if ($type === 'color' && $value !== '' && $value !== null && (!is_string($value) || !preg_match('/\A#[a-fA-F0-9]{6}\z/', $value))) {
                throw new InvalidArgumentException('Native ACSS color settings require six-digit hex colors.');
            }
            if ($type === 'toggle' && !in_array($value, ['on', 'off'], true)) {
                throw new InvalidArgumentException('ACSS toggle values are on/off.');
            }
            if (in_array($type, ['number', 'px', 'rem', 'percent'], true) && $value !== '' && $value !== null) {
                if (!is_numeric($value)) {
                    throw new InvalidArgumentException('ACSS numeric setting requires a number.');
                }
                $range = $schema[$id]['validation'] ?? [];
                if (isset($range['min']) && $value < $range['min'] || isset($range['max']) && $value > $range['max']) {
                    throw new InvalidArgumentException('ACSS numeric value is outside its native range.');
                }
            }
            if ($type === 'select' && isset($schema[$id]['options']) && !in_array($value, $schema[$id]['options'], true)) {
                throw new InvalidArgumentException('ACSS select value is outside native options.');
            }
            if ($id === 'custom-global-css') {
                if (!is_string($value) || str_contains($value, '</') || str_contains($value, '<?') || preg_match('/(?:javascript|vbscript)\s*:/i', CssValidator::inspectionText($value))) {
                    throw new InvalidArgumentException('Unsafe native custom CSS/SCSS.');
                }
            }
        }
        // This private validator was audited as pure except diagnostic logging. Only this
        // exact native method body is callable; no user-controlled PHP/reflection target.
        $method = new \ReflectionMethod(Database_Settings::class, 'get_validated_setting');
        $source = file($method->getFileName());
        $body = implode('', array_slice($source, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
        if (!hash_equals(self::VALIDATOR_HASH, hash('sha256', $body)) || $method->getNumberOfParameters() !== 4) {
            throw new InvalidArgumentException('The pure native ACSS validation contract changed. Writes/dry runs are refused until audited; reads/other abilities remain available.');
        }
        $normalized = [];
        foreach ($schema as $id => $definition) {
            $normalized[$id] = $method->invoke(Database_Settings::get_instance(), $id, $values, $definition, $definition['default'] ?? null);
        }
        return $normalized;
    }

    public static function manage(mixed $input): array|WP_Error
    {
        return MutationGuard::run('AcssAbilities:manage', static fn() => self::manageLocked($input));
    }

    private static function manageLocked(mixed $input): array|WP_Error
    {
        $input = (array) $input;
        $snapshotId = null;
        $dispatched = false;
        $writtenState = null;
        $before = null;
        $beforeFiles = [];
        $baselineVerified = false;
        try {
            if (!self::canUse() || empty($input['acknowledge_global_effect']) || strlen(wp_json_encode($input)) > 1048576) {
                throw new InvalidArgumentException('ACSS writes require native global permissions, acknowledgement and bounded input.');
            }
            $schema = self::schema();
            $before = self::state();
            $beforeFiles = self::assets();
            $lastStatus = get_option('etchwp_mcp_acss_generation', []);
            $lastVerified = !empty($lastStatus['generation_verified']) ? $lastStatus : ($lastStatus['recovery'] ?? []);
            $baselineVerified = !empty($lastVerified['generation_verified']) && ($lastVerified['revision'] ?? '') === StyleAbilities::fingerprint($before) && ($lastVerified['files'] ?? null) === $beforeFiles;
            if (!hash_equals(StyleAbilities::fingerprint($before), $input['expected_revision'])) {
                return self::conflict(StyleAbilities::fingerprint($before));
            }
            $patch = $input['settings'] ?? [];
            if ($input['action'] === 'apply-recipes') {
                if ($patch || isset($input['snapshot_id'])) {
                    throw new InvalidArgumentException('Recipe application cannot be mixed with settings patches or snapshot restoration.');
                }
                $patch = self::recipePatch($input['recipes'] ?? [], $before);
            } elseif (isset($input['recipes'])) {
                throw new InvalidArgumentException('Recipe batches require action apply-recipes.');
            }

            if ($input['action'] === 'restore') {
                $snapshot = get_option('etchwp_mcp_acss_recovery', [])[$input['snapshot_id'] ?? ''] ?? null;
                if (!$snapshot) {
                    throw new InvalidArgumentException('ACSS recovery snapshot not found.');
                }
                $patch = array_diff_key(array_intersect_key($snapshot['state'], $schema), array_filter($schema, static fn($definition): bool => ($definition['type'] ?? '') === 'hidden'));
            }
            if ($input['action'] === 'regenerate' && $patch) {
                throw new InvalidArgumentException('Regenerate accepts no settings patch.');
            }
            $patch = array_filter($patch, static fn($value, $key): bool => !array_key_exists($key, $before) || $before[$key] !== $value, ARRAY_FILTER_USE_BOTH);
            $proposed = array_replace($before, $patch);
            $normalized = self::validate($proposed, $schema, $patch);
            foreach ($before as $key => $value) {
                if (array_key_exists($key, $normalized) && !array_key_exists($key, $patch) && $normalized[$key] !== $value) {
                    throw new InvalidArgumentException('Native validation would alter unrelated setting ' . $key . '; inspect native configuration before saving.');
                }
            }
            $changes = [];
            foreach ($patch as $key => $value) {
                if (($before[$key] ?? null) !== ($normalized[$key] ?? null)) {
                    $changes[] = $key;
                }
            }
            if (!empty($input['dry_run'])) {
                return ['dry_run' => true, 'changed' => false, 'would_change' => $changes, 'revision' => StyleAbilities::fingerprint($before),
                    'validation' => 'Native pure setting validation and bridge schema checks passed. SCSS compilation/generation occurs only on apply; dry run does not promise compilation success.'];
            }
            if (!hash_equals(StyleAbilities::fingerprint(self::state()), $input['expected_revision'])) {
                return self::conflict(StyleAbilities::fingerprint(self::state()));
            }
            $snapshots = get_option('etchwp_mcp_acss_recovery', []);
            $snapshotId = 'acss-' . bin2hex(random_bytes(8));
            $snapshots[$snapshotId] = ['state' => $before, 'files' => $beforeFiles, 'generation_verified_before' => $baselineVerified, 'created_gmt' => gmdate('c')];
            if (!update_option('etchwp_mcp_acss_recovery', array_slice($snapshots, -5, null, true), false)) {
                throw new InvalidArgumentException('Could not retain ACSS recovery state. No native save dispatched.');
            }
            $unknown = array_diff_key($before, $schema);
            $preserve = static function ($new) use ($unknown, &$writtenState): array {
                $writtenState = array_replace($unknown, $new);
                return $writtenState;
            };
            add_filter('pre_update_option_automatic_css_settings', $preserve, PHP_INT_MAX);
            try {
                MutationGuard::check();
                $dispatched = true;
                if (isset($patch['custom-global-css'])) {
                    if (!is_callable([\Automatic_CSS\Helpers\Global_Css_Trust::class, 'record_save'])) {
                        throw new InvalidArgumentException('Native SCSS import trust capability is unavailable.');
                    }
                    // MCP imports always use native confined compilation, even for trusted admins.
                    \Automatic_CSS\Helpers\Global_Css_Trust::record_save((string) ($before['custom-global-css'] ?? ''), (string) $patch['custom-global-css'], false);
                }
                if (array_intersect_key(API::get_settings(), $schema) !== array_intersect_key($before, $schema)) {
                    throw new InvalidArgumentException('Native ACSS request cache changed; retry from a fresh inspection.');
                }
                $native = $patch ? API::update_settings($patch, ['regenerate_css' => true]) : Database_Settings::get_instance()->save_settings(array_intersect_key($before, $schema), true);
            } finally {
                remove_filter('pre_update_option_automatic_css_settings', $preserve, PHP_INT_MAX);
                StyleOwnership::invalidate();
            }
            $after = self::state();
            foreach (array_diff_key($before, $schema) as $key => $value) {
                if (!array_key_exists($key, $after) || $after[$key] !== $value) {
                    throw new InvalidArgumentException('Native persistence transformed unknown ACSS data.');
                }
            }
            foreach ($patch as $key => $value) {
                if (($after[$key] ?? null) !== ($normalized[$key] ?? null)) {
                    throw new InvalidArgumentException('Native persistence transformed the requested ACSS settings.');
                }
            }
            $changes = [];
            foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
                if (($before[$key] ?? null) !== ($after[$key] ?? null)) {
                    $changes[] = $key;
                }
            }
            [$verified, $files, $handles] = self::verifyGeneration($native);
            if (!$verified) {
                throw new InvalidArgumentException('Native generation output could not be verified.');
            }
            $status = ['attempted_gmt' => gmdate('c'), 'generation_verified' => $verified, 'native_handles' => $handles, 'revision' => StyleAbilities::fingerprint($after), 'files' => $files];
            update_option('etchwp_mcp_acss_generation', $status, false);
            return $status + ['settings_saved' => $before !== $after, 'changed' => $before !== $after, 'changed_keys' => $changes, 'snapshot_id' => $snapshotId, 'applied_recipes' => $input['action'] === 'apply-recipes' ? array_map(static fn($recipe): array => array_intersect_key($recipe, array_flip(['id', 'sha256', 'format', 'selector', 'property'])), $input['recipes']) : [],
                'files' => $files, 'warnings' => $verified ? [] : ['Native generation did not return verifiable output. Settings may already be saved.'],
                'concurrency' => 'Optimistic; native settings/file generation are not a transaction. Failed apply attempts native configuration recovery and regeneration; recovery can also fail. Re-run regenerate on a fresh request for option-dependent services initialized before a setting change.'];
        } catch (\Throwable $error) {
            $recovery = ['attempted' => false, 'configuration_restored' => false, 'generation_verified' => false];
            $hooksSafe = MutationGuard::repairHooks();
            if ($dispatched && is_array($before) && $hooksSafe) {
                $recovery = self::recover($before, $writtenState, $beforeFiles, $baselineVerified);
                StyleOwnership::invalidate();
                update_option('etchwp_mcp_acss_generation', ['attempted_gmt' => gmdate('c'), 'generation_verified' => false, 'error' => 'Requested save/generation failed.', 'recovery' => $recovery], false);
            }
            if (!$hooksSafe) {
                $recovery['reason'] = 'An active outer WordPress hook prevents safe in-request recovery; inspect from a fresh request.';
            }
            return new WP_Error(
                'etchwp_mcp_acss_change',
                $dispatched ? 'Native ACSS save/generation failed. Automatic recovery was evaluated; inspect recovery outcomes and current state before retrying.' : ($error instanceof InvalidArgumentException ? $error->getMessage() : 'Native ACSS validation failed; no save dispatched.'),
                ['snapshot_id' => $snapshotId, 'save_dispatched' => $dispatched, 'recovery' => $recovery, 'reason' => $error instanceof InvalidArgumentException ? $error->getMessage() : get_class($error)]
            );
        }
    }

    private static function verifyGeneration(mixed $native): array
    {
        $files = self::assets();
        $handles = is_array($native) ? ($native['generated_files'] ?? []) : [];
        $map = ['automaticcss-core' => 'automatic.css', 'automaticcss-variables' => 'automatic-variables.css', 'automaticcss-tokens' => 'automatic-tokens.css', 'automaticcss-custom' => 'automatic-custom-css.css'];
        $verified = is_array($handles) && (bool) array_intersect($handles, array_keys($map));
        foreach (is_array($handles) ? $handles : [] as $handle) {
            if (isset($map[$handle]) && !$files[$map[$handle]]['exists']) {
                $verified = false;
            }
        }
        return [$verified, $files, $handles];
    }

    private static function recover(array $before, ?array $writtenState, array $files, bool $baselineVerified): array
    {
        $result = ['attempted' => false, 'configuration_restored' => false, 'generation_verified' => false,
            'previous_output_present' => !empty($files['automatic.css']['exists']), 'previous_configuration_verified' => $baselineVerified, 'note' => 'Best effort native compensation, not a transaction or file rollback.'];
        $preserve = null;
        try {
            MutationGuard::check();
            $current = self::state();
            if ($current !== $before && ($writtenState === null || $current !== $writtenState)) {
                return $result + ['reason' => 'Current configuration differs from the observed native write. Recovery refused to overwrite a potentially newer external change.'];
            }
            $schema = self::schema();
            $values = array_intersect_key($before, $schema);
            // Preserve unknown native configuration through the same native save API.
            $unknown = array_diff_key($before, $schema);
            $preserve = static fn($new): array => array_replace($before, $new);
            add_filter('pre_update_option_automatic_css_settings', $preserve, PHP_INT_MAX);
            if (is_callable([\Automatic_CSS\Helpers\Global_Css_Trust::class, 'record_save'])) {
                \Automatic_CSS\Helpers\Global_Css_Trust::record_save((string) ($current['custom-global-css'] ?? ''), (string) ($before['custom-global-css'] ?? ''), false);
            }
            $result['attempted'] = true;
            $native = Database_Settings::get_instance()->save_settings($values, true);
            $result['configuration_restored'] = self::state() === $before;
            [$verified, $generated] = self::verifyGeneration($native);
            $result['generation_verified'] = $verified && $result['configuration_restored'];
            $result['files'] = $generated;
            $result['revision'] = StyleAbilities::fingerprint(self::state());
        } catch (\Throwable $error) {
            MutationGuard::repairHooks();
            try {
                $result['configuration_restored'] = self::state() === $before;
            } catch (\Throwable $ignored) {
                $result['configuration_restored'] = false;
            }
            $result['reason'] = 'Native recovery failed or its output could not be verified. Inspect configuration/files and use the retained snapshot from a fresh request.';
        } finally {
            if ($preserve !== null) {
                remove_filter('pre_update_option_automatic_css_settings', $preserve, PHP_INT_MAX);
            }
            StyleOwnership::invalidate();
        }
        return $result;
    }

    private static function conflict(string $revision): WP_Error
    {
        return new WP_Error('etchwp_mcp_revision_conflict', 'ACSS configuration changed; inspect and rebase.', ['status' => 409, 'current_revision' => $revision]);
    }
}
