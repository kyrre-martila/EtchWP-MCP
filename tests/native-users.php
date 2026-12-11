<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);

function userCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo 'PASS native users ' . $message . PHP_EOL;
}

$mailCount = 0;
add_filter('pre_wp_mail', static function ($return) use (&$mailCount) {
    ++$mailCount;
    return true;
});
$read = wp_get_ability('etchwp-mcp/inspect-users');
$write = wp_get_ability('etchwp-mcp/manage-users');
$create = ['action' => 'create', 'fields' => ['username' => 'native-user-fixture', 'email' => 'native-user@example.test', 'first_name' => 'Test', 'last_name' => 'User']];
userCheck(!is_wp_error($write->execute($create + ['dry_run' => true])) && !username_exists('native-user-fixture'), 'Dry run');
$result = $write->execute($create);
userCheck(!is_wp_error($result) && $mailCount === 0, 'Silent creation');
$id = $result['id'];
userCheck(get_userdata($id)->roles === ['subscriber'], 'Default role');
userCheck(is_wp_error($write->execute($create)), 'Duplicate rejected');
$list = $read->execute(['search' => 'native-user-fixture']);
userCheck(!is_wp_error($list) && $list['total'] === 1, 'Search');
$before = $read->execute(['id' => $id]);
userCheck(!is_wp_error($before) && !isset($before['document']['user_pass']), 'Profile excludes password');
$update = ['action' => 'update', 'id' => $id, 'expected_revision' => $before['revision'], 'fields' => ['display_name' => 'Updated User', 'role' => 'editor']];
$result = $write->execute($update);
userCheck(!is_wp_error($result) && get_userdata($id)->display_name === 'Updated User' && in_array('editor', get_userdata($id)->roles, true), 'Profile and role update');
userCheck(is_wp_error($write->execute($update)), 'Stale revision rejected');
$restore = ['action' => 'restore', 'id' => $id, 'expected_revision' => $result['revision'], 'snapshot_id' => $result['snapshot_id']];
$restrict = static function ($roles) {
    unset($roles['editor']);
    return $roles;
};
add_filter('editable_roles', $restrict);
userCheck(is_wp_error($write->execute($restore)), 'Protected existing role cannot be restored');
userCheck(is_wp_error($write->execute(['action' => 'update', 'id' => $id, 'expected_revision' => $result['revision'], 'fields' => ['role' => 'subscriber']])), 'Protected existing role cannot be replaced');
remove_filter('editable_roles', $restrict);
userCheck(!is_wp_error($write->execute($restore + ['dry_run' => true])) && in_array('editor', get_userdata($id)->roles, true), 'Restore dry run');
userCheck(!is_wp_error($write->execute($restore)) && get_userdata($id)->roles === ['subscriber'], 'Restore profile and role');
userCheck(is_wp_error($write->execute($restore)), 'Stale restore rejected');

$before = $read->execute(['id' => $id]);
$reset = ['action' => 'reset-password', 'id' => $id, 'expected_revision' => $before['revision']];
userCheck(is_wp_error($write->execute($reset)) && $mailCount === 0, 'Reset requires opt-in');
userCheck(!is_wp_error($write->execute($reset + ['notify' => true])) && $mailCount === 1, 'Reset notification');
$delete = ['action' => 'delete', 'id' => $id, 'expected_revision' => $before['revision'], 'reassign' => 1];
userCheck(is_wp_error($write->execute($delete)), 'Delete requires confirmation');
$post = wp_insert_post(['post_title' => 'User fixture', 'post_author' => $id, 'post_status' => 'draft']);
userCheck(!is_wp_error($write->execute($delete + ['confirm_delete' => true])) && !get_userdata($id) && (int) get_post($post)->post_author === 1, 'Delete reassigns content');
wp_delete_post($post, true);

$invite = ['action' => 'create', 'notify' => true, 'fields' => ['username' => 'native-invite-fixture', 'email' => 'native-invite@example.test']];
$result = $write->execute($invite);
userCheck(!is_wp_error($result) && $mailCount === 2, 'Explicit welcome notification');
$inviteId = $result['id'];
wp_set_current_user($inviteId);
userCheck(is_wp_error($read->execute(['search' => 'admin'])), 'Subscriber cannot list users');
userCheck(is_wp_error($write->execute($create)), 'Subscriber cannot create users');
wp_set_current_user(1);
$before = $read->execute(['id' => $inviteId]);
$delete = ['action' => 'delete', 'id' => $inviteId, 'expected_revision' => $before['revision'], 'confirm_delete' => true, 'reassign' => 1];
userCheck(!is_wp_error($write->execute($delete)), 'Invitation fixture cleanup');
$before = $read->execute(['id' => 1]);
userCheck(is_wp_error($write->execute(['action' => 'update', 'id' => 1, 'expected_revision' => $before['revision'], 'fields' => ['role' => 'subscriber']])), 'Self role change denied');
userCheck(is_wp_error($write->execute(['action' => 'delete', 'id' => 1, 'expected_revision' => $before['revision'], 'confirm_delete' => true, 'reassign' => $inviteId])), 'Self deletion denied');

$noEmail = ['action' => 'create', 'fields' => ['username' => 'native-no-email-fixture']];
userCheck(is_wp_error($write->execute($noEmail + ['notify' => true])), 'Welcome requires email');
$result = $write->execute($noEmail);
userCheck(!is_wp_error($result) && $result['document']['email'] === '' && $mailCount === 2, 'Create without email');
$noEmailId = $result['id'];
userCheck(is_wp_error($write->execute(['action' => 'reset-password', 'id' => $noEmailId, 'expected_revision' => $result['revision'], 'notify' => true])), 'Reset requires email');
$second = $write->execute(['action' => 'create', 'fields' => ['username' => 'native-empty-email-fixture', 'email' => '']]);
userCheck(!is_wp_error($second) && $second['document']['email'] === '', 'Multiple users without email');
foreach ([$result, $second] as $fixture) {
    userCheck(!is_wp_error($write->execute(['action' => 'delete', 'id' => $fixture['id'], 'expected_revision' => $fixture['revision'], 'confirm_delete' => true, 'reassign' => 1])), 'Email-less fixture cleanup');
}
