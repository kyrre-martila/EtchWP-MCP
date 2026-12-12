<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
register_nav_menu('mcp-primary', 'MCP primary');
$classicRead = wp_get_ability('etchwp-mcp/inspect-navigation');
$classicWrite = wp_get_ability('etchwp-mcp/manage-navigation');
function classicCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo 'PASS classic navigation ' . $message . PHP_EOL;
}
function classicDo(array $input): mixed
{
    global $classicRead, $classicWrite;
    $read = ['kind' => $input['kind']];
    if (isset($input['id'])) {
        $read['id'] = $input['id'];
    }
    $state = $classicRead->execute($read);
    if (is_wp_error($state)) {
        throw new RuntimeException('Read: ' . $state->get_error_message());
    }
    $result = $classicWrite->execute($input + ['acknowledge_global_effect' => true,'expected_revision' => $state['revision']]);
    if (is_wp_error($result)) {
        throw new RuntimeException('Write: ' . $result->get_error_message() . ' ' . json_encode($result->get_error_data()));
    }
    return $result;
}
$classicSchema = $classicRead->execute(['kind' => 'classic-items', 'mode' => 'schema']);
classicCheck(!is_wp_error($classicSchema) && $classicSchema['document']['fields']['menus']['type'] === 'integer' && $classicSchema['document']['fields']['menu_order']['minimum'] === 1, 'Classic schema discovery exposes actual public native field contracts');
$classicMenu = classicDo(['kind' => 'classic-menus','action' => 'create','fields' => ['name' => 'Formal menu ' . wp_generate_uuid4()]]);
classicCheck($classicMenu['changed'], 'Classic menu create follows native controller ownership');
$classicItem = classicDo(['kind' => 'classic-items','action' => 'create','fields' => ['type' => 'custom','title' => 'Encoded link','url' => 'https://example.com/a%20b','menus' => $classicMenu['id'],'status' => 'publish']]);
classicCheck($classicItem['changed'], 'Percent-encoded safe URLs remain native');
$classicAssigned = classicDo(['kind' => 'classic-menus','action' => 'update','id' => $classicMenu['id'],'fields' => ['locations' => ['mcp-primary']]]);
classicCheck(get_nav_menu_locations()['mcp-primary'] === $classicMenu['id'], 'Native theme location assigns');
$classicTrashed = classicDo(['kind' => 'classic-items','action' => 'trash','id' => $classicItem['id']]);
classicCheck(get_post_status($classicItem['id']) === 'trash', 'Native menu item trash is reversible');
$classicRestored = classicDo(['kind' => 'classic-items','action' => 'restore','id' => $classicItem['id'],'snapshot_id' => $classicTrashed['snapshot_id']]);
classicCheck(get_post_status($classicItem['id']) === 'publish', 'Native menu item restore retains identity');

