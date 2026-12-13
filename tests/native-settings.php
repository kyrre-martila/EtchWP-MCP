<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function settingsCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "PASS native settings $message\n";
}
$read = wp_get_ability('etchwp-mcp/inspect-settings');
$write = wp_get_ability('etchwp-mcp/manage-settings');
$before = $read->execute([]);
settingsCheck(!is_wp_error($before) && !isset($before['document']['ai_api_key']), 'Only non-sensitive preferences are inspected');
$input = ['action' => 'update', 'expected_revision' => $before['revision'], 'acknowledge_global_effect' => true, 'fields' => ['lazy_structure_tree' => !$before['document']['lazy_structure_tree']]];
$dry = $write->execute($input + ['dry_run' => true]);
settingsCheck(!is_wp_error($dry) && $read->execute([])['revision'] === $before['revision'], 'Dry run leaves native settings unchanged');
$bad = $input;
$bad['fields'] = ['ai_api_key' => 'secret'];
settingsCheck(is_wp_error($write->execute($bad)), 'Secret and unknown preference mutations are rejected');
$saved = $write->execute($input);
settingsCheck(!is_wp_error($saved) && $saved['changed'], 'Native route persists a permitted preference');
settingsCheck(is_wp_error($write->execute($input)), 'Stale preference revisions conflict');
$restored = $write->execute(['action' => 'restore', 'expected_revision' => $saved['revision'], 'snapshot_id' => $saved['snapshot_id'], 'acknowledge_global_effect' => true]);
settingsCheck(!is_wp_error($restored) && $read->execute([])['revision'] === $before['revision'], 'Explicit native recovery restores preferences');
$two = ['lazy_structure_tree' => !$before['document']['lazy_structure_tree'], 'overwrite_on_paste' => !$before['document']['overwrite_on_paste']];
$batch = ['action' => 'update', 'expected_revision' => $before['revision'], 'acknowledge_global_effect' => true, 'fields' => $two];
$puts = 0;
$once = static function ($result, $server, $request) use (&$puts) {
    if ($request->get_method() === 'PUT' && str_starts_with($request->get_route(), '/etch-api/settings/') && ++$puts === 2) {
        return new WP_Error('injected', 'Injected later-key failure');
    }
    return $result;
};
add_filter('rest_pre_dispatch', $once, 10, 3);
$failed = $write->execute($batch);
remove_filter('rest_pre_dispatch', $once);
settingsCheck(is_wp_error($failed) && $failed->get_error_data()['recovery']['verified'] && $read->execute([])['revision'] === $before['revision'], 'Later-key dispatch failure automatically restores and verifies previous preferences');
settingsCheck($failed->get_error_data()['snapshot_id'] !== null && $failed->get_error_data()['save_dispatched'], 'Automatic compensation retains explicit recovery snapshot and dispatch outcome');
$puts = 0;
$blocked = static function ($result, $server, $request) use (&$puts) {
    if ($request->get_method() === 'PUT' && str_starts_with($request->get_route(), '/etch-api/settings/') && ++$puts >= 2) {
        return new WP_Error('injected', 'Injected persistent native failure');
    }
    return $result;
};
add_filter('rest_pre_dispatch', $blocked, 10, 3);
$failed = $write->execute($batch);
remove_filter('rest_pre_dispatch', $blocked);
settingsCheck(is_wp_error($failed) && !$failed->get_error_data()['recovery']['verified'] && $failed->get_error_data()['recovery']['failed_keys'] === ['lazy_structure_tree'], 'Persistent native failure reports failed automatic recovery without claiming rollback');
$current = $read->execute([]);
$restore = $write->execute(['action' => 'restore', 'expected_revision' => $current['revision'], 'snapshot_id' => $failed->get_error_data()['snapshot_id'], 'acknowledge_global_effect' => true]);
settingsCheck(!is_wp_error($restore) && $read->execute([])['revision'] === $before['revision'], 'Explicit snapshot restoration remains available after failed compensation');
$changed = false;
$interleave = static function ($response, $handler, $request) use (&$changed, $before) {
    if (!$changed && $request->get_method() === 'PUT' && $request->get_route() === '/etch-api/settings/lazy_structure_tree') {
        $changed = true;
        // Simulate another native request committing while this request retains its option cache.
        global $wpdb;
        $native = get_option('etch_settings');
        $native['load_wp_api_script'] = !$before['document']['load_wp_api_script'];
        $wpdb->update($wpdb->options, ['option_value' => maybe_serialize($native)], ['option_name' => 'etch_settings']);
    }
    return $response;
};
add_filter('rest_request_after_callbacks', $interleave, 10, 3);
$failed = $write->execute($batch);
remove_filter('rest_request_after_callbacks', $interleave);
$current = $read->execute([]);
settingsCheck(is_wp_error($failed) && $failed->get_error_code() === 'etchwp_mcp_revision_conflict' && $current['document']['overwrite_on_paste'] === $before['document']['overwrite_on_paste'], 'Mid-batch native edit is detected before dispatching the next key');
settingsCheck($failed->get_error_data()['recovery']['selected_fields_verified'] && !$failed->get_error_data()['recovery']['verified'] && $current['document']['load_wp_api_script'] !== $before['document']['load_wp_api_script'], 'Compensation preserves concurrent unrelated preference edits and reports their effects');
$cleanup = $write->execute(['action' => 'update', 'expected_revision' => $current['revision'], 'acknowledge_global_effect' => true, 'fields' => ['load_wp_api_script' => $before['document']['load_wp_api_script']]]);
settingsCheck(!is_wp_error($cleanup) && $read->execute([])['revision'] === $before['revision'], 'Native preference cleanup restores the fixture state');
$ignore = true;
$silent = static function ($value, $old) use (&$ignore) {
    if ($ignore) {
        $ignore = false;
        return $old;
    }
    return $value;
};
add_filter('pre_update_option_etch_settings', $silent, 10, 2);
$failed = $write->execute($batch);
remove_filter('pre_update_option_etch_settings', $silent);
settingsCheck(is_wp_error($failed) && $failed->get_error_data()['recovery']['verified'] && $read->execute([])['revision'] === $before['revision'], 'Silent native persistence failure is independently detected and recovery verified');
$last = ['action' => 'update', 'expected_revision' => $before['revision'], 'acknowledge_global_effect' => true, 'fields' => ['lazy_structure_tree' => !$before['document']['lazy_structure_tree']]];
$verifyFault = false;
$verifyArmed = true;
$failRead = static function ($result, $server, $request) use (&$verifyFault, &$verifyArmed) {
    if ($verifyArmed && $request->get_method() === 'PUT' && $request->get_route() === '/etch-api/settings/lazy_structure_tree') {
        $verifyArmed = false;
        $verifyFault = true;
    } elseif ($verifyFault && $request->get_method() === 'GET' && $request->get_route() === '/etch-api/settings') {
        $verifyFault = false;
        return new WP_Error('injected', 'Injected verification read failure');
    }
    return $result;
};
add_filter('rest_pre_dispatch', $failRead, 10, 3);
$failed = $write->execute($last);
remove_filter('rest_pre_dispatch', $failRead);
settingsCheck(is_wp_error($failed) && $failed->get_error_data()['recovery']['verified'] && $read->execute([])['revision'] === $before['revision'], 'Native verification read failure triggers separately verified compensation');
wp_set_current_user(0);
settingsCheck(is_wp_error($read->execute([])) && is_wp_error($write->execute($input)), 'Anonymous preference reads and writes are denied');

