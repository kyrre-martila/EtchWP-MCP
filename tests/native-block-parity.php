<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function settingsCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "PASS native settings $message\n";
}
$page = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'create', 'fields' => ['title' => 'Native block parity']]);
$block = static fn($name, $attrs, $children = []): array => ['blockName' => $name, 'attrs' => $attrs, 'innerBlocks' => $children, 'innerHTML' => '', 'innerContent' => array_fill(0, count($children), null)];
$tree = [$block('etch/dynamic-element', ['tag' => 'article', 'attributes' => ['class' => 'native-dynamic-element']], [$block('etch/text', ['content' => 'Native dynamic element'])]), $block('etch/raw-html', ['content' => '<strong>Native safe raw HTML</strong>', 'unsafe' => ''])];
$edit = wp_get_ability('etchwp-mcp/edit-page');
$saved = $edit->execute(['id' => $page['id'], 'expected_revision' => $page['revision'], 'operations' => [['op' => 'replace', 'blocks' => $tree]]]);
settingsCheck(!is_wp_error($saved), 'Native dynamic-element and safe raw-HTML blocks persist through page editing');
$html = do_blocks(get_post($page['id'])->post_content);
settingsCheck(str_contains($html, 'Native dynamic element') && str_contains($html, '<strong>Native safe raw HTML</strong>'), 'Licensed native renderers render new block families');
foreach ([['content' => '<script>alert(1)</script>'], ['content' => '<img src="https://example.com/image.png" onerror="alert(1)">'], ['content' => '<!-- wp:html -->'], ['content' => '<strong>Unsafe flag</strong>', 'unsafe' => 'true']] as $attrs) {
    $denied = $edit->execute(['id' => $page['id'], 'expected_revision' => $saved['revision'], 'operations' => [['op' => 'replace', 'blocks' => [$block('etch/raw-html', $attrs)]]]]);
    settingsCheck(is_wp_error($denied), 'Unsafe raw HTML authoring is rejected before native persistence');
}
$denied = $edit->execute(['id' => $page['id'], 'expected_revision' => $saved['revision'], 'operations' => [['op' => 'replace', 'blocks' => [$block('etch/dynamic-element', ['tag' => 'script'])]]]]);
settingsCheck(is_wp_error($denied), 'Dynamic element authoring retains safe tag restrictions');

$styleRead = wp_get_ability('etchwp-mcp/inspect-styles');
$styleWrite = wp_get_ability('etchwp-mcp/manage-styles');
$styleState = $styleRead->execute(['collection' => 'styles']);
$styleMade = $styleWrite->execute(['collection' => 'styles', 'expected_revision' => $styleState['revision'], 'operations' => [['op' => 'create', 'id' => 'raw-html-reference-guard', 'fields' => ['selector' => '.raw-html-reference-guard:hover', 'css' => 'color: red;']]]]);
settingsCheck(!is_wp_error($styleMade), 'Native pseudo style fixture persists');
$rawReferenceId = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_content' => wp_slash(serialize_blocks([$block('etch/raw-html', ['content' => '<span class="raw-html-reference-guard">Reference</span>', 'unsafe' => ''])]))]);
$styleUsage = $styleRead->execute(['collection' => 'styles', 'mode' => 'usage', 'id' => 'raw-html-reference-guard']);
settingsCheck(!is_wp_error($styleUsage) && str_contains(wp_json_encode($styleUsage), 'confirmed'), 'Raw HTML native content protects pseudo-selector style references');
$styleState = $styleRead->execute(['collection' => 'styles']);
$styleDelete = $styleWrite->execute(['collection' => 'styles', 'expected_revision' => $styleState['revision'], 'operations' => [['op' => 'delete', 'id' => 'raw-html-reference-guard', 'acknowledge_global_effect' => true, 'acknowledge_uncertain_references' => true]]]);
settingsCheck(is_wp_error($styleDelete), 'Acknowledgement cannot delete confirmed raw HTML style references');

