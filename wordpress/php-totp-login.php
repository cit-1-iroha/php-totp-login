<?php
/**
 * Plugin Name:       PHP TOTP Login
 * Description:       Google Authenticator の6桁の番号でログインする2要素認証を追加します。実験・検証用です。
 * Version:           0.1.0
 * Requires at least: 7.1
 * Requires PHP:      8.1
 * Author:            CIT
 * License:           MIT
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

// QR コードを作る部品（composer install で入る）。なくても、鍵の文字を手で入力すれば使える
if (is_file(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}
require_once __DIR__ . '/includes/class-totp.php';
require_once __DIR__ . '/includes/class-plugin.php';

register_activation_hook(__FILE__, [\CitTotpLogin\Plugin::class, 'activate']);
\CitTotpLogin\Plugin::register();
