<?php

// phpcs:disable PSR1.Files.SideEffects -- Standalone CLI regression test with isolated WordPress stubs.

declare(strict_types=1);

require_once __DIR__ . '/../includes/ScriptPolicy.php';

use EtchWpMcp\ScriptPolicy;

$canScript = true;
function current_user_can(string $capability): bool
{
    return $capability === 'unfiltered_html' && $GLOBALS['canScript'];
}

function check(bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Script policy assertion failed.');
    }
}

function rejected(callable $operation): void
{
    try {
        $operation();
    } catch (InvalidArgumentException $error) {
        return;
    }
    throw new RuntimeException('Expected script policy rejection.');
}

$source = "console.log('ÆØÅ');";
$native = ScriptPolicy::normalize(['source' => $source]);
check($native === ['code' => base64_encode($source)]);
check(ScriptPolicy::source($native) === $source);
check(ScriptPolicy::normalize($native) === $native);
rejected(static fn() => ScriptPolicy::normalize(['code' => '!!!']));
rejected(static fn() => ScriptPolicy::normalize(['source' => str_repeat('a', 65537)]));
rejected(static fn() => ScriptPolicy::normalize(['source' => "</SCRIPT>"]));
rejected(static fn() => ScriptPolicy::normalize(['source' => "a\0b"]));
$block = ['blockName' => 'etch/element', 'attrs' => ['script' => $native], 'innerBlocks' => []];
check(array_sum(ScriptPolicy::inventory([$block, $block])) === 2);
$canScript = false;
rejected(static fn() => ScriptPolicy::normalize($native));
rejected(static fn() => ScriptPolicy::requireForChange([], [$block]));
rejected(static fn() => ScriptPolicy::requireForChange([$block], []));
$raw = ['blockName' => 'etch/raw-html', 'attrs' => ['content' => '<script>window.fixture = true;</script>', 'unsafe' => 'true'], 'innerBlocks' => []];
rejected(static fn() => ScriptPolicy::requireForChange([], [$raw]));
rejected(static fn() => ScriptPolicy::requireForChange([$raw], [$raw, $raw]));
check(ScriptPolicy::inventory([['blockName' => 'fixture/provider', 'attrs' => ['script' => 'provider field']]]) === []);
ScriptPolicy::requireForChange([$block], [$block]);
function get_post(int $id): ?object
{
    return isset($GLOBALS['referencePosts'][$id]) ? (object) ['post_content' => (string) $id] : null;
}

function parse_blocks(string $content): array
{
    return $GLOBALS['referencePosts'][(int) $content] ?? [];
}

$reference = ['blockName' => 'etch/component', 'attrs' => ['ref' => 1], 'innerBlocks' => []];
$referencePosts = [1 => [$block]];
check(array_sum(ScriptPolicy::effectiveInventory([$reference])) === 1);
rejected(static fn() => ScriptPolicy::requireForChange([], [$reference]));
ScriptPolicy::requireForChange([$reference], [$reference]);
$referencePosts[1] = [$reference];
rejected(static fn() => ScriptPolicy::effectiveInventory([$reference]));
echo "Script policy regression tests passed.\n";
