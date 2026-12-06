<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function acssCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "PASS licensed ACSS $message\n";
}
function acssRead(array $input = []): array
{
    $result = wp_get_ability('etchwp-mcp/inspect-acss')->execute($input);
    if (is_wp_error($result)) {
        throw new RuntimeException($result->get_error_message());
    }
    return $result;
}
function acssWrite(string $action, array $extra = []): mixed
{
    return wp_get_ability('etchwp-mcp/manage-acss')->execute(['action' => $action, 'expected_revision' => acssRead()['revision'], 'acknowledge_global_effect' => true] + $extra);
}
$schema = (new \Automatic_CSS\Model\Config\UI())->get_all_settings();
$colorId = null;
foreach ($schema as $id => $definition) {
    if (($definition['type'] ?? '') === 'color' && str_contains($id, 'primary')) {
        $colorId = $id;
        break;
    }
}
acssCheck($colorId !== null, 'Native UI schema exposes supported palette settings');
$settings = get_option('automatic_css_settings');
$settings['independent_future_field'] = ['preserve' => true];
$settings['provider_license_secret'] = 'mcp-fixture-private-provider-sentinel';
update_option('automatic_css_settings', $settings);
$rawSettings = '';
for ($rawPage = 1; $rawPage <= 100; ++$rawPage) {
    $rawChunk = acssRead(['mode' => 'raw', 'page' => $rawPage]);
    $rawSettings .= base64_decode($rawChunk['content'], true);
    if (!$rawChunk['has_more']) {
        break;
    }
}
acssCheck(!$rawChunk['has_more'] && hash('sha256', $rawSettings) === $rawChunk['sha256'], 'Raw design configuration chunks reconstruct the complete redacted document');
acssCheck(!str_contains($rawSettings, 'mcp-fixture-private-provider-sentinel') && !str_contains($rawSettings, 'provider_license_secret'), 'Raw configuration inspection never exports unknown provider secrets');
acssCheck(acssRead(['id' => 'provider_license_secret'])['total'] === 0, 'Normal configuration inspection also omits unknown internal settings');
$before = acssRead(['mode' => 'status']);
$dry = acssWrite('update', ['settings' => [$colorId => '#123456'], 'dry_run' => true]);
if (is_wp_error($dry)) {
    throw new RuntimeException($dry->get_error_message());
}
acssCheck(!$dry['changed'] && acssRead(['mode' => 'status'])['files'] === $before['files'], 'Native pure ACSS validation dry run does not regenerate files');
$saved = acssWrite('update', ['settings' => [$colorId => '#123456']]);
if (is_wp_error($saved)) {
    throw new RuntimeException($saved->get_error_message());
}
acssCheck(get_option('automatic_css_settings')[$colorId] === '#123456' && $saved['generation_verified'], 'Native API persists a palette change and reports generated files');
acssCheck(get_option('automatic_css_settings')['independent_future_field'] === ['preserve' => true], 'Scoped native persistence preserves unknown ACSS settings');
acssCheck(get_option('automatic_css_settings')['provider_license_secret'] === 'mcp-fixture-private-provider-sentinel', 'Omitted provider settings remain unchanged during native design updates');
$stale = wp_get_ability('etchwp-mcp/manage-acss')->execute(['action' => 'update', 'settings' => [$colorId => '#654321'], 'expected_revision' => $before['revision'], 'acknowledge_global_effect' => true]);
acssCheck(is_wp_error($stale) && $stale->get_error_code() === 'etchwp_mcp_revision_conflict', 'Stale ACSS fingerprints cannot overwrite newer configuration');
$invalid = acssWrite('update', ['settings' => ['unknown_setting' => 'value'], 'dry_run' => true]);
acssCheck(is_wp_error($invalid), 'Unknown authored ACSS settings are rejected');
$restored = acssWrite('restore', ['snapshot_id' => $saved['snapshot_id']]);
if (is_wp_error($restored)) {
    throw new RuntimeException($restored->get_error_message());
}
acssCheck(!is_wp_error($restored) && get_option('automatic_css_settings')[$colorId] === $settings[$colorId], 'ACSS recovery uses native settings validation and regeneration');
$scss = acssWrite('update', ['settings' => ['custom-global-css' => '$club-gap: 1rem; .club-acss-test { padding:$club-gap; &:hover { opacity:.9; } }']]);
if (is_wp_error($scss)) {
    throw new RuntimeException($scss->get_error_message());
}
$directory = wp_get_upload_dir()['basedir'] . '/automatic-css/';
acssCheck(str_contains(file_get_contents($directory . 'automatic-custom-css.css'), '.club-acss-test'), 'Native custom SCSS compiler produces framework-owned output');
acssCheck(get_option('automatic_css_global_css_confined') === 'yes', 'MCP SCSS imports retain native confined trust policy');
$classes = acssRead(['mode' => 'classes', 'search' => 'grid']);
$variables = acssRead(['mode' => 'variables', 'search' => 'space']);
acssCheck($classes['total'] > 0 && $variables['total'] > 0, 'Framework class and variable catalogues are searchable');
$fail = static function (): array {
    throw new RuntimeException('Disposable native compilation failure');
};
add_filter('automaticcss_generate_css', $fail, PHP_INT_MAX);
$partial = acssWrite('update', ['settings' => [$colorId => '#654321']]);
remove_filter('automaticcss_generate_css', $fail, PHP_INT_MAX);
if (!is_wp_error($partial) || empty($partial->get_error_data()['recovery']['configuration_restored'])) {
    throw new RuntimeException('Automatic recovery diagnostic: ' . wp_json_encode(is_wp_error($partial) ? $partial->get_error_data() : $partial));
}
acssCheck(is_wp_error($partial) && $partial->get_error_data()['save_dispatched'] && $partial->get_error_data()['recovery']['attempted'] && $partial->get_error_data()['recovery']['configuration_restored'] && !$partial->get_error_data()['recovery']['generation_verified'], 'Persistent native compilation failure reports partial automatic recovery accurately');
acssCheck(acssRead(['mode' => 'status'])['last_attempt']['generation_verified'] === false, 'Generation status records native failures separately from settings persistence');
$recovered = acssWrite('restore', ['snapshot_id' => $partial->get_error_data()['snapshot_id']]);
if (is_wp_error($recovered)) {
    throw new RuntimeException('Explicit recovery diagnostic: ' . wp_json_encode($recovered->get_error_data()));
}
acssCheck(!is_wp_error($recovered), 'Explicit native recovery remains available after partial generation failure');
$once = 0;
$failOnce = static function ($handles) use (&$once): array {
    if (++$once === 1) {
        throw new RuntimeException('One failed generation');
    }
    return $handles;
};
add_filter('automaticcss_generate_css', $failOnce, PHP_INT_MAX);
$prior = get_option('automatic_css_settings');
$compensated = acssWrite('update', ['settings' => [$colorId => '#234567']]);
remove_filter('automaticcss_generate_css', $failOnce, PHP_INT_MAX);
acssCheck(is_wp_error($compensated) && $compensated->get_error_data()['recovery']['generation_verified'] && $compensated->get_error_data()['recovery']['previous_configuration_verified'] && get_option('automatic_css_settings') === $prior, 'One-shot generation failure automatically restores and regenerates previous configuration');
$once = 0;
$badOutput = static function ($handles) use (&$once): array {
    return ++$once === 1 ? [] : $handles;
};
add_filter('automaticcss_generate_css', $badOutput, PHP_INT_MAX);
$verification = acssWrite('update', ['settings' => [$colorId => '#345678']]);
remove_filter('automaticcss_generate_css', $badOutput, PHP_INT_MAX);
acssCheck(is_wp_error($verification) && $verification->get_error_data()['recovery']['generation_verified'], 'Unverifiable native generation output triggers verified automatic recovery');
$once = 0;
$persistFailure = static function ($name) use (&$once): void {
    if ($name === 'automatic_css_settings' && ++$once === 1) {
        throw new RuntimeException('Native post-persistence hook failed');
    }
};
add_action('updated_option', $persistFailure);
$persistence = acssWrite('update', ['settings' => [$colorId => '#456789']]);
remove_action('updated_option', $persistFailure);
acssCheck(is_wp_error($persistence) && $persistence->get_error_data()['recovery']['configuration_restored'], 'Post-persistence hook failure retains a snapshot and attempts native recovery');
echo "Completed licensed ACSS management phase\n";
