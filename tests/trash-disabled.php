<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

define('EMPTY_TRASH_DAYS', 0);
define('WP_USE_THEMES', false);
$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
$ability = wp_get_ability('etchwp-mcp/manage-page');
$page = $ability->execute(['action' => 'create', 'fields' => ['title' => 'Trash-disabled fixture']]);
if (is_wp_error($page)) {
    throw new RuntimeException($page->get_error_message());
}
$result = $ability->execute(['action' => 'trash', 'id' => $page['id'], 'expected_revision' => $page['revision']]);
if (!is_wp_error($result) || $result->get_error_code() !== 'etchwp_mcp_trash_disabled' || !get_post($page['id'])) {
    throw new RuntimeException('Trash-disabled operation must never permanently delete a page.');
}
echo "PASS Trash-disabled WordPress cannot turn trash operation into permanent deletion\n";

$component = wp_insert_post(['post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => 'Trash disabled component']);
update_post_meta($component, 'etch_component_html_key', 'TrashDisabledComponent');
$revision = \EtchWpMcp\LibraryAbilities::revision('components', $component);
$delete = wp_get_ability('etchwp-mcp/manage-library')->execute(['kind' => 'components', 'action' => 'delete', 'id' => $component, 'expected_revision' => $revision, 'acknowledge_global_effect' => true]);
if (!is_wp_error($delete) || !str_contains($delete->get_error_message(), 'acknowledge_permanent_deletion') || get_post_status($component) !== 'publish') {
    throw new RuntimeException('Library deletion must require explicit acknowledgement.');
}
echo "PASS Trash-disabled library deletion still requires explicit acknowledgement\n";
