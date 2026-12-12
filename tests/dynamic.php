<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function dynamicCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "PASS licensed dynamic $message\n";
}
function dynamicWrite(array $operations, bool $dry = false): mixed
{
    $read = wp_get_ability('etchwp-mcp/inspect-dynamic')->execute(['mode' => 'presets']);
    return wp_get_ability('etchwp-mcp/manage-dynamic')->execute(['expected_revision' => $read['revision'], 'acknowledge_global_effect' => true, 'operations' => $operations, 'dry_run' => $dry]);
}
function dynamicBlock(string $name, array $attrs, array $children = []): array
{
    return ['blockName' => $name, 'attrs' => $attrs, 'innerBlocks' => $children, 'innerHTML' => '', 'innerContent' => array_fill(0, count($children), null)];
}
register_post_type('club_team', ['public' => true, 'show_in_rest' => true, 'supports' => ['title', 'custom-fields']]);
register_post_meta('club_team', 'team_level', ['single' => true, 'type' => 'string', 'show_in_rest' => true]);
$team = wp_insert_post(['post_type' => 'club_team', 'post_title' => 'First team', 'post_status' => 'publish']);
update_post_meta($team, 'team_level', 'Senior');
update_post_meta($team, 'unregistered_url', 'https://example.org/unregistered');
$private = wp_insert_post(['post_type' => 'club_team', 'post_title' => 'Private team', 'post_status' => 'private']);
$preset = ['name' => 'Club teams', 'key' => 'clubTeams', 'global' => true, 'config' => ['type' => 'wp-query', 'args' => ['post_type' => 'club_team', 'post_status' => 'publish', 'has_password' => false, 'posts_per_page' => 10, 'orderby' => 'title', 'order' => 'ASC']]];
$op = ['op' => 'create', 'id' => 'club-teams', 'fields' => $preset];
$dry = dynamicWrite([$op], true);
dynamicCheck(!is_wp_error($dry) && !isset(get_option('etch_loops', [])['club-teams']), 'Preset dry run validates without native writes');
$saved = dynamicWrite([$op]);
if (is_wp_error($saved)) {
    throw new RuntimeException($saved->get_error_message());
}
dynamicCheck(get_option('etch_loops')['club-teams'] === $preset, 'Query preset persists through native loop collection route');
$preview = wp_get_ability('etchwp-mcp/inspect-dynamic')->execute(['mode' => 'preview', 'id' => 'club-teams']);
dynamicCheck(!is_wp_error($preview) && count($preview['document']['data']) === 1, 'Native safe query preview excludes private posts');
$blocks = [dynamicBlock('etch/loop', ['loopId' => 'club-teams', 'itemId' => 'team', 'indexId' => 'teamIndex'], [
    dynamicBlock('etch/element', ['tag' => 'a', 'attributes' => ['href' => '{team.permalink.full}']], [dynamicBlock('etch/text', ['content' => '{team.title}: {team.meta.team_level}'])]),
])];
$page = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'create', 'fields' => ['title' => 'Club teams page']]);
$pageId = $page['id'];
$edited = wp_get_ability('etchwp-mcp/edit-page')->execute(['id' => $pageId, 'expected_revision' => $page['revision'], 'operations' => [['op' => 'replace', 'blocks' => $blocks]]]);
if (is_wp_error($edited)) {
    throw new RuntimeException($edited->get_error_message());
}
$html = do_blocks(get_post($pageId)->post_content);
dynamicCheck(str_contains($html, 'First team') && str_contains($html, 'Senior') && !str_contains($html, 'Private team'), 'Native frontend loop resolves public CPT text, registered metadata and links');
$delete = dynamicWrite([['op' => 'delete', 'id' => 'club-teams']]);
dynamicCheck(is_wp_error($delete), 'Referenced loop presets cannot be deleted');
$unsafe = $preset;
$unsafe['config']['args']['post_status'] = 'private';
dynamicCheck(!is_wp_error(dynamicWrite([['op' => 'update', 'id' => 'club-teams', 'fields' => $unsafe]], true)), 'Native private query configuration can be authored without publishing it');
$unsafe['config']['args']['post_status'] = 'publish';
$unsafe['config']['args']['meta_key'] = '_private';
dynamicCheck(!is_wp_error(dynamicWrite([['op' => 'update', 'id' => 'club-teams', 'fields' => $unsafe]], true)), 'Native protected metadata query filter can be authored');
$copy = dynamicWrite([['op' => 'duplicate', 'id' => 'club-teams', 'new_id' => 'club-teams-copy', 'fields' => ['key' => 'clubTeamsCopy']]]);
dynamicCheck(!is_wp_error($copy), 'Native query presets duplicate with distinct IDs and keys');
$deleted = dynamicWrite([['op' => 'delete', 'id' => 'club-teams-copy']]);
dynamicCheck(!is_wp_error($deleted), 'Unused query preset deletion persists');
$restored = dynamicWrite([['op' => 'restore', 'snapshot_id' => $deleted['snapshot_id']]]);
dynamicCheck(!is_wp_error($restored) && isset(get_option('etch_loops')['club-teams-copy']), 'Native loop recovery restores prior collection state');
$catalogue = wp_get_ability('etchwp-mcp/inspect-dynamic')->execute(['mode' => 'catalogue']);
dynamicCheck(in_array('club_team', array_column($catalogue['post_types'], 'name'), true), 'Catalogue returns Etch post-type discovery');
$filtered = $preset;
$filtered['config']['args']['meta_query'] = [['key' => 'team_level', 'value' => 'Senior', 'compare' => '=']];
dynamicCheck(!is_wp_error(dynamicWrite([['op' => 'update', 'id' => 'club-teams', 'fields' => $filtered]])), 'Public registered custom-field filters persist natively');
$terms = ['name' => 'Club categories', 'key' => 'clubCategories', 'global' => true, 'config' => ['type' => 'wp-terms', 'args' => ['taxonomy' => 'category', 'number' => 10, 'hide_empty' => false]]];
dynamicCheck(!is_wp_error(dynamicWrite([['op' => 'create', 'id' => 'club-categories', 'fields' => $terms]])), 'Public taxonomy query presets use native term schemas');
$condition = dynamicBlock('etch/condition', ['condition' => ['leftHand' => 'props.items.length()', 'operator' => 'isFalsy']], [dynamicBlock('etch/text', ['content' => 'No sponsors yet'])]);
$emptyComponent = wp_get_ability('etchwp-mcp/manage-library')->execute(['kind' => 'components', 'action' => 'create', 'acknowledge_global_effect' => true, 'fields' => ['name' => 'Empty sponsor list', 'key' => 'EmptySponsorList', 'blocks' => [$condition], 'properties' => [['key' => 'items', 'name' => 'Items', 'type' => ['primitive' => 'array'], 'default' => []]]]]);
if (is_wp_error($emptyComponent)) {
    throw new RuntimeException($emptyComponent->get_error_message());
}
$emptyHtml = do_blocks(serialize_blocks([dynamicBlock('etch/component', ['ref' => $emptyComponent['id'], 'attributes' => []])]));
dynamicCheck(str_contains($emptyHtml, 'No sponsors yet'), 'Native conditions and array length expressions render an empty state');
register_post_type('club_sponsor', ['public' => true, 'publicly_queryable' => false, 'show_in_rest' => true]);
register_post_type('club_internal', ['public' => false, 'show_in_rest' => true]);
wp_insert_post(['post_type' => 'club_sponsor', 'post_title' => 'Visible sponsor', 'post_status' => 'publish']);
wp_insert_post(['post_type' => 'club_sponsor', 'post_title' => 'Private sponsor', 'post_status' => 'private']);
wp_insert_post(['post_type' => 'club_sponsor', 'post_title' => 'Protected sponsor', 'post_status' => 'publish', 'post_password' => 'secret']);
$sponsorPreset = $preset;
$sponsorPreset['name'] = 'Club sponsors';
$sponsorPreset['key'] = 'clubSponsors';
$sponsorPreset['config']['args']['post_type'] = 'club_sponsor';
dynamicCheck(!is_wp_error(dynamicWrite([['op' => 'create', 'id' => 'club-sponsors', 'fields' => $sponsorPreset]])), 'Public CPT without single routes supports internal loops');
$sponsorPreview = wp_get_ability('etchwp-mcp/inspect-dynamic')->execute(['mode' => 'preview', 'id' => 'club-sponsors']);
dynamicCheck(!is_wp_error($sponsorPreview) && count($sponsorPreview['document']['data']) === 1, 'Internal loop excludes private and password-protected sponsors');
$sponsorBlocks = [dynamicBlock('etch/loop', ['loopId' => 'club-sponsors', 'itemId' => 'sponsor'], [dynamicBlock('etch/text', ['content' => '{sponsor.title}'])])];
$sponsorHtml = do_blocks(serialize_blocks($sponsorBlocks));
dynamicCheck(str_contains($sponsorHtml, 'Visible sponsor') && !str_contains($sponsorHtml, 'Private sponsor') && !str_contains($sponsorHtml, 'Protected sponsor'), 'Native internal loop renders only public unprotected sponsors');
$sponsorPreset['config']['args']['post_type'] = 'club_internal';
dynamicCheck(!is_wp_error(dynamicWrite([['op' => 'update', 'id' => 'club-sponsors', 'fields' => $sponsorPreset]], true)), 'Native non-public CPT query configuration can be authored');
register_post_meta('club_team', 'team_url', ['single' => true, 'type' => 'string', 'show_in_rest' => true]);
$urlBlocks = [dynamicBlock('etch/loop', ['loopId' => 'club-teams', 'itemId' => 'team'], [
    dynamicBlock('etch/element', ['tag' => 'a', 'attributes' => ['href' => '{team.meta.team_url}']], [dynamicBlock('etch/text', ['content' => 'Sponsor link'])]),
])];
update_post_meta($team, 'team_url', 'https://example.org/sponsor');
$urlEditor = new \EtchWpMcp\BlockEditor('');
$urlEditor->apply([['op' => 'replace', 'blocks' => $urlBlocks]]);
$urlContent = $urlEditor->content();
dynamicCheck(str_contains(do_blocks($urlContent), 'href="https://example.org/sponsor"'), 'Registered public URL metadata renders through native Etch');
update_post_meta($team, 'team_url', 'javascript:alert(1)');
dynamicCheck(!preg_match('/href\s*=\s*["\x27]\s*javascript:/i', do_blocks($urlContent)), 'Native renderer rejects script URLs from raw metadata');
update_post_meta($team, 'team_url', 'https://example.org/" onclick="alert(1)');
$urlHtml = do_blocks($urlContent);
$processor = new WP_HTML_Tag_Processor($urlHtml);
dynamicCheck($processor->next_tag('A') && $processor->get_attribute('onclick') === null, 'Native renderer escapes injected attribute delimiters');
$urlBlocks[0]['innerBlocks'][0]['attrs']['attributes']['href'] = '{team.meta.unregistered_url}';
$editorId = wp_insert_user(['user_login' => 'dynamic-policy-editor', 'user_pass' => wp_generate_password(), 'role' => 'editor']);
dynamicCheck(!is_wp_error($editorId), 'Regression editor account created');
$adminId = get_current_user_id();
$largePreset = $preset;
$largePreset['config']['args']['posts_per_page'] = 51;
dynamicCheck(!is_wp_error(dynamicWrite([['op' => 'update', 'id' => 'club-teams', 'fields' => $largePreset]], true)), 'Etch accepts larger query pages');
$unregistered = wp_get_ability('etchwp-mcp/edit-page')->execute(['id' => $pageId, 'expected_revision' => $edited['revision'], 'operations' => [['op' => 'replace', 'blocks' => $urlBlocks]]]);
if (is_wp_error($unregistered)) {
    throw new RuntimeException($unregistered->get_error_message());
}
dynamicCheck(str_contains(do_blocks(get_post($pageId)->post_content), 'https://example.org/unregistered'), 'Etch renders unregistered URL metadata saved through MCP');
wp_set_current_user($editorId);
try {
    $nativePermission = \EtchWpMcp\EtchGateway::permission(new WP_REST_Request('PUT', '/etch-api/loops')) === null;
    dynamicCheck(\EtchWpMcp\DynamicAbilities::canWrite() === $nativePermission, 'Loop authoring follows native route permission');
} finally {
    wp_set_current_user($adminId);
}
echo "Completed licensed dynamic phase\n";

