# php-totp-login

[日本語](#日本語) | [English](#english)

## 日本語

Google Authenticator に表示される6桁の番号でログインする「2要素認証」を、既存の CakePHP・Laravel・WordPress に追加するためのプラグインです。

| フォルダ | 対象 |
| --- | --- |
| `cakephp/` | CakePHP 5（cakephp/authentication を使っているアプリ） |
| `laravel/` | Laravel 13（`Auth::attempt()` でログインしているアプリ） |
| `wordpress/` | WordPress 7 |

ログインは次の流れになります。

1. ID とパスワードを入力する
2. 初回だけ、画面の QR コードを Google Authenticator で読み取る
3. Google Authenticator に表示された6桁の番号を入力する

6桁の番号は、RFC 6238（TOTP：時間をもとに作る使い捨てのパスワード）という規格で計算しています。

### 規約

このソフトウェアは OSS として公開しています。利用する前に、次の内容を必ず確認してください。

- 動作保証・安全保証はしません。
- 実験・検証用です。
- 本番で使う場合は、ご自身でカスタマイズ・アップデートしたうえで使ってください。
- このソフトウェアの利用によって損害が発生しても、責任を負いません。

### 動作を確認した環境

次の組み合わせでだけ、ログインの流れが動くことを確認しています。

| 対象 | 確認した版 |
| --- | --- |
| CakePHP | CakePHP 5.4.5・cakephp/authentication 4.2.1・SQLite と MySQL 9.2.0 |
| Laravel | Laravel 13.45.0・SQLite と MySQL 9.2.0 |
| WordPress | WordPress 7.1.5・MySQL 9.2.0 |

PHP はどれも 8.4.5 で確認しています。

### CakePHP に入れる

必要なもの：PHP 8.2 以上、Composer、cakephp/authentication（Session と Form の認証）、ユーザーのテーブルの主キーが1つの列であること

CSRF 対策は、アプリの CSRF 対策のミドルウェア（`CsrfProtectionMiddleware`）に任せています。CakePHP の標準のアプリのように、`/totp-login` から始まる URL にもこのミドルウェアがかかっていることが条件です。

1. このリポジトリの `cakephp` フォルダを、アプリの `plugins/TotpLogin` としてコピーする
2. アプリのフォルダで、次を実行する

```bash
composer config repositories.totp-login path plugins/TotpLogin
composer require "cit/cakephp-totp-login:@dev"
bin/cake plugin load TotpLogin
bin/cake totp_login setup
```

3. セットアップウィザードが、ユーザーのテーブルやアプリ名などを聞き、設定ファイル（`config/totp_login.php`）を作って、テーブルに列を追加する
4. 最後に案内されるとおり、ログイン処理に1行足す

```php
$result = $this->Authentication->getResult();
if ($result && $result->isValid()) {
    return \TotpLogin\TotpLogin::start($this); // ← この1行を足す
    ...
```

スマホをなくした人などの2要素認証をリセットするときは、次を実行します（引数は、Google Authenticator に表示する列の値。例：メールアドレス）。

```bash
bin/cake totp_login reset demo@example.com
```

Google Authenticator にユーザーの ID が表示されている人（ユーザーを見分ける列の値が、文字・数字でない人）は、`--id` で ID を指定します。

```bash
bin/cake totp_login reset --id 5
```

### Laravel に入れる

必要なもの：PHP 8.3 以上、Composer、`getLastAttempted()` を持つ認証ガードでログインしていること（Laravel 標準の `session` ドライバーのガード `SessionGuard` など。持たない独自のガードでは、正しいパスワードでもエラーになります）

1. このリポジトリの `laravel` フォルダを、アプリの `packages/totp-login` としてコピーする
2. アプリのフォルダで、次を実行する

```bash
composer config repositories.totp-login path packages/totp-login
composer require "cit/totp-login:@dev"
php artisan totp-login:setup
```

3. セットアップウィザードが、ユーザーのテーブルやアプリ名などを聞き、設定ファイル（`config/totp-login.php`）とマイグレーションを作って、テーブルに列を追加する。設定のキャッシュ（`php artisan config:cache`）を使っているときは、ウィザードのあとに `php artisan config:cache` をもう一度実行する（しないと、書き換えた設定が使われない）
4. 最後に案内されるとおり、ログイン処理の `Auth::attempt()` を、次のように置き換える（パスワードが違えば `null` が返るので、そのあとに今までの失敗の処理を書く）

```php
if ($response = \Cit\TotpLogin\TotpLogin::attempt($request, $credentials, $request->boolean('remember'))) {
    return $response;
}
```

`TotpLogin::attempt()` は、中で `Auth::validate()` を使ってパスワードを確かめるだけで、ログインはさせません。6桁の番号が通ったところで、初めてログイン済みにします。そのため、`Auth::attempt()` が出す Laravel のイベント（`Attempting`・`Failed`）は出なくなります。`Login` のイベントは、番号が通ったときに1回出ます。また、`Auth::attempt()` がログインのときに行う、パスワードの保存形式の自動更新（再ハッシュ）も行われなくなります。

スマホをなくした人などの2要素認証をリセットするときは、次を実行します（引数は、Google Authenticator に表示する列の値。例：メールアドレス）。

```bash
php artisan totp-login:reset demo@example.com
```

### WordPress に入れる

必要なもの：PHP 8.1 以上。QR コードを表示するには Composer も必要

1. このリポジトリの `wordpress` フォルダを、`wp-content/plugins/php-totp-login` としてコピーする
2. そのフォルダで `composer install` を実行する（実行しなくても、QR コードの代わりに表示される鍵の文字を Google Authenticator に手で入力すれば使える）
3. 管理画面の「プラグイン」で「PHP TOTP Login」を有効にする
4. 「設定」→「PHP TOTP Login」で、準備ができているかを確認し、Google Authenticator に表示する名前を決める

ログイン処理への書き足しはいりません。

- 有効にしている間は、まだ QR コードを登録していないユーザー（リセットされたユーザーを含む）が、次にログインしたときに登録を求められます。登録済みのユーザーは、6桁の番号を入力します。
- スマホをなくしたユーザーは、ほかの管理者が「ユーザー」からそのユーザーの編集画面を開き、「2要素認証をリセットする」にチェックを入れて保存すると、登録からやり直せます。ログイン中のユーザーは、自分のプロフィール画面でもリセットできます。
- 2要素認証の情報を保存するテーブルを作れない・書き込めないとき（データベースの権限が足りないなど）は、安全のため、管理者を含めて新しくログインできなくなります。すでにログインしている人は、そのまま使えます。
- 管理者が全員ログインできなくなったときは、原因に合わせて次の手順で戻します。どちらも、フォルダの名前を変えている間は、このプラグインの2要素認証は効きません。
  - テーブルを作れない・書き込めないとき
    1. `wp-content/plugins/php-totp-login` のフォルダの名前を一時的に変える（プラグインが止まり、ID・パスワードだけでログインできるようになる）
    2. ログインして、データベースを直す
    3. フォルダの名前を元に戻し、管理画面でプラグインを有効にし直して、2要素認証が動くことを確かめる
  - 管理者全員がスマホをなくしたとき（管理者が1人のときも含む）
    1. `wp-content/plugins/php-totp-login` のフォルダの名前を一時的に変える
    2. ID・パスワードだけでログインする
    3. ログインしたまま、フォルダの名前を元に戻し、管理画面でプラグインを有効にし直す
    4. ログインしたまま、自分のプロフィール画面で「2要素認証をリセットする」にチェックを入れて保存する
    5. ログアウトしてログインし直し、QR コードを登録して、2要素認証が動くことを確かめる
- パスワードでの XML-RPC のログインは止めます。XML-RPC を使うときは、アプリケーションパスワードを使ってください。
- 2要素認証の情報は、専用のテーブル（`wp_php_totp_login` など。頭の部分はサイトの設定による）に、ユーザーごとに1行で保存します。プラグインを有効にしたとき（更新したときも）に作り、プラグインを削除すると消えます。ユーザーを削除すると、そのユーザーの行も消えます。
- マルチサイトでは、ユーザーの情報と同じく、ネットワーク全体で1つのテーブルを使います。

### 入っている安全対策

- ID・パスワードが通っても、6桁の番号を確かめるまではログイン済みにしません
- 2段階目が通ったときに、ログイン状態を作り直します
- フォームに CSRF 対策のトークンを入れています
- 6桁の番号を5回続けて間違えると、5分間入力できなくなります
- 一度使った6桁の番号は、もう一度使えません
- 同時にリクエストが届いても、同じ番号で2回通ったり、5回より多く試せたりしないように、条件を付けて書き込み、書けたときだけ通します
- 保存されている鍵が空や壊れているときは、照合せずに、管理者に再設定を依頼するよう案内します
- ID・パスワードが通ってから5分を過ぎると、ID・パスワードの入力からやり直しになります
- ID・パスワードが通ったあとに2要素認証がリセットされた（または登録された）ときも、ID・パスワードの入力からやり直しになります

### 6桁の番号の計算のテスト

3つのフォルダの番号を計算するファイル（`cakephp/src/Totp.php`・`laravel/src/Totp.php`・`wordpress/includes/class-totp.php`）が、RFC 6238 の見本の値と同じ番号を出すかを確かめます。

```bash
php tests/check-totp.php
```

### ライセンス

MIT License（詳しくは `LICENSE` を見てください）

## English

Plugins that add two-factor authentication with the 6-digit codes shown in Google Authenticator to existing CakePHP, Laravel, and WordPress sites.

| Folder | Target |
| --- | --- |
| `cakephp/` | CakePHP 5 (apps that use cakephp/authentication) |
| `laravel/` | Laravel 13 (apps that log in with `Auth::attempt()`) |
| `wordpress/` | WordPress 7 |

The login flow is:

1. Enter your ID and password
2. On first login only, scan the QR code on the screen with Google Authenticator
3. Enter the 6-digit code shown in Google Authenticator

The 6-digit codes are calculated according to RFC 6238 (TOTP: Time-based One-Time Password).

### Terms

This software is published as open source. Please read the following before using it.

- There is no guarantee that it works correctly or that it is secure.
- It is intended for experiments and testing only.
- If you use it in production, customize and update it yourself before doing so.
- We accept no responsibility for any damage caused by using this software.

### Tested environments

The login flow has been confirmed to work only with the following combinations.

| Target | Tested versions |
| --- | --- |
| CakePHP | CakePHP 5.4.5, cakephp/authentication 4.2.1, SQLite and MySQL 9.2.0 |
| Laravel | Laravel 13.45.0, SQLite and MySQL 9.2.0 |
| WordPress | WordPress 7.1.5, MySQL 9.2.0 |

All were tested with PHP 8.4.5.

### Installing on CakePHP

Requirements: PHP 8.2 or later, Composer, cakephp/authentication (Session and Form authenticators), and a users table whose primary key is a single column

CSRF protection is left to your app's CSRF middleware (`CsrfProtectionMiddleware`). It must also apply to URLs starting with `/totp-login`, as it does in a standard CakePHP app.

1. Copy the `cakephp` folder of this repository into your app as `plugins/TotpLogin`
2. Run the following in your app folder

```bash
composer config repositories.totp-login path plugins/TotpLogin
composer require "cit/cakephp-totp-login:@dev"
bin/cake plugin load TotpLogin
bin/cake totp_login setup
```

3. The setup wizard asks for the users table, the app name, and so on, creates the config file (`config/totp_login.php`), and adds columns to the table
4. As shown at the end, add one line to your login action

```php
$result = $this->Authentication->getResult();
if ($result && $result->isValid()) {
    return \TotpLogin\TotpLogin::start($this); // ← add this line
    ...
```

To reset two-factor authentication for a user (for example, one who lost their phone), run the following. The argument is the value of the column shown in Google Authenticator, such as the email address.

```bash
bin/cake totp_login reset demo@example.com
```

For a user whose ID is shown in Google Authenticator (because the value of the column that identifies users is not text or a number), specify the ID with `--id`.

```bash
bin/cake totp_login reset --id 5
```

### Installing on Laravel

Requirements: PHP 8.3 or later, Composer, and an authentication guard that has `getLastAttempted()` (such as `SessionGuard`, the guard for Laravel's standard `session` driver; with a custom guard that lacks it, login fails with an error even with the correct password)

1. Copy the `laravel` folder of this repository into your app as `packages/totp-login`
2. Run the following in your app folder

```bash
composer config repositories.totp-login path packages/totp-login
composer require "cit/totp-login:@dev"
php artisan totp-login:setup
```

3. The setup wizard asks for the users table, the app name, and so on, creates the config file (`config/totp-login.php`) and a migration, and adds columns to the table. If you use configuration caching (`php artisan config:cache`), run `php artisan config:cache` again after the wizard (otherwise the updated settings are not used)
4. As shown at the end, replace `Auth::attempt()` in your login code as follows (it returns `null` if the password is wrong, so put your existing failure handling after it)

```php
if ($response = \Cit\TotpLogin\TotpLogin::attempt($request, $credentials, $request->boolean('remember'))) {
    return $response;
}
```

`TotpLogin::attempt()` uses `Auth::validate()` internally, so it only checks the password and does not log the user in. The user is logged in only after the 6-digit code is accepted. Because of this, the Laravel events fired by `Auth::attempt()` (`Attempting`, `Failed`) are no longer fired. The `Login` event fires once, when the code is accepted. The automatic password rehashing that `Auth::attempt()` performs at login is also no longer done.

To reset two-factor authentication for a user (for example, one who lost their phone), run the following. The argument is the value of the column shown in Google Authenticator, such as the email address.

```bash
php artisan totp-login:reset demo@example.com
```

### Installing on WordPress

Requirements: PHP 8.1 or later. Composer is also needed to show the QR code

1. Copy the `wordpress` folder of this repository to `wp-content/plugins/php-totp-login`
2. Run `composer install` in that folder (without it, the plugin still works if users type the key shown instead of the QR code into Google Authenticator)
3. Activate "PHP TOTP Login" on the Plugins screen
4. Open Settings → PHP TOTP Login to check that everything is ready and to set the name shown in Google Authenticator

No changes to the login code are needed.

- While the plugin is active, users who have not registered the QR code yet (including users whose two-factor authentication was reset) are asked to register it at their next login. Users who have registered enter the 6-digit code.
- If a user loses their phone, another administrator can open that user's edit screen under Users, check "2要素認証をリセットする" (reset two-factor authentication), and save. The user then registers again. A logged-in user can also reset it on their own profile screen.
- If the table for two-factor data cannot be created or written to (for example, because of missing database permissions), no one, including administrators, can complete a new login, for safety. Users who are already logged in can continue.
- If all administrators are locked out, recover as follows depending on the cause. In both cases, two-factor authentication by this plugin is off while the folder is renamed.
  - When the table cannot be created or written to
    1. Temporarily rename the `wp-content/plugins/php-totp-login` folder (the plugin stops and users can log in with their ID and password only)
    2. Log in and repair the database
    3. Rename the folder back, reactivate the plugin on the admin screen, and check that two-factor authentication works
  - When all administrators lost their phones (including when there is only one administrator)
    1. Temporarily rename the `wp-content/plugins/php-totp-login` folder
    2. Log in with your ID and password only
    3. While still logged in, rename the folder back and reactivate the plugin on the admin screen
    4. While still logged in, check "2要素認証をリセットする" (reset two-factor authentication) on your own profile screen and save
    5. Log out, log in again, register the QR code, and check that two-factor authentication works
- Password logins over XML-RPC are blocked. Use application passwords for XML-RPC.
- Two-factor data is stored in a dedicated table (such as `wp_php_totp_login`; the prefix depends on your site), one row per user. The table is created when the plugin is activated (and when it is updated), and removed when the plugin is deleted. When a user is deleted, that user's row is also removed.
- On multisite, one table is shared by the whole network, in the same way as user data.

### Security measures included

- A user is not logged in until the 6-digit code has been checked, even after the ID and password are accepted
- The login session is recreated when the second step succeeds
- Forms include a CSRF token
- After 5 wrong 6-digit codes in a row, input is locked for 5 minutes
- A 6-digit code that has already been used cannot be used again
- Data is written with conditions, and a login succeeds only if the write succeeds, so simultaneous requests cannot reuse the same code or try more than 5 codes
- If the saved key is empty or broken, the code is not checked and the user is asked to contact an administrator to reset it
- If 5 minutes pass after the ID and password are accepted, the user must start again from the ID and password
- If two-factor authentication is reset (or registered) after the ID and password are accepted, the user must also start again from the ID and password

### Test for the 6-digit code calculation

Checks that the code calculation file in each of the three folders (`cakephp/src/Totp.php`, `laravel/src/Totp.php`, `wordpress/includes/class-totp.php`) produces the same codes as the RFC 6238 test values.

```bash
php tests/check-totp.php
```

### License

MIT License (see `LICENSE` for details)
