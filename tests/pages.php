<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

use EtchWpMcp\PageAbilities;

$_SERVER['HTTP_HOST'] = 'localhost';
define('WP_USE_THEMES', false);
require '/var/www/html/wp-load.php';

function pageCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "PASS $message\n";
}

function callPage(string $name, array $input): mixed
{
    return wp_get_ability('etchwp-mcp/' . $name)->execute($input);
}

function goodPage(string $name, array $input): array
{
    $result = callPage($name, $input);
    if (is_wp_error($result)) {
        throw new RuntimeException($name . ': ' . $result->get_error_message());
    }
    return $result;
}

function pageHash(int $id): string
{
    clean_post_cache($id);
    return PageAbilities::fingerprint(get_post($id));
}

function nativeText(string $content): array
{
    return ['blockName' => 'etch/text', 'attrs' => ['content' => $content], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []];
}

function nativeElement(string $tag, array $children = [], array $attrs = []): array
{
    return ['blockName' => 'etch/element', 'attrs' => ['tag' => $tag, 'attributes' => $attrs],
        'innerBlocks' => $children, 'innerHTML' => '', 'innerContent' => array_fill(0, count($children), null)];
}

wp_set_current_user(1);
$created = goodPage('manage-page', ['action' => 'create', 'fields' => ['title' => 'Native authoring fixture', 'slug' => 'native-authoring']]);
$id = $created['id'];
pageCheck(get_post($id)->post_status === 'draft', 'Page creation defaults to draft');
$schedule = callPage('manage-page', ['action' => 'create', 'fields' => ['status' => 'future'], 'dry_run' => true]);
pageCheck(is_wp_error($schedule), 'Scheduled status cannot silently publish without a future date');
$schedule = goodPage('manage-page', ['action' => 'create', 'fields' => ['title' => 'Scheduled draft', 'status' => 'future', 'date' => '2030-01-01T12:00:00Z']]);
pageCheck(get_post_status($schedule['id']) === 'future', 'Explicit future date schedules publication');
$before = get_post($id)->post_content;
$ops = [
    ['op' => 'insert', 'block' => nativeElement('section'), 'as' => 'hero'],
    ['op' => 'insert', 'parent' => 'hero', 'block' => nativeElement('div', [nativeElement('h1', [nativeText('Welcome')])]), 'as' => 'container'],
    ['op' => 'insert', 'parent' => 'container', 'block' => nativeElement('a', [nativeText('Contact us')], ['href' => '/contact', 'class' => 'button'])],
    ['op' => 'update', 'target' => 'hero', 'patch' => ['styles' => ['style-one'], 'attributes' => ['class' => 'hero']]],
];
$dry = goodPage('edit-page', ['id' => $id, 'expected_revision' => pageHash($id), 'operations' => $ops, 'dry_run' => true]);
pageCheck(!$dry['changed'] && $dry['would_change'] && get_post($id)->post_content === $before, 'Dry run validates complete batch without saving');
$saves = (int) get_option('etch_fixture_save_count', 0);
$edited = goodPage('edit-page', ['id' => $id, 'expected_revision' => pageHash($id), 'operations' => $ops]);
pageCheck($edited['changed'] && (int) get_option('etch_fixture_save_count') === $saves + 1, 'Ordered batch with earlier references saves once through Etch route');
$parsed = parse_blocks(get_post($id)->post_content);
pageCheck($parsed[0]['attrs']['tag'] === 'section' && $parsed[0]['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'][0]['attrs']['content'] === 'Welcome', 'Native nested construction survives WordPress serialization');
$read = goodPage('inspect-page', ['id' => $id, 'per_page' => 2]);
pageCheck(count($read['items']) === 2 && $read['has_more'] && $read['items'][1]['path'] === [0, 0], 'Complete block records have explicit paths and pagination');
$subtree = goodPage('inspect-page', ['id' => $id, 'path' => [0, 0, 0]]);
pageCheck(count($subtree['items']) === 2 && $subtree['items'][0]['path'] === [0, 0, 0], 'Subtree inspection retains absolute paths');
$raw = goodPage('inspect-page', ['id' => $id, 'mode' => 'raw']);
pageCheck(base64_decode($raw['content']) === get_post($id)->post_content && !$raw['has_more'], 'Raw serialized bytes and content fingerprint are available');
$media = wp_insert_attachment(['post_title' => 'Independent image fixture', 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit']);
update_post_meta($media, '_wp_attached_file', 'native-fixture.jpg');
$mediaUrl = wp_get_attachment_url($media);
goodPage('edit-page', ['id' => $id, 'expected_revision' => pageHash($id), 'operations' => [
    ['op' => 'insert', 'block' => nativeElement('img', [], ['src' => $mediaUrl, 'alt' => 'Fixture image', 'loading' => 'lazy'])],
    ['op' => 'insert', 'block' => nativeElement('button', [nativeText('Open')], ['type' => 'button', 'class' => 'button'])],
]]);
pageCheck(parse_blocks(get_post($id)->post_content)[1]['attrs']['attributes']['src'] === $mediaUrl, 'Native images resolve existing media and buttons retain text/type/class');
$saves += 1;
$hash = pageHash($id);
$content = get_post($id)->post_content;
$invalid = callPage('edit-page', ['id' => $id, 'expected_revision' => $hash, 'operations' => [
    ['op' => 'insert', 'block' => nativeText('Never saved')], ['op' => 'remove', 'target' => [900]],
]]);
pageCheck(is_wp_error($invalid) && get_post($id)->post_content === $content && (int) get_option('etch_fixture_save_count') === $saves + 1, 'Invalid late operation rejects entire batch with no partial persistence');
foreach (
    [
    [['op' => 'move', 'target' => [0], 'parent' => [0, 0]]],
    [['op' => 'update', 'target' => [0], 'patch' => ['attributes' => ['onclick' => 'bad()']]]],
    [['op' => 'insert', 'block' => nativeElement('a', [], ['href' => 'javascript:alert(1)'])]],
    [['op' => 'insert', 'block' => nativeElement('script')]],
    [['op' => 'insert', 'block' => nativeElement('p', [nativeElement('section')])]],
    [['op' => 'insert', 'parent' => 'missing-ref', 'block' => nativeText('test')]],
    ] as $badOps
) {
    pageCheck(is_wp_error(callPage('edit-page', ['id' => $id, 'expected_revision' => $hash, 'operations' => $badOps])) && get_post($id)->post_content === $content, 'Reject invalid structure, reference or unsafe authored content');
}
$nativeInput = [
    nativeText('{this.meta.unregistered} [gallery]'),
    nativeElement('img', [], ['src' => 'https://example.invalid/external.jpg', 'decoding' => 'async']),
    nativeElement('details', [nativeElement('summary', [nativeText('Native disclosure')])]),
];
$nativeInputDry = goodPage('edit-page', ['id' => $id, 'expected_revision' => $hash, 'dry_run' => true,
    'operations' => [['op' => 'replace', 'blocks' => $nativeInput]]]);
pageCheck(!$nativeInputDry['changed'] && get_post($id)->post_content === $content, 'Etch authoring accepts native expressions, shortcodes and external image URLs without dispatch in dry run');
$edited = goodPage('edit-page', ['id' => $id, 'expected_revision' => $hash, 'operations' => [
    ['op' => 'duplicate', 'target' => [0, 0, 0], 'parent' => [0, 0], 'as' => 'copy'],
    ['op' => 'move', 'target' => 'copy', 'parent' => [], 'index' => 0],
    ['op' => 'update', 'target' => [0, 0], 'patch' => ['content' => '<strong>Updated</strong>']],
    ['op' => 'remove', 'target' => [1, 0, 0]],
]]);
pageCheck(parse_blocks(get_post($id)->post_content)[0]['innerBlocks'][0]['attrs']['content'] === '<strong>Updated</strong>', 'Duplicate, move, rich text update and remove execute in order');
$conflict = callPage('edit-page', ['id' => $id, 'expected_revision' => $hash, 'operations' => [['op' => 'remove', 'target' => [0]]]]);
pageCheck(is_wp_error($conflict) && $conflict->get_error_code() === 'etchwp_mcp_revision_conflict', 'Stale content fingerprint returns explicit conflict');
$conflict = callPage('inspect-page', ['id' => $id, 'expected_revision' => $hash]);
pageCheck(is_wp_error($conflict), 'Paginated inspection can be pinned to a revision');
// Independent preservation fixture: intentionally includes unknown blocks, dynamic data and freeform content.
$opaque = "before\n<!-- wp:vendor/unknown {\"custom\":{\"expression\":\"{props.value}\",\"ref\":19}} -->raw<span>value</span><!-- wp:etch/component {\"ref\":77,\"attributes\":{\"title\":\"{props.title}\"}} /--><!-- /wp:vendor/unknown -->after\n";
$existingElement = nativeElement('div', [nativeText('Known')], ['data-existing' => '{this.title}']);
$existingElement['innerHTML'] = "\n\n";
$existingElement['innerContent'] = ["\n", null, "\n"];
wp_update_post(wp_slash(['ID' => $id, 'post_content' => $opaque . serialize_blocks([$existingElement])]));
$unknownBefore = parse_blocks(get_post($id)->post_content);
goodPage('edit-page', ['id' => $id, 'expected_revision' => pageHash($id), 'operations' => [
    ['op' => 'update', 'target' => [3], 'patch' => ['attributes' => ['class' => 'preserved']]],
    ['op' => 'insert', 'parent' => [3], 'index' => 0, 'block' => nativeText('Added')],
]]);
$unknownAfter = parse_blocks(get_post($id)->post_content);
pageCheck(array_slice($unknownBefore, 0, 3) === array_slice($unknownAfter, 0, 3), 'Unknown blocks, nested attributes, raw HTML and non-block content survive edits unchanged');
pageCheck($unknownAfter[3]['innerHTML'] === $unknownBefore[3]['innerHTML'], 'Structural edits preserve existing parent HTML strings and child placeholders');
pageCheck($unknownAfter[3]['attrs']['attributes']['data-existing'] === '{this.title}', 'Existing dynamic attributes survive attribute patching');
$copy = goodPage('manage-page', ['action' => 'duplicate', 'id' => $id, 'expected_revision' => pageHash($id)]);
pageCheck(get_post($copy['id'])->post_status === 'draft' && get_post($copy['id'])->post_content === get_post($id)->post_content, 'Duplicate creates a native draft with identical serialized content');
update_post_meta($id, '_wp_page_template', 'default');
$updated = goodPage('manage-page', ['action' => 'update', 'id' => $id, 'expected_revision' => pageHash($id), 'fields' => ['title' => 'Changed', 'parent' => $copy['id'], 'menu_order' => 7]]);
pageCheck(goodPage('inspect-page', ['id' => $id])['metadata']['template'] === 'default', 'Read template assignment and retain it during metadata edits');
pageCheck(get_post($id)->post_title === 'Changed' && (int) get_post($id)->menu_order === 7, 'Update page metadata and hierarchy');
pageCheck(is_wp_error(callPage('manage-page', ['action' => 'update', 'id' => $copy['id'], 'expected_revision' => pageHash($copy['id']), 'fields' => ['parent' => $id]])), 'Reject parent hierarchy cycle');
$revisions = goodPage('inspect-page', ['id' => $id, 'mode' => 'revisions', 'per_page' => 50]);
pageCheck(count($revisions['items']) > 1, 'Discover WordPress revisions');
$revisionId = $revisions['items'][count($revisions['items']) - 1]['id'];
$revision = get_post($revisionId);
goodPage('manage-page', ['action' => 'restore_revision', 'id' => $id, 'expected_revision' => pageHash($id), 'revision_id' => $revisionId]);
pageCheck(get_post($id)->post_content === $revision->post_content && get_post($id)->post_title === $revision->post_title, 'Restore native WordPress revision fields');
pageCheck(is_wp_error(callPage('manage-page', ['action' => 'restore_revision', 'id' => $copy['id'], 'expected_revision' => pageHash($copy['id']), 'revision_id' => $revisionId])), 'Reject revision belonging to another page');
goodPage('manage-page', ['action' => 'publish', 'id' => $id, 'expected_revision' => pageHash($id)]);
pageCheck(get_post($id)->post_status === 'publish', 'Explicit publish updates status');
goodPage('manage-page', ['action' => 'trash', 'id' => $id, 'expected_revision' => pageHash($id)]);
pageCheck(get_post($id)->post_status === 'trash', 'Trash page without permanent deletion');
goodPage('manage-page', ['action' => 'restore', 'id' => $id, 'expected_revision' => pageHash($id)]);
pageCheck(get_post($id)->post_status === 'draft', 'Restore from trash safely to draft');
foreach (['draft', 'private', 'pending', 'future'] as $listingStatus) {
    $itemId = wp_insert_post(['post_type' => 'page', 'post_title' => 'Status fixture ' . $listingStatus,
        'post_status' => $listingStatus, 'post_date' => '2030-01-01 12:00:00']);
    $actualStatus = get_post_status($itemId);
    $listed = goodPage('list-pages', ['status' => $actualStatus, 'per_page' => 50]);
    pageCheck(in_array($itemId, array_column($listed['items'], 'id'), true), 'List permitted page status ' . $actualStatus);
}
$editorId = wp_insert_user(['user_login' => 'page-editor', 'user_pass' => wp_generate_password(), 'role' => 'editor']);
wp_set_current_user($editorId);
pageCheck(is_wp_error(callPage('edit-page', ['id' => $id, 'expected_revision' => pageHash($id), 'operations' => [['op' => 'insert', 'block' => nativeText('Denied')]], 'dry_run' => true])), 'Preserve Etch write-route manage_options permission even in dry run');
$editorUser = new WP_User($editorId);
$editorUser->add_cap('unfiltered_html', false);
wp_set_current_user($editorId);
wp_update_post(wp_slash(['ID' => $id, 'post_content' => '<!-- wp:etch/text {"content":"<script>bad()</script>"} /-->']));
wp_set_current_user(1);
wp_update_post(wp_slash(['ID' => $id, 'post_content' => '<!-- wp:etch/text {"content":"<script>bad()</script>"} /-->']));
wp_set_current_user($editorId);
pageCheck(is_wp_error(callPage('manage-page', ['action' => 'duplicate', 'id' => $id, 'expected_revision' => pageHash($id)])), 'Restricted users cannot duplicate content requiring unfiltered HTML');
wp_set_current_user((int) get_user_by('login', 'fixture-author')->ID);
pageCheck(is_wp_error(callPage('inspect-page', ['id' => $id])), 'Object-level edit permission protects complete draft content');
pageCheck(is_wp_error(callPage('manage-page', ['action' => 'create'])), 'Post authors without edit_pages cannot create pages');
wp_set_current_user(1);
$listUser = wp_insert_user(['user_login' => 'page-list-author', 'user_pass' => wp_generate_password(), 'role' => 'author']);
(new WP_User($listUser))->add_cap('edit_pages');
wp_insert_post(['post_type' => 'page', 'post_title' => 'CandidatePagination hidden', 'post_author' => 1]);
$ownDraft = wp_insert_post(['post_type' => 'page', 'post_title' => 'CandidatePagination visible', 'post_author' => $listUser]);
wp_set_current_user($listUser);
$listFirst = goodPage('list-pages', ['status' => 'draft', 'search' => 'CandidatePagination', 'page' => 1, 'per_page' => 1]);
$listSecond = goodPage('list-pages', ['status' => 'draft', 'search' => 'CandidatePagination', 'page' => 2, 'per_page' => 1]);
pageCheck($listFirst['items'] === [] && $listFirst['has_more'] && array_column($listSecond['items'], 'id') === [$ownDraft], 'Filtered page candidates paginate without duplicates or premature termination');
wp_set_current_user(1);
$big = str_repeat('a', 70000) . 'ø';
wp_update_post(wp_slash(['ID' => $copy['id'], 'post_content' => $big]));
$assembled = '';
for ($page = 1;; ++$page) {
    $part = goodPage('inspect-page', ['id' => $copy['id'], 'mode' => 'raw', 'page' => $page]);
    $assembled .= base64_decode($part['content']);
    if (!$part['has_more']) {
        break;
    }
}
pageCheck($assembled === $big, 'Chunked raw retrieval is lossless for large UTF-8 content');
pageCheck(is_wp_error(callPage('edit-page', ['id' => $id, 'expected_revision' => pageHash($id), 'operations' => array_fill(0, 101, ['op' => 'remove', 'target' => [0]])])), 'Operation count limit enforced by native ability schema');
wp_update_post(wp_slash(['ID' => $copy['id'], 'post_excerpt' => str_repeat('ø', 20000)]));
$largeMeta = goodPage('inspect-page', ['id' => $copy['id'], 'mode' => 'raw']);
pageCheck(!empty($largeMeta['metadata_omitted']), 'Oversize inline metadata has explicit chunk retrieval instruction');
$metaBytes = '';
for ($page = 1;; ++$page) {
    $part = goodPage('inspect-page', ['id' => $copy['id'], 'mode' => 'metadata', 'page' => $page]);
    $metaBytes .= base64_decode($part['content']);
    if (!$part['has_more']) {
        break;
    }
}
pageCheck(json_decode($metaBytes, true)['excerpt'] === str_repeat('ø', 20000), 'Metadata chunks retrieve complete oversize fields without truncation');
$tooDeep = nativeText('deep');
for ($depth = 0; $depth < 35; ++$depth) {
    $tooDeep = nativeElement('div', [$tooDeep]);
}
pageCheck(is_wp_error(callPage('edit-page', ['id' => $id, 'expected_revision' => pageHash($id), 'operations' => [['op' => 'insert', 'block' => $tooDeep]]])), 'Reject excessive native tree depth');
$replace = goodPage('edit-page', ['id' => $copy['id'], 'expected_revision' => pageHash($copy['id']), 'operations' => [['op' => 'replace', 'blocks' => [nativeElement('main', [nativeText('Replaced')])]]]]);
pageCheck($replace['changed'] && parse_blocks(get_post($copy['id'])->post_content)[0]['attrs']['tag'] === 'main', 'Explicit complete native page replacement works');
require __DIR__ . "/page-review.php";
echo "Completed native page fixture tests\n";

// Exercise native script persistence through the actual page abilities.
$scriptPage = goodPage('manage-page', ['action' => 'create', 'fields' => ['title' => 'Native script fixture']]);
$scriptId = $scriptPage['id'];
$scriptBlock = nativeElement('div');
$scriptSource = 'console.log("native-script-fixture");';
$scriptBlock['attrs']['script'] = ['source' => $scriptSource];
$scriptOps = [['op' => 'insert', 'block' => $scriptBlock]];
goodPage('edit-page', ['id' => $scriptId, 'expected_revision' => pageHash($scriptId), 'operations' => $scriptOps]);
$storedScript = parse_blocks(get_post($scriptId)->post_content)[0]['attrs']['script'];
pageCheck($storedScript === ['code' => base64_encode($scriptSource)], 'Readable script persists in native Etch format');
$scriptRead = goodPage('inspect-page', ['id' => $scriptId]);
pageCheck($scriptRead['items'][0]['script_source'] === $scriptSource, 'Inspection exposes readable native script');
goodPage('edit-page', ['id' => $scriptId, 'expected_revision' => pageHash($scriptId), 'operations' => [
    ['op' => 'update', 'target' => [0], 'patch' => ['attributes' => ['class' => 'script-fixture']]],
]]);
pageCheck(parse_blocks(get_post($scriptId)->post_content)[0]['attrs']['script'] === $storedScript, 'Ordinary editing preserves native script bytes');
goodPage('manage-page', ['id' => $scriptId, 'expected_revision' => pageHash($scriptId), 'action' => 'publish']);
pageCheck(get_post_status($scriptId) === 'publish', 'Authorized native script page can be published');

$scriptRevision = _wp_put_post_revision(get_post($scriptId));
pageCheck(is_int($scriptRevision) && $scriptRevision > 0, 'Native script revision fixture created');
$scriptCopy = goodPage('manage-page', ['action' => 'duplicate', 'id' => $scriptId, 'expected_revision' => pageHash($scriptId)]);
pageCheck(parse_blocks(get_post($scriptCopy['id'])->post_content)[0]['attrs']['script'] === $storedScript, 'Authorized duplication preserves native script');
goodPage('edit-page', ['id' => $scriptId, 'expected_revision' => pageHash($scriptId), 'operations' => [
    ['op' => 'update', 'target' => [0], 'patch' => ['script' => null]],
]]);
pageCheck(!isset(parse_blocks(get_post($scriptId)->post_content)[0]['attrs']['script']), 'Authorized removal clears native script');
// A restricted editor can edit this page but must not restore executable content.
wp_set_current_user($editorId);
pageCheck(current_user_can('edit_post', $scriptId) && !current_user_can('unfiltered_html'), 'Restricted recovery fixture has page access without script permission');
$beforeDeniedRecovery = get_post($scriptId)->post_content;
$beforeDeniedHash = pageHash($scriptId);
$deniedRecovery = callPage('manage-page', ['action' => 'restore_revision', 'id' => $scriptId, 'expected_revision' => $beforeDeniedHash, 'revision_id' => $scriptRevision]);
pageCheck(is_wp_error($deniedRecovery) && str_contains($deniedRecovery->get_error_message(), 'unfiltered_html'), 'Restricted editor cannot restore native script through a revision');
pageCheck(get_post($scriptId)->post_content === $beforeDeniedRecovery && pageHash($scriptId) === $beforeDeniedHash, 'Denied script recovery leaves page content and revision unchanged');
wp_set_current_user(1);
goodPage('manage-page', ['action' => 'restore_revision', 'id' => $scriptId, 'expected_revision' => pageHash($scriptId), 'revision_id' => $scriptRevision]);
pageCheck(parse_blocks(get_post($scriptId)->post_content)[0]['attrs']['script'] === $storedScript, 'Revision recovery restores exact native script bytes');

// Native iframe and raw HTML embed authoring.
$iframe = nativeElement('iframe', [], ['src' => 'https://example.org/embed', 'title' => 'Statistics', 'width' => '100%', 'height' => '650']);
$embedPage = goodPage('manage-page', ['action' => 'create', 'fields' => ['title' => 'Iframe fixture']]);
$embedId = $embedPage['id'];
goodPage('edit-page', ['id' => $embedId, 'expected_revision' => pageHash($embedId), 'operations' => [['op' => 'insert', 'block' => $iframe]]]);
pageCheck(parse_blocks(get_post($embedId)->post_content)[0]['attrs']['tag'] === 'iframe', 'Native iframe persists');
$iframe['attrs']['attributes']['src'] = 'javascript:alert(1)';
pageCheck(is_wp_error(callPage('edit-page', ['id' => $embedId, 'expected_revision' => pageHash($embedId), 'operations' => [['op' => 'insert', 'block' => $iframe]]])), 'Unsafe iframe URL rejected');
