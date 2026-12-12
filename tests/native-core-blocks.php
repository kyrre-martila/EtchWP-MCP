<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function coreCheck(bool $ok, string $description): void
{
    if (!$ok) {
        throw new RuntimeException($description);
    }
    echo 'PASS native core blocks ' . $description . PHP_EOL;
}
function coreContentCall(array $input): array
{
    $result = wp_get_ability('etchwp-mcp/manage-content')->execute($input);
    if (is_wp_error($result)) {
        throw new RuntimeException($result->get_error_message() . ' ' . wp_json_encode($result->get_error_data()));
    }
    return $result;
}
$corePreservation = "Before freeform\n<!-- wp:vendor/opaque {\"unknown\":true} -->Unchanged opaque HTML<!-- /wp:vendor/opaque -->After freeform\n";
$corePreservationEditor = new \EtchWpMcp\BlockEditor($corePreservation);
$corePreservationEditor->apply([['op' => 'insert', 'block' => parse_blocks('<!-- wp:paragraph --><p>Added presentation content</p><!-- /wp:paragraph -->')[0]]]);
coreCheck(str_starts_with($corePreservationEditor->content(), $corePreservation), 'Core presentation validation preserves freeform null-name nodes and unknown native blocks');
$coreCatalogue = wp_get_ability('etchwp-mcp/inspect-content')->execute(['mode' => 'block-types']);
coreCheck(!is_wp_error($coreCatalogue) && in_array('core/post-template', array_column($coreCatalogue['items'], 'name'), true) && isset($coreCatalogue['items'][0]['attributes']), 'Content discovery includes the native post template and block schemas');
$coreCases = [
    'paragraph' => '<p>Club news</p>',
    'heading' => '<h2 class="wp-block-heading">Club heading</h2>',
    'list' => '<ul class="wp-block-list"><!-- wp:list-item --><li>Team one</li><!-- /wp:list-item --></ul>',
    'list-item' => '<li>Team one</li>',
    'quote' => '<blockquote class="wp-block-quote"><!-- wp:paragraph --><p>Club quote</p><!-- /wp:paragraph --></blockquote>',
    'pullquote' => '<figure class="wp-block-pullquote"><blockquote><p>Club pullquote</p><cite>Coach</cite></blockquote></figure>',
    'preformatted' => '<pre class="wp-block-preformatted">Club preformatted</pre>',
    'code' => '<pre class="wp-block-code"><code>const team = {"score": 3};</code></pre>',
    'verse' => '<pre class="wp-block-verse">Club verse</pre>',
    'spacer' => wp_kses_post('<div style="height:20px" aria-hidden="true" class="wp-block-spacer"></div>'),
    'separator' => '<hr class="wp-block-separator has-alpha-channel-opacity"/>',
    'group' => '<div class="wp-block-group"><!-- wp:paragraph --><p>Grouped news</p><!-- /wp:paragraph --></div>',
    'columns' => '<div class="wp-block-columns"><!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph --><p>Club column</p><!-- /wp:paragraph --></div><!-- /wp:column --></div>',
    'column' => '<div class="wp-block-column"><!-- wp:paragraph --><p>Club column</p><!-- /wp:paragraph --></div>',
    'buttons' => '<div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="https://example.com/club">Join club</a></div><!-- /wp:button --></div>',
    'button' => '<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="https://example.com/club">Join club</a></div>',
    'details' => '<details class="wp-block-details"><summary>Club details</summary><!-- wp:paragraph --><p>Club details body</p><!-- /wp:paragraph --></details>',
    'table' => '<figure class="wp-block-table"><table><tbody><tr><td>Team</td><td>Score</td></tr></tbody></table></figure>',
    'audio' => '<figure class="wp-block-audio"><audio controls src="https://example.com/club.mp3"></audio></figure>',
    'video' => '<figure class="wp-block-video"><video controls src="https://example.com/club.mp4"></video></figure>',
];
$corePixel = imagecreatetruecolor(2, 2);
ob_start();
imagepng($corePixel);
$coreBytes = ob_get_clean();
imagedestroy($corePixel);
$coreMedia = wp_get_ability('etchwp-mcp/manage-media')->execute(['action' => 'upload', 'filename' => 'native-core-fixture.png', 'data_base64' => base64_encode($coreBytes)]);
coreCheck(!is_wp_error($coreMedia), 'Independent native attachment fixture is uploaded for actual media block rendering');
$coreImageId = $coreMedia['id'];
$coreImageUrl = wp_get_attachment_url($coreImageId);
$coreImageMarkup = '<figure class="wp-block-image size-full"><img src="' . esc_url($coreImageUrl) . '" alt="Club visual" class="wp-image-' . $coreImageId . '" /></figure>';
$coreCases['image'] = $coreImageMarkup;
$coreCases['gallery'] = '<figure class="wp-block-gallery has-nested-images columns-default is-cropped"><!-- wp:image {"id":' . $coreImageId . ',"sizeSlug":"full"} -->' . $coreImageMarkup . '<!-- /wp:image --></figure>';
$coreCases['media-text'] = '<div class="wp-block-media-text is-stacked-on-mobile"><figure class="wp-block-media-text__media"><img src="' . esc_url($coreImageUrl) . '" alt="Club visual" class="wp-image-' . $coreImageId . ' size-full" /></figure><div class="wp-block-media-text__content"><!-- wp:paragraph --><p>Club media text</p><!-- /wp:paragraph --></div></div>';
$coreCases['cover'] = '<div class="wp-block-cover"><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><img class="wp-block-cover__image-background wp-image-' . $coreImageId . '" alt="" src="' . esc_url($coreImageUrl) . '" /><div class="wp-block-cover__inner-container"><!-- wp:paragraph --><p>Club cover</p><!-- /wp:paragraph --></div></div>';
// Core versions may canonicalize inline CSS differently. Do not relax the
// production KSES equality gate or silently accept loss of the spacer height.
coreCheck((bool) preg_match('/height:\\s*20px\\s*;?"/', $coreCases['spacer']), 'Native KSES retains the spacer height');
coreCheck(str_contains($coreCases['spacer'], 'aria-hidden="true"') && str_contains($coreCases['spacer'], 'wp-block-spacer'), 'Native KSES retains spacer accessibility and class');
$coreAll = [];
foreach ($coreCases as $coreName => $coreHtml) {
    $coreParsed = parse_blocks('<!-- wp:' . $coreName . ' -->' . $coreHtml . '<!-- /wp:' . $coreName . ' -->');
    if ($coreName === 'list-item') {
        $coreParsed = parse_blocks('<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>Team one</li><!-- /wp:list-item --></ul><!-- /wp:list -->');
    }
    if ($coreName === 'column' || $coreName === 'button') {
        $container = $coreName === 'column' ? 'columns' : 'buttons';
        $coreParsed = parse_blocks('<!-- wp:' . $container . ' --><div class="wp-block-' . $container . '"><!-- wp:' . $coreName . ' -->' . $coreHtml . '<!-- /wp:' . $coreName . ' --></div><!-- /wp:' . $container . ' -->');
    }
    // Canonicalize only trusted fixture markup, not block delimiters or attributes.
    // Production validation still rejects any noncanonical or unsafe input.
    $canonicalize = static function (array $block) use (&$canonicalize): array {
        $block['innerContent'] = array_map(static fn ($chunk) => is_string($chunk) ? wp_kses_post($chunk) : $chunk, $block['innerContent']);
        $block['innerHTML'] = implode('', array_filter($block['innerContent'], 'is_string'));
        $block['innerBlocks'] = array_map($canonicalize, $block['innerBlocks']);
        return $block;
    };
    $coreParsed = array_map($canonicalize, $coreParsed);
    $coreEditor = new \EtchWpMcp\BlockEditor('');
    $coreEditor->apply([['op' => 'replace', 'blocks' => $coreParsed]]);
    $coreRendered = do_blocks($coreEditor->content());
    coreCheck($coreRendered !== '' && !str_contains($coreRendered, '<script'), 'Native parsed markup and actual rendering: ' . $coreName);
    array_push($coreAll, ...$coreParsed);
}
$coreSaved = coreContentCall(['action' => 'create', 'fields' => ['title' => 'Native core presentation fixture', 'blocks' => $coreAll]]);
coreCheck(get_post_type($coreSaved['id']) === 'post' && count(parse_blocks(get_post($coreSaved['id'])->post_content)) === count($coreAll), 'Native content persistence preserves complete parsed presentation markup');
$coreChanged = coreContentCall(['action' => 'update', 'id' => $coreSaved['id'], 'expected_revision' => $coreSaved['revision'], 'operations' => [['op' => 'replace-node', 'target' => [0], 'block' => parse_blocks('<!-- wp:paragraph --><p>Updated club news</p><!-- /wp:paragraph -->')[0]]]]);
coreCheck(str_contains(get_post($coreChanged['id'])->post_content, 'Updated club news') && str_contains(get_post($coreChanged['id'])->post_content, 'Club pullquote'), 'Targeted replace-node edits one native presentation block and preserves unrelated markup');
$coreBad = [
    '<!-- wp:paragraph --><p><script>alert(1)</script></p><!-- /wp:paragraph -->',
    '<!-- wp:column --><div class="wp-block-column"></div><!-- /wp:column -->',
    '<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"core/post-meta","args":{"key":"_private"}}}}} --><p>Bound value</p><!-- /wp:paragraph -->',
    '<!-- wp:paragraph {"unknown_provider_callback":"phpinfo"} --><p>Unknown contract</p><!-- /wp:paragraph -->',
    '<!-- wp:paragraph --><p><a href="javascript:alert(1)">Unsafe</a></p><!-- /wp:paragraph -->',
];
foreach ($coreBad as $coreUnsafe) {
    try {
        $coreEditor = new \EtchWpMcp\BlockEditor('');
        $coreEditor->apply([['op' => 'replace', 'blocks' => parse_blocks($coreUnsafe)]]);
        coreCheck(false, 'Unsafe core block must be rejected');
    } catch (InvalidArgumentException $error) {
        coreCheck(true, 'Executable markup, bindings and unverified attributes cannot bypass the core contract');
    }
}
$coreHeading = WP_Block_Type_Registry::get_instance()->get_registered('core/heading');
$coreOriginalRenderer = $coreHeading->render_callback;
$coreHeading->render_callback = static fn (): string => 'Unverified provider callback';
try {
    $coreEditor = new \EtchWpMcp\BlockEditor('');
    $coreEditor->apply([['op' => 'replace', 'blocks' => parse_blocks('<!-- wp:heading --><h2>Changed provider</h2><!-- /wp:heading -->')]]);
    coreCheck(false, 'Changed renderer must be rejected');
} catch (InvalidArgumentException $error) {
    coreCheck(true, 'Replaced native renderers fail closed without executing provider callbacks');
} finally {
    $coreHeading->render_callback = $coreOriginalRenderer;
}
$coreLiteral = '<!-- wp:code --><pre class="wp-block-code"><code>{this.meta._private_token}</code></pre><!-- /wp:code -->';
$coreEditor = new \EtchWpMcp\BlockEditor('');
$coreEditor->apply([['op' => 'replace', 'blocks' => parse_blocks($coreLiteral)]]);
coreCheck(str_contains(do_blocks($coreEditor->content()), '{this.meta._private_token}'), 'Static core code remains literal and does not gain Etch expression evaluation');
$coreLiteralSaved = coreContentCall(['action' => 'create', 'fields' => ['title' => 'Literal core documentation', 'blocks' => parse_blocks($coreLiteral)]]);
update_post_meta($coreLiteralSaved['id'], '_private_token', 'PRIVATE-CORE-SENTINEL');
$GLOBALS['post'] = get_post($coreLiteralSaved['id']);
setup_postdata($GLOBALS['post']);
$coreLiteralHtml = apply_filters('the_content', get_post($coreLiteralSaved['id'])->post_content);
coreCheck(str_contains($coreLiteralHtml, '{this.meta._private_token}') && !str_contains($coreLiteralHtml, 'PRIVATE-CORE-SENTINEL'), 'Actual content persistence and native frontend filters preserve literal code without exposing metadata');

