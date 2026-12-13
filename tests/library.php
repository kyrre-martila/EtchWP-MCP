<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function libraryCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "PASS licensed library $message\n";
}
function libraryCall(string $kind, string $action, array $extra = []): mixed
{
    return wp_get_ability('etchwp-mcp/manage-library')->execute(['kind' => $kind, 'action' => $action, 'acknowledge_global_effect' => true] + $extra);
}
function libraryBlock(string $name, array $attrs, array $children = []): array
{
    return ['blockName' => $name, 'attrs' => $attrs, 'innerBlocks' => $children, 'innerHTML' => '', 'innerContent' => array_fill(0, count($children), null)];
}
$blocks = [libraryBlock('etch/element', ['tag' => 'header'], [libraryBlock('etch/text', ['content' => '{props.title}']), libraryBlock('etch/slot-placeholder', ['name' => 'content'])])];
$properties = [['key' => 'title', 'name' => 'Title', 'type' => ['primitive' => 'string'], 'default' => 'Club header']];
$dry = libraryCall('components', 'create', ['dry_run' => true, 'fields' => ['name' => 'Club header', 'key' => 'ClubHeader', 'blocks' => $blocks, 'properties' => $properties]]);
libraryCheck(!is_wp_error($dry) && !$dry['changed'], 'Native component dry run validates without creating records');
$created = libraryCall('components', 'create', ['fields' => ['name' => 'Club header', 'key' => 'ClubHeader', 'blocks' => $blocks, 'properties' => $properties]]);
if (is_wp_error($created)) {
    throw new RuntimeException($created->get_error_message());
}
libraryCheck($created['changed'], 'Component created through actual native route');
$ref = $created['id'];
$component = libraryBlock('etch/component', ['ref' => $ref, 'attributes' => ['title' => 'Sports club']], [libraryBlock('etch/slot-content', ['name' => 'content'], [libraryBlock('etch/text', ['content' => 'Slot content'])])]);
$page = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'create', 'fields' => ['title' => 'Library page']]);
$edit = wp_get_ability('etchwp-mcp/edit-page')->execute(['id' => $page['id'], 'expected_revision' => $page['revision'], 'operations' => [['op' => 'insert', 'block' => $component]]]);
libraryCheck(!is_wp_error($edit), 'Existing page editor inserts native component instance with properties and slots');
$html = do_blocks(get_post($page['id'])->post_content);
libraryCheck(str_contains($html, 'Sports club') && str_contains($html, 'Slot content'), 'Native renderer resolves component properties and slots');
$denied = libraryCall('components', 'delete', ['acknowledge_permanent_deletion' => true, 'id' => $ref, 'expected_revision' => $created['revision']]);
libraryCheck(is_wp_error($denied), 'Referenced component cannot be deleted');
$cycle = libraryCall('components', 'update', ['id' => $ref, 'expected_revision' => $created['revision'], 'fields' => ['blocks' => [$component]]]);
libraryCheck(is_wp_error($cycle), 'Component graph cycles are rejected');
$copy = libraryCall('components', 'duplicate', ['id' => $ref, 'expected_revision' => $created['revision'], 'fields' => ['name' => 'Footer copy', 'key' => 'ClubFooter']]);
libraryCheck(!is_wp_error($copy), 'Component duplicated with a distinct native key');
$updated = libraryCall('components', 'update', ['id' => $copy['id'], 'expected_revision' => $copy['revision'], 'fields' => ['description' => 'Edited']]);
libraryCheck(!is_wp_error($updated) && isset($updated['snapshot_id']), 'Component updates retain recovery state');
$restored = libraryCall('components', 'restore', ['id' => $copy['id'], 'expected_revision' => $updated['revision'], 'snapshot_id' => $updated['snapshot_id']]);
libraryCheck(!is_wp_error($restored), 'Component recovery uses its native route');
wp_trash_post($copy['id']); // Legacy trash fixture.
$deleted = ['revision' => \EtchWpMcp\LibraryAbilities::revision('components', $copy['id'])];
$template = libraryCall('templates', 'create', ['fields' => ['name' => 'Club single', 'slug' => 'single-club', 'blocks' => [$component, libraryBlock('core/post-content', [])]]]);
if (is_wp_error($template)) {
    throw new RuntimeException($template->get_error_message());
}
libraryCheck(get_block_template(get_stylesheet() . '//single-club', 'wp_template') !== null, 'Core template resolver discovers the native saved hierarchy template');
libraryCheck(has_term(get_stylesheet(), 'wp_theme', $template['id']), 'Native template is associated with the current theme');
$assigned = libraryCall('templates', 'assign', ['id' => $template['id'], 'expected_revision' => $template['revision'], 'page_id' => $page['id'], 'expected_page_revision' => $edit['revision']]);
libraryCheck(!is_wp_error($assigned) && get_post_meta($page['id'], '_wp_page_template', true) === 'single-club', 'Core template assignment uses page fingerprint and native slug');
$denied = libraryCall('templates', 'delete', ['acknowledge_permanent_deletion' => true, 'id' => $template['id'], 'expected_revision' => $template['revision']]);
libraryCheck(is_wp_error($denied), 'Assigned templates are protected from deletion');
$inspection = wp_get_ability('etchwp-mcp/inspect-library')->execute(['kind' => 'templates', 'id' => $template['id']]);
libraryCheck(!is_wp_error($inspection) && isset($inspection['document']['blocks']), 'Native template inspection returns complete parsed blocks');
$stale = libraryCall('components', 'update', ['id' => $ref, 'expected_revision' => str_repeat('0', 64), 'fields' => ['name' => 'Stale']]);
libraryCheck(is_wp_error($stale) && $stale->get_error_code() === 'etchwp_mcp_revision_conflict', 'Stale library fingerprints reject writes');
$unassign = libraryCall('templates', 'unassign', ['id' => $template['id'], 'expected_revision' => $template['revision'], 'page_id' => $page['id'], 'expected_page_revision' => $assigned['revision']]);
libraryCheck(!is_wp_error($unassign) && get_post_meta($page['id'], '_wp_page_template', true) === 'default', 'Template assignment can return to native default selection');
$templateCopy = libraryCall('templates', 'duplicate', ['id' => $template['id'], 'expected_revision' => $template['revision'], 'fields' => ['name' => 'Club archive', 'slug' => 'archive-club']]);
if (is_wp_error($templateCopy)) {
    throw new RuntimeException($templateCopy->get_error_code() . ': ' . $templateCopy->get_error_message() . ' ' . wp_json_encode($templateCopy->get_error_data()));
}
libraryCheck(!is_wp_error($templateCopy), 'Templates duplicate through native persistence and a distinct hierarchy slug');
$deletedTemplate = libraryCall('templates', 'delete', ['acknowledge_permanent_deletion' => true, 'id' => $templateCopy['id'], 'expected_revision' => $templateCopy['revision'], 'acknowledge_hierarchy_effect' => true]);
libraryCheck(!is_wp_error($deletedTemplate), 'Unused native template permanent deletion succeeds');
$recreated = libraryCall('templates', 'restore', ['id' => $templateCopy['id'], 'expected_revision' => $templateCopy['revision'], 'snapshot_id' => $deletedTemplate['snapshot_id']]);
if (is_wp_error($recreated)) {
    throw new RuntimeException($recreated->get_error_message());
}
libraryCheck(!is_wp_error($recreated) && $recreated['id'] !== $templateCopy['id'], 'Native template snapshot recreation uses a new ID');

