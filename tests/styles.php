<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

use EtchWpMcp\StyleAbilities;

$_SERVER['HTTP_HOST'] = 'localhost';
define('WP_USE_THEMES', false);
require '/var/www/html/wp-load.php';

function styleCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "PASS $message\n";
}

function styleCall(string $name, array $input): mixed
{
    return wp_get_ability('etchwp-mcp/' . $name)->execute($input);
}

function styleGood(string $name, array $input): array
{
    $result = styleCall($name, $input);
    if (is_wp_error($result)) {
        throw new RuntimeException($name . ': ' . $result->get_error_message());
    }
    return $result;
}

function styleRevision(string $kind): string
{
    return styleGood('inspect-styles', ['collection' => $kind, 'mode' => 'raw'])['revision'];
}

function styleBatch(string $kind, array $ops, bool $dryRun = false): mixed
{
    return styleCall('manage-styles', ['collection' => $kind, 'expected_revision' => styleRevision($kind), 'operations' => $ops, 'dry_run' => $dryRun]);
}

function savedStyleBatch(string $kind, array $ops): array
{
    $result = styleBatch($kind, $ops);
    if (is_wp_error($result)) {
        throw new RuntimeException('Style batch: ' . $result->get_error_message());
    }
    return $result;
}

wp_set_current_user(1);
$originalStyles = get_option('etch_styles', false);
$originalSheets = get_option('etch_global_stylesheets', false);
$baseline = ['system' => ['selector' => ':where([data-etch-element="section"])', 'css' => 'display:flex;', 'readonly' => true, 'type' => 'element', 'collection' => 'default'],
    'legacy' => ['selector' => '.legacy', 'css' => 'color:blue;', 'type' => 'class', 'collection' => 'default', 'future' => ['keep' => [1, 'two']]]];
update_option('etch_styles', $baseline);
update_option('etch_global_stylesheets', ['default' => ['name' => 'Main', 'css' => '', 'type' => 'default', 'future' => ['keep' => true]],
    'custom-media' => ['name' => 'Custom Media Definitions', 'css' => '', 'type' => '@custom-media']]);
