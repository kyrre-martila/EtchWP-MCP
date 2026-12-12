<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

use EtchWpMcp\OAuth;
use EtchWpMcp\OAuthStore;

function authenticatedMcp(string $authorization, string $method, array $params = [], string $session = ''): array
{
    $headers = ['Authorization: ' . $authorization, 'Accept: application/json, text/event-stream'];
    if ($session !== '') {
        $headers[] = 'Mcp-Session-Id: ' . $session;
        $headers[] = 'MCP-Protocol-Version: 2025-11-25';
    }
    $message = ['jsonrpc' => '2.0', 'method' => $method, 'params' => (object) $params];
    if ($method !== 'notifications/initialized') {
        $message['id'] = 2;
    }
    return http(OAuth::resource(), $message, $headers, '', true);
}

function initializeAuth(string $authorization): string
{
    global $init;
    [$status, $result, $headers] = authenticatedMcp($authorization, 'initialize', $init);
    check($status === 200 && ($result['result']['serverInfo']['name'] ?? '') === 'Fixture native MCP service', 'Retain native server configuration during authenticated initialization');
    $session = $headers['mcp-session-id'] ?? '';
    [$status] = authenticatedMcp($authorization, 'notifications/initialized', [], $session);
    check($status === 202, 'Authenticated native session initializes');
    return $session;
}

function executeNative(string $authorization, string $session, string $ability, array $parameters = []): array
{
    return authenticatedMcp($authorization, 'tools/call', ['name' => 'mcp-adapter-execute-ability',
        'arguments' => ['ability_name' => $ability, 'parameters' => (object) $parameters]], $session);
}

function deniedResult(array $result): bool
{
    return isset($result['error']) || !empty($result['result']['isError']) || ($result['result']['structuredContent']['success'] ?? true) === false;
}

