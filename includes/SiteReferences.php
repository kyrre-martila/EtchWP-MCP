<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;

/** Explicit saved WordPress site/theme references; never a generic option inspector. */
final class SiteReferences
{
    private static function option(string $key): mixed
    {
        wp_cache_delete($key, 'options');
        return get_option($key);
    }

    public static function page(int $id): array
    {
        wp_cache_delete('alloptions', 'options');
        $refs = [];
        $active = self::option('show_on_front') === 'page';
        foreach (['page_on_front', 'page_for_posts'] as $key) {
            if ((int) self::option($key) === $id) {
                $refs[] = ['kind' => 'site-setting', 'field' => $key, 'active' => $active, 'certainty' => 'confirmed'];
            }
        }
        return $refs;
    }

    private static function urlKey(string $url): string
    {
        $parts = wp_parse_url(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (!is_array($parts) || empty($parts['path'])) {
            return '';
        }
        return strtolower($parts['host'] ?? '') . rawurldecode($parts['path']);
    }

    public static function media(int $id): array
    {
        wp_cache_delete('alloptions', 'options');
        $refs = [];
        foreach (['site_logo', 'site_icon'] as $key) {
            if ((int) self::option($key) === $id) {
                $refs[] = ['kind' => 'site-setting', 'field' => $key, 'certainty' => 'confirmed'];
            }
        }
        $url = wp_get_attachment_url($id);
        $urls = $url ? [self::urlKey($url), rawurldecode(wp_parse_url($url, PHP_URL_PATH) ?: '')] : [];
        $meta = wp_get_attachment_metadata($id);
        $sizes = is_array($meta) && is_array($meta['sizes'] ?? null) ? $meta['sizes'] : [];
        if (count($sizes) > 1000) {
            throw new InvalidArgumentException('Native media variant catalogue exceeds the site-reference scan bound.');
        }
        foreach ($sizes as $size) {
            if ($url && is_array($size) && is_string($size['file'] ?? null)) {
                $variant = dirname($url) . '/' . $size['file'];
                $urls[] = self::urlKey($variant);
                $urls[] = rawurldecode(wp_parse_url($variant, PHP_URL_PATH) ?: '');
            }
        }
        $themes = wp_get_themes();
        if (count($themes) > 100) {
            throw new InvalidArgumentException('Installed theme catalogue exceeds the native site-reference bound.');
        }
        ksort($themes);
        foreach ($themes as $stylesheet => $theme) {
            $mods = self::option('theme_mods_' . $stylesheet);
            if (!is_array($mods)) {
                continue;
            }
            $header = (array) ($mods['header_image_data'] ?? []);
            foreach (['custom_logo' => $mods['custom_logo'] ?? 0, 'header_image_data' => $header['attachment_id'] ?? 0] as $field => $value) {
                if (is_scalar($value) && (int) $value === $id) {
                    $refs[] = ['kind' => 'theme-mod', 'theme' => $stylesheet, 'field' => $field, 'active' => $stylesheet === get_stylesheet(), 'certainty' => 'confirmed'];
                }
            }
            foreach (['header_image', 'background_image'] as $field) {
                $key = is_string($mods[$field] ?? null) ? self::urlKey($mods[$field]) : '';
                if ($key !== '' && in_array($key, $urls, true)) {
                    $refs[] = ['kind' => 'theme-mod', 'theme' => $stylesheet, 'field' => $field, 'active' => $stylesheet === get_stylesheet(), 'certainty' => 'confirmed'];
                }
            }
        }
        return $refs;
    }
}
