<?php
declare(strict_types=1);

namespace Cit\TotpLogin\Http\Controllers;

use chillerlan\QRCode\QRCode;
use Cit\TotpLogin\Totp;
use Cit\TotpLogin\TotpLogin;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Throwable;

/**
 * 6桁の番号の画面。
 * enroll：初回だけ QR コードを表示して登録する
 * verify：2回目以降、6桁の番号を確かめる
 */
class TotpController extends Controller
{
    private const WRONG = '番号が違います。';

    public function enroll(Request $request): View|RedirectResponse
    {
        $session = $request->session();
        $pending = TotpLogin::pending($session);
        $user = $pending === null ? null : TotpLogin::findUser($pending['id']);
        if ($pending === null || $user === null) {
            return $this->backToLogin($request, $pending);
        }
        $row = TotpLogin::row($user);
        if ($row === null) {
            return $this->backToLogin($request, $pending);
        }
        if (TotpLogin::generation($row) !== ($pending['generation'] ?? null)) {
            return $this->stateChanged($request);
        }
        if ((int)$row->totp_enabled === 1) {
            return redirect()->route('totp-login.verify');
        }

        $error = '';
        $lockedFor = self::lockedFor((int)$row->totp_locked_until);

        if ($request->isMethod('post') && $lockedFor === 0) {
            // 照合の前に試行の枠を1つ取る。取れなかったとき（同時に届いたほかのリクエストが、先に使い切った）は照合しない
            if (TotpLogin::reserveAttempt($user, (int)$pending['generation'])) {
                $secret = TotpLogin::enrollSecret($session);
                $step = Totp::verify($secret, self::code($request));
                if ($step !== null && TotpLogin::enable($user, $secret, $step, (int)$pending['generation'])) {
                    return $this->completeLogin($request, $user, $pending);
                }
            }
            $justLocked = TotpLogin::lockIfExhausted($user, (int)$pending['generation']);
            // 通らなかったあとの状態を1回だけ読み直し、世代の確認とロックの残り時間に使う
            $row = TotpLogin::row($user);
            if ($row === null) {
                return $this->backToLogin($request, $pending);
            }
            // 通らなかったのが、照合の途中でリセット・登録された（世代が変わった）せいなら、番号の間違いではないので、やり直しへ
            if (TotpLogin::generation($row) !== (int)$pending['generation']) {
                return $this->stateChanged($request);
            }
            $lockedFor = $justLocked ? TotpLogin::LOCK_SECONDS : self::lockedFor((int)$row->totp_locked_until);
            $error = $lockedFor > 0 ? '' : self::WRONG;
        }

        // ロック中は入力欄を出さないので、QR コードも作らない
        if ($lockedFor > 0) {
            return view('totp-login::enroll', ['qr' => '', 'secret' => '', 'error' => '', 'lockedFor' => $lockedFor]);
        }

        // 確認が終わるまでは、秘密の鍵をデータベースに保存せずセッションに置いておく
        $secret = TotpLogin::enrollSecret($session);
        $field = (string)config('totp-login.label_field', 'email');
        $uri = Totp::provisioningUri($secret, (string)($row->{$field} ?? ''), (string)config('totp-login.issuer', 'Laravel'));
        // QR コードを作れないとき（入れる文字が長すぎるなど）は、QR コードを出さずに、鍵の文字の手入力で登録してもらう
        try {
            $qr = (new QRCode())->render($uri);
        } catch (Throwable $e) {
            Log::warning('TotpLogin: QR コードを作れませんでした。アプリ名などが長すぎないかを確かめてください。', ['error' => $e->getMessage()]);
            $qr = '';
        }

        return view('totp-login::enroll', [
            'qr' => $qr,
            'secret' => $secret,
            'error' => $error,
            'lockedFor' => $lockedFor,
        ]);
    }