$purgeArgs = ['id' => $copy['id'], 'expected_revision' => $deleted['revision']];
libraryCheck(is_wp_error(libraryCall('components', 'purge', $purgeArgs)), 'Purge requires explicit irreversible acknowledgement');
$purgeArgs['acknowledge_permanent_deletion'] = true;
$preview = libraryCall('components', 'purge', $purgeArgs + ['dry_run' => true]);
libraryCheck(!is_wp_error($preview) && !$preview['changed'] && get_post_status($copy['id']) === 'trash', 'Purge preview preserves trashed component');
libraryCheck(is_wp_error(libraryCall('components', 'purge', array_replace($purgeArgs, ['expected_revision' => str_repeat('0', 64)]))), 'Purge rejects stale revision');
$consumer = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Purge consumer', 'post_content' => serialize_blocks([libraryBlock('etch/component', ['ref' => $copy['id']])])]);
wp_trash_post($consumer);
libraryCheck(is_wp_error(libraryCall('components', 'purge', $purgeArgs)), 'Trashed consumer prevents permanent deletion');
wp_delete_post($consumer, true);
$purged = libraryCall('components', 'purge', $purgeArgs);
libraryCheck(!is_wp_error($purged) && !get_post($copy['id']) && isset($purged['snapshot_id']), 'Purge permanently removes unused component with snapshot');
libraryCheck(is_wp_error(libraryCall('templates', 'purge', ['id' => $recreated['id'], 'expected_revision' => $recreated['revision'], 'acknowledge_permanent_deletion' => true])), 'Purge refuses active template');
wp_trash_post($recreated['id']); // Legacy trash fixture.
$purgedTemplate = libraryCall('templates', 'purge', ['id' => $recreated['id'], 'expected_revision' => \EtchWpMcp\LibraryAbilities::revision('templates', $recreated['id']), 'acknowledge_hierarchy_effect' => true, 'acknowledge_permanent_deletion' => true]);
libraryCheck(!is_wp_error($purgedTemplate) && !get_post($recreated['id']), 'Purge permanently removes legacy trashed template');

echo "Completed licensed library phase\n";

