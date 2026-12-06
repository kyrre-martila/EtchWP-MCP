<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function imageCheck(bool $ok, string $description): void
{
    if (!$ok) {
        throw new RuntimeException($description);
    }
    echo 'PASS native media images ' . $description . PHP_EOL;
}
function imageCall(string $operation, array $input): array
{
    $result = wp_get_ability('etchwp-mcp/' . $operation . '-media')->execute($input);
    if (is_wp_error($result)) {
        throw new RuntimeException($result->get_error_message() . ' ' . wp_json_encode($result->get_error_data()));
    }
    return $result;
}
$imageRead = wp_get_ability('etchwp-mcp/inspect-media');
$imageWrite = wp_get_ability('etchwp-mcp/manage-media');
$imagePixels = imagecreatetruecolor(80, 40);
imagefilledrectangle($imagePixels, 0, 0, 39, 39, imagecolorallocate($imagePixels, 255, 0, 0));
ob_start();
imagepng($imagePixels);
$imageBytes = ob_get_clean();
imagedestroy($imagePixels);
$imageSource = imageCall('manage', ['action' => 'upload', 'filename' => 'native-edit-fixture.png', 'data_base64' => base64_encode($imageBytes), 'fields' => ['title' => 'Owned native edit source', 'caption' => 'Private native caption', 'alt_text' => 'Original alt']]);
$imageVariants = imageCall('inspect', ['id' => $imageSource['id'], 'mode' => 'variants']);
imageCheck($imageVariants['items'][0]['size'] === 'full' && $imageVariants['items'][0]['width'] === 80 && isset($imageVariants['registered_sizes']), 'Native variant inspection returns actual sizes and registered image definitions');
$imageWebPixel = imagecreatetruecolor(600, 300);
ob_start();
imagepng($imageWebPixel);
$imageWebBytes = ob_get_clean();
imagedestroy($imageWebPixel);
$imageWeb = imageCall('manage', ['action' => 'upload', 'filename' => 'responsive-variants.png', 'data_base64' => base64_encode($imageWebBytes)]);
$imageWebVariants = imageCall('inspect', ['id' => $imageWeb['id'], 'mode' => 'variants']);
imageCheck(count($imageWebVariants['items']) > 1 && (bool) array_filter($imageWebVariants['items'], static fn ($variant): bool => is_string($variant['srcset']) && str_contains($variant['srcset'], 'w')), 'Actual native responsive variants expose generated sizes and complete srcset candidates');
foreach (['edit', 'transfer-start', 'transfer-append', 'transfer-commit', 'transfer-abort', 'trash', 'configure'] as $action) {
    imageCheck(is_wp_error($imageWrite->execute(['action' => $action, 'id' => $imageSource['id']])), 'Removed media action rejected: ' . $action);
}
wp_set_current_user(0);
imageCheck(is_wp_error($imageRead->execute(['id' => $imageSource['id'], 'mode' => 'variants'])), 'Anonymous variant inspection denied');