$coreStyleId = 'core-literal-reference-' . substr(md5(wp_generate_uuid4()), 0, 10);
$coreStyleState = wp_get_ability('etchwp-mcp/inspect-styles')->execute(['collection' => 'styles']);
$coreStyleCreated = wp_get_ability('etchwp-mcp/manage-styles')->execute(['collection' => 'styles', 'expected_revision' => $coreStyleState['revision'], 'operations' => [['op' => 'create', 'id' => $coreStyleId, 'fields' => ['selector' => '.' . $coreStyleId, 'css' => 'color: red;']]]]);
coreCheck(!is_wp_error($coreStyleCreated), 'Native style fixture supports literal presentation-reference checks');
$coreStyleUsage = wp_get_ability('etchwp-mcp/inspect-styles')->execute(['collection' => 'styles', 'id' => $coreStyleId, 'mode' => 'usage']);
coreCheck(!is_wp_error($coreStyleUsage) && !array_intersect([$coreSaved['id'], $coreLiteralSaved['id']], array_column($coreStyleUsage['items'], 'post_id')), 'Literal core JSON and code expressions do not create uncertain style references');
$coreStyleConsumer = coreContentCall(['action' => 'create', 'fields' => ['title' => 'Native core style consumer', 'blocks' => parse_blocks('<!-- wp:paragraph {"className":"' . $coreStyleId . '"} --><p class="' . $coreStyleId . '">Styled club content</p><!-- /wp:paragraph -->')]]);
$coreStyleUsage = wp_get_ability('etchwp-mcp/inspect-styles')->execute(['collection' => 'styles', 'id' => $coreStyleId, 'mode' => 'usage']);
coreCheck((bool) array_filter($coreStyleUsage['items'], static fn ($use): bool => ($use['post_id'] ?? null) === $coreStyleConsumer['id'] && $use['certainty'] === 'confirmed'), 'Literal native core class references remain confirmed and protected');
$coreBoundPost = wp_insert_post(['post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Existing binding fixture', 'post_content' => $coreBad[2]], true);
$coreBoundState = wp_get_ability('etchwp-mcp/inspect-content')->execute(['id' => $coreBoundPost]);
$coreBoundMutation = wp_get_ability('etchwp-mcp/manage-content')->execute(['action' => 'update', 'id' => $coreBoundPost, 'expected_revision' => $coreBoundState['revision'], 'fields' => ['title' => 'Would reuse unverified binding']]);
coreCheck(!is_wp_error($coreBoundMutation) && get_post($coreBoundPost)->post_content === $coreBad[2], 'Unrelated title edits preserve existing native bindings');
wp_delete_post($coreBoundPost, true); // Remove the deliberately unsafe fixture before unrelated recovery phases.

