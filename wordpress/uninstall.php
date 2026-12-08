<?php
/**
 * プラグインを削除したときに、2要素認証の情報（専用のテーブル）と設定を消す。
 */

declare(strict_types=1);

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;
// テーブルはネットワーク全体で1つ（マルチサイトでも1回消せばよい）
$wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->base_prefix . 'php_totp_login');

// 設定はサイトごとにあるので、マルチサイトではすべてのサイトから消す
$sites = is_multisite() ? get_sites(['fields' => 'ids', 'number' => 0]) : [get_current_blog_id()];
foreach ($sites as $siteId) {
    if (is_multisite()) {
        switch_to_blog((int)$siteId);
    }
    delete_option('php_totp_login_issuer');
    delete_option('php_totp_login_db_version');
    if (is_multisite()) {
        restore_current_blog();
    }
}
