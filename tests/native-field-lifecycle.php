<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function fieldLifecycleCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo 'PASS native field lifecycle ' . $message . PHP_EOL;
}
function fieldLifecycleManage(array $input): mixed
{
    $state = wp_get_ability('etchwp-mcp/inspect-cms')->execute(['kind' => 'field-groups']);
    return wp_get_ability('etchwp-mcp/manage-cms')->execute($input + ['kind' => 'field-groups', 'expected_revision' => $state['revision'], 'acknowledge_global_effect' => true]);
}
$key = 'life_' . substr(md5(wp_generate_uuid4()), 0, 8);
$original = ['key' => $key, 'type' => 'text', 'label' => 'Lifecycle field'];
$group = fieldLifecycleManage(['action' => 'create', 'fields' => ['label' => 'Field lifecycle', 'assigned_to' => ['op' => 'isIn', 'post_types' => ['post']], 'fields' => [$original]]]);
fieldLifecycleCheck(!is_wp_error($group), 'Native group created');
$number = array_replace($original, ['type' => 'number']);
$result = fieldLifecycleManage(['action' => 'update', 'key' => $group['key'], 'fields' => ['fields' => [$number]]]);
fieldLifecycleCheck(!is_wp_error($result) && get_option('etch_cfs')[$group['key']]['fields'][0]['type'] === 'number', 'Unused unreferenced field type changes persist natively');
$id = wp_insert_post(['post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Lifecycle value fixture']);
update_post_meta($id, $key, 42);
update_post_meta($id, '_' . $key, 'etch_field_group_' . $group['key']);
$result = fieldLifecycleManage(['action' => 'update', 'key' => $group['key'], 'fields' => ['fields' => [$original]]]);
fieldLifecycleCheck(is_wp_error($result), 'Stored values protect native field type changes');
$state = wp_get_ability('etchwp-mcp/inspect-content')->execute(['id' => $id]);
$clear = wp_get_ability('etchwp-mcp/manage-content')->execute(['id' => $id, 'action' => 'clear_values', 'keys' => [$key], 'expected_revision' => $state['revision']]);
fieldLifecycleCheck(!is_wp_error($clear), 'Native clearing provides an explicit field migration path');
$result = fieldLifecycleManage(['action' => 'update', 'key' => $group['key'], 'fields' => ['fields' => [$original]]]);
fieldLifecycleCheck(!is_wp_error($result), 'Field type can change after values and ownership are explicitly reconciled');
$reference = wp_insert_post(['post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Typed field reference fixture', 'post_content' => '<!-- wp:etch/text {"content":"{this.etch.' . $key . '}"} /-->']);
$result = fieldLifecycleManage(['action' => 'update', 'key' => $group['key'], 'fields' => ['fields' => []]]);
fieldLifecycleCheck(is_wp_error($result), 'Native typed etch expressions protect field removal');
$result = fieldLifecycleManage(['action' => 'delete', 'key' => $group['key']]);
fieldLifecycleCheck(is_wp_error($result), 'Native typed etch expressions also protect group deletion');
wp_delete_post($reference, true);
$result = fieldLifecycleManage(['action' => 'update', 'key' => $group['key'], 'fields' => ['fields' => []]]);
fieldLifecycleCheck(!is_wp_error($result) && get_option('etch_cfs')[$group['key']]['fields'] === [], 'Unused unreferenced field removal persists natively');
$result = fieldLifecycleManage(['action' => 'restore', 'key' => $group['key'], 'snapshot_id' => $result['snapshot_id']]);
fieldLifecycleCheck(!is_wp_error($result) && get_option('etch_cfs')[$group['key']]['fields'][0]['key'] === $key, 'Native definition snapshot restores removed field identifiers');
wp_delete_post($id, true);
$result = fieldLifecycleManage(['action' => 'delete', 'key' => $group['key']]);
fieldLifecycleCheck(!is_wp_error($result), 'Unreferenced group deletion remains available');
