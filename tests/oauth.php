<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

use EtchWpMcp\OAuth;
use EtchWpMcp\OAuthStore;

$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['HTTPS'] = 'on';
require '/var/www/html/wp-load.php';
update_option('home', 'https://localhost');
update_option('siteurl', 'https://localhost');
$GLOBALS['wp_rewrite']->set_permalink_structure('/%postname%/');
flush_rewrite_rules();

function check(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
    echo "PASS $description\n";
}

/** Real HTTPS fixture traffic; trust only the disposable self-signed fixture in this test. */
function http(string $url, ?array $data = null, array $headers = [], string $cookie = '', bool $json = false): array
{
    $ch = curl_init($url);
    $received = [];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false, CURLOPT_TIMEOUT => 15,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$received): int {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $received[strtolower($name)] = trim($value);
            }
            return strlen($line);
        }]);
    if ($cookie !== '') {
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie);
    }
    if ($data !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $json ? wp_json_encode($data) : http_build_query($data));
        $headers[] = 'Content-Type: ' . ($json ? 'application/json' : 'application/x-www-form-urlencoded');
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $body = curl_exec($ch);
    if ($body === false) {
        throw new RuntimeException(curl_error($ch));
    }
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$status, json_decode($body, true), $received, $body];
}

function login(string $name): string
{
    $password = wp_generate_password();
    $user = get_user_by('login', $name);
    wp_set_password($password, $user->ID);
    $cookie = tempnam('/tmp', 'etch-cookie');
    http('https://localhost/wp-login.php', null, [], $cookie);
    [$status] = http('https://localhost/wp-login.php', ['log' => $name, 'pwd' => $password,
        'redirect_to' => 'https://localhost/wp-admin/', 'testcookie' => '1'], [], $cookie);
    check($status === 302, 'WordPress login succeeds');
    return $cookie;
}

