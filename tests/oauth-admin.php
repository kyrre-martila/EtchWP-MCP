<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

use EtchWpMcp\OAuth;
use EtchWpMcp\OAuthStore;

function clientNonce(string $html, string $operation, string $id = ''): string
{
    preg_match_all('/<form\b[^>]*>(.*?)<\/form>/s', $html, $forms);
    foreach ($forms[1] as $form) {
        if (str_contains($form, 'name="operation" value="' . $operation . '"') && str_contains($form, 'name="client" value="' . $id . '"')) {
            preg_match('/name="_wpnonce" value="([^"]+)"/', $form, $nonce);
            return $nonce[1] ?? '';
        }
    }
    throw new RuntimeException('Client management form missing');
}

$manageUrl = admin_url('tools.php?page=etchwp-mcp-clients');
[$status] = http($manageUrl, null, [], $author);
check($status === 403, 'Client management requires native WordPress administrator permission');
[$status, $managedClient] = http(OAuth::endpoint('register'), ['client_name' => 'Managed client', 'redirect_uris' => ['https://client.example/callback?keep=1'],
    'grant_types' => ['authorization_code', 'refresh_token'], 'token_endpoint_auth_method' => 'none'], [], '', true);
check($status === 201, 'Register client for lifecycle management');
global $wpdb;
$row = $wpdb->get_row($wpdb->prepare('SELECT expires, updated FROM ' . OAuthStore::table() . ' WHERE id = %s', hash('sha256', $managedClient['client_id'])), ARRAY_A);
check((int) $row['updated'] === 0 && (int) $row['expires'] <= time() + 7 * DAY_IN_SECONDS, 'Unapproved registration has bounded lifetime');
$managedCode = consent($managedClient, $admin);
[, $managedTokens] = exchange($managedClient, $managedCode);
$row = $wpdb->get_row($wpdb->prepare('SELECT expires, updated FROM ' . OAuthStore::table() . ' WHERE id = %s', hash('sha256', $managedClient['client_id'])), ARRAY_A);
check((int) $row['updated'] > 0 && (int) $row['expires'] === PHP_INT_MAX, 'Approved client remains valid for its connection lifetime');
[$status, $unused] = http(OAuth::endpoint('register'), ['client_name' => 'Unapproved fixture', 'redirect_uris' => ['https://unused.example/callback'], 'token_endpoint_auth_method' => 'none'], [], '', true);
check($status === 201, 'Create an unused registration');
[$status, , , $managementHtml] = http($manageUrl, null, [], $admin);
check($status === 200 && str_contains($managementHtml, 'Managed client') && str_contains($managementHtml, 'Unapproved fixture'), 'Administrator can inspect client registrations');
$cleanupNonce = clientNonce($managementHtml, 'cleanup-unused');
$post = ['action' => 'etchwp_mcp_clients', 'operation' => 'cleanup-unused', 'client' => '', '_wpnonce' => $cleanupNonce];
[$status] = http(admin_url('admin-post.php'), array_replace($post, ['_wpnonce' => 'invalid']), [], $admin);
check($status === 403, 'Client cleanup rejects CSRF');
[$status] = http(admin_url('admin-post.php'), $post, [], $author);
check($status === 403, 'Client cleanup rejects unauthorized users');
[$status] = http(admin_url('admin-post.php') . '?' . http_build_query($post), null, [], $admin);
check($status === 405, 'Client cleanup does not accept GET');
[$status] = http(admin_url('admin-post.php'), $post, [], $admin);
check($status === 302 && OAuthStore::get($unused['client_id'], 'client') === null && OAuthStore::get($managedClient['client_id'], 'client') !== null, 'Cleanup removes unapproved clients and preserves approved clients');
$id = hash('sha256', $managedClient['client_id']);
$nonce = clientNonce($managementHtml, 'remove', $id);
[$status] = http(admin_url('admin-post.php'), ['action' => 'etchwp_mcp_clients', 'operation' => 'remove', 'client' => $id, '_wpnonce' => $nonce], [], $admin);
check($status === 302, 'Administrator can remove an approved client');
[$status] = mcp($managedTokens['access_token'], 'initialize', $init);
check($status === 401, 'Deleting client immediately invalidates issued access tokens');
[$status] = http(OAuth::endpoint('token'), ['client_id' => $managedClient['client_id'], 'grant_type' => 'refresh_token', 'resource' => OAuth::resource(), 'refresh_token' => $managedTokens['refresh_token']]);
check($status === 401, 'Deleting client prevents refresh');

