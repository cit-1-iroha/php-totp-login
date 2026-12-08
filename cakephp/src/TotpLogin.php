<?php
declare(strict_types=1);

namespace TotpLogin;

use Cake\Controller\Controller;
use Cake\Core\Configure;
use Cake\Database\Driver\Mysql;
use Cake\Database\Expression\QueryExpression;
use Cake\Datasource\EntityInterface;
use Cake\Http\Response;
use Cake\Http\Session;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use LogicException;

/**
 * ログインの2段階目（6桁の番号）を管理するクラス。
 *
 * 同時にリクエストが届いても、同じ番号で2回通ったり、5回より多く試せたりしないように、
 * 書き込みはすべて「条件付きの UPDATE」で行い、更新できた件数で成否を決める。
 */
final class TotpLogin
{
    /** 6桁の番号をこの回数まちがえたら、一時的に入力できなくする */
    public const MAX_ATTEMPTS = 5;
    /** 入力できなくする秒数 */
    public const LOCK_SECONDS = 300;
    /** ID・パスワードが通ってから、6桁の番号を入れるまでの制限時間（秒） */
    public const PENDING_TTL = 300;

    /** usersテーブルに追加する列 */
    public const COLUMNS = ['totp_secret', 'totp_enabled', 'totp_last_step', 'totp_failed_attempts', 'totp_locked_until', 'totp_generation'];

    private const SESSION_KEY = 'TotpLogin';

    /**
     * ログイン処理（ID・パスワードが通ったところ）から呼ぶ。
     * いったんログインを取り消して「番号待ち」にし、6桁の番号の画面へ移る。
     */
    public static function start(Controller $controller): Response
    {
        if (!$controller->components()->has('Authentication')) {
            throw new LogicException('TotpLogin::start() は、Authentication コンポーネントを読み込んだコントローラーから呼んでください。');
        }
        /** @var \Authentication\Controller\Component\AuthenticationComponent $auth */
        $auth = $controller->components()->get('Authentication');
        $identity = $auth->getIdentity();
        if ($identity === null) {
            throw new LogicException('TotpLogin::start() は、ID・パスワードの確認が成功したあとに呼んでください。');
        }
        // 主キーが複数の列のテーブルなら、ログインの状態を変える前に止める
        self::primaryKey();

        // 引数なしで呼ぶ（cakephp/authentication 3.x は引数を受け取らないため）。なければ設定の URL を使う
        $redirect = $auth->getLoginRedirect() ?? (string)Configure::read('TotpLogin.redirect', '/');
        $userId = $identity->getIdentifier();
        // ID が大きすぎて正しく扱えない人なら、ログインの状態を変える前に止める
        self::assertSupportedId($userId);

        // ログイン済みの状態を消す（セッション ID も作り直される）
        $result = $auth->getAuthenticationService()->clearIdentity($controller->getRequest(), $controller->getResponse());
        $controller->setRequest($result['request']);
        $controller->setResponse($result['response']);

        $user = self::findUser($userId);
        $session = $controller->getRequest()->getSession();
        $session->delete(self::SESSION_KEY);
        $session->write(self::SESSION_KEY . '.pending', [
            'id' => $userId,
            'at' => time(),
            'redirect' => $redirect,
            // リセットや登録で変わる世代番号を覚えておく（変わっていたら、番号待ちを無効にする）
            'generation' => $user === null ? null : self::generation($user),
        ]);

        $action = $user !== null && (int)$user->get('totp_enabled') === 1 ? 'verify' : 'enroll';

        return $controller->redirect(['plugin' => 'TotpLogin', 'controller' => 'Totp', 'action' => $action]);
    }

    /**
     * 2要素認証の世代番号。登録とリセットのたびに1増える。
     */
    public static function generation(EntityInterface $user): int
    {
        return (int)$user->get('totp_generation');
    }

    public static function users(): Table
    {
        return TableRegistry::getTableLocator()->get((string)Configure::read('TotpLogin.table', 'Users'));
    }

    public static function findUser(mixed $id): ?EntityInterface
    {
        $table = self::users();

        /** @var \Cake\Datasource\EntityInterface|null */
        return $table->find()->where([$table->aliasField(self::primaryKey()) => $id])->first();
    }

    /**
     * 「番号待ち」の情報を返す。いなければ、または時間切れなら null。
     */
    public static function pending(Session $session): ?array
    {
        $pending = $session->read(self::SESSION_KEY . '.pending');
        if (!is_array($pending)) {
            return null;
        }
        if (time() - (int)$pending['at'] > self::PENDING_TTL) {
            $session->delete(self::SESSION_KEY);

            return null;
        }

        return $pending;
    }

    public static function enrollSecret(Session $session): string
    {
        $secret = $session->read(self::SESSION_KEY . '.enrollSecret');
        if (!is_string($secret) || !Totp::isValidSecret($secret)) {
            $secret = Totp::generateSecret();
            $session->write(self::SESSION_KEY . '.enrollSecret', $secret);
        }

        return $secret;
    }

    public static function clear(Session $session): void
    {
        $session->delete(self::SESSION_KEY);
    }

    /**
     * 照合の前に、試行の枠を1つ取る（失敗の回数を1増やす。5回未満で、ロック中でないときだけ）。
     * 取れなかったら false。そのリクエストでは照合しない。
     * リセット前に始めた番号待ち（世代番号が違う）からのリクエストは、今の世代の回数やロックに影響させない。
     */
    public static function reserveAttempt(EntityInterface $user, int $generation): bool
    {
        return self::users()->updateAll(
            new QueryExpression('totp_failed_attempts = totp_failed_attempts + 1'),
            [
                self::primaryKey() => $user->get(self::primaryKey()),
                'totp_failed_attempts <' => self::MAX_ATTEMPTS,
                'totp_locked_until <=' => time(),
                'totp_generation' => $generation,
            ],
        ) === 1;
    }

