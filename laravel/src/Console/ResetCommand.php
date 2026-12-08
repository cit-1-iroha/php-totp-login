<?php
declare(strict_types=1);

namespace Cit\TotpLogin\Console;

use Cit\TotpLogin\TotpLogin;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2要素認証のリセット（スマホをなくした人や、鍵が壊れた人を、登録からやり直させる）
 * 使い方: php artisan totp-login:reset ユーザー（Google Authenticator に表示する列の値。例：メールアドレス）
 */
class ResetCommand extends Command
{
    protected $signature = 'totp-login:reset {user : リセットするユーザー（Google Authenticator に表示する列の値。例：メールアドレス）}';

    protected $description = 'TotpLogin（6桁の番号による2要素認証）を、指定したユーザーだけリセットします。';

    public function handle(): int
    {
        $value = (string)$this->argument('user');
        $field = (string)config('totp-login.label_field', 'email');
        $table = (string)config('totp-login.table', 'users');
        $keyName = $this->keyName();
        // テーブルの列の情報を1回だけ読み、見分ける列と主キーの列を、同じ結果から名前の完全一致で探す。
        // 検索は設定の名前のまま行うので、大文字・小文字までテーブルと同じ名前の列があるときだけ進む
        // （PostgreSQL などは、大文字・小文字が違えば別の列として扱う。email と "Email" のように両方あるテーブルもある）
        $columns = Schema::getColumns($table);
        $column = self::findColumn($columns, $field);
        if ($column === null) {
            $this->error(self::columnError($columns, $field, $table, '設定の見分ける列', 'config/totp-login.php の label_field と table を確かめてください。'));

            return self::FAILURE;
        }
        if (self::findColumn($columns, $keyName) === null) {
            $this->error(self::columnError($columns, $keyName, $table, 'ログインに使うモデルの主キーの列', 'config/totp-login.php の table が、ログインに使うモデルのテーブルと同じかを確かめてください。'));

            return self::FAILURE;
        }
        $range = self::integerRange(DB::connection()->getDriverName(), strtolower((string)$column['type_name']), strtolower((string)$column['type']));
        if ($range !== null && !self::inRange($value, $range)) {
            $this->error(sprintf('%s の形が正しくないか、列に入る範囲を超えています（%s）。%s は整数の列なので、整数で指定してください。', $field, $value, $field));

            return self::FAILURE;
        }
        // 更新するのと同じテーブル（config/totp-login.php の table）から、最大2件だけ取り出して、1人に決める（使うのは件数と主キーだけなので、主キーの列だけを読む）
        $rows = DB::table($table)->select($keyName)->where($field, $value)->limit(2)->get();
        if ($rows->count() > 1) {
            // 別の人をリセットしないよう、1人に決まらないときは止める
            $this->error(sprintf('%s が「%s」のユーザーが複数いるため、リセットを中止しました。', $field, $value));

            return self::FAILURE;
        }
        $id = $rows->first()->{$keyName} ?? null;
        if ($id === null) {
            $this->error(sprintf('%s が「%s」のユーザーが見つかりません。', $field, $value));

            return self::FAILURE;
        }

        $this->line(sprintf('%s が「%s」のユーザーの2要素認証をリセットします。次のログインで QR コードの登録からやり直します。', $field, $value));
        if (!$this->confirm('リセットしますか？', false)) {
            $this->line('リセットしませんでした。');

            return self::SUCCESS;
        }
        if (!TotpLogin::reset($keyName, $id)) {
            $this->error('リセットできませんでした。config/totp-login.php の table を確かめてください。');

            return self::FAILURE;
        }
        $this->line('リセットしました。');

        return self::SUCCESS;
    }

    /**
     * 列の情報の一覧から、名前が大文字・小文字まで同じ列を返す。なければ null。
     *
     * @param list<array<string, mixed>> $columns Schema::getColumns() の結果
     * @return array<string, mixed>|null
     */
    private static function findColumn(array $columns, string $name): ?array
    {
        foreach ($columns as $column) {
            if ($column['name'] === $name) {
                return $column;
            }
        }

        return null;
    }