$shortcodeCalls = 0;
add_shortcode('mcp_regression', static function ($attrs, $content = '') use (&$shortcodeCalls): string {
    ++$shortcodeCalls;
    return esc_html($attrs['label'] ?? '') . ':' . esc_html($content);
});
try {
    $shortcodeMarkup = '<!-- wp:shortcode -->[mcp_regression label="Club"]News[/mcp_regression]<!-- /wp:shortcode -->';
    $shortcodeEditor = new \EtchWpMcp\BlockEditor('');
    $shortcodeEditor->apply([['op' => 'replace', 'blocks' => parse_blocks($shortcodeMarkup)]]);
    coreCheck($shortcodeCalls === 0, 'Shortcode authoring does not execute provider callbacks');
    coreCheck(str_contains(apply_filters('the_content', $shortcodeEditor->content()), 'Club:News') && $shortcodeCalls === 1, 'Native shortcode renderer handles provider attributes and enclosing content');
    $shortcodeEditor->apply([['op' => 'replace', 'blocks' => parse_blocks('<!-- wp:shortcode -->[mcp_future_provider arbitrary="value"]<!-- /wp:shortcode -->')]]);
    coreCheck(str_contains($shortcodeEditor->content(), '[mcp_future_provider arbitrary="value"]'), 'Unregistered shortcode syntax is preserved for future providers');
} finally {
    remove_shortcode('mcp_regression');
}

