<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

if (!defined('MEDIA_TRASH')) {
    define('MEDIA_TRASH', true);
}
$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function siteRefCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo 'PASS native site references ' . $message . PHP_EOL;
}
$old = [];
foreach (['show_on_front', 'page_on_front', 'page_for_posts', 'site_logo', 'site_icon'] as $key) {
    $old[$key] = get_option($key, null);
}
$stylesheet = get_stylesheet();
$oldMods = get_option('theme_mods_' . $stylesheet, null);
$siteRefPage = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'create', 'fields' => ['title' => 'Native home fixture']]);
$published = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'publish', 'id' => $siteRefPage['id'], 'expected_revision' => $siteRefPage['revision']]);
update_option('show_on_front', 'page');
update_option('page_on_front', $siteRefPage['id']);
update_option('page_for_posts', 0);
$trash = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'trash', 'id' => $siteRefPage['id'], 'expected_revision' => $published['revision']]);
siteRefCheck(is_wp_error($trash) && $trash->get_error_code() === 'etchwp_mcp_site_referenced' && get_post_status($siteRefPage['id']) === 'publish', 'Configured homepage assignments protect native page trash');
$unpublish = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'update', 'id' => $siteRefPage['id'], 'expected_revision' => $published['revision'], 'fields' => ['status' => 'draft']]);
siteRefCheck(is_wp_error($unpublish) && $unpublish->get_error_code() === 'etchwp_mcp_site_effect', 'Unpublishing a configured homepage requires explicit effect acknowledgement');
$dry = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'update', 'id' => $siteRefPage['id'], 'expected_revision' => $published['revision'], 'fields' => ['status' => 'draft'], 'acknowledge_global_effect' => true, 'dry_run' => true]);
siteRefCheck(!is_wp_error($dry) && count($dry['site_references']) === 1 && get_post_status($siteRefPage['id']) === 'publish', 'Acknowledged dry runs report native site effects without persistence');
$draft = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'update', 'id' => $siteRefPage['id'], 'expected_revision' => $published['revision'], 'fields' => ['status' => 'draft'], 'acknowledge_global_effect' => true]);
siteRefCheck(!is_wp_error($draft) && get_post_status($siteRefPage['id']) === 'draft', 'Explicitly acknowledged native homepage unpublishing remains available');
update_option('show_on_front', 'posts');
$inactive = \EtchWpMcp\SiteReferences::page($siteRefPage['id']);
siteRefCheck(count($inactive) === 1 && !$inactive[0]['active'], 'Saved inactive page pointers remain distinct from active frontend effects');
update_option('page_on_front', 0);
$trashed = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'trash', 'id' => $siteRefPage['id'], 'expected_revision' => $draft['revision']]);
siteRefCheck(!is_wp_error($trashed) && get_post_status($siteRefPage['id']) === 'trash', 'Native page trash works after explicit reference reconciliation');
$image = imagecreatetruecolor(12, 8);
ob_start();
imagepng($image);
$bytes = ob_get_clean();
imagedestroy($image);
add_image_size('site-reference-fixture', 6, 4, true);
$media = wp_get_ability('etchwp-mcp/manage-media')->execute(['action' => 'upload', 'filename' => 'native-site-reference.png', 'data_base64' => base64_encode($bytes)]);
siteRefCheck(!is_wp_error($media), 'Independent native media fixture created');
$id = $media['id'];
$url = wp_get_attachment_url($id);
update_option('site_icon', $id);
$usage = \EtchWpMcp\SiteReferences::media($id);
siteRefCheck((bool) array_filter($usage, static fn($ref): bool => $ref['field'] === 'site_icon'), 'Internal native site icon reference detection remains available');
$removedUsage = wp_get_ability('etchwp-mcp/inspect-media')->execute(['id' => $id, 'mode' => 'site-usage']);
siteRefCheck(is_wp_error($removedUsage), 'General site media usage inspection is no longer exposed');
$denied = wp_get_ability('etchwp-mcp/manage-media')->execute(['action' => 'trash', 'id' => $id]);
siteRefCheck(is_wp_error($denied) && get_post_status($id) !== 'trash' && (int) get_option('site_icon') === $id, 'Removed media trash cannot alter native site icon');
update_option('site_icon', 0);
update_option('site_logo', $id);
siteRefCheck((bool) array_filter(\EtchWpMcp\SiteReferences::media($id), static fn($ref): bool => $ref['field'] === 'site_logo'), 'Native site logo option references are detected');
update_option('site_logo', 0);
$mods = is_array($oldMods) ? $oldMods : [];
$mods['custom_logo'] = $id;
$mods['header_image_data'] = (object) ['attachment_id' => $id];
$mods['background_image'] = wp_parse_url($url, PHP_URL_PATH) . '?native-version=1';
$mods['future_native_fixture'] = ['preserve' => true];
update_option('theme_mods_' . $stylesheet, $mods);
$themeUsage = \EtchWpMcp\SiteReferences::media($id);
siteRefCheck(count(array_filter($themeUsage, static fn($ref): bool => $ref['kind'] === 'theme-mod')) >= 3, 'Native logo/header/background references include relative URLs and query strings');
siteRefCheck(maybe_serialize(get_option('theme_mods_' . $stylesheet)) === maybe_serialize($mods), 'Site reference inspection preserves unrelated unknown theme data');
$metadata = wp_get_attachment_metadata($id);
$variantFile = $metadata['sizes']['site-reference-fixture']['file'] ?? '';
if ($variantFile !== '') {
    $mods['header_image'] = dirname($url) . '/' . $variantFile;
    update_option('theme_mods_' . $stylesheet, $mods);
    siteRefCheck((bool) array_filter(\EtchWpMcp\SiteReferences::media($id), static fn($ref): bool => $ref['field'] === 'header_image'), 'Native responsive derivative URLs protect saved theme header references');
}
foreach (array_keys(wp_get_themes()) as $inactiveTheme) {
    if ($inactiveTheme === $stylesheet) {
        continue;
    }
    $inactiveKey = 'theme_mods_' . $inactiveTheme;
    $inactiveOld = get_option($inactiveKey, null);
    update_option($inactiveKey, array_replace(is_array($inactiveOld) ? $inactiveOld : [], ['custom_logo' => $id]));
    siteRefCheck((bool) array_filter(\EtchWpMcp\SiteReferences::media($id), static fn($ref): bool => ($ref['theme'] ?? '') === $inactiveTheme && !$ref['active']), 'Inactive installed themes retain explicit native logo reference protection');
    $inactiveOld === null ? delete_option($inactiveKey) : update_option($inactiveKey, $inactiveOld);
    break;
}
$editorId = wp_insert_user(['user_login' => 'site_refs_' . wp_generate_uuid4(), 'user_pass' => wp_generate_password(), 'role' => 'editor']);
wp_set_current_user($editorId);
$editorUsage = wp_get_ability('etchwp-mcp/inspect-media')->execute(['id' => $id, 'mode' => 'site-usage']);
siteRefCheck(is_wp_error($editorUsage), 'Removed cross-theme media inspection is denied to editors');
wp_set_current_user(1);
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user($editorId);
update_option('theme_mods_' . $stylesheet, is_array($oldMods) ? $oldMods : []);
$current = wp_get_ability('etchwp-mcp/inspect-media')->execute(['id' => $id]);
$denied = wp_get_ability('etchwp-mcp/manage-media')->execute(['action' => 'trash', 'id' => $id, 'expected_revision' => $current['revision']]);
siteRefCheck(is_wp_error($denied) && empty($denied->get_error_data()['save_dispatched']) && get_post_status($id) !== 'trash', 'Media trash remains denied even with a valid revision and no site references');
foreach ($old as $key => $value) {
    $value === null ? delete_option($key) : update_option($key, $value);
}
$oldMods === null ? delete_option('theme_mods_' . $stylesheet) : update_option('theme_mods_' . $stylesheet, $oldMods);
wp_delete_post($siteRefPage['id'], true);
wp_delete_attachment($id, true);
