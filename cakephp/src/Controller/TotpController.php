<?php
declare(strict_types=1);

namespace TotpLogin\Controller;

use Cake\Core\Configure;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\Http\Response;
use Cake\Log\Log;
use chillerlan\QRCode\QRCode;
use TotpLogin\Totp;
use Throwable;
use TotpLogin\TotpLogin;

/**
 * 6桁の番号の画面。
 * enroll：初回だけ QR コードを表示して登録する
 * verify：2回目以降、6桁の番号を確かめる
 */
class TotpController extends AppController
{
    private const WRONG = '番号が違います。';

    public function initialize(): void
    {
        parent::initialize();
        if (!$this->components()->has('Authentication')) {
            $this->loadComponent('Authentication.Authentication');
        }
    }

    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        // この2つの画面は、まだログインしていない（番号待ちの）人が開く
        $this->Authentication->allowUnauthenticated(['enroll', 'verify']);
    }

    public function enroll(): ?Response
    {
        $session = $this->request->getSession();
        $pending = TotpLogin::pending($session);
        if ($pending === null) {
            return $this->redirect(Configure::read('TotpLogin.loginUrl', '/users/login'));
        }
        $user = TotpLogin::findUser($pending['id']);
        if ($user === null) {
            return $this->userMissing($pending);
        }
        if (TotpLogin::generation($user) !== ($pending['generation'] ?? null)) {
            return $this->stateChanged();
        }
        if ((int)$user->get('totp_enabled') === 1) {
            return $this->redirect(['action' => 'verify']);
        }

        $error = '';
        $lockedFor = $this->lockedFor($user);

        if ($this->request->is('post') && $lockedFor === 0) {
            // 照合の前に試行の枠を1つ取る。取れなかったとき（同時に届いたほかのリクエストが、先に使い切った）は照合しない
            if (TotpLogin::reserveAttempt($user, (int)$pending['generation'])) {
                $secret = TotpLogin::enrollSecret($session);
                $step = Totp::verify($secret, $this->code());
                if ($step !== null && TotpLogin::enable($user, $secret, $step, (int)$pending['generation'])) {
                    return $this->completeLogin($user, (string)$pending['redirect']);
                }
            }
            $justLocked = TotpLogin::lockIfExhausted($user, (int)$pending['generation']);
            // 通らなかったあとの状態を1回だけ読み直し、世代の確認とロックの残り時間に使う
            $user = TotpLogin::findUser($pending['id']);
            if ($user === null) {
                return $this->userMissing($pending);
            }
            // 通らなかったのが、照合の途中でリセット・登録された（世代が変わった）せいなら、番号の間違いではないので、やり直しへ
            if (TotpLogin::generation($user) !== (int)$pending['generation']) {
                return $this->stateChanged();
            }
            $lockedFor = $justLocked ? TotpLogin::LOCK_SECONDS : $this->lockedFor($user);
            $error = $lockedFor > 0 ? '' : self::WRONG;
        }

        // ロック中は入力欄を出さないので、QR コードも作らない
        if ($lockedFor > 0) {
            $this->set(['qr' => '', 'secret' => '', 'error' => '', 'lockedFor' => $lockedFor]);

            return null;
        }

        // 確認が終わるまでは、秘密の鍵をデータベースに保存せずセッションに置いておく
        $secret = TotpLogin::enrollSecret($session);
        // 表示名は、ユーザーを見分ける列の値が文字・数字のときだけ使う。それ以外（JSON の列の配列など）のときは、ユーザーの ID を使う
        $labelValue = $user->get((string)Configure::read('TotpLogin.labelField', 'email'));
        $label = is_string($labelValue) || is_int($labelValue) || is_float($labelValue) ? (string)$labelValue : (string)$pending['id'];
        $uri = Totp::provisioningUri($secret, $label, $this->issuer());
        // QR コードを作れないとき（入れる文字が長すぎるなど）は、QR コードを出さずに、鍵の文字の手入力で登録してもらう
        try {
            $qr = (new QRCode())->render($uri);
        } catch (Throwable $e) {
            Log::warning('TotpLogin: QR コードを作れませんでした（' . $e->getMessage() . '）。アプリ名などが長すぎないかを確かめてください。');
            $qr = '';
        }
        $this->set([
            'qr' => $qr,
            'secret' => $secret,
            'error' => $error,
            'lockedFor' => $lockedFor,
        ]);

        return null;
    }

    public function verify(): ?Response
    {
        $session = $this->request->getSession();
        $pending = TotpLogin::pending($session);
        if ($pending === null) {
            return $this->redirect(Configure::read('TotpLogin.loginUrl', '/users/login'));
        }
        $user = TotpLogin::findUser($pending['id']);
        if ($user === null) {
            return $this->userMissing($pending);
        }
        if (TotpLogin::generation($user) !== ($pending['generation'] ?? null)) {
            return $this->stateChanged();
        }
        if ((int)$user->get('totp_enabled') !== 1) {
            return $this->redirect(['action' => 'enroll']);
        }

        // 鍵が空や壊れているときは、照合せずに再設定を案内する
        $secret = (string)$user->get('totp_secret');
        if (!Totp::isValidSecret($secret)) {
            Log::warning(sprintf('TotpLogin: 2要素認証の鍵の形が正しくありません（id=%s）。bin/cake totp_login reset で再設定してください。', (string)$pending['id']));
            $this->set(['error' => '', 'lockedFor' => 0, 'broken' => true]);

            return null;
        }

        $error = '';
        $lockedFor = $this->lockedFor($user);
        if ($this->request->is('post') && $lockedFor === 0) {
            // 照合の前に試行の枠を1つ取る。取れなかったとき（同時に届いたほかのリクエストが、先に使い切った）は照合しない
            if (TotpLogin::reserveAttempt($user, (int)$pending['generation'])) {
                $lastStep = $user->get('totp_last_step') === null ? null : (int)$user->get('totp_last_step');
                $step = Totp::verify($secret, $this->code(), $lastStep);
                // 書けたときだけ通す（同時に同じ番号が届いても、書けるのは1件だけ）
                if ($step !== null && TotpLogin::recordSuccess($user, $secret, $step, (int)$pending['generation'])) {
                    return $this->completeLogin($user, (string)$pending['redirect']);
                }
            }
            $justLocked = TotpLogin::lockIfExhausted($user, (int)$pending['generation']);
            // 通らなかったあとの状態を1回だけ読み直し、世代の確認とロックの残り時間に使う
            $user = TotpLogin::findUser($pending['id']);
            if ($user === null) {
                return $this->userMissing($pending);
            }
            // 通らなかったのが、照合の途中でリセット・登録された（世代が変わった）せいなら、番号の間違いではないので、やり直しへ
            if (TotpLogin::generation($user) !== (int)$pending['generation']) {
                return $this->stateChanged();
            }
            $lockedFor = $justLocked ? TotpLogin::LOCK_SECONDS : $this->lockedFor($user);
            $error = $lockedFor > 0 ? '' : self::WRONG;
        }

        $this->set([
            'error' => $error,
            'lockedFor' => $lockedFor,
            'broken' => false,
        ]);

        return null;
    }

    /**
     * 2段階目が通ったときに呼ぶ。ログイン済みの状態にする（セッション ID も作り直される）。
     */
    private function completeLogin(EntityInterface $user, string $redirect): Response
    {
        TotpLogin::clear($this->request->getSession());
        // 鍵などをログイン中の情報（セッション）に持たせない
        foreach (TotpLogin::COLUMNS as $column) {
            $user->unset($column);
        }
        $this->Authentication->setIdentity($user);

        return $this->redirect($redirect);
    }

    /**
     * 番号待ちのユーザーの行が見つからないとき。記録を残し、ID・パスワードの画面へ戻す。
     */
    private function userMissing(array $pending): Response
    {
        Log::warning(sprintf(
            'TotpLogin: 番号待ちのユーザーの行が見つかりません（id=%s）。config/totp_login.php の table を確かめてください。',
            (string)$pending['id'],
        ));
        TotpLogin::clear($this->request->getSession());

        return $this->redirect(Configure::read('TotpLogin.loginUrl', '/users/login'));
    }

    /**
     * パスワードが通ったあとに、リセット・再登録された（2要素認証の状態が変わった）とき。
     * パスワードを入れ直さずに新しい鍵を登録できないよう、ID・パスワードの入力からやり直してもらう。
     */
    private function stateChanged(): Response
    {
        TotpLogin::clear($this->request->getSession());

        return $this->redirect(Configure::read('TotpLogin.loginUrl', '/users/login'));
    }

    /**
     * 送られた番号。文字列でなければ空として扱う（配列などで送られても警告を出さない）。
     */
    private function code(): string
    {
        $code = $this->request->getData('code');

        return is_string($code) ? $code : '';
    }

    private function lockedFor(EntityInterface $user): int
    {
        return max(0, (int)$user->get('totp_locked_until') - time());
    }

    private function issuer(): string
    {
        return (string)Configure::read('TotpLogin.issuer', 'CakePHP');
    }
}
