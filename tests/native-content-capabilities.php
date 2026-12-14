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
// Exercise lifecycle checks with a native script seeded by a trusted administrator.
wp_set_current_user(1);
$scriptBlock = ['blockName' => 'etch/element', 'attrs' => ['tag' => 'div', 'attributes' => ['class' => 'script-fixture'], 'script' => ['code' => base64_encode('console.log("cms-fixture");')]], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []];
$scriptContent = serialize_blocks([$scriptBlock]);
wp_update_post(wp_slash(['ID' => $id, 'post_content' => $scriptContent]));
wp_set_current_user($userId);
contentCapabilityCheck(current_user_can('edit_post', $id) && current_user_can('publish_club_cap_records') && !current_user_can('unfiltered_html'), 'Restricted CMS fixture has edit and publish permissions without script permission');
$before = $read->execute(['post_type' => 'club_cap_record', 'id' => $id]);
contentCapabilityCheck(!is_wp_error($before), 'Restricted CMS script fixture is readable');
foreach (['publish', 'private', 'future'] as $status) {
    $fields = ['status' => $status];
    if ($status === 'future') {
        $fields['date'] = gmdate('Y-m-d\\TH:i:s', time() + 86400);
    }
    $result = $write->execute(['post_type' => 'club_cap_record', 'id' => $id, 'action' => 'update', 'expected_revision' => $before['revision'], 'fields' => $fields]);
    contentCapabilityCheck(is_wp_error($result) && str_contains($result->get_error_message(), 'unfiltered_html'), 'Restricted CMS script publication denied: ' . $status);
    contentCapabilityCheck(get_post_status($id) === 'draft' && get_post($id)->post_content === $scriptContent, 'Denied CMS publication leaves content and status unchanged');
}
$updated = $write->execute(['post_type' => 'club_cap_record', 'id' => $id, 'action' => 'update', 'expected_revision' => $before['revision'], 'fields' => ['title' => 'Snapshot fixture']]);
contentCapabilityCheck(!is_wp_error($updated) && !empty($updated['snapshot_id']), 'Ordinary CMS metadata update retains script and creates recovery snapshot');
foreach (['restore', 'update'] as $action) {
    $result = $write->execute(['post_type' => 'club_cap_record', 'id' => $id, 'action' => $action, 'expected_revision' => $updated['revision'], 'snapshot_id' => $updated['snapshot_id']]);
    contentCapabilityCheck(is_wp_error($result) && str_contains($result->get_error_message(), 'unfiltered_html'), 'Restricted CMS script snapshot denied through ' . $action);
    contentCapabilityCheck(get_post($id)->post_title === 'Snapshot fixture' && get_post($id)->post_content === $scriptContent && get_post_status($id) === 'draft', 'Denied CMS snapshot leaves record unchanged');
}
$user->remove_cap('edit_club_cap_records');
$user->remove_cap('edit_others_club_cap_records');
wp_set_current_user(0);
wp_set_current_user($userId);
contentCapabilityCheck(!current_user_can('edit_post', $id) && is_wp_error($read->execute(['post_type' => 'club_cap_record', 'id' => $id])), 'Revoked native object capability is enforced immediately');
wp_set_current_user(0);
contentCapabilityCheck(is_wp_error($read->execute(['post_type' => 'club_cap_record', 'id' => $id])), 'Anonymous inspection remains denied');
wp_set_current_user(1);
wp_delete_post($id, true);
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user($userId);

// Simulate request-dependent REST presentation classes without changing stored content.
$revisionFixture = wp_insert_post(['post_type' => 'post', 'post_title' => 'Revision fixture', 'post_status' => 'draft']);
$classCounter = 0;
$classFilter = static function ($response, $post) use ($revisionFixture, &$classCounter) {
    if ($post->ID === $revisionFixture) {
        $data = $response->get_data();
        $data['class_list'] = ['fixture-' . ++$classCounter];
        $response->set_data($data);
    }
    return $response;
};
add_filter('rest_prepare_post', $classFilter, 10, 2);
$revisionInput = ['post_type' => 'post', 'id' => $revisionFixture];
$first = $read->execute($revisionInput);
$second = $read->execute($revisionInput);
contentCapabilityCheck(!is_wp_error($first) && !is_wp_error($second) && $first['document']['class_list'] !== $second['document']['class_list'] && $first['revision'] === $second['revision'], 'Generated REST classes do not invalidate content revisions');
$category = wp_insert_term('Revision fixture ' . wp_generate_uuid4(), 'category');
$assigned = $write->execute($revisionInput + ['action' => 'terms', 'expected_revision' => $first['revision'], 'fields' => ['terms' => ['category' => [(int) $category['term_id']]]]]);
contentCapabilityCheck(!is_wp_error($assigned) && wp_get_post_categories($revisionFixture) === [(int) $category['term_id']], 'Native term assignment succeeds despite changing REST classes');
$beforeEdit = $read->execute($revisionInput);
wp_update_post(['ID' => $revisionFixture, 'post_title' => 'Concurrent edit']);
$conflict = $write->execute($revisionInput + ['action' => 'terms', 'expected_revision' => $beforeEdit['revision'], 'fields' => ['terms' => ['category' => []]]]);
contentCapabilityCheck(is_wp_error($conflict) && $conflict->get_error_code() === 'etchwp_mcp_revision_conflict' && wp_get_post_categories($revisionFixture) === [(int) $category['term_id']], 'Stored content changes still reject stale term assignments');
remove_filter('rest_prepare_post', $classFilter, 10);
wp_delete_post($revisionFixture, true);
wp_delete_term($category['term_id'], 'category');