// Use a separate user so account-wide revocation does not invalidate unrelated test contexts.
$profileUser = wp_insert_user(['user_login' => 'fixture-profile', 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
$profileCookie = login('fixture-profile');
$profileCode = consent($client, $profileCookie);
[, $profileTokens] = exchange($client, $profileCode);
[$status, , , $profileHtml] = http(admin_url('profile.php'), null, [], $profileCookie);
preg_match('/<form id="etchwp-mcp-revoke-form"[^>]*>(.*?)<\/form>/s', $profileHtml, $form);
preg_match('/name="_wpnonce" value="([^"]+)"/', $form[1] ?? '', $nonce);
check($status === 200 && isset($nonce[1]) && str_contains($profileHtml, 'form="etchwp-mcp-revoke-form"'), 'Profile uses a separate POST revocation form without nesting profile forms');
$post = ['action' => 'etchwp_mcp_revoke', '_wpnonce' => $nonce[1]];
[$status] = http(admin_url('admin-post.php') . '?' . http_build_query($post), null, [], $profileCookie);
check($status === 405, 'Profile revocation rejects GET even with a valid nonce');
[$status] = http(admin_url('admin-post.php'), array_replace($post, ['_wpnonce' => 'bad']), [], $profileCookie);
check($status === 403, 'Profile revocation rejects missing or invalid CSRF nonce');
[$status] = mcp($profileTokens['access_token'], 'initialize', $init);
check($status === 200, 'Rejected revocation attempts leave the connection valid');
[$status] = http(admin_url('admin-post.php'), $post, [], $profileCookie);
check($status === 302, 'Profile revocation accepts a nonce-protected POST');
[$status] = mcp($profileTokens['access_token'], 'initialize', $init);
check($status === 401, 'Profile POST invalidates user OAuth connections');
[$status] = mcp($second['access_token'], 'initialize', $init);
check($status === 200, 'Profile revocation does not revoke another user connections');
unlink($profileCookie);

// Exercise per-peer budgets without accepting spoofable forwarded-IP headers.
$savedAddress = $_SERVER['REMOTE_ADDR'] ?? null;
$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
$accepted = true;
for ($attempt = 0; $attempt < 30; $attempt++) {
    $accepted = OAuth::registrationBudget(true) && $accepted;
}
check($accepted, 'Per-peer creation budget accepts requests below its limit');
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.10';
check(!OAuth::registrationBudget(true), 'Spoofed forwarding header cannot reset per-peer creation budget');
for ($attempt = 0; $attempt < 100; $attempt++) {
    OAuth::registrationBudget(true);
}
$_SERVER['REMOTE_ADDR'] = '192.0.2.2';
check(OAuth::registrationBudget(true), 'One peer cannot exhaust another peer registration budget');
// Drive the actual HTTP endpoint into its creation limit; then clear only this test's bucket.
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
for ($attempt = 0; $attempt < 31; $attempt++) {
    OAuth::registrationBudget(true);
}
[$status, $limited, $limitHeaders] = http(OAuth::endpoint('register'), ['redirect_uris' => ['https://limited.example/callback'], 'token_endpoint_auth_method' => 'none'], [], '', true);
check($status === 429 && (int) ($limitHeaders['retry-after'] ?? 0) > 0 && (int) ($limitHeaders['retry-after'] ?? 0) <= 3600 && !isset($limited['client_id']), 'HTTP DCR rate limit returns Retry-After and creates no client');
$peer = hash_hmac('sha256', '127.0.0.1', wp_salt('auth'));
OAuthStore::remove('budget:register-created-peer:' . $peer . ':' . intdiv(time(), 3600));

if ($savedAddress === null) {
    unset($_SERVER['REMOTE_ADDR']);
} else {
    $_SERVER['REMOTE_ADDR'] = $savedAddress;
}
unset($_SERVER['HTTP_X_FORWARDED_FOR']);
OAuthStore::put('expired-unapproved', 'client', [], time() - 1);
OAuthStore::cleanup();
check($wpdb->get_var($wpdb->prepare('SELECT id FROM ' . OAuthStore::table() . ' WHERE id = %s', hash('sha256', 'expired-unapproved'))) === null, 'Expired unused registrations are cleaned up during ordinary requests');
