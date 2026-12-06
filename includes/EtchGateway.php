<?php

declare(strict_types=1);

namespace EtchWpMcp;

use WP_Error;
use WP_REST_Request;

final class EtchGateway
{
    public static function pageBlocks(int $id): array|WP_Error
    {
        if (!ReadAbilities::canReadPage(['id' => $id])) {
            return new WP_Error('etchwp_mcp_page_unavailable', 'The page is unavailable to the current WordPress user.');
        }

        $data = self::get('/etch-api/post/' . $id);
        if (is_wp_error($data)) {
            return $data;
        }

        if (!isset($data['blocks']) || !is_array($data['blocks']) || !array_is_list($data['blocks'])) {
            return self::invalidResponse();
        }

        return $data['blocks'];
    }

    public static function styleIds(int $page, int $perPage): array|WP_Error
    {
        if (!ReadAbilities::canRead()) {
            return new WP_Error('etchwp_mcp_forbidden', 'An authenticated WordPress editor account is required.');
        }

        $data = self::get('/etch-api/styles');
        if (is_wp_error($data)) {
            return $data;
        }

        if ($data && array_is_list($data)) {
            return self::invalidResponse();
        }

        $items = [];
        $offset = ($page - 1) * $perPage;
        $keys = array_keys($data);
        foreach (array_slice($keys, $offset, $perPage) as $id) {
            $id = (string) $id;
            if (preg_match('/\A[a-zA-Z0-9_-]{1,128}\z/', $id)) {
                $items[] = $id;
            }
        }

        return ['items' => $items, 'page' => $page, 'has_more' => count($keys) > $offset + $perPage];
    }

    /** Same Etch collection permission check, without exposing definitions. */
    public static function allStyleIds(): array|WP_Error
    {
        $data = self::get('/etch-api/styles');
        return is_wp_error($data) ? $data : array_map('strval', array_keys($data));
    }

    public static function canSave(int $id): ?WP_Error
    {
        $route = '/etch-api/post/' . $id . '/blocks';
        $request = new WP_REST_Request('POST', $route);
        $request->set_url_params(['post_id' => $id]);
        foreach (rest_get_server()->get_routes() as $pattern => $handlers) {
            if (!preg_match('@^' . $pattern . '$@i', $route)) {
                continue;
            }
            foreach ($handlers as $handler) {
                if (empty($handler['methods']['POST']) || !isset($handler['permission_callback'])) {
                    continue;
                }
                $permission = call_user_func($handler['permission_callback'], $request);
                if (is_wp_error($permission)) {
                    return new WP_Error('etchwp_mcp_etch_denied', 'Etch denied page persistence for this user.');
                }
                return $permission === false || $permission === null ?
                    new WP_Error('etchwp_mcp_etch_denied', 'Etch denied page persistence for this user.') : null;
            }
        }
        return new WP_Error('etchwp_mcp_route_missing', 'The Etch block persistence route is unavailable.');
    }

    /** Check the installed native route callback without invoking its write handler. */
    public static function permission(WP_REST_Request $request): ?WP_Error
    {
        foreach (rest_get_server()->get_routes() as $pattern => $handlers) {
            if (!preg_match('@^' . $pattern . '$@i', $request->get_route())) {
                continue;
            }
            foreach ($handlers as $handler) {
                if (empty($handler['methods'][$request->get_method()]) || !isset($handler['permission_callback'])) {
                    continue;
                }
                $allowed = call_user_func($handler['permission_callback'], $request);
                return is_wp_error($allowed) || $allowed === false || $allowed === null ?
                    new WP_Error('etchwp_mcp_etch_denied', 'Etch denied native style persistence for this user.') : null;
            }
        }
        return new WP_Error('etchwp_mcp_route_missing', 'The required native Etch persistence route is unavailable.');
    }

    public static function saveBlocks(int $id, array $blocks): array|WP_Error
    {
        if ($error = self::canSave($id)) {
            return $error;
        }
        $request = new WP_REST_Request('POST', '/etch-api/post/' . $id . '/blocks');
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(wp_json_encode($blocks));
        try {
            $response = rest_do_request($request);
        } catch (\Throwable $error) {
            return new WP_Error('etchwp_mcp_save_failed', 'Etch save failed after dispatch; a save may have occurred. Inspect before retrying.');
        }
        if (is_wp_error($response) || $response->is_error()) {
            return new WP_Error('etchwp_mcp_save_failed', 'Etch could not complete the save. Inspect the page before retrying.');
        }
        return ['saved' => true];
    }

    private static function get(string $route): array|WP_Error
    {
        $response = rest_do_request(new WP_REST_Request('GET', $route));
        if (is_wp_error($response)) {
            return new WP_Error('etchwp_mcp_etch_error', 'Etch could not complete the read request.');
        }

        $status = $response->get_status();
        $data = $response->get_data();
        if ($status < 200 || $status >= 300) {
            if ($status === 404 && is_array($data) && ($data['code'] ?? null) === 'rest_no_route') {
                return new WP_Error('etchwp_mcp_route_missing', 'The required Etch REST route is unavailable.');
            }
            if ($status === 401 || $status === 403) {
                return new WP_Error('etchwp_mcp_etch_denied', 'Etch denied this request for the current WordPress user.');
            }
            return new WP_Error('etchwp_mcp_etch_error', 'Etch could not complete the read request.');
        }

        return is_array($data) || $data instanceof \stdClass ? (array) $data : self::invalidResponse();
    }

    private static function invalidResponse(): WP_Error
    {
        return new WP_Error('etchwp_mcp_etch_response', 'Etch returned an unexpected response. Verify the installed Etch version.');
    }
}