$bearer = 'Bearer ' . $tokens['access_token'];
$basic = 'Basic ' . base64_encode('fixture-author:' . $ap[0]);
$basicSession = initializeAuth($basic);
foreach (['tools/list' => 'tools', 'resources/list' => 'resources', 'prompts/list' => 'prompts'] as $method => $key) {
    [$status, $oauthResult] = authenticatedMcp($bearer, $method, [], $session);
    [$basicStatus, $basicResult] = authenticatedMcp($basic, $method, [], $basicSession);
    check($status === 200 && $basicStatus === 200 && isset($oauthResult['result'][$key]) && $oauthResult['result'] === $basicResult['result'], 'OAuth and Application Password discovery are equivalent: ' . $method);
    check(!str_contains(wp_json_encode($oauthResult['result']), 'private'), 'Private components do not appear in native discovery: ' . $method);
}
[$status, $nativeTools] = authenticatedMcp($bearer, 'tools/list', [], $session);
$toolNames = array_column($nativeTools['result']['tools'], 'name');
foreach (['mcp-adapter-discover-abilities', 'mcp-adapter-get-ability-info', 'mcp-adapter-execute-ability', 'third-party-read'] as $name) {
    check(in_array($name, $toolNames, true), 'Preserve native/configured tool: ' . $name);
}
foreach ([$bearer => $session, $basic => $basicSession] as $authorization => $ownSession) {
    [$status, $discovered] = authenticatedMcp($authorization, 'tools/call', ['name' => 'mcp-adapter-discover-abilities', 'arguments' => (object) []], $ownSession);
    $abilities = array_column($discovered['result']['structuredContent']['abilities'] ?? [], 'name');
    check($status === 200 && in_array('third-party/read', $abilities, true) && in_array('third-party/write', $abilities, true), 'Native discovery automatically includes third-party read and write abilities');
    foreach (array_merge(\EtchWpMcp\ReadAbilities::names(), ['etchwp-mcp/inspect-page', 'etchwp-mcp/manage-page', 'etchwp-mcp/edit-page', 'etchwp-mcp/inspect-styles', 'etchwp-mcp/manage-styles', 'etchwp-mcp/inspect-library', 'etchwp-mcp/manage-library', 'etchwp-mcp/inspect-dynamic', 'etchwp-mcp/manage-dynamic', 'etchwp-mcp/inspect-acss', 'etchwp-mcp/manage-acss', 'etchwp-mcp/inspect-cms', 'etchwp-mcp/manage-cms', 'etchwp-mcp/inspect-content', 'etchwp-mcp/manage-content', 'etchwp-mcp/inspect-media', 'etchwp-mcp/manage-media', 'etchwp-mcp/inspect-navigation', 'etchwp-mcp/manage-navigation', 'etchwp-mcp/inspect-settings', 'etchwp-mcp/manage-settings', 'etchwp-mcp/inspect-public-fields', 'etchwp-mcp/manage-public-fields', 'etchwp-mcp/inspect-users', 'etchwp-mcp/manage-users']) as $name) {
        check(in_array($name, $abilities, true), 'Discover Etch ability through native tool: ' . $name);
    }
    $etchAbilities = array_filter($abilities, static fn(string $name): bool => str_starts_with($name, 'etchwp-mcp/'));
    check(count($etchAbilities) === 28, 'Exactly 28 scoped Etch MCP abilities are exposed');
    foreach (['inspect-users', 'manage-users'] as $userAbility) {
        [$status, $deniedUser] = executeNative($authorization, $ownSession, 'etchwp-mcp/' . $userAbility);
        check($status === 200 && deniedResult($deniedUser), 'Author cannot execute user administration through either credential');
    }
    foreach (['inspect-toolbar', 'manage-toolbar', 'inspect-compression', 'manage-compression', 'get-page-structure', 'list-global-styles', 'inspect-layouts', 'manage-layouts'] as $removed) {
        check(!in_array('etchwp-mcp/' . $removed, $abilities, true), 'Removed ability is not exposed: ' . $removed);
        foreach (['mcp-adapter-get-ability-info', 'mcp-adapter-execute-ability'] as $tool) {
            [$status, $result] = authenticatedMcp($authorization, 'tools/call', ['name' => $tool,
                'arguments' => ['ability_name' => 'etchwp-mcp/' . $removed, 'parameters' => (object) []]], $ownSession);
            check($status === 200 && deniedResult($result), 'Removed ability denied via ' . $tool . ': ' . $removed);
        }
    }
    foreach (['private', 'explicit-private', 'malformed'] as $suffix) {
        $name = 'third-party/' . $suffix;
        check(!in_array($name, $abilities, true), 'Native discovery excludes non-MCP ability: ' . $name);
        foreach (['mcp-adapter-get-ability-info', 'mcp-adapter-execute-ability'] as $tool) {
            [$status, $result] = authenticatedMcp($authorization, 'tools/call', ['name' => $tool,
                'arguments' => ['ability_name' => $name, 'parameters' => (object) []]], $ownSession);
            check($status === 200 && deniedResult($result), 'Native exposure rules deny private ability via ' . $tool);
        }
    }
    [$status, $info] = authenticatedMcp($authorization, 'tools/call', ['name' => 'mcp-adapter-get-ability-info', 'arguments' => ['ability_name' => 'third-party/write']], $ownSession);
    check($status === 200 && ($info['result']['structuredContent']['name'] ?? '') === 'third-party/write', 'Native get-ability-info works');
    [$status, $read] = executeNative($authorization, $ownSession, 'third-party/read');
    check($status === 200 && ($read['result']['structuredContent']['data']['user'] ?? 0) === $apUser->ID, 'Third-party read executes as the authenticated user');
    [$status, $write] = executeNative($authorization, $ownSession, 'third-party/write', ['value' => 9, 'confirm' => true]);
    check($status === 200 && deniedResult($write) && get_option('third_party_fixture_value') === false, 'Native ability capability prevents unauthorized write');
    [$status, $resource] = authenticatedMcp($authorization, 'resources/read', ['uri' => 'fixture://site/info'], $ownSession);
    check($status === 200 && ($resource['result']['contents'][0]['text'] ?? '') === 'Fixture resource', 'Native resources execute through both authentication methods');
    [$status, $prompt] = authenticatedMcp($authorization, 'prompts/get', ['name' => 'third-party-prompt'], $ownSession);
    check($status === 200 && ($prompt['result']['messages'][0]['content']['text'] ?? '') === 'Fixture prompt', 'Native prompts execute through both authentication methods');
    [$status, $result] = authenticatedMcp($authorization, 'resources/read', ['uri' => 'fixture://private/resource'], $ownSession);
    check($status < 500 && isset($result['error']) && !isset($result['result']), 'Private resources are not exposed');
    [$status, $result] = authenticatedMcp($authorization, 'prompts/get', ['name' => 'third-party-private-prompt'], $ownSession);
    check($status < 500 && isset($result['error']) && !isset($result['result']), 'Private prompts are not exposed');
}
[$status] = http(rest_url('third-party/v1/private'), null, ['Authorization: ' . $bearer]);
check($status === 401 || $status === 403, 'OAuth does not authenticate a real third-party REST endpoint');
[$status, $privateResult] = http(rest_url('third-party/v1/private'), null, ['Authorization: ' . $basic]);
check($status === 200 && ($privateResult['user'] ?? 0) === $apUser->ID, 'Application Password retains normal WordPress REST functionality');
$otherInit = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => $init];
[$status] = http(rest_url('third-party-mcp/v1/mcp'), $otherInit, ['Authorization: ' . $bearer, 'Accept: application/json, text/event-stream'], '', true);
check($status === 401 || $status === 403, 'OAuth tokens cannot authenticate a separately registered native MCP service');
[$status, $otherResult] = http(rest_url('third-party-mcp/v1/mcp'), $otherInit, ['Authorization: ' . $basic, 'Accept: application/json, text/event-stream'], '', true);
check($status === 200 && isset($otherResult['result']), 'Another plugin MCP server remains functional with its native authentication');
$unbound = \WP\MCP\Transport\Infrastructure\SessionManager::create_session($apUser->ID, $init);
check(is_string($unbound) && $unbound !== '', 'Create a legacy native session without bridge context binding');
[$status] = authenticatedMcp($basic, 'tools/list', [], $unbound);
check($status === 401, 'Pre-upgrade unbound sessions require fresh initialization');
// The same WP user is not sufficient to borrow a session across credential types or AP UUIDs.
foreach ([[$basic, $session], [$bearer, $basicSession]] as [$authorization, $borrowedSession]) {
    [$status] = authenticatedMcp($authorization, 'tools/list', [], $borrowedSession);
    check($status === 401, 'OAuth and Application Password sessions cannot cross authentication contexts');
}
$secondAp = WP_Application_Passwords::create_new_application_password($apUser->ID, ['name' => 'Different credential']);
[$status] = authenticatedMcp('Basic ' . base64_encode('fixture-author:' . $secondAp[0]), 'tools/list', [], $basicSession);
check($status === 401, 'Distinct Application Password credentials cannot borrow sessions');
$subscriberAp = WP_Application_Passwords::create_new_application_password(get_user_by('login', 'fixture-subscriber')->ID, ['name' => 'Subscriber credential']);
[$status] = authenticatedMcp('Basic ' . base64_encode('fixture-subscriber:' . $subscriberAp[0]), 'tools/list', [], $basicSession);
check($status === 401, 'Application Password sessions cannot cross users');
WP_Application_Passwords::delete_application_password($apUser->ID, $secondAp[1]['uuid']);

