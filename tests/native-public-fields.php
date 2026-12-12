<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function publicCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "PASS public fields $message\n";
}
$read = wp_get_ability('etchwp-mcp/inspect-public-fields');
$write = wp_get_ability('etchwp-mcp/manage-public-fields');
if (($argv[1] ?? '') === 'declare') {
    $cms = wp_get_ability('etchwp-mcp/inspect-cms')->execute(['kind' => 'field-groups']);
    $created = wp_get_ability('etchwp-mcp/manage-cms')->execute(['kind' => 'field-groups', 'action' => 'create', 'expected_revision' => $cms['revision'], 'acknowledge_global_effect' => true, 'fields' => ['label' => 'Public field policy', 'assigned_to' => ['op' => 'isIn', 'post_types' => ['sport_team']], 'fields' => [['key' => 'public_score', 'label' => 'Score', 'type' => 'number'], ['key' => 'public_choices', 'label' => 'Choices', 'type' => 'checkbox', 'options' => "Home : home\nAway : away"], ['key' => 'private_token', 'label' => 'Private token', 'type' => 'text']]]]);
    publicCheck(!is_wp_error($created), 'Native field group supports explicit public policy');
    $before = $read->execute([]);
    $input = ['action' => 'declare', 'expected_revision' => $before['revision'], 'acknowledge_global_effect' => true, 'fields' => ['post_type' => 'sport_team', 'key' => 'public_score']];
    $dry = $write->execute($input + ['dry_run' => true]);
    publicCheck(!is_wp_error($dry) && $read->execute([])['revision'] === $before['revision'], 'Public declaration dry run does not change policy');
    $bad = $input;
    $bad['fields']['key'] = 'private_token';
    publicCheck(is_wp_error($write->execute($bad)), 'Sensitive native field cannot be declared public');
    $bad['fields']['key'] = '_protected';
    publicCheck(is_wp_error($write->execute($bad)), 'Protected metadata cannot be declared public');
    $bad['fields']['key'] = 'missing_field';
    publicCheck(is_wp_error($write->execute($bad)), 'Undefined fields cannot be declared public');
    publicCheck(!is_wp_error($write->execute($input)), 'Administrator explicitly declares one eligible native field');
    publicCheck(is_wp_error($write->execute($input)), 'Stale public policy revisions conflict');
    $input['expected_revision'] = $read->execute([])['revision'];
    $input['fields']['key'] = 'public_choices';
    publicCheck(!is_wp_error($write->execute($input)), 'Native checkbox field supports explicit structured public declaration');
    exit;
}
if (($argv[1] ?? '') === 'verify') {
    $definitions = get_registered_meta_keys('post', 'sport_team');
    publicCheck(!empty($definitions['public_score']['show_in_rest']) && $definitions['public_score']['type'] === 'number', 'Fresh request installs native WordPress public metadata schema');
    publicCheck(($definitions['public_choices']['show_in_rest']['schema']['items']['type'] ?? null) === 'string', 'Checkbox registration exposes explicit scalar item schema');
    \EtchWpMcp\DynamicPolicy::expression('this.meta.public_choices', 'sport_team');
    publicCheck(true, 'Native checkbox array is authorized through its explicit public contract');
    $checkboxPostId = wp_insert_post(['post_type' => 'sport_team', 'post_status' => 'publish', 'post_title' => 'Public checkbox team']);
    $checkboxContentRead = wp_get_ability('etchwp-mcp/inspect-content');
    $checkboxBefore = $checkboxContentRead->execute(['post_type' => 'sport_team', 'id' => $checkboxPostId]);
    $checkboxSaved = wp_get_ability('etchwp-mcp/manage-content')->execute(['post_type' => 'sport_team', 'id' => $checkboxPostId, 'action' => 'values', 'expected_revision' => $checkboxBefore['revision'], 'values' => ['public_choices' => ['home', 'away']]]);
    publicCheck(!is_wp_error($checkboxSaved) && get_post_meta($checkboxPostId, 'public_choices', true) === ['home', 'away'], 'Native checkbox persistence preserves its registered array representation');
    $checkboxEditor = new \EtchWpMcp\BlockEditor('');
    $checkboxEditor->apply([['op' => 'replace', 'blocks' => [['blockName' => 'etch/text', 'attrs' => ['content' => '{this.meta.public_choices.toString()}'], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []]]]]);
    wp_update_post(['ID' => $checkboxPostId, 'post_content' => wp_slash($checkboxEditor->content())]);
    $checkboxHtml = \Etch\Helpers\BlockRenderer::render_for_post(get_post($checkboxPostId)->post_content, $checkboxPostId);
    publicCheck(str_contains($checkboxHtml, 'home') && str_contains($checkboxHtml, 'away'), 'Licensed renderer resolves explicitly public native checkbox arrays');

    $diagnostics = $read->execute([]);
    publicCheck(!empty($diagnostics['registration_status']['sport_team:public_choices']['active']), 'Policy inspection reports actual active registration');
    publicCheck(!isset($definitions['private_token']), 'Undeclared private field remains inaccessible');
    \EtchWpMcp\DynamicPolicy::expression('this.meta.public_score', 'sport_team');
    publicCheck(true, 'Declared field is authorized in its actual dynamic source context');
    register_post_meta('sport_match', 'public_score', ['type' => 'number', 'single' => true, 'show_in_rest' => false]);
    try {
        \EtchWpMcp\DynamicPolicy::expression('this.meta.public_score', 'sport_match');
        publicCheck(false, 'Other post type cannot reuse declaration');
    } catch (InvalidArgumentException $error) {
        publicCheck(true, 'Public declarations remain post-type scoped');
    }
    $post = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Declaration reference', 'post_content' => '{this.meta.public_score}']);
    $state = $read->execute([]);
    $input = ['action' => 'revoke', 'expected_revision' => $state['revision'], 'acknowledge_global_effect' => true, 'fields' => ['post_type' => 'sport_team', 'key' => 'public_score']];
    publicCheck(is_wp_error($write->execute($input)), 'Saved dynamic references protect public policy revocation');
    wp_delete_post($post, true);
    publicCheck(!is_wp_error($write->execute($input)), 'Unused public-field declaration can be revoked explicitly');
    register_post_meta('sport_team', 'public_choices', ['type' => 'object', 'single' => true, 'show_in_rest' => false]);
    \EtchWpMcp\PublicFields::registerMetadata();
    $changedProvider = $read->execute([]);
    publicCheck(empty($changedProvider['registration_status']['sport_team:public_choices']['active']) && get_registered_meta_keys('post', 'sport_team')['public_choices']['type'] === 'object', 'Changed provider registration retains ownership and reports inactive bridge contract');
    wp_set_current_user(0);
    publicCheck(is_wp_error($write->execute($input)), 'Anonymous users cannot change public policy');
    exit;
}
publicCheck(!isset(get_registered_meta_keys('post', 'sport_team')['public_score']), 'Fresh request honors explicit revocation');