wp_set_current_user(1);
$nativePreferences = rest_do_request(new WP_REST_Request('GET', '/etch-api/settings'))->get_data();
$discovered = $read->execute([]);
settingsCheck($discovered['document']['allow_font_uploads'] === $nativePreferences['allow_font_uploads'], 'Native boolean preferences are discovered from Etch without a bridge key catalogue');
$nativePreference = ['action' => 'update', 'expected_revision' => $discovered['revision'], 'acknowledge_global_effect' => true, 'fields' => ['allow_font_uploads' => !$nativePreferences['allow_font_uploads']]];
$changedPreference = $write->execute($nativePreference);
settingsCheck(!is_wp_error($changedPreference) && $read->execute([])['document']['allow_font_uploads'] === !$nativePreferences['allow_font_uploads'], 'Discovered native preference can be updated');
$restoredPreference = $write->execute(['action' => 'restore', 'expected_revision' => $changedPreference['revision'], 'snapshot_id' => $changedPreference['snapshot_id'], 'acknowledge_global_effect' => true]);
settingsCheck(!is_wp_error($restoredPreference) && $read->execute([])['document']['allow_font_uploads'] === $nativePreferences['allow_font_uploads'], 'Native preference snapshot restores the original value');

$nativeStringKey = 'mcp_fixture_string_preference';
$seed = new WP_REST_Request('PUT', '/etch-api/settings/' . $nativeStringKey);
$seed->set_header('Content-Type', 'application/json');
$seed->set_body(wp_json_encode(['value' => 'initial']));
settingsCheck(!rest_do_request($seed)->is_error(), 'Native Etch accepts an installed string preference');
$stringBefore = $read->execute([]);
$stringChange = $write->execute(['action' => 'update', 'expected_revision' => $stringBefore['revision'], 'acknowledge_global_effect' => true, 'fields' => [$nativeStringKey => 'updated']]);
settingsCheck(!is_wp_error($stringChange) && $read->execute([])['document'][$nativeStringKey] === 'updated', 'Native string preferences use the same update path');
$stringRestore = $write->execute(['action' => 'restore', 'expected_revision' => $stringChange['revision'], 'snapshot_id' => $stringChange['snapshot_id'], 'acknowledge_global_effect' => true]);
settingsCheck(!is_wp_error($stringRestore) && $read->execute([])['document'][$nativeStringKey] === 'initial', 'String preferences preserve exact snapshot recovery');
rest_do_request(new WP_REST_Request('DELETE', '/etch-api/settings/' . $nativeStringKey));