function params(array $client): array
{
    global $verifier;
    return ['client_id' => $client['client_id'], 'redirect_uri' => 'https://client.example/callback?keep=1',
        'response_type' => 'code', 'resource' => OAuth::resource(), 'scope' => OAuth::SCOPE,
        'state' => 'opaque-state-123', 'code_challenge_method' => 'S256',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')];
}

function consent(array $client, string $cookie, string $decision = 'allow'): string
{
    $p = params($client);
    $url = OAuth::metadata(false)['authorization_endpoint'] . '&' . http_build_query($p);
    [$status, , $headers, $html] = http($url, null, [], $cookie);
    check($status === 200 && str_contains($html, 'read and write operations') && str_contains($html, 'name="viewport"'), 'Display responsive service consent for reads and writes');
    check(str_contains($headers['content-security-policy'] ?? '', "frame-ancestors 'none'"), 'Protect consent against framing');
    check(str_contains($headers['content-security-policy'] ?? '', "form-action 'self' https://client.example;"), 'GET policy permits exact callback origin');
    preg_match('/name="pending" value="([^"]+)"/', $html, $pending);
    preg_match('/name="_wpnonce" value="([^"]+)"/', $html, $nonce);
    $post = ['action' => 'etchwp_mcp_authorize', 'pending' => $pending[1], '_wpnonce' => $nonce[1], 'decision' => $decision];
    [$status] = http(admin_url('admin-post.php'), $post + ['unused' => ''], [], '');
    check($status === 403, 'Anonymous user cannot submit consent');
    $bad = $post;
    $bad['_wpnonce'] = 'bad';
    [$status] = http(admin_url('admin-post.php'), $bad, [], $cookie);
    check($status === 403, 'Reject consent CSRF');
    global $subscriber, $author;
    [$status, , $wrongUserHeaders] = http(admin_url('admin-post.php'), $post, [], $cookie === $subscriber ? $author : $subscriber);
    check($status === 403 && ($wrongUserHeaders['x-etchwp-oauth-reason'] ?? '') === 'user_mismatch', 'Reject consent by another user without consuming it');
    [$status, , $headers] = http(admin_url('admin-post.php'), $post + ['redirect_uri' => 'https://evil.example/callback'], [], $cookie);
    check($status === 303, 'Submit explicit authorization decision with See Other');
    check(str_contains($headers['content-security-policy'] ?? '', "form-action 'self' https://client.example;"), 'POST policy permits exact callback origin');
    parse_str(wp_parse_url($headers['location'], PHP_URL_QUERY), $query);
    check(($query['state'] ?? '') === $p['state'] && ($query['iss'] ?? '') === OAuth::issuer() && ($query['keep'] ?? '') === '1', 'Preserve state, issuer and registered redirect query');
    [$status, , $replayHeaders] = http(admin_url('admin-post.php'), $post, [], $cookie);
    check($status === 403 && ($replayHeaders['x-etchwp-oauth-reason'] ?? '') === 'consent_unavailable', 'Consent is single-use with safe reason code');
    if ($decision === 'deny') {
        check(($query['error'] ?? '') === 'access_denied', 'Denial returns no code');
        return '';
    }
    return $query['code'];
}

function exchange(array $client, string $code, string $verify = ''): array
{
    global $verifier;
    return http(OAuth::endpoint('token'), ['client_id' => $client['client_id'],
        'grant_type' => 'authorization_code', 'code' => $code, 'resource' => OAuth::resource(),
        'redirect_uri' => 'https://client.example/callback?keep=1', 'code_verifier' => $verify ?: $verifier]);
}

function mcp(string $token, string $method, array $params = [], string $session = ''): array
{
    $headers = ['Authorization: Bearer ' . $token, 'Accept: application/json, text/event-stream'];
    if ($session !== '') {
        $headers[] = 'Mcp-Session-Id: ' . $session;
        $headers[] = 'MCP-Protocol-Version: 2025-11-25';
    }
    $data = ['jsonrpc' => '2.0', 'method' => $method, 'params' => (object) $params];
    if ($method !== 'notifications/initialized') {
        $data['id'] = 1;
    }
    return http(OAuth::resource(), $data, $headers, '', true);
}

$verifier = OAuthStore::secret();
check(OAuth::enabled(), 'OAuth enables only on supported HTTPS fixture');
[$status] = http('http://localhost/?rest_route=/etchwp-mcp-oauth/v1/resource');
check($status === 503, 'OAuth endpoints reject insecure HTTP even with canonical HTTPS URLs');
foreach (
    [OAuth::metadataUrl(), 'https://localhost/.well-known/oauth-protected-resource',
    'https://localhost/.well-known/oauth-protected-resource/wp-json/mcp/mcp-adapter-default-server'] as $url
) {
    [$status, $data] = http($url);
    check($status === 200 && $data['resource'] === OAuth::resource(), 'Discover protected resource metadata');
}
[$status, $data] = http('https://localhost/.well-known/oauth-authorization-server');
check($status === 200 && $data['code_challenge_methods_supported'] === ['S256'], 'Discover authorization server S256 metadata');
[$status, , $headers] = http(OAuth::resource(), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'], [], '', true);
check($status === 401 && str_contains($headers['www-authenticate'] ?? '', OAuth::metadataUrl()), 'Anonymous MCP has discovery challenge');
foreach (['http://evil.example/cb', 'https://a.example/cb#fragment', 'https://u:p@a.example/cb', 'https://a.example/ cb', 'javascript:alert(1)'] as $uri) {
    [$status] = http(OAuth::endpoint('register'), ['redirect_uris' => [$uri]], [], '', true);
    check($status === 400, 'Reject unsafe registered redirect');
}
[$status, $client] = http(OAuth::endpoint('register'), ['client_name' => 'Fixture client',
    'redirect_uris' => ['https://client.example/callback?keep=1'],
    'grant_types' => ['authorization_code', 'refresh_token'], 'token_endpoint_auth_method' => 'none'], [], '', true);
check($status === 201 && !isset($client['client_secret']), 'DCR registers public PKCE client');
$p = params($client);
foreach (
    ['redirect_uri' => 'https://evil.example/callback', 'resource' => 'https://other.example/mcp',
    'code_challenge_method' => 'plain', 'scope' => 'etch:write', 'code_challenge' => 'short'] as $key => $bad
) {
    $invalid = $p;
    $invalid[$key] = $bad;
    [$status, , $headers] = http(OAuth::metadata(false)['authorization_endpoint'] . '&' . http_build_query($invalid));
    check($status === 400 && !isset($headers['location']), 'Reject invalid authorization without external redirect');
}
foreach (['https://client.example/other', 'https://client.example/callback?keep=2'] as $uri) {
    $invalid = array_replace($p, ['redirect_uri' => $uri]);
    [$status, , $headers] = http(OAuth::metadata(false)['authorization_endpoint'] . '&' . http_build_query($invalid));
    check($status === 400 && !isset($headers['location']), 'Registered origin still requires exact callback path and query');
}
[$status, , $headers] = http(OAuth::metadata(false)['authorization_endpoint'] . '&' . http_build_query($p));
check($status === 302 && str_contains($headers['location'], 'wp-login.php'), 'Anonymous authorization uses WordPress login');
$author = login('fixture-author');
$subscriber = login('fixture-subscriber');
[$status] = http(OAuth::metadata(false)['authorization_endpoint'] . '&' . http_build_query($p), null, [], $subscriber);
check($status === 200, 'Subscriber can authorize the native MCP service');
// Removing a registration after consent display must fail locally for either decision.
[$status, $removedClient] = http(OAuth::endpoint('register'), ['redirect_uris' => ['https://client.example/callback?keep=1'],
    'token_endpoint_auth_method' => 'none'], [], '', true);
check($status === 201, 'Register callback revalidation fixture');
[$status, , , $removedHtml] = http(OAuth::metadata(false)['authorization_endpoint'] . '&' .
    http_build_query(params($removedClient)), null, [], $author);
preg_match('/name="pending" value="([^"]+)"/', $removedHtml, $removedPending);
preg_match('/name="_wpnonce" value="([^"]+)"/', $removedHtml, $removedNonce);
OAuthStore::remove($removedClient['client_id']);
foreach (['allow', 'deny'] as $decision) {
    [$status, , $headers] = http(admin_url('admin-post.php'), ['action' => 'etchwp_mcp_authorize',
        'pending' => $removedPending[1], '_wpnonce' => $removedNonce[1], 'decision' => $decision], [], $author);
    check(
        $status === 403 && !isset($headers['location']) &&
        ($headers['x-etchwp-oauth-reason'] ?? '') === 'callback_invalid' &&
        !str_contains($headers['content-security-policy'] ?? '', 'https://client.example'),
        'Removed callback is rejected before CSP expansion or redirect'
    );
}
consent($client, $author, 'deny');
$code = consent($client, $author);
[$status] = exchange($client, $code, str_repeat('x', 43));
check($status === 400, 'Wrong PKCE verifier rejected');
[$status] = http(OAuth::endpoint('token'), ['client_id' => $client['client_id'], 'grant_type' => 'authorization_code',
    'code' => $code, 'resource' => OAuth::resource(), 'redirect_uri' => 'https://evil.example/callback', 'code_verifier' => $verifier]);
check($status === 400, 'Code exchange requires exact original redirect');
[$status, $tokens] = exchange($client, $code);
check($status === 200 && isset($tokens['access_token'], $tokens['refresh_token']), 'Issue access and refresh tokens');
[$status] = exchange($client, $code);
check($status === 400, 'Authorization code cannot replay');
check(!OAuthStore::consume($code, 'code'), 'Atomic consumed code remains consumed');
$init = ['protocolVersion' => '2025-11-25', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'OAuth fixture', 'version' => '1']];
[$status, $result, $headers] = mcp($tokens['access_token'], 'initialize', $init);
$session = $headers['mcp-session-id'] ?? '';
check($status === 200 && $session !== '' && isset($result['result']), 'Initialize MCP using OAuth');
[$status] = mcp($tokens['access_token'], 'notifications/initialized', [], $session);
check($status === 202, 'Complete OAuth MCP initialization');
[$status, $data] = mcp($tokens['access_token'], 'tools/list', [], $session);
check($status === 200 && in_array('mcp-adapter-execute-ability', array_column($data['result']['tools'] ?? [], 'name'), true), 'OAuth exposes native adapter tools');
foreach (['get-site-info', 'list-pages', 'get-authoring-guide'] as $name) {
    [$status, $result] = mcp($tokens['access_token'], 'tools/call', ['name' => 'mcp-adapter-execute-ability', 'arguments' => ['ability_name' => 'etchwp-mcp/' . $name, 'parameters' => (object) []]], $session);
    check($status === 200 && empty($result['result']['isError']) && ($result['result']['structuredContent']['success'] ?? false) === true, 'Execute read tool with OAuth: ' . $name);
}
[$status, $result] = mcp($tokens['access_token'], 'tools/call', ['name' => 'mcp-adapter-execute-ability', 'arguments' => ['ability_name' => 'etchwp-mcp/inspect-styles', 'parameters' => ['collection' => 'styles']]], $session);
check($status === 200 && ($result['result']['structuredContent']['success'] ?? false) === true, 'Inspect native styles with OAuth');
foreach (['list-global-styles', 'get-page-structure'] as $removed) {
    [$status, $result] = mcp($tokens['access_token'], 'tools/call', ['name' => 'mcp-adapter-execute-ability', 'arguments' => ['ability_name' => 'etchwp-mcp/' . $removed, 'parameters' => (object) []]], $session);
    check($status === 200 && (!empty($result['result']['isError']) || isset($result['error']) || ($result['result']['structuredContent']['success'] ?? true) === false), 'Removed OAuth ability denied: ' . $removed);
}
$previousUser = get_user_by('login', 'fixture-subscriber')->ID;
wp_set_current_user($previousUser);
$internal = new WP_REST_Request('POST', OAuth::ROUTE);
$internal->set_header('authorization', 'Bearer ' . $tokens['access_token']);
$internal->set_header('content-type', 'application/json');
$internal->set_header('accept', 'application/json, text/event-stream');
$internal->set_body(wp_json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => $init]));
$internalResponse = rest_do_request($internal);
check($internalResponse->get_status() === 200 && get_current_user_id() === $previousUser, 'Bearer user context is restored after internal REST dispatch');
wp_set_current_user(0);
$page = get_page_by_title('Fixture page', OBJECT, 'page');
[$status, $result] = mcp($tokens['access_token'], 'tools/call', ['name' => 'mcp-adapter-execute-ability', 'arguments' => ['ability_name' => 'etchwp-mcp/inspect-page', 'parameters' => ['id' => $page->ID]]], $session);
check($status === 200 && (!empty($result['result']['isError']) || isset($result['error']) || ($result['result']['structuredContent']['success'] ?? true) === false), 'OAuth author cannot inspect another user’s page');
$draft = get_page_by_title('Hidden draft', OBJECT, 'page');
[$status, $result] = mcp($tokens['access_token'], 'tools/call', ['name' => 'mcp-adapter-execute-ability', 'arguments' => ['ability_name' => 'etchwp-mcp/inspect-page', 'parameters' => ['id' => $draft->ID]]], $session);
check($status === 200 && (!empty($result['result']['isError']) || isset($result['error']) || ($result['result']['structuredContent']['success'] ?? true) === false), 'OAuth preserves per-object draft permissions');
foreach (['/wp/v2/users/me', '/etch-api/styles', '/wp-abilities/v1/abilities/etchwp-mcp/get-site-info/run', '/etchwp-mcp/v1/mcp'] as $route) {
    [$status] = http('https://localhost/?rest_route=' . rawurlencode($route), null, ['Authorization: Bearer ' . $tokens['access_token']]);
    check($status >= 400, 'Etch OAuth cannot authenticate unrelated endpoint ' . $route);
}
$apUser = get_user_by('login', 'fixture-author');
$ap = WP_Application_Passwords::create_new_application_password($apUser->ID, ['name' => 'OAuth regression']);
[$status, $apResult] = http(
    OAuth::resource(),
    ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => $init],
    ['Authorization: Basic ' . base64_encode('fixture-author:' . $ap[0]), 'Accept: application/json, text/event-stream'],
    '',
    true
);
check($status === 200 && isset($apResult['result']), 'Preserve Application Passwords on pretty HTTPS endpoint');
[$status] = http(
    OAuth::resource(),
    ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => $init],
    ['Authorization: Basic ' . base64_encode('fixture-author:wrong-password')],
    '',
    true
);
check($status === 401, 'Invalid Application Password rejected');
require '/tmp/native-mcp.php';
WP_Application_Passwords::delete_application_password($apUser->ID, $ap[1]['uuid']);
[$status] = mcp('bad', 'initialize', $init);
check($status === 401, 'Invalid access token rejected');
// Mutate only disposable fixture records to exercise expiry and audience validation.
$binding = OAuthStore::get($tokens['access_token'], 'access');
$grant = OAuthStore::get($binding['family'], 'grant');
$wrong = $grant;
$wrong['resource'] = 'https://other.example/mcp';
OAuthStore::put('wrong-family', 'grant', $wrong, time() + 600);
OAuthStore::put(str_repeat('a', 43), 'access', ['family' => 'wrong-family', 'client_id' => $client['client_id']], time() + 600);
[$status] = mcp(str_repeat('a', 43), 'initialize', $init);
check($status === 401, 'Incorrect token audience rejected');
$wrong['resource'] = OAuth::resource();
$wrong['issuer'] = 'https://other.example';
OAuthStore::put('wrong-issuer', 'grant', $wrong, time() + 600);
OAuthStore::put(str_repeat('c', 43), 'access', ['family' => 'wrong-issuer', 'client_id' => $client['client_id']], time() + 600);
[$status] = mcp(str_repeat('c', 43), 'initialize', $init);
check($status === 401, 'Incorrect issuer rejected');