$partWrite = wp_get_ability('etchwp-mcp/manage-library');
$partRead = wp_get_ability('etchwp-mcp/inspect-library');
$partFields = ['name' => 'Parity Header', 'slug' => 'mcp-parity-header', 'area' => 'header', 'blocks' => parse_blocks('<!-- wp:heading --><h2>Native part</h2><!-- /wp:heading -->')];
$partInput = ['kind' => 'template-parts', 'action' => 'create', 'acknowledge_global_effect' => true, 'fields' => $partFields];
$partCreated = $partWrite->execute($partInput);
if (is_wp_error($partCreated)) {
    throw new RuntimeException($partCreated->get_error_message());
}
$partId = $partCreated['id'];
$part = $partRead->execute(['kind' => 'template-parts', 'id' => $partId]);
libraryCheck(!is_wp_error($part) && get_post_type($partId) === 'wp_template_part' && get_block_template(get_stylesheet() . '//mcp-parity-header', 'wp_template_part')->area === 'header', 'Native WordPress template-part route persists the area and post');
$changedPart = $partWrite->execute(['kind' => 'template-parts', 'action' => 'update', 'id' => $partId, 'expected_revision' => $part['revision'], 'acknowledge_global_effect' => true, 'fields' => ['name' => 'Updated header']]);
libraryCheck(!is_wp_error($changedPart) && get_the_title($partId) === 'Updated header', 'Template-part update preserves the native identity');
$partConsumer = wp_insert_post(wp_slash(['post_type' => 'page', 'post_title' => 'Template part consumer', 'post_content' => '<!-- wp:template-part {"slug":"mcp-parity-header"} /-->']));
$deletePart = ['kind' => 'template-parts', 'action' => 'delete', 'id' => $partId, 'expected_revision' => $changedPart['revision'], 'acknowledge_global_effect' => true, 'acknowledge_permanent_deletion' => true];
libraryCheck(is_wp_error($partWrite->execute($deletePart)), 'Saved template-part references prevent accidental removal');
wp_delete_post($partConsumer, true);
libraryCheck(!is_wp_error($partWrite->execute($deletePart)) && !get_post($partId), 'Unused template part is deleted through the native route');

$publishedComponent = $partWrite->execute(['kind' => 'components', 'action' => 'create', 'acknowledge_global_effect' => true, 'fields' => ['name' => 'Readable library component', 'key' => 'ReadableParityComponent', 'blocks' => []]]);
$libraryAuthor = wp_insert_user(['user_login' => 'library-author-' . wp_generate_uuid4(), 'user_pass' => wp_generate_password(), 'role' => 'author']);
wp_set_current_user($libraryAuthor);
$readableComponent = $partRead->execute(['kind' => 'components', 'id' => $publishedComponent['id']]);
libraryCheck(!current_user_can('edit_post', $publishedComponent['id']) && current_user_can('read_post', $publishedComponent['id']) && !is_wp_error($readableComponent), 'Published component inspection follows WordPress read permission');
$componentDenied = $partWrite->execute(['kind' => 'components', 'action' => 'update', 'id' => $publishedComponent['id'], 'expected_revision' => $readableComponent['revision'], 'acknowledge_global_effect' => true, 'fields' => ['name' => 'Denied component mutation']]);
libraryCheck(is_wp_error($componentDenied) && get_post($publishedComponent['id'])->post_title === 'Readable library component', 'The same author cannot modify another user’s published component');
wp_set_current_user(1);

$availableParts = $partRead->execute(['kind' => 'template-parts']);
$themePartId = $availableParts['theme_parts'][0]['native_id'];
$themeTarget = ['kind' => 'template-parts', 'native_id' => $themePartId];
$themeBefore = $partRead->execute($themeTarget);
libraryCheck(!is_wp_error($themeBefore) && $themeBefore['document']['source'] === 'theme', 'Library discovers the current theme’s file-backed parts through their native IDs');
$themeSaved = $partWrite->execute($themeTarget + ['action' => 'update', 'expected_revision' => $themeBefore['revision'], 'acknowledge_global_effect' => true, 'fields' => ['blocks' => $partFields['blocks']]]);
if (is_wp_error($themeSaved)) {
    throw new RuntimeException($themeSaved->get_error_message() . ' ' . wp_json_encode($themeSaved->get_error_data()));
}
libraryCheck($themeSaved['id'] > 0 && parse_blocks(get_post($themeSaved['id'])->post_content) === $partFields['blocks'], 'WordPress creates a native override for the theme file');
$themeRestored = $partWrite->execute($themeTarget + ['action' => 'restore', 'expected_revision' => $themeSaved['revision'], 'snapshot_id' => $themeSaved['snapshot_id'], 'acknowledge_global_effect' => true]);
libraryCheck(!is_wp_error($themeRestored) && parse_blocks(get_post($themeSaved['id'])->post_content) === parse_blocks($themeBefore['document']['content']['raw']), 'Theme-part snapshots restore the original authored blocks');
wp_delete_post($themeSaved['id'], true);
