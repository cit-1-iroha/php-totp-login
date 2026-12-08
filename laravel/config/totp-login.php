<?php

// php artisan totp-login:setup を実行すると、アプリの config/totp-login.php が作られ、こちらより優先されます。
return [
    // 2要素認証の情報を追加する、ユーザーのテーブル
    'table' => 'users',
    // Google Authenticator に表示するアプリ名
    'issuer' => env('APP_NAME', 'Laravel'),
    // Google Authenticator に表示する、ユーザーを見分ける列
    'label_field' => 'email',
    // ID・パスワードの画面の URL
    'login_url' => '/login',
    // ログイン後に開く URL
    'redirect' => '/',
];
