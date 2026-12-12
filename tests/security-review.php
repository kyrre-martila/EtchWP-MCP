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
$before = get_post($id)->post_content;
foreach (['move', 'duplicate'] as $operation) {
    $denied = reviewEdit($id, [['op' => $operation, 'target' => [0, 0], 'parent' => [1], 'index' => 0]]);
    reviewCheck(is_wp_error($denied) && get_post($id)->post_content === $before, 'Existing tokens cannot bypass metadata policy during block ' . $operation);
}
$retarget = reviewLoops([['op' => 'update', 'id' => 'review-a', 'fields' => ['config' => $other['config']]]]);
reviewCheck(is_wp_error($retarget) && get_option('etch_loops')['review-a']['config']['args']['post_type'] === 'review_a', 'Changing a preset source cannot invalidate existing consumer metadata policy');
$unknown = reviewBlock('etch/loop', ['target' => 'props.items', 'itemId' => 'unknown'], [reviewBlock('etch/text', ['content' => '{unknown.meta.review_field}'])]);
reviewCheck(is_wp_error(reviewEdit($id, [['op' => 'insert', 'block' => $unknown]])), 'Unknown array-loop item context cannot authorize metadata');
$badParams = reviewBlock('etch/loop', ['loopId' => 'review-a', 'itemId' => 'newItem', 'loopParams' => ['$id' => 'newItem.meta.review_field']]);
reviewCheck(is_wp_error(reviewEdit($id, [['op' => 'insert', 'block' => $badParams]])), 'Loop parameters are checked before the child item scope exists');
$nestedParams = reviewBlock('etch/loop', ['loopId' => 'review-b', 'itemId' => 'outer'], [reviewBlock('etch/loop', ['loopId' => 'review-a', 'itemId' => 'inner', 'loopParams' => ['$id' => 'outer.meta.review_field']])]);
reviewCheck(is_wp_error(reviewEdit($id, [['op' => 'insert', 'block' => $nestedParams]])), 'Nested loop parameters validate metadata against the parent actual source type');
$nativeArgs = new ReflectionMethod(\Etch\Blocks\Global\Utilities\LoopHandlers\WpQueryLoopHandler::class, 'get_query_args');
$resolvedArgs = $nativeArgs->invoke(new \Etch\Blocks\Global\Utilities\LoopHandlers\WpQueryLoopHandler(), 'review-a', ['publish' => 'private']);
reviewCheck($resolvedArgs['post_status'] === 'private', 'Licensed native resolver confirms bare parameters can replace literal query visibility');
$bareParams = reviewBlock('etch/loop', ['loopId' => 'review-a', 'itemId' => 'entry', 'loopParams' => ['publish' => 'private']], [reviewBlock('etch/text', ['content' => '{entry.title}'])]);
reviewCheck(is_wp_error(reviewEdit($id, [['op' => 'insert', 'block' => $bareParams]])), 'Authored bare loop parameters cannot override fixed native security fields');
$existingBefore = get_post($id)->post_content;
wp_update_post(wp_slash(['ID' => $id, 'post_content' => serialize_blocks([$bareParams])]));
reviewCheck(is_wp_error(reviewEdit($id, [['op' => 'insert', 'block' => reviewBlock('etch/text', ['content' => 'Unrelated'])]])), 'Existing bare loop parameters are revalidated before reuse');
wp_update_post(wp_slash(['ID' => $id, 'post_content' => $existingBefore]));
foreach ([' this.meta.review_field ', "'' ?? this.meta.review_field", 'entry'] as $expression) {
    $params = reviewBlock('etch/loop', ['loopId' => 'review-a', 'itemId' => 'entry', 'loopParams' => ['$id' => $expression]]);
    reviewCheck(is_wp_error(reviewEdit($id, [['op' => 'insert', 'parent' => [0], 'block' => $params]])), 'Loop parameters reject private/ambiguous paths, fallback grammar and whole source objects');
}
$shadow = reviewBlock('etch/loop', ['loopId' => 'review-a', 'itemId' => 'this'], [$text]);
reviewCheck(is_wp_error(reviewEdit($id, [['op' => 'insert', 'block' => $shadow]])), 'Loop aliases cannot shadow native source roots');
$component = reviewLibrary('components', 'create', ['fields' => ['name' => 'Review props', 'key' => 'ReviewProps', 'blocks' => [reviewBlock('etch/text', ['content' => '{props.heading}'])], 'properties' => [
    ['key' => 'heading', 'name' => 'Heading', 'type' => ['primitive' => 'string'], 'default' => 'Safe'],
    ['key' => 'object', 'name' => 'Object', 'type' => ['primitive' => 'object'], 'default' => []],
]]]);
reviewCheck(!is_wp_error($component), 'Native reusable literal and public property bindings remain available');
foreach ([['heading' => '{this.meta.review_field}'], ['object' => ['nested' => ['value' => '{this.meta.review_field}']]]] as $attributes) {
    $instance = reviewBlock('etch/component', ['ref' => $component['id'], 'attributes' => $attributes]);
    reviewCheck(is_wp_error(reviewEdit($id, [['op' => 'insert', 'block' => $instance]])), 'Component property expressions cannot indirectly expose metadata from a different source type');
}
$encoded = reviewBlock('etch/component', ['ref' => $component['id'], 'attributes' => ['heading' => 'd&#97;ta:text/html,unsafe']]);
reviewCheck(is_wp_error(reviewEdit($id, [['op' => 'insert', 'block' => $encoded]])), 'Entity-encoded unsafe URL schemes cannot bypass component value safety checks');
$defaults = reviewLibrary('components', 'create', ['fields' => ['name' => 'Unsafe default', 'key' => 'UnsafeDefault', 'blocks' => [], 'properties' => [['key' => 'heading', 'name' => 'Heading', 'type' => ['primitive' => 'string'], 'default' => '{this.meta.review_field}']]]]);
reviewCheck(is_wp_error($defaults), 'Unknown reusable component default context fails closed');
$unverifiedPreset = get_option('etch_loops');
$unsafePreset = $preset;
$unsafePreset['key'] = 'privateReview';
$unsafePreset['config']['args']['post_status'] = 'private';
$unverifiedPreset['private-review'] = $unsafePreset;
update_option('etch_loops', $unverifiedPreset);
$loopProperty = reviewLibrary('components', 'create', ['fields' => ['name' => 'Unsafe loop property', 'key' => 'UnsafeLoopProperty', 'blocks' => [], 'properties' => [['key' => 'items', 'name' => 'Items', 'type' => ['primitive' => 'string', 'specialized' => 'array'], 'default' => 'private-review']]]]);
reviewCheck(is_wp_error($loopProperty), 'Specialized loop properties cannot indirectly invoke private native presets');
unset($unverifiedPreset['private-review']);
update_option('etch_loops', $unverifiedPreset);
// Seed existing native data without using MCP: unchanged conditions and referenced bodies must be revalidated too.
$unsafe = reviewBlock('etch/condition', ['condition' => ['operator' => 'isTruthy', 'leftHand' => 'this.meta.review_field']], [reviewBlock('etch/text', ['content' => 'Secret condition'])]);
wp_update_post(wp_slash(['ID' => $id, 'post_content' => serialize_blocks([$unsafe])]));
reviewCheck(is_wp_error(reviewEdit($id, [['op' => 'insert', 'block' => reviewBlock('etch/text', ['content' => 'Unrelated'])]])), 'Unchanged existing conditions cannot skip source validation');
$legacy = wp_insert_post(wp_slash(['post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => 'Native pre-existing unsafe component', 'post_content' => serialize_blocks([reviewBlock('etch/text', ['content' => '{this.meta.review_field}'])])]));
update_post_meta($legacy, 'etch_component_html_key', 'NativeUnsafeExisting');
wp_update_post(['ID' => $id, 'post_content' => '']);
reviewCheck(is_wp_error(reviewEdit($id, [['op' => 'insert', 'block' => reviewBlock('etch/component', ['ref' => $legacy, 'attributes' => []])]])), 'Referenced existing component bodies are checked in the caller source context');
wp_update_post(wp_slash(['ID' => $id, 'post_content' => serialize_blocks([reviewBlock('core/block', ['ref' => $legacy])])]));
reviewCheck(is_wp_error(reviewEdit($id, [['op' => 'insert', 'block' => reviewBlock('etch/text', ['content' => 'Unrelated'])]])), 'Indirect native core pattern references cannot hide private expressions');
wp_update_post(wp_slash(['ID' => $id, 'post_content' => serialize_blocks([reviewBlock('etch/text', ['content' => '{this.meta.review_field}'])])]));
foreach (['duplicate', 'publish'] as $action) {
    $denied = reviewCall('manage-page', ['action' => $action, 'id' => $id, 'expected_revision' => \EtchWpMcp\PageAbilities::fingerprint(get_post($id))]);
    reviewCheck(is_wp_error($denied), 'Page lifecycle ' . $action . ' revalidates existing expressions');
}
wp_update_post(['ID' => $id, 'post_content' => '']);
register_post_meta('page', 'review_page_field', ['type' => 'string', 'single' => true, 'show_in_rest' => true]);
$pageField = reviewBlock('etch/text', ['content' => '{this.meta.review_page_field}']);
reviewCheck(!is_wp_error(reviewEdit($id, [['op' => 'insert', 'block' => $pageField]], true)), 'A REST-visible field on the actual destination page remains authorable');
$nativeQuery = reviewBlock('core/query', ['query' => ['postType' => 'review_b']], [reviewBlock('core/post-template', [], [$pageField])]);
wp_update_post(wp_slash(['ID' => $id, 'post_content' => serialize_blocks([$nativeQuery])]));
reviewCheck(is_wp_error(reviewEdit($id, [['op' => 'insert', 'block' => reviewBlock('etch/text', ['content' => 'Unrelated'])]])), 'Existing native WordPress query contexts cannot reuse page metadata authority for other posts');
wp_update_post(['ID' => $id, 'post_content' => '']);
$template = reviewLibrary('templates', 'create', ['fields' => ['name' => 'Review A single', 'slug' => 'single-review_a', 'blocks' => [reviewBlock('etch/text', ['content' => '{this.meta.review_field}'])]]]);
reviewCheck(!is_wp_error($template), 'Specific native single-post-type hierarchy supplies a verified metadata context');
$assign = reviewLibrary('templates', 'assign', ['id' => $template['id'], 'expected_revision' => $template['revision'], 'page_id' => $id, 'expected_page_revision' => \EtchWpMcp\PageAbilities::fingerprint(get_post($id))]);
reviewCheck(is_wp_error($assign) && !get_post_meta($id, '_wp_page_template', true), 'Template assignment revalidates metadata against the destination page type');
$consumerTemplate = reviewLibrary('templates', 'create', ['fields' => ['name' => 'Review assigned template', 'slug' => 'single-review_b', 'blocks' => []]]);
update_post_meta($id, '_wp_page_template', 'single-review_b');
$confirmed = reviewLibrary('templates', 'delete', ['acknowledge_permanent_deletion' => true, 'id' => $consumerTemplate['id'], 'expected_revision' => $consumerTemplate['revision'], 'acknowledge_hierarchy_effect' => true]);
reviewCheck(is_wp_error($confirmed) && $confirmed->get_error_code() === 'etchwp_mcp_library_referenced', 'Hierarchy acknowledgement never bypasses confirmed page assignments');
// A field available on the template type but unavailable on an explicitly assigned page.
update_post_meta($id, '_wp_page_template', 'single-review_a');
$unsafeUpdate = reviewLibrary('templates', 'update', ['id' => $template['id'], 'expected_revision' => $template['revision'], 'fields' => ['blocks' => [reviewBlock('etch/text', ['content' => '{this.meta.review_field}'])]]]);
reviewCheck(is_wp_error($unsafeUpdate), 'Template updates validate existing explicit consumers using their actual post types');
$unsafePublish = reviewCall('manage-page', ['action' => 'publish', 'id' => $id, 'expected_revision' => \EtchWpMcp\PageAbilities::fingerprint(get_post($id))]);
reviewCheck(is_wp_error($unsafePublish), 'Page publication also validates an existing assigned native template');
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

register_post_meta('review_a', 'object_field', ['type' => 'object', 'single' => true, 'show_in_rest' => ['schema' => ['type' => 'object', 'properties' => ['public_label' => ['type' => 'string']], 'additionalProperties' => false]]]);
foreach (['this.meta.object_field', 'this.meta.object_field.private_value', 'this.meta.object_field.toString()'] as $expression) {
    try {
        \EtchWpMcp\DynamicPolicy::expression($expression, 'review_a');
        throw new RuntimeException('Object metadata projection bypass was accepted');
    } catch (InvalidArgumentException $error) {
        echo "PASS security review Raw metadata object projection cannot expose hidden sub-properties\n";
    }
}
