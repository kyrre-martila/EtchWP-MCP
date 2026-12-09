<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);

function metadataCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo 'PASS native metadata ' . $message . PHP_EOL;
}

register_post_type('meta_fixture', ['public' => true, 'show_in_rest' => true, 'supports' => ['title', 'thumbnail', 'custom-fields']]);
register_post_meta('meta_fixture', '_fixture_private', ['type' => 'string', 'single' => true, 'show_in_rest' => false, 'auth_callback' => '__return_true']);
register_post_meta('meta_fixture', '_fixture_denied', ['type' => 'string', 'single' => true, 'auth_callback' => '__return_false']);
register_meta('user', 'fixture_phone', ['type' => 'string', 'single' => true, 'show_in_rest' => false]);
$id = wp_insert_post(['post_type' => 'meta_fixture', 'post_title' => 'Metadata fixture']);
$read = wp_get_ability('etchwp-mcp/inspect-content');
$write = wp_get_ability('etchwp-mcp/manage-content');
$target = ['mode' => 'native-meta', 'post_type' => 'meta_fixture', 'id' => $id];
$before = $read->execute($target);
metadataCheck(!is_wp_error($before) && isset($before['meta']['_fixture_private']) && !isset($before['meta']['_fixture_denied']), 'Registered private metadata respects native authorization');
$update = $target + ['action' => 'native-meta', 'expected_revision' => $before['revision'], 'values' => ['_fixture_private' => 'TEST']];
$result = $write->execute($update + ['dry_run' => true]);
metadataCheck(!is_wp_error($result) && !metadata_exists('post', $id, '_fixture_private'), 'Dry run does not persist');
$result = $write->execute($update);
metadataCheck(!is_wp_error($result) && get_post_meta($id, '_fixture_private', true) === 'TEST', 'Private metadata saved');
metadataCheck(is_wp_error($write->execute($update)), 'Stale revision rejected');
$after = $read->execute($target);
$restored = $write->execute($target + ['action' => 'restore-native-meta', 'expected_revision' => $after['revision'], 'snapshot_id' => $result['snapshot_id']]);
metadataCheck(!is_wp_error($restored) && !metadata_exists('post', $id, '_fixture_private'), 'Recovery restores absent field');
$userTarget = ['mode' => 'user-meta', 'id' => 1];
$before = $read->execute($userTarget);
metadataCheck(!is_wp_error($before) && isset($before['meta']['fixture_phone']), 'User metadata discoverable');
$result = $write->execute($userTarget + ['action' => 'native-meta', 'expected_revision' => $before['revision'], 'values' => ['fixture_phone' => '123']]);
metadataCheck(!is_wp_error($result) && get_user_meta(1, 'fixture_phone', true) === '123', 'User metadata saved');
$after = $read->execute($userTarget);
$result = $write->execute($userTarget + ['action' => 'clear-native-meta', 'expected_revision' => $after['revision'], 'keys' => ['fixture_phone']]);
metadataCheck(!is_wp_error($result) && !metadata_exists('user', 1, 'fixture_phone'), 'User metadata cleared');
require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';

function metadataImageFixture(int $parent): int
{
    $file = wp_tempnam('metadata-fixture.png');
    $canvas = imagecreatetruecolor(32, 32);
    imagepng($canvas, $file);
    imagedestroy($canvas);
    $attachment = media_handle_sideload(['name' => 'metadata-fixture.png', 'tmp_name' => $file], $parent);
    if (is_wp_error($attachment)) {
        throw new RuntimeException($attachment->get_error_message());
    }
    return $attachment;
}

$image = metadataImageFixture($id);
$second = metadataImageFixture($id);
$contentTarget = ['post_type' => 'meta_fixture', 'id' => $id];
foreach ([$image, $second, 0] as $media) {
    $before = $read->execute($contentTarget);
    metadataCheck(!is_wp_error($before), 'CPT document inspection before featured image update');
    $result = $write->execute($contentTarget + ['action' => 'update', 'expected_revision' => $before['revision'], 'fields' => ['featured_media' => $media]]);
    if (is_wp_error($result)) {
        throw new RuntimeException($result->get_error_message() . ' ' . wp_json_encode($result->get_error_data()));
    }
    metadataCheck((int) get_post_thumbnail_id($id) === $media, 'Featured image set, replaced or removed: ' . $media);
}
wp_delete_attachment($image, true);
wp_delete_attachment($second, true);
wp_delete_post($id, true);