    /**
     * 名前が完全一致する列がないときのエラーの文。大文字・小文字だけが違う列があれば、その名前も示す。
     *
     * @param list<array<string, mixed>> $columns Schema::getColumns() の結果
     */
    private static function columnError(array $columns, string $name, string $table, string $what, string $hint): string
    {
        $similar = array_values(array_filter(
            array_map(fn(array $c): string => (string)$c['name'], $columns),
            fn(string $c): bool => strtolower($c) === strtolower($name),
        ));
        if ($similar !== []) {
            return sprintf('%s（%s）が、テーブル（%s）にありません。大文字・小文字だけが違う列（%s）はあります。名前を、大文字・小文字までテーブルと同じにしてください。%s', $what, $name, $table, implode(', ', $similar), $hint);
        }

        return sprintf('%s（%s）が、テーブル（%s）にありません。%s', $what, $name, $table, $hint);
    }

    /**
     * 探す列が整数の列なら、その列に入る値の範囲 [最小, 最大] を返す。整数の列でなければ null。
     * 整数の列には、範囲に入る整数だけを渡す（データベースによっては、「 1」や「1abc」が ID 1 の人に当たったり、
     * 列に入らない値で SQL のエラーになったりするため。「007」のような先頭の0や「-0」も受け付けない）。
     *
     * @param string $driver データベースの種類（例：mysql）
     * @param string $typeName 列の型の名前（例：bigint）
     * @param string $fullType 列の型の全体（例：bigint unsigned）
     * @return array{0: string, 1: string}|null
     */
    private static function integerRange(string $driver, string $typeName, string $fullType): ?array
    {
        $unsigned = str_contains($fullType, 'unsigned');
        $int16 = ['-32768', '32767'];
        $int32 = ['-2147483648', '2147483647'];
        $int64 = ['-9223372036854775808', '9223372036854775807'];

        return match ($driver) {
            'mysql', 'mariadb' => match ($typeName) {
                'tinyint' => $unsigned ? ['0', '255'] : ['-128', '127'],
                'smallint' => $unsigned ? ['0', '65535'] : $int16,
                'mediumint' => $unsigned ? ['0', '16777215'] : ['-8388608', '8388607'],
                'int', 'integer' => $unsigned ? ['0', '4294967295'] : $int32,
                'bigint' => $unsigned ? ['0', '18446744073709551615'] : $int64,
                default => null,
            },
            'pgsql' => match ($typeName) {
                'int2' => $int16,
                'int4' => $int32,
                'int8' => $int64,
                default => null,
            },
            'sqlsrv' => match ($typeName) {
                'tinyint' => ['0', '255'],
                'smallint' => $int16,
                'int' => $int32,
                'bigint' => $int64,
                default => null,
            },
            // SQLite は、型の名前に INT を含む列はどれも整数の列で、型の名前にかかわらず64ビットまで入る
            default => str_contains($typeName, 'int') ? $int64 : null,
        };
    }

    /**
     * 値が、0 か先頭の0がない整数（負の数は先頭に - を1つ）で、範囲 [最小, 最大] に入っているか。
     * PHP の整数で表せない値もあるので、文字のまま比べる。
     *
     * @param array{0: string, 1: string} $range
     */
    private static function inRange(string $value, array $range): bool
    {
        return preg_match('/^(0|-?[1-9][0-9]*)\z/', $value) === 1
            && self::compareIntegers($value, $range[0]) >= 0
            && self::compareIntegers($value, $range[1]) <= 0;
    }

    /**
     * 整数を表す2つの文字列を比べる（a が小さければ -1、同じなら 0、大きければ 1）。
     */
    private static function compareIntegers(string $a, string $b): int
    {
        $aNegative = str_starts_with($a, '-');
        $bNegative = str_starts_with($b, '-');
        if ($aNegative !== $bNegative) {
            return $aNegative ? -1 : 1;
        }
        $x = ltrim($a, '-');
        $y = ltrim($b, '-');
        $result = (strlen($x) <=> strlen($y)) ?: (strcmp($x, $y) <=> 0);

        return $aNegative ? -$result : $result;
    }

    /**
     * ユーザーを見分ける主キーの名前。ログインに使うモデルから読み、分からなければ id とする。
     */
    private function keyName(): string
    {
        $provider = Auth::getProvider();

        return method_exists($provider, 'createModel') ? (string)$provider->createModel()->getAuthIdentifierName() : 'id';
    }
}
