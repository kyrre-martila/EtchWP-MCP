<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function privateTaxCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo 'PASS native non-REST taxonomy ' . $message . PHP_EOL;
}
$read = wp_get_ability('etchwp-mcp/inspect-content');
$write = wp_get_ability('etchwp-mcp/manage-content');
if (($argv[1] ?? '') === 'definitions') {
    $taxonomy = 'internal_' . substr(md5(wp_generate_uuid4()), 0, 8);
    $state = wp_get_ability('etchwp-mcp/inspect-cms')->execute(['kind' => 'taxonomies']);
    $result = wp_get_ability('etchwp-mcp/manage-cms')->execute(['kind' => 'taxonomies', 'action' => 'create', 'key' => $taxonomy, 'expected_revision' => $state['revision'], 'acknowledge_global_effect' => true, 'fields' => ['args' => ['labels' => ['pluralName' => 'Internal groups', 'singularName' => 'Internal group'], 'public' => false, 'showInRest' => false, 'hierarchical' => true, 'showUi' => true], 'object_types' => ['post']]]);
    privateTaxCheck(!is_wp_error($result) && !get_option('etch_taxonomies')[$taxonomy]['args']['showInRest'], 'Native CMS persists explicit REST-disabled taxonomy configuration');
    update_option('etchwp_test_private_taxonomy', $taxonomy);
    exit;
}
$taxonomy = get_option('etchwp_test_private_taxonomy');
privateTaxCheck(taxonomy_exists($taxonomy) && !get_taxonomy($taxonomy)->show_in_rest, 'Fresh licensed native registration leaves anonymous REST disabled');
$name = 'Internal parent ' . wp_generate_uuid4();
$dry = $write->execute(['taxonomy' => $taxonomy, 'action' => 'create', 'fields' => ['name' => $name], 'dry_run' => true]);
privateTaxCheck(!is_wp_error($dry) && !term_exists($name, $taxonomy), 'Native administrative create dry run preserves storage');
$parent = $write->execute(['taxonomy' => $taxonomy, 'action' => 'create', 'fields' => ['name' => $name]]);
privateTaxCheck(!is_wp_error($parent) && get_term($parent['id'], $taxonomy)->name === $name, 'Native administrative term creation succeeds without a REST collection');
$child = $write->execute(['taxonomy' => $taxonomy, 'action' => 'create', 'fields' => ['name' => 'Internal child ' . wp_generate_uuid4(), 'parent' => $parent['id']]]);
privateTaxCheck(!is_wp_error($child) && (int) get_term($child['id'], $taxonomy)->parent === $parent['id'], 'Native hierarchical term relationships are preserved');
$inspection = $read->execute(['taxonomy' => $taxonomy, 'id' => $parent['id']]);
privateTaxCheck(!is_wp_error($inspection) && strlen($inspection['revision']) === 64, 'Structured inspection returns a native optimistic revision');
$cycle = $write->execute(['taxonomy' => $taxonomy, 'id' => $parent['id'], 'action' => 'update', 'expected_revision' => $inspection['revision'], 'fields' => ['parent' => $child['id']]]);
privateTaxCheck(is_wp_error($cycle), 'Native hierarchy cycles are refused before persistence');
$updated = $write->execute(['taxonomy' => $taxonomy, 'id' => $parent['id'], 'action' => 'update', 'expected_revision' => $inspection['revision'], 'fields' => ['description' => 'Updated internal group']]);
privateTaxCheck(!is_wp_error($updated) && get_term($parent['id'], $taxonomy)->description === 'Updated internal group', 'Native administrative update and snapshot capture succeed');
$stale = $write->execute(['taxonomy' => $taxonomy, 'id' => $parent['id'], 'action' => 'update', 'expected_revision' => $inspection['revision'], 'fields' => ['description' => 'Stale overwrite']]);
privateTaxCheck(is_wp_error($stale), 'Stale non-REST term revisions cannot overwrite newer state');
$restore = $write->execute(['taxonomy' => $taxonomy, 'id' => $parent['id'], 'action' => 'update', 'expected_revision' => $updated['revision'], 'snapshot_id' => $updated['snapshot_id']]);
privateTaxCheck(!is_wp_error($restore) && get_term($parent['id'], $taxonomy)->description === '', 'Native snapshot recovery preserves original term IDs and hierarchy');
$denyTerm = static function ($caps, $capability, $userId, $args) use ($parent) {
    return $capability === 'edit_term' && ($args[0] ?? 0) === $parent['id'] ? ['do_not_allow'] : $caps;
};
add_filter('map_meta_cap', $denyTerm, 10, 4);
privateTaxCheck(is_wp_error($read->execute(['taxonomy' => $taxonomy, 'id' => $parent['id']])), 'Native per-term capability restrictions protect administrative inspection');
remove_filter('map_meta_cap', $denyTerm, 10);
$beforeFault = $read->execute(['taxonomy' => $taxonomy, 'id' => $parent['id']]);
$transform = static function ($data) {
    $data['name'] = 'Injected native transform';
    return $data;
};
add_filter('wp_update_term_data', $transform);
$fault = $write->execute(['taxonomy' => $taxonomy, 'id' => $parent['id'], 'action' => 'update', 'expected_revision' => $beforeFault['revision'], 'fields' => ['name' => 'Expected native name']]);
remove_filter('wp_update_term_data', $transform);
$faultData = is_wp_error($fault) ? $fault->get_error_data() : [];
privateTaxCheck(is_wp_error($fault) && ($faultData['observed_id'] ?? 0) === $parent['id'] && !empty($faultData['snapshot_id']), 'Native post-dispatch verification failure retains original ID and recovery snapshot');
$afterFault = $read->execute(['taxonomy' => $taxonomy, 'id' => $parent['id']]);
$recovery = $write->execute(['taxonomy' => $taxonomy, 'id' => $parent['id'], 'action' => 'update', 'expected_revision' => $afterFault['revision'], 'snapshot_id' => $faultData['snapshot_id']]);
privateTaxCheck(!is_wp_error($recovery) && get_term($parent['id'], $taxonomy)->description === '', 'Native compensation recovers after a persistence-hook transformation');
$listing = $read->execute(['taxonomy' => $taxonomy, 'search' => 'Internal']);
privateTaxCheck(!is_wp_error($listing) && $listing['total'] >= 2 && $listing['per_page'] === 20, 'Bounded native discovery supports search and pagination');
$before = $read->execute(['taxonomy' => $taxonomy, 'id' => $parent['id']]);
update_term_meta($parent['id'], '_private_fixture', 'private');
$changed = $read->execute(['taxonomy' => $taxonomy, 'id' => $parent['id']]);
privateTaxCheck($before['revision'] !== $changed['revision'] && !str_contains(wp_json_encode($changed), 'private_fixture'), 'Private native term metadata affects keyed revisions without disclosure');
$deniedDelete = $write->execute(['taxonomy' => $taxonomy, 'id' => $parent['id'], 'action' => 'delete', 'expected_revision' => $changed['revision']]);
privateTaxCheck(is_wp_error($deniedDelete) && term_exists($parent['id'], $taxonomy), 'Irreversible deletion is explicitly refused');
$contentId = wp_insert_post(['post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Private taxonomy assignments']);
$contentState = $read->execute(['id' => $contentId]);
$assignment = ['id' => $contentId, 'action' => 'terms', 'expected_revision' => $contentState['revision'], 'fields' => ['terms' => [$taxonomy => [$parent['id'], $child['id']]]]];
$dryAssignment = $write->execute($assignment + ['dry_run' => true]);
privateTaxCheck(!is_wp_error($dryAssignment) && wp_get_object_terms($contentId, $taxonomy, ['fields' => 'ids']) === [], 'Non-REST assignment dry run does not change native relationships');
$assigned = $write->execute($assignment);
privateTaxCheck(!is_wp_error($assigned) && count(wp_get_object_terms($contentId, $taxonomy, ['fields' => 'ids'])) === 2, 'Native assign_terms supports REST-disabled relationships');
$staleAssignment = $write->execute($assignment);
privateTaxCheck(is_wp_error($staleAssignment), 'Hidden relationship fingerprints detect stale assignment revisions');
$unassigned = $write->execute(['id' => $contentId, 'action' => 'terms', 'expected_revision' => $assigned['revision'], 'snapshot_id' => $assigned['snapshot_id']]);
privateTaxCheck(!is_wp_error($unassigned) && wp_get_object_terms($contentId, $taxonomy, ['fields' => 'ids']) === [], 'Native relationship snapshot recovery restores original empty assignments');
$nextAssignment = $assignment;
$nextAssignment['expected_revision'] = $unassigned['revision'];
$fire = true;
$loseTerms = static function ($objectId, $terms, $ttIds, $name) use ($contentId, $taxonomy, &$fire): void {
    if ($fire && $objectId === $contentId && $name === $taxonomy) {
        $fire = false;
        wp_set_object_terms($objectId, [], $name);
    }
};
add_action('set_object_terms', $loseTerms, 10, 4);
$assignmentFault = $write->execute($nextAssignment);
remove_action('set_object_terms', $loseTerms, 10);
privateTaxCheck(is_wp_error($assignmentFault) && !empty($assignmentFault->get_error_data()['snapshot_id']) && $assignmentFault->get_error_data()['verified_taxonomies'] === [], 'Post-dispatch relationship loss is independently detected with recovery evidence');
$nativeAssignCap = get_taxonomy($taxonomy)->cap->assign_terms;
get_taxonomy($taxonomy)->cap->assign_terms = 'assign_internal_club_terms';
$permissionState = $read->execute(['id' => $contentId]);
$permissionDenied = $write->execute(['id' => $contentId, 'action' => 'terms', 'expected_revision' => $permissionState['revision'], 'fields' => ['terms' => [$taxonomy => [$parent['id']]]]]);
privateTaxCheck(is_wp_error($permissionDenied) && current_user_can('edit_post', $contentId), 'Native taxonomy-specific assignment permission is enforced independently of content editing');
get_taxonomy($taxonomy)->cap->assign_terms = $nativeAssignCap;
wp_delete_post($contentId, true);
wp_set_current_user(0);
privateTaxCheck(is_wp_error($read->execute(['taxonomy' => $taxonomy])), 'Anonymous native term administration remains denied');
$response = rest_do_request(new WP_REST_Request('GET', '/wp/v2/' . $taxonomy));
privateTaxCheck($response->get_status() === 404, 'Administrative MCP support does not enable an anonymous REST endpoint');
wp_set_current_user(1);
wp_delete_term($child['id'], $taxonomy);
wp_delete_term($parent['id'], $taxonomy);

