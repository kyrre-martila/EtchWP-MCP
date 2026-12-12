<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function coreSettingCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo 'PASS native core settings ' . $message . PHP_EOL;
}
function coreSettingRead(): array
{
    $result = wp_get_ability('etchwp-mcp/inspect-settings')->execute(['scope' => 'wordpress']);
    if (is_wp_error($result)) {
        throw new RuntimeException($result->get_error_message() . ' ' . wp_json_encode($result->get_error_data()));
    }
    return $result;
}
function coreSettingWrite(array $fields, bool $dry = false): mixed
{
    $state = coreSettingRead();
    return wp_get_ability('etchwp-mcp/manage-settings')->execute(['scope' => 'wordpress', 'action' => 'update', 'fields' => $fields, 'expected_revision' => $state['revision'], 'acknowledge_global_effect' => true, 'dry_run' => $dry]);
}
$secretOption = 'etchwp_core_setting_secret_fixture';
$secretValue = 'fixture-private-provider-value';
register_setting('general', $secretOption, ['type' => 'string', 'show_in_rest' => true]);
update_option($secretOption, $secretValue);
$initial = coreSettingRead();
coreSettingCheck(!str_contains(wp_json_encode($initial), $secretValue), 'Provider secrets are excluded');
coreSettingCheck(count($initial['available_fields']) === 5 && !array_diff($initial['available_fields'], ['show_on_front', 'page_on_front', 'page_for_posts', 'posts_per_page', 'permalink_structure']), 'Only curated reading and permalink settings are exposed');
foreach (['title', 'description', 'timezone', 'site_logo', 'email', 'url'] as $key) {
    coreSettingCheck(is_wp_error(coreSettingWrite([$key => 'unsupported'], true)), 'Reject removed setting ' . $key);
}
foreach (['inspect-settings', 'manage-settings'] as $name) {
    coreSettingCheck(is_wp_error(wp_get_ability('etchwp-mcp/' . $name)->execute(['scope' => 'ui'])), 'Reject removed UI scope');
}
$coreFront = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'create', 'fields' => ['title' => 'Core front fixture']]);
coreSettingCheck(!is_wp_error($coreFront), 'Create front-page fixture');
coreSettingCheck(is_wp_error(coreSettingWrite(['page_on_front' => $coreFront['id']], true)), 'Reject unpublished front page');
$published = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'publish', 'id' => $coreFront['id'], 'expected_revision' => $coreFront['revision']]);
coreSettingCheck(!is_wp_error($published), 'Publish front-page fixture');
$news = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Core news fixture'], true);
coreSettingCheck(is_int($news) && $news > 0, 'Create published news fixture');
$fields = ['page_for_posts' => $news, 'show_on_front' => 'page', 'page_on_front' => $coreFront['id']];
$dry = coreSettingWrite($fields, true);
coreSettingCheck(!is_wp_error($dry) && coreSettingRead()['revision'] === $initial['revision'], 'Dry run preserves native state');
$saved = coreSettingWrite($fields);
coreSettingCheck(!is_wp_error($saved) && (int) get_option('page_on_front') === $coreFront['id'], 'Native front-page assignment persists');
coreSettingCheck(is_wp_error(coreSettingWrite(['page_on_front' => 999999999], true)), 'Reject nonexistent page');
$stale = wp_get_ability('etchwp-mcp/manage-settings')->execute(['scope' => 'wordpress', 'action' => 'update', 'fields' => ['show_on_front' => 'posts'], 'expected_revision' => $initial['revision'], 'acknowledge_global_effect' => true]);
coreSettingCheck(is_wp_error($stale), 'Reject stale revision');
$restored = wp_get_ability('etchwp-mcp/manage-settings')->execute(['scope' => 'wordpress', 'action' => 'restore', 'expected_revision' => coreSettingRead()['revision'], 'snapshot_id' => $saved['snapshot_id'], 'acknowledge_global_effect' => true]);
coreSettingCheck(!is_wp_error($restored) && coreSettingRead()['document'] === $initial['document'], 'Restore original page assignments');
$beforeFailure = coreSettingRead();
$blockPosts = static fn($value, $old) => $old;
add_filter('pre_update_option_page_for_posts', $blockPosts, 10, 2);
$failed = coreSettingWrite(['page_on_front' => $coreFront['id'], 'page_for_posts' => $news]);
remove_filter('pre_update_option_page_for_posts', $blockPosts, 10);
coreSettingCheck(is_wp_error($failed) && !empty($failed->get_error_data()['recovery']['verified']) && coreSettingRead()['document'] === $beforeFailure['document'], 'Partial native write recovers selected settings');
$external = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'External writer fixture'], true);
coreSettingCheck(is_int($external) && $external > 0, 'Create external writer fixture');
$inject = static function ($response, $handler, $request) use ($external) {
    if ($request->get_route() === '/wp/v2/settings' && $request->get_method() === 'POST') {
        update_option('page_on_front', $external);
    }
    return $response;
};
add_filter('rest_request_after_callbacks', $inject, 20, 3);
$conflict = coreSettingWrite(['page_on_front' => $coreFront['id']]);
remove_filter('rest_request_after_callbacks', $inject, 20);
coreSettingCheck(is_wp_error($conflict) && empty($conflict->get_error_data()['recovery']['verified']) && in_array('page_on_front', $conflict->get_error_data()['recovery']['conflicting_keys'] ?? [], true) && (int) get_option('page_on_front') === $external, 'Recovery preserves conflicting native writer');
coreSettingWrite(['page_on_front' => $beforeFailure['document']['page_on_front']]);
wp_delete_post($external, true);
wp_delete_post($news, true);
$shadowOption = 'etchwp_core_shadow_setting_fixture';
register_setting('general', $shadowOption, ['type' => 'string', 'show_in_rest' => ['name' => 'show_on_front']]);
update_option($shadowOption, 'private-shadow-fixture');
$shadowed = coreSettingRead();
coreSettingCheck(!in_array('show_on_front', $shadowed['available_fields'], true) && !str_contains(wp_json_encode($shadowed), 'private-shadow-fixture'), 'Ambiguous native REST aliases disable only the affected field without exposing provider data');
coreSettingCheck(is_wp_error(coreSettingWrite(['show_on_front' => 'Do not write shadow'])) && get_option($shadowOption) === 'private-shadow-fixture', 'Native provider alias collisions cannot redirect core-field writes');
unregister_setting('general', $shadowOption);
delete_option($shadowOption);
$privateError = static function (): void {
    throw new RuntimeException('private-provider-error-fixture');
};
add_filter('sanitize_option_show_on_front', $privateError);
$redacted = coreSettingWrite(['show_on_front' => 'page']);
remove_filter('sanitize_option_show_on_front', $privateError);
coreSettingCheck(is_wp_error($redacted) && !str_contains(wp_json_encode($redacted->get_error_data()), 'private-provider-error-fixture') && !str_contains($redacted->get_error_message(), 'private-provider-error-fixture'), 'Native provider exception details are redacted before MCP responses');
$server = rest_get_server();
$coreHandlers = $server->get_routes()['/wp/v2/settings'];
$server->register_route('wp/v2', '/wp/v2/settings', [['methods' => 'GET', 'callback' => static fn() => [], 'permission_callback' => '__return_true']], true);
$collision = wp_get_ability('etchwp-mcp/inspect-settings')->execute(['scope' => 'wordpress']);
coreSettingCheck(is_wp_error($collision), 'Foreign core settings route ownership fails closed');
coreSettingCheck(!is_wp_error(wp_get_ability('etchwp-mcp/inspect-settings')->execute(['scope' => 'preferences'])), 'Incompatible optional core configuration does not disable native Etch preferences');
foreach ($coreHandlers as &$coreHandler) {
    if (is_array($coreHandler) && is_array($coreHandler['methods'] ?? null)) {
        $coreHandler['methods'] = array_keys(array_filter($coreHandler['methods']));
    }
}
unset($coreHandler);
$server->register_route('wp/v2', '/wp/v2/settings', $coreHandlers, true);
$managerId = wp_insert_user(['user_login' => 'core_manager_' . wp_generate_uuid4(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
$manager = get_user_by('id', $managerId);
$manager->add_cap('manage_options');
wp_set_current_user($managerId);
coreSettingCheck(!current_user_can('edit_posts') && !is_wp_error(wp_get_ability('etchwp-mcp/inspect-settings')->execute(['scope' => 'wordpress'])), 'Core scope honors native manage_options without unrelated Etch content permission');
coreSettingCheck(is_wp_error(wp_get_ability('etchwp-mcp/inspect-settings')->execute(['scope' => 'preferences'])), 'Core configuration access does not broaden Etch preference permissions');
wp_set_current_user(0);
coreSettingCheck(is_wp_error(wp_get_ability('etchwp-mcp/inspect-settings')->execute(['scope' => 'wordpress'])), 'Anonymous inspection denied');
wp_set_current_user(1);
wp_delete_post($coreFront['id'], true);
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user($managerId);
unregister_setting('general', $secretOption);
delete_option($secretOption);
