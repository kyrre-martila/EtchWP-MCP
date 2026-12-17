<?php

declare(strict_types=1);

namespace EtchWpMcp;

use WP\MCP\Transport\HttpTransport;
use WP_REST_Request;
use WP_REST_Response;

/** Authentication wrapper for the native adapter transport; all MCP behavior remains upstream. */
final class OAuthTransport extends HttpTransport
{
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required adapter override.
    public function check_permission(WP_REST_Request $request): bool
    {
        // Authenticate in the handler so failures can include a Bearer challenge.
        return true;
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Required adapter override.
    public function handle_request(WP_REST_Request $request): WP_REST_Response
    {
        $previous = get_current_user_id();
        try {
            $auth = $request->get_header('authorization') ?? '';
            $expires = time() + 30 * DAY_IN_SECONDS;
            if (preg_match('/^Bearer\s+(.*)$/iD', $auth, $matches)) {
                $grant = OAuth::enabled() ? OAuth::bearer($matches[1]) : null;
                if (!$grant) {
                    return self::challenge('invalid_token');
                }
                wp_set_current_user($grant['user']);
                $context = 'oauth:' . $grant['family'];
                $expires = $grant['expires'];
            } elseif (stripos($auth, 'Basic ') === 0) {
                $credential = rest_get_authenticated_app_password();
                if (!$credential) {
                    return self::challenge('invalid_token');
                }
                $context = 'application-password:' . $credential;
            } elseif ($auth !== '') {
                return self::challenge('invalid_token');
            } else {
                // Preserve native WordPress REST authentication (including cookie nonce checks).
                $context = 'wordpress:' . hash('sha256', wp_get_session_token());
            }
            if (!get_current_user_id()) {
                return self::challenge('');
            }
            // The adapter's configured transport capability, not an Etch-specific permission gate.
            if (parent::check_permission($request) !== true) {
                return OAuth::response(['error' => 'access_denied'], 403);
            }
            $session = $request->get_header('mcp-session-id') ?? '';
            $binding = ['user' => get_current_user_id(), 'context' => hash('sha256', $context), 'resource' => OAuth::resource()];
            if ($session !== '' && OAuthStore::get('session:' . $session, 'session') !== $binding) {
                return self::challenge('invalid_token');
            }
            $response = parent::handle_request($request);
            $headers = array_change_key_case($response->get_headers(), CASE_LOWER);
            $newSession = $headers['mcp-session-id'] ?? '';
            if ($newSession !== '' && $session === '' && !OAuthStore::put('session:' . $newSession, 'session', $binding, $expires)) {
                return OAuth::error('server_error', 503);
            }
            $response->header('Cache-Control', 'no-store, private');
            return $response;
        } finally {
            wp_set_current_user($previous);
        }
    }

    private static function challenge(string $error): WP_REST_Response
    {
        $response = OAuth::response(['error' => $error ?: 'unauthorized'], 401);
        $challenge = 'Bearer resource_metadata="' . OAuth::metadataUrl() . '", scope="' . OAuth::SCOPE . '"';
        if ($error !== '') {
            $challenge .= ', error="' . $error . '"';
        }
        $response->header('WWW-Authenticate', $challenge);
        return $response;
    }
}
