<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function lockCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "PASS concurrency $message\n";
}
@unlink('/tmp/etchwp-lock-ready');
$process = proc_open([PHP_BINARY, '/tmp/lock-worker.php'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
for ($i = 0; $i < 100 && !file_exists('/tmp/etchwp-lock-ready'); ++$i) {
    usleep(50000);
}
lockCheck(file_exists('/tmp/etchwp-lock-ready'), 'Independent WordPress worker acquired the authoring lease');
$result = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'create', 'fields' => ['title' => 'Concurrent blocked']]);
lockCheck(is_wp_error($result) && $result->get_error_code() === 'etchwp_mcp_resource_busy', 'Overlapping MCP mutation fails explicitly instead of silently overwriting');
foreach ($pipes as $pipe) {
    fclose($pipe);
}
proc_close($process);
$result = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'create', 'fields' => ['title' => 'Concurrent released']]);
lockCheck(!is_wp_error($result), 'Finally releases the lease for the next authoring mutation');
global $wpdb;
@unlink('/tmp/etchwp-lock-ready');
$process = proc_open([PHP_BINARY, '/tmp/lock-worker.php'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
for ($i = 0; $i < 100 && !file_exists('/tmp/etchwp-lock-ready'); ++$i) {
    usleep(50000);
}
lockCheck(file_exists('/tmp/etchwp-lock-ready'), 'Interrupted-worker scenario acquired its own native lease');
proc_terminate($process, 9);
foreach ($pipes as $pipe) {
    fclose($pipe);
}
proc_close($process);
$abandoned = $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name='etchwp_mcp_authoring_lease'");
lockCheck(is_string($abandoned), 'A killed worker leaves a bounded lease instead of an indefinitely held database lock');
$expired = wp_json_encode(array_replace(json_decode($abandoned, true), ['expires' => time() - 1]));
$wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name='etchwp_mcp_authoring_lease' AND BINARY option_value=BINARY %s", $expired, $abandoned));
$result = wp_get_ability('etchwp-mcp/manage-page')->execute(['action' => 'create', 'fields' => ['title' => 'Expired reclaimed']]);
lockCheck(!is_wp_error($result), 'Expired interrupted-worker leases are reclaimed using a conditional database write');
$newOwner = wp_json_encode(['token' => 'replacement', 'expires' => time() + 300]);
\EtchWpMcp\MutationGuard::run('former-owner', static function () use ($wpdb, $newOwner): array {
    $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name='etchwp_mcp_authoring_lease'", $newOwner));
    try {
        \EtchWpMcp\MutationGuard::check();
        throw new RuntimeException('Lost ownership was not detected');
    } catch (RuntimeException $error) {
        lockCheck(str_contains($error->getMessage(), 'ownership was lost'), 'Former lease owners cannot dispatch another native write');
    }
    return [];
});
lockCheck($wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name='etchwp_mcp_authoring_lease'") === $newOwner, 'A former owner cannot release a replacement owner lease');
$wpdb->delete($wpdb->options, ['option_name' => 'etchwp_mcp_authoring_lease']);
echo "Completed concurrency phase\n";
