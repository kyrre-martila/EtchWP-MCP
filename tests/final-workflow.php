<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function workflowCheck(bool $ok, string $description): void
{
    if (!$ok) {
        throw new RuntimeException($description);
    }
    echo "PASS licensed workflow $description\n";
}
function workflowCall(string $name, array $input): array
{
    $result = wp_get_ability('etchwp-mcp/' . $name)->execute($input);
    if (is_wp_error($result)) {
        throw new RuntimeException($name . ': ' . $result->get_error_message());
    }
    return $result;
}
function workflowBlock(string $name, array $attrs, array $children = []): array
{
    return ['blockName' => $name, 'attrs' => $attrs, 'innerBlocks' => $children, 'innerHTML' => '', 'innerContent' => array_fill(0, count($children), null)];
}
register_post_type('e2e_team', ['public' => true, 'has_archive' => true, 'show_in_rest' => true]);
register_post_type('e2e_match', ['public' => true, 'has_archive' => true, 'show_in_rest' => true, 'supports' => ['custom-fields']]);
register_post_meta('e2e_match', 'team_id', ['single' => true, 'type' => 'integer', 'show_in_rest' => true]);
$team = wp_insert_post(['post_type' => 'e2e_team', 'post_title' => 'Club U17', 'post_status' => 'publish']);
$match = wp_insert_post(['post_type' => 'e2e_match', 'post_title' => 'Club U17 home match', 'post_status' => 'publish']);
update_post_meta($match, 'team_id', $team);
$styles = workflowCall('inspect-styles', ['collection' => 'styles', 'mode' => 'raw']);
workflowCall('manage-styles', ['collection' => 'styles', 'expected_revision' => $styles['revision'], 'operations' => [['op' => 'create', 'id' => 'e2e-card', 'fields' => ['selector' => '.e2e-card', 'css' => 'display:block; padding:var(--space-m,1rem); &:focus-visible { outline:2px solid currentColor; }']]]]);
$component = workflowCall('manage-library', ['kind' => 'components', 'action' => 'create', 'acknowledge_global_effect' => true, 'fields' => ['name' => 'Club team card', 'key' => 'E2eClubCard',
    'properties' => [['key' => 'heading', 'name' => 'Heading', 'type' => ['primitive' => 'string'], 'default' => 'Club team'], ['key' => 'permalink', 'name' => 'Link', 'type' => ['primitive' => 'object'], 'default' => ['full' => '/']]],
    'blocks' => [workflowBlock('etch/element', ['tag' => 'a', 'attributes' => ['class' => 'e2e-card', 'href' => '{props.permalink.full}'], 'styles' => ['e2e-card']], [workflowBlock('etch/text', ['content' => '{props.heading}'])])],
]]);
$read = workflowCall('inspect-dynamic', ['mode' => 'presets']);
$base = ['post_status' => 'publish', 'has_password' => false, 'posts_per_page' => 10];
workflowCall('manage-dynamic', ['expected_revision' => $read['revision'], 'acknowledge_global_effect' => true, 'operations' => [
    ['op' => 'create', 'id' => 'e2e-teams', 'fields' => ['name' => 'Teams', 'key' => 'e2eTeams', 'global' => true, 'config' => ['type' => 'wp-query', 'args' => $base + ['post_type' => 'e2e_team']]]],
    ['op' => 'create', 'id' => 'e2e-matches', 'fields' => ['name' => 'Matches', 'key' => 'e2eMatches', 'global' => true, 'config' => ['type' => 'wp-query', 'args' => $base + ['post_type' => 'e2e_match', 'meta_query' => [['key' => 'team_id', 'value' => '$teamId', 'compare' => '=']]]]]],
]]);
$tree = [workflowBlock('etch/element', ['tag' => 'main', 'attributes' => ['class' => 'grid--2']], [workflowBlock('etch/loop', ['loopId' => 'e2e-teams', 'itemId' => 'team'], [
    workflowBlock('etch/component', ['ref' => $component['id'], 'attributes' => ['heading' => '{team.title}', 'permalink' => '{team.permalink}']]),
    workflowBlock('etch/loop', ['loopId' => 'e2e-matches', 'itemId' => 'match', 'loopParams' => ['$teamId' => 'team.id']], [workflowBlock('etch/text', ['content' => '{match.title}'])]),
])])];
$page = workflowCall('manage-page', ['action' => 'create', 'fields' => ['title' => 'Club teams']]);
$edited = workflowCall('edit-page', ['id' => $page['id'], 'expected_revision' => $page['revision'], 'operations' => [['op' => 'replace', 'blocks' => $tree]]]);
$html = do_blocks(get_post($page['id'])->post_content);
workflowCheck(str_contains($html, 'Club U17') && str_contains($html, 'Club U17 home match') && str_contains($html, 'e2e-card') && str_contains($html, 'grid--2'), 'Pages, styles, ACSS classes, component props and nested relationship queries render together');
$template = workflowCall('manage-library', ['kind' => 'templates', 'action' => 'create', 'acknowledge_global_effect' => true, 'fields' => ['name' => 'Club teams archive', 'slug' => 'archive-e2e_team', 'blocks' => $tree]]);
workflowCheck(get_block_template(get_stylesheet() . '//archive-e2e_team', 'wp_template') !== null, 'Native archive template resolver sees the integrated dynamic layout');
$usage = workflowCall('inspect-library', ['kind' => 'components', 'id' => $component['id'], 'mode' => 'usage']);
workflowCheck(count($usage['items']) >= 2, 'Cross-feature component usage includes page and template consumers');
$status = workflowCall('inspect-acss', ['mode' => 'status']);
workflowCheck($status['files']['automatic.css']['exists'] && $status['files']['automatic-variables.css']['exists'], 'Framework-owned assets survive the integrated authoring workflow');
// Etch resolves metadata in its native context, independently of WordPress REST.
$private = workflowBlock('etch/condition', ['condition' => ['operator' => 'isTruthy', 'leftHand' => 'this.meta._private']], [workflowBlock('etch/text', ['content' => 'Hidden'])]);
$savedCondition = wp_get_ability('etchwp-mcp/edit-page')->execute(['id' => $page['id'], 'expected_revision' => $edited['revision'], 'operations' => [['op' => 'insert', 'block' => $private]]]);
workflowCheck(!is_wp_error($savedCondition) && str_contains(get_post($page['id'])->post_content, 'this.meta._private'), 'Native condition operands survive MCP authoring');
foreach (['subscriber', 'author', 'editor'] as $role) {
    $user = get_user_by('login', 'styles-' . $role);
    wp_set_current_user($user->ID);
    foreach (
        ['manage-library' => ['kind' => 'components', 'action' => 'create', 'acknowledge_global_effect' => true],
        'manage-dynamic' => ['expected_revision' => str_repeat('0', 64), 'operations' => [['op' => 'delete', 'id' => 'e2e-teams']], 'acknowledge_global_effect' => true],
        'manage-acss' => ['action' => 'regenerate', 'expected_revision' => str_repeat('0', 64), 'acknowledge_global_effect' => true]] as $name => $input
    ) {
        workflowCheck(is_wp_error(wp_get_ability('etchwp-mcp/' . $name)->execute($input)), 'Native global permissions deny ' . $name . ' for ' . $role);
    }
}
wp_set_current_user(1);
echo "Completed licensed full website workflow phase\n";
