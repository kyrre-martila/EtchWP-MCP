<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function failureCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "PASS native fault $message\n";
}
foreach (['styles' => 'etch_styles', 'loops' => 'etch_loops'] as $domain => $option) {
    $before = get_option($option, []);
    $fail = static function ($name) use ($option): void {
        if ($name === $option) {
            throw new RuntimeException('Disposable post-persistence fault');
        }
    };
    if ($domain === 'loops') {
        \Etch\Blocks\Global\Utilities\LoopHandlerManager::get_loop_presets();
    }
    add_action('updated_option', $fail, PHP_INT_MAX);
    if ($domain === 'styles') {
        $revision = \EtchWpMcp\StyleAbilities::fingerprint($before);
        $result = wp_get_ability('etchwp-mcp/manage-styles')->execute(['collection' => 'styles', 'expected_revision' => $revision, 'operations' => [['op' => 'create', 'id' => 'fault-style', 'fields' => ['selector' => '.fault-style', 'css' => 'color:red;']]]]);
    } else {
        $revision = \EtchWpMcp\StyleAbilities::fingerprint($before);
        $result = wp_get_ability('etchwp-mcp/manage-dynamic')->execute(['expected_revision' => $revision, 'acknowledge_global_effect' => true, 'operations' => [['op' => 'create', 'id' => 'fault-loop', 'fields' => ['name' => 'Fault loop', 'key' => 'faultLoop', 'config' => ['type' => 'json', 'data' => []]]]]]);
    }
    remove_action('updated_option', $fail, PHP_INT_MAX);
    failureCheck(is_wp_error($result) && !empty($result->get_error_data()['snapshot_id']), 'Post-persistence ' . $domain . ' failure reports retained native recovery state');
    if ($domain === 'loops') {
        failureCheck(isset(\Etch\Blocks\Global\Utilities\LoopHandlerManager::get_loop_presets()['fault-loop']), 'Failed native query hooks invalidate request caches before returning');
    }
    $current = get_option($option, []);
    $operation = ['op' => 'restore', 'snapshot_id' => $result->get_error_data()['snapshot_id'], 'acknowledge_global_effect' => true];
    $restored = $domain === 'styles' ? wp_get_ability('etchwp-mcp/manage-styles')->execute(['collection' => 'styles', 'expected_revision' => \EtchWpMcp\StyleAbilities::fingerprint($current), 'operations' => [$operation]]) : wp_get_ability('etchwp-mcp/manage-dynamic')->execute(['expected_revision' => \EtchWpMcp\StyleAbilities::fingerprint($current), 'acknowledge_global_effect' => true, 'operations' => [array_intersect_key($operation, array_flip(['op', 'snapshot_id']))]]);
    failureCheck(!is_wp_error($restored) && get_option($option) === $before, 'Explicit ' . $domain . ' recovery preserves the prior native collection');
}
$library = wp_get_ability('etchwp-mcp/manage-library');
$component = $library->execute(['kind' => 'components', 'action' => 'create', 'acknowledge_global_effect' => true, 'fields' => ['name' => 'Fault component', 'key' => 'FaultComponent', 'blocks' => []]]);
$failPost = static function ($id) use ($component): void {
    if ($id === $component['id']) {
        throw new RuntimeException('Disposable native post hook failure');
    }
};
\Etch\Blocks\Global\CachedPattern::get_pattern_post($component['id']);
add_action('post_updated', $failPost, PHP_INT_MAX);
$failed = $library->execute(['kind' => 'components', 'action' => 'update', 'id' => $component['id'], 'expected_revision' => $component['revision'], 'acknowledge_global_effect' => true, 'fields' => ['description' => 'Persisted before failure']]);
remove_action('post_updated', $failPost, PHP_INT_MAX);
failureCheck(!doing_action('post_updated'), 'A failed native hook does not poison later WordPress action context');
failureCheck(is_wp_error($failed) && $failed->get_error_data()['save_dispatched'] && $failed->get_error_data()['snapshot_id'], 'Native component hook failure identifies partial writes and a recovery snapshot');
failureCheck(\Etch\Blocks\Global\CachedPattern::get_pattern_post($component['id'])->post_excerpt === get_post($component['id'])->post_excerpt, 'Failed native component hooks invalidate request caches before returning');
$restored = $library->execute(['kind' => 'components', 'action' => 'restore', 'id' => $component['id'], 'expected_revision' => \EtchWpMcp\LibraryAbilities::revision('components', $component['id']), 'acknowledge_global_effect' => true, 'snapshot_id' => $failed->get_error_data()['snapshot_id']]);
failureCheck(!is_wp_error($restored) && get_post($component['id'])->post_excerpt === '', 'Component recovery remains native and preserves record identity after a failed hook');
$pageAbility = wp_get_ability('etchwp-mcp/manage-page');
$page = $pageAbility->execute(['action' => 'create', 'fields' => ['title' => 'Page fault original']]);
$failPage = static function ($id) use ($page): void {
    if ($id === $page['id']) {
        throw new RuntimeException('Post persisted before failing hook');
    }
};
add_action('post_updated', $failPage, PHP_INT_MAX);
$failedPage = $pageAbility->execute(['action' => 'update', 'id' => $page['id'], 'expected_revision' => $page['revision'], 'fields' => ['title' => 'Page fault persisted']]);
remove_action('post_updated', $failPage, PHP_INT_MAX);
clean_post_cache($page['id']);
if (!is_wp_error($failedPage) || empty($failedPage->get_error_data()['recovery_revision_id']) || get_post($page['id'])->post_title !== 'Page fault persisted') {
    throw new RuntimeException('Controlled page fault diagnostic: ' . wp_json_encode(['error' => is_wp_error($failedPage) ? $failedPage->get_error_code() : null, 'data' => is_wp_error($failedPage) ? $failedPage->get_error_data() : $failedPage, 'title' => get_post($page['id'])->post_title, 'revisions_enabled' => wp_revisions_enabled(get_post($page['id'])), 'revision_count' => count(wp_get_post_revisions($page['id']))]));
}
failureCheck(is_wp_error($failedPage) && !empty($failedPage->get_error_data()['recovery_revision_id']) && get_post($page['id'])->post_title === 'Page fault persisted', 'Page hook failures never claim that native persistence was rolled back');
$revisions = wp_get_post_revisions($page['id']);
$prior = null;
foreach ($revisions as $revision) {
    if ($revision->post_title === 'Page fault original') {
        $prior = $revision->ID;
    }
}
$recoveredPage = $pageAbility->execute(['action' => 'restore_revision', 'id' => $page['id'], 'expected_revision' => \EtchWpMcp\PageAbilities::fingerprint(get_post($page['id'])), 'revision_id' => $prior]);
failureCheck(!is_wp_error($recoveredPage) && get_post($page['id'])->post_title === 'Page fault original', 'Native page revisions provide explicit recovery after a persistence-hook fault');
$template = $library->execute(['kind' => 'templates', 'action' => 'create', 'acknowledge_global_effect' => true, 'fields' => ['name' => 'Template fault original', 'slug' => 'fault-custom-template', 'blocks' => []]]);
$failTemplate = static function ($id) use ($template): void {
    if ($id === $template['id']) {
        throw new RuntimeException('Template persisted before failing hook');
    }
};
add_action('post_updated', $failTemplate, PHP_INT_MAX);
$templateFailure = $library->execute(['kind' => 'templates', 'action' => 'update', 'id' => $template['id'], 'expected_revision' => $template['revision'], 'acknowledge_global_effect' => true, 'fields' => ['name' => 'Template fault persisted']]);
remove_action('post_updated', $failTemplate, PHP_INT_MAX);
failureCheck(is_wp_error($templateFailure) && $templateFailure->get_error_data()['snapshot_id'], 'Template hook failures retain previous native authoring state');
$templateRecovery = $library->execute(['kind' => 'templates', 'action' => 'restore', 'id' => $template['id'], 'expected_revision' => \EtchWpMcp\LibraryAbilities::revision('templates', $template['id']), 'snapshot_id' => $templateFailure->get_error_data()['snapshot_id'], 'acknowledge_global_effect' => true]);
failureCheck(!is_wp_error($templateRecovery) && get_post($template['id'])->post_title === 'Template fault original', 'Template recovery uses native persistence and preserves IDs after a failed hook');
$styles = wp_get_ability('etchwp-mcp/manage-styles');
$styles->execute(['collection' => 'styles', 'expected_revision' => \EtchWpMcp\StyleAbilities::fingerprint(get_option('etch_styles')), 'operations' => [['op' => 'create', 'id' => 'late-reference-style', 'fields' => ['selector' => '.late-reference-style', 'css' => 'color:red;']]]]);
$inserted = 0;
$externalReference = static function ($endpoints) use (&$inserted) {
    foreach ($endpoints['/etch-api/styles'] ?? [] as $index => $handler) {
        if (($handler['methods'] ?? '') === 'PUT' || is_array($handler['methods'] ?? null) && !empty($handler['methods']['PUT'])) {
            $nativePermission = $handler['permission_callback'];
            $endpoints['/etch-api/styles'][$index]['permission_callback'] = static function ($request) use ($nativePermission, &$inserted) {
                if (!$inserted) {
                    $inserted = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'External reference during validation', 'post_content' => '<div class="late-reference-style"></div>']);
                }
                return $nativePermission($request);
            };
        }
    }
    return $endpoints;
};
add_filter('rest_endpoints', $externalReference);
$late = $styles->execute(['collection' => 'styles', 'expected_revision' => \EtchWpMcp\StyleAbilities::fingerprint(get_option('etch_styles')), 'operations' => [['op' => 'delete', 'id' => 'late-reference-style']]]);
remove_filter('rest_endpoints', $externalReference);
failureCheck(is_wp_error($late) && isset(get_option('etch_styles')['late-reference-style']), 'A reference committed after initial validation is checked again before destructive style persistence');
echo "Completed native failure phase\n";
