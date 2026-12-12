<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function conditionPairCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo 'PASS native condition pairs ' . $message . PHP_EOL;
}
$conditions = [
    ['operator' => '===', 'leftHand' => 'this.title', 'rightHand' => "'Club'"],
    ['operator' => '>', 'leftHand' => 'this.title.length()', 'rightHand' => 0],
    ['operator' => '===', 'leftHand' => 'true', 'rightHand' => true],
    ['operator' => '===', 'leftHand' => '12.5', 'rightHand' => 12.5],
    ['operator' => 'isTruthy', 'leftHand' => '"??"'],
    ['operator' => 'isFalsy', 'leftHand' => null],
    ['operator' => '&&', 'leftHand' => ['operator' => '===', 'leftHand' => '"Club"', 'rightHand' => "'Club'"], 'rightHand' => ['operator' => 'isTruthy', 'leftHand' => true]],
    ['operator' => 'isFalsy', 'leftHand' => ['operator' => 'isTruthy', 'leftHand' => false]],
];
$pairs = [];
foreach ($conditions as $condition) {
    $pair = wp_get_ability('etchwp-mcp/inspect-dynamic')->execute(['mode' => 'condition', 'condition' => $condition, 'source_post_type' => 'page']);
    conditionPairCheck(!is_wp_error($pair) && isset($pair['condition'], $pair['conditionString']), 'Native pair discovery produces validated structured and editor representations');
    \EtchWpMcp\DynamicPolicy::block('etch/condition', $pair);
    \EtchWpMcp\DynamicPolicy::document([['blockName' => 'etch/condition', 'attrs' => $pair, 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []]], 'page');
    $pairs[] = $pair;
}
file_put_contents('/tmp/native-condition-pairs.json', wp_json_encode($pairs));
$bad = $pairs[0];
$bad['conditionString'] = 'this.meta.private_field';
$denied = false;
try {
    \EtchWpMcp\DynamicPolicy::block('etch/condition', $bad);
} catch (InvalidArgumentException $error) {
    $denied = true;
}
conditionPairCheck($denied, 'Mismatched editor text cannot bypass a safe structured condition');
register_post_meta('page', 'private_field', ['type' => 'string', 'single' => true, 'show_in_rest' => false]);
$private = wp_get_ability('etchwp-mcp/inspect-dynamic')->execute(['mode' => 'condition', 'condition' => ['operator' => 'isTruthy', 'leftHand' => 'this.meta.private_field'], 'source_post_type' => 'page']);
conditionPairCheck(is_wp_error($private), 'Condition-pair generation retains actual source metadata policy');
$ambiguous = wp_get_ability('etchwp-mcp/inspect-dynamic')->execute(['mode' => 'condition', 'condition' => ['operator' => 'isTruthy', 'leftHand' => '"Club || this.meta.private_field"']]);
conditionPairCheck(is_wp_error($ambiguous), 'Native editor ambiguous literal tokens fail safely rather than changing their meaning');
$quoteTrap = wp_get_ability('etchwp-mcp/inspect-dynamic')->execute(['mode' => 'condition', 'condition' => ['operator' => 'isTruthy', 'leftHand' => "'\" ?? this.meta.private_field ?? \"'"]]);
conditionPairCheck(is_wp_error($quoteTrap), 'Canonical quoting cannot introduce a private fallback expression');
$pair = wp_get_ability('etchwp-mcp/inspect-dynamic')->execute(['mode' => 'condition', 'condition' => ['operator' => '===', 'leftHand' => true, 'rightHand' => true]]);
$page = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'create', 'fields' => ['title' => 'Canonical native condition fixture']]);
$text = ['blockName' => 'etch/text', 'attrs' => ['content' => 'Canonical visible'], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []];
$block = ['blockName' => 'etch/condition', 'attrs' => $pair, 'innerBlocks' => [$text], 'innerHTML' => '', 'innerContent' => [null]];
$edited = wp_get_ability('etchwp-mcp/edit-page')->execute(['id' => $page['id'], 'expected_revision' => $page['revision'], 'operations' => [['op' => 'insert', 'block' => $block]]]);
$stored = parse_blocks(get_post($page['id'])->post_content);
conditionPairCheck(!is_wp_error($edited) && $stored[0]['attrs']['conditionString'] === $pair['conditionString'] && str_contains(do_blocks(get_post($page['id'])->post_content), 'Canonical visible'), 'Canonical native editor/frontend pair persists and renders through page editing');
$wrongText = wp_get_ability('etchwp-mcp/edit-page')->execute(['id' => $page['id'], 'expected_revision' => $edited['revision'], 'operations' => [['op' => 'update', 'target' => [0], 'patch' => ['conditionString' => 'this.meta.private_field']]]]);
conditionPairCheck(is_wp_error($wrongText), 'Native condition text patches cannot diverge from validated structured semantics');
register_post_meta('post', 'pair_public_field', ['type' => 'string', 'single' => true, 'show_in_rest' => true]);
$sourcePair = wp_get_ability('etchwp-mcp/inspect-dynamic')->execute(['mode' => 'condition', 'source_post_type' => 'post', 'condition' => ['operator' => 'isTruthy', 'leftHand' => 'this.meta.pair_public_field']]);
conditionPairCheck(!is_wp_error($sourcePair), 'Pair inspection permits an actually registered public source field');
register_post_meta('page', 'pair_public_field', ['type' => 'string', 'single' => true, 'show_in_rest' => false]);
$wrongContext = $block;
$wrongContext['attrs'] = $sourcePair;
$crossContext = wp_get_ability('etchwp-mcp/edit-page')->execute(['id' => $page['id'], 'expected_revision' => $edited['revision'], 'operations' => [['op' => 'insert', 'block' => $wrongContext]]]);
conditionPairCheck(is_wp_error($crossContext) && str_contains($crossContext->get_error_message(), 'source post type'), 'A declared inspection source cannot bypass actual destination metadata context');
wp_delete_post($page['id'], true);
$nativePhpPair = \Etch\Utilities\ConditionResolver::parse_logical_condition_string($pairs[0]['conditionString']);
conditionPairCheck($nativePhpPair !== $pairs[0]['condition'], 'Supplied PHP condition converter differs from actual native client string semantics');
