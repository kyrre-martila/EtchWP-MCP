<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

// Executed from pages.php: independent native fixtures, not licensed Etch tests.
wp_set_current_user(1);
$reviewPage = goodPage('manage-page', ['action' => 'create', 'fields' => ['title' => 'Review regression fixture']])['id'];
function reviewSeed(array $blocks): void
{
    global $reviewPage;
    wp_update_post(wp_slash(['ID' => $reviewPage, 'post_content' => serialize_blocks($blocks)]));
}
function reviewReject(array $ops, string $message): void
{
    global $reviewPage;
    $before = get_post($reviewPage)->post_content;
    $saves = (int) get_option('etch_fixture_save_count');
    foreach ([true, false] as $dry) {
        $result = callPage('edit-page', ['id' => $reviewPage, 'expected_revision' => pageHash($reviewPage), 'operations' => $ops, 'dry_run' => $dry]);
        pageCheck(is_wp_error($result) && get_post($reviewPage)->post_content === $before && (int) get_option('etch_fixture_save_count') === $saves, $message . ($dry ? ' (dry run)' : ' (save)'));
    }
}
function reviewApply(array $ops): void
{
    global $reviewPage;
    goodPage('edit-page', ['id' => $reviewPage, 'expected_revision' => pageHash($reviewPage), 'operations' => $ops]);
}

reviewSeed([nativeElement('div', [], ['src' => 'https://example.invalid/not-media.jpg'])]);
reviewReject([['op' => 'update', 'target' => [0], 'patch' => ['tag' => 'img']]], 'Tag change validates retained media source');
reviewSeed([nativeElement('div')]);
reviewReject([
    ['op' => 'update', 'target' => [0], 'patch' => ['attributes' => ['src' => 'https://example.invalid/not-media.jpg']]],
    ['op' => 'update', 'target' => [0], 'patch' => ['tag' => 'img']],
], 'Combined valid patches cannot bypass media checks');
reviewSeed([nativeElement('div', [], ['href' => 'javascript:alert(1)', 'data-native' => '{props.value}'])]);
reviewReject([['op' => 'update', 'target' => [0], 'patch' => ['tag' => 'a']]], 'Tag changes cannot activate retained unsafe href');
reviewSeed([nativeElement('div')]);
foreach ([['tag' => null], ['styles' => null], ['attributes' => null]] as $patch) {
    reviewReject([['op' => 'update', 'target' => [0], 'patch' => $patch]], 'Null patch values cannot bypass native field validation');
}
reviewSeed([nativeElement('div', [], array_fill_keys(array_map(static fn($i) => 'data-n' . $i, range(1, 100)), 'safe'))]);
reviewReject([['op' => 'update', 'target' => [0], 'patch' => ['attributes' => ['data-overflow' => 'safe']]]], 'Resulting attribute count is bounded');
$legacy = nativeElement('div', [nativeText('Hello {this.title} [gallery]')], ['data-native' => '{props.value}', 'custom-native' => 'opaque']);
$legacy['attrs']['metadata'] = ['native' => 'retained'];
reviewSeed([$legacy, nativeElement('p', [nativeElement('section')])]);
reviewApply([['op' => 'update', 'target' => [0], 'patch' => ['tag' => 'section', 'attributes' => ['class' => 'changed']]],
    ['op' => 'update', 'target' => [0, 0], 'patch' => ['content' => 'Welcome {this.title} [gallery]!']]]);
$preserved = parse_blocks(get_post($reviewPage)->post_content);
pageCheck($preserved[0]['attrs']['attributes']['custom-native'] === 'opaque' && $preserved[0]['attrs']['attributes']['data-native'] === '{props.value}' && $preserved[0]['innerBlocks'][0]['attrs']['content'] === 'Welcome {this.title} [gallery]!', 'Untouched unknown attributes and existing dynamic/shortcode tokens survive surrounding edits');
pageCheck($preserved[1] === parse_blocks(serialize_blocks([nativeElement('p', [nativeElement('section')])]))[0], 'Unrelated legacy hierarchy is not rejected or normalized');
reviewApply([['op' => 'insert', 'block' => nativeText('Use [brackets] normally')]]);
reviewApply([['op' => 'insert', 'block' => nativeText('Open { or close only: &#125; [1, 2] [[gallery]] &#123;literal&#125;')]]);
pageCheck(str_contains(get_post($reviewPage)->post_content, '[brackets]'), 'Ordinary square brackets, unmatched braces, entities and escaped shortcodes are accepted');
reviewReject([['op' => 'update', 'target' => [0, 0], 'patch' => ['content' => '<a href="{this.title}">Moved into URL</a> [gallery]']]], 'Preserved expressions cannot migrate into a new URL attribute context');
reviewReject([['op' => 'insert', 'block' => nativeText('{user.email}')]], 'Private account expressions remain outside public authoring scope');
reviewReject([['op' => 'insert', 'block' => nativeText('{ambiguous literal}')]], 'Ambiguous paired braces require literal entity encoding');
reviewReject([['op' => 'insert', 'block' => nativeText('[gallery ids="1"]')]], 'Registered WordPress shortcode syntax is detected');
reviewReject([['op' => 'insert', 'block' => nativeText('<script>alert(1)</script>')]], 'Rich text still enforces WordPress HTML sanitization');
reviewReject([['op' => 'insert', 'block' => nativeText('<img src="https://example.invalid/external.jpg" alt="test">')]], 'Rich text images cannot bypass native media reference validation');
reviewApply([['op' => 'insert', 'block' => nativeElement('p', [nativeText('<code>literal</code> <sup>2</sup> <b>safe</b>')])]]);
pageCheck(str_contains(get_post($reviewPage)->post_content, 'literal'), 'Valid rich text phrasing tags remain accepted');

