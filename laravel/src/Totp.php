<?php
declare(strict_types=1);

namespace Cit\TotpLogin;

use InvalidArgumentException;

/**
 * TOTP（RFC 6238）の計算と確認を行うクラス。
 * Google Authenticator と同じ方式（SHA1・6桁・30秒）です。
 */
final class Totp
{
    private const DIGITS = 6;
    private const PERIOD = 30;
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /**
     * 新しい秘密の鍵（Base32 の文字列）を作る。
     * 20バイトの乱数から作るので、いつも32文字になる（isValidSecret() が受け付ける長さ）。
     */
    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    /**
     * 指定した時刻の6桁の番号を計算する。
     */
    public static function code(string $secret, ?int $time = null): string
    {
        $step = intdiv($time ?? time(), self::PERIOD);

        return self::codeAtStep(self::base32Decode($secret), $step);
    }

    /**
     * 秘密の鍵の形が正しいか（generateSecret() が作る、英大文字と2〜7だけの32文字か）を確かめる。
     * 空の鍵や壊れた鍵で照合しないようにするため。
     */
    public static function isValidSecret(string $secret): bool
    {
        // 末尾は \z で判定する（$ だと、最後に改行が付いた値も通してしまう）
        return preg_match('/^[A-Z2-7]{32}\z/', $secret) === 1;
    }

    /**
     * 入力された番号が正しいかを確認する。
     * 時計のずれを考えて、前後1つ分（30秒）まで許す。
     * 正しければ一致した時間枠の番号（ステップ）を返し、違えば null を返す。
     * $lastUsedStep 以下のステップは、同じ番号の使い回しを防ぐため受け付けない。
     * 鍵の形が正しくないときは、照合せずに null を返す。
     */
    public static function verify(string $secret, string $input, ?int $lastUsedStep = null, ?int $time = null): ?int
    {
        if (!self::isValidSecret($secret)) {
            return null;
        }
        $input = preg_replace('/\s+/', '', $input) ?? '';
        if (!preg_match('/^\d{' . self::DIGITS . '}$/', $input)) {
            return null;
        }

        $key = self::base32Decode($secret);
        $current = intdiv($time ?? time(), self::PERIOD);

        for ($offset = -1; $offset <= 1; $offset++) {
            $step = $current + $offset;
            if ($lastUsedStep !== null && $step <= $lastUsedStep) {
                continue;
            }
            if (hash_equals(self::codeAtStep($key, $step), $input)) {
                return $step;
            }
        }

        return null;
    }

    /**
     * Google Authenticator に読み込ませる otpauth:// 形式の文字列を作る。
     * Google Authenticator の仕様では、アプリ名とアカウント名に「:」を含められないので、全角の「：」に置き換える。
     */
    public static function provisioningUri(string $secret, string $accountName, string $issuer): string
    {
        $issuer = str_replace(':', '：', $issuer);
        $accountName = str_replace(':', '：', $accountName);
        $label = rawurlencode($issuer) . ':' . rawurlencode($accountName);
        $query = http_build_query([
            'secret' => $secret,
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => self::DIGITS,
            'period' => self::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);

        return 'otpauth://totp/' . $label . '?' . $query;
    }

    private static function codeAtStep(string $key, int $step): string
    {
        $counter = pack('J', $step);
        $hash = hash_hmac('sha1', $counter, $key, true);

        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
        $binary = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);

        $code = $binary % (10 ** self::DIGITS);

        return str_pad((string)$code, self::DIGITS, '0', STR_PAD_LEFT);
    }

    private static function base32Encode(string $data): string
    {
        $bits = '';
        foreach (str_split($data) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }

        $result = '';
        foreach (str_split($bits, 5) as $chunk) {
            $result .= self::BASE32_ALPHABET[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
        }

        return $result;
    }

    private static function base32Decode(string $secret): string
    {
        $secret = strtoupper(preg_replace('/[\s=]/', '', $secret) ?? '');

        $bits = '';
        foreach (str_split($secret) as $char) {
            $index = strpos(self::BASE32_ALPHABET, $char);
            if ($index === false) {
                throw new InvalidArgumentException('秘密の鍵に Base32 以外の文字が含まれています。');
            }
            $bits .= str_pad(decbin($index), 5, '0', STR_PAD_LEFT);
        }

        $result = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $result .= chr((int)bindec($byte));
            }
        }

        return $result;
    }
}
