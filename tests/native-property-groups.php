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
$publicPreset = ['name' => 'Public fixture', 'key' => 'groupPublic', 'global' => true, 'config' => ['type' => 'wp-query', 'args' => ['post_type' => 'post', 'post_status' => 'publish', 'has_password' => false, 'posts_per_page' => 2]]];
$privatePreset = $publicPreset;
$privatePreset['key'] = 'groupPrivate';
$privatePreset['config']['args']['post_status'] = 'private';
$presets = ['group-public' => $publicPreset, 'group-private' => $privatePreset];
foreach ([[$group], [$repeater]] as $definitions) {
    $property = $definitions[0];
    $value = $property['key'] === 'team' ? ['feed' => 'group-private'] : [['feed' => 'groupPrivate']];
    $denied = false;
    try {
        \EtchWpMcp\DynamicPolicy::propertyValues($definitions, [$property['key'] => $value], 'page', [], $presets);
    } catch (InvalidArgumentException $error) {
        $denied = true;
    }
    propertyGroupCheck($denied, 'Nested local ' . $property['key'] . ' values cannot invoke a private preset');
    $property['default'] = $value;
    $denied = false;
    try {
        \EtchWpMcp\DynamicPolicy::propertyValues([$property], [], 'page', [], $presets);
    } catch (InvalidArgumentException $error) {
        $denied = true;
    }
    propertyGroupCheck($denied, 'Nested local ' . $property['key'] . ' defaults cannot bypass preset validation');
}
\EtchWpMcp\DynamicPolicy::propertyValues([$group], ['team' => ['feed' => 'group-public']], 'page', [], $presets);
propertyGroupCheck(true, 'Nested group properties retain verified public preset IDs');
\EtchWpMcp\DynamicPolicy::propertyValues([$repeater], ['members' => [['feed' => 'groupPublic']]], 'page', [], $presets);
propertyGroupCheck(true, 'Nested repeater properties retain verified public preset keys');
$blocks = [propertyGroupBlock('etch/element', ['tag' => 'section'], [propertyGroupBlock('etch/text', ['content' => '{props.team.name} {props.badge}']), propertyGroupBlock('etch/loop', ['target' => 'props.members', 'itemId' => 'member'], [propertyGroupBlock('etch/text', ['content' => '{member.name}'])])])];
$created = wp_get_ability('etchwp-mcp/manage-library')->execute(['kind' => 'components', 'action' => 'create', 'acknowledge_global_effect' => true, 'fields' => ['name' => 'Advanced native groups', 'key' => 'AdvancedGroups' . substr(md5(wp_generate_uuid4()), 0, 8), 'properties' => [$group, $repeater, $condition], 'blocks' => $blocks]]);
propertyGroupCheck(!is_wp_error($created), 'Native group/repeater/transparent condition definitions persist through the licensed route');
$instance = propertyGroupBlock('etch/component', ['ref' => $created['id'], 'attributes' => ['team' => ['name' => 'Sports team'], 'members' => [['name' => 'First member'], ['name' => 'Second member']], 'badge' => 'Native badge']]);
\EtchWpMcp\NativeBlocks::attributes('etch/component', $instance['attrs']);
propertyGroupCheck(true, 'Transparent condition properties accept native flattened instance inputs');
\EtchWpMcp\DynamicPolicy::document([$instance], 'page');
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
$deniedJson = false;
try {
    \EtchWpMcp\NativeBlocks::attributes('etch/component', $jsonInstance['attrs']);
} catch (InvalidArgumentException $error) {
    $deniedJson = true;
}
propertyGroupCheck($deniedJson, 'Bridge refuses factory-only string formats rather than claiming native frontend compatibility');
$unknown = $instance['attrs'];
$unknown['attributes']['unknown_input'] = 'value';
$denied = false;
try {
    \EtchWpMcp\NativeBlocks::attributes('etch/component', $unknown);
} catch (InvalidArgumentException $error) {
    $denied = true;
}
propertyGroupCheck($denied, 'Flattened native property support does not permit undeclared instance inputs');
$oldPresets = get_option('etch_loops', []);
update_option('etch_loops', array_replace($oldPresets, $presets));
$page = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'create', 'fields' => ['title' => 'Nested property security fixture']]);
try {
    $badInstance = $instance;
    $badInstance['attrs']['attributes']['team']['feed'] = 'groupPrivate';
    $rejected = wp_get_ability('etchwp-mcp/edit-page')->execute(['id' => $page['id'], 'expected_revision' => $page['revision'], 'operations' => [['op' => 'insert', 'block' => $badInstance]]]);
    propertyGroupCheck(is_wp_error($rejected) && str_contains($rejected->get_error_message(), 'Post loops require a public') && get_post($page['id'])->post_content === '', 'Actual native page editing rejects nested private preset instances before persistence');
    wp_update_post(wp_slash(['ID' => $page['id'], 'post_content' => serialize_blocks([$badInstance])]));
    $currentRevision = \EtchWpMcp\PageAbilities::fingerprint(get_post($page['id']));
    $reused = wp_get_ability('etchwp-mcp/edit-page')->execute(['id' => $page['id'], 'expected_revision' => $currentRevision, 'operations' => [['op' => 'insert', 'block' => propertyGroupBlock('etch/text', ['content' => 'Unrelated edit'])]]]);
    propertyGroupCheck(is_wp_error($reused) && str_contains($reused->get_error_message(), 'Post loops require a public'), 'Existing nested unsafe component references are revalidated during unrelated edits');
} finally {
    update_option('etch_loops', $oldPresets);
    wp_delete_post($page['id'], true);
}
$bounded = false;
try {
    \EtchWpMcp\DynamicPolicy::propertyValues([$repeater], ['members' => array_fill(0, 10001, [])], 'page', [], $presets);
} catch (InvalidArgumentException $error) {
    $bounded = true;
}
propertyGroupCheck($bounded, 'Nested property traversal has a shared bounded validation budget');
wp_delete_post($created['id'], true);
