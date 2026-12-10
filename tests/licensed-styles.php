<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

use Automatic_CSS\Model\Config\Framework;
use Automatic_CSS\Model\Generated_Inventory;
use Etch\Blocks\Global\StylesRegister;

$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);

function licensedCheck(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
    echo "PASS licensed $description\n";
}

function licensedRead(string $kind): array
{
    $result = wp_get_ability('etchwp-mcp/inspect-styles')->execute(['collection' => $kind, 'mode' => 'raw']);
    if (is_wp_error($result)) {
        throw new RuntimeException($result->get_error_message());
    }
    return $result;
}

function licensedWrite(string $kind, array $ops, bool $dry = false): mixed
{
    return wp_get_ability('etchwp-mcp/manage-styles')->execute([
        'collection' => $kind, 'expected_revision' => licensedRead($kind)['revision'], 'operations' => $ops, 'dry_run' => $dry,
    ]);
}

function acssState(): array
{
    global $wpdb;
    $options = $wpdb->get_results("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'automatic_css%' OR option_name LIKE 'automaticcss%' ORDER BY option_name", ARRAY_A);
    $files = [];
    $dir = wp_get_upload_dir()['basedir'] . '/automatic-css';
    foreach (glob($dir . '/*.{css,scss,txt}', GLOB_BRACE) ?: [] as $path) {
        $files[basename($path)] = hash_file('sha256', $path);
    }
    return [$options, $files];
}

licensedCheck(\EtchWpMcp\Dependencies::issues() === [], 'Etch 1.9.2 and native adapter satisfy runtime dependencies');
// Generate a real ACSS baseline through its own engine, before testing our abilities.
\Automatic_CSS\CSS_Engine\CSS_Engine::get_instance()->update_framework_css_files();
$acssBefore = acssState();
licensedCheck(count($acssBefore[1]) >= 3, 'Automatic.css native engine generated real CSS files before preservation checks');
$catalogue = new Framework(null, null, Generated_Inventory::disabled());
$cachedOne = \EtchWpMcp\StyleOwnership::catalogue();
$cachedTwo = \EtchWpMcp\StyleOwnership::catalogue();
licensedCheck($cachedOne === $cachedTwo && count($cachedOne[0]) > 0, 'ACSS ownership contracts resolve and reuse the request catalogue');
$classes = $catalogue->get_classes();
$variables = $catalogue->get_variables();
licensedCheck(count($classes) > 0 && count($variables) > 0, 'Automatic.css 4.0.3 exposes its own class/variable ownership catalogue');
$class = $classes[0];
$variable = $variables[0];
foreach (
    [
    ['collection' => 'styles', 'id' => 'site-owned-collision', 'fields' => ['selector' => '.' . $class, 'css' => 'display:block;']],
    ['collection' => 'stylesheets', 'id' => 'site-owned-variable', 'fields' => ['name' => 'Site collision', 'css' => ':root { --' . $variable . ': 1rem; }']],
    ['collection' => 'stylesheets', 'id' => 'site-owned-import', 'fields' => ['name' => 'Site import', 'css' => '@import url("/wp-content/uploads/automatic-css/automatic.css");']],
    ] as $collision
) {
    $result = licensedWrite($collision['collection'], [['op' => 'create', 'id' => $collision['id'], 'fields' => $collision['fields']]], true);
    licensedCheck(is_wp_error($result), 'Native style dry run refuses ACSS class/variable/import duplication');
}
$before = get_option('etch_styles');
$css = "color: var(--" . $variable . ");\n&:hover { opacity:.8; }\n@media (--site-small) { display:grid; }\n&__label { font-weight:600; }";
$create = licensedWrite('styles', [['op' => 'create', 'id' => 'site-licensed-card', 'fields' => ['selector' => '.site-licensed-card', 'css' => $css]]]);
licensedCheck(!is_wp_error($create) && $create['changed'], 'Actual Etch style PUT accepts native declarations and returns a verified save');
$styles = get_option('etch_styles');
licensedCheck($styles['site-licensed-card']['css'] === $css && array_intersect_key($styles, $before) === $before, 'Native style persistence preserves unrelated system styles and exact authored CSS');
StylesRegister::get_style_by_id('site-licensed-card');
$edit = licensedWrite('styles', [['op' => 'update', 'id' => 'site-licensed-card', 'find' => 'opacity:.8', 'replace' => 'opacity:.7', 'occurrences' => 1]]);
licensedCheck(!is_wp_error($edit) && str_contains(StylesRegister::get_style_by_id('site-licensed-card')['css'], 'opacity:.7'), 'Native option save hooks invalidate the actual frontend styles cache');
$sheet = licensedWrite('stylesheets', [
    ['op' => 'create', 'id' => 'site-media', 'fields' => ['name' => 'Site custom media', 'type' => '@custom-media', 'css' => '@custom-media --site-small (width < 42rem);']],
    ['op' => 'create', 'id' => 'site-tokens', 'fields' => ['name' => 'Site tokens', 'css' => '@layer site { :root { --site-brand:#123; } .site-layout { display:grid; } }']],
]);
licensedCheck(!is_wp_error($sheet) && $sheet['changed'], 'Actual native stylesheet bulk persistence accepts custom media and CSS layers');
ob_start();
StylesRegister::register_styles(['site-licensed-card']);
do_action('wp_head');
$html = ob_get_clean();
licensedCheck(str_contains($html, '.site-licensed-card') && str_contains($html, 'opacity:.7') && str_contains($html, '(width < 42rem)') && str_contains($html, '.site-licensed-card__label'), 'Actual frontend emits updated native CSS, custom media expansion and Etch BEM nesting');
licensedCheck(str_contains($html, '--site-brand:#123') && str_contains($html, 'etch-site-tokens'), 'Native global stylesheet is rendered by Etch frontend hooks');
$recover = licensedWrite('styles', [['op' => 'restore', 'snapshot_id' => $edit['snapshot_id'], 'acknowledge_global_effect' => true]]);
licensedCheck(!is_wp_error($recover) && get_option('etch_styles')['site-licensed-card']['css'] === $css, 'Recovery persists through the actual native style route');
$native = ['blockName' => 'etch/element', 'attrs' => ['tag' => 'section', 'attributes' => ['class' => 'site-licensed-card ' . $class], 'styles' => ['site-licensed-card']], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []];
$page = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'create', 'fields' => ['title' => 'Licensed native styles']]);
$assigned = wp_get_ability('etchwp-mcp/edit-page')->execute(['id' => $page['id'], 'expected_revision' => $page['revision'], 'operations' => [['op' => 'insert', 'block' => $native]]]);
licensedCheck(!is_wp_error($assigned) && parse_blocks(get_post($page['id'])->post_content)[0]['attrs']['styles'] === ['site-licensed-card'], 'Native Etch block persistence retains own style id and an existing Automatic.css class');
$rendered = do_blocks(get_post($page['id'])->post_content);
licensedCheck(str_contains($rendered, '<section') && str_contains($rendered, 'site-licensed-card') && str_contains($rendered, $class), 'Actual Etch block renderer emits own and Automatic.css classes');
$denied = licensedWrite('styles', [['op' => 'delete', 'id' => 'site-licensed-card']]);
licensedCheck(is_wp_error($denied), 'Actual native content references prevent style deletion');
licensedCheck(acssState() === $acssBefore, 'Native style operations preserve Automatic.css settings, inventory and generated files');
echo "Completed licensed Etch 1.9.2 and Automatic.css 4.0.3 phase; native editor round-trip remains manual\n";