// A plugin can add another ability between requests; OAuth and server configuration do not change.
update_option('third_party_fixture_future', 1);
[$status, $futureDiscovery] = authenticatedMcp($bearer, 'tools/call', ['name' => 'mcp-adapter-discover-abilities', 'arguments' => (object) []], $session);
check($status === 200 && in_array('third-party/future', array_column($futureDiscovery['result']['structuredContent']['abilities'] ?? [], 'name'), true), 'Native discovery finds a newly enabled ability on an existing connection');
[$status, $future] = executeNative($bearer, $session, 'third-party/future');
check($status === 200 && ($future['result']['structuredContent']['data']['value'] ?? '') === 'fixture-read', 'Newly registered third-party ability is available without OAuth changes');
update_option('third_party_fixture_future', 0);

$nativeAdminCookie = login('fixture-admin');
$adminCode = consent($client, $nativeAdminCookie);
[, $adminTokens] = exchange($client, $adminCode);
$adminUser = get_user_by('login', 'fixture-admin');
$adminAp = WP_Application_Passwords::create_new_application_password($adminUser->ID, ['name' => 'Write parity']);
foreach (['Bearer ' . $adminTokens['access_token'], 'Basic ' . base64_encode('fixture-admin:' . $adminAp[0])] as $authorization) {
    $adminSession = initializeAuth($authorization);
    [$status, $newPage] = executeNative($authorization, $adminSession, 'etchwp-mcp/manage-page', ['action' => 'create', 'fields' => ['title' => 'Authentication parity draft']]);
    $pageData = $newPage['result']['structuredContent']['data'] ?? [];
    check($status === 200 && ($pageData['status'] ?? '') === 'draft', 'Native MCP creates draft through both authentication methods');
    $pageId = $pageData['id'];
    [$status, $batch] = executeNative($authorization, $adminSession, 'etchwp-mcp/edit-page', [
        'id' => $pageId, 'expected_revision' => $pageData['revision'], 'operations' => [[
            'op' => 'insert', 'block' => ['blockName' => 'etch/text', 'attrs' => ['content' => 'Remote native content'],
                'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []],
        ]],
    ]);
    check($status === 200 && ($batch['result']['structuredContent']['data']['changed'] ?? false), 'Native Etch batch executes through OAuth and Application Passwords');
    [$status, $inspection] = executeNative($authorization, $adminSession, 'etchwp-mcp/inspect-page', ['id' => $pageId]);
    check($status === 200 && ($inspection['result']['structuredContent']['data']['items'][0]['block']['attrs']['content'] ?? '') === 'Remote native content', 'Native MCP inspects complete saved blocks through both credentials');
    [$status, $metadata] = executeNative($authorization, $adminSession, 'etchwp-mcp/inspect-page', ['id' => $pageId, 'mode' => 'metadata']);
    $metadataResult = $metadata['result']['structuredContent']['data'] ?? [];
    check($status === 200 && ($metadataResult['metadata']['title'] ?? '') === 'Authentication parity draft' && !isset($metadataResult['encoding']), 'Structured metadata executes through both authentication methods');
    [$status, $styles] = executeNative($authorization, $adminSession, 'etchwp-mcp/inspect-styles', ['collection' => 'stylesheets']);
    $styleRevision = $styles['result']['structuredContent']['data']['revision'] ?? '';
    check($status === 200 && strlen($styleRevision) === 64, 'Native style inspection executes through both authentication methods');
    $styleId = 'parity-' . bin2hex(random_bytes(4));
    [$status, $styleWrite] = executeNative($authorization, $adminSession, 'etchwp-mcp/manage-styles', [
        'collection' => 'stylesheets', 'expected_revision' => $styleRevision,
        'operations' => [['op' => 'create', 'id' => $styleId, 'fields' => ['name' => 'Auth parity', 'css' => '.site-parity { color:blue; }']]],
    ]);
    check($status === 200 && ($styleWrite['result']['structuredContent']['data']['changed'] ?? false), 'Native style write executes through OAuth and Application Passwords');
    [$status, $content] = executeNative($authorization, $adminSession, 'etchwp-mcp/manage-content', ['action' => 'create', 'post_type' => 'post', 'fields' => ['title' => 'CMS authentication parity draft']]);
    check($status === 200 && ($content['result']['structuredContent']['data']['changed'] ?? false), 'Native CMS content creation executes through both authentication methods');
    $contentState = $content['result']['structuredContent']['data'];
    foreach (['revision', 'revisions'] as $removedMode) {
        foreach ([['post_type' => 'post'], ['post_type' => 'post', 'id' => $contentState['id']]] as $target) {
            [$status, $removedRevision] = executeNative($authorization, $adminSession, 'etchwp-mcp/inspect-content', $target + ['mode' => $removedMode]);
            check($status === 200 && deniedResult($removedRevision), 'Removed content revision mode denied through both credentials');
        }
    }
    [$status, $removedRevision] = executeNative($authorization, $adminSession, 'etchwp-mcp/manage-content', ['post_type' => 'post', 'id' => $contentState['id'], 'action' => 'restore_revision', 'expected_revision' => $contentState['revision']]);
    check($status === 200 && deniedResult($removedRevision), 'Removed content revision restore denied through both credentials');
    [$status, $media] = executeNative($authorization, $adminSession, 'etchwp-mcp/inspect-media');
    check($status === 200 && isset($media['result']['structuredContent']['data']['items']), 'Native media discovery executes through both authentication methods');
    [$status, $mediaCapabilities] = executeNative($authorization, $adminSession, 'etchwp-mcp/inspect-media', ['mode' => 'capabilities']);
    check($status === 200 && isset($mediaCapabilities['result']['structuredContent']['data']['effective_limits']), 'Media host capabilities execute through both authentication methods');
    $parityPixel = imagecreatetruecolor(600, 600);
    ob_start();
    imagepng($parityPixel, null, 0);
    $parityPng = ob_get_clean();
    imagedestroy($parityPixel);
    check(strlen($parityPng) > 1048576, 'Remote media test exercises a real image larger than one MiB');
    [$status, $mediaTransferred] = executeNative($authorization, $adminSession, 'etchwp-mcp/manage-media', ['action' => 'upload', 'data_base64' => base64_encode($parityPng), 'filename' => 'native-auth-parity.png']);
    check($status === 200 && !deniedResult($mediaTransferred) && !empty($mediaTransferred['result']['structuredContent']['data']['id']), 'Bounded binary media transfer executes over native remote MCP with both authentication methods');
    $parityMediaId = $mediaTransferred['result']['structuredContent']['data']['id'];
    [$status, $parityImage] = executeNative($authorization, $adminSession, 'etchwp-mcp/inspect-media', ['id' => $parityMediaId, 'mode' => 'variants']);
    $parityImageState = $parityImage['result']['structuredContent']['data'] ?? [];
    check($status === 200 && !deniedResult($parityImage) && in_array('full', array_column($parityImageState['items'] ?? [], 'size'), true), 'Native responsive image variants execute through both authentication methods');
    [$status, $mediaUpdated] = executeNative($authorization, $adminSession, 'etchwp-mcp/manage-media', ['action' => 'update', 'id' => $parityMediaId, 'expected_revision' => $parityImageState['revision'], 'fields' => ['alt_text' => 'Authentication parity image']]);
    $mediaUpdateState = $mediaUpdated['result']['structuredContent']['data'] ?? [];
    check($status === 200 && !deniedResult($mediaUpdated) && !empty($mediaUpdateState['snapshot_id']), 'Native media metadata update retains recovery snapshot through both credentials');
    [$status, $mediaReadback] = executeNative($authorization, $adminSession, 'etchwp-mcp/inspect-media', ['id' => $parityMediaId]);
    check($status === 200 && ($mediaReadback['result']['structuredContent']['data']['document']['alt_text'] ?? '') === 'Authentication parity image', 'Native media metadata persists through both credentials');
    [$status, $mediaRestored] = executeNative($authorization, $adminSession, 'etchwp-mcp/manage-media', ['action' => 'restore', 'id' => $parityMediaId, 'expected_revision' => $mediaUpdateState['revision'], 'snapshot_id' => $mediaUpdateState['snapshot_id']]);
    check($status === 200 && !deniedResult($mediaRestored), 'Native media metadata recovery executes through both credentials');
    [$status, $nav] = executeNative($authorization, $adminSession, 'etchwp-mcp/manage-navigation', ['action' => 'create', 'acknowledge_global_effect' => true, 'fields' => ['name' => 'Authentication parity navigation', 'blocks' => []]]);
    check($status === 200 && ($nav['result']['structuredContent']['data']['changed'] ?? false), 'Native navigation creation executes through both authentication methods');
    $navState = $nav['result']['structuredContent']['data'];
    foreach (['duplicate', 'convert'] as $removedNavAction) {
        [$status, $removedNav] = executeNative($authorization, $adminSession, 'etchwp-mcp/manage-navigation', ['action' => $removedNavAction, 'id' => $navState['id'], 'expected_revision' => $navState['revision'], 'acknowledge_global_effect' => true]);
        check($status === 200 && deniedResult($removedNav), 'Removed navigation action denied through both credentials');
    }
    [$status, $removedNav] = executeNative($authorization, $adminSession, 'etchwp-mcp/inspect-navigation', ['id' => $navState['id'], 'mode' => 'conversion']);
    check($status === 200 && deniedResult($removedNav), 'Removed conversion mode denied through both credentials');
    [$status, $cmsUnavailable] = executeNative($authorization, $adminSession, 'etchwp-mcp/inspect-cms', ['kind' => 'post-types']);
    check($status === 200 && deniedResult($cmsUnavailable), 'Missing optional native CMS routes fail locally without breaking WordPress MCP');
    @unlink('/tmp/etchwp-lock-ready');
    $worker = proc_open([PHP_BINARY, '/tmp/lock-worker.php'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $workerPipes);
    for ($attempt = 0; $attempt < 100 && !file_exists('/tmp/etchwp-lock-ready'); ++$attempt) {
        usleep(50000);
    }
    [$status, $overlap] = executeNative($authorization, $adminSession, 'etchwp-mcp/manage-content', ['action' => 'create', 'fields' => ['title' => 'Blocked overlapping native request']]);
    check($status === 200 && deniedResult($overlap), 'Concurrent HTTP MCP mutation respects the authoring lease through both authentication methods');
    foreach ($workerPipes as $pipe) {
        fclose($pipe);
    }
    proc_close($worker);
    foreach (['edit', 'transfer-start', 'transfer-append', 'transfer-commit', 'transfer-abort', 'trash', 'configure'] as $removedMediaAction) {
        [$status, $removedMedia] = executeNative($authorization, $adminSession, 'etchwp-mcp/manage-media', ['action' => $removedMediaAction, 'id' => $parityMediaId]);
        check($status === 200 && deniedResult($removedMedia), 'Removed media action is denied through both credentials: ' . $removedMediaAction);
    }
    foreach (['image', 'transfer', 'site-usage'] as $removedMediaMode) {
        [$status, $removedMedia] = executeNative($authorization, $adminSession, 'etchwp-mcp/inspect-media', ['mode' => $removedMediaMode, 'id' => $parityMediaId]);
        check($status === 200 && deniedResult($removedMedia), 'Removed media inspection mode is denied: ' . $removedMediaMode);
    }
    [$status, $coreSettings] = executeNative($authorization, $adminSession, 'etchwp-mcp/inspect-settings', ['scope' => 'wordpress']);
    $coreState = $coreSettings['result']['structuredContent']['data'] ?? [];
    check($status === 200 && !deniedResult($coreSettings) && count($coreState['document'] ?? []) === 5 && !array_diff(array_keys($coreState['document']), ['show_on_front', 'page_on_front', 'page_for_posts', 'posts_per_page', 'permalink_structure']) && isset($coreState['document']['show_on_front']) && !isset($coreState['document']['title']) && !isset($coreState['document']['email']), 'Curated native core settings inspect through OAuth and Application Passwords');
    $frontFixture = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'HTTP core front fixture', 'post_author' => 1], true);
    check(is_int($frontFixture) && $frontFixture > 0, 'Create published HTTP front-page fixture');
    [$status, $coreWrite] = executeNative($authorization, $adminSession, 'etchwp-mcp/manage-settings', ['scope' => 'wordpress', 'action' => 'update', 'expected_revision' => $coreState['revision'], 'acknowledge_global_effect' => true, 'fields' => ['show_on_front' => 'page', 'page_on_front' => $frontFixture]]);
    $coreWritten = $coreWrite['result']['structuredContent']['data'] ?? [];
    check($status === 200 && !deniedResult($coreWrite) && !empty($coreWritten['changed']), 'Native core settings mutate through both MCP authentication methods');
    [$status, $coreRestore] = executeNative($authorization, $adminSession, 'etchwp-mcp/manage-settings', ['scope' => 'wordpress', 'action' => 'restore', 'expected_revision' => $coreWritten['revision'], 'snapshot_id' => $coreWritten['snapshot_id'], 'acknowledge_global_effect' => true]);
    check($status === 200 && !deniedResult($coreRestore), 'Native core setting recovery preserves OAuth and Application Password parity');
    wp_delete_post($frontFixture, true);
    foreach (['inspect-settings', 'manage-settings'] as $settingsAbility) {
        [$status, $removedScope] = executeNative($authorization, $adminSession, 'etchwp-mcp/' . $settingsAbility, ['scope' => 'ui']);
        check($status === 200 && deniedResult($removedScope), 'Removed UI settings scope denied through both credentials');
    }
    [$status, $removedField] = executeNative($authorization, $adminSession, 'etchwp-mcp/manage-settings', ['scope' => 'wordpress', 'action' => 'update', 'expected_revision' => $coreRestore['result']['structuredContent']['data']['revision'], 'acknowledge_global_effect' => true, 'fields' => ['title' => 'Forbidden fixture']]);
    check($status === 200 && deniedResult($removedField), 'Removed core field denied through both credentials');
    [$status, $write] = executeNative($authorization, $adminSession, 'third-party/write', ['value' => 41, 'confirm' => true]);
    // Read the actual HTTP worker's database write, rather than a stale options cache.
    wp_cache_delete('third_party_fixture_value', 'options');
    wp_cache_delete('alloptions', 'options');
    wp_cache_delete('notoptions', 'options');
    check($status === 200 && ($write['result']['structuredContent']['data']['value'] ?? 0) === 41 && (int) get_option('third_party_fixture_value') === 41, 'Permitted third-party write executes through both authentication methods');
    [$status, $write] = executeNative($authorization, $adminSession, 'third-party/write', ['value' => 99, 'confirm' => false]);
    check($status === 200 && deniedResult($write), 'Ability permission callback can reject an administrator based on input');
}
WP_Application_Passwords::delete_application_password($adminUser->ID, $adminAp[1]['uuid']);
unlink($nativeAdminCookie);