$type = 'mcp_private_cpt';
register_post_type($type, ['show_ui' => true, 'show_in_rest' => false, 'public' => false, 'map_meta_cap' => true, 'supports' => ['title', 'editor']]);
$authorId = wp_insert_user(['user_login' => 'native-cpt-' . wp_generate_uuid4(), 'user_pass' => wp_generate_password(), 'role' => 'author']);
$otherId = wp_insert_post(['post_type' => $type, 'post_title' => 'Other private draft', 'post_status' => 'draft']);
wp_set_current_user($authorId);
$blocks = parse_blocks('<!-- wp:heading --><h2>Private native content</h2><!-- /wp:heading -->');
$created = $write->execute(['post_type' => $type, 'action' => 'create', 'fields' => ['title' => 'Native private draft', 'blocks' => $blocks]]);
contentCapabilityCheck(!is_wp_error($created) && parse_blocks(get_post($created['id'])->post_content) === $blocks, 'WordPress saves draft blocks without REST registration');
$privateId = $created['id'];
contentCapabilityCheck(!get_post_type_object($type)->show_in_rest && is_wp_error($read->execute(['post_type' => $type, 'id' => $otherId])), 'Private CPT remains unregistered for REST and native object denial is enforced');
$listing = $read->execute(['post_type' => $type, 'statuses' => ['draft']]);
contentCapabilityCheck(!is_wp_error($listing) && array_column($listing['items'], 'id') === [$privateId], 'Direct edit-context list omits the other author’s draft');
$metadata = ['post_type' => $type, 'id' => $privateId, 'mode' => 'native-meta', 'keys' => ['mcp_fixture_note']];
$metaBefore = $read->execute($metadata);
$metaSaved = $write->execute($metadata + ['action' => 'native-meta', 'expected_revision' => $metaBefore['revision'], 'values' => ['mcp_fixture_note' => 'Native note']]);
contentCapabilityCheck(!is_wp_error($metaSaved) && get_post_meta($privateId, 'mcp_fixture_note', true) === 'Native note', 'Explicit unregistered metadata follows native key authorization');
$authorDenied = $write->execute(['post_type' => $type, 'id' => $otherId, 'action' => 'update', 'expected_revision' => $created['revision'], 'fields' => ['title' => 'Denied']]);
contentCapabilityCheck(is_wp_error($authorDenied) && get_post($otherId)->post_title === 'Other private draft', 'Direct object authorization applies before dispatch');
$privateState = $read->execute(['post_type' => $type, 'id' => $privateId]);
$trashed = $write->execute(['post_type' => $type, 'id' => $privateId, 'action' => 'trash', 'expected_revision' => $privateState['revision']]);
contentCapabilityCheck(!is_wp_error($trashed) && get_post_status($privateId) === 'trash', 'Non-REST post uses native trash');
$restored = $write->execute(['post_type' => $type, 'id' => $privateId, 'action' => 'restore', 'expected_revision' => $trashed['revision']]);
contentCapabilityCheck(!is_wp_error($restored) && get_post_status($privateId) === 'draft', 'Non-REST post uses native untrash');
wp_set_current_user(1);
wp_delete_post($otherId, true);
wp_delete_post($privateId, true);
wp_delete_user($authorId);

$etchRole = wp_insert_user(['user_login' => 'etch-object-' . wp_generate_uuid4(), 'user_pass' => wp_generate_password(), 'role' => 'author']);
$etchUser = new WP_User($etchRole);
$etchUser->add_cap('manage_options');
$etchUser->add_cap('edit_pages');
$foreignPage = wp_insert_post(['post_type' => 'page', 'post_title' => 'Other user’s page', 'post_status' => 'draft']);
$ownPage = wp_insert_post(['post_type' => 'page', 'post_title' => 'Owned page', 'post_status' => 'draft', 'post_author' => $etchRole]);
wp_set_current_user($etchRole);
$editPage = wp_get_ability('etchwp-mcp/edit-page');
$foreignRevision = \EtchWpMcp\PageAbilities::fingerprint(get_post($foreignPage));
$ops = [['op' => 'replace', 'blocks' => $blocks]];
contentCapabilityCheck(\EtchWpMcp\EtchGateway::canSave($foreignPage) === null && !current_user_can('edit_post', $foreignPage), 'Etch site-level block route permission does not establish WordPress object access');
contentCapabilityCheck(is_wp_error($editPage->execute(['id' => $foreignPage, 'expected_revision' => $foreignRevision, 'operations' => $ops])) && get_post($foreignPage)->post_content === '', 'MCP keeps the native WordPress object boundary before Etch dispatch');
$ownEdit = $editPage->execute(['id' => $ownPage, 'expected_revision' => \EtchWpMcp\PageAbilities::fingerprint(get_post($ownPage)), 'operations' => $ops]);
contentCapabilityCheck(!is_wp_error($ownEdit) && parse_blocks(get_post($ownPage)->post_content) === $blocks, 'The same custom capability user can save their own page');
wp_set_current_user(1);
wp_delete_post($foreignPage, true);
wp_delete_post($ownPage, true);
wp_delete_user($etchRole);