OAuthStore::put(str_repeat('b', 43), 'access', $binding, time() - 1);
[$status] = mcp(str_repeat('b', 43), 'initialize', $init);
check($status === 401, 'Expired access token rejected');
OAuthStore::put('expired-code', 'code', [], time() - 1);
[$status] = exchange($client, 'expired-code');
check($status === 400, 'Expired authorization code rejected');
OAuthStore::put('expired-refresh', 'refresh', $binding, time() - 1);
[$status] = http(OAuth::endpoint('token'), ['client_id' => $client['client_id'], 'grant_type' => 'refresh_token', 'resource' => OAuth::resource(), 'refresh_token' => 'expired-refresh']);
check($status === 400, 'Expired refresh token rejected');
[$status] = http(OAuth::endpoint('token'), ['client_id' => $client['client_id'], 'grant_type' => 'refresh_token', 'resource' => 'https://wrong.example', 'refresh_token' => $tokens['refresh_token']]);
check($status === 400, 'Refresh request with incorrect resource rejected');

$refreshRequest = ['client_id' => $client['client_id'], 'grant_type' => 'refresh_token', 'resource' => OAuth::resource(), 'refresh_token' => $tokens['refresh_token']];
[$status, $rotated] = http(OAuth::endpoint('token'), $refreshRequest);
check($status === 200 && $rotated['refresh_token'] !== $tokens['refresh_token'], 'Refresh tokens rotate');
[$status] = mcp($rotated['access_token'], 'tools/list', [], $session);
check($status === 200, 'Rotated token retains connection session');
[$status] = http(OAuth::endpoint('token'), $refreshRequest);
check($status === 400, 'Refresh replay rejected');
[$status] = mcp($rotated['access_token'], 'initialize', $init);
check($status === 401, 'Refresh reuse revokes entire token family');
// A second user and another grant of the same user cannot borrow a connection session.
$code = consent($client, $author);
[, $first] = exchange($client, $code);
[, , $headers] = mcp($first['access_token'], 'initialize', $init);
$session = $headers['mcp-session-id'];
$code = consent($client, $author);
[, $second] = exchange($client, $code);
[$status] = mcp($second['access_token'], 'tools/list', [], $session);
check($status === 401, 'Same-user independent OAuth connections have isolated sessions');
$admin = login('fixture-admin');
$code = consent($client, $admin);
[, $other] = exchange($client, $code);
[$status] = mcp($other['access_token'], 'tools/list', [], $session);
check($status === 401, 'Cross-user OAuth session reuse rejected');
[$status] = http(OAuth::endpoint('revoke'), ['client_id' => $client['client_id'], 'token' => $first['access_token']]);
check($status === 200, 'Revoke access token connection');
[$status] = mcp($first['access_token'], 'initialize', $init);
check($status === 401, 'Revoked token rejected');
[$status] = http(OAuth::endpoint('token'), ['client_id' => $client['client_id'], 'grant_type' => 'refresh_token', 'resource' => OAuth::resource(), 'refresh_token' => $first['refresh_token']]);
check($status === 400, 'Revocation also invalidates refresh token');
require '/tmp/oauth-admin.php';
wp_set_password(wp_generate_password(), get_user_by('login', 'fixture-admin')->ID);
[$status] = mcp($other['access_token'], 'initialize', $init);
check($status === 401, 'Password change invalidates OAuth connection');

