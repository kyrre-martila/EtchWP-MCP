<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

use EtchWpMcp\Dependencies;
use EtchWpMcp\ReadAbilities;

$phase = $argv[1] ?? '';
$_SERVER['HTTP_HOST'] = 'localhost';
if ($phase === 'install') {
    define('WP_INSTALLING', true);
}

define('WP_USE_THEMES', false);
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

function check(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
    echo "PASS $description\n";
}

function mcpRequest(string $method, array $params, string $auth, ?string &$session): array
{
    $session ??= '';
    $headers = ['Content-Type: application/json', 'Accept: application/json, text/event-stream'];
    if ($session !== '') {
        $headers[] = 'Mcp-Session-Id: ' . $session;
        $headers[] = 'MCP-Protocol-Version: 2025-11-25';
    }

    $message = ['jsonrpc' => '2.0', 'method' => $method, 'params' => (object) $params];
    if ($method !== 'notifications/initialized') {
        $message['id'] = 1;
    }

    $curl = curl_init('http://localhost/?rest_route=/mcp/mcp-adapter-default-server');
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS => json_encode($message, JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$session): int {
            if (stripos($header, 'Mcp-Session-Id:') === 0) {
                $session = trim(substr($header, strlen('Mcp-Session-Id:')));
            }
            return strlen($header);
        },
    ]);
    if ($auth !== '') {
        curl_setopt($curl, CURLOPT_USERPWD, $auth);
    }
    $body = curl_exec($curl);
    if ($body === false) {
        throw new RuntimeException(curl_error($curl));
    }
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    return [$status, json_decode($body, true)];
}

function ability(string $name): WP_Ability
{
    $ability = wp_get_ability('etchwp-mcp/' . $name);
    if (!$ability) {
        throw new RuntimeException("Missing ability $name");
    }
    return $ability;
}

$adapter = 'mcp-adapter/mcp-adapter.php';
$plugin = 'etchwp-mcp/etchwp-mcp.php';
$fixture = 'etch-fixture/etch.php';