$svgAuthor = wp_insert_user(['user_login' => 'svg-author-' . wp_generate_uuid4(), 'user_pass' => wp_generate_password(), 'role' => 'author']);
wp_set_current_user($svgAuthor);
$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><defs><linearGradient id="native-gradient"><stop offset="0" stop-color="red"/></linearGradient></defs><circle cx="5" cy="5" r="4" fill="url(#native-gradient)" onload="alert(1)"/></svg>';
$svgBlock = $block('etch/svg', ['tag' => 'svg', 'attributes' => ['src' => 'data:image/svg+xml;base64,' . base64_encode($svg), 'aria-hidden' => 'true']]);
$svgInput = ['action' => 'create', 'fields' => ['title' => 'Native author SVG', 'blocks' => [$svgBlock]]];
$nativeSvg = new WP_REST_Request('POST', '/wp/v2/posts');
$nativeSvg->set_param('title', 'Native filtered SVG fixture');
$nativeSvg->set_param('content', serialize_blocks([$svgBlock]));
$nativeFiltered = rest_do_request($nativeSvg);
$nativeSvgId = $nativeFiltered->get_data()['id'] ?? 0;
$nativeSvgContent = $nativeSvgId ? get_post($nativeSvgId)->post_content : '';
settingsCheck(!current_user_can('unfiltered_html') && !$nativeFiltered->is_error() && !str_contains($nativeSvgContent, 'data:image/svg+xml;base64,') && is_wp_error(wp_get_ability('etchwp-mcp/manage-content')->execute($svgInput)), 'WordPress strips inline SVG data URIs for filtered authors and MCP detects that before saving');
wp_set_current_user(1);
$svgSaved = wp_get_ability('etchwp-mcp/manage-content')->execute($svgInput);
settingsCheck(!is_wp_error($svgSaved), 'Native editor preserves the inline SVG source with unfiltered_html');
$svgOutput = do_blocks(get_post($svgSaved['id'])->post_content);
settingsCheck(str_contains($svgOutput, 'linearGradient') && !str_contains($svgOutput, 'onload'), 'Etch preserves native gradient markup and removes SVG event handlers');
$svgBlock['attrs']['attributes']['title'] = '$1';
$unsafeWrapper = wp_get_ability('etchwp-mcp/manage-content')->execute(['action' => 'create', 'fields' => ['title' => 'Unsafe SVG wrapper', 'blocks' => [$svgBlock]]]);
settingsCheck(is_wp_error($unsafeWrapper), 'SVG wrapper values cannot escape the native replacement string');
wp_set_current_user(1);

$settingService = \Etch\Services\SettingsService::get_instance();
$previousUnsafe = $settingService->get_setting('allow_raw_html_unsafe_usage');
$settingService->set_setting('allow_raw_html_unsafe_usage', true);
try {
    $rawExecutable = $block('etch/raw-html', ['content' => '<script>window.syntheticRawFixture = true;</script>', 'unsafe' => 'true']);
    $input = ['action' => 'create', 'fields' => ['title' => 'Native raw HTML fixture', 'blocks' => [$rawExecutable]]];
    $rawSaved = wp_get_ability('etchwp-mcp/manage-content')->execute($input);
    settingsCheck(!is_wp_error($rawSaved) && str_contains(do_blocks(get_post($rawSaved['id'])->post_content), 'window.syntheticRawFixture'), 'An authorized user can author raw executable HTML when the native site setting allows it');
    wp_set_current_user($svgAuthor);
    settingsCheck(is_wp_error(wp_get_ability('etchwp-mcp/manage-content')->execute($input)), 'Native unsafe raw HTML remains unavailable to a filtered author');
} finally {
    wp_set_current_user(1);
    $settingService->set_setting('allow_raw_html_unsafe_usage', $previousUnsafe);
}


// Native navigation control blocks are transparent in the rendered HTML.
$element = static fn ($tag, $attrs = [], $children = []) => $block('etch/element', ['tag' => $tag, 'attributes' => $attrs], $children);
$arrow = $element('svg', ['xmlns' => 'http://www.w3.org/2000/svg', 'viewBox' => '0 0 24 24'], [$element('path', ['d' => 'M4 8 L12 16 L20 8'])]);
$condition = static fn ($children) => $block('etch/condition', ['condition' => ['leftHand' => 'item.children', 'operator' => 'isTruthy', 'rightHand' => null], 'conditionString' => 'item.children'], $children);
$navigation = $element('ul', [], [$block('etch/loop', ['target' => 'props.basicNav', 'itemId' => 'item'], [$condition([$element('li', [], [$element('button', ['type' => 'button'], [$arrow]), $element('ul', [], [$element('li', [], [$element('a', ['href' => '/teams/'], [$block('etch/text', ['content' => 'Teams'])])])])])])])]);
$navPage = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'create', 'fields' => ['title' => 'Native navigation hierarchy']]);
$navInput = ['id' => $navPage['id'], 'expected_revision' => $navPage['revision'], 'operations' => [['op' => 'replace', 'blocks' => [$navigation]]]];
$navSaved = $edit->execute($navInput);
settingsCheck(!is_wp_error($navSaved), 'Native navigation accepts loop, condition and SVG arrow hierarchy');
$invalidNavigation = [
    $element('ul', [], [$condition([$element('div')])]),
    $element('button', [], [$condition([$element('a', ['href' => '/teams/'])])]),
    $element('svg', ['xmlns' => 'https://example.com/invalid']),
    $element('svg', ['xmlns' => 'http://www.w3.org/2000/svg', 'onload' => 'alert(1)']),
];
foreach ($invalidNavigation as $invalidNav) {
    $navInput['expected_revision'] = $navSaved['revision'];
    $navInput['operations'][0]['blocks'] = [$invalidNav];
    settingsCheck(is_wp_error($edit->execute($navInput)), 'Invalid navigation hierarchy or SVG attribute remains rejected');
}
