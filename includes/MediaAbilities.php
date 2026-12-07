<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;
use WP_Error;

/** Bounded raster transfers into the native WordPress media library. */
final class MediaAbilities
{
    public static function register(): void
    {
        NativeResource::register(
            'media',
            NativeResource::common() + ['data_base64' => ['type' => 'string', 'maxLength' => 22369624], 'url' => ['type' => 'string', 'maxLength' => 2048], 'filename' => ['type' => 'string', 'maxLength' => 160]],
            'Find native media, inspect responsive variants and upload limits. Upload bounded Base64 or import pinned public IPv4 HTTPS without redirects. Update/restore metadata. Native raster validation and host limits apply. No image editing, chunked transfers or deletion.',
            [self::class, 'inspect'],
            [self::class, 'manage'],
            static fn(): bool => ReadAbilities::canRead() && current_user_can('upload_files')
        );
    }

    public static function document(int $id): array
    {
        clean_post_cache($id);
        wp_cache_delete($id, 'post_meta');
        $controller = get_post_type_object('attachment')->get_rest_controller();
        $route = '/wp/v2/media/' . $id;
        NativeResource::verifyController($route, 'GET', $controller, 'get_item');
        $parameters = ['context' => 'edit'];
        $metadata = wp_get_attachment_metadata($id);
        if (is_array($metadata) && (!isset($metadata['width']) || !isset($metadata['height']))) {
            // Core's missing-image-size calculation dereferences absent dimensions
            // for asset-only formats such as TIFF. Ask for every other native field.
            $schema = $controller->get_public_item_schema();
            $parameters['_fields'] = array_values(array_diff(array_keys($schema['properties']), ['missing_image_sizes']));
        }
        return NativeResource::request('GET', $route, $parameters);
    }

    public static function inspect(mixed $input): array|WP_Error
    {
        try {
            $input = (array) $input;
            if (in_array($input['mode'] ?? '', ['transfer', 'image', 'site-usage'], true)) {
                throw new InvalidArgumentException('Unsupported media inspection mode.');
            }
            if (($input['mode'] ?? '') === 'capabilities') {
                return MediaPolicy::inspect();
            }
            if (($input['mode'] ?? '') === 'variants') {
                return MediaImages::inspect($input);
            }
            if (isset($input['id'])) {
                $state = self::document($input['id']);

                if (isset($input['expected_revision'])) {
                    NativeResource::expect($state, $input);
                }
                return NativeResource::document($state, $input);
            }
            return NativeResource::collection('/wp/v2/media', $input);
        } catch (\Throwable $error) {
            return NativeResource::failure($error, null, false);
        }
    }

