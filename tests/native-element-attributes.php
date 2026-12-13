<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

require '/var/www/html/wp-load.php';
wp_set_current_user(1);
$element = static fn (string $tag, array $attrs = [], array $children = []): array => [
    'blockName' => 'etch/element', 'attrs' => ['tag' => $tag, 'attributes' => $attrs],
    'innerBlocks' => $children, 'innerHTML' => '', 'innerContent' => array_fill(0, count($children), null),
];
$table = $element('table', ['aria-label' => 'Results'], [
    $element('caption', [], [$element('span', ['title' => 'Results'])]),
    $element('colgroup', [], [$element('col', ['span' => '2'])]),
    $element('thead', [], [$element('tr', [], [$element('th', ['scope' => 'col', 'colspan' => '2'])])]),
    $element('tbody', [], [$element('tr', [], [$element('td', ['headers' => 'result', 'rowspan' => '2'])])]),
    $element('tfoot', [], [$element('tr', [], [$element('td')])]),
]);
$blocks = [$table, $element('div', ['x-data' => '{}', '@click' => 'open = true', ':class' => 'active']),
    $element('iframe', ['src' => '/embedded-content', 'loading' => 'lazy'])];
$editor = new \EtchWpMcp\BlockEditor('');
$editor->apply([['op' => 'replace', 'blocks' => $blocks]]);
if ($editor->content() !== serialize_blocks($blocks)) {
    throw new RuntimeException('Native table, directive and iframe attributes must round trip.');
}
foreach (['onclick' => 'alert(1)', 'href' => 'javascript:alert(1)'] as $key => $value) {
    try {
        (new \EtchWpMcp\BlockEditor(''))->apply([['op' => 'replace', 'blocks' => [$element('a', [$key => $value])]]]);
    } catch (InvalidArgumentException $error) {
        continue;
    }
    throw new RuntimeException('Executable attribute or unsafe protocol accepted.');
}
$user = wp_insert_user(['user_login' => 'element-parity-' . wp_generate_uuid4(), 'user_pass' => wp_generate_password(), 'role' => 'author']);
wp_set_current_user($user);
try {
    (new \EtchWpMcp\BlockEditor(''))->apply([['op' => 'replace', 'blocks' => [$element('div', ['@click' => 'alert(1)'])]]]);
} catch (InvalidArgumentException $error) {
    wp_set_current_user(1);
    echo "PASS native tables and attributes, unsafe protocols and filtered framework permissions\n";
    exit;
}
throw new RuntimeException('Filtered user authored executable framework attributes.');
