<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function resourceCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "PASS licensed resources $message\n";
}
function resourceCall(string $name, array $input): array
{
    $result = wp_get_ability('etchwp-mcp/' . $name)->execute($input);
    if (is_wp_error($result)) {
        throw new RuntimeException($name . ': ' . $result->get_error_message() . ' ' . wp_json_encode($result->get_error_data()));
    }
    return $result;
}
function resourceBlock(string $name, array $attrs, array $children = []): array
{
    return ['blockName' => $name, 'attrs' => $attrs, 'innerBlocks' => $children, 'innerHTML' => '', 'innerContent' => array_fill(0, count($children), null)];
}
function cmsCreate(string $kind, string $key, array $fields): array
{
    $state = resourceCall('inspect-cms', ['kind' => $kind]);
    return resourceCall('manage-cms', ['kind' => $kind, 'key' => $key, 'action' => 'create', 'fields' => $fields, 'expected_revision' => $state['revision'], 'acknowledge_global_effect' => true]);
}
if (($argv[1] ?? '') === 'definitions') {
    foreach (['team', 'match', 'sponsor'] as $type) {
        cmsCreate('post-types', 'sport_' . $type, ['label' => ucfirst($type), 'public' => true, 'show_in_rest' => true, 'has_archive' => true, 'supports' => ['title', 'editor', 'thumbnail', 'custom-fields', 'revisions']]);
    }
// Emulate the next WordPress init using the supplied native registration service.
    \Etch\Services\ContentTypeService::get_instance()->register_post_types();
    resourceCheck(post_type_exists('sport_team') && get_post_type_object('sport_match')->show_in_rest, 'Etch CMS definitions register real native public REST-enabled post types');
    $cms = resourceCall('inspect-cms', ['kind' => 'post-types']);
    $unsafe = wp_get_ability('etchwp-mcp/manage-cms')->execute(['kind' => 'post-types', 'key' => 'bad_callbacks', 'action' => 'create', 'fields' => ['public' => true, 'show_in_rest' => true, 'register_meta_box_cb' => 'phpinfo'], 'expected_revision' => $cms['revision'], 'acknowledge_global_effect' => true]);
    resourceCheck(is_wp_error($unsafe), 'CMS registration cannot introduce executable callbacks or capability bypasses');
    $taxonomy = cmsCreate('taxonomies', 'sport_division', ['args' => ['labels' => ['pluralName' => 'Divisions', 'singularName' => 'Division'], 'public' => true, 'showInRest' => true, 'hierarchical' => true], 'object_types' => ['sport_team']]);
    \Etch\Services\ContentTypeService::get_instance()->register_taxonomies();
    $group = cmsCreate('field-groups', '', ['label' => 'Match details', 'assigned_to' => ['post_types' => ['sport_match'], 'op' => 'isIn'], 'fields' => [
    ['label' => 'Team ID', 'key' => 'team_id', 'type' => 'number'], ['label' => 'Kickoff', 'key' => 'kickoff', 'type' => 'date'],
    ]]);
    resourceCheck(isset(get_option('etch_cfs')[$group['key']]), 'Field group persistence uses the supplied native CMS service');
    echo "Completed native CMS definition phase\n";
    exit;
}
// A new PHP/WordPress request is essential: native init registers the new types before REST schemas.
$group = null;
foreach (get_option('etch_cfs', []) as $key => $definition) {
    if ($definition['label'] === 'Match details') {
        $group = ['key' => (string) $key];
    }
}
resourceCheck($group !== null, 'New-request native registration retains the saved field group');
register_post_meta('sport_match', 'team_id', ['type' => 'number', 'single' => true, 'show_in_rest' => true]);
register_post_meta('sport_match', 'kickoff', ['type' => 'string', 'single' => true, 'show_in_rest' => true]);
$division = resourceCall('manage-content', ['taxonomy' => 'sport_division', 'action' => 'create', 'fields' => ['name' => 'Youth']]);
resourceCheck(term_exists($division['id'], 'sport_division') !== null, 'Native taxonomy definitions and term creation interoperate');
$team = resourceCall('manage-content', ['post_type' => 'sport_team', 'action' => 'create', 'fields' => ['title' => 'Youth team', 'terms' => ['sport_division' => [$division['id']]]]]);
resourceCheck(get_post_status($team['id']) === 'draft', 'Custom content creation defaults to a native draft');
$team = resourceCall('manage-content', ['post_type' => 'sport_team', 'action' => 'update', 'id' => $team['id'], 'expected_revision' => $team['revision'], 'fields' => ['status' => 'publish']]);
$match = resourceCall('manage-content', ['post_type' => 'sport_match', 'action' => 'create', 'fields' => ['title' => 'Youth home match', 'status' => 'publish']]);
$values = resourceCall('manage-content', ['post_type' => 'sport_match', 'id' => $match['id'], 'action' => 'values', 'expected_revision' => $match['revision'], 'values' => ['team_id' => $team['id'], 'kickoff' => '2026-12-15']]);
resourceCheck((int) get_post_meta($match['id'], 'team_id', true) === $team['id'], 'Native field-value writes persist relationship IDs with native type validation');
foreach (['revision', 'revisions'] as $removedMode) {
    foreach ([['post_type' => 'sport_match'], ['post_type' => 'sport_match', 'id' => $match['id']], ['taxonomy' => 'sport_division']] as $target) {
        resourceCheck(is_wp_error(wp_get_ability('etchwp-mcp/inspect-content')->execute($target + ['mode' => $removedMode])), 'Removed content revision inspection rejected');
    }
}
resourceCheck(is_wp_error(wp_get_ability('etchwp-mcp/manage-content')->execute(['post_type' => 'sport_match', 'id' => $match['id'], 'action' => 'restore_revision', 'expected_revision' => $values['revision']])), 'Removed historical revision mutation rejected');
$badValue = wp_get_ability('etchwp-mcp/manage-content')->execute(['post_type' => 'sport_match', 'id' => $match['id'], 'action' => 'values', 'expected_revision' => $values['revision'], 'values' => ['team_id' => 'not-a-number'], 'dry_run' => true]);
resourceCheck(is_wp_error($badValue), 'Native field sanitizer validates dry runs without persistence');
$stale = wp_get_ability('etchwp-mcp/manage-content')->execute(['post_type' => 'sport_match', 'id' => $match['id'], 'action' => 'update', 'expected_revision' => $match['revision'], 'fields' => ['title' => 'Stale']]);
resourceCheck(is_wp_error($stale) && $stale->get_error_code() === 'etchwp_mcp_revision_conflict', 'Content and field values share actionable revision conflicts');
$cms = resourceCall('inspect-cms', ['kind' => 'field-groups']);
$deleteGroup = wp_get_ability('etchwp-mcp/manage-cms')->execute(['kind' => 'field-groups', 'key' => $group['key'], 'action' => 'delete', 'expected_revision' => $cms['revision'], 'acknowledge_global_effect' => true]);
resourceCheck(is_wp_error($deleteGroup), 'Field groups with persisted values are protected from destructive removal');
$image = imagecreatetruecolor(4, 4);
ob_start();
imagepng($image);
$png = ob_get_clean();
imagedestroy($image);
$dry = resourceCall('manage-media', ['action' => 'upload', 'data_base64' => base64_encode($png), 'dry_run' => true]);
resourceCheck(!$dry['changed'] && $dry['mime_type'] === 'image/png', 'Bounded media dry run verifies real raster bytes without creating an attachment');
$media = resourceCall('manage-media', ['action' => 'upload', 'data_base64' => base64_encode($png), 'filename' => 'club-visual.png', 'fields' => ['alt_text' => 'Club visual']]);
resourceCheck(get_post_type($media['id']) === 'attachment' && is_file(get_attached_file($media['id'])), 'Base64 media transfer creates native attachment files and metadata');
foreach (['https://127.0.0.1/image.png', 'https://169.254.169.254/image.png', 'https://100.100.100.200/image.png', 'https://user@example.com/image.png', 'file:///etc/passwd'] as $url) {
    $rejected = wp_get_ability('etchwp-mcp/manage-media')->execute(['action' => 'import', 'url' => $url, 'dry_run' => true]);
    resourceCheck(is_wp_error($rejected), 'Image import rejects local/reserved/credential/unsafe scheme targets before fetching');
}
$svg = wp_get_ability('etchwp-mcp/manage-media')->execute(['action' => 'upload', 'data_base64' => base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')]);
resourceCheck(is_wp_error($svg), 'Active SVG content cannot enter the bounded raster upload path');
$mediaUpdated = resourceCall('manage-media', ['action' => 'update', 'id' => $media['id'], 'expected_revision' => $media['revision'], 'fields' => ['alt_text' => 'Edited']]);
$mediaRestored = resourceCall('manage-media', ['action' => 'restore', 'id' => $media['id'], 'expected_revision' => $mediaUpdated['revision'], 'snapshot_id' => $mediaUpdated['snapshot_id']]);
resourceCheck(get_post_meta($media['id'], '_wp_attachment_image_alt', true) === 'Club visual', 'Media metadata recovery uses native attachment persistence');
$sponsor = resourceCall('manage-content', ['post_type' => 'sport_sponsor', 'action' => 'create', 'fields' => ['title' => 'Community sponsor', 'status' => 'publish', 'featured_media' => $media['id']]]);
$fieldMedia = resourceCall('manage-media', ['action' => 'upload', 'data_base64' => base64_encode($png), 'filename' => 'sponsor-field-logo.png', 'fields' => ['title' => 'Sponsor field logo']]);
$logoGroup = cmsCreate('field-groups', '', ['label' => 'Sponsor assets', 'assigned_to' => ['post_types' => ['sport_sponsor'], 'op' => 'isIn'], 'fields' => [['label' => 'Logo', 'key' => 'sponsor_logo', 'type' => 'image']]]);
$schemaConflict = wp_get_ability('etchwp-mcp/manage-content')->execute(['post_type' => 'sport_sponsor', 'id' => $sponsor['id'], 'action' => 'values', 'expected_revision' => $sponsor['revision'], 'values' => ['sponsor_logo' => $fieldMedia['id']]]);
resourceCheck(is_wp_error($schemaConflict) && $schemaConflict->get_error_code() === 'etchwp_mcp_revision_conflict', 'Changing native field assignments invalidates stale combined content revisions');
$sponsor = resourceCall('inspect-content', ['post_type' => 'sport_sponsor', 'id' => $sponsor['id']]) + ['id' => $sponsor['id']];
resourceCall('manage-content', ['post_type' => 'sport_sponsor', 'id' => $sponsor['id'], 'action' => 'values', 'expected_revision' => $sponsor['revision'], 'values' => ['sponsor_logo' => $fieldMedia['id']]]);
resourceCheck((int) get_post_meta($sponsor['id'], 'sponsor_logo', true) === $fieldMedia['id'], 'Native image fields retain attachment identifiers without a parallel asset store');
$news = resourceCall('manage-content', ['post_type' => 'post', 'action' => 'create', 'fields' => ['title' => 'Club news', 'status' => 'publish']]);
$nav = resourceCall('manage-navigation', ['action' => 'create', 'acknowledge_global_effect' => true, 'fields' => ['name' => 'Club navigation', 'blocks' => [
    resourceBlock('core/navigation-link', ['label' => 'Teams', 'url' => get_permalink($team['id']), 'kind' => 'post-type', 'type' => 'sport_team', 'id' => $team['id']]),
    resourceBlock('core/navigation-link', ['label' => 'News', 'url' => get_permalink($news['id']), 'kind' => 'post-type', 'type' => 'post', 'id' => $news['id']]),
]]]);
$header = resourceCall('manage-library', ['kind' => 'components', 'action' => 'create', 'acknowledge_global_effect' => true, 'fields' => ['name' => 'Club header', 'key' => 'SportsHeader', 'blocks' => [resourceBlock('etch/element', ['tag' => 'header'], [resourceBlock('core/navigation', ['ref' => $nav['id']])])]]]);
$footer = resourceCall('manage-library', ['kind' => 'components', 'action' => 'create', 'acknowledge_global_effect' => true, 'fields' => ['name' => 'Club footer', 'key' => 'SportsFooter', 'blocks' => [resourceBlock('etch/text', ['content' => 'Our community club'])]]]);
$loops = resourceCall('inspect-dynamic', ['mode' => 'presets']);
$args = ['post_status' => 'publish', 'has_password' => false, 'posts_per_page' => 10];
resourceCall('manage-dynamic', ['expected_revision' => $loops['revision'], 'acknowledge_global_effect' => true, 'operations' => [
    ['op' => 'create', 'id' => 'sport-teams', 'fields' => ['name' => 'Teams', 'key' => 'sportsTeams', 'config' => ['type' => 'wp-query', 'args' => $args + ['post_type' => 'sport_team']]]],
    ['op' => 'create', 'id' => 'sport-matches', 'fields' => ['name' => 'Matches', 'key' => 'sportsMatches', 'config' => ['type' => 'wp-query', 'args' => $args + ['post_type' => 'sport_match', 'meta_query' => [['key' => 'team_id', 'value' => '$teamId', 'compare' => '=']]]]]],
    ['op' => 'create', 'id' => 'sport-sponsors', 'fields' => ['name' => 'Sponsors', 'key' => 'sportsSponsors', 'config' => ['type' => 'wp-query', 'args' => $args + ['post_type' => 'sport_sponsor']]]],
]]);
$page = resourceCall('manage-page', ['action' => 'create', 'fields' => ['title' => 'Our sports club']]);
$tree = [resourceBlock('etch/component', ['ref' => $header['id'], 'attributes' => []]), resourceBlock('etch/element', ['tag' => 'main', 'attributes' => ['class' => 'grid--2']], [
    resourceBlock('etch/loop', ['loopId' => 'sport-teams', 'itemId' => 'team'], [resourceBlock('etch/text', ['content' => '{team.title.toSlug()}']), resourceBlock('etch/loop', ['loopId' => 'sport-matches', 'itemId' => 'match', 'loopParams' => ['$teamId' => 'team.id']], [resourceBlock('etch/text', ['content' => '{match.title}: {match.meta.kickoff.dateFormat("d.m.Y")}'])])]),
    resourceBlock('etch/loop', ['loopId' => 'sport-sponsors', 'itemId' => 'sponsor'], [resourceBlock('etch/text', ['content' => '{sponsor.title}']), resourceBlock('etch/dynamic-image', ['tag' => 'img', 'attributes' => ['src' => '{sponsor.image.url}', 'alt' => 'Sponsor']])]),
]), resourceBlock('etch/component', ['ref' => $footer['id'], 'attributes' => []])];
$edited = resourceCall('edit-page', ['id' => $page['id'], 'expected_revision' => $page['revision'], 'operations' => [['op' => 'replace', 'blocks' => $tree]]]);
$GLOBALS['post'] = get_post($page['id']);
\Etch\Blocks\Global\DynamicContent\DynamicContextProvider::reset_global_context();
$html = do_blocks(get_post($page['id'])->post_content);
resourceCheck(str_contains($html, 'Youth home match') && str_contains($html, '15.12.2026') && str_contains($html, 'Community sponsor') && str_contains($html, 'Our community club') && str_contains($html, 'wp-block-navigation'), 'Native sports website renders CMS relationships, nested loops, dates, media and reusable navigation layouts together');
$navDelete = wp_get_ability('etchwp-mcp/manage-navigation')->execute(['action' => 'trash', 'id' => $nav['id'], 'expected_revision' => $nav['revision'], 'acknowledge_global_effect' => true]);
resourceCheck(is_wp_error($navDelete), 'Referenced native navigation cannot be trashed');

$purgeNav = resourceCall('manage-navigation', ['action' => 'create', 'acknowledge_global_effect' => true, 'fields' => ['name' => 'Purge navigation', 'blocks' => [resourceBlock('core/navigation-link', ['label' => 'Home', 'url' => home_url('/')])]]]);
$navArgs = ['id' => $purgeNav['id'], 'acknowledge_global_effect' => true];
$navAbility = wp_get_ability('etchwp-mcp/manage-navigation');
$trashedNav = resourceCall('manage-navigation', $navArgs + ['action' => 'trash', 'expected_revision' => $purgeNav['revision']]);
$navState = resourceCall('inspect-navigation', ['id' => $purgeNav['id']]);
$navPurgeArgs = $navArgs + ['action' => 'purge', 'expected_revision' => $navState['revision']];
resourceCheck(is_wp_error($navAbility->execute($navPurgeArgs)), 'Navigation purge requires explicit acknowledgement');
$navPurgeArgs['acknowledge_permanent_deletion'] = true;
$navPreview = $navAbility->execute($navPurgeArgs + ['dry_run' => true]);
resourceCheck(!is_wp_error($navPreview) && !$navPreview['changed'] && get_post_status($purgeNav['id']) === 'trash', 'Navigation purge preview preserves record');
$navList = resourceCall('inspect-navigation', ['status' => 'trash', 'search' => 'Purge navigation']);
resourceCheck(in_array($purgeNav['id'], array_column($navList['items'], 'id'), true), 'Trashed navigation is discoverable');
$navPurged = $navAbility->execute($navPurgeArgs);
resourceCheck(!is_wp_error($navPurged) && !get_post($purgeNav['id']) && isset($navPurged['snapshot_id']), 'Navigation purge permanently deletes record with snapshot');

foreach (['single-sport_team', 'archive-sport_match'] as $slug) {
    $template = resourceCall('manage-library', ['kind' => 'templates', 'action' => 'create', 'acknowledge_global_effect' => true, 'fields' => ['name' => $slug, 'slug' => $slug, 'blocks' => $tree]]);
    resourceCheck(get_block_template(get_stylesheet() . '//' . $slug, 'wp_template') !== null, 'Native sports single/archive templates resolve through WordPress hierarchy');
}
$acss = resourceCall('inspect-acss', ['mode' => 'status']);
$generated = resourceCall('manage-acss', ['action' => 'regenerate', 'expected_revision' => $acss['revision'], 'acknowledge_global_effect' => true]);
resourceCheck($generated['generation_verified'], 'Native ACSS regeneration remains interoperable with the completed sports workflow');
$currentMatch = resourceCall('inspect-content', ['post_type' => 'sport_match', 'id' => $match['id']]);
$changedMatch = resourceCall('manage-content', ['post_type' => 'sport_match', 'id' => $match['id'], 'action' => 'update', 'expected_revision' => $currentMatch['revision'], 'fields' => ['title' => 'Edited match']]);
$restoredMatch = resourceCall('manage-content', ['post_type' => 'sport_match', 'id' => $match['id'], 'action' => 'restore', 'expected_revision' => $changedMatch['revision'], 'snapshot_id' => $changedMatch['snapshot_id']]);
resourceCheck(get_post($match['id'])->post_title === 'Youth home match', 'Custom content snapshots restore through native post and field-value APIs');
$author = get_user_by('login', 'styles-author');
wp_set_current_user($author->ID);
$permission = wp_get_ability('etchwp-mcp/manage-content')->execute(['post_type' => 'sport_match', 'id' => $match['id'], 'action' => 'update', 'expected_revision' => $restoredMatch['revision'], 'fields' => ['title' => 'Denied']]);
resourceCheck(is_wp_error($permission), 'Native content object permissions deny editing another author content');
foreach (['manage-cms' => ['kind' => 'post-types', 'action' => 'create'], 'manage-navigation' => ['action' => 'create']] as $ability => $payload) {
    resourceCheck(is_wp_error(wp_get_ability('etchwp-mcp/' . $ability)->execute($payload)), 'Global CMS/navigation mutations remain denied to ordinary authors');
}
wp_set_current_user(1);
foreach (['this.title.htmlDecode()', 'this.title.dateFormat(user.password)', 'this.title.truncateChars(1000000)'] as $expression) {
    try {
        \EtchWpMcp\DynamicPolicy::expression($expression, 'post');
        throw new RuntimeException('Unsafe modifier accepted');
    } catch (InvalidArgumentException $error) {
        resourceCheck(true, 'Unverified modifier families and expression arguments remain rejected');
    }
}
register_post_type('route_collision', ['public' => true, 'show_in_rest' => true, 'rest_base' => 'users']);
$collision = wp_get_ability('etchwp-mcp/manage-content')->execute(['post_type' => 'route_collision', 'action' => 'create', 'fields' => ['title' => 'Wrong collection']]);
resourceCheck(is_wp_error($collision) && !$collision->get_error_data()['save_dispatched'], 'Externally registered REST collisions cannot redirect content authoring into another native resource');
echo "Completed licensed native resource sports phase\n";