foreach (
    [
    nativeElement('p', [nativeElement('div')]),
    nativeElement('h1', [nativeElement('h2')]),
    nativeElement('ul', [nativeElement('div')]),
    nativeElement('li'),
    nativeElement('img', [nativeText('invalid')]),
    nativeElement('button', [nativeElement('span', [nativeElement('a', [nativeText('link')], ['href' => '/safe'])])]),
    nativeElement('a', [nativeElement('span', [nativeElement('button')])], ['href' => '/safe']),
    nativeElement('a', [nativeElement('span', [nativeElement('a')])]),
    nativeElement('p', [nativeElement('a', [nativeElement('section')])]),
    nativeElement('p', [nativeText('<span><div>invalid</div></span>')]),
    nativeElement('p', [nativeText('</p><div>escape parent</div>')]),
    nativeElement('a', [nativeText('<strong><a href="/safe">nested link</a></strong>')]),
    ] as $invalidTree
) {
    reviewSeed([nativeElement('section')]);
    reviewReject([['op' => 'insert', 'block' => $invalidTree]], 'Reject invalid authored HTML hierarchy including rich text');
}
reviewSeed([nativeElement('p', [nativeElement('span')])]);
reviewReject([['op' => 'update', 'target' => [0, 0], 'patch' => ['tag' => 'section']]], 'Child tag change revalidates its paragraph ancestor');
reviewSeed([nativeElement('div', [nativeElement('section')])]);
reviewReject([['op' => 'update', 'target' => [0], 'patch' => ['tag' => 'h2']]], 'Parent tag change revalidates existing descendants');
reviewSeed([nativeElement('button', [nativeElement('span', [nativeElement('a')])])]);
reviewReject([['op' => 'update', 'target' => [0, 0, 0], 'patch' => ['attributes' => ['href' => '/now-interactive']]]], 'Attribute changes revalidate nested interactive ancestry');
foreach (['move', 'duplicate'] as $op) {
    reviewSeed([nativeElement('button', [nativeElement('span')]), nativeElement('a', [], ['href' => '/safe'])]);
    reviewReject([['op' => $op, 'target' => [1], 'parent' => [0, 0]]], 'Movement and duplication revalidate interactive ancestors');
}
reviewSeed([nativeElement('a'), nativeElement('button')]);
reviewReject([['op' => 'insert', 'parent' => [0], 'block' => nativeElement('span'), 'as' => 'inside'],
    ['op' => 'move', 'target' => [1], 'parent' => 'inside']], 'Combined structural edits cannot create nested interactive content');
reviewSeed([nativeElement('main', [nativeElement('ul', [nativeElement('li', [nativeElement('p', [nativeText('Valid')])])]),
    nativeElement('a', [nativeElement('div', [nativeText('Transparent flow content')])], ['href' => '/safe'])])]);
reviewApply([['op' => 'insert', 'parent' => [0, 0], 'block' => nativeElement('li', [nativeText('Another item')])]]);
pageCheck(count(parse_blocks(get_post($reviewPage)->post_content)[0]['innerBlocks'][0]['innerBlocks']) === 2, 'Valid lists and transparent block-level links remain authorable');
$wrapped = nativeElement('div', [nativeElement('button')]);
$wrapped['innerContent'] = ['<a href="/safe">', null, '</a>'];
$wrapped['innerHTML'] = '<a href="/safe"></a>';
reviewSeed([$wrapped]);
reviewReject([['op' => 'update', 'target' => [0], 'patch' => ['tag' => 'button']]], 'Tag changes validate existing markup wrappers and their native children');
reviewSeed([nativeElement('div', [nativeText('content')])]);
reviewReject([['op' => 'update', 'target' => [0, 0], 'patch' => ['content' => '<a href="/safe">unclosed']]], 'New rich text cannot leave unclosed markup boundaries');
$normal = nativeElement('div', [nativeElement('span')]);
$normal['innerContent'] = ['<a href="/safe">', null, '</a>'];
$normal['innerHTML'] = '<a href="/safe"></a>';
reviewSeed([$normal]);
reviewReject([['op' => 'update', 'target' => [0, 0], 'patch' => ['tag' => 'button']]], 'Retained innerContent wrappers participate in ancestor checks');
$normal['innerBlocks'] = [nativeText('Inside retained wrapper')];
reviewSeed([$normal]);
reviewReject([['op' => 'update', 'target' => [0, 0], 'patch' => ['content' => '</a><a href="/safe">escape ancestor wrapper</a>']]], 'Rich text cannot close an ancestor innerContent wrapper');
reviewSeed([nativeElement('section')]);
$metadata = goodPage('inspect-page', ['id' => $reviewPage, 'mode' => 'metadata']);
pageCheck(isset($metadata['metadata']['title']) && !isset($metadata['encoding'], $metadata['content']) && !$metadata['has_more'], 'Normal metadata mode returns structured JSON directly');
$rawMetadata = goodPage('inspect-page', ['id' => $reviewPage, 'mode' => 'metadata-raw']);
pageCheck(json_decode(base64_decode($rawMetadata['content']), true) === $metadata['metadata'], 'Explicit raw metadata retrieves lossless JSON bytes');
echo "Completed page review regression fixtures\n";
