<?php
declare(strict_types=1);

namespace CitTotpLogin;

use chillerlan\QRCode\QRCode;
use Throwable;
use WP_Error;
use WP_Session_Tokens;
use WP_User;

/**
 * ログインの2段階目（6桁の番号）を追加する。
 *
 * 流れ：
 * 1. ID・パスワードが通ると（wp_login）、ログインを取り消して「番号待ち」にする
 * 2. wp-login.php?action=php_totp_login で、初回は QR コード、2回目以降は6桁の番号を確かめる
 * 3. 番号が正しければ、ログイン済みにする
 *
 * 2要素認証の情報は、専用のテーブル（{接頭辞}php_totp_login）に、ユーザーIDを主キーにして1人1行で保存する。
 * マルチサイトでも、ユーザーの情報と同じく、ネットワーク全体で1つのテーブルを使う。
 * 同時にリクエストが届いても、同じ番号で2回通ったり、5回より多く試せたりしないように、
 * 書き込みはすべて「条件付きの UPDATE」で行い、更新できた件数で成否を決める。
 */
final class Plugin
{
    /** 6桁の番号をこの回数まちがえたら、一時的に入力できなくする */
    public const MAX_ATTEMPTS = 5;
    /** 入力できなくする秒数 */
    public const LOCK_SECONDS = 300;
    /** ID・パスワードが通ってから、6桁の番号を入れるまでの制限時間（秒） */
    public const PENDING_TTL = 300;

    private const ACTION = 'php_totp_login';
    private const COOKIE = 'php_totp_login';
    private const OPTION_ISSUER = 'php_totp_login_issuer';
    private const OPTION_DB_VERSION = 'php_totp_login_db_version';
    private const DB_VERSION = '2';
    /** テーブルに必要な列（すべてそろっていることを確かめてから、更新済みと記録する） */
    private const TABLE_COLUMNS = ['user_id', 'secret', 'enabled', 'last_step', 'failed_attempts', 'locked_until', 'generation'];

    /** ID・パスワードが通ったときに作られた、ログイン状態の記録（取り消すために覚えておく） */
    private static ?string $sessionToken = null;
    /** 2段階目が通ってログイン済みにしている最中か */
    private static bool $completing = false;

    public static function register(): void
    {
        // プラグインを更新したときにも、テーブルを用意する（更新では有効化の処理が動かないため）
        if (get_option(self::OPTION_DB_VERSION) !== self::DB_VERSION) {
            self::install();
        }
        add_action('set_logged_in_cookie', [self::class, 'captureSessionToken'], 10, 6);
        add_action('wp_login', [self::class, 'onLogin'], 10, 2);
        add_action('login_form_' . self::ACTION, [self::class, 'handlePage']);
        add_filter('authenticate', [self::class, 'blockXmlrpcPassword'], 100, 1);
        add_action('admin_menu', [self::class, 'adminMenu']);
        add_action('admin_init', [self::class, 'registerSettings']);
        // リセットの欄は、ほかのユーザーの編集画面と、自分のプロフィール画面の両方に出す（管理者が1人でも戻せるように）
        add_action('edit_user_profile', [self::class, 'profileField']);
        add_action('show_user_profile', [self::class, 'profileField']);
        add_action('edit_user_profile_update', [self::class, 'profileSave']);
        add_action('personal_options_update', [self::class, 'profileSave']);
        add_action('deleted_user', [self::class, 'onDeletedUser'], 10, 1);
    }

    public static function activate(): void
    {
        add_option(self::OPTION_ISSUER, get_bloginfo('name'));
        self::install();
    }

