<?php
declare(strict_types=1);

/**
 * 3つのフォルダの番号を計算するファイル（cakephp/src/Totp.php・laravel/src/Totp.php・wordpress/includes/class-totp.php）が、同じように動くかを確かめるテスト。
 * 使い方: php tests/check-totp.php
 *
 * 見本の値は RFC 6238 の Appendix B（SHA1）。RFC の値は8桁なので、下6桁で比べる。
 * https://www.rfc-editor.org/rfc/rfc6238#appendix-B
 */

$root = dirname(__DIR__);
require $root . '/cakephp/src/Totp.php';
require $root . '/laravel/src/Totp.php';
require $root . '/wordpress/includes/class-totp.php';

$classes = [
    'cakephp' => \TotpLogin\Totp::class,
    'laravel' => \Cit\TotpLogin\Totp::class,
    'wordpress' => \CitTotpLogin\Totp::class,
];

// RFC 6238 の鍵 "12345678901234567890"（ASCII）を Base32 にしたもの
$secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
$vectors = [
    59 => '94287082',
    1111111109 => '07081804',
    1111111111 => '14050471',
    1234567890 => '89005924',
    2000000000 => '69279037',
    20000000000 => '65353130',
];

$failed = 0;
$check = function (string $name, bool $ok) use (&$failed): void {
    echo ($ok ? 'OK  ' : 'NG  ') . $name . PHP_EOL;
    if (!$ok) {
        $failed++;
    }
};

foreach ($classes as $label => $class) {
    foreach ($vectors as $time => $expected) {
        $check("$label: 時刻 $time の番号", $class::code($secret, $time) === substr($expected, -6));
    }

    $time = 1234567890;
    $code = $class::code($secret, $time);
    $step = intdiv($time, 30);
    $check("$label: 正しい番号は通る", $class::verify($secret, $code, null, $time) === $step);
    $check("$label: 30秒前の番号も通る", $class::verify($secret, $class::code($secret, $time - 30), null, $time) === $step - 1);
    $check("$label: 60秒前の番号は通らない", $class::verify($secret, $class::code($secret, $time - 60), null, $time) === null);
    $check("$label: 一度使った時間枠の番号は通らない", $class::verify($secret, $code, $step, $time) === null);
    $check("$label: 空の鍵では照合しない", $class::verify('', $class::code($secret, $time), null, $time) === null);
    $check("$label: Base32 以外の文字を含む鍵では照合しない（例外にならない）", $class::verify('abc!', '123456', null, $time) === null);
    $check("$label: 作った鍵は形が正しい", $class::isValidSecret($class::generateSecret()));
    $check("$label: 32文字でない鍵は形が正しくない", !$class::isValidSecret('GEZDGNBVGY3TQOJQ'));
}

// 3つが同じ答えを出すか（ランダムな鍵と時刻で50回。食い違った組を集めて、最後に1回だけ判定を出す）
$mismatches = [];
for ($i = 0; $i < 50; $i++) {
    $key = \TotpLogin\Totp::generateSecret();
    $time = random_int(0, 4000000000);
    $codes = array_map(fn(string $class): string => $class::code($key, $time), $classes);
    if (count(array_unique($codes)) !== 1) {
        $mismatches[] = "鍵 $key・時刻 $time";
    }
}
$check('3つが同じ番号を出す（ランダムな鍵と時刻で50回）' . ($mismatches === [] ? '' : '：食い違い ' . implode(' / ', $mismatches)), $mismatches === []);

echo PHP_EOL . ($failed === 0 ? 'すべて OK' : "NG が {$failed} 件あります") . PHP_EOL;
exit($failed === 0 ? 0 : 1);
