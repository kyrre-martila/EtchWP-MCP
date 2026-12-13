<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function projectionCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo 'PASS native metadata projection ' . $message . PHP_EOL;
}
$definitions = [
    'projection_edit' => ['schema' => ['type' => 'string', 'context' => ['edit']]],
    'projection_redacted' => ['prepare_callback' => static fn() => 'redacted'],
    'projection_enum' => ['schema' => ['type' => 'string', 'enum' => ['public']]],
    'projection_plain' => true,
    'projection_array' => ['schema' => ['type' => 'array', 'items' => ['type' => 'string']]],
];
foreach ($definitions as $key => $rest) {
    register_post_meta('post', $key, ['single' => true, 'type' => $key === 'projection_array' ? 'array' : 'string', 'show_in_rest' => $rest]);
}
$id = wp_insert_post(['post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Projection policy fixture']);
foreach ($definitions as $key => $rest) {
    update_post_meta($id, $key, $key === 'projection_array' ? ['public'] : 'private sentinel');
}
wp_set_current_user(0);
$request = new WP_REST_Request('GET', '/wp/v2/posts/' . $id);
$request->set_param('context', 'view');
$response = rest_do_request($request);
$meta = $response->get_data()['meta'] ?? [];
projectionCheck($response->get_status() === 200, 'Native public REST fixture is readable');
projectionCheck(!array_key_exists('projection_edit', $meta), 'Native REST omits edit-only metadata');
projectionCheck(($meta['projection_redacted'] ?? '') === 'redacted', 'Native REST applies preparation redaction');
projectionCheck(array_key_exists('projection_enum', $meta) && $meta['projection_enum'] === null, 'Native REST suppresses invalid constrained scalar values');
wp_set_current_user(1);
update_post_meta($id, 'projection_unregistered', 'unregistered fixture');
update_post_meta($id, '_projection_protected', 'protected fixture');
$block = ['blockName' => 'etch/text', 'attrs' => ['content' => '{this.meta.projection_unregistered} {this.meta._projection_protected} {this.meta.projection_redacted}'], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []];
$read = wp_get_ability('etchwp-mcp/inspect-content')->execute(['id' => $id]);
$saved = wp_get_ability('etchwp-mcp/manage-content')->execute(['id' => $id, 'action' => 'update', 'expected_revision' => $read['revision'], 'fields' => ['blocks' => [$block]]]);
$native = \Etch\Helpers\BlockRenderer::render_for_post(serialize_blocks([$block]), $id);
$stored = get_post($id)->post_content;
projectionCheck(!is_wp_error($saved) && str_contains($native, 'unregistered fixture') && str_contains($native, 'protected fixture') && \Etch\Helpers\BlockRenderer::render_for_post($stored, $id) === $native, 'Etch renders the same authored metadata through native and MCP paths');
wp_delete_post($id, true);