$archiveMarkup = '<!-- wp:query {"query":{"inherit":true}} --><div class="wp-block-query"><!-- wp:paragraph --><p>Archive content</p><!-- /wp:paragraph --><!-- wp:query-pagination --><!-- wp:query-pagination-previous /--><!-- wp:query-pagination-numbers /--><!-- wp:query-pagination-next /--><!-- /wp:query-pagination --></div><!-- /wp:query -->';
$archiveEditor = new \EtchWpMcp\BlockEditor('');
$archiveEditor->apply([['op' => 'replace', 'blocks' => parse_blocks($archiveMarkup)]]);
$archiveBlocks = parse_blocks($archiveEditor->content());
coreCheck($archiveBlocks[0]['attrs']['query']['inherit'] === true, 'Archive query preserves native main query inheritance');
coreCheck(array_column($archiveBlocks[0]['innerBlocks'][1]['innerBlocks'], 'blockName') === ['core/query-pagination-previous', 'core/query-pagination-numbers', 'core/query-pagination-next'], 'Archive pagination preserves native navigation children');
$enhancedArchive = str_replace('"query":{"inherit":true}', '"query":{"inherit":true},"enhancedPagination":true', $archiveMarkup);
$archiveEditor->apply([['op' => 'replace', 'blocks' => parse_blocks($enhancedArchive)]]);
coreCheck(parse_blocks($archiveEditor->content())[0]['attrs']['enhancedPagination'] === true, 'Administrator can author native enhanced pagination');