// Verify native script registration and frontend output using the licensed renderer.
define('ETCHWP_MCP_ALLOW_SCRIPTS', true);
$scriptSource = 'document.documentElement.dataset.etchMcpScript = "licensed";';
$scriptNative = ['blockName' => 'etch/element', 'attrs' => ['tag' => 'div', 'attributes' => ['class' => 'licensed-script'], 'script' => ['source' => $scriptSource]], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []];
$scriptPage = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'create', 'fields' => ['title' => 'Licensed native script']]);
licensedCheck(!is_wp_error($scriptPage), 'Native script fixture page created');
$scriptEdit = wp_get_ability('etchwp-mcp/edit-page')->execute(['id' => $scriptPage['id'], 'expected_revision' => $scriptPage['revision'], 'operations' => [['op' => 'insert', 'block' => $scriptNative]]]);
licensedCheck(!is_wp_error($scriptEdit), 'Licensed Etch accepts native script authoring');
$scriptContent = get_post($scriptPage['id'])->post_content;
licensedCheck(parse_blocks($scriptContent)[0]['attrs']['script'] === ['code' => base64_encode($scriptSource)], 'Licensed Etch retains native script bytes');
do_blocks($scriptContent);
ob_start();
do_action('wp_head');
$scriptHead = ob_get_clean();
licensedCheck(str_contains($scriptHead, $scriptSource), 'Licensed Etch emits native script source in frontend head');

$scriptInspection = wp_get_ability('etchwp-mcp/inspect-page')->execute(['id' => $scriptPage['id']]);
licensedCheck(!is_wp_error($scriptInspection), 'Native browser fixture can be inspected');
$scriptPublished = wp_get_ability('etchwp-mcp/manage-page')->execute([
    'action' => 'publish', 'id' => $scriptPage['id'], 'expected_revision' => $scriptEdit['revision'],
]);
licensedCheck(!is_wp_error($scriptPublished), 'Native browser fixture publish request: ' . (is_wp_error($scriptPublished) ? $scriptPublished->get_error_message() : 'accepted'));
licensedCheck(!is_wp_error($scriptPublished) && get_post_status($scriptPage['id']) === 'publish', 'Native browser fixture published');
file_put_contents('/tmp/native-script-browser.json', wp_json_encode(['id' => $scriptPage['id']]));