switch ($phase) {
    case 'install':
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        wp_install('Etch fixture', 'fixture-admin', 'admin@example.invalid', false, '', wp_generate_password());
        update_option('siteurl', 'http://localhost');
        update_option('home', 'http://localhost');
        check(activate_plugin($adapter) === null, 'Official adapter activates');
        check(activate_plugin($plugin) === null, 'Plugin activates without Etch active');
        \EtchWpMcp\OAuthStore::install();
        $wpdb->query('ALTER TABLE ' . \EtchWpMcp\OAuthStore::table() . ' DROP COLUMN updated');
        update_option('etchwp_mcp_oauth_schema', '1');
        deactivate_plugins($adapter);
        rename(WP_PLUGIN_DIR . '/etch-fixture', WP_CONTENT_DIR . '/etch-fixture-staged');
        rename(WP_PLUGIN_DIR . '/mcp-adapter', WP_CONTENT_DIR . '/mcp-adapter-staged');
        break;

    case 'missing':
        check(get_option('etchwp_mcp_oauth_schema') === '2', 'Upgrade existing OAuth storage schema');
        check($wpdb->get_var('SHOW COLUMNS FROM ' . \EtchWpMcp\OAuthStore::table() . " LIKE 'updated'") === 'updated', 'Upgrade adds client lifecycle timestamp');
        $issues = implode(' ', Dependencies::issues());
        check(str_contains($issues, 'Install Etch'), 'Detect missing Etch');
        check(str_contains($issues, 'Install the official MCP Adapter'), 'Detect missing adapter');
        check(!wp_has_ability('etchwp-mcp/get-site-info'), 'No ability when dependencies are missing');
        rename(WP_CONTENT_DIR . '/etch-fixture-staged', WP_PLUGIN_DIR . '/etch-fixture');
        rename(WP_CONTENT_DIR . '/mcp-adapter-staged', WP_PLUGIN_DIR . '/mcp-adapter');
        break;

    case 'inactive':
        $issues = implode(' ', Dependencies::issues());
        check(str_contains($issues, 'Activate Etch'), 'Detect inactive Etch');
        check(str_contains($issues, 'Activate the official MCP Adapter'), 'Detect inactive adapter');
        check(!wp_has_ability('etchwp-mcp/get-site-info'), 'No ability when dependencies are inactive');
        check(activate_plugin($adapter) === null, 'Reactivate separate adapter');
        check(activate_plugin($fixture) === null, 'Activate independent Etch test double');
        $file = WP_PLUGIN_DIR . '/' . $fixture;
        file_put_contents($file, str_replace('Version: 1.9.2', 'Version: 2.0.0', file_get_contents($file)));
        break;

    case 'unsupported':
        check(str_contains(implode(' ', Dependencies::issues()), 'exactly one supported Etch'), 'Detect unsupported Etch');
        check(!wp_has_ability('etchwp-mcp/get-site-info'), 'No ability on unsupported Etch');
        check(Dependencies::mcpIssues() === [], 'Etch incompatibility does not disable WordPress MCP');
        check(isset(rest_get_server()->get_routes()['/mcp/mcp-adapter-default-server']), 'Native MCP remains registered without supported Etch');
        $file = WP_PLUGIN_DIR . '/' . $fixture;
        file_put_contents($file, str_replace('Version: 2.0.0', 'Version: 1.9.2', file_get_contents($file)));

        // Keep the official plugin path and active status but simulate an incompatible API.
        $adapterFile = WP_PLUGIN_DIR . '/' . $adapter;
        rename($adapterFile, WP_CONTENT_DIR . '/mcp-adapter-bootstrap-staged');
        file_put_contents($adapterFile, <<<'PHP'
<?php
/**
 * Plugin Name: MCP Adapter fixture
 * Version: 0.8.0
 */
namespace WP\MCP\Core {
    final class McpAdapter {}
}
namespace WP\MCP\Transport {
    class HttpTransport {
        public function check_permission(\WP_REST_Request $request): bool { return true; }
    }
}
PHP);
        break;

    case 'incompatible-adapter':
        try {
            check(str_contains(implode(' ', Dependencies::mcpIssues()), 'HTTP transport API is incompatible'), 'Reject newer adapter with a missing transport method');
            check(!wp_has_ability('etchwp-mcp/get-site-info'), 'Do not register abilities with incompatible transport');
            $config = ['mcp_transports' => [\WP\MCP\Transport\HttpTransport::class]];
            check(\EtchWpMcp\Plugin::transport($config) === $config, 'Do not load OAuth wrapper with incompatible transport');
        } finally {
            rename(WP_CONTENT_DIR . '/mcp-adapter-bootstrap-staged', WP_PLUGIN_DIR . '/' . $adapter);
        }
        break;

    case 'ready':
        check(Dependencies::issues() === [], 'Detect supported dependencies');
        $etchFile = WP_PLUGIN_DIR . '/' . $fixture;
        $originalEtch = file_get_contents($etchFile);
        try {
            foreach (['1.9.1' => false, '1.9.2' => true, '1.9.3' => true, '2.0.0' => false] as $version => $compatible) {
                $header = str_replace('Version: 1.9.2', 'Version: ' . $version, $originalEtch);
                check(file_put_contents($etchFile, $header) !== false, "Set Etch fixture header $version");
                wp_clean_plugins_cache(false);
                check((Dependencies::issues() === []) === $compatible, "Check Etch version $version");
                check(Dependencies::etchVersion() === $version, "Report installed Etch version $version");
                if ($compatible) {
                    check(ability('get-site-info')->execute()['etch_version'] === $version, "Report actual Etch version through MCP $version");
                }
            }
        } finally {
            file_put_contents($etchFile, $originalEtch);
            wp_clean_plugins_cache(false);
        }
        $adapterFile = WP_PLUGIN_DIR . '/' . $adapter;
        $original = file_get_contents($adapterFile);
        try {
            foreach (['0.7.1' => false, '0.7.2' => true, '0.7.4' => true, '0.8.0' => true] as $version => $compatible) {
                $header = preg_replace('/^([ \t]*\* Version:[ \t]*)[^\r\n]+/m', '${1}' . $version, $original, 1, $count);
                check($count === 1 && file_put_contents($adapterFile, $header) !== false, "Set adapter fixture header $version");
                wp_clean_plugins_cache(false);
                check(get_plugins()[$adapter]['Version'] === $version, "Read adapter fixture header $version");
                check((Dependencies::mcpIssues() === []) === $compatible, "Check minimum and compatible newer adapter version $version");
            }
        } finally {
            file_put_contents($adapterFile, $original);
            wp_clean_plugins_cache(false);
        }
        check(wp_has_ability_category('etchwp-mcp'), 'Register Etch category');
        foreach (ReadAbilities::names() as $name) {
            check(wp_has_ability($name), "Register $name");
        }

        check(ability('get-site-info')->execute()->get_error_code() === 'ability_invalid_permissions', 'Deny anonymous ability execution');
        $subscriber = wp_insert_user(['user_login' => 'fixture-subscriber', 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
        wp_set_current_user($subscriber);
        check(is_wp_error(ability('get-site-info')->execute()), 'Deny subscriber ability execution');

        $author = wp_insert_user(['user_login' => 'fixture-author', 'user_pass' => wp_generate_password(), 'role' => 'author']);
        $page = wp_insert_post([
            'post_type' => 'page',
            'post_title' => 'Fixture page',
            'post_status' => 'publish',
            'post_content' => '<!-- wp:etch/element {"secret":"fixture-secret"} --><!-- wp:etch/text /--><!-- /wp:etch/element -->',
            'post_author' => 1,
        ]);
        $draft = wp_insert_post(['post_type' => 'page', 'post_title' => 'Hidden draft', 'post_author' => 1]);
        $protected = wp_insert_post([
            'post_type' => 'page',
            'post_title' => 'Protected',
            'post_status' => 'publish',
            'post_password' => 'fixture-secret',
        ]);
        wp_set_current_user($author);
        $structure = ability('inspect-page');
        check(is_wp_error($structure->execute(['id' => -1])), 'Reject invalid ID');
        check(is_wp_error($structure->execute(['id' => $draft])), 'Deny another user’s draft');
        check(is_wp_error($structure->execute(['id' => $protected])), 'Deny password-protected page');
        check(is_wp_error($structure->execute(['id' => $page, 'route' => '/unknown'])), 'Reject unknown input');
        check(is_wp_error(ability('list-pages')->execute(['per_page' => 51])), 'Reject excessive page size');
        $pages = ability('list-pages')->execute();
        if (is_wp_error($pages)) {
            throw new RuntimeException($pages->get_error_message());
        }
        check(is_array($pages) && in_array($page, array_column($pages['items'], 'id'), true), 'List accessible published page');
        check(!in_array($protected, array_column($pages['items'], 'id'), true), 'Exclude protected page from list');
        wp_set_current_user(1);
        $result = $structure->execute(['id' => $page]);
        check(!is_wp_error($result) && ($result['items'][0]['block']['blockName'] ?? null) === 'etch/element' && ($result['items'][1]['path'] ?? null) === [0, 0], 'Inspect nested native blocks as authorized editor');
        $styles = ability('inspect-styles')->execute(['collection' => 'styles', 'per_page' => 1]);
        check(!is_wp_error($styles) && count($styles['items']) === 1 && $styles['has_more'], 'Paginate native style definitions');
        wp_set_current_user($author);
        check(str_contains(ability('get-authoring-guide')->execute()['guide'], 'Automatic.css'), 'Return bundled authoring guide');
        check(ability('get-site-info')->execute()['etch_version'] === '1.9.2', 'Return supported Etch version');

        $routes = rest_get_server()->get_routes();
        check(isset($routes['/mcp/mcp-adapter-default-server']), 'Preserve native official adapter endpoint');

        $override = static fn() => new WP_Error('fixture_denied', 'fixture-secret', ['status' => 403]);
        add_filter('rest_pre_dispatch', $override);
        $result = ability('inspect-styles')->execute(['collection' => 'styles']);
        check(is_wp_error($result) && $result->get_error_code() === 'etchwp_mcp_etch_denied', 'Normalize Etch errors');
        check(!str_contains($result->get_error_message(), 'fixture-secret'), 'Exclude upstream error details');
        remove_filter('rest_pre_dispatch', $override);
        add_filter('rest_endpoints', static function (array $routes): array {
            unset($routes['/etch-api/styles']);
            return $routes;
        });
        $result = ability('inspect-styles')->execute(['collection' => 'styles']);
        check(is_wp_error($result) && $result->get_error_code() === 'etchwp_mcp_etch_denied', 'Handle missing Etch route');
        check(get_post($page)->post_content !== '' && get_post($draft)->post_status === 'draft', 'Read operations preserve fixture posts');

        $credential = WP_Application_Passwords::create_new_application_password($author, ['name' => 'Disposable MCP test']);
        check(!is_wp_error($credential), 'Create disposable Application Password');
        $password = $credential[0];
        [$status, $response] = mcpRequest('initialize', [], '', $session);
        check(
            in_array($status, [401, 403], true),
            sprintf('Reject anonymous HTTP transport (HTTP %d, code %s)', $status, $response['code'] ?? 'none')
        );

        $auth = "fixture-author:$password";
        [$status, $response] = mcpRequest('initialize', [
            'protocolVersion' => '2025-11-25',
            'capabilities' => (object) [],
            'clientInfo' => ['name' => 'Etch fixture', 'version' => '1'],
        ], $auth, $session);
        check($status === 200 && ($response['result']['protocolVersion'] ?? '') === '2025-11-25' && $session !== '', 'Negotiate MCP HTTP protocol with Application Password');
        [$status] = mcpRequest('notifications/initialized', [], $auth, $session);
        check($status === 202, 'Complete MCP HTTP initialization');
        [$status, $response] = mcpRequest('tools/list', [], $auth, $session);
        $names = array_column($response['result']['tools'] ?? [], 'name');
        sort($names);
        $expected = ['mcp-adapter-discover-abilities', 'mcp-adapter-execute-ability', 'mcp-adapter-get-ability-info'];
        sort($expected);
        check($status === 200 && $names === $expected, 'Discover native adapter tools over HTTP');
        [$status, $response] = mcpRequest('tools/call', [
            'name' => 'mcp-adapter-execute-ability',
            'arguments' => ['ability_name' => 'etchwp-mcp/list-pages', 'parameters' => (object) []],
        ], $auth, $session);
        check(
            $status === 200 &&
            in_array($page, array_column($response['result']['structuredContent']['data']['items'] ?? [], 'id'), true),
            'List permitted pages over authenticated MCP HTTP'
        );
        [$status, $response] = mcpRequest('tools/call', [
            'name' => 'mcp-adapter-execute-ability',
            'arguments' => ['ability_name' => 'etchwp-mcp/inspect-page', 'parameters' => ['id' => $draft]],
        ], $auth, $session);
        check(
            $status === 200 && (!empty($response['result']['isError']) || isset($response['error']) || ($response['result']['structuredContent']['success'] ?? true) === false),
            'Preserve authenticated user’s object permissions over MCP HTTP'
        );
        check(activate_plugin('third-party-fixture/plugin.php') === null, 'Activate independent third-party MCP fixture');
        break;

    default:
        throw new RuntimeException('Unknown test phase.');
}

echo "Completed $phase phase\n";
