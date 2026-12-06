<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function recipeCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo 'PASS native recipes ' . $message . PHP_EOL;
}
$recipeRead = wp_get_ability('etchwp-mcp/inspect-acss');
$recipeWrite = wp_get_ability('etchwp-mcp/manage-acss');
$recipeNative = \Automatic_CSS\API::get_all_recipes();
$recipeList = $recipeRead->execute(['mode' => 'recipes']);
recipeCheck(!is_wp_error($recipeList) && $recipeList['total'] === count($recipeNative) && !isset($recipeList['encoding']), 'Native recipe catalogue is structured and matches public ACSS API');
$recipeInspected = $recipeRead->execute(['mode' => 'recipes', 'id' => 'grid-2']);
recipeCheck(!is_wp_error($recipeInspected) && $recipeInspected['document']['expansion'] === $recipeNative['grid-2'], 'Individual recipe inspection preserves native expansion bytes');
$recipeRaw = $recipeRead->execute(['mode' => 'recipes', 'id' => 'grid-2', 'raw' => true]);
recipeCheck(!is_wp_error($recipeRaw) && $recipeRaw['encoding'] === 'base64' && json_decode(base64_decode($recipeRaw['content']), true)['expansion'] === $recipeNative['grid-2'], 'Explicit raw recipe inspection retains complete native JSON');
$recipeBatch = [
    ['id' => 'grid-2', 'sha256' => hash('sha256', $recipeNative['grid-2']), 'format' => 'declarations', 'selector' => '.mcp-native-recipe-grid'],
    ['id' => 'auto-grid', 'sha256' => hash('sha256', $recipeNative['auto-grid']), 'format' => 'rules', 'selector' => '.mcp-native-recipe-auto'],
    ['id' => 'primary-clr', 'sha256' => hash('sha256', $recipeNative['primary-clr']), 'format' => 'value', 'selector' => '.mcp-native-recipe-color', 'property' => 'color'],
];
$recipeSettingsBefore = get_option('automatic_css_settings');
$recipeStatusBefore = $recipeRead->execute(['mode' => 'status']);
$recipeInput = ['action' => 'apply-recipes', 'expected_revision' => $recipeStatusBefore['revision'], 'acknowledge_global_effect' => true, 'recipes' => $recipeBatch];
$recipeDry = $recipeWrite->execute($recipeInput + ['dry_run' => true]);
recipeCheck(!is_wp_error($recipeDry) && !$recipeDry['changed'] && $recipeRead->execute(['mode' => 'status'])['files'] === $recipeStatusBefore['files'] && get_option('automatic_css_settings') === $recipeSettingsBefore, 'Recipe batch dry run does not persist or generate CSS');
$recipeStale = $recipeInput;
$recipeStale['recipes'][0]['sha256'] = str_repeat('0', 64);
$recipeRejected = $recipeWrite->execute($recipeStale);
recipeCheck(is_wp_error($recipeRejected) && get_option('automatic_css_settings') === $recipeSettingsBefore, 'Changed or unreviewed recipe hashes fail before persistence');
$recipeSaved = $recipeWrite->execute($recipeInput);
if (is_wp_error($recipeSaved)) {
    throw new RuntimeException($recipeSaved->get_error_message() . ' ' . wp_json_encode($recipeSaved->get_error_data()));
}
recipeCheck($recipeSaved['generation_verified'] && str_starts_with(get_option('automatic_css_settings')['custom-global-css'], $recipeSettingsBefore['custom-global-css']), 'Native recipe batch preserves prior SCSS and verifies native generation');
$recipeGenerated = file_get_contents(wp_get_upload_dir()['basedir'] . '/automatic-css/automatic-custom-css.css');
recipeCheck(str_contains($recipeGenerated, '.mcp-native-recipe-grid') && str_contains($recipeGenerated, '.mcp-native-recipe-auto') && str_contains($recipeGenerated, '.mcp-native-recipe-color'), 'Native compiler renders declarations, root-rule and value recipe placements');
$recipeDuplicate = $recipeWrite->execute(array_replace($recipeInput, ['expected_revision' => $recipeRead->execute([])['revision']]));
recipeCheck(is_wp_error($recipeDuplicate), 'Repeated exact recipe placement is rejected instead of duplicated');
$recipeAfter = get_option('automatic_css_settings');
$recipeUnsafeFilter = static function ($contents) {
    $contents['content']['mcp-unsafe-fixture'] = '.unsafe { background: url(javascript:alert(1)); }';
    return $contents;
};
add_filter('acss/config/utility-expansions/all-expansions.json/after_load', $recipeUnsafeFilter);
$recipeUnsafe = $recipeWrite->execute(['action' => 'apply-recipes', 'expected_revision' => $recipeRead->execute([])['revision'], 'acknowledge_global_effect' => true, 'recipes' => [['id' => 'mcp-unsafe-fixture', 'sha256' => hash('sha256', '.unsafe { background: url(javascript:alert(1)); }'), 'format' => 'rules']]]);
remove_filter('acss/config/utility-expansions/all-expansions.json/after_load', $recipeUnsafeFilter);
recipeCheck(is_wp_error($recipeUnsafe) && get_option('automatic_css_settings') === $recipeAfter, 'Unsafe native expansion URLs are rejected without persistence');
$recipeFaultOnce = 0;
$recipeFault = static function ($handles) use (&$recipeFaultOnce) {
    if (++$recipeFaultOnce === 1) {
        throw new RuntimeException('Recipe generation fixture failure');
    }
    return $handles;
};
add_filter('automaticcss_generate_css', $recipeFault, PHP_INT_MAX);
$recipeFaultRequest = $recipeBatch[0];
$recipeFaultRequest['selector'] = '.mcp-recipe-recovery';
$recipeFailed = $recipeWrite->execute(['action' => 'apply-recipes', 'expected_revision' => $recipeRead->execute([])['revision'], 'acknowledge_global_effect' => true, 'recipes' => [$recipeFaultRequest]]);
remove_filter('automaticcss_generate_css', $recipeFault, PHP_INT_MAX);
recipeCheck(is_wp_error($recipeFailed) && !empty($recipeFailed->get_error_data()['recovery']['generation_verified']) && get_option('automatic_css_settings') === $recipeAfter, 'Recipe generation failure recovers previous native configuration and verified output');
wp_set_current_user(0);
recipeCheck(is_wp_error($recipeRead->execute(['mode' => 'recipes'])), 'Anonymous native recipe catalogue inspection is denied');
