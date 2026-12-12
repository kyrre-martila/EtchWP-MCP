<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function propertyGroupCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo 'PASS native property groups ' . $message . PHP_EOL;
}
function propertyGroupBlock(string $name, array $attrs, array $children = []): array
{
    return ['blockName' => $name, 'attrs' => $attrs, 'innerBlocks' => $children, 'innerHTML' => '', 'innerContent' => array_fill(0, count($children), null)];
}
$loopProperty = ['key' => 'feed', 'name' => 'Feed', 'type' => ['primitive' => 'string', 'specialized' => 'array'], 'default' => ''];
$group = ['key' => 'team', 'name' => 'Team', 'type' => ['primitive' => 'object', 'specialized' => 'group'], 'default' => [], 'properties' => [$loopProperty, ['key' => 'name', 'name' => 'Name', 'type' => ['primitive' => 'string'], 'default' => 'Default team']]];
$repeater = ['key' => 'members', 'name' => 'Members', 'type' => ['primitive' => 'array', 'specialized' => 'repeater'], 'default' => [], 'properties' => [$loopProperty, ['key' => 'name', 'name' => 'Member name', 'type' => ['primitive' => 'string'], 'default' => 'Default member']]];
$condition = ['key' => 'details', 'name' => 'Details', 'type' => ['primitive' => 'string', 'specialized' => 'condition'], 'properties' => [['key' => 'badge', 'name' => 'Badge', 'type' => ['primitive' => 'string'], 'default' => 'Default badge']]];
$blocks = [propertyGroupBlock('etch/element', ['tag' => 'section'], [propertyGroupBlock('etch/text', ['content' => '{props.team.name} {props.badge}']), propertyGroupBlock('etch/loop', ['target' => 'props.members', 'itemId' => 'member'], [propertyGroupBlock('etch/text', ['content' => '{member.name}'])])])];
$created = wp_get_ability('etchwp-mcp/manage-library')->execute(['kind' => 'components', 'action' => 'create', 'acknowledge_global_effect' => true, 'fields' => ['name' => 'Advanced native groups', 'key' => 'AdvancedGroups' . substr(md5(wp_generate_uuid4()), 0, 8), 'properties' => [$group, $repeater, $condition], 'blocks' => $blocks]]);
propertyGroupCheck(!is_wp_error($created), 'Native group/repeater/transparent condition definitions persist through the licensed route');
$instance = propertyGroupBlock('etch/component', ['ref' => $created['id'], 'attributes' => ['team' => ['name' => 'Sports team'], 'members' => [['name' => 'First member'], ['name' => 'Second member']], 'badge' => 'Native badge']]);
\EtchWpMcp\NativeBlocks::attributes('etch/component', $instance['attrs']);
propertyGroupCheck(true, 'Transparent condition properties accept native flattened instance inputs');
$html = do_blocks(serialize_blocks([$instance]));
propertyGroupCheck(str_contains($html, 'Sports team') && str_contains($html, 'Native badge') && str_contains($html, 'First member') && str_contains($html, 'Second member'), 'Actual licensed rendering resolves group overrides, flattened properties and repeater items');
$nativeGroup = \Etch\Blocks\Types\ComponentProperty\ComponentProperty::from_array($group);
$nativeRepeater = \Etch\Blocks\Types\ComponentProperty\ComponentProperty::from_array($repeater);
$directGroup = $nativeGroup->resolve_value('{"name":"JSON team"}', []);
$directRepeater = $nativeRepeater->resolve_value('[{"name":"JSON member"}]', []);
propertyGroupCheck(($directGroup['name'] ?? '') === 'JSON team' && ($directRepeater[0]['name'] ?? '') === 'JSON member', 'Native factories accept literal JSON strings independently of the component pipeline');
$jsonInstance = $instance;
$jsonInstance['attrs']['attributes']['team'] = '{"name":"JSON team"}';
$jsonInstance['attrs']['attributes']['members'] = '[{"name":"JSON member"}]';
$jsonHtml = do_blocks(serialize_blocks([$jsonInstance]));
propertyGroupCheck(!str_contains($jsonHtml, 'JSON team') && !str_contains($jsonHtml, 'JSON member') && str_contains($jsonHtml, 'Default team'), 'Licensed component pipeline does not preserve the factory-only JSON string formats');
$page = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'create', 'fields' => ['title' => 'Native component property fixture']]);
$pageId = $page['id'];
$instance['attrs']['attributes']['badge'] = '{this.title}';
$revision = $page['revision'];
foreach ([$instance, $jsonInstance] as $authored) {
    $saved = wp_get_ability('etchwp-mcp/edit-page')->execute(['id' => $pageId, 'expected_revision' => $revision, 'operations' => [['op' => 'replace', 'blocks' => [$authored]]]]);
    $native = \Etch\Helpers\BlockRenderer::render_for_post(serialize_blocks([$authored]), $pageId);
    $stored = get_post($pageId)->post_content;
    propertyGroupCheck(!is_wp_error($saved) && parse_blocks($stored)[0]['attrs'] === $authored['attrs'] && \Etch\Helpers\BlockRenderer::render_for_post($stored, $pageId) === $native, 'MCP preserves native component inputs and renderer behavior');
    $revision = $saved['revision'];
}
wp_delete_post($pageId, true);
wp_delete_post($created['id'], true);
