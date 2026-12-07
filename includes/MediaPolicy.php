<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;
use WP_Error;

/** Bounded operational upload policy; media still persists through WordPress APIs. */
final class MediaPolicy
{
    private const OPTION = 'etchwp_mcp_media_limits';
    private const DEFAULTS = ['max_bytes' => 10485760, 'max_pixels' => 24000000, 'max_dimension' => 8192, 'max_frames' => 16];
    private const MAXIMUMS = ['max_bytes' => 16777216, 'max_pixels' => 32000000, 'max_dimension' => 16384, 'max_frames' => 32];
    private const FORMATS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/avif' => 'avif', 'image/bmp' => 'bmp', 'image/x-icon' => 'ico', 'image/tiff' => 'tiff', 'image/heic' => 'heic', 'image/heif' => 'heif'];

    private static function decoder(string $mime): string
    {
        return match ($mime) {
            'image/heif', 'image/heic' => 'HEIC', 'image/x-icon' => 'ICO', 'image/jpeg' => 'JPEG',
            default => strtoupper(self::FORMATS[$mime]),
        };
    }

    private static function canProbe(string $mime): bool
    {
        try {
            return extension_loaded('imagick') && class_exists(\Imagick::class) && (bool) \Imagick::queryFormats(self::decoder($mime));
        } catch (\Throwable $error) {
            return false;
        }
    }

    private static function stored(): array
    {
        wp_cache_delete(self::OPTION, 'options');
        wp_cache_delete('alloptions', 'options');
        $value = get_option(self::OPTION, []);
        if (!is_array($value) || strlen(wp_json_encode($value)) > 16384) {
            throw new InvalidArgumentException('Media limit configuration cannot be verified within 16 KiB.');
        }
        return $value;
    }

    private static function validate(array $values): void
    {
        foreach (array_intersect_key($values, self::DEFAULTS) as $key => $value) {
            if (!is_int($value) || $value < ($key === 'max_bytes' ? 16384 : 1) || $value > self::MAXIMUMS[$key]) {
                throw new InvalidArgumentException('Media limit ' . $key . ' is outside its bounded integer contract.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception is internal validation data, not HTML output; escape at the rendering boundary.
            }
        }
    }

    public static function limits(): array
    {
        $stored = self::stored();
        self::validate($stored);
        $limits = array_replace(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS));
        $limits['max_bytes'] = min($limits['max_bytes'], wp_max_upload_size());
        $postBytes = wp_convert_hr_to_bytes(ini_get('post_max_size'));
        if ($postBytes > 0) {
            $limits['max_bytes'] = min($limits['max_bytes'], max(0, (int) floor(($postBytes - 65536) * 3 / 4)));
        }
        return $limits;
    }

    private static function state(): array
    {
        return ['configuration' => self::stored(), 'native_upload_max_bytes' => wp_max_upload_size(), 'php_post_max_size' => ini_get('post_max_size')];
    }

    public static function inspect(): array
    {
        $state = self::state();
        $configurationError = null;
        try {
            $effective = self::limits();
        } catch (InvalidArgumentException $error) {
            $effective = null;
            $configurationError = 'Known media limits are invalid. An administrator must repair the stored policy before uploading.';
        }
        $formats = [];
        $mimes = get_allowed_mime_types();
        foreach (self::FORMATS as $mime => $extension) {
            $native = wp_check_filetype('image.' . $extension, $mimes);
            $needsPing = in_array($mime, ['image/heic', 'image/heif'], true);
            $canProbe = self::canProbe($mime);
            $formats[] = ['mime_type' => $mime, 'extension' => $extension, 'allowed_for_user' => !empty($native['type']), 'registered_mime_type' => $native['type'], 'native_editor_supported' => wp_image_editor_supports(['mime_type' => $native['type'] ?: $mime]), 'bounded_header_probe_available' => !$needsPing || $canProbe, 'native_frame_probe_available' => $canProbe];
        }
        return ['revision' => NativeResource::revision($state), 'requested_limits' => $configurationError === null ? array_replace(self::DEFAULTS, array_intersect_key($state['configuration'], self::DEFAULTS)) : null, 'configuration_error' => $configurationError, 'effective_limits' => $effective, 'hard_maximums' => self::MAXIMUMS, 'native_upload_max_bytes' => $state['native_upload_max_bytes'], 'native_external_block_policy_enabled' => defined('WP_HTTP_BLOCK_EXTERNAL') && WP_HTTP_BLOCK_EXTERNAL, 'formats' => $formats, 'note' => 'Native MIME permissions and host image backends remain authoritative. Effective bytes also reserve Base64/JSON space under PHP post_max_size. Frame aggregation follows the available native header decoder; GD-only fallback checks first-frame dimensions. Native processing may convert HEIC/HEIF; TIFF/ICO/BMP browser and subsize support differs from upload support. SVG/PDF are not accepted by this image transfer contract.'];
    }

