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
$read = wp_get_ability('etchwp-mcp/inspect-cms');
$write = wp_get_ability('etchwp-mcp/manage-cms');
$assignmentTargetId = wp_insert_post(['post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Assignment target']);
$other = wp_insert_post(['post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Other assignment target']);
foreach (['post_types' => ['post'], 'post_ids' => [$assignmentTargetId]] as $scope => $values) {
    foreach (['isIn', 'isNotIn'] as $op) {
        $before = $read->execute(['kind' => 'field-groups']);
        $group = $write->execute(['kind' => 'field-groups', 'action' => 'create', 'expected_revision' => $before['revision'], 'acknowledge_global_effect' => true, 'fields' => ['label' => 'Assignment ' . $scope . $op, 'fields' => [['key' => 'assignment_' . $scope . $op, 'label' => 'Value', 'type' => 'text']], 'assigned_to' => ['op' => $op, $scope => $values]]]);
        settingsCheck(!is_wp_error($group), 'Native CMS persists ' . $scope . ' ' . $op);
        $target = $scope === 'post_ids' && $op === 'isNotIn' ? $other : $assignmentTargetId;
        $response = \EtchWpMcp\NativeResource::request('GET', '/etch-api/cms/post/' . $target . '/field-values');
        $found = str_contains(wp_json_encode($response), 'assignment_' . $scope . $op);
        settingsCheck($found === !($scope === 'post_types' && $op === 'isNotIn'), 'Native field-value applicability matches ' . $scope . ' ' . $op);
    }
}
$before = $read->execute(['kind' => 'field-groups']);
$invalid = $write->execute(['kind' => 'field-groups', 'action' => 'create', 'expected_revision' => $before['revision'], 'acknowledge_global_effect' => true, 'fields' => ['label' => 'Unimplemented taxonomy assignment', 'fields' => [], 'assigned_to' => ['op' => 'isIn', 'taxonomies' => ['category']]]]);
settingsCheck(is_wp_error($invalid), 'Unimplemented native taxonomy applicability fails safely');
$before = $read->execute(['kind' => 'field-groups']);
$guardedKey = 'guarded_' . substr(md5(wp_generate_uuid4()), 0, 12);
$group = $write->execute(['kind' => 'field-groups', 'action' => 'create', 'expected_revision' => $before['revision'], 'acknowledge_global_effect' => true, 'fields' => ['label' => 'Metadata permission', 'fields' => [['key' => $guardedKey, 'label' => 'Guarded value', 'type' => 'text']], 'assigned_to' => ['op' => 'isIn', 'post_types' => ['post']]]]);
settingsCheck(!is_wp_error($group), 'Guarded field fixture uses native field group');
register_post_meta('post', $guardedKey, ['type' => 'string', 'single' => true, 'auth_callback' => '__return_false']);
$contentRead = wp_get_ability('etchwp-mcp/inspect-content');
$contentWrite = wp_get_ability('etchwp-mcp/manage-content');
$state = $contentRead->execute(['post_type' => 'post', 'id' => $assignmentTargetId]);
foreach ([true, false] as $dryRun) {
    $denied = $contentWrite->execute(['post_type' => 'post', 'id' => $assignmentTargetId, 'action' => 'values', 'expected_revision' => $state['revision'], 'dry_run' => $dryRun, 'values' => [$guardedKey => 'forbidden']]);
    settingsCheck(is_wp_error($denied) && get_post_meta($assignmentTargetId, $guardedKey, true) === '', 'Provider metadata authorization applies before ' . ($dryRun ? 'dry run' : 'persistence'));
}