$userPreset = ['name' => 'Selected users', 'key' => 'selectedUsers', 'global' => true, 'config' => ['type' => 'wp-users', 'args' => ['include' => [1], 'number' => 1]]];
dynamicCheck(!is_wp_error(dynamicWrite([['op' => 'create', 'id' => 'selected-users', 'fields' => $userPreset]], true)), 'Native user query accepts explicit inclusion');
$userPreset['config']['args']['include'] = '$ids';
dynamicCheck(!is_wp_error(dynamicWrite([['op' => 'create', 'id' => 'selected-users', 'fields' => $userPreset]], true)), 'Native user query accepts dynamic inclusion');
$userPreset['config']['args']['number'] = 100;
dynamicCheck(!is_wp_error(dynamicWrite([['op' => 'create', 'id' => 'selected-users', 'fields' => $userPreset]], true)), 'Native user query retains native page size');

$userPreset['config']['args'] = ['include' => [1], 'number' => 1];
dynamicCheck(!is_wp_error(dynamicWrite([['op' => 'create', 'id' => 'selected-users', 'fields' => $userPreset]])), 'Native user query persists');
$userBlocks = [dynamicBlock('etch/loop', ['loopId' => 'selected-users', 'itemId' => 'person'], [dynamicBlock('etch/text', ['content' => 'Selected user: {person.id}'])])];
$userHtml = do_blocks(serialize_blocks($userBlocks));
dynamicCheck(str_contains($userHtml, 'Selected user: 1'), 'Native user query renders selected user ID');

$userRequest = new WP_REST_Request('GET', '/etch-api/queries/wp-users');
$userRequest->set_query_params(['query_args' => wp_json_encode($userPreset['config']['args'])]);
$nativeUsers = rest_do_request($userRequest);
$mcpUsers = wp_get_ability('etchwp-mcp/inspect-dynamic')->execute(['mode' => 'preview', 'id' => 'selected-users']);
dynamicCheck(!$nativeUsers->is_error() && !is_wp_error($mcpUsers) && wp_json_encode($nativeUsers->get_data()) === wp_json_encode($mcpUsers['document']), 'User query preview matches the authenticated native Etch user query');
