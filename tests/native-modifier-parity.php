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
$pageRecord = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'create', 'fields' => ['title' => 'Modifier Chain']]);
$block = static fn($content): array => ['blockName' => 'etch/text', 'attrs' => ['content' => $content], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []];
$edit = wp_get_ability('etchwp-mcp/edit-page');
$expression = '{this.title.toUpperCase().trim()} | {this.id.add(2).multiply(3).round(0)}';
$saved = $edit->execute(['id' => $pageRecord['id'], 'expected_revision' => $pageRecord['revision'], 'operations' => [['op' => 'replace', 'blocks' => [$block($expression)]]]]);
settingsCheck(!is_wp_error($saved), 'Native pure modifier chains persist through page authoring');
$html = \Etch\Helpers\BlockRenderer::render_for_post(get_post($pageRecord['id'])->post_content, $pageRecord['id']);
settingsCheck(str_contains($html, 'MODIFIER CHAIN') && str_contains($html, (string) (($pageRecord['id'] + 2) * 3)), 'Licensed native renderer resolves chained string and arithmetic modifiers');
foreach (['this.id.greater(1)', 'this.title.htmlDecode().trim()', 'this.id' . str_repeat('.add(1)', 9)] as $value) {
    $before = get_post($pageRecord['id']);
    $saved = $edit->execute(['id' => $before->ID, 'expected_revision' => \EtchWpMcp\PageAbilities::fingerprint($before), 'operations' => [['op' => 'replace', 'blocks' => [$block('{' . $value . '}')]]]]);
    $native = \Etch\Helpers\BlockRenderer::render_for_post(serialize_blocks([$block('{' . $value . '}')]), $before->ID);
    $stored = get_post($before->ID)->post_content;
    settingsCheck(!is_wp_error($saved) && \Etch\Helpers\BlockRenderer::render_for_post($stored, $before->ID) === $native, 'Persisted modifier chain renders the same as native serialization');
}