    public function verify(Request $request): View|RedirectResponse
    {
        $pending = TotpLogin::pending($request->session());
        $user = $pending === null ? null : TotpLogin::findUser($pending['id']);
        if ($pending === null || $user === null) {
            return $this->backToLogin($request, $pending);
        }
        $row = TotpLogin::row($user);
        if ($row === null) {
            return $this->backToLogin($request, $pending);
        }
        if (TotpLogin::generation($row) !== ($pending['generation'] ?? null)) {
            return $this->stateChanged($request);
        }
        if ((int)$row->totp_enabled !== 1) {
            return redirect()->route('totp-login.enroll');
        }

        // 鍵が空や壊れているときは、照合せずに再設定を案内する
        $secret = (string)$row->totp_secret;
        if (!Totp::isValidSecret($secret)) {
            Log::warning('TotpLogin: 2要素認証の鍵の形が正しくありません。php artisan totp-login:reset で再設定してください。', ['id' => $pending['id']]);

            return view('totp-login::verify', ['error' => '', 'lockedFor' => 0, 'broken' => true]);
        }

        $error = '';
        $lockedFor = self::lockedFor((int)$row->totp_locked_until);
        if ($request->isMethod('post') && $lockedFor === 0) {
            // 照合の前に試行の枠を1つ取る。取れなかったとき（同時に届いたほかのリクエストが、先に使い切った）は照合しない
            if (TotpLogin::reserveAttempt($user, (int)$pending['generation'])) {
                $lastStep = $row->totp_last_step === null ? null : (int)$row->totp_last_step;
                $step = Totp::verify($secret, self::code($request), $lastStep);
                // 書けたときだけ通す（同時に同じ番号が届いても、書けるのは1件だけ）
                if ($step !== null && TotpLogin::recordSuccess($user, $secret, $step, (int)$pending['generation'])) {
                    return $this->completeLogin($request, $user, $pending);
                }
            }
            $justLocked = TotpLogin::lockIfExhausted($user, (int)$pending['generation']);
            // 通らなかったあとの状態を1回だけ読み直し、世代の確認とロックの残り時間に使う
            $row = TotpLogin::row($user);
            if ($row === null) {
                return $this->backToLogin($request, $pending);
            }
            // 通らなかったのが、照合の途中でリセット・登録された（世代が変わった）せいなら、番号の間違いではないので、やり直しへ
            if (TotpLogin::generation($row) !== (int)$pending['generation']) {
                return $this->stateChanged($request);
            }
            $lockedFor = $justLocked ? TotpLogin::LOCK_SECONDS : self::lockedFor((int)$row->totp_locked_until);
            $error = $lockedFor > 0 ? '' : self::WRONG;
        }

        return view('totp-login::verify', [
            'error' => $error,
            'lockedFor' => $lockedFor,
            'broken' => false,
        ]);
    }

    /**
     * 2段階目が通ったときに呼ぶ。ここで初めてログイン済みにする
     * （Auth::login() がセッション ID も作り直す）。
     */
    private function completeLogin(Request $request, Authenticatable $user, array $pending): RedirectResponse
    {
        TotpLogin::clear($request->session());
        Auth::login($user, (bool)($pending['remember'] ?? false));

        return redirect()->to((string)$pending['redirect']);
    }

    /**
     * 番号待ちでないとき、またはユーザーの行が見つからないとき。ID・パスワードの画面へ戻す。
     */
    private function backToLogin(Request $request, ?array $pending): RedirectResponse
    {
        if ($pending !== null) {
            Log::warning('TotpLogin: 番号待ちのユーザーの行が見つかりません。config/totp-login.php の table を確かめてください。', ['id' => $pending['id']]);
            TotpLogin::clear($request->session());
        }

        return redirect((string)config('totp-login.login_url', '/login'));
    }

    /**
     * パスワードが通ったあとに、リセット・再登録された（2要素認証の状態が変わった）とき。
     * パスワードを入れ直さずに新しい鍵を登録できないよう、ID・パスワードの入力からやり直してもらう。
     */
    private function stateChanged(Request $request): RedirectResponse
    {
        TotpLogin::clear($request->session());

        return redirect((string)config('totp-login.login_url', '/login'));
    }

    /**
     * 送られた番号。文字列でなければ空として扱う（配列などで送られても警告や例外にしない）。
     */
    private static function code(Request $request): string
    {
        $code = $request->input('code');

        return is_string($code) ? $code : '';
    }

    private static function lockedFor(int $lockedUntil): int
    {
        return max(0, $lockedUntil - time());
    }
}
