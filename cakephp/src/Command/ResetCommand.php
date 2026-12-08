<?php
declare(strict_types=1);

namespace TotpLogin\Command;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Core\Configure;
use Cake\Database\Driver\Mysql;
use Cake\Database\Driver\Postgres;
use Cake\Database\Driver\Sqlserver;
use LogicException;
use TotpLogin\TotpLogin;

/**
 * 2要素認証のリセット（スマホをなくした人や、鍵が壊れた人を、登録からやり直させる）
 * 使い方: bin/cake totp_login reset ユーザー（Google Authenticator に表示する列の値。例：メールアドレス）
 *         bin/cake totp_login reset --id ユーザーの ID（Google Authenticator にユーザーの ID が表示されている人）
 */
class ResetCommand extends Command
{
    public static function defaultName(): string
    {
        return 'totp_login reset';
    }

    public static function getDescription(): string
    {
        return 'TotpLogin（6桁の番号による2要素認証）を、指定したユーザーだけリセットします。';
    }

    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return $parser
            ->addArgument('user', [
                'help' => 'リセットするユーザー（Google Authenticator に表示する列の値。例：メールアドレス）',
            ])
            ->addOption('id', [
                'help' => 'ユーザーの ID で指定する（ユーザーを見分ける列の値が文字・数字でない人は、Google Authenticator にユーザーの ID が表示される）',
            ]);
    }

    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $id = $args->getOption('id');
        $userArg = $args->getArgument('user');
        if (($id === null) === ($userArg === null)) {
            $io->error('リセットするユーザーを、列の値（例：bin/cake totp_login reset demo@example.com）か、--id（例：bin/cake totp_login reset --id 5）のどちらか1つで指定してください。');

            return static::CODE_ERROR;
        }
        // 主キーが複数の列のテーブルなら、何も書き換えずに止める
        try {
            $primaryKey = TotpLogin::primaryKey();
        } catch (LogicException $e) {
            $io->error($e->getMessage());

            return static::CODE_ERROR;
        }

        if ($id !== null) {
            // ID は主キーなので、1人に決まる
            $field = 'ID';
            $value = (string)$id;
            if (!$this->acceptsValue($primaryKey, $value)) {
                $io->error(sprintf('ID の形が正しくないか、列に入る範囲を超えています（%s）。整数で指定してください（例：--id 5）。', $value));

                return static::CODE_ERROR;
            }
            $user = TotpLogin::findUser($value);
            if ($user === null) {
                $io->error(sprintf('ID が「%s」のユーザーが見つかりません。', $value));

                return static::CODE_ERROR;
            }
        } else {
            $value = (string)$userArg;
            $field = (string)Configure::read('TotpLogin.labelField', 'email');
            // 列が見つからなければ、設定の誤りなので、検索の前に止める
            if (!TotpLogin::users()->getSchema()->hasColumn($field)) {
                $io->error(sprintf('設定の見分ける列（%s）が、テーブル（%s）にありません。config/totp_login.php の labelField と table を確かめてください。', $field, TotpLogin::users()->getTable()));

                return static::CODE_ERROR;
            }
            if (!$this->acceptsValue($field, $value)) {
                $io->error(sprintf('%s の形が正しくないか、列に入る範囲を超えています（%s）。%s は整数の列なので、整数で指定してください。', $field, $value, $field));

                return static::CODE_ERROR;
            }
            $table = TotpLogin::users();
            $users = $table->find()->where([$table->aliasField($field) => $value])->limit(2)->all()->toList();
            if ($users === []) {
                $io->error(sprintf('%s が「%s」のユーザーが見つかりません。', $field, $value));

                return static::CODE_ERROR;
            }
            if (count($users) > 1) {
                // 別の人をリセットしないよう、1人に決まらないときは止める
                $io->error(sprintf('%s が「%s」のユーザーが複数いるため、リセットを中止しました。', $field, $value));

                return static::CODE_ERROR;
            }
            $user = $users[0];
        }
        // ID が大きすぎて正しく扱えない人なら、別の人を書き換えないよう、何もせずに止める
        try {
            TotpLogin::assertSupportedId($user->get($primaryKey));
        } catch (LogicException $e) {
            $io->error($e->getMessage());

            return static::CODE_ERROR;
        }

        $io->out(sprintf('%s が「%s」のユーザーの2要素認証をリセットします。次のログインで QR コードの登録からやり直します。', $field, $value));
        if ($io->askChoice('リセットしますか？', ['y', 'n'], 'n') !== 'y') {
            $io->out('リセットしませんでした。');

            return static::CODE_SUCCESS;
        }
        if (!TotpLogin::reset($user)) {
            $io->error('リセットできませんでした。');

            return static::CODE_ERROR;
        }
        $io->out('リセットしました。');

        return static::CODE_SUCCESS;
    }

    /**
     * 探す列に、この値を渡してよいか。整数の列なら、その列に入る範囲の整数だけを受け付ける
     * （「1.5」や「 1」が ID 1 の人に、範囲を超える数字が最大値の ID の人に当たったり、「abc」や列に入らない値で例外になったりしないように。
     * 「007」のような先頭の0や「-0」も受け付けない）。整数でない列なら、そのまま受け付ける。
     */
    private function acceptsValue(string $column, string $value): bool
    {
        $range = self::integerRange($column);

        return $range === null || self::inRange($value, $range);
    }

    /**
     * 探す列が整数の列なら、その列に入る値の範囲 [最小, 最大] を返す。整数の列でなければ null。
     * CakePHP は値を PHP の整数に変えて渡すので、PHP の整数の範囲を超える値は受け付けない。
     * MySQL の MEDIUMINT は CakePHP では INT と同じ種類になるので、INT の範囲で確かめる（MySQL は、列に入らない値でもエラーにならず、見つからないだけ）。
     *
     * @return array{0: string, 1: string}|null
     */
    private static function integerRange(string $column): ?array
    {
        $table = TotpLogin::users();
        $info = $table->getSchema()->getColumn($column) ?? [];
        $type = $info['type'] ?? null;
        $unsigned = ($info['unsigned'] ?? false) === true;
        $driver = $table->getConnection()->getDriver();
        $int16 = ['-32768', '32767'];
        $int32 = ['-2147483648', '2147483647'];
        $int64 = ['-9223372036854775808', '9223372036854775807'];

        if (!in_array($type, ['tinyinteger', 'smallinteger', 'integer', 'biginteger'], true)) {
            return null;
        }
        if ($driver instanceof Mysql) {
            return match ($type) {
                'tinyinteger' => $unsigned ? ['0', '255'] : ['-128', '127'],
                'smallinteger' => $unsigned ? ['0', '65535'] : $int16,
                'integer' => $unsigned ? ['0', '4294967295'] : $int32,
                default => $unsigned ? ['0', $int64[1]] : $int64,
            };
        }
        if ($driver instanceof Postgres) {
            return match ($type) {
                'smallinteger' => $int16,
                'integer' => $int32,
                default => $int64,
            };
        }
        if ($driver instanceof Sqlserver) {
            return match ($type) {
                'tinyinteger' => ['0', '255'],
                'smallinteger' => $int16,
                'integer' => $int32,
                default => $int64,
            };
        }

        // SQLite は、型の名前にかかわらず、整数の列には64ビットまで入る
        return $int64;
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
}
