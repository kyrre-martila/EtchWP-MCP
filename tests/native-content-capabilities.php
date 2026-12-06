<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function contentCapabilityCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo 'PASS native content capabilities ' . $message . PHP_EOL;
}
register_post_type('club_cap_record', ['public' => false, 'show_in_rest' => true, 'rest_base' => 'club-cap-records', 'capability_type' => ['club_cap_record', 'club_cap_records'], 'map_meta_cap' => true, 'supports' => ['title', 'editor']]);
$id = wp_insert_post(['post_type' => 'club_cap_record', 'post_status' => 'draft', 'post_title' => 'Capability fixture']);
$userId = wp_insert_user(['user_login' => 'caps_' . wp_generate_uuid4(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
$user = get_user_by('id', $userId);
foreach (['edit_club_cap_records', 'edit_others_club_cap_records', 'publish_club_cap_records', 'delete_club_cap_records'] as $capability) {
    $user->add_cap($capability);
}
rest_get_server();
wp_set_current_user($userId);
contentCapabilityCheck(!current_user_can('edit_posts') && current_user_can('edit_post', $id), 'Custom content editor has native object permission without core edit_posts');
$read = wp_get_ability('etchwp-mcp/inspect-content');
$write = wp_get_ability('etchwp-mcp/manage-content');
$before = $read->execute(['post_type' => 'club_cap_record', 'id' => $id]);
contentCapabilityCheck(!is_wp_error($before) && $before['values'] === null, 'Native custom capability permits inspection without bypassing optional Etch field permission');
$result = $write->execute(['post_type' => 'club_cap_record', 'id' => $id, 'action' => 'update', 'expected_revision' => $before['revision'], 'fields' => ['title' => 'Native capability update']]);
contentCapabilityCheck(!is_wp_error($result) && get_post($id)->post_title === 'Native capability update', 'Native custom capability permits authorized content update');
$before = $read->execute(['post_type' => 'club_cap_record', 'id' => $id]);
$result = $write->execute(['post_type' => 'club_cap_record', 'id' => $id, 'action' => 'values', 'expected_revision' => $before['revision'], 'values' => ['anything' => 'value']]);
contentCapabilityCheck(is_wp_error($result), 'Optional Etch field writes retain their separate native permission boundary');
contentCapabilityCheck(is_wp_error($read->execute(['post_type' => 'post'])), 'Custom content capability cannot inspect unrelated core posts');
$user->remove_cap('edit_club_cap_records');
wp_set_current_user(0);
wp_set_current_user($userId);
contentCapabilityCheck(is_wp_error($read->execute(['post_type' => 'club_cap_record', 'id' => $id])), 'Revoked custom capability is enforced immediately');
wp_set_current_user(0);
contentCapabilityCheck(is_wp_error($read->execute(['post_type' => 'club_cap_record', 'id' => $id])), 'Anonymous inspection remains denied');
wp_set_current_user(1);
wp_delete_post($id, true);
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user($userId);