    /**
     * 番号が外れたあと（または試行の枠が取れなかったあと）に呼ぶ。
     * 失敗が5回に達していたら、ロック期限を書いて回数を0に戻す。今ロックしたら true。
     * リセット前に始めた番号待ち（世代番号が違う）からのリクエストは、今の世代の回数やロックに影響させない。
     */
    public static function lockIfExhausted(EntityInterface $user, int $generation): bool
    {
        return self::users()->updateAll(
            ['totp_locked_until' => time() + self::LOCK_SECONDS, 'totp_failed_attempts' => 0],
            [
                self::primaryKey() => $user->get(self::primaryKey()),
                'totp_failed_attempts >=' => self::MAX_ATTEMPTS,
                'totp_generation' => $generation,
            ],
        ) === 1;
    }

    /**
     * 初回の登録。まだ登録しておらず、番号待ちにしたときから世代が変わっていない（リセットされていない）ときだけ書く。
     * 書けたら true。世代番号を1増やす。
     */
    public static function enable(EntityInterface $user, string $secret, int $step, int $generation): bool
    {
        return self::updateWithNewGeneration(
            [
                'totp_secret' => $secret,
                'totp_enabled' => 1,
                'totp_last_step' => $step,
                'totp_failed_attempts' => 0,
                'totp_locked_until' => 0,
            ],
            [self::primaryKey() => $user->get(self::primaryKey()), 'totp_enabled' => 0, 'totp_generation' => $generation],
        ) === 1;
    }

    /**
     * 2回目以降の成功。照合に使った鍵がまだ有効で、使った時間枠が前回より新しいときだけ書く。書けたら true。
     * （同じ番号で2回は通らない。照合中にリセットされて鍵が消えていたら通らない）
     */
    public static function recordSuccess(EntityInterface $user, string $secret, int $step, int $generation): bool
    {
        return self::users()->updateAll(
            ['totp_last_step' => $step, 'totp_failed_attempts' => 0, 'totp_locked_until' => 0],
            [
                self::primaryKey() => $user->get(self::primaryKey()),
                'totp_enabled' => 1,
                'totp_secret' => $secret,
                'totp_generation' => $generation,
                'OR' => ['totp_last_step IS' => null, 'totp_last_step <' => $step],
            ],
        ) === 1;
    }

    /**
     * 2要素認証を消して、次のログインで登録からやり直させる（リセットのコマンドで使う）。
     * 世代番号を1増やすので、リセット前に始めた番号待ちや照合は、すべて通らなくなる。
     * 世代番号が必ず変わるので、更新した件数が1件なら true。
     */
    public static function reset(EntityInterface $user): bool
    {
        return self::updateWithNewGeneration(
            [
                'totp_secret' => null,
                'totp_enabled' => 0,
                'totp_last_step' => null,
                'totp_failed_attempts' => 0,
                'totp_locked_until' => 0,
            ],
            [self::primaryKey() => $user->get(self::primaryKey())],
        ) === 1;
    }

    /**
     * 世代番号を1増やす、条件付きの UPDATE（登録とリセットで使う）。返すのは更新した件数。
     */
    private static function updateWithNewGeneration(array $fields, array $conditions): int
    {
        return self::users()->updateQuery()
            ->set($fields)
            ->set(new QueryExpression('totp_generation = totp_generation + 1'))
            ->where($conditions)
            ->execute()
            ->rowCount();
    }

    /**
     * ユーザーの ID を正しく扱えるかを確かめ、扱えなければ例外にして、何も書き換えない。
     * 主キーが MySQL の符号なし BIGINT の列だと、PHP の整数の最大値を超える ID は、CakePHP が読み込むときに最大値に変わる。
     * 変わった ID のまま探したり書き換えたりすると、ID がちょうど最大値の別の人に当たるので、最大値の ID は扱わない
     * （読み込んだあとの値だけでは、本当に最大値の ID か、変わった値かを見分けられないため）。
     */
    public static function assertSupportedId(mixed $id): void
    {
        $table = self::users();
        $column = $table->getSchema()->getColumn(self::primaryKey()) ?? [];
        if (
            $table->getConnection()->getDriver() instanceof Mysql
            && ($column['type'] ?? null) === 'biginteger'
            && ($column['unsigned'] ?? false) === true
            && (string)$id === (string)PHP_INT_MAX
        ) {
            throw new LogicException(sprintf('TotpLogin: ユーザーの ID（%s）が大きすぎて扱えません。', (string)$id));
        }
    }

    /**
     * ユーザーのテーブルの主キーの列名。
     * 主キーが複数の列でできたテーブルには対応しない（最初の列だけで探すと、複数の人の行を書き換えてしまうため）。そのときは例外にして、何も書き換えない。
     */
    public static function primaryKey(): string
    {
        $keys = (array)self::users()->getPrimaryKey();
        if (count($keys) !== 1) {
            throw new LogicException(sprintf(
                'TotpLogin: ユーザーのテーブルの主キーが1つの列ではありません（%s）。このプラグインは、主キーが1つの列のテーブルだけに対応しています。',
                $keys === [] ? '主キーなし' : implode(', ', $keys),
            ));
        }

        return (string)$keys[0];
    }
}