    public static function sideload(array $file): int|WP_Error
    {
        // PHP identifies ICO as its registered IANA MIME, while WordPress's base
        // registry retains the legacy x-icon alias. Retain native extension/capability
        // exclusions and let the normal upload checks validate the canonical MIME.
        $alias = static function (array $mimes): array {
            foreach ($mimes as $extensions => $mime) {
                if ($mime === 'image/x-icon' && in_array('ico', explode('|', $extensions), true)) {
                    $mimes[$extensions] = 'image/vnd.microsoft.icon';
                }
            }
            return $mimes;
        };
        $icon = wp_get_image_mime($file['tmp_name']) === 'image/vnd.microsoft.icon';
        if ($icon) {
            add_filter('mime_types', $alias, PHP_INT_MAX);
            add_filter('upload_mimes', $alias, PHP_INT_MAX);
        }
        try {
            return media_handle_sideload($file, 0);
        } finally {
            if ($icon) {
                remove_filter('mime_types', $alias, PHP_INT_MAX);
                remove_filter('upload_mimes', $alias, PHP_INT_MAX);
            }
        }
    }

    public static function probe(string $file): array
    {
        $limits = self::limits();
        if (!is_file($file) || filesize($file) > $limits['max_bytes']) {
            throw new InvalidArgumentException('Image bytes exceed the current effective media limit.');
        }
        $mime = wp_get_image_mime($file);
        $mime = ['image/vnd.microsoft.icon' => 'image/x-icon', 'image/x-ms-bmp' => 'image/bmp'][$mime] ?? $mime;
        $extension = self::FORMATS[$mime] ?? null;
        if (!$extension || !wp_check_filetype('image.' . $extension, get_allowed_mime_types())['type']) {
            throw new InvalidArgumentException('Image MIME is unsupported or disallowed by native WordPress permissions. SVG/HTML/executable files are refused.');
        }
        $needsPing = in_array($mime, ['image/heic', 'image/heif'], true);
        $frames = 1;
        $total = 0;
        $width = 0;
        $height = 0;
        $decoder = self::decoder($mime);
        $canPing = self::canProbe($mime);
        if ($canPing) {
            $probe = new \Imagick();
            try {
                $probe->pingImage($decoder . ':' . $file);
                $frames = $probe->getNumberImages();
                if (!$frames || $frames > $limits['max_frames']) {
                    throw new InvalidArgumentException('Image frame count exceeds the configured media bound.');
                }
                foreach ($probe as $index => $frame) {
                    $w = $frame->getImageWidth();
                    $h = $frame->getImageHeight();
                    if (!$w || !$h || max($w, $h) > $limits['max_dimension'] || ($total += $w * $h) > $limits['max_pixels']) {
                        throw new InvalidArgumentException('Image frame dimensions or aggregate pixels exceed the configured bound.');
                    }
                    if ($index === 0) {
                        $width = $w;
                        $height = $h;
                    }
                }
            } finally {
                $probe->clear();
            }
        } else {
            if ($needsPing) {
                throw new InvalidArgumentException('Bounded HEIC/HEIF header inspection requires native Imagick. Convert to JPEG/PNG on this host.');
            }
            $size = @wp_getimagesize($file);
            if (!$size || !$size[0] || !$size[1] || max($size[0], $size[1]) > $limits['max_dimension'] || $size[0] * $size[1] > $limits['max_pixels']) {
                throw new InvalidArgumentException('Image dimensions exceed the configured media bound or cannot be decoded.');
            }
            [$width, $height] = $size;
        }
        return ['mime_type' => $mime, 'extension' => $extension, 'width' => $width, 'height' => $height, 'native_header_frames' => $canPing ? $frames : null, 'frame_count_verified' => (bool) $canPing];
    }
}
