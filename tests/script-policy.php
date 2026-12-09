<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/ScriptPolicy.php';

use EtchWpMcp\ScriptPolicy;

define('ETCHWP_MCP_ALLOW_SCRIPTS', true);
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
ScriptPolicy::requireForChange([$block], [$block]);
echo "Script policy regression tests passed.\n";
