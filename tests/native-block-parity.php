<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function settingsCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "PASS native settings $message\n";
}
$page = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'create', 'fields' => ['title' => 'Native block parity']]);
$block = static fn($name, $attrs, $children = []): array => ['blockName' => $name, 'attrs' => $attrs, 'innerBlocks' => $children, 'innerHTML' => '', 'innerContent' => array_fill(0, count($children), null)];
$tree = [$block('etch/dynamic-element', ['tag' => 'article', 'attributes' => ['class' => 'native-dynamic-element']], [$block('etch/text', ['content' => 'Native dynamic element'])]), $block('etch/raw-html', ['content' => '<strong>Native safe raw HTML</strong>', 'unsafe' => ''])];
$edit = wp_get_ability('etchwp-mcp/edit-page');
$saved = $edit->execute(['id' => $page['id'], 'expected_revision' => $page['revision'], 'operations' => [['op' => 'replace', 'blocks' => $tree]]]);
settingsCheck(!is_wp_error($saved), 'Native dynamic-element and safe raw-HTML blocks persist through page editing');
$html = do_blocks(get_post($page['id'])->post_content);
settingsCheck(str_contains($html, 'Native dynamic element') && str_contains($html, '<strong>Native safe raw HTML</strong>'), 'Licensed native renderers render new block families');
foreach ([['content' => '<script>alert(1)</script>'], ['content' => '<img src="https://example.com/image.png" onerror="alert(1)">'], ['content' => '[arbitrary_shortcode]'], ['content' => '<!-- wp:html -->'], ['content' => '<strong>Unsafe flag</strong>', 'unsafe' => 'true']] as $attrs) {
    $denied = $edit->execute(['id' => $page['id'], 'expected_revision' => $saved['revision'], 'operations' => [['op' => 'replace', 'blocks' => [$block('etch/raw-html', $attrs)]]]]);
    settingsCheck(is_wp_error($denied), 'Unsafe raw HTML authoring is rejected before native persistence');
}
$denied = $edit->execute(['id' => $page['id'], 'expected_revision' => $saved['revision'], 'operations' => [['op' => 'replace', 'blocks' => [$block('etch/dynamic-element', ['tag' => 'script'])]]]]);
settingsCheck(is_wp_error($denied), 'Dynamic element authoring retains safe tag restrictions');

$styleRead = wp_get_ability('etchwp-mcp/inspect-styles');
$styleWrite = wp_get_ability('etchwp-mcp/manage-styles');
$styleState = $styleRead->execute(['collection' => 'styles']);
$styleMade = $styleWrite->execute(['collection' => 'styles', 'expected_revision' => $styleState['revision'], 'operations' => [['op' => 'create', 'id' => 'raw-html-reference-guard', 'fields' => ['selector' => '.raw-html-reference-guard:hover', 'css' => 'color: red;']]]]);
settingsCheck(!is_wp_error($styleMade), 'Native pseudo style fixture persists');
$rawReferenceId = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_content' => wp_slash(serialize_blocks([$block('etch/raw-html', ['content' => '<span class="raw-html-reference-guard">Reference</span>', 'unsafe' => ''])]))]);
$styleUsage = $styleRead->execute(['collection' => 'styles', 'mode' => 'usage', 'id' => 'raw-html-reference-guard']);
settingsCheck(!is_wp_error($styleUsage) && str_contains(wp_json_encode($styleUsage), 'confirmed'), 'Raw HTML native content protects pseudo-selector style references');
$styleState = $styleRead->execute(['collection' => 'styles']);
$styleDelete = $styleWrite->execute(['collection' => 'styles', 'expected_revision' => $styleState['revision'], 'operations' => [['op' => 'delete', 'id' => 'raw-html-reference-guard', 'acknowledge_global_effect' => true, 'acknowledge_uncertain_references' => true]]]);
settingsCheck(is_wp_error($styleDelete), 'Acknowledgement cannot delete confirmed raw HTML style references');