$user = get_user_by('login', 'fixture-author');
$user->set_role('subscriber');
[$status, , $limitedHeaders] = mcp($second['access_token'], 'initialize', $init);
check($status === 200, 'OAuth does not impose Etch capabilities on the native service');
[$status, $denied] = mcp($second['access_token'], 'tools/call', ['name' => 'mcp-adapter-execute-ability', 'arguments' => ['ability_name' => 'etchwp-mcp/get-site-info', 'parameters' => (object) []]], $limitedHeaders['mcp-session-id']);
check($status === 200 && (!empty($denied['result']['isError']) || isset($denied['error']) || ($denied['result']['structuredContent']['success'] ?? true) === false), 'Etch ability permission remains required after capability removal');
$user->set_role('author');
update_user_meta($user->ID, 'etchwp_mcp_oauth_epoch', OAuthStore::secret());
[$status] = mcp($second['access_token'], 'initialize', $init);
check($status === 401, 'Profile revocation epoch invalidates connections');
foreach (['client_secret_post', 'client_secret_basic'] as $method) {
    [$status, $confidential] = http(OAuth::endpoint('register'), ['redirect_uris' => ['https://client.example/callback?keep=1'], 'token_endpoint_auth_method' => $method], [], '', true);
    check($status === 201 && isset($confidential['client_secret']), 'DCR confidential client: ' . $method);
    $p = ['grant_type' => 'authorization_code', 'resource' => OAuth::resource(), 'code' => 'invalid'];
    $headers = [];
    if ($method === 'client_secret_basic') {
        $headers[] = 'Authorization: Basic ' . base64_encode($confidential['client_id'] . ':' . $confidential['client_secret']);
    } else {
        $p += ['client_id' => $confidential['client_id'], 'client_secret' => $confidential['client_secret']];
    }
    [$status, $result] = http(OAuth::endpoint('token'), $p, $headers);
    check($status === 400 && $result['error'] === 'invalid_grant', 'Authenticate OAuth client independently of WordPress Basic: ' . $method);
}
$concurrentCode = consent($client, $author);
$multi = curl_multi_init();
$handles = [];
for ($i = 0; $i < 2; $i++) {
    $handle = curl_init(OAuth::endpoint('token'));
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false, CURLOPT_TIMEOUT => 15, CURLOPT_POSTFIELDS => http_build_query([
            'client_id' => $client['client_id'], 'grant_type' => 'authorization_code', 'code' => $concurrentCode,
            'resource' => OAuth::resource(), 'redirect_uri' => 'https://client.example/callback?keep=1', 'code_verifier' => $verifier])]);
    curl_multi_add_handle($multi, $handle);
    $handles[] = $handle;
}
do {
    $result = curl_multi_exec($multi, $running);
    if ($running) {
        curl_multi_select($multi, 1);
    }
} while ($running && $result === CURLM_OK);
$statuses = [];
foreach ($handles as $handle) {
    $statuses[] = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_multi_remove_handle($multi, $handle);
    curl_close($handle);
}
curl_multi_close($multi);
sort($statuses);
check($statuses === [200, 400], 'Concurrent authorization-code exchanges have exactly one winner');
check(OAuthStore::budget('fixture-limit', 1, 60) && !OAuthStore::budget('fixture-limit', 1, 60), 'Atomic request budget enforces limit');
foreach ([$author, $subscriber, $admin] as $cookie) {
    unlink($cookie);
}
echo "Completed OAuth phase\n";
