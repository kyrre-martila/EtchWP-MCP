<?php

declare(strict_types=1);

namespace EtchWpMcp;

use WP_REST_Request;
use WP_REST_Response;

/** Replaceable authorization server; no global WordPress Bearer authentication hook. */
final class OAuth
{
    public const SCOPE = 'mcp';
    public const ROUTE = '/mcp/mcp-adapter-default-server';
    public const NS = 'etchwp-mcp-oauth/v1';

    public static function boot(): void
    {
        add_filter('application_password_is_api_request', [self::class, 'applicationPasswordRequest']);
        add_action('init', [OAuthStore::class, 'install']);
        add_action('rest_api_init', [self::class, 'routes']);
        add_action('parse_request', [self::class, 'discovery']);
        add_action('admin_post_etchwp_mcp_authorize', [self::class, 'authorize']);
        add_action('admin_post_nopriv_etchwp_mcp_authorize', [self::class, 'authorize']);
        OAuthAdmin::boot();
    }

    /** OAuth client Basic credentials are not WordPress Application Passwords. */
    public static function applicationPasswordRequest(bool $isApi): bool
    {
        $path = wp_parse_url(wp_unslash($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Parsed path is used only for exact endpoint matching, never output or persistence.
        $route = isset($_GET['rest_route']) && is_string($_GET['rest_route']) ? wp_unslash($_GET['rest_route']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only protocol routing; exact comparison against fixed endpoint names.
        foreach (['token', 'revoke'] as $name) {
            if (
                $route === '/' . self::NS . '/' . $name ||
                (!wp_parse_url(self::endpoint($name), PHP_URL_QUERY) &&
                $path === wp_parse_url(self::endpoint($name), PHP_URL_PATH))
            ) {
                return false;
            }
        }
        return $isApi;
    }

    public static function issuer(): string
    {
        return untrailingslashit(home_url());
    }

    public static function resource(): string
    {
        return rest_url(ltrim((string) get_option('etchwp_mcp_service_route', self::ROUTE), '/'));
    }

    public static function endpoint(string $name): string
    {
        return rest_url(self::NS . '/' . $name);
    }

    public static function metadataUrl(): string
    {
        // Explicit challenge URL also works when a host blocks .well-known paths.
        return self::endpoint('resource');
    }

    public static function enabled(): bool
    {
        return is_ssl() && wp_parse_url(self::issuer(), PHP_URL_SCHEME) === 'https' &&
            wp_parse_url(self::resource(), PHP_URL_SCHEME) === 'https' &&
            wp_parse_url(admin_url(), PHP_URL_SCHEME) === 'https' && !Dependencies::mcpIssues() &&
            (bool) apply_filters('mcp_adapter_create_default_server', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Upstream MCP Adapter filter name is an external contract.
    }

    public static function response(array $data, int $status = 200): WP_REST_Response
    {
        return new WP_REST_Response($data, $status, [
            'Cache-Control' => 'no-store, private', 'Pragma' => 'no-cache',
            'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public static function error(string $code, int $status = 400): WP_REST_Response
    {
        return self::response(['error' => $code], $status);
    }

    public static function metadata(bool $resource): array
    {
        if ($resource) {
            return ['resource' => self::resource(), 'authorization_servers' => [self::issuer()],
                'scopes_supported' => [self::SCOPE], 'bearer_methods_supported' => ['header']];
        }
        return [
            'issuer' => self::issuer(),
            'authorization_endpoint' => admin_url('admin-post.php?action=etchwp_mcp_authorize'),
            'token_endpoint' => self::endpoint('token'),
            'registration_endpoint' => self::endpoint('register'),
            'revocation_endpoint' => self::endpoint('revoke'),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'revocation_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'scopes_supported' => [self::SCOPE],
            'authorization_response_iss_parameter_supported' => true,
        ];
    }

    public static function routes(): void
    {
        foreach (['resource', 'metadata', 'register', 'token', 'revoke'] as $name) {
            register_rest_route(self::NS, '/' . $name, [
                'methods' => in_array($name, ['resource', 'metadata'], true) ? 'GET' : 'POST',
                'permission_callback' => '__return_true',
                'callback' => static function (WP_REST_Request $request) use ($name): WP_REST_Response {
                    if (!self::enabled()) {
                        return self::error('temporarily_unavailable', 503);
                    }
                    OAuthStore::cleanup();
                    if (strlen($request->get_body()) > 16384) {
                        return self::error('invalid_request', 413);
                    }
                    if (in_array($name, ['resource', 'metadata'], true)) {
                        return self::response(self::metadata($name === 'resource'));
                    }
                    return self::$name($request);
                },
            ]);
        }
    }

    public static function discovery(): void
    {
        $path = wp_parse_url(wp_unslash($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Parsed path is used only for exact endpoint matching, never output or persistence.
        $base = wp_parse_url(self::issuer(), PHP_URL_PATH) ?: '';
        $resourcePath = wp_parse_url(self::resource(), PHP_URL_PATH);
        $paths = [
            '/.well-known/oauth-authorization-server' . $base => false,
            $base . '/.well-known/oauth-authorization-server' => false,
            '/.well-known/oauth-protected-resource' . $resourcePath => true,
            $base . '/.well-known/oauth-protected-resource' => true,
        ];
        if (!array_key_exists($path, $paths)) {
            return;
        }
        nocache_headers();
        header('Referrer-Policy: no-referrer');
        if ((wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) !== 'GET') { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact HTTP method comparison; no output or persistence.
            header('Allow: GET');
            wp_send_json(['error' => 'invalid_request'], 405);
        }
        if (!self::enabled()) {
            wp_send_json(['error' => 'temporarily_unavailable'], 503);
        }
        wp_send_json(self::metadata($paths[$path]));
    }

    private static function string(array $params, string $key, string $default = ''): string
    {
        return isset($params[$key]) && is_string($params[$key]) ? $params[$key] : $default;
    }

    public static function validRedirect(string $uri): bool
    {
        $parts = wp_parse_url($uri);
        return strlen($uri) <= 2048 && !preg_match('/%(?![0-9a-f]{2})/i', $uri) && !preg_match('/[\x00-\x20\x7f\\\\]/', $uri) &&
            filter_var($uri, FILTER_VALIDATE_URL) !== false && is_array($parts) &&
            ($parts['scheme'] ?? '') === 'https' && !empty($parts['host']) &&
            !isset($parts['fragment']) &&
            !isset($parts['user']) && !isset($parts['pass']);
    }

    public static function register(WP_REST_Request $request): WP_REST_Response
    {
        if (!self::registrationBudget(false)) {
            return self::limited();
        }
        $p = $request->get_json_params();
        if (!is_array($p)) {
            return self::error('invalid_client_metadata');
        }
        $uris = $p['redirect_uris'] ?? [];
        $grants = $p['grant_types'] ?? ['authorization_code'];
        $method = self::string($p, 'token_endpoint_auth_method', 'client_secret_basic');
        if (
            !is_array($uris) || !array_is_list($uris) || !$uris || count($uris) > 5 ||
            !in_array($method, ['none', 'client_secret_post', 'client_secret_basic'], true) ||
            (!is_array($grants) || !array_is_list($grants) ||
            !in_array('authorization_code', $grants, true) ||
            count(array_filter($grants, 'is_string')) !== count($grants) ||
            count(array_unique($grants, SORT_REGULAR)) !== count($grants) ||
            array_diff($grants, ['authorization_code', 'refresh_token'])) ||
            (isset($p['response_types']) && $p['response_types'] !== ['code']) ||
            (isset($p['scope']) && $p['scope'] !== self::SCOPE) ||
            (isset($p['client_name']) && !is_string($p['client_name'])) ||
            (isset($p['token_endpoint_auth_method']) && !is_string($p['token_endpoint_auth_method']))
        ) {
            return self::error('invalid_client_metadata');
        }
        foreach ($uris as $uri) {
            if (!is_string($uri) || !self::validRedirect($uri)) {
                return self::error('invalid_redirect_uri');
            }
        }
        if (!self::registrationBudget(true)) {
            return self::limited(3600 - time() % 3600);
        }
        $id = OAuthStore::secret();
        $secret = OAuthStore::secret();
        $client = ['redirect_uris' => $uris, 'token_endpoint_auth_method' => $method,
            'client_name' => substr(self::string($p, 'client_name', 'MCP client'), 0, 100),
            'grant_types' => $grants,
            'response_types' => ['code'], 'scope' => self::SCOPE];
        // Unapproved registrations expire; approved clients persist for the connection's lifetime.
        if (!OAuthStore::put($id, 'client', $client + ['secret_hash' => hash('sha256', $secret)], time() + 7 * DAY_IN_SECONDS)) {
            return self::error('server_error', 503);
        }
        $result = $client + ['client_id' => $id, 'client_id_issued_at' => time()];
        if ($method !== 'none') {
            $result += ['client_secret' => $secret, 'client_secret_expires_at' => 0];
        }
        return self::response($result, 201);
    }

    public static function registrationBudget(bool $creation): bool
    {
        // REMOTE_ADDR is the actual peer. Proxies may share a budget; never trust arbitrary forwarding headers.
        $peer = hash_hmac('sha256', (string) wp_unslash($_SERVER['REMOTE_ADDR'] ?? 'unknown'), wp_salt('auth')); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Server peer address is used only as HMAC input, not as SQL or output.
        if (!$creation) {
            return OAuthStore::budget('register-requests', 600, 60) &&
                OAuthStore::budget('register-peer:' . $peer, 60, 60);
        }
        return OAuthStore::budget('register-created-peer:' . $peer, 30, 3600) &&
            OAuthStore::budget('register-created', 100, 3600);
    }

    private static function limited(int $seconds = 60): WP_REST_Response
    {
        $response = self::error('temporarily_unavailable', 429);
        $response->header('Retry-After', (string) $seconds);
        return $response;
    }

    private static function client(WP_REST_Request $request): ?array
    {
        $p = $request->get_body_params();
        $id = self::string($p, 'client_id');
        $secret = self::string($p, 'client_secret');
        $auth = $request->get_header('authorization') ?? '';
        $method = $secret === '' ? 'none' : 'client_secret_post';
        if ($auth !== '') {
            if ($id !== '' || $secret !== '' || !preg_match('/^Basic ([A-Za-z0-9+\/=]+)$/iD', $auth, $m)) {
                return null;
            }
            $decoded = base64_decode($m[1], true);
            if ($decoded === false || !str_contains($decoded, ':')) {
                return null;
            }
            [$id, $secret] = array_map('urldecode', explode(':', $decoded, 2));
            $method = 'client_secret_basic';
        }
        $client = OAuthStore::get($id, 'client');
        if (
            !$client || $client['scope'] !== self::SCOPE || $client['token_endpoint_auth_method'] !== $method ||
            ($method !== 'none' && !hash_equals($client['secret_hash'], hash('sha256', $secret)))
        ) {
            return null;
        }
        return $client + ['id' => $id];
    }

    /** Validate before displaying consent; never redirect an error to an unvalidated URI. */
    public static function authorization(array $p): ?array
    {
        foreach (['client_id', 'redirect_uri', 'response_type', 'resource', 'scope', 'state', 'code_challenge_method', 'code_challenge'] as $key) {
            if (isset($p[$key]) && !is_string($p[$key])) {
                return null;
            }
        }
        $id = self::string($p, 'client_id');
        $client = OAuthStore::get($id, 'client');
        $redirect = self::string($p, 'redirect_uri');
        $challenge = self::string($p, 'code_challenge');
        $state = self::string($p, 'state');
        if (
            !$client || $client['scope'] !== self::SCOPE || !self::validRedirect($redirect) ||
            !in_array($redirect, $client['redirect_uris'], true) ||
            self::string($p, 'response_type') !== 'code' ||
            self::string($p, 'resource') !== self::resource() ||
            self::string($p, 'scope', self::SCOPE) !== self::SCOPE ||
            self::string($p, 'code_challenge_method') !== 'S256' ||
            !preg_match('/^[A-Za-z0-9_-]{43}$/D', $challenge) || strlen($state) > 2048
        ) {
            return null;
        }
        return ['client_id' => $id, 'redirect_uri' => $redirect, 'challenge' => $challenge,
            'resource' => self::resource(), 'scope' => self::SCOPE, 'state' => $state,
            'name' => $client['client_name']];
    }

    /** Only call with authorization data validated against the stored client. */
    private static function consentPolicy(array $data, string $styleNonce = ''): void
    {
        $parts = wp_parse_url($data['redirect_uri']);
        $origin = $parts['scheme'] . '://' . $parts['host'] .
            (isset($parts['port']) ? ':' . $parts['port'] : '');
        $style = $styleNonce === '' ? '' : " style-src 'nonce-$styleNonce';";
        header("Content-Security-Policy: default-src 'none';$style form-action 'self' $origin; frame-ancestors 'none'; base-uri 'none'");
    }

    /** Fixed reason codes only: never include request data or credentials in diagnostics. */
    private static function consentFailure(string $reason, int $status = 403): never
    {
        header('X-EtchWP-OAuth-Reason: ' . $reason);
        wp_die(esc_html('OAuth consent failed (' . $reason . '). Start a new authorization request.'), '', ['response' => (int) $status]);
        exit;
    }

    public static function authorize(): void
    {
        nocache_headers();
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'none'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
        header('X-Frame-Options: DENY');
        if (!self::enabled()) {
            wp_die('OAuth requires supported dependencies and canonical HTTPS URLs.', '', ['response' => 503]);
        }
        if ((wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST') { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact HTTP method comparison; no output or persistence.
            $p = wp_unslash($_POST);
            $pending = self::string($p, 'pending');
            $data = OAuthStore::get($pending, 'consent');
            if (!$data) {
                self::consentFailure('consent_unavailable');
            }
            if (!is_user_logged_in() || $data['user'] !== get_current_user_id()) {
                self::consentFailure('user_mismatch');
            }
            if (!wp_verify_nonce(self::string($p, '_wpnonce'), 'etchwp-consent:' . $pending)) {
                self::consentFailure('nonce_invalid');
            }
            if ($data['scope'] !== self::SCOPE || $data['resource'] !== self::resource() || !self::userValid($data)) {
                self::consentFailure('binding_invalid');
            }
            // Recheck the exact stored callback against the current registration before CSP or redirect.
            $client = OAuthStore::get($data['client_id'], 'client');
            if (
                !$client || $client['scope'] !== self::SCOPE || !self::validRedirect($data['redirect_uri']) ||
                !in_array($data['redirect_uri'], $client['redirect_uris'], true)
            ) {
                self::consentFailure('callback_invalid');
            }
            if (!OAuthStore::consume($pending, 'consent')) {
                self::consentFailure('consent_claim_failed');
            }
            self::consentPolicy($data);
            $query = ['state' => $data['state'], 'iss' => self::issuer()];
            if (self::string($p, 'decision') === 'allow') {
                if (!OAuthStore::approveClient($data['client_id'])) {
                    self::consentFailure('client_unavailable', 400);
                }
                $code = OAuthStore::secret();
                if (!OAuthStore::put($code, 'code', $data, time() + 120)) {
                    self::consentFailure('code_storage_failed', 503);
                }
                $query['code'] = $code;
            } else {
                $query['error'] = 'access_denied';
            }
            // External redirect is permitted only after exact registered URI validation.
            // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Exact registered HTTPS callback revalidated above; external OAuth clients require cross-origin redirect.
            wp_redirect($data['redirect_uri'] . (str_contains($data['redirect_uri'], '?') ? '&' : '?') .
                http_build_query($query, '', '&', PHP_QUERY_RFC3986), 303, 'Etch WP MCP');
            exit;
        }
        if ((wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) !== 'GET') { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact HTTP method comparison; no output or persistence.
            wp_die('Method not allowed.', '', ['response' => 405]);
        }
        $data = self::authorization(wp_unslash($_GET));
        if (!$data) {
            self::consentFailure('authorization_invalid', 400);
        }
        if (!is_user_logged_in()) {
            auth_redirect();
            exit;
        }
        if (!OAuthStore::budget('consent:' . get_current_user_id(), 60, 3600)) {
            self::consentFailure('consent_rate_limited', 429);
        }
        $pending = OAuthStore::secret();
        if (
            !OAuthStore::put($pending, 'consent', $data + ['user' => get_current_user_id(),
            'password' => hash('sha256', wp_get_current_user()->user_pass),
            'epoch' => (string) get_user_meta(get_current_user_id(), 'etchwp_mcp_oauth_epoch', true)], time() + 600)
        ) {
            self::consentFailure('consent_storage_failed', 503);
        }
        $styleNonce = OAuthStore::secret();
        self::consentPolicy($data, $styleNonce);
        require __DIR__ . '/views/consent.php';
        exit;
    }

    private static function userValid(array $grant): bool
    {
        $user = get_user_by('id', $grant['user']);
        return $user &&
            hash_equals($grant['password'], hash('sha256', $user->user_pass)) &&
            ($grant['epoch'] ?? '') === (string) get_user_meta($user->ID, 'etchwp_mcp_oauth_epoch', true);
    }

    public static function token(WP_REST_Request $request): WP_REST_Response
    {
        if (!OAuthStore::budget('token', 300, 60)) {
            return self::error('temporarily_unavailable', 429);
        }
        $p = $request->get_body_params();
        $client = self::client($request);
        if (!$client) {
            $error = self::error('invalid_client', 401);
            $error->header('WWW-Authenticate', 'Basic realm="Etch OAuth"');
            return $error;
        }
        $type = self::string($p, 'grant_type');
        if (!in_array($type, $client['grant_types'], true)) {
            return self::error('unsupported_grant_type');
        }
        if (self::string($p, 'resource') !== self::resource()) {
            return self::error('invalid_target');
        }
        if ($type === 'authorization_code') {
            $code = self::string($p, 'code');
            $data = OAuthStore::get($code, 'code');
            $verifier = self::string($p, 'code_verifier');
            if (
                !$data || $data['scope'] !== self::SCOPE || $data['client_id'] !== $client['id'] || $data['resource'] !== self::resource() ||
                $data['redirect_uri'] !== self::string($p, 'redirect_uri') ||
                !preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $verifier) ||
                !hash_equals($data['challenge'], rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')) ||
                !OAuthStore::consume($code, 'code')
            ) {
                return self::error('invalid_grant');
            }
            $user = get_user_by('id', $data['user']);
            if (!$user || !self::userValid($data)) {
                return self::error('invalid_grant');
            }
            $family = OAuthStore::secret();
            $grant = ['user' => $user->ID, 'client_id' => $client['id'], 'resource' => self::resource(),
                'issuer' => self::issuer(), 'scope' => self::SCOPE, 'expires' => time() + 30 * DAY_IN_SECONDS,
                'password' => hash('sha256', $user->user_pass),
                'epoch' => (string) get_user_meta($user->ID, 'etchwp_mcp_oauth_epoch', true)];
            if (!OAuthStore::put($family, 'grant', $grant, $grant['expires'])) {
                return self::error('server_error', 503);
            }
        } elseif ($type === 'refresh_token') {
            $refresh = self::string($p, 'refresh_token');
            $data = OAuthStore::get($refresh, 'refresh', true);
            if (!$data || $data['client_id'] !== $client['id']) {
                return self::error('invalid_grant');
            }
            $family = $data['family'];
            $grant = OAuthStore::get($family, 'grant');
            if (
                !$grant || $grant['scope'] !== self::SCOPE || !self::userValid($grant) || $grant['resource'] !== self::resource() ||
                $grant['issuer'] !== self::issuer() ||
                (isset($p['scope']) && $p['scope'] !== self::SCOPE)
            ) {
                return self::error('invalid_grant');
            }
            if (!OAuthStore::consume($refresh, 'refresh')) {
                OAuthStore::remove($family); // Reuse compromises the entire connection, including access tokens.
                return self::error('invalid_grant');
            }
        } else {
            return self::error('unsupported_grant_type');
        }
        $access = OAuthStore::secret();
        $refresh = OAuthStore::secret();
        $binding = ['family' => $family, 'client_id' => $client['id']];
        if (
            !OAuthStore::put($access, 'access', $binding, min(time() + 900, $grant['expires'])) ||
            (in_array('refresh_token', $client['grant_types'], true) &&
            !OAuthStore::put($refresh, 'refresh', $binding, $grant['expires']))
        ) {
            OAuthStore::remove($family);
            return self::error('server_error', 503);
        }
        $result = ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => min(900, $grant['expires'] - time()),
            'scope' => self::SCOPE, 'resource' => self::resource()];
        if (in_array('refresh_token', $client['grant_types'], true)) {
            $result['refresh_token'] = $refresh;
        }
        if (!OAuthStore::approveClient($client['id'])) {
            OAuthStore::remove($family);
            return self::error('invalid_client', 401);
        }
        return self::response($result);
    }

    public static function bearer(string $token): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $token)) {
            return null;
        }
        $data = OAuthStore::get($token, 'access');
        $grant = $data ? OAuthStore::get($data['family'], 'grant') : null;
        if (
            !$grant || $grant['issuer'] !== self::issuer() || $grant['resource'] !== self::resource() ||
            $grant['scope'] !== self::SCOPE || !OAuthStore::get($grant['client_id'], 'client') || $grant['client_id'] !== $data['client_id'] || !self::userValid($grant)
        ) {
            return null;
        }
        return $grant + ['family' => $data['family']];
    }

    public static function revoke(WP_REST_Request $request): WP_REST_Response
    {
        if (!OAuthStore::budget('revoke', 300, 60)) {
            return self::error('temporarily_unavailable', 429);
        }
        $client = self::client($request);
        if (!$client) {
            return self::error('invalid_client', 401);
        }
        $token = self::string($request->get_body_params(), 'token');
        $data = OAuthStore::get($token, 'access', true) ?? OAuthStore::get($token, 'refresh', true);
        if ($data && $data['client_id'] === $client['id']) {
            OAuthStore::remove($data['family']);
        }
        return self::response([]);
    }
}