wp_set_current_user(1);
$metaTerm = wp_insert_term('Native taxonomy metadata fixture', 'category');
$termTarget = ['taxonomy' => 'category', 'id' => $metaTerm['term_id'], 'mode' => 'native-meta', 'keys' => ['mcp_term_annotation']];
$termMeta = $read->execute($termTarget);
$termSaved = $write->execute($termTarget + ['action' => 'native-meta', 'expected_revision' => $termMeta['revision'], 'values' => ['mcp_term_annotation' => 'Native value']]);
privateTaxCheck(!is_wp_error($termSaved) && get_term_meta($metaTerm['term_id'], 'mcp_term_annotation', true) === 'Native value', 'Explicit unregistered term metadata uses the native term key capability');
wp_delete_term($metaTerm['term_id'], 'category');

$customTax = 'mcp_nonrest_term_caps';
register_taxonomy($customTax, 'post', ['show_in_rest' => false, 'capabilities' => ['manage_terms' => 'mcp_manage_terms', 'edit_terms' => 'mcp_edit_terms']]);
$customTermUser = wp_insert_user(['user_login' => 'term-manager-' . wp_generate_uuid4(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
$customTermManager = new WP_User($customTermUser);
$customTermManager->add_cap('mcp_manage_terms');
wp_set_current_user($customTermUser);
$customTerm = ['taxonomy' => $customTax, 'action' => 'create', 'fields' => ['name' => 'Native custom-capability term']];
privateTaxCheck(!is_wp_error($read->execute(['taxonomy' => $customTax])) && is_wp_error($write->execute($customTerm)), 'Native term screen capability permits listing but does not grant creation');
$customTermManager->add_cap('mcp_edit_terms');
wp_set_current_user(0);
wp_set_current_user($customTermUser);
$customCreated = $write->execute($customTerm);
privateTaxCheck(!is_wp_error($customCreated) && get_term($customCreated['id'], $customTax)->name === $customTerm['fields']['name'], 'Non-REST term creation follows both native admin capabilities');
wp_set_current_user(1);
wp_delete_term($customCreated['id'], $customTax);