$classicHtml = wp_nav_menu(['menu' => $classicMenu['id'], 'echo' => false, 'fallback_cb' => false]);
classicCheck(is_string($classicHtml) && str_contains($classicHtml, 'a%20b'), 'Native WordPress frontend renders classic navigation');
$classicChild = classicDo(['kind' => 'classic-items', 'action' => 'create', 'fields' => ['type' => 'custom', 'title' => 'Nested link', 'url' => 'https://example.com/nested', 'menus' => $classicMenu['id'], 'parent' => $classicItem['id'], 'status' => 'publish']]);
$classicCurrent = $classicRead->execute(['kind' => 'classic-menus', 'id' => $classicMenu['id']]);
foreach (['duplicate', 'convert'] as $removedAction) {
    classicCheck(is_wp_error($classicWrite->execute(['kind' => 'classic-menus', 'action' => $removedAction, 'id' => $classicMenu['id'], 'expected_revision' => $classicCurrent['revision'], 'acknowledge_global_effect' => true])), 'Removed navigation action rejected: ' . $removedAction);
}
classicCheck(is_wp_error($classicRead->execute(['kind' => 'classic-menus', 'id' => $classicMenu['id'], 'mode' => 'conversion'])), 'Removed conversion inspection rejected');
$classicStyleRead = wp_get_ability('etchwp-mcp/inspect-styles');
$classicStyleWrite = wp_get_ability('etchwp-mcp/manage-styles');
$classicStyleState = $classicStyleRead->execute(['collection' => 'styles']);
$classicStyleId = 'classic-native-' . substr(md5(wp_generate_uuid4()), 0, 12);
$classicStyleMade = $classicStyleWrite->execute(['collection' => 'styles', 'expected_revision' => $classicStyleState['revision'], 'operations' => [['op' => 'create', 'id' => $classicStyleId, 'fields' => ['selector' => '.' . $classicStyleId . ':hover', 'css' => 'opacity: .9;']]]]);
classicCheck(!is_wp_error($classicStyleMade), 'Classic style reference fixture uses native style persistence');
classicDo(['kind' => 'classic-items', 'action' => 'update', 'id' => $classicChild['id'], 'fields' => ['classes' => [$classicStyleId]]]);
$classicStyleUsage = $classicStyleRead->execute(['collection' => 'styles', 'mode' => 'usage', 'id' => $classicStyleId]);
classicCheck(!is_wp_error($classicStyleUsage) && (bool) array_filter($classicStyleUsage['items'], static fn($use): bool => ($use['post_id'] ?? 0) === $classicChild['id'] && $use['certainty'] === 'confirmed'), 'Classic native class metadata protects global pseudo-style references');
$classicCurrent = $classicRead->execute(['kind' => 'classic-items', 'id' => $classicItem['id']]);
$classicCycle = $classicWrite->execute(['kind' => 'classic-items', 'action' => 'update', 'id' => $classicItem['id'], 'expected_revision' => $classicCurrent['revision'], 'acknowledge_global_effect' => true, 'fields' => ['parent' => $classicChild['id']]]);
classicCheck(is_wp_error($classicCycle), 'Classic native hierarchy cycles are rejected');
$classicProtected = $classicWrite->execute(['kind' => 'classic-items', 'action' => 'trash', 'id' => $classicItem['id'], 'expected_revision' => $classicCurrent['revision'], 'acknowledge_global_effect' => true]);
classicCheck(is_wp_error($classicProtected), 'Referenced classic parents remain protected');
$classicUnsafe = $classicWrite->execute(['kind' => 'classic-items', 'action' => 'update', 'id' => $classicItem['id'], 'expected_revision' => $classicCurrent['revision'], 'acknowledge_global_effect' => true, 'fields' => ['url' => 'https://user:password@example.com/']]);
classicCheck(is_wp_error($classicUnsafe), 'Navigation refuses credential-bearing URLs');
$classicSecond = classicDo(['kind' => 'classic-menus', 'action' => 'create', 'fields' => ['name' => 'Second menu ' . wp_generate_uuid4()]]);
$classicOtherAssignment = classicDo(['kind' => 'classic-menus', 'action' => 'update', 'id' => $classicSecond['id'], 'fields' => ['locations' => ['mcp-primary']]]);
classicCheck(get_nav_menu_locations()['mcp-primary'] === $classicSecond['id'], 'Classic menu location changes use native assignment semantics');
$classicLocationRestore = classicDo(['kind' => 'classic-menus', 'action' => 'restore', 'id' => $classicSecond['id'], 'snapshot_id' => $classicOtherAssignment['snapshot_id']]);
classicCheck(get_nav_menu_locations()['mcp-primary'] === $classicMenu['id'], 'Native location recovery restores the displaced menu assignment');
$classicInactive = classicDo(['kind' => 'classic-menus', 'action' => 'create', 'fields' => ['name' => 'Inactive reference ' . wp_generate_uuid4()]]);
update_option('theme_mods_mcp_inactive_fixture', ['nav_menu_locations' => ['inactive-slot' => $classicInactive['id']]], false);
$classicCurrent = $classicRead->execute(['kind' => 'classic-menus', 'id' => $classicInactive['id']]);
$classicDenied = $classicWrite->execute(['kind' => 'classic-menus', 'action' => 'delete', 'id' => $classicInactive['id'], 'expected_revision' => $classicCurrent['revision'], 'acknowledge_global_effect' => true]);
classicCheck(is_wp_error($classicDenied), 'Inactive-theme location references protect classic menu deletion');
delete_option('theme_mods_mcp_inactive_fixture');
$classicDeleted = classicDo(['kind' => 'classic-menus', 'action' => 'delete', 'id' => $classicInactive['id']]);
classicCheck(!wp_get_nav_menu_object($classicInactive['id']), 'Explicit native menu deletion is restricted to unreferenced empty menus');
$classicRecovered = classicDo(['kind' => 'classic-menus', 'action' => 'restore', 'id' => $classicInactive['id'], 'snapshot_id' => $classicDeleted['snapshot_id']]);
classicCheck($classicRecovered['reconcile_id'] && $classicRecovered['id'] !== $classicInactive['id'], 'Deleted classic menu recovery reports native new-ID reconciliation');
$classicObjectPost = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Automatic menu label']);
$classicAutomatic = classicDo(['kind' => 'classic-items', 'action' => 'create', 'fields' => ['type' => 'post_type', 'object' => 'page', 'object_id' => $classicObjectPost, 'menus' => $classicMenu['id'], 'status' => 'publish', 'title' => '']]);
$classicOrder = classicDo(['kind' => 'classic-items', 'action' => 'update', 'id' => $classicAutomatic['id'], 'fields' => ['menu_order' => 7]]);
classicCheck(get_post($classicAutomatic['id'])->post_title === '', 'Unrelated native updates preserve automatic object labels');
wp_update_post(['ID' => $classicAutomatic['id'], 'menu_order' => 0]);
$classicZero = classicDo(['kind' => 'classic-items', 'action' => 'update', 'id' => $classicAutomatic['id'], 'fields' => ['attr_title' => 'Accessible label']]);
classicCheck(get_post($classicAutomatic['id'])->menu_order === 0, 'Unrelated native updates preserve legacy zero ordering');
$classicFiltered = $classicRead->execute(['kind' => 'classic-items', 'menu' => $classicMenu['id']]);
classicCheck(!is_wp_error($classicFiltered) && !array_filter($classicFiltered['items'], static fn($item): bool => $item['menus'] !== $classicMenu['id']), 'Classic item pagination supports native menu filtering');
$classicOld = $classicRead->execute(['kind' => 'classic-items', 'id' => $classicAutomatic['id']]);
classicDo(['kind' => 'classic-items', 'action' => 'update', 'id' => $classicAutomatic['id'], 'fields' => ['attr_title' => 'Changed native attribute']]);
$classicConflict = $classicWrite->execute(['kind' => 'classic-items', 'action' => 'update', 'id' => $classicAutomatic['id'], 'expected_revision' => $classicOld['revision'], 'acknowledge_global_effect' => true, 'fields' => ['attr_title' => 'Stale attribute']]);
classicCheck(is_wp_error($classicConflict) && ($classicConflict->get_error_data()['status'] ?? null) === 409, 'Classic item stale revisions return a conflict');
$classicAuto = classicDo(['kind' => 'classic-menus', 'action' => 'create', 'fields' => ['name' => 'Automatic pages ' . wp_generate_uuid4(), 'auto_add' => true]]);
$classicAutoState = $classicRead->execute(['kind' => 'classic-menus', 'id' => $classicAuto['id']]);
$classicAutoDenied = $classicWrite->execute(['kind' => 'classic-menus', 'action' => 'delete', 'id' => $classicAuto['id'], 'expected_revision' => $classicAutoState['revision'], 'acknowledge_global_effect' => true]);
classicCheck(is_wp_error($classicAutoDenied), 'Native automatic page addition protects menu deletion');
classicDo(['kind' => 'classic-menus', 'action' => 'update', 'id' => $classicAuto['id'], 'fields' => ['auto_add' => false]]);
$classicLegacyInstance = serialize(['nav_menu' => $classicAuto['id']]);
$classicLegacyBlock = serialize_block(['blockName' => 'core/legacy-widget', 'attrs' => ['idBase' => 'nav_menu', 'instance' => ['encoded' => base64_encode($classicLegacyInstance), 'hash' => wp_hash($classicLegacyInstance)]], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []]);
$classicLegacyPostId = wp_insert_post(['post_type' => 'post', 'post_status' => 'draft', 'post_content' => wp_slash($classicLegacyBlock)]);
$classicAutoState = $classicRead->execute(['kind' => 'classic-menus', 'id' => $classicAuto['id']]);
$classicLegacyDenied = $classicWrite->execute(['kind' => 'classic-menus', 'action' => 'delete', 'id' => $classicAuto['id'], 'expected_revision' => $classicAutoState['revision'], 'acknowledge_global_effect' => true]);
classicCheck(is_wp_error($classicLegacyDenied), 'Authenticated encoded legacy-widget block references protect menu deletion');
wp_delete_post($classicLegacyPostId, true);
$classicBlockWidgets = get_option('widget_block', []);
update_option('widget_block', [999 => ['content' => $classicLegacyBlock]], false);
$classicAutoState = $classicRead->execute(['kind' => 'classic-menus', 'id' => $classicAuto['id']]);
$classicLegacyDenied = $classicWrite->execute(['kind' => 'classic-menus', 'action' => 'delete', 'id' => $classicAuto['id'], 'expected_revision' => $classicAutoState['revision'], 'acknowledge_global_effect' => true]);
classicCheck(is_wp_error($classicLegacyDenied), 'Native block-widget option references protect classic menu deletion');
update_option('widget_block', $classicBlockWidgets, false);
$classicWidgets = get_option('widget_nav_menu', []);
update_option('widget_nav_menu', [999 => ['nav_menu' => $classicAuto['id']]], false);
$classicAutoState = $classicRead->execute(['kind' => 'classic-menus', 'id' => $classicAuto['id']]);
$classicWidgetDenied = $classicWrite->execute(['kind' => 'classic-menus', 'action' => 'delete', 'id' => $classicAuto['id'], 'expected_revision' => $classicAutoState['revision'], 'acknowledge_global_effect' => true]);
classicCheck(is_wp_error($classicWidgetDenied), 'Native classic widget references protect menu deletion');
update_option('widget_nav_menu', $classicWidgets, false);
$classicPublicMarkup = classicDo(['kind' => 'classic-items', 'action' => 'create', 'fields' => ['type' => 'custom', 'title' => '<strong>Safe label</strong>', 'url' => 'https://example.com/safe', 'menus' => $classicMenu['id'], 'status' => 'publish']]);
classicCheck($classicPublicMarkup['changed'], 'Native safe HTML navigation labels are preserved');
$classicPrivatePost = wp_insert_post(['post_type' => 'page', 'post_status' => 'private', 'post_title' => 'Private classic target']);
$classicCreateState = $classicRead->execute(['kind' => 'classic-items']);
$classicPrivateDenied = $classicWrite->execute(['kind' => 'classic-items', 'action' => 'create', 'expected_revision' => $classicCreateState['revision'], 'acknowledge_global_effect' => true, 'fields' => ['type' => 'post_type', 'object' => 'page', 'object_id' => $classicPrivatePost, 'menus' => $classicMenu['id'], 'status' => 'publish']]);
classicCheck(is_wp_error($classicPrivateDenied), 'Classic object links cannot implicitly expose private content');
$classicLateMenu = classicDo(['kind' => 'classic-menus', 'action' => 'create', 'fields' => ['name' => 'Late reference ' . wp_generate_uuid4()]]);
$classicLateState = $classicRead->execute(['kind' => 'classic-menus', 'id' => $classicLateMenu['id']]);
$classicInserted = 0;
$classicLateFilter = static function ($endpoints) use ($classicLateMenu, &$classicInserted) {
    foreach ($endpoints as $route => $handlers) {
        if (!str_starts_with($route, '/wp/v2/menus/')) {
            continue;
        }
        foreach ($handlers as $index => $handler) {
            $methods = $handler['methods'] ?? '';
            if ($methods === 'DELETE' || is_array($methods) && !empty($methods['DELETE'])) {
                $permission = $handler['permission_callback'];
                $endpoints[$route][$index]['permission_callback'] = static function ($request) use ($permission, $classicLateMenu, &$classicInserted) {
                    if ((int) $request->get_param('id') === $classicLateMenu['id'] && !$classicInserted) {
                        $classicInserted = wp_update_nav_menu_item($classicLateMenu['id'], 0, ['menu-item-title' => 'External reference', 'menu-item-url' => 'https://example.com/external', 'menu-item-type' => 'custom', 'menu-item-status' => 'publish']);
                    }
                    return $permission($request);
                };
            }
        }
    }
    return $endpoints;
};
add_filter('rest_endpoints', $classicLateFilter);
$classicLateDenied = $classicWrite->execute(['kind' => 'classic-menus', 'action' => 'delete', 'id' => $classicLateMenu['id'], 'expected_revision' => $classicLateState['revision'], 'acknowledge_global_effect' => true]);
remove_filter('rest_endpoints', $classicLateFilter);
classicCheck(is_wp_error($classicLateDenied) && $classicInserted && wp_get_nav_menu_object($classicLateMenu['id']), 'Late native references prevent destructive menu dispatch');
$classicWrongDispatch = false;
$classicCollision = static function ($endpoints) use (&$classicWrongDispatch) {
    foreach ($endpoints['/wp/v2/menus'] ?? [] as $index => $handler) {
        $methods = $handler['methods'] ?? '';
        if ($methods === 'GET' || is_array($methods) && !empty($methods['GET'])) {
            $endpoints['/wp/v2/menus'][$index]['callback'] = static function () use (&$classicWrongDispatch) {
                $classicWrongDispatch = true;
                return new WP_REST_Response([]);
            };
        }
    }
    return $endpoints;
};
add_filter('rest_endpoints', $classicCollision);
$classicCollisionDenied = $classicRead->execute(['kind' => 'classic-menus']);
remove_filter('rest_endpoints', $classicCollision);
classicCheck(is_wp_error($classicCollisionDenied) && !$classicWrongDispatch, 'Classic controller ownership rejects incompatible route replacements before dispatch');
add_role('mcp_classic_manager', 'Classic menu manager fixture', ['read' => true, 'edit_theme_options' => true]);
$classicManagerId = wp_insert_user(['user_login' => 'classic-manager-' . wp_generate_uuid4(), 'user_pass' => wp_generate_password(32), 'role' => 'mcp_classic_manager']);
wp_set_current_user($classicManagerId);
classicCheck(!current_user_can('edit_posts') && !is_wp_error($classicRead->execute(['kind' => 'classic-menus'])), 'Classic resource permissions follow native theme capabilities');
$nativeNav = new WP_REST_Request('GET', '/wp/v2/navigation');
$nativeNav->set_query_params(['context' => 'edit']);
classicCheck(rest_do_request($nativeNav)->is_error() === is_wp_error($classicRead->execute(['kind' => 'blocks'])), 'Block navigation follows the native edit-context permission');
wp_set_current_user(0);
classicCheck(is_wp_error($classicRead->execute(['kind' => 'classic-menus'])), 'Anonymous classic navigation reads are denied');
