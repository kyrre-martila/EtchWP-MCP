<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['HTTPS'] = 'on';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
$principal = wp_get_current_user();
$password = WP_Application_Passwords::create_new_application_password(1, ['name' => 'Disposable image HTTP proof']);
$auth = 'Basic ' . base64_encode($principal->user_login . ':' . $password[0]);
function imageHttp(#[\SensitiveParameter] $auth, $method, $params, $session = '')
{
    $url = EtchWpMcp\OAuth::resource();
    $port = wp_parse_url($url, PHP_URL_PORT) ?: 443;
    if (wp_parse_url($url, PHP_URL_HOST) !== 'localhost' || wp_parse_url($url, PHP_URL_SCHEME) !== 'https') {
        throw new RuntimeException('Licensed HTTP tests require disposable localhost HTTPS');
    }
    $headers = ['Authorization: ' . $auth,'Content-Type: application/json','Accept: application/json, text/event-stream'];
    if ($session) {
        $headers[] = 'Mcp-Session-Id: ' . $session;
        $headers[] = 'MCP-Protocol-Version: 2025-11-25';
    }
    $message = ['jsonrpc' => '2.0','method' => $method,'params' => $params];
    if ($method !== 'notifications/initialized') {
        $message['id'] = 1;
    }
    $received = [];
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true,CURLOPT_CONNECT_TO => ['localhost:' . $port . ':localhost:443'],CURLOPT_SSL_VERIFYPEER => false,CURLOPT_SSL_VERIFYHOST => false,CURLOPT_TIMEOUT => 30,CURLOPT_HTTPHEADER => $headers,CURLOPT_POSTFIELDS => wp_json_encode($message),CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$received) {
        if (str_contains($line, ':')) {
            [$k,$v] = explode(':', $line, 2);
            $received[strtolower(trim($k))] = trim($v);
        }return strlen($line);
    }]);
    $body = curl_exec($curl);
    if ($body === false) {
        throw new RuntimeException('Disposable HTTP transport failed');
    }return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE),json_decode($body, true),$received];
}
function imageAbility(#[\SensitiveParameter] $auth, $session, $ability, $input)
{
    [$status,$result] = imageHttp($auth, 'tools/call', ['name' => 'mcp-adapter-execute-ability','arguments' => ['ability_name' => 'etchwp-mcp/' . $ability,'parameters' => $input]], $session);
    if ($status !== 200 || !empty($result['result']['isError']) || empty($result['result']['structuredContent']['success'])) {
        throw new RuntimeException('Native HTTP image ability failed: ' . $ability);
    }
    return $result['result']['structuredContent']['data'];
}
try {
    if (!class_exists(\Etch\Helpers\BlockRenderer::class) || !class_exists(\Automatic_CSS\API::class)) {
        throw new RuntimeException('Supplied licensed plugins must load in this backend');
    }
    [$s,$r,$h] = imageHttp($auth, 'initialize', ['protocolVersion' => '2025-11-25','capabilities' => (object)[],'clientInfo' => ['name' => 'Disposable image HTTP proof','version' => '1']]);
    if ($s !== 200) {
        throw new RuntimeException('Initialization failed');
    }$session = $h['mcp-session-id'];
    imageHttp($auth, 'notifications/initialized', (object)[], $session);
    $p = imagecreatetruecolor(40, 20);
    ob_start();
    imagepng($p);
    $bytes = ob_get_clean();
    imagedestroy($p);
    $upload = imageAbility($auth, $session, 'manage-media', ['action' => 'upload','filename' => 'native-http-edit.png','data_base64' => base64_encode($bytes)]);
    $state = imageAbility($auth, $session, 'inspect-media', ['id' => $upload['id'],'mode' => 'variants']);
    if (($state['items'][0]['width'] ?? 0) !== 40 || ($state['items'][0]['height'] ?? 0) !== 20) {
        throw new RuntimeException('Native HTTP variant verification failed');
    }
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor"><circle cx="12" cy="7" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/></svg>';
    $block = ['blockName' => 'etch/svg', 'attrs' => ['tag' => 'svg', 'attributes' => ['src' => 'data:image/svg+xml;base64,' . base64_encode($svg), 'aria-hidden' => 'true']], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []];
    $validate = new ReflectionMethod(EtchWpMcp\BlockEditor::class, 'validateNew');
    $validate->invoke(null, $block);
    $rendered = render_block($block);
    if (!str_contains($rendered, 'M4 21v-2a8 8 0 0 1 16 0v2')) {
        throw new RuntimeException('Native SVG did not render the requested icon');
    }
    foreach (['https://example.com/icon.svg', 'data:image/svg+xml;base64,!!!'] as $bad) {
        $invalid = $block;
        $invalid['attrs']['attributes']['src'] = $bad;
        try {
            $validate->invoke(null, $invalid);
        } catch (InvalidArgumentException $error) {
            continue;
        }
        throw new RuntimeException('Unsafe SVG source was accepted');
    }
    $dirty = $block;
    $dirty['attrs']['attributes']['src'] = 'data:image/svg+xml;base64,' . base64_encode(str_replace('<circle', '<circle onload="alert(1)"', str_replace('</svg>', '<script>alert(1)</script></svg>', $svg)));
    $validate->invoke(null, $dirty);
    $clean = render_block($dirty);
    if (!str_contains($clean, '<circle') || str_contains($clean, 'onload') || str_contains($clean, '<script')) {
        throw new RuntimeException('Native SVG sanitization must preserve the icon and remove executable markup.');
    }
    $svgPost = wp_insert_post(['post_type' => 'page', 'post_title' => 'Native SVG fixture']);
    wp_set_current_user(0);
    $denied = wp_get_ability('etchwp-mcp/edit-page')->execute(['id' => $svgPost, 'expected_revision' => str_repeat('0', 64), 'operations' => [['op' => 'insert', 'block' => $block]]]);
    if (!is_wp_error($denied)) {
        throw new RuntimeException('Anonymous SVG authoring was accepted.');
    }
    wp_set_current_user(1);
    echo 'PASS native SVG rendering and negative source/permission checks', PHP_EOL;
    echo 'PASS licensed MCP HTTP upload and responsive variant inspection', PHP_EOL;
} finally {
    WP_Application_Passwords::delete_application_password(1, $password[1]['uuid']);
}
