<?php

// phpcs:disable PSR1.Files.SideEffects -- WordPress view, rendered only by OAuth::authorize().

declare(strict_types=1);

defined('ABSPATH') || exit;
?>
<!doctype html>
<html lang="<?php echo esc_attr(get_bloginfo('language')); ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Connect WordPress MCP</title>
    <style nonce="<?php echo esc_attr($styleNonce); ?>">
        * { box-sizing: border-box; }
        body { margin: 0; padding: 40px 16px; background: #f0f0f1; color: #1d2327; font: 16px/1.55 -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; }
        main { max-width: 620px; margin: auto; padding: 32px; background: #fff; border: 1px solid #c3c4c7; border-radius: 8px; box-shadow: 0 2px 8px #00000008; }
        .brand { margin: 0 0 20px; color: #50575e; font-size: 14px; }
        h1 { font-size: 26px; line-height: 1.25; margin: 0 0 16px; }
        dl { padding: 16px; background: #f6f7f7; border-radius: 4px; overflow-wrap: anywhere; }
        dt { font-size: 13px; color: #50575e; margin-top: 12px; } dt:first-child { margin-top: 0; }
        dd { margin: 2px 0 0; font-weight: 600; }
        .notice { border-left: 4px solid #dba617; padding: 12px 16px; background: #fcf9e8; }
        .muted { font-size: 14px; color: #50575e; }
        form { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 24px; }
        button { min-height: 44px; padding: 10px 20px; border: 1px solid #2271b1; border-radius: 4px; background: #2271b1; color: #fff; font: inherit; font-weight: 600; cursor: pointer; }
        button:hover { background: #135e96; } button:focus-visible { outline: 3px solid #72aee6; outline-offset: 3px; }
        button.secondary { color: #2271b1; background: #fff; } button.secondary:hover { background: #f0f6fc; }
        @media (max-width: 480px) { body { padding: 16px; } main { padding: 24px 20px; } form button { width: 100%; } }
    </style>
</head>
<body>
<main aria-labelledby="consent-title">
    <p class="brand">WordPress MCP · Etch WP MCP</p>
    <h1 id="consent-title">Connect to your WordPress site</h1>
    <p><strong><?php echo esc_html($data['name']); ?></strong> wants to use the MCP service on <?php echo esc_html(get_bloginfo('name')); ?>.</p>
    <dl>
        <dt>WordPress account</dt><dd><?php echo esc_html(wp_get_current_user()->user_login); ?></dd>
        <dt>Client name — unverified</dt><dd><?php echo esc_html($data['name']); ?></dd>
        <dt>Return address</dt><dd><?php echo esc_html($data['redirect_uri']); ?></dd>
    </dl>
    <p class="notice">This connection may perform <strong>read and write operations</strong>, including changes or deletions, according to your WordPress permissions and available MCP abilities.</p>
    <p>Access includes WordPress, Etch and other plugins' MCP-exposed abilities, resources and prompts. Enabling new abilities can change what this connection can do. Each operation remains subject to its existing permission checks.</p>
    <p class="muted">Authorize only a client you trust. Access lasts up to 30 days. You can revoke it at any time from your WordPress profile. This does not grant general WordPress REST API access.</p>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="etchwp_mcp_authorize">
        <input type="hidden" name="pending" value="<?php echo esc_attr($pending); ?>">
        <?php wp_nonce_field('etchwp-consent:' . $pending, '_wpnonce', false); ?>
        <button name="decision" value="allow">Allow MCP access</button>
        <button class="secondary" name="decision" value="deny">Cancel</button>
    </form>
</main>
</body>
</html>
