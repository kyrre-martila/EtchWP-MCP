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
foreach (['this.id.greater(1)', 'this.id.lessOrEqual(1000000)', 'this.id.numberFormat(2)', 'this.id.subtract(-2).divide(2).mod(3)', 'this.title.isTruthy()'] as $expression) {
    \EtchWpMcp\DynamicPolicy::expression($expression, 'page');
    settingsCheck(true, 'Verified bounded literal modifier is authorable');
}
foreach (['this.id.add(user.id)', 'this.title.applyData()', 'this.title.nonexistentModifier()', 'this.id' . str_repeat('.add(1)', 9), 'user.id.add(1)', 'this.meta._secret.toString().trim()'] as $expression) {
    try {
        \EtchWpMcp\DynamicPolicy::expression($expression, 'page');
        throw new RuntimeException('Unsafe modifier expression was accepted');
    } catch (InvalidArgumentException $error) {
        settingsCheck(true, 'Unsafe dynamic modifier arguments and private roots remain rejected');
    }
}

$adminId = get_current_user_id();
$editorId = wp_insert_user(['user_login' => 'modifier-policy-editor', 'user_pass' => wp_generate_password(), 'role' => 'editor']);
settingsCheck(!is_wp_error($editorId), 'Modifier regression editor created');
wp_set_current_user($editorId);
try {
    foreach (['this.id.add(1e999)', 'this.id.round(999999)', 'this.title.htmlDecode().trim()', 'this.title.applyData()'] as $expression) {
        try {
            \EtchWpMcp\DynamicPolicy::expression($expression, 'page');
            throw new RuntimeException('Restricted editor modifier was accepted');
        } catch (InvalidArgumentException $error) {
            settingsCheck(true, 'Editor retains restricted modifier policy');
        }
    }
} finally {
    wp_set_current_user($adminId);
}
