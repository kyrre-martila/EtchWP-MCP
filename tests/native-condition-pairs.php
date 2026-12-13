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
    $pairs[] = $pair;
}
file_put_contents('/tmp/native-condition-pairs.json', wp_json_encode($pairs));
$raw = wp_get_ability('etchwp-mcp/inspect-dynamic')->execute(['mode' => 'condition', 'condition' => ['operator' => 'isTruthy', 'leftHand' => 'this.meta._unregistered']]);
conditionPairCheck(!is_wp_error($raw) && $raw['conditionString'] === 'this.meta._unregistered', 'Formatting preserves raw Etch operands');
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
wp_delete_post($page['id'], true);
$nativePhpPair = \Etch\Utilities\ConditionResolver::parse_logical_condition_string($pairs[0]['conditionString']);
conditionPairCheck($nativePhpPair !== $pairs[0]['condition'], 'Supplied PHP condition converter differs from actual native client string semantics');
