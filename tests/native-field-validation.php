<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function fieldCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo 'PASS native field validation ' . $message . PHP_EOL;
}
$prefix = 'f' . substr(md5(wp_generate_uuid4()), 0, 8);
$definitions = [];
foreach (['date', 'time', 'select', 'radio', 'checkbox', 'boolean'] as $type) {
    $definitions[] = ['key' => $prefix . '_' . $type, 'label' => $type, 'type' => $type, 'options' => "Home : home\nAway : away"];
}
$state = wp_get_ability('etchwp-mcp/inspect-cms')->execute(['kind' => 'field-groups']);
$group = wp_get_ability('etchwp-mcp/manage-cms')->execute(['kind' => 'field-groups', 'action' => 'create', 'expected_revision' => $state['revision'], 'acknowledge_global_effect' => true, 'fields' => ['label' => 'Native validation', 'assigned_to' => ['op' => 'isIn', 'post_types' => ['post']], 'fields' => $definitions]]);
fieldCheck(!is_wp_error($group), 'Native field definitions created');
$id = wp_insert_post(['post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Field validation fixture']);
$read = wp_get_ability('etchwp-mcp/inspect-content');
$write = wp_get_ability('etchwp-mcp/manage-content');
foreach (['date' => '2026-02-30', 'time' => '25:99', 'select' => 'missing', 'radio' => 'missing', 'checkbox' => ['home', 'missing']] as $type => $value) {
    $before = $read->execute(['id' => $id]);
    $result = $write->execute(['id' => $id, 'action' => 'values', 'expected_revision' => $before['revision'], 'values' => [$prefix . '_' . $type => $value]]);
    fieldCheck(is_wp_error($result) && !metadata_exists('post', $id, $prefix . '_' . $type), 'Invalid native ' . $type . ' is rejected without persistence');
}
$valid = ['date' => '2026-02-28', 'time' => '12:30', 'select' => 'home', 'radio' => 'away', 'checkbox' => ['home', 'away'], 'boolean' => false];
foreach ($valid as $type => $value) {
    $before = $read->execute(['id' => $id]);
    $result = $write->execute(['id' => $id, 'action' => 'values', 'expected_revision' => $before['revision'], 'values' => [$prefix . '_' . $type => $value]]);
    fieldCheck(!is_wp_error($result), 'Valid native ' . $type . ' persists through native APIs');
}
$before = $read->execute(['id' => $id]);
$clearKeys = [$prefix . '_date', $prefix . '_checkbox'];
$dry = $write->execute(['id' => $id, 'action' => 'clear_values', 'expected_revision' => $before['revision'], 'keys' => $clearKeys, 'dry_run' => true]);
fieldCheck(!is_wp_error($dry) && metadata_exists('post', $id, $clearKeys[0]), 'Native field clearing dry run preserves values and ownership');
$failClear = static function ($result, $server, $request) use ($clearKeys) {
    if ($request->get_method() === 'DELETE' && str_ends_with($request->get_route(), '/field-values/' . $clearKeys[1])) {
        return new WP_Error('injected_field_delete', 'Injected native field deletion failure', ['status' => 500]);
    }
    return $result;
};
add_filter('rest_pre_dispatch', $failClear, 10, 3);
$partial = $write->execute(['id' => $id, 'action' => 'clear_values', 'expected_revision' => $before['revision'], 'keys' => $clearKeys]);
remove_filter('rest_pre_dispatch', $failClear, 10);
$partialData = is_wp_error($partial) ? $partial->get_error_data() : [];
fieldCheck(is_wp_error($partial) && ($partialData['verified_cleared_keys'] ?? []) === [$clearKeys[0]] && !empty($partialData['snapshot_id']) && metadata_exists('post', $id, $clearKeys[1]), 'Mid-batch native failure reports verified partial clearing and recovery snapshot');
$partialState = $read->execute(['id' => $id]);
$partialRecovery = $write->execute(['id' => $id, 'action' => 'update', 'expected_revision' => $partialState['revision'], 'snapshot_id' => $partialData['snapshot_id']]);
fieldCheck(!is_wp_error($partialRecovery) && get_post_meta($id, $clearKeys[0], true) === '2026-02-28', 'Native snapshot recovery restores a partially cleared batch');
$before = $read->execute(['id' => $id]);
$cleared = $write->execute(['id' => $id, 'action' => 'clear_values', 'expected_revision' => $before['revision'], 'keys' => $clearKeys]);
fieldCheck(!is_wp_error($cleared) && $cleared['cleared_keys'] === $clearKeys && !metadata_exists('post', $id, $clearKeys[0]) && !metadata_exists('post', $id, '_' . $clearKeys[1]), 'Native clearing deletes selected values and ownership markers');
fieldCheck(get_post_meta($id, $prefix . '_select', true) === 'home', 'Clearing preserves unrelated field values');
$restored = $write->execute(['id' => $id, 'action' => 'update', 'expected_revision' => $cleared['revision'], 'snapshot_id' => $cleared['snapshot_id']]);
fieldCheck(!is_wp_error($restored) && get_post_meta($id, $clearKeys[0], true) === '2026-02-28' && get_post_meta($id, $clearKeys[1], true) === ['home', 'away'], 'Snapshot recovery reapplies cleared native scalar and checkbox values');
$key = $prefix . '_select';
$before = $read->execute(['id' => $id]);
update_post_meta($id, '_' . $key, 'field_external_provider');
$result = $write->execute(['id' => $id, 'action' => 'values', 'expected_revision' => $before['revision'], 'values' => [$key => 'away']]);
fieldCheck(is_wp_error($result), 'Concurrent provider ownership change invalidates or refuses the mutation');
$before = $read->execute(['id' => $id]);
$result = $write->execute(['id' => $id, 'action' => 'values', 'expected_revision' => $before['revision'], 'values' => [$key => 'away']]);
fieldCheck(is_wp_error($result) && get_post_meta($id, '_' . $key, true) === 'field_external_provider' && get_post_meta($id, $key, true) === 'home', 'Fresh revisions cannot overwrite external provider ownership');
$result = $write->execute(['id' => $id, 'action' => 'clear_values', 'expected_revision' => $before['revision'], 'keys' => [$key]]);
fieldCheck(is_wp_error($result) && get_post_meta($id, '_' . $key, true) === 'field_external_provider', 'Native clearing cannot delete another provider ownership marker');
wp_delete_post($id, true);