echo 'Completed native core block phase' . PHP_EOL;

// The WordPress post editor supports shortcode authoring for authors without unfiltered_html.
$author = wp_insert_user(['user_login' => 'mcp-shortcode-author', 'user_pass' => wp_generate_password(), 'role' => 'author']);
coreCheck(is_int($author), 'Shortcode author fixture created');
wp_set_current_user($author);
coreCheck(!current_user_can('unfiltered_html'), 'Author has filtered HTML permissions');
$customQuery = '<!-- wp:query {"query":{"inherit":false,"postType":"post","perPage":2},"enhancedPagination":true} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:paragraph --><p>Native query item</p><!-- /wp:paragraph --><!-- /wp:post-template --></div><!-- /wp:query -->';
$query = coreContentCall(['action' => 'create', 'fields' => ['title' => 'Author native query', 'blocks' => parse_blocks($customQuery)]]);
coreCheck(parse_blocks(get_post($query['id'])->post_content) === parse_blocks($customQuery), 'An author can persist a native configured query with a post template and enhanced pagination');
$executions = 0;
add_shortcode('mcp_author_shortcode', static function () use (&$executions): string {
    ++$executions;
    return 'Synthetic author shortcode';
});
try {
    $markup = '<!-- wp:shortcode -->[mcp_author_shortcode]<!-- /wp:shortcode -->';
    $dry = coreContentCall(['action' => 'create', 'dry_run' => true, 'fields' => ['title' => 'Dry-run shortcode', 'blocks' => parse_blocks($markup)]]);
    coreCheck(!$dry['changed'] && $executions === 0, 'Dry-run authoring does not execute shortcode callbacks');
    $native = new WP_REST_Request('POST', '/wp/v2/posts');
    $native->set_param('title', 'Native shortcode');
    $native->set_param('content', $markup);
    $nativeResult = rest_do_request($native);
    $authored = coreContentCall(['action' => 'create', 'fields' => ['title' => 'MCP shortcode', 'blocks' => parse_blocks($markup)]]);
    $stored = get_post($authored['id'])->post_content;
    coreCheck(!$nativeResult->is_error() && parse_blocks($stored) === parse_blocks(get_post($nativeResult->get_data()['id'])->post_content), 'Native and MCP saves preserve the same shortcode syntax');
    $beforeRender = $executions;
    coreCheck(str_contains(apply_filters('the_content', $stored), 'Synthetic author shortcode') && $executions === $beforeRender + 1, 'Native rendering executes the shortcode');
    wp_set_current_user(0);
    coreCheck(is_wp_error(wp_get_ability('etchwp-mcp/manage-content')->execute(['action' => 'create', 'fields' => ['title' => 'Denied', 'blocks' => parse_blocks($markup)]])), 'Anonymous shortcode persistence is denied');
} finally {
    remove_shortcode('mcp_author_shortcode');
    wp_set_current_user(1);
}
