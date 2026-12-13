<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function reviewCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "PASS licensed security review $message\n";
}
function reviewCall(string $name, array $input): mixed
{
    return wp_get_ability('etchwp-mcp/' . $name)->execute($input);
}
function reviewBlock(string $name, array $attrs, array $children = []): array
{
    return ['blockName' => $name, 'attrs' => $attrs, 'innerBlocks' => $children, 'innerHTML' => '', 'innerContent' => array_fill(0, count($children), null)];
}
function reviewLibrary(string $kind, string $action, array $input = []): mixed
{
    return reviewCall('manage-library', ['kind' => $kind, 'action' => $action, 'acknowledge_global_effect' => true] + $input);
}
function reviewLoops(array $operations): mixed
{
    $read = reviewCall('inspect-dynamic', ['mode' => 'presets']);
    return reviewCall('manage-dynamic', ['operations' => $operations, 'expected_revision' => $read['revision'], 'acknowledge_global_effect' => true]);
}
function reviewEdit(int $id, array $operations, bool $dry = false): mixed
{
    return reviewCall('edit-page', ['id' => $id, 'expected_revision' => \EtchWpMcp\PageAbilities::fingerprint(get_post($id)), 'operations' => $operations, 'dry_run' => $dry]);
}
register_post_type('review_a', ['public' => true, 'show_in_rest' => true, 'has_archive' => true, 'supports' => ['custom-fields']]);
register_post_type('review_b', ['public' => true, 'show_in_rest' => true, 'has_archive' => true, 'supports' => ['custom-fields']]);
register_post_meta('review_a', 'review_field', ['type' => 'string', 'single' => true, 'show_in_rest' => true]);
register_post_meta('review_b', 'review_field', ['type' => 'string', 'single' => true, 'show_in_rest' => false]);
register_post_meta('page', 'review_field', ['type' => 'string', 'single' => true, 'show_in_rest' => false]);
$a = wp_insert_post(['post_type' => 'review_a', 'post_status' => 'publish', 'post_title' => 'Public review A']);
$b = wp_insert_post(['post_type' => 'review_b', 'post_status' => 'publish', 'post_title' => 'Public review B']);
update_post_meta($a, 'review_field', 'Public value');
update_post_meta($b, 'review_field', 'Private on B');
$preset = ['name' => 'Review A', 'key' => 'reviewA', 'config' => ['type' => 'wp-query', 'args' => ['post_type' => 'review_a', 'post_status' => 'publish', 'has_password' => false, 'posts_per_page' => 10]]];
$other = $preset;
$other['name'] = 'Review B';
$other['key'] = 'reviewB';
$other['config']['args']['post_type'] = 'review_b';
$create = reviewLoops([['op' => 'create', 'id' => 'review-a', 'fields' => $preset], ['op' => 'create', 'id' => 'review-b', 'fields' => $other]]);
reviewCheck(!is_wp_error($create), 'Verified public loop sources remain authorable');
$normal = reviewCall('inspect-dynamic', ['mode' => 'presets', 'id' => 'review-a']);
$raw = reviewCall('inspect-dynamic', ['mode' => 'raw', 'id' => 'review-a', 'expected_revision' => $normal['revision']]);
reviewCheck($normal['items'][0]['definition'] === $preset && !isset($normal['encoding']) && json_decode(base64_decode($raw['content']), true)['review-a'] === $preset, 'Preset inspection returns structured JSON with explicit complete raw mode');
$missingId = reviewCall('inspect-dynamic', ['mode' => 'usage']);
reviewCheck(is_wp_error($missingId) && str_contains($missingId->get_error_message(), 'requires a preset id'), 'Usage without an identifier returns an actionable error');
$page = reviewCall('manage-page', ['action' => 'create', 'fields' => ['title' => 'Security review page']]);
$id = $page['id'];
$text = reviewBlock('etch/text', ['content' => '{entry.meta.review_field}']);
$loopA = reviewBlock('etch/loop', ['loopId' => 'review-a', 'itemId' => 'entry'], [$text]);
$loopB = reviewBlock('etch/loop', ['loopId' => 'review-b', 'itemId' => 'entry']);
$initial = reviewEdit($id, [['op' => 'replace', 'blocks' => [$loopA, $loopB]]]);
reviewCheck(!is_wp_error($initial), 'Metadata registered on the actual loop post type is accepted');
$moved = reviewEdit($id, [['op' => 'move', 'target' => [0, 0], 'parent' => [1], 'index' => 0]]);
$loopB['innerBlocks'] = [$text];
$loopB['innerContent'] = [null];
$native = \Etch\Helpers\BlockRenderer::render_for_post(serialize_blocks([$loopB]), $id);
$stored = get_post($id)->post_content;
reviewCheck(!is_wp_error($moved) && str_contains($native, 'Private on B') && \Etch\Helpers\BlockRenderer::render_for_post($stored, $id) === $native, 'Moving an expression between loop contexts uses Etch source resolution');
$retarget = reviewLoops([['op' => 'update', 'id' => 'review-a', 'fields' => ['config' => $other['config']]]]);
reviewCheck(!is_wp_error($retarget) && get_option('etch_loops')['review-a']['config'] === $other['config'], 'Native loop configuration can change without rewriting its consumers');
$params = reviewBlock('etch/loop', ['loopId' => 'review-a', 'itemId' => 'entry', 'loopParams' => ['$id' => 'this.meta.review_field']], [$text]);
$changed = reviewEdit($id, [['op' => 'replace', 'blocks' => [$params]]]);
reviewCheck(!is_wp_error($changed) && parse_blocks(get_post($id)->post_content) === [$params], 'Loop parameters survive serialization for native evaluation');
$component = reviewLibrary('components', 'create', ['fields' => ['name' => 'Review props', 'key' => 'ReviewProps', 'blocks' => [reviewBlock('etch/text', ['content' => '{props.heading}'])], 'properties' => [
    ['key' => 'heading', 'name' => 'Heading', 'type' => ['primitive' => 'string'], 'default' => 'Safe'],
    ['key' => 'object', 'name' => 'Object', 'type' => ['primitive' => 'object'], 'default' => []],
]]]);
reviewCheck(!is_wp_error($component), 'Native reusable literal and public property bindings remain available');
$encoded = reviewBlock('etch/component', ['ref' => $component['id'], 'attributes' => ['heading' => 'd&#97;ta:text/html,unsafe']]);
reviewCheck(is_wp_error(reviewEdit($id, [['op' => 'insert', 'block' => $encoded]])), 'Entity-encoded unsafe URL schemes cannot bypass component value safety checks');
$condition = reviewBlock('etch/condition', ['condition' => ['operator' => 'isTruthy', 'leftHand' => 'this.meta._review_field']], [reviewBlock('etch/text', ['content' => 'Native condition result'])]);
wp_update_post(wp_slash(['ID' => $id, 'post_content' => serialize_blocks([$condition])]));
$unrelated = reviewEdit($id, [['op' => 'insert', 'block' => reviewBlock('etch/text', ['content' => 'Unrelated'])]]);
reviewCheck(!is_wp_error($unrelated) && parse_blocks(get_post($id)->post_content)[0] === $condition, 'Unrelated edits preserve native conditions and their source operands');
wp_update_post(['ID' => $id, 'post_content' => '']);
$template = reviewLibrary('templates', 'create', ['fields' => ['name' => 'Review A single', 'slug' => 'single-review_a', 'blocks' => [reviewBlock('etch/text', ['content' => '{this.meta.review_field}'])]]]);
reviewCheck(!is_wp_error($template), 'Specific native single-post-type hierarchy supplies a verified metadata context');
$assign = reviewLibrary('templates', 'assign', ['id' => $template['id'], 'expected_revision' => $template['revision'], 'page_id' => $id, 'expected_page_revision' => \EtchWpMcp\PageAbilities::fingerprint(get_post($id))]);
reviewCheck(!is_wp_error($assign) && get_post_meta($id, '_wp_page_template', true) === 'single-review_a', 'WordPress assigns the native template independently of its Etch expressions');
$consumerTemplate = reviewLibrary('templates', 'create', ['fields' => ['name' => 'Review assigned template', 'slug' => 'single-review_b', 'blocks' => []]]);
update_post_meta($id, '_wp_page_template', 'single-review_b');
$confirmed = reviewLibrary('templates', 'delete', ['acknowledge_permanent_deletion' => true, 'id' => $consumerTemplate['id'], 'expected_revision' => $consumerTemplate['revision'], 'acknowledge_hierarchy_effect' => true]);
reviewCheck(is_wp_error($confirmed) && $confirmed->get_error_code() === 'etchwp_mcp_library_referenced', 'Hierarchy acknowledgement never bypasses confirmed page assignments');
delete_post_meta($id, '_wp_page_template');
$custom = reviewLibrary('templates', 'create', ['fields' => ['name' => 'Review custom', 'slug' => 'review-custom', 'blocks' => []]]);
$rename = reviewLibrary('templates', 'update', ['id' => $custom['id'], 'expected_revision' => $custom['revision'], 'fields' => ['slug' => 'index'], 'dry_run' => true]);
reviewCheck(!is_wp_error($rename) && $rename['requires_hierarchy_acknowledgement'] && $rename['effects'][0]['slug'] === 'index', 'Renaming into a hierarchy slug reports its new potential global scope');
$usage = reviewCall('inspect-library', ['kind' => 'templates', 'id' => $template['id'], 'mode' => 'usage']);
$potential = array_values(array_filter($usage['items'], static fn($use) => $use['certainty'] === 'potential'));
reviewCheck(count($potential) === 1 && in_array($a, $potential[0]['sample_post_ids'], true), 'Implicit hierarchy usage reports potentially affected content separately from confirmed assignments');
$delete = reviewLibrary('templates', 'delete', ['acknowledge_permanent_deletion' => true, 'id' => $template['id'], 'expected_revision' => $template['revision']]);
reviewCheck(is_wp_error($delete) && $delete->get_error_code() === 'etchwp_mcp_template_hierarchy_effect', 'Hierarchy deletion requires a separate informed acknowledgement');
$dry = reviewLibrary('templates', 'delete', ['acknowledge_permanent_deletion' => true, 'id' => $template['id'], 'expected_revision' => $template['revision'], 'dry_run' => true]);
reviewCheck(!is_wp_error($dry) && $dry['requires_hierarchy_acknowledgement'] && get_post_status($template['id']) === 'publish', 'Template deletion dry run reports effects without persistence');
update_post_meta($template['id'], 'review_unknown', ['preserve' => true]);
wp_trash_post($template['id']); // Legacy trash fixture.
$deleted = ['revision' => \EtchWpMcp\LibraryAbilities::revision('templates', $template['id'])];
reviewCheck(!is_wp_error($deleted) && get_post_status($template['id']) === 'trash', 'Legacy trashed template remains recoverable');
$restored = reviewLibrary('templates', 'restore', ['id' => $template['id'], 'expected_revision' => $deleted['revision']]);
if (is_wp_error($restored)) {
    throw new RuntimeException('Restore diagnostic: ' . $restored->get_error_message());
}
reviewCheck(!is_wp_error($restored) && $restored['id'] === $template['id'] && get_post_status($template['id']) === 'publish' && get_post_meta($template['id'], 'review_unknown', true) === ['preserve' => true], 'Native template restore preserves original ID, status, slug and unknown metadata');
$componentId = $component['id'];
wp_trash_post($componentId); // Legacy trash fixture.
$deletedComponent = ['revision' => \EtchWpMcp\LibraryAbilities::revision('components', $componentId)];
$reuseKey = reviewLibrary('components', 'create', ['fields' => ['name' => 'Duplicate trashed key', 'key' => 'ReviewProps', 'blocks' => []]]);
reviewCheck(is_wp_error($reuseKey), 'Trashed native component keys remain reserved to protect restoration');
$restoredComponent = reviewLibrary('components', 'restore', ['id' => $componentId, 'expected_revision' => $deletedComponent['revision']]);
reviewCheck(!is_wp_error($restoredComponent) && $restoredComponent['id'] === $componentId && get_post_meta($componentId, 'etch_component_html_key', true) === 'ReviewProps', 'Native component trash and restore preserve ID and native key');
$permanent = reviewLibrary('components', 'delete', ['acknowledge_permanent_deletion' => true, 'id' => $componentId, 'expected_revision' => $restoredComponent['revision']]);
$originalRevision = $restoredComponent['revision'];
reviewCheck(!is_wp_error($permanent) && !get_post($componentId), 'Native permanent deletion removes component');
$recreated = reviewLibrary('components', 'restore', ['id' => $componentId, 'expected_revision' => $originalRevision, 'snapshot_id' => $permanent['snapshot_id']]);
reviewCheck(!is_wp_error($recreated) && $recreated['id'] !== $componentId, 'Permanent deletion retains snapshot recreation as a new-ID last resort');
$draft = wp_insert_post(['post_type' => 'wp_block', 'post_status' => 'draft', 'post_title' => 'Native draft component']);
update_post_meta($draft, 'etch_component_html_key', 'ReviewDraftNative');
wp_trash_post($draft); // Legacy trash fixture.
$draftTrash = ['revision' => \EtchWpMcp\LibraryAbilities::revision('components', $draft)];
$draftRestore = reviewLibrary('components', 'restore', ['id' => $draft, 'expected_revision' => $draftTrash['revision']]);
if (is_wp_error($draftRestore)) {
    throw new RuntimeException('Draft restore: ' . $draftRestore->get_error_message() . ' status=' . get_post_status($draft) . ' slug=' . get_post_field('post_name', $draft));
}
reviewCheck(!is_wp_error($draftRestore) && get_post_status($draft) === 'draft', 'Native untrash never publishes a definition that was previously a draft');
$nativeTarget = wp_insert_post(wp_slash(['post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => 'Existing native preset target', 'post_content' => serialize_blocks([reviewBlock('etch/loop', ['target' => 'reviewB()', 'itemId' => 'entry'])])]));
update_post_meta($nativeTarget, 'etch_component_html_key', 'ReviewNativeTarget');
$nativeTargetDelete = reviewLoops([['op' => 'delete', 'id' => 'review-b']]);
reviewCheck(is_wp_error($nativeTargetDelete), 'Existing native preset-target expressions remain reference-protected');
$author = get_user_by('login', 'styles-author');
wp_set_current_user($author->ID);
reviewCheck(is_wp_error(reviewCall('inspect-dynamic', ['mode' => 'usage', 'id' => 'review-a'])), 'Cross-content loop usage does not expose private record identifiers to ordinary editors');
reviewCheck(is_wp_error(reviewCall('inspect-library', ['kind' => 'templates', 'id' => $template['id'], 'mode' => 'usage'])), 'Cross-content library usage requires global permissions');
wp_set_current_user(1);
echo "Completed licensed security review phase\n";
