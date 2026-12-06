<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function conditionLiteralCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo 'PASS native condition literals ' . $message . PHP_EOL;
}
function conditionLiteralBlock(array $condition, string $text): array
{
    $textBlock = ['blockName' => 'etch/text', 'attrs' => ['content' => $text], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []];
    return ['blockName' => 'etch/condition', 'attrs' => ['condition' => $condition], 'innerBlocks' => [$textBlock], 'innerHTML' => '', 'innerContent' => [null]];
}
foreach ([['"Club"', '"Club"', true], ['"Club"', "'Other'", false], ['true', true, true], ['12.5', 12.5, true], ['"{this.meta.private_field}"', "'{this.meta.private_field}'", true]] as [$left, $right, $visible]) {
    $condition = ['operator' => '===', 'leftHand' => $left, 'rightHand' => $right];
    $block = conditionLiteralBlock($condition, 'Visible native condition');
    \EtchWpMcp\DynamicPolicy::block('etch/condition', $block['attrs']);
    \EtchWpMcp\DynamicPolicy::document([$block], 'page');
    $html = do_blocks(serialize_blocks([$block]));
    conditionLiteralCheck(str_contains($html, 'Visible native condition') === $visible, 'Verified native literal comparison renders its actual expected result');
}
register_post_meta('page', 'au0022b', ['type' => 'string', 'single' => true, 'show_in_rest' => true]);
$normalized = \Etch\Blocks\ConditionBlock\ConditionEvaluator::evaluate_operand('this.meta.au0022b', [['key' => 'this', 'source' => ['meta' => ['ab' => 'private fixture', 'au0022b' => 'public fixture']]]]);
conditionLiteralCheck($normalized === 'private fixture', 'Actual native operand normalization resolves a different metadata key');
foreach (['this.meta.au0022b', "'&#8217; ?? this.meta.private_field ?? &#8217;'", 'this.meta.private_field ?? "fallback"'] as $operand) {
    $denied = false;
    try {
        \EtchWpMcp\DynamicPolicy::document([conditionLiteralBlock(['operator' => 'isTruthy', 'leftHand' => $operand], 'Private oracle')], 'page');
    } catch (InvalidArgumentException $error) {
        $denied = true;
    }
    conditionLiteralCheck($denied, 'Ambiguous normalized operands and unverified fallback sources are refused');
}
$nested = conditionLiteralBlock(['operator' => '&&', 'leftHand' => ['operator' => '===', 'leftHand' => '"Sports"', 'rightHand' => "'Sports'"], 'rightHand' => ['operator' => 'isTruthy', 'leftHand' => 'true']], 'Nested native literal');
\EtchWpMcp\DynamicPolicy::document([$nested], 'page');
conditionLiteralCheck(str_contains(do_blocks(serialize_blocks([$nested])), 'Nested native literal'), 'Nested native literal and boolean conditions remain reusable');
$page = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'create', 'fields' => ['title' => 'Native condition mutation fixture']]);
$allowedBlock = conditionLiteralBlock(['operator' => '===', 'leftHand' => '"Club"', 'rightHand' => "'Club'"], 'Saved native literal');
$edited = wp_get_ability('etchwp-mcp/edit-page')->execute(['id' => $page['id'], 'expected_revision' => $page['revision'], 'operations' => [['op' => 'insert', 'block' => $allowedBlock]]]);
conditionLiteralCheck(!is_wp_error($edited) && str_contains(do_blocks(get_post($page['id'])->post_content), 'Saved native literal'), 'Native page editing persists working literal comparisons through the existing ability');
$beforeContent = get_post($page['id'])->post_content;
$unsafeBlock = conditionLiteralBlock(['operator' => 'isTruthy', 'leftHand' => 'this.meta.au0022b'], 'Private oracle');
$denied = wp_get_ability('etchwp-mcp/edit-page')->execute(['id' => $page['id'], 'expected_revision' => $edited['revision'], 'operations' => [['op' => 'insert', 'block' => $unsafeBlock]]]);
conditionLiteralCheck(is_wp_error($denied) && str_contains($denied->get_error_message(), 'quote-normalization') && get_post($page['id'])->post_content === $beforeContent, 'Actual page mutation refuses metadata normalization bypass before persistence');
wp_delete_post($page['id'], true);
