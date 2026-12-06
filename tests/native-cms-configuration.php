<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function cmsConfigCheck(bool $ok, string $description): void
{
    if (!$ok) {
        throw new RuntimeException($description);
    }
    echo 'PASS native CMS configuration ' . $description . PHP_EOL;
}
function cmsConfigCall(string $ability, array $input): array
{
    $result = wp_get_ability('etchwp-mcp/' . $ability)->execute($input);
    if (is_wp_error($result)) {
        throw new RuntimeException($result->get_error_message() . ' ' . wp_json_encode($result->get_error_data()));
    }
    return $result;
}
function cmsConfigManage(array $input): array
{
    $state = cmsConfigCall('inspect-cms', ['kind' => $input['kind']]);
    return cmsConfigCall('manage-cms', $input + ['expected_revision' => $state['revision'], 'acknowledge_global_effect' => true]);
}
if (($argv[1] ?? '') === 'definitions') {
    $cmsType = '1club_' . substr(md5(wp_generate_uuid4()), 0, 8);
    $cmsTaxonomy = 'internal_' . substr(md5(wp_generate_uuid4()), 0, 8);
    $cmsDefinition = ['label' => 'Internal teams', 'labels' => ['name' => 'Internal teams', 'singular_name' => 'Internal team'], 'public' => false, 'publicly_queryable' => false, 'exclude_from_search' => true, 'show_ui' => true, 'show_in_menu' => 'edit.php', 'show_in_admin_bar' => false, 'show_in_rest' => true, 'rest_namespace' => 'club-cms/v1', 'rest_base' => $cmsType, 'menu_position' => 27, 'can_export' => true, 'delete_with_user' => false, 'query_var' => false, 'supports' => ['title', 'editor', 'custom-fields', 'revisions', 'comments', 'trackbacks', 'post-formats', 'autosave', 'author'], 'taxonomies' => ['category'], 'rewrite' => ['slug' => 'clubs/internal-teams', 'with_front' => false, 'feeds' => false, 'pages' => true, 'ep_mask' => EP_PERMALINK]];
    $cmsCreated = cmsConfigManage(['kind' => 'post-types', 'action' => 'create', 'key' => $cmsType, 'fields' => $cmsDefinition]);
    cmsConfigCheck(get_option('etch_cpts')[$cmsType]['rest_namespace'] === 'club-cms/v1', 'Native non-public CPT stores verified flags, features, nested rewrite and custom REST namespace');
    $cmsRaw = get_option('etch_cpts');
    $cmsRaw[$cmsType]['rewrite']['future_native_flag'] = 'preserve';
    $cmsRaw[$cmsType]['labels']['future_native_label'] = 'Preserve future label';
    update_option('etch_cpts', $cmsRaw);
    $cmsUpdated = cmsConfigManage(['kind' => 'post-types', 'action' => 'update', 'key' => $cmsType, 'fields' => ['labels' => ['name' => 'Updated internal teams'], 'rewrite' => ['feeds' => true]]]);
    $cmsActual = get_option('etch_cpts')[$cmsType];
    cmsConfigCheck($cmsActual['labels']['singular_name'] === 'Internal team' && $cmsActual['labels']['future_native_label'] === 'Preserve future label' && !$cmsActual['rewrite']['with_front'] && $cmsActual['rewrite']['future_native_flag'] === 'preserve', 'Targeted nested CPT patches preserve unrelated known and unknown data');
    cmsConfigManage(['kind' => 'post-types', 'action' => 'restore', 'key' => $cmsType, 'snapshot_id' => $cmsUpdated['snapshot_id']]);
    cmsConfigCheck(get_option('etch_cpts')[$cmsType]['labels']['name'] === 'Internal teams' && !get_option('etch_cpts')[$cmsType]['rewrite']['feeds'], 'Native snapshot recovery restores nested settings without dropping unknown fields');
    $cmsState = cmsConfigCall('inspect-cms', ['kind' => 'post-types']);
    foreach ([['rest_namespace' => 'mcp', 'rest_base' => 'mcp-adapter-default-server'], ['rest_namespace' => 'wp/v2', 'rest_base' => 'settings'], ['rest_namespace' => 'club-cms/v1', 'rest_base' => $cmsType]] as $cmsBadRoute) {
        $cmsConflict = wp_get_ability('etchwp-mcp/manage-cms')->execute(['kind' => 'post-types', 'action' => 'create', 'key' => 'clash_' . substr(md5(wp_generate_uuid4()), 0, 8), 'fields' => array_replace($cmsDefinition, $cmsBadRoute), 'expected_revision' => $cmsState['revision'], 'acknowledge_global_effect' => true]);
        cmsConfigCheck(is_wp_error($cmsConflict), 'Native service, registered and pending REST collection collisions are rejected');
    }
    $cmsFalseRest = wp_get_ability('etchwp-mcp/manage-cms')->execute(['kind' => 'post-types', 'action' => 'update', 'key' => $cmsType, 'fields' => ['show_in_rest' => false], 'expected_revision' => $cmsState['revision'], 'acknowledge_global_effect' => true]);
    cmsConfigCheck(is_wp_error($cmsFalseRest), 'Etch-forced REST registration cannot be falsely reported as disabled');
    \Etch\Services\ContentTypeService::get_instance()->register_post_types();
    $cmsTax = cmsConfigManage(['kind' => 'taxonomies', 'action' => 'create', 'key' => $cmsTaxonomy, 'fields' => ['args' => ['labels' => ['pluralName' => 'Internal divisions', 'singularName' => 'Internal division'], 'public' => false, 'showInRest' => true, 'showUi' => true], 'object_types' => [$cmsType]]]);
    cmsConfigManage(['kind' => 'taxonomies', 'action' => 'update', 'key' => $cmsTaxonomy, 'fields' => ['args' => ['labels' => ['singularName' => 'Club division'], 'showUi' => false]]]);
    cmsConfigCheck(get_option('etch_taxonomies')[$cmsTaxonomy]['args']['labels']['pluralName'] === 'Internal divisions' && get_option('etch_taxonomies')[$cmsTaxonomy]['args']['labels']['singularName'] === 'Club division', 'Taxonomy nested patches preserve native required labels and other flags');
    $cmsGroup = cmsConfigManage(['kind' => 'field-groups', 'action' => 'create', 'fields' => ['label' => 'Private team data', 'assigned_to' => ['op' => 'isIn', 'post_types' => [$cmsType]], 'fields' => [['key' => 'score_' . $cmsType, 'label' => 'Internal score', 'type' => 'number', 'required' => false]]]]);
    $cmsGroupState = cmsConfigCall('inspect-cms', ['kind' => 'field-groups']);
    $cmsBadRequired = wp_get_ability('etchwp-mcp/manage-cms')->execute(['kind' => 'field-groups', 'action' => 'update', 'key' => $cmsGroup['key'], 'expected_revision' => $cmsGroupState['revision'], 'acknowledge_global_effect' => true, 'fields' => ['fields' => [['key' => 'score_' . $cmsType, 'label' => 'Internal score', 'type' => 'number', 'required' => 'false']]]]);
    cmsConfigCheck(is_wp_error($cmsBadRequired), 'Native required flags reject truthy strings before persistence');
    $cmsRawGroups = get_option('etch_cfs');
    $cmsRawGroups[$cmsGroup['key']]['fields'][0]['future_native_ui'] = ['css' => '.native-field { color: red; }'];
    update_option('etch_cfs', $cmsRawGroups);
    cmsConfigManage(['kind' => 'field-groups', 'action' => 'update', 'key' => $cmsGroup['key'], 'fields' => ['fields' => [['key' => 'score_' . $cmsType, 'label' => 'Updated internal score', 'type' => 'number', 'required' => false]]]]);
    cmsConfigCheck(get_option('etch_cfs')[$cmsGroup['key']]['fields'][0]['future_native_ui'] === ['css' => '.native-field { color: red; }'], 'Native field edits preserve opaque unknown field properties without interpreting them');
    $numericGroupId = '1234567';
    $numericGroups = get_option('etch_cfs');
    $numericGroups[$numericGroupId] = ['label' => 'Native numeric identifier', 'assigned_to' => ['op' => 'isIn', 'post_types' => ['post']], 'fields' => []];
    update_option('etch_cfs', $numericGroups);
    $numericUpdated = cmsConfigManage(['kind' => 'field-groups', 'action' => 'update', 'key' => $numericGroupId, 'fields' => ['label' => 'Updated numeric identifier']]);
    cmsConfigCheck(get_option('etch_cfs')[$numericGroupId]['label'] === 'Updated numeric identifier', 'Native digit-only group IDs retain identity during unrelated-data verification');
    cmsConfigManage(['kind' => 'field-groups', 'action' => 'restore', 'key' => $numericGroupId, 'snapshot_id' => $numericUpdated['snapshot_id']]);
    cmsConfigCheck(get_option('etch_cfs')[$numericGroupId]['label'] === 'Native numeric identifier', 'Native digit-only group identifiers survive original-ID snapshot recovery');
    cmsConfigManage(['kind' => 'field-groups', 'action' => 'delete', 'key' => $numericGroupId]);
    cmsConfigCheck(!isset(get_option('etch_cfs')[$numericGroupId]), 'Unused numeric native group IDs support native deletion');
    update_option('etchwp_test_cms_configuration', ['post_type' => $cmsType, 'taxonomy' => $cmsTaxonomy, 'group' => $cmsGroup['key']]);
    echo 'Completed CMS configuration definitions' . PHP_EOL;
    exit;
}
$cmsSchema = cmsConfigCall('inspect-cms', ['kind' => 'post-types', 'mode' => 'schema']);
cmsConfigCheck(in_array('rest_namespace', $cmsSchema['registration_args'], true) && in_array('query_var', $cmsSchema['registration_args'], true), 'Native CMS schema discovery exposes supported configuration without inventing runtime fields');
$cmsFixture = get_option('etchwp_test_cms_configuration');
$cmsType = $cmsFixture['post_type'];
$cmsTaxonomy = $cmsFixture['taxonomy'];
$cmsRuntime = get_post_type_object($cmsType);
cmsConfigCheck($cmsRuntime && !$cmsRuntime->public && $cmsRuntime->show_in_rest && $cmsRuntime->rest_namespace === 'club-cms/v1' && $cmsRuntime->menu_position === 27 && post_type_supports($cmsType, 'comments') && in_array($cmsType, get_taxonomy($cmsTaxonomy)->object_type, true), 'Fresh licensed native registration applies private flags, features, namespaces and taxonomy relationships');
$cmsPrivate = cmsConfigCall('manage-content', ['post_type' => $cmsType, 'action' => 'create', 'fields' => ['title' => 'Private backend team', 'status' => 'private']]);
$cmsPrivateValues = cmsConfigCall('manage-content', ['post_type' => $cmsType, 'action' => 'values', 'id' => $cmsPrivate['id'], 'expected_revision' => $cmsPrivate['revision'], 'values' => ['score_' . $cmsType => 42]]);
cmsConfigCheck(get_post_status($cmsPrivate['id']) === 'private' && (float) get_post_meta($cmsPrivate['id'], 'score_' . $cmsType, true) === 42.0, 'Non-public registered types support native private content and field-value authoring');
$cmsTermName = 'Internal junior division ' . wp_generate_uuid4();
$cmsTerm = cmsConfigCall('manage-content', ['taxonomy' => $cmsTaxonomy, 'action' => 'create', 'fields' => ['name' => $cmsTermName]]);
cmsConfigCheck(get_term($cmsTerm['id'], $cmsTaxonomy)->name === $cmsTermName, 'Private native taxonomy terms use their verified WordPress REST controller and capabilities');
$cmsPublicFields = wp_get_ability('etchwp-mcp/inspect-public-fields')->execute([]);
$cmsPublicDenied = wp_get_ability('etchwp-mcp/manage-public-fields')->execute(['action' => 'declare', 'expected_revision' => $cmsPublicFields['revision'], 'acknowledge_global_effect' => true, 'fields' => ['post_type' => $cmsType, 'key' => 'score_' . $cmsType]]);
cmsConfigCheck(is_wp_error($cmsPublicDenied), 'Private-type backend authoring does not automatically authorize public dynamic metadata');
$cmsPublished = cmsConfigCall('manage-content', ['post_type' => $cmsType, 'action' => 'create', 'fields' => ['title' => 'Explicit REST publication fixture', 'status' => 'publish']]);
wp_set_current_user(0);
$cmsPrivateRead = rest_do_request(new WP_REST_Request('GET', '/club-cms/v1/' . $cmsType . '/' . $cmsPrivate['id']));
$cmsPublicRead = rest_do_request(new WP_REST_Request('GET', '/club-cms/v1/' . $cmsType . '/' . $cmsPublished['id']));
cmsConfigCheck($cmsPrivateRead->get_status() >= 400 && $cmsPublicRead->get_status() === 200, 'Actual native REST visibility follows private/publish status independently of the public CPT flag');
cmsConfigCheck(is_wp_error(wp_get_ability('etchwp-mcp/inspect-content')->execute(['post_type' => $cmsType, 'id' => $cmsPrivate['id']])), 'Anonymous backend content inspection remains denied');
wp_set_current_user(1);
foreach (['attachment', 'wp_block', 'wp_template', 'wp_navigation'] as $cmsReserved) {
    $cmsReservedRead = wp_get_ability('etchwp-mcp/inspect-content')->execute(['post_type' => $cmsReserved]);
    cmsConfigCheck(is_wp_error($cmsReservedRead) && str_contains($cmsReservedRead->get_error_message(), 'dedicated'), 'Generic content cannot bypass the dedicated resource protections: ' . $cmsReserved);
}
$cmsPublicKey = 'cms_score_' . substr(md5(wp_generate_uuid4()), 0, 8);
$cmsPublicGroup = cmsConfigManage(['kind' => 'field-groups', 'action' => 'create', 'fields' => ['label' => 'Public contract lifecycle', 'assigned_to' => ['op' => 'isIn', 'post_types' => ['post']], 'fields' => [['key' => $cmsPublicKey, 'label' => 'Public score', 'type' => 'number']]]]);
$cmsDeclarationState = cmsConfigCall('inspect-public-fields', []);
cmsConfigCall('manage-public-fields', ['action' => 'declare', 'expected_revision' => $cmsDeclarationState['revision'], 'acknowledge_global_effect' => true, 'fields' => ['post_type' => 'post', 'key' => $cmsPublicKey]]);
\EtchWpMcp\PublicFields::registerMetadata();
$cmsPublicGroupState = cmsConfigCall('inspect-cms', ['kind' => 'field-groups']);
foreach ([['action' => 'update', 'fields' => ['assigned_to' => ['op' => 'isIn', 'post_types' => ['page']]]], ['action' => 'delete']] as $cmsPolicyChange) {
    $cmsPolicyDenied = wp_get_ability('etchwp-mcp/manage-cms')->execute($cmsPolicyChange + ['kind' => 'field-groups', 'key' => $cmsPublicGroup['key'], 'expected_revision' => $cmsPublicGroupState['revision'], 'acknowledge_global_effect' => true]);
    cmsConfigCheck(is_wp_error($cmsPolicyDenied) && str_contains($cmsPolicyDenied->get_error_message(), 'public metadata contract'), 'Assignment/deletion cannot implicitly invalidate an active public field declaration');
}
$cmsAmbiguous = wp_get_ability('etchwp-mcp/manage-cms')->execute(['kind' => 'field-groups', 'action' => 'create', 'expected_revision' => $cmsPublicGroupState['revision'], 'acknowledge_global_effect' => true, 'fields' => ['label' => 'Ambiguous public field', 'assigned_to' => ['op' => 'isIn', 'post_types' => ['post']], 'fields' => [['key' => $cmsPublicKey, 'label' => 'Duplicate public score', 'type' => 'number']]]]);
cmsConfigCheck(is_wp_error($cmsAmbiguous) && str_contains($cmsAmbiguous->get_error_message(), 'public metadata contract'), 'New overlapping native groups cannot silently make a declared public field ambiguous');
$cmsDefinitionState = cmsConfigCall('inspect-cms', ['kind' => 'post-types']);
$cmsEffects = cmsConfigCall('manage-cms', ['kind' => 'post-types', 'key' => $cmsType, 'action' => 'update', 'expected_revision' => $cmsDefinitionState['revision'], 'acknowledge_global_effect' => true, 'dry_run' => true, 'fields' => ['label' => 'Reviewed internal teams']]);
cmsConfigCheck($cmsEffects['effects']['existing_records'] >= 2 && $cmsEffects['effects']['publish_status_records'] >= 1 && str_contains($cmsEffects['effects']['visibility'], 'private/draft'), 'Dry-run summaries report actually affected records and native REST visibility semantics');
echo 'Completed native CMS configuration phase' . PHP_EOL;
