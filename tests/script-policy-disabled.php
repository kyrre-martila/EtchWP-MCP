<?php

// phpcs:disable PSR1.Files.SideEffects -- Standalone CLI regression test with isolated WordPress stubs.

declare(strict_types=1);

require_once __DIR__ . '/../includes/ScriptPolicy.php';

function current_user_can(string $capability): bool
{
    return true;
}

if (\EtchWpMcp\ScriptPolicy::allowed()) {
    throw new RuntimeException('Scripts must be disabled without explicit opt-in.');
}
try {
    \EtchWpMcp\ScriptPolicy::normalize(['source' => 'console.log(1);']);
} catch (InvalidArgumentException $error) {
    echo "Default-disabled policy passed.\n";
    exit(0);
}
throw new RuntimeException('Default-disabled policy accepted a script.');
