<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function mediaPolicyCheck(bool $ok, string $description): void
{
    if (!$ok) {
        throw new RuntimeException($description);
    }
    echo 'PASS media policy ' . $description . PHP_EOL;
}
$policyRead = wp_get_ability('etchwp-mcp/inspect-media');
$policyWrite = wp_get_ability('etchwp-mcp/manage-media');
$policy = $policyRead->execute(['mode' => 'capabilities']);
mediaPolicyCheck(!is_wp_error($policy) && count($policy['formats']) >= 8 && $policy['effective_limits']['max_bytes'] <= wp_max_upload_size(), 'Media capabilities expose native MIME/editor availability and effective host limits');
$originalPolicy = get_option('etchwp_mcp_media_limits', []);
delete_option('etchwp_mcp_media_limits');
$defaults = $policyRead->execute(['mode' => 'capabilities']);
mediaPolicyCheck(!is_wp_error($defaults) && $defaults['requested_limits'] === ['max_bytes' => 10485760, 'max_pixels' => 24000000, 'max_dimension' => 8192, 'max_frames' => 16], 'Default policy supports ordinary high-resolution photos');
mediaPolicyCheck($defaults['effective_limits']['max_bytes'] <= 10485760 && $defaults['effective_limits']['max_bytes'] <= wp_max_upload_size(), 'Default byte limit respects native host ceiling');
update_option('etchwp_mcp_media_limits', $originalPolicy);
$removed = $policyWrite->execute(['action' => 'configure', 'fields' => ['max_pixels' => 5000000]]);
mediaPolicyCheck(is_wp_error($removed) && get_option('etchwp_mcp_media_limits', []) === $originalPolicy, 'Removed configuration action cannot mutate policy');
update_option('etchwp_mcp_media_limits', ['max_bytes' => 999999999]);
$invalid = $policyRead->execute(['mode' => 'capabilities']);
mediaPolicyCheck(!is_wp_error($invalid) && $invalid['effective_limits'] === null, 'Stored limits cannot exceed hard maxima');
update_option('etchwp_mcp_media_limits', $originalPolicy);
\Imagick::setResourceLimit(\Imagick::RESOURCETYPE_THREAD, 1);
foreach (['PNG' => 'png', 'JPEG' => 'jpeg', 'GIF' => 'gif', 'WEBP' => 'webp', 'AVIF' => 'avif', 'BMP' => 'bmp', 'ICO' => 'ico', 'TIFF' => 'tiff', 'HEIC' => 'heic'] as $format => $extension) {
    $image = new \Imagick();
    $image->newImage(32, 16, new \ImagickPixel('blue'));
    $image->setImageFormat($format);
    $bytes = $image->getImagesBlob();
    $image->clear();
    $result = $policyWrite->execute(['action' => 'upload', 'data_base64' => base64_encode($bytes), 'filename' => 'native-format-' . strtolower($format) . '.' . $extension]);
    if (is_wp_error($result)) {
        throw new RuntimeException($format . ': ' . $result->get_error_message() . ' ' . wp_json_encode($result->get_error_data()));
    }
    mediaPolicyCheck(!empty($result['id']) && get_post_type($result['id']) === 'attachment' && is_file(get_attached_file($result['id'])), 'Native WordPress persists bounded ' . $format . ' image bytes');
}
$policyCurrent = $policyRead->execute(['mode' => 'capabilities']);
update_option('etchwp_mcp_media_limits', array_replace($originalPolicy, ['max_pixels' => 10]));
$image = new \Imagick();
$image->newImage(32, 16, new \ImagickPixel('blue'));
$image->setImageFormat('png');
$overPixels = $policyWrite->execute(['action' => 'upload', 'data_base64' => base64_encode($image->getImagesBlob())]);
$image->clear();
mediaPolicyCheck(is_wp_error($overPixels), 'Configured pixel limits reject images before attachment persistence');
update_option('etchwp_mcp_media_limits', $originalPolicy);
wp_set_current_user(0);
mediaPolicyCheck(is_wp_error($policyRead->execute(['mode' => 'capabilities'])), 'Anonymous media capability inspection is denied');
wp_set_current_user(1);
$policyCurrent = $policyRead->execute(['mode' => 'capabilities']);
update_option('etchwp_mcp_media_limits', array_replace($originalPolicy, ['max_pixels' => -1]));
$policyInvalid = $policyRead->execute(['mode' => 'capabilities']);
mediaPolicyCheck(!is_wp_error($policyInvalid) && $policyInvalid['effective_limits'] === null && $policyInvalid['configuration_error'], 'Invalid stored policy is inspectable and fails closed');
$image = new \Imagick();
$image->newImage(16, 16, new \ImagickPixel('blue'));
$image->setImageFormat('PNG');
mediaPolicyCheck(is_wp_error($policyWrite->execute(['action' => 'upload', 'data_base64' => base64_encode($image->getImagesBlob())])), 'Invalid stored policy blocks upload');
$image->clear();
update_option('etchwp_mcp_media_limits', $originalPolicy);
$image = new \Imagick();
$image->newImage(16, 16, new \ImagickPixel('blue'));
$image->setImageFormat('ICO');
$iconBytes = $image->getImagesBlob();
$image->clear();
$policyDenyIcon = static function ($mimes) {
    foreach ($mimes as $extensions => $mime) {
        if (in_array('ico', explode('|', $extensions), true)) {
            unset($mimes[$extensions]);
        }
    } return $mimes;
};
add_filter('upload_mimes', $policyDenyIcon);
$policyIconDenied = $policyWrite->execute(['action' => 'upload', 'data_base64' => base64_encode($iconBytes)]);
remove_filter('upload_mimes', $policyDenyIcon);
mediaPolicyCheck(is_wp_error($policyIconDenied) && get_allowed_mime_types()['ico'] === 'image/x-icon', 'ICO canonical MIME compatibility preserves native exclusions and restores the registry');
$policyUser = wp_insert_user(['user_login' => 'policy-uploader-' . wp_generate_uuid4(), 'user_pass' => wp_generate_password(32), 'role' => 'author']);
wp_set_current_user($policyUser);
$policyAllowedRead = $policyRead->execute(['mode' => 'capabilities']);
$policyDeniedWrite = $policyWrite->execute(['action' => 'configure', 'acknowledge_global_effect' => true, 'expected_revision' => $policyAllowedRead['revision'], 'fields' => ['max_frames' => 2]]);
mediaPolicyCheck(!is_wp_error($policyAllowedRead) && is_wp_error($policyDeniedWrite), 'Native upload permissions allow capability inspection without granting site-wide configuration');

wp_set_current_user(1);
$policyCurrent = $policyRead->execute(['mode' => 'capabilities']);
update_option('etchwp_mcp_media_limits', array_replace($originalPolicy, ['max_frames' => 1]));
$animated = new \Imagick();
foreach (['blue', 'red'] as $color) {
    $frame = new \Imagick();
    $frame->newImage(16, 16, new \ImagickPixel($color));
    $frame->setImageFormat('GIF');
    $frame->setImageDelay(10);
    $animated->addImage($frame);
    $frame->clear();
}
$frameRejected = $policyWrite->execute(['action' => 'upload', 'data_base64' => base64_encode($animated->getImagesBlob())]);
$animated->clear();
mediaPolicyCheck(is_wp_error($frameRejected), 'Native image-sequence header inspection enforces configured frame limits');
update_option('etchwp_mcp_media_limits', $originalPolicy);
mediaPolicyCheck($policyRead->execute(['mode' => 'capabilities'])['effective_limits'] === $policy['effective_limits'], 'Fixture restores previous operational policy');
