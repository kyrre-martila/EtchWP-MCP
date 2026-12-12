<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;
use WP_Error;

/** Native Etch preferences and front-page assignments. */
final class SettingsAbilities
{
    private const KEYS = ['remove_wp_default_styles_and_scripts', 'partial_class_fix', 'component_editor_redesign', 'overwrite_on_paste', 'component_instance_inputs_redesign', 'enable_asset_manager', 'load_wp_api_script', 'lazy_structure_tree', 'remove_woocommerce_styles', 'enable_woocommerce_integration'];

    public static function register(): void
    {
        NativeResource::register('settings', array_replace(NativeResource::common(), ['scope' => ['type' => 'string', 'enum' => ['preferences', 'wordpress']]]), 'Inspect and update verified non-sensitive Etch boolean preferences. Actions update/restore. Failed batches attempt native compensation and independently report recovery. Snapshots contain only permitted preferences. Global acknowledgement required. scope wordpress is limited to native front/posts-page assignments and posts per page with recovery.', [self::class, 'inspect'], [self::class, 'manage'], [self::class, 'canAccess']);
    }

    public static function canAccess(mixed $input): bool
    {
        return ((((array) $input)['scope'] ?? '') === 'wordpress') ? is_user_logged_in() && current_user_can('manage_options') : StyleAbilities::canWrite();
    }

    private static function state(): array
    {
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('etch_settings', 'options');
        $state = [];
        foreach (self::KEYS as $key) {
            $state[$key] = NativeResource::request('GET', '/etch-api/settings/' . $key);
        }
        return $state;
    }

    public static function inspect(mixed $input): array|WP_Error
    {
        try {
            if ((((array) $input)['scope'] ?? '') === 'wordpress') {
                return CoreSettings::inspect((array) $input);
            }
            if (!in_array(((array) $input)['scope'] ?? 'preferences', ['preferences', 'wordpress'], true)) {
                throw new InvalidArgumentException('Unsupported settings scope.');
            }
            return NativeResource::document(self::state(), (array) $input);
        } catch (\Throwable $error) {
            return NativeResource::failure($error, null, false);
        }
    }

    public static function manage(mixed $input): array|WP_Error
    {
        $input = (array) $input;
        if (($input['scope'] ?? '') === 'wordpress') {
            return CoreSettings::manage($input);
        }
        if (!in_array($input['scope'] ?? 'preferences', ['preferences', 'wordpress'], true)) {
            return new WP_Error('etchwp_mcp_invalid_scope', 'Unsupported settings scope.');
        }
        $snapshot = null;
        $dispatched = false;
        $attempted = [];
        try {
            if (empty($input['acknowledge_global_effect']) || !in_array($input['action'] ?? '', ['update', 'restore'], true)) {
                throw new InvalidArgumentException('Choose update/restore and acknowledge_global_effect.');
            }
            $before = self::state();
            NativeResource::expect($before, $input);
            $fields = $input['action'] === 'restore' ? NativeResource::restore('settings', $input['snapshot_id'] ?? '', 'preferences') : ($input['fields'] ?? []);
            if (!$fields || array_diff(array_keys($fields), self::KEYS)) {
                throw new InvalidArgumentException('Only documented non-sensitive preference keys may be changed.');
            }
            foreach ($fields as $key => $value) {
                if (!is_bool($value)) {
                    throw new InvalidArgumentException('Native preferences require boolean values.');
                }
                NativeResource::prepare('PUT', '/etch-api/settings/' . $key, ['value' => $value]);
            }
            $after = array_replace($before, $fields);
            if (!empty($input['dry_run']) || $after === $before) {
                return ['changed' => false, 'would_change' => $after !== $before, 'revision' => NativeResource::revision($before)];
            }
            $snapshot = NativeResource::snapshot('settings', 'preferences', $before);
            NativeResource::expect(self::state(), $input);
            foreach ($fields as $key => $value) {
                NativeResource::expect(self::state(), ['expected_revision' => NativeResource::revision($progress ?? $before)]);
                $attempted[$key] = $value;
                $dispatched = true;
                NativeResource::request('PUT', '/etch-api/settings/' . $key, ['value' => $value]);
                $progress = array_replace($progress ?? $before, [$key => $value]);
            }
            $actual = self::state();
            if ($actual !== $after) {
                throw new InvalidArgumentException('Native preference save was transformed. Inspect and recover explicitly.');
            }
            return ['changed' => true, 'revision' => NativeResource::revision($actual), 'snapshot_id' => $snapshot, 'changed_keys' => array_keys(array_diff_assoc($after, $before))];
        } catch (\Throwable $error) {
            $failure = NativeResource::failure($error, $snapshot, $dispatched);
            if ($dispatched) {
                $data = $failure->get_error_data();
                $data['recovery'] = self::recover($before, $attempted);
                $failure->add_data($data);
            }
            return $failure;
        }
    }

    /** Compensate only attempted keys still matching this operation's desired value. */
    private static function recover(array $before, array $attempted): array
    {
        $outcome = ['attempted' => true, 'verified' => false, 'restored_keys' => [], 'conflicting_keys' => [], 'failed_keys' => []];
        try {
            MutationGuard::repairHooks();
            foreach ($attempted as $key => $desired) {
                try {
                    $actual = self::state();
                    if ($actual[$key] === $before[$key]) {
                        continue;
                    }
                    if ($actual[$key] !== $desired) {
                        $outcome['conflicting_keys'][] = $key;
                        continue;
                    }
                    MutationGuard::check();
                    NativeResource::expect(self::state(), ['expected_revision' => NativeResource::revision($actual)]);
                    NativeResource::request('PUT', '/etch-api/settings/' . $key, ['value' => $before[$key]]);
                    $outcome['restored_keys'][] = $key;
                } catch (\Throwable $error) {
                    MutationGuard::repairHooks();
                    $outcome['failed_keys'][] = $key;
                }
            }
            $actual = self::state();
            $outcome['selected_fields_verified'] = array_intersect_key($actual, $attempted) === array_intersect_key($before, $attempted);
            $outcome['unrelated_changed'] = array_keys(array_diff_assoc(array_diff_key($actual, $attempted), array_diff_key($before, $attempted)));
            $outcome['verified'] = $actual === $before;
        } catch (\Throwable $error) {
            MutationGuard::repairHooks();
            $outcome['verification_failed'] = true;
        }
        return $outcome;
    }
}