    /**
     * 専用のテーブルを作る。ユーザーIDが主キーなので、1人1行をデータベースが保証する。
     */
    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$table} (
  user_id bigint(20) unsigned NOT NULL,
  secret varchar(64) NOT NULL DEFAULT '',
  enabled tinyint(1) NOT NULL DEFAULT 0,
  last_step bigint(20) NULL,
  failed_attempts int(11) NOT NULL DEFAULT 0,
  locked_until bigint(20) NOT NULL DEFAULT 0,
  generation int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY  (user_id)
) {$charset};");
        // 必要な列がすべてそろったときだけ、更新済みと記録する（そろわなければ、次の読み込みでもう一度試す）
        if (self::tableReady()) {
            update_option(self::OPTION_DB_VERSION, self::DB_VERSION);
        }
    }

    public static function captureSessionToken($cookie, $expire, $expiration, $userId, $scheme, $token): void
    {
        self::$sessionToken = is_string($token) ? $token : null;
    }

    /**
     * ID・パスワードが通ったとき。ログインを取り消して「番号待ち」にし、6桁の番号の画面へ移る。
     */
    public static function onLogin($userLogin, $user): void
    {
        if (self::$completing || !$user instanceof WP_User) {
            return;
        }

        // ログイン済みの状態を取り消す
        if (self::$sessionToken !== null) {
            WP_Session_Tokens::get_instance($user->ID)->destroy(self::$sessionToken);
        }
        wp_clear_auth_cookie();
        wp_set_current_user(0);

        $row = self::ensureRow($user->ID);
        if ($row === null) {
            // 2要素認証の情報を用意できない（保存できない）ときは、ログインさせない
            self::saveFailed();
        }

        $redirect = $_REQUEST['redirect_to'] ?? '';
        $token = bin2hex(random_bytes(32));
        $saved = set_transient(self::key($token), [
            'id' => $user->ID,
            'at' => time(),
            'remember' => !empty($_POST['rememberme']),
            'redirect' => is_string($redirect) ? wp_unslash($redirect) : '',
            'secret' => '',
            // リセットや登録で変わる世代番号を覚えておく（変わっていたら、番号待ちを無効にする）
            'generation' => (int)$row['generation'],
        ], self::PENDING_TTL);
        if (!$saved) {
            // 番号待ちの情報を保存できないときは、ログインさせない
            self::saveFailed();
        }
        self::setCookie($token, time() + self::PENDING_TTL);

        wp_safe_redirect(self::pageUrl());
        exit;
    }

    /**
     * wp-login.php?action=php_totp_login の画面。
     */
    public static function handlePage(): void
    {
        nocache_headers();
        $cookie = $_COOKIE[self::COOKIE] ?? '';
        $token = is_string($cookie) ? $cookie : '';
        $pending = self::pending($token);
        $user = $pending === null ? false : get_userdata((int)$pending['id']);
        $row = $user instanceof WP_User ? self::readRow($user->ID) : null;
        // 番号待ちでない、またはパスワードが通ったあとにリセット・再登録された（状態が変わった）ときは、
        // ID・パスワードの入力からやり直してもらう
        if (!$user instanceof WP_User || $row === null || (int)$row['generation'] !== ($pending['generation'] ?? null)) {
            if ($token !== '') {
                delete_transient(self::key($token));
                self::setCookie('', time() - 3600);
            }
            wp_safe_redirect(wp_login_url());
            exit;
        }

        $enabled = (int)$row['enabled'] === 1;
        // 鍵が空や壊れているときは、照合せずに再設定を案内する
        $broken = $enabled && !Totp::isValidSecret((string)$row['secret']);
        $lockedFor = self::lockedFor($row);
        // ロック中は入力欄を出さないので、鍵も QR コードも作らない
        if (!$enabled && $pending['secret'] === '' && $lockedFor === 0) {
            // 確認が終わるまでは、秘密の鍵をテーブルに保存せず、番号待ちの情報に置いておく
            $pending['secret'] = Totp::generateSecret();
            if (!set_transient(self::key($token), $pending, max(1, self::PENDING_TTL - (time() - (int)$pending['at'])))) {
                // 鍵を保存できないと、QR コードを読み取っても毎回違う鍵と照合することになるので、止める
                self::saveFailed();
            }
        }
        if ($broken) {
            error_log(sprintf('PHP TOTP Login: 2要素認証の鍵の形が正しくありません（user_id=%d）。ユーザーの編集画面でリセットしてください。', $user->ID));
        }

        $error = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $nonce = $_POST['_wpnonce'] ?? '';
            if (!is_string($nonce) || !wp_verify_nonce($nonce, self::nonceAction($token))) {
                wp_die('不正なリクエストです。画面を開き直してください。', '', ['response' => 403]);
            }
            if (!$broken && $lockedFor === 0) {
                // 書き込みに失敗したとき（データベースの障害など）は、番号の間違いと区別して、ログインを止める
                try {
                    $justLocked = self::checkCode($user, $row, $enabled, $pending, $token);
                } catch (SaveFailed $e) {
                    self::saveFailed();
                }
                // 通らなかったあとの状態を1回だけ読み直し、世代の確認とロックの残り時間に使う
                $latest = self::readRow($user->ID);
                // 通らなかったのが、照合の途中でリセット・登録された（世代が変わった）せいなら、番号の間違いではないので、やり直しへ
                if ($latest === null || (int)$latest['generation'] !== (int)$pending['generation']) {
                    delete_transient(self::key($token));
                    self::setCookie('', time() - 3600);
                    wp_safe_redirect(wp_login_url());
                    exit;
                }
                $lockedFor = $justLocked ? self::LOCK_SECONDS : self::lockedFor($latest);
                $error = $lockedFor > 0 ? '' : '番号が違います。';
            }
        }

        self::render($user, $enabled, $broken, $lockedFor, $pending, $token, $error);
        exit;
    }

    /**
     * 6桁の番号を確かめる。通ればログイン済みにして終わる（戻らない）。通らなければ、今ロックしたかを返す。
     */
    private static function checkCode(WP_User $user, array $row, bool $enabled, array $pending, string $token): bool
    {
        // 照合の前に、試行の枠を1つ取る（失敗の回数を1増やす）。取れなかったとき（同時に届いたほかのリクエストが、先に使い切った）は照合しない
        if (self::reserveAttempt($user->ID, (int)$pending['generation'])) {
            $input = $_POST['code'] ?? '';
            $code = is_string($input) ? sanitize_text_field(wp_unslash($input)) : '';
            if ($enabled) {
                $secret = (string)$row['secret'];
                $step = Totp::verify($secret, $code, $row['last_step'] === null ? null : (int)$row['last_step']);
                // 書けたときだけ通す（同時に同じ番号が届いても、照合中にリセットされても、書けるのは正しい1件だけ）
                if ($step !== null && self::recordSuccess($user->ID, $secret, $step, (int)$pending['generation'])) {
                    self::completeLogin($user, $pending, $token);
                }
            } else {
                $step = Totp::verify((string)$pending['secret'], $code);
                if ($step !== null && self::enable($user->ID, (string)$pending['secret'], $step, (int)$pending['generation'])) {
                    self::completeLogin($user, $pending, $token);
                }
            }
        }

        return self::lockIfExhausted($user->ID, (int)$pending['generation']);
    }

    /**
     * パスワードでの XML-RPC のログインを止める（2段階目を通らずにログインできてしまうため）。
     * アプリケーションパスワードでのログインは止めない。
     */
    public static function blockXmlrpcPassword($user)
    {
        if (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST && $user instanceof WP_User
            && !did_action('application_password_did_authenticate')) {
            return new WP_Error('php_totp_login_xmlrpc', '2要素認証を使っているため、パスワードでの XML-RPC のログインはできません。アプリケーションパスワードを使ってください。');
        }

        return $user;
    }

    // ---------------------------------------------------------------- 管理画面（セットアップの案内）

    public static function adminMenu(): void
    {
        add_options_page('PHP TOTP Login', 'PHP TOTP Login', 'manage_options', 'php-totp-login', [self::class, 'settingsPage']);
    }

    public static function registerSettings(): void
    {
        register_setting('php_totp_login', self::OPTION_ISSUER, [
            'type' => 'string',
            'sanitize_callback' => 'sanitize_text_field',
            'default' => get_bloginfo('name'),
        ]);
    }

    public static function settingsPage(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $phpOk = version_compare(PHP_VERSION, '8.1.0', '>=');
        $qrOk = class_exists(QRCode::class);
        $tableOk = self::tableReady();
        ?>
<div class="wrap">
<h1>PHP TOTP Login</h1>

<h2>1. 準備の確認</h2>
<table class="widefat striped" style="max-width: 760px">
<tr><td>PHP 8.1 以上</td><td><?php echo esc_html($phpOk ? 'OK（' . PHP_VERSION . '）' : 'NG（' . PHP_VERSION . '）'); ?></td></tr>
<tr><td>2要素認証の情報を保存するテーブル</td><td><?php echo esc_html($tableOk
    ? 'OK（' . self::table() . '）'
    : 'ないか、列が足りません。データベースの権限などを確かめてから、このプラグインをいったん無効にし、もう一度有効にしてください。'); ?></td></tr>
<tr><td>QR コードを作る部品</td><td><?php echo esc_html($qrOk
    ? 'OK'
    : '入っていません。このプラグインのフォルダで composer install を実行してください。入っていなくても、QR コードの代わりに表示される鍵の文字を Google Authenticator に手で入力すれば使えます。'); ?></td></tr>
</table>

<h2>2. 設定</h2>
<form method="post" action="options.php">
<?php settings_fields('php_totp_login'); ?>
<table class="form-table" role="presentation">
<tr>
<th scope="row"><label for="php_totp_login_issuer">Google Authenticator に表示する名前</label></th>
<td><input type="text" class="regular-text" id="php_totp_login_issuer" name="<?php echo esc_attr(self::OPTION_ISSUER); ?>" value="<?php echo esc_attr((string)get_option(self::OPTION_ISSUER, get_bloginfo('name'))); ?>"></td>
</tr>
</table>
<?php submit_button(); ?>
</form>

<h2>3. 使い方</h2>
<ul style="list-style: disc; padding-left: 20px; max-width: 760px">
<li>このプラグインを有効にしている間は、まだ QR コードを登録していないユーザー（リセットされたユーザーを含む）が、次にログインしたときに登録を求められます。登録済みのユーザーは、6桁の番号を入力します。</li>
<li>スマホをなくしたユーザーは、ほかの管理者が「ユーザー」からそのユーザーの編集画面を開き、「2要素認証をリセットする」にチェックを入れて保存すると、次のログインで QR コードの登録からやり直せます。ログイン中のユーザーは、自分のプロフィール画面でもリセットできます。</li>
<li>このテーブルを作れない・書き込めないときは、安全のため、管理者を含めて新しくログインできなくなります（すでにログインしている人はそのまま使えます）。</li>
<li>管理者が全員ログインできなくなったときは、サーバーの wp-content/plugins/php-totp-login のフォルダの名前を一時的に変えます（その間は、このプラグインの2要素認証は効きません）。戻し方は README を見てください。</li>
<li>パスワードでの XML-RPC のログインは止めます。XML-RPC を使うときは、アプリケーションパスワードを使ってください。</li>
<li>このプラグインを削除すると、2要素認証の情報（専用のテーブル）も消えます。</li>
</ul>
</div>
        <?php
    }

    public static function profileField(WP_User $user): void
    {
        if (!current_user_can('edit_user', $user->ID)) {
            return;
        }
        $row = self::readRow($user->ID);
        $enabled = $row !== null && (int)$row['enabled'] === 1;
        ?>
<h2>2要素認証（PHP TOTP Login）</h2>
<table class="form-table" role="presentation">
<tr>
<th scope="row">状態</th>
<td><?php echo esc_html($enabled ? '設定済み' : 'まだ設定していません'); ?></td>
</tr>
<tr>
<th scope="row">リセット</th>
<td><label><input type="checkbox" name="php_totp_login_reset" value="1"> 2要素認証をリセットする（次のログインで QR コードの登録からやり直します）</label></td>
</tr>
</table>
        <?php
    }

    public static function profileSave($userId): void
    {
        if (!current_user_can('edit_user', (int)$userId) || empty($_POST['php_totp_login_reset'])) {
            return;
        }
        global $wpdb;
        // 行は消さずに初期の値で上書きし、世代番号を1増やす（リセット前に始めた番号待ちや照合は、すべて通らなくなる）
        $result = $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::table() . ' SET secret = %s, enabled = 0, last_step = NULL, failed_attempts = 0, locked_until = 0,'
            . ' generation = generation + 1 WHERE user_id = %d',
            '',
            (int)$userId,
        ));
        if ($result === false) {
            // 0 は「行がない（まだ一度もログインしていない）」なので、リセットするものがない。false だけが失敗
            wp_die('2要素認証をリセットできませんでした。データベースの状態を確かめてから、もう一度保存してください。', '', ['response' => 500, 'back_link' => true]);
        }
    }

    /**
     * ユーザーが削除されたとき、2要素認証の情報も消す。
     * マルチサイトで「サイトから外した」だけのとき（ユーザーは残っている）は消さない。
     */
    public static function onDeletedUser($userId): void
    {
        if (get_userdata((int)$userId) !== false) {
            return;
        }
        global $wpdb;
        $wpdb->delete(self::table(), ['user_id' => (int)$userId], ['%d']);
    }

    // ---------------------------------------------------------------- 内部の処理

    private static function completeLogin(WP_User $user, array $pending, string $token): never
    {
        delete_transient(self::key($token));
        self::setCookie('', time() - 3600);

        self::$completing = true;
        wp_set_auth_cookie($user->ID, (bool)$pending['remember']);
        wp_set_current_user($user->ID);

        $requested = (string)$pending['redirect'];
        $redirect = apply_filters('login_redirect', $requested !== '' ? $requested : admin_url(), $requested, $user);
        wp_safe_redirect((string)$redirect);
        exit;
    }

    private static function render(WP_User $user, bool $enabled, bool $broken, int $lockedFor, array $pending, string $token, string $error): void
    {
        $errors = $error !== '' ? new WP_Error('php_totp_login', esc_html($error)) : null;
        login_header($enabled ? '6桁の番号の確認' : '2要素認証の設定', '', $errors);
        ?>
<form name="php_totp_login" id="loginform" method="post" action="<?php echo esc_url(self::pageUrl()); ?>">
<?php if (!$enabled && $lockedFor === 0): ?>
<?php
            $qr = '';
            $hasQrLibrary = class_exists(QRCode::class);
            if ($hasQrLibrary) {
                // QR コードに入れる文字列。手入力だけの画面では使わないので、QR コードを出すときだけ作る
                $uri = Totp::provisioningUri((string)$pending['secret'], $user->user_login, (string)get_option(self::OPTION_ISSUER, get_bloginfo('name')));
                // QR コードを作れないとき（入れる文字が長すぎるなど）は、QR コードを出さずに、鍵の文字の手入力で登録してもらう
                try {
                    $qr = (new QRCode())->render($uri);
                } catch (Throwable $e) {
                    error_log('PHP TOTP Login: QR コードを作れませんでした（' . $e->getMessage() . '）。アプリ名などが長すぎないかを確かめてください。');
                }
            }
            if ($qr !== ''):
                ?>
<p>スマホの Google Authenticator でこの QR コードを読み取ってください。</p>
<p><img src="<?php echo esc_attr($qr); ?>" alt="2要素認証の QR コード" width="240" height="240"></p>
<p>読み取れない場合は、次の文字を手で入力してください。<br><code><?php echo esc_html((string)$pending['secret']); ?></code></p>
<?php elseif ($hasQrLibrary): ?>
<p>QR コードを作れなかったため、QR コードを表示できません。次の文字を Google Authenticator に手で入力してください。<br><code><?php echo esc_html((string)$pending['secret']); ?></code></p>
<?php else: ?>
<p>QR コードを作る部品が入っていないため、QR コードを表示できません。次の文字を Google Authenticator に手で入力してください。<br><code><?php echo esc_html((string)$pending['secret']); ?></code></p>
<?php endif; ?>
<?php endif; ?>
<?php if ($broken): ?>
<p>2要素認証の設定に問題があるため、ログインできません。管理者に再設定を依頼してください。</p>
<?php elseif ($lockedFor > 0): ?>
<p>番号を続けて間違えたため、<?php echo esc_html((string)$lockedFor); ?> 秒ほど入力できません。時間をおいて、ID・パスワードの入力からやり直してください。</p>
<?php else: ?>
<p>
<label for="code"><?php echo esc_html($enabled ? 'Google Authenticator に表示された6桁の番号' : 'アプリに表示された6桁の番号'); ?></label>
<input type="text" name="code" id="code" class="input" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required>
</p>
<?php wp_nonce_field(self::nonceAction($token)); ?>
<p class="submit"><input type="submit" class="button button-primary button-large" value="<?php echo esc_attr($enabled ? 'ログイン' : '設定してログイン'); ?>"></p>
<?php endif; ?>
</form>
        <?php
        login_footer('code');
    }

    private static function pending(string $token): ?array
    {
        if ($token === '' || !ctype_xdigit($token)) {
            return null;
        }
        $pending = get_transient(self::key($token));
        if (!is_array($pending) || time() - (int)$pending['at'] > self::PENDING_TTL) {
            return null;
        }

        return $pending;
    }

    /**
     * 2要素認証の情報の行を返す。まだなければ作る。作れなかったときは null。
     */
    private static function ensureRow(int $userId): ?array
    {
        $row = self::readRow($userId);
        if ($row !== null) {
            return $row;
        }
        global $wpdb;
        // 主キーが同じ行がすでにあれば何もしない（同時に作られても1行になる）
        $wpdb->query($wpdb->prepare('INSERT IGNORE INTO ' . self::table() . ' (user_id) VALUES (%d)', $userId));

        return self::readRow($userId);
    }

    private static function readRow(int $userId): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE user_id = %d', $userId), ARRAY_A);

        return is_array($row) ? $row : null;
    }

    /**
     * 照合の前に、試行の枠を1つ取る（失敗の回数を1増やす。5回未満で、ロック中でないときだけ）。取れたら true。
     * リセット前に始めた番号待ち（世代番号が違う）からのリクエストは、今の世代の回数やロックに影響させない。
     */
    private static function reserveAttempt(int $userId, int $generation): bool
    {
        global $wpdb;

        return self::write($wpdb->prepare(
            'UPDATE ' . self::table() . ' SET failed_attempts = failed_attempts + 1'
            . ' WHERE user_id = %d AND generation = %d AND failed_attempts < %d AND locked_until <= %d',
            $userId,
            $generation,
            self::MAX_ATTEMPTS,
            time(),
        )) === 1;
    }

    /**
     * 失敗が5回に達していたら、ロック期限を書いて回数を0に戻す。今ロックしたら true。
     * リセット前に始めた番号待ち（世代番号が違う）からのリクエストは、今の世代の回数やロックに影響させない。
     */
    private static function lockIfExhausted(int $userId, int $generation): bool
    {
        global $wpdb;

        return self::write($wpdb->prepare(
            'UPDATE ' . self::table() . ' SET locked_until = %d, failed_attempts = 0 WHERE user_id = %d AND generation = %d AND failed_attempts >= %d',
            time() + self::LOCK_SECONDS,
            $userId,
            $generation,
            self::MAX_ATTEMPTS,
        )) === 1;
    }

    /**
     * 初回の登録。まだ登録しておらず、番号待ちにしたときから世代が変わっていない（リセットされていない）ときだけ書く。
     * 書けたら true。世代番号を1増やす。
     */
    private static function enable(int $userId, string $secret, int $step, int $generation): bool
    {
        global $wpdb;

        return self::write($wpdb->prepare(
            'UPDATE ' . self::table() . ' SET secret = %s, enabled = 1, last_step = %d, failed_attempts = 0, locked_until = 0, generation = generation + 1'
            . ' WHERE user_id = %d AND enabled = 0 AND generation = %d',
            $secret,
            $step,
            $userId,
            $generation,
        )) === 1;
    }

    /**
     * 2回目以降の成功。照合に使った鍵がまだ有効で、使った時間枠が前回より新しいときだけ書く。書けたら true。
     */
    private static function recordSuccess(int $userId, string $secret, int $step, int $generation): bool
    {
        global $wpdb;

        return self::write($wpdb->prepare(
            'UPDATE ' . self::table() . ' SET last_step = %d, failed_attempts = 0, locked_until = 0'
            . ' WHERE user_id = %d AND enabled = 1 AND secret = %s AND generation = %d AND (last_step IS NULL OR last_step < %d)',
            $step,
            $userId,
            $secret,
            $generation,
            $step,
        )) === 1;
    }

    /**
     * 書き込みを実行し、更新した件数を返す。エラー（false）のときは SaveFailed を投げる
     * （「条件に合わなかった（0件）」と区別するため）。
     */
    private static function write(string $sql): int
    {
        global $wpdb;
        $result = $wpdb->query($sql);
        if ($result === false) {
            throw new SaveFailed($wpdb->last_error);
        }

        return (int)$result;
    }

    /**
     * 保存に失敗したとき。ログインは止めたまま、番号の間違いではないことを伝える。
     */
    private static function saveFailed(): never
    {
        wp_die('2要素認証の情報を保存できませんでした。時間をおいてから、もう一度ログインしてください。', '', ['response' => 500]);
    }

    private static function lockedFor(array $row): int
    {
        return max(0, (int)$row['locked_until'] - time());
    }

    private static function table(): string
    {
        global $wpdb;

        // マルチサイトでも、ユーザーの情報（wp_users・wp_usermeta）と同じく、ネットワーク全体で1つにする
        return $wpdb->base_prefix . 'php_totp_login';
    }

    /**
     * テーブルがあり、必要な列がすべてそろっているか。
     */
    private static function tableReady(): bool
    {
        global $wpdb;
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like(self::table()))) !== self::table()) {
            return false;
        }
        $columns = $wpdb->get_col('SHOW COLUMNS FROM ' . self::table());

        return array_diff(self::TABLE_COLUMNS, $columns) === [];
    }

    private static function key(string $token): string
    {
        return 'php_totp_login_' . hash('sha256', $token);
    }

    private static function nonceAction(string $token): string
    {
        return 'php_totp_login|' . hash('sha256', $token);
    }

    private static function pageUrl(): string
    {
        return add_query_arg('action', self::ACTION, wp_login_url());
    }

    private static function setCookie(string $value, int $expires): void
    {
        setcookie(self::COOKIE, $value, [
            'expires' => $expires,
            'path' => SITECOOKIEPATH,
            'domain' => COOKIE_DOMAIN ?: '',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}

/**
 * 2要素認証の情報の書き込みに失敗した（データベースの障害など）ことを表す。
 */
final class SaveFailed extends \RuntimeException
{
}