    public static function manage(mixed $input): array|WP_Error
    {
        $snapshot = null;
        $dispatched = false;
        $created = 0;
        $temporary = null;
        try {
            $input = (array) $input;
            if (!current_user_can('upload_files') || strlen(wp_json_encode($input)) > 22435160) {
                throw new InvalidArgumentException('Media permission or transfer size limit exceeded.');
            }
            $action = $input['action'] ?? '';
            if (!in_array($action, ['upload', 'import', 'update', 'restore'], true)) {
                throw new InvalidArgumentException('Media actions: upload/import/update/restore.');
            }
            $fields = $input['fields'] ?? [];
            if (array_diff(array_keys($fields), ['title', 'caption', 'description', 'alt_text'])) {
                throw new InvalidArgumentException('Media metadata supports title, caption, description and alt_text.');
            }
            foreach ($fields as $value) {
                if (!is_string($value) || strlen($value) > 4000 || sanitize_text_field($value) !== $value) {
                    throw new InvalidArgumentException('Media metadata must be bounded plain text.');
                }
            }
            if (in_array($action, ['upload', 'import'], true)) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
                require_once ABSPATH . 'wp-admin/includes/image.php';
                require_once ABSPATH . 'wp-admin/includes/media.php';
                if (!empty($input['dry_run']) && $action === 'import') {
                    self::publicTarget($input['url'] ?? '');
                    return ['dry_run' => true, 'changed' => false, 'validation' => 'URL/DNS policy validated only. No download; MIME, dimensions, TLS and native file persistence are checked on apply.'];
                }
                if ($action === 'upload') {
                    if (strlen($input['data_base64'] ?? '') > (int) ceil(MediaPolicy::limits()['max_bytes'] / 3) * 4) {
                        throw new InvalidArgumentException('Base64 transfer exceeds the effective native media limit.');
                    }
                    $bytes = base64_decode($input['data_base64'] ?? '', true);
                    if ($bytes === false || base64_encode($bytes) !== ($input['data_base64'] ?? '') || strlen($bytes) > MediaPolicy::limits()['max_bytes']) {
                        throw new InvalidArgumentException('Use canonical bounded Base64 image bytes.');
                    }
                    $temporary = wp_tempnam('etchwp-raster');
                    if (!$temporary || file_put_contents($temporary, $bytes) !== strlen($bytes)) {
                        throw new InvalidArgumentException('Temporary upload could not be staged.');
                    }
                } else {
                    $temporary = self::download($input['url'] ?? '');
                }
                $probe = MediaPolicy::probe($temporary);
                $mime = $probe['mime_type'];
                if (!empty($input['dry_run'])) {
                    return ['dry_run' => true, 'changed' => false] + $probe;
                }
                require_once ABSPATH . 'wp-admin/includes/file.php';
                require_once ABSPATH . 'wp-admin/includes/image.php';
                require_once ABSPATH . 'wp-admin/includes/media.php';
                MutationGuard::check();
                $dispatched = true;
                $name = sanitize_file_name(pathinfo($input['filename'] ?? 'image', PATHINFO_FILENAME)) ?: 'image';
                $created = MediaPolicy::sideload(['name' => $name . '.' . $probe['extension'], 'tmp_name' => $temporary, 'error' => 0, 'size' => filesize($temporary)]);
                if (is_wp_error($created)) {
                    $nativeCode = $created->get_error_code();
                    $created = 0;
                    throw new InvalidArgumentException('Native image sideload failed (' . $nativeCode . '). Inspect native MIME/host capabilities.');
                }
                $temporary = null;
                if ($fields) {
                    NativeResource::request('POST', '/wp/v2/media/' . $created, $fields);
                }
                $after = self::document($created);
                return ['id' => $created, 'changed' => true, 'revision' => NativeResource::revision($after), 'document' => $after];
            }
            $route = '/wp/v2/media/' . ($input['id'] ?? 0);
            $before = self::document((int) $input['id']);
            NativeResource::expect($before, $input);
            if ($action === 'restore') {
                $old = NativeResource::restore('media', $input['snapshot_id'] ?? '', $route);
                $fields = ['title' => $old['title']['raw'] ?? '', 'caption' => $old['caption']['raw'] ?? '', 'description' => $old['description']['raw'] ?? '', 'alt_text' => $old['alt_text'] ?? ''];
            }
            $method = 'POST';
            $payload = $fields;
            NativeResource::prepare($method, $route, $payload);
            if (!empty($input['dry_run'])) {
                return ['dry_run' => true, 'changed' => false, 'revision' => NativeResource::revision($before)];
            }
            NativeResource::expect(self::document((int) $input['id']), $input);
            $snapshot = NativeResource::snapshot('media', $route, $before);
            NativeResource::expect(self::document((int) $input['id']), $input);
            $dispatched = true;
            NativeResource::request($method, $route, $payload);
            $after = self::document((int) $input['id']);
            return ['id' => $input['id'], 'changed' => true, 'revision' => NativeResource::revision($after), 'snapshot_id' => $snapshot];
        } catch (\Throwable $error) {
            // Never delete an attachment after ambiguous hooks: report its ID for reconciliation.
            $failure = NativeResource::failure($error, $snapshot, $dispatched);
            $failure->add_data($failure->get_error_data() + ['created_attachment_id' => $created]);
            return $failure;
        } finally {
            if ($temporary && is_file($temporary)) {
                wp_delete_file($temporary);
            }
        }
    }

    private static function publicTarget(string $url): array
    {
        $parts = wp_parse_url($url);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || (isset($parts['user']) || isset($parts['pass'])) || isset($parts['fragment']) || isset($parts['port']) && $parts['port'] !== 443 || strlen($parts['host'] ?? '') > 253 || str_ends_with($parts['host'] ?? '', '.') || !preg_match('/\A[a-zA-Z0-9.-]+\z/', $parts['host'] ?? '') || !wp_http_validate_url($url)) {
            throw new InvalidArgumentException('Image imports require a credential-free public HTTPS URL on port 443.');
        }
        if ((new \WP_Http())->block_request($url)) {
            throw new InvalidArgumentException('WordPress external-request policy blocks this image host. Use an approved host or bounded Base64 upload.');
        }
        $parts['host'] = strtolower($parts['host']);
        $ips = gethostbynamel($parts['host']);
        if (!$ips) {
            throw new InvalidArgumentException('Image import requires a resolvable public IPv4 target.');
        }
        foreach ($ips as $ip) {
            $blocked = false;
            foreach (['100.64.0.0/10', '192.0.0.0/24', '192.0.2.0/24', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/3'] as $cidr) {
                [$network, $bits] = explode('/', $cidr);
                $mask = -1 << (32 - (int) $bits);
                $blocked = $blocked || (ip2long($ip) & $mask) === (ip2long($network) & $mask);
            }
            if ($blocked || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new InvalidArgumentException('Private, local, reserved or mixed DNS targets are forbidden.');
            }
        }
        return [$parts['host'], $ips[0], 'https://' . $parts['host'] . ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '')];
    }

    private static function download(string $url): string
    {
        if (!function_exists('curl_init')) {
            throw new InvalidArgumentException('Secure pinned image imports require the optional PHP cURL capability; use bounded Base64 upload instead.');
        }
        [$host, $ip, $url] = self::publicTarget($url);
        $path = wp_tempnam('etchwp-import');
        $file = $path ? fopen($path, 'wb') : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Local temporary stream is required for bounded incremental download; no remote filesystem credentials.
        if (!$file) {
            throw new InvalidArgumentException('Cannot stage image import.');
        }
        $curl = curl_init($url); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- Pinned HTTPS transport requires explicit DNS, TLS and redirect controls.
        $bytes = 0;
        $maxBytes = MediaPolicy::limits()['max_bytes'];
        try {
            curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => false, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '', CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20, // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- Pinned HTTPS transport requires explicit DNS, TLS and redirect controls.
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4, CURLOPT_RESOLVE => [$host . ':443:' . $ip],
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use ($file, &$bytes, $maxBytes): int {
                    $bytes += strlen($chunk);
                    return $bytes > $maxBytes ? 0 : (int) fwrite($file, $chunk); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Local temporary stream is required for bounded incremental download; no remote filesystem credentials.
                }]);
            $ok = curl_exec($curl); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec -- Pinned HTTPS transport requires explicit DNS, TLS and redirect controls.
            if (!$ok || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200 || !$bytes) { // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- Pinned HTTPS transport requires explicit DNS, TLS and redirect controls.
                throw new InvalidArgumentException('Pinned HTTPS image fetch failed, redirected or exceeded limits. Supply the final public URL or upload Base64.');
            }
        } catch (\Throwable $error) {
            fclose($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local temporary stream is required for bounded incremental download; no remote filesystem credentials.
            wp_delete_file($path);
            throw $error;
        } finally {
            curl_close($curl); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close -- Pinned HTTPS transport requires explicit DNS, TLS and redirect controls.
        }
        fclose($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Local temporary stream is required for bounded incremental download; no remote filesystem credentials.
        return $path;
    }
}