$subscriberCode = consent($client, $subscriber);
[, $subscriberTokens] = exchange($client, $subscriberCode);
$subscriberBearer = 'Bearer ' . $subscriberTokens['access_token'];
$subscriberSession = initializeAuth($subscriberBearer);
[$status, $read] = executeNative($subscriberBearer, $subscriberSession, 'third-party/read');
check($status === 200 && ($read['result']['structuredContent']['success'] ?? false), 'Subscriber can use a permitted non-Etch ability');
[$status, $etch] = executeNative($subscriberBearer, $subscriberSession, 'etchwp-mcp/get-site-info');
check($status === 200 && deniedResult($etch), 'Subscriber still cannot execute Etch abilities');

update_option('third_party_fixture_restrict_transport', 1);
foreach ([$basic, $bearer] as $authorization) {
    [$status] = authenticatedMcp($authorization, 'initialize', $init);
    check($status === 403, 'Adapter native transport capability filter applies equally to both credentials');
}
update_option('third_party_fixture_restrict_transport', 0);

require_once ABSPATH . 'wp-admin/includes/plugin.php';
deactivate_plugins('etch-fixture/etch.php');
[$status, $metadata] = http(OAuth::metadataUrl());
check($status === 200, 'WordPress OAuth service does not depend on active Etch');
[$status, $read] = executeNative($bearer, $session, 'third-party/read');
check($status === 200 && ($read['result']['structuredContent']['success'] ?? false), 'Native service continues without Etch');
check(activate_plugin('etch-fixture/etch.php') === null, 'Restore Etch fixture');

// Old narrower consents must not gain the new service scope through refresh or client reuse.
$legacyClient = $client;
$legacyClient['scope'] = 'etch:read';
$legacyClient['client_id'] = 'legacy-client';
OAuthStore::put('legacy-client', 'client', $legacyClient, time() + 600);
check(OAuth::authorization(params($legacyClient)) === null, 'Old read-only registration cannot authorize broader service access');
$legacyGrant = OAuthStore::get(OAuthStore::get($tokens['access_token'], 'access')['family'], 'grant');
$legacyGrant['scope'] = 'etch:read';
OAuthStore::put('legacy-grant', 'grant', $legacyGrant, time() + 600);
OAuthStore::put('legacy-refresh', 'refresh', ['family' => 'legacy-grant', 'client_id' => $client['client_id']], time() + 600);
[$status] = http(OAuth::endpoint('token'), ['client_id' => $client['client_id'], 'grant_type' => 'refresh_token', 'resource' => OAuth::resource(), 'refresh_token' => 'legacy-refresh']);
check($status === 400, 'Old read-only refresh grant cannot silently expand permissions');
