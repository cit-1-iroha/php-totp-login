<?php
declare(strict_types=1);

namespace Cit\TotpLogin;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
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

    private const SESSION_KEY = 'totp_login';

    /**
     * ログイン処理で、Auth::attempt() の代わりに呼ぶ。
     * ID・パスワードを確かめ、合っていれば、ログインはさせずに「番号待ち」にして、6桁の番号の画面へ移るレスポンスを返す。
     * 合っていなければ null を返す（呼び出し元で、今までどおりの失敗の処理をする）。
     *
     *     if ($response = TotpLogin::attempt($request, $credentials, $request->boolean('remember'))) {
     *         return $response;
     *     }
     */
    public static function attempt(Request $request, array $credentials, bool $remember = false): ?RedirectResponse
    {
        // パスワードの確認と、番号待ちへの切り替えを、この1つの処理で行う（確認に失敗したら、番号待ちにはしない）
        if (!Auth::validate($credentials)) {
            return null;
        }
        $guard = Auth::guard();
        $user = method_exists($guard, 'getLastAttempted') ? $guard->getLastAttempted() : null;
        if (!$user instanceof Authenticatable) {
            throw new LogicException('TotpLogin::attempt() は、getLastAttempted() を持つガード（SessionGuard など）で使ってください。');
        }
        if (Auth::check()) {
            // ログイン済みの人がもう一度ログインした。番号を確かめる前にログイン済みのままにしないよう、取り消してから番号待ちにする
            Auth::logout();
        }

        $redirect = (string)$request->session()->pull('url.intended', config('totp-login.redirect', '/'));
        $row = self::row($user);

        // 番号待ちにする前に、セッション ID を作り直す
        $request->session()->forget(self::SESSION_KEY);
        $request->session()->regenerate();
        $request->session()->put(self::SESSION_KEY . '.pending', [
            'id' => $user->getAuthIdentifier(),
            'at' => time(),
            'redirect' => $redirect,
            'remember' => $remember,
            // リセットや登録で変わる世代番号を覚えておく（変わっていたら、番号待ちを無効にする）
            'generation' => $row === null ? null : self::generation($row),
        ]);

        $route = $row !== null && (int)$row->totp_enabled === 1 ? 'totp-login.verify' : 'totp-login.enroll';

        return redirect()->route($route);
    }

    /**
     * 「番号待ち」の情報を返す。いなければ、または時間切れなら null。
     */
    public static function pending(Session $session): ?array
    {
        $pending = $session->get(self::SESSION_KEY . '.pending');
        if (!is_array($pending)) {
            return null;
        }
        if (time() - (int)$pending['at'] > self::PENDING_TTL) {
            $session->forget(self::SESSION_KEY);

            return null;
        }

        return $pending;
    }

    /**
     * 2要素認証の世代番号。登録とリセットのたびに1増える。
     */
    public static function generation(object $row): int
    {
        return (int)($row->totp_generation ?? 0);
    }

    public static function findUser(mixed $id): ?Authenticatable
    {
        return Auth::getProvider()->retrieveById($id);
    }

    /**
     * 2要素認証の列を読む。設定したテーブルに行がなければ null。
     */
    public static function row(Authenticatable $user): ?object
    {
        return self::query($user)->first();
    }

    public static function enrollSecret(Session $session): string
    {
        $secret = $session->get(self::SESSION_KEY . '.enroll_secret');
        if (!is_string($secret) || !Totp::isValidSecret($secret)) {
            $secret = Totp::generateSecret();
            $session->put(self::SESSION_KEY . '.enroll_secret', $secret);
        }

        return $secret;
    }

    public static function clear(Session $session): void
    {
        $session->forget(self::SESSION_KEY);
    }

    /**
     * 照合の前に、試行の枠を1つ取る（失敗の回数を1増やす。5回未満で、ロック中でないときだけ）。
     * 取れなかったら false。そのリクエストでは照合しない。
     * リセット前に始めた番号待ち（世代番号が違う）からのリクエストは、今の世代の回数やロックに影響させない。
     */
    public static function reserveAttempt(Authenticatable $user, int $generation): bool
    {
        return self::query($user)
            ->where('totp_generation', $generation)
            ->where('totp_failed_attempts', '<', self::MAX_ATTEMPTS)
            ->where('totp_locked_until', '<=', time())
            ->increment('totp_failed_attempts') === 1;
    }

    /**
     * 番号が外れたあと（または試行の枠が取れなかったあと）に呼ぶ。
     * 失敗が5回に達していたら、ロック期限を書いて回数を0に戻す。今ロックしたら true。
     * リセット前に始めた番号待ち（世代番号が違う）からのリクエストは、今の世代の回数やロックに影響させない。
     */
    public static function lockIfExhausted(Authenticatable $user, int $generation): bool
    {
        return self::query($user)
            ->where('totp_generation', $generation)
            ->where('totp_failed_attempts', '>=', self::MAX_ATTEMPTS)
            ->update(['totp_locked_until' => time() + self::LOCK_SECONDS, 'totp_failed_attempts' => 0]) === 1;
    }

    /**
     * 初回の登録。まだ登録しておらず、番号待ちにしたときから世代が変わっていない（リセットされていない）ときだけ書く。
     * 書けたら true。世代番号を1増やす。
     */
    public static function enable(Authenticatable $user, string $secret, int $step, int $generation): bool
    {
        return self::query($user)->where('totp_enabled', 0)->where('totp_generation', $generation)->update([
            'totp_secret' => $secret,
            'totp_enabled' => 1,
            'totp_last_step' => $step,
            'totp_failed_attempts' => 0,
            'totp_locked_until' => 0,
            'totp_generation' => DB::raw('totp_generation + 1'),
        ]) === 1;
    }

    /**
     * 2回目以降の成功。照合に使った鍵がまだ有効で、使った時間枠が前回より新しいときだけ書く。書けたら true。
     * （同じ番号で2回は通らない。照合中にリセットされて鍵が消えていたら通らない）
     */
    public static function recordSuccess(Authenticatable $user, string $secret, int $step, int $generation): bool
    {
        return self::query($user)
            ->where('totp_enabled', 1)
            ->where('totp_secret', $secret)
            ->where('totp_generation', $generation)
            ->where(fn (Builder $q) => $q->whereNull('totp_last_step')->orWhere('totp_last_step', '<', $step))
            ->update(['totp_last_step' => $step, 'totp_failed_attempts' => 0, 'totp_locked_until' => 0]) === 1;
    }

    /**
     * 2要素認証を消して、次のログインで登録からやり直させる（リセットのコマンドで使う）。
     * 対象は、設定したテーブルの主キー（$keyName）が $id の行。
     * 世代番号を1増やすので、リセット前に始めた番号待ちや照合は、すべて通らなくなる。
     * 世代番号が必ず変わるので、更新した件数が1件なら true。
     */
    public static function reset(string $keyName, mixed $id): bool
    {
        return DB::table((string)config('totp-login.table', 'users'))->where($keyName, $id)->update([
            'totp_secret' => null,
            'totp_enabled' => 0,
            'totp_last_step' => null,
            'totp_failed_attempts' => 0,
            'totp_locked_until' => 0,
            'totp_generation' => DB::raw('totp_generation + 1'),
        ]) === 1;
    }

    private static function query(Authenticatable $user): Builder
    {
        return DB::table((string)config('totp-login.table', 'users'))
            ->where($user->getAuthIdentifierName(), $user->getAuthIdentifier());
    }
}
