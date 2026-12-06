<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;

/** Native responsive image variants. */
final class MediaImages
{
    public static function inspect(array $input): array
    {
        $id = (int) ($input['id'] ?? 0);
        $document = MediaAbilities::document($id);
        if (isset($input['expected_revision'])) {
            NativeResource::expect($document, $input);
        }
        $meta = wp_get_attachment_metadata($id);
        $sizes = is_array($meta) ? array_values(array_unique(['full', ...array_keys($meta['sizes'] ?? [])])) : [];
        if (count($sizes) > 1000) {
            throw new InvalidArgumentException('Native image variant catalogue exceeds 1000 entries.');
        }
        $items = [];
        if (!empty($meta['width']) && !empty($meta['height'])) {
            foreach ($sizes as $size) {
                $variant = wp_get_attachment_image_src($id, $size);
                if ($variant) {
                    $items[] = ['size' => $size, 'url' => $variant[0], 'width' => $variant[1], 'height' => $variant[2], 'intermediate' => $variant[3], 'srcset' => wp_get_attachment_image_srcset($id, $size) ?: null, 'sizes' => wp_get_attachment_image_sizes($id, $size) ?: null];
                }
            }
        }
        $registered = wp_get_registered_image_subsizes();
        if (count($registered) > 2000 || strlen(wp_json_encode($registered)) > 1048576) {
            throw new InvalidArgumentException('Native registered size catalogue exceeds 2000 entries or one MiB.');
        }
        $result = NativeResource::page($items, $input);
        $page = $input['page'] ?? 1;
        $result['has_more_variants'] = $result['has_more'];
        $result['has_more_registered_sizes'] = count($registered) > $page * 20;
        $result['has_more'] = $result['has_more'] || $result['has_more_registered_sizes'];
        return $result + ['id' => $id, 'revision' => NativeResource::revision($document), 'variants_revision' => NativeResource::revision($items), 'registered_sizes' => array_slice($registered, ($page - 1) * 20, 20, true), 'registered_sizes_total' => count($registered), 'scope' => 'Native stored image variants and public responsive image APIs. Variant and registered-size lists use this page with separate continuation flags. No files are regenerated.'];
    }
}