$css = "/* retain whitespace */\ncolor: var(--site-brand, #123);\n&:hover, &:focus-visible { color: oklch(60% .2 200); }\n&::before { content: \"[x] { literal }\"; }\n@media (width < 48rem) { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }\n@container card (width > 20rem) { padding: clamp(1rem, 2vw, 2rem); }";
$create = ['op' => 'create', 'id' => 'site-card', 'fields' => ['selector' => '.site-card', 'css' => $css]];
$before = styleRevision('styles');
$dry = styleBatch('styles', [$create], true);
styleCheck(!is_wp_error($dry) && $dry['would_change'] && !$dry['changed'] && styleRevision('styles') === $before && !isset(get_option('etch_styles')['site-card']), 'Style dry run validates without changing native state');
$saves = (int) get_option('etch_fixture_style_saves', 0);
$saved = savedStyleBatch('styles', [$create]);
styleCheck((int) get_option('etch_fixture_style_saves', 0) === $saves + 1, 'Validated style batch dispatches exactly one native save');
styleCheck($saved['changed'] && get_option('etch_styles')['site-card']['css'] === $css, 'Native style creation preserves modern CSS bytes');
styleCheck(get_option('etch_styles')['legacy'] === $baseline['legacy'], 'Unrelated native unknown fields survive collection save');
savedStyleBatch('styles', [['op' => 'create', 'id' => '1234567', 'fields' => ['selector' => '.site-numeric-id', 'css' => 'display:block;']]]);
styleCheck(isset(get_option('etch_styles')['1234567']), 'Numeric native identifiers remain valid collection keys');
savedStyleBatch('styles', [['op' => 'delete', 'id' => '1234567']]);
$inspection = styleGood('inspect-styles', ['collection' => 'styles', 'search' => 'site-card']);
styleCheck(count($inspection['items']) === 1 && $inspection['items'][0]['definition']['css'] === $css, 'Search returns complete style definitions');
$raw = styleGood('inspect-styles', ['collection' => 'styles', 'mode' => 'raw', 'id' => 'site-card']);
styleCheck(json_decode(base64_decode($raw['content']), true)['site-card']['css'] === $css, 'Raw style inspection preserves complete JSON');
$stale = styleCall('manage-styles', ['collection' => 'styles', 'expected_revision' => $before, 'operations' => [$create]]);
styleCheck(is_wp_error($stale) && $stale->get_error_code() === 'etchwp_mcp_revision_conflict', 'Stale collection fingerprint rejects native mutation');
$rejected = styleBatch('styles', [['op' => 'update', 'id' => 'site-card', 'fields' => ['css' => 'color:red;']], ['op' => 'delete', 'id' => 'missing']]);
styleCheck(is_wp_error($rejected) && get_option('etch_styles')['site-card']['css'] === $css, 'Late invalid operation leaves earlier batch changes unsaved');
$duplicate = savedStyleBatch('styles', [['op' => 'duplicate', 'id' => 'site-card', 'new_id' => 'site-card-copy', 'fields' => ['selector' => '.site-card-copy']]]);
styleCheck(get_option('etch_styles')['site-card-copy']['css'] === $css, 'Native style duplication retains CSS and uses a new explicit id');
savedStyleBatch('styles', [['op' => 'rename', 'id' => 'site-card-copy', 'fields' => ['selector' => '.site-card-renamed']]]);
styleCheck(get_option('etch_styles')['site-card-copy']['selector'] === '.site-card-renamed', 'Unused selector rename preserves native identifier');
savedStyleBatch('styles', [['op' => 'delete', 'id' => 'site-card-copy']]);
styleCheck(!isset(get_option('etch_styles')['site-card-copy']), 'Unused style deletion persists natively');
$routeDeny = static function (array $routes): array {
    foreach ($routes['/etch-api/styles'] as &$handler) {
        if (!empty($handler['methods']['PUT']) || in_array('PUT', (array) ($handler['methods'] ?? []), true)) {
            $handler['permission_callback'] = static fn(): bool => false;
        }
    }
    return $routes;
};
add_filter('rest_endpoints', $routeDeny);
$routeDenied = styleBatch('styles', [['op' => 'update', 'id' => 'site-card', 'fields' => ['css' => 'color:blue;']]], true);
remove_filter('rest_endpoints', $routeDeny);
styleCheck(is_wp_error($routeDenied) && get_option('etch_styles')['site-card']['css'] === $css, 'Installed native Etch route permissions also apply to dry runs');
$readonly = styleBatch('styles', [['op' => 'update', 'id' => 'system', 'fields' => ['css' => 'color:red;']]]);
styleCheck(is_wp_error($readonly) && get_option('etch_styles')['system'] === $baseline['system'], 'Readonly system styles cannot be changed');
$duplicateSelector = styleBatch('styles', [['op' => 'create', 'id' => 'collision', 'fields' => ['selector' => '.legacy', 'css' => 'display:block;']]]);
styleCheck(is_wp_error($duplicateSelector), 'Duplicate native selectors are rejected');
$native = ['blockName' => 'etch/element', 'attrs' => ['tag' => 'div', 'attributes' => ['class' => 'site-card'], 'styles' => ['site-card']], 'innerHTML' => '', 'innerContent' => [], 'innerBlocks' => []];
$page = styleGood('manage-page', ['action' => 'create', 'fields' => ['title' => 'Style reference fixture']]);
$edit = styleGood('edit-page', ['id' => $page['id'], 'expected_revision' => $page['revision'], 'operations' => [['op' => 'insert', 'block' => $native]]]);
styleCheck(parse_blocks(get_post($page['id'])->post_content)[0]['attrs']['styles'] === ['site-card'], 'Existing page authoring assigns newly created native style ids');
$usage = styleGood('inspect-styles', ['collection' => 'styles', 'id' => 'site-card', 'mode' => 'usage']);
styleCheck(in_array($page['id'], array_column($usage['items'], 'post_id'), true), 'Usage inspection finds style references on saved page blocks');
foreach ([['op' => 'delete', 'id' => 'site-card'], ['op' => 'rename', 'id' => 'site-card', 'fields' => ['selector' => '.changed-card']]] as $operation) {
    styleCheck(is_wp_error(styleBatch('styles', [$operation])), 'Referenced deletion/selector rename is refused');
}
$removed = styleGood('edit-page', ['id' => $page['id'], 'expected_revision' => $edit['revision'], 'operations' => [['op' => 'update', 'target' => [0], 'patch' => ['styles' => [], 'attributes' => ['class' => '']]]]]);
styleCheck(parse_blocks(get_post($page['id'])->post_content)[0]['attrs']['styles'] === [], 'Existing page ability removes native references');
$component = wp_insert_post(['post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => 'Reference fixture', 'post_content' => serialize_blocks([$native])]);
styleCheck(is_wp_error(styleBatch('styles', [['op' => 'delete', 'id' => 'site-card']])), 'Reusable block content references prevent style deletion');
wp_delete_post($component, true);
savedStyleBatch('stylesheets', [['op' => 'create', 'id' => 'site-dependency', 'fields' => ['name' => 'Dependency', 'css' => '.site-card:focus { opacity:1; }']]]);
styleCheck(is_wp_error(styleBatch('styles', [['op' => 'delete', 'id' => 'site-card']])), 'CSS dependencies prevent style deletion even after page detachment');
savedStyleBatch('stylesheets', [['op' => 'delete', 'id' => 'site-dependency', 'acknowledge_global_effect' => true]]);
$unknown = get_option('etch_styles');
$unknown['legacy']['future-empty-object'] = new stdClass();
update_option('etch_styles', $unknown);
styleCheck(is_wp_error(styleBatch('styles', [['op' => 'update', 'id' => 'site-card', 'fields' => ['css' => 'color:blue;']]])), 'Unknown native empty objects cannot be silently converted by bulk JSON decoding');
unset($unknown['legacy']['future-empty-object']);
update_option('etch_styles', $unknown);
$snapshot = savedStyleBatch('styles', [['op' => 'update', 'id' => 'site-card', 'find' => '#123', 'replace' => '#456', 'occurrences' => 1]]);
styleCheck(str_contains(get_option('etch_styles')['site-card']['css'], '#456'), 'Targeted CSS replacement checks exact occurrence count');
styleCheck(is_wp_error(styleBatch('styles', [['op' => 'update', 'id' => 'site-card', 'find' => '#456', 'replace' => '#789', 'occurrences' => 2]])), 'Incorrect CSS occurrence count rejects targeted edit');
savedStyleBatch('styles', [['op' => 'restore', 'snapshot_id' => $snapshot['snapshot_id'], 'acknowledge_global_effect' => true]]);
styleCheck(get_option('etch_styles')['site-card']['css'] === $css, 'Retained previous native state can be explicitly restored');
$snaps = styleGood('inspect-styles', ['collection' => 'styles', 'mode' => 'snapshots']);
styleCheck(count($snaps['items']) <= 5 && isset($snaps['items'][0]['created_gmt']), 'Recovery snapshot retention is bounded and inspectable');
$sheetCss = "@layer base, utilities;\n@layer utilities { .site-grid { display:grid; grid-template-columns: repeat(auto-fit,minmax(min(100%,20rem),1fr)); & > * { min-width:0; } } }\n@keyframes site-pulse { from { opacity:.5; } to { opacity:1; } }\n@media (prefers-reduced-motion: no-preference) { .site-grid { animation:site-pulse 1s; } }";
$sheets = savedStyleBatch('stylesheets', [['op' => 'create', 'id' => 'site-layout', 'fields' => ['name' => 'Site layout', 'css' => $sheetCss]]]);
styleCheck(get_option('etch_global_stylesheets')['site-layout']['css'] === $sheetCss, 'Stylesheet creation preserves layers, nesting, keyframes and responsive layout CSS');
savedStyleBatch('stylesheets', [['op' => 'rename', 'id' => 'site-layout', 'fields' => ['name' => 'Site utilities']],
    ['op' => 'duplicate', 'id' => 'site-layout', 'new_id' => 'site-layout-copy', 'fields' => ['name' => 'Copy']],
    ['op' => 'reorder', 'order' => ['site-layout-copy', 'default', 'site-layout', 'custom-media']]]);
styleCheck(array_keys(get_option('etch_global_stylesheets')) === ['site-layout-copy', 'default', 'site-layout', 'custom-media'], 'Batch stylesheet rename, duplicate and ordering preserve native identifiers');
styleCheck(get_option('etch_global_stylesheets')['default']['future'] === ['keep' => true], 'Stylesheet batch preserves unrelated unknown data');
styleCheck(is_wp_error(styleBatch('stylesheets', [['op' => 'delete', 'id' => 'site-layout-copy']])), 'Stylesheet deletion requires explicit global-effect acknowledgement');
savedStyleBatch('stylesheets', [['op' => 'delete', 'id' => 'site-layout-copy', 'acknowledge_global_effect' => true]]);
styleCheck(!isset(get_option('etch_global_stylesheets')['site-layout-copy']), 'Acknowledged stylesheet deletion uses native persistence');
styleCheck(is_wp_error(styleBatch('stylesheets', [['op' => 'reorder', 'order' => ['default']]])), 'Partial stylesheet ordering cannot drop unrelated sheets');
$lineContinued = "background:url(\"java\\\nscript:evil\");";
foreach ([$lineContinued, 'background:url("java\09 script:evil");', 'color: red; }', 'broken;', 'content: "unterminated;', 'background:url(javascript:alert(1));', 'background:u\\72l(j\\61vascript:evil);', 'background:url(data:text/html;base64,WA==);', 'color:red; </style><script>bad()</script>'] as $invalidCss) {
    styleCheck(is_wp_error(styleBatch('styles', [['op' => 'update', 'id' => 'site-card', 'fields' => ['css' => $invalidCss]]])), 'Reject invalid or executable CSS without saving');
}
$large = str_repeat('/* preserved */', 10000);
savedStyleBatch('stylesheets', [['op' => 'update', 'id' => 'site-layout', 'fields' => ['css' => $large]]]);
$tooLarge = styleCall('inspect-styles', ['collection' => 'stylesheets', 'id' => 'site-layout']);
styleCheck(is_wp_error($tooLarge), 'Oversize full definitions report raw retrieval rather than truncation');
$reassembled = '';
for ($chunkPage = 1;; ++$chunkPage) {
    $chunk = styleGood('inspect-styles', ['collection' => 'stylesheets', 'id' => 'site-layout', 'mode' => 'raw', 'page' => $chunkPage, 'expected_revision' => styleRevision('stylesheets')]);
    $reassembled .= base64_decode($chunk['content']);
    if (!$chunk['has_more']) {
        break;
    }
}
styleCheck(json_decode($reassembled, true)['site-layout']['css'] === $large, 'Raw chunks reassemble complete stylesheet content');
foreach (['subscriber', 'author', 'editor'] as $role) {
    $user = wp_insert_user(['user_login' => 'styles-' . $role, 'user_pass' => wp_generate_password(), 'role' => $role]);
    wp_set_current_user($user);
    styleCheck(is_wp_error(styleCall('manage-styles', ['collection' => 'styles', 'expected_revision' => $before, 'operations' => [$create]])), 'WordPress permissions deny global style mutation for ' . $role);
}
wp_set_current_user(1);
// Simulate a native hook transforming the save; recovery must remain available.
$transform = static function ($value) {
    $value['legacy']['css'] = 'color:purple;';
    return $value;
};
add_filter('pre_update_option_etch_styles', $transform);
$ambiguous = styleBatch('styles', [['op' => 'update', 'id' => 'site-card', 'fields' => ['css' => 'color:green;']]]);
remove_filter('pre_update_option_etch_styles', $transform);
styleCheck(is_wp_error($ambiguous) && $ambiguous->get_error_code() === 'etchwp_mcp_style_save_failed' && isset($ambiguous->get_error_data()['snapshot_id']), 'Transformed save reports ambiguity and retains a recovery snapshot');
if ($originalStyles === false) {
    delete_option('etch_styles');
} else {
    update_option('etch_styles', $originalStyles);
}
if ($originalSheets === false) {
    delete_option('etch_global_stylesheets');
} else {
    update_option('etch_global_stylesheets', $originalSheets);
}
wp_delete_post($page['id'], true);
echo "Completed native style lifecycle phase\n";

$customStyle = savedStyleBatch('styles', [['op' => 'create', 'id' => 'native-style-library', 'fields' => ['selector' => '.site-card', 'css' => 'color: green;', 'collection' => 'project-styles']]]);
styleCheck($customStyle['changed'] && get_option('etch_styles')['native-style-library']['collection'] === 'project-styles', 'Native style collections and duplicate selector identities are preserved');
$customStyle = savedStyleBatch('styles', [['op' => 'update', 'id' => 'native-style-library', 'fields' => ['css' => 'color: blue;']]]);
styleCheck($customStyle['changed'] && get_option('etch_styles')['native-style-library']['css'] === 'color: blue;', 'A non-default native collection does not prevent CSS editing');
