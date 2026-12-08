<?php
declare(strict_types=1);

namespace TotpLogin\Command;

use Cake\Cache\Cache;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Core\Configure;
use Cake\ORM\TableRegistry;
use chillerlan\QRCode\QRCode;
use Throwable;
use TotpLogin\TotpLogin;

/**
 * セットアップウィザード
 * 使い方: bin/cake totp_login setup
 */
class SetupCommand extends Command
{
    public static function defaultName(): string
    {
        return 'totp_login setup';
    }

    public static function getDescription(): string
    {
        return 'TotpLogin（6桁の番号による2要素認証）のセットアップをします。';
    }

    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $io->out('==============================');
        $io->out(' TotpLogin セットアップ');
        $io->out('==============================');
        $io->out();

        // 1. 動かすための条件を確認する
        $io->out('[1/5] 動かすための条件を確認します');
        if (!class_exists(QRCode::class)) {
            $io->error('QR コードの部品（chillerlan/php-qrcode）が見つかりません。README の手順で composer require を実行してください。');

            return static::CODE_ERROR;
        }
        if (!class_exists(\Authentication\Controller\Component\AuthenticationComponent::class)) {
            $io->error('cakephp/authentication が見つかりません。このプラグインは cakephp/authentication でログインしているアプリで使います。');

            return static::CODE_ERROR;
        }
        $io->out('  OK');
        $io->out();

        // 2. ユーザーのテーブルを確かめる
        $io->out('[2/5] ユーザーのテーブルを確かめます');
        // 既定値は設定ファイルの値（設定ファイルがなければ Users）
        $alias = $io->ask('  ユーザーの Table クラスの名前', (string)Configure::read('TotpLogin.table', 'Users'));
        try {
            $table = TableRegistry::getTableLocator()->get($alias);
            $schema = $table->getConnection()->getSchemaCollection()->describe($table->getTable());
        } catch (Throwable $e) {
            $io->error('テーブルを読み込めませんでした: ' . $e->getMessage());

            return static::CODE_ERROR;
        }
        // 主キーが複数の列でできたテーブルには対応しない（最初の列だけで探すと、複数の人の行を書き換えてしまうため）
        $primaryKey = (array)$table->getPrimaryKey();
        if (count($primaryKey) !== 1) {
            $io->error(sprintf('テーブルの主キーが1つの列ではありません（%s）。このプラグインは、主キーが1つの列のテーブルだけに対応しています。', $primaryKey === [] ? '主キーなし' : implode(', ', $primaryKey)));

            return static::CODE_ERROR;
        }
        $existing = array_values(array_filter(TotpLogin::COLUMNS, fn(string $c): bool => $schema->hasColumn($c)));
        $io->out('  テーブル: ' . $table->getTable());
        $io->out();

        // 3. 設定を決める
        $io->out('[3/5] 設定を決めます');
        $issuer = $io->ask('  Google Authenticator に表示するアプリ名', (string)Configure::read('TotpLogin.issuer', 'CakePHP'));
        // 既定値は設定ファイルの値。設定ファイルがなければ、email・username の列があればそれを使う
        $defaultLabel = (string)Configure::read(
            'TotpLogin.labelField',
            $schema->hasColumn('email') ? 'email' : ($schema->hasColumn('username') ? 'username' : ''),
        );
        while (true) {
            $labelField = $io->ask('  Google Authenticator に表示する、ユーザーを見分ける列', $defaultLabel);
            if ($schema->hasColumn($labelField)) {
                break;
            }
            // --quiet を付けると質問なしのモードになり、同じ答え（既定値）が返り続けるので、くり返さずに止める
            if ($args->getOption('quiet')) {
                $io->error(sprintf(
                    'ユーザーを見分ける列（%s）がテーブルにありません。--quiet を付けずに実行して、列を選んでください。',
                    $labelField !== '' ? $labelField : 'email・username',
                ));

                return static::CODE_ERROR;
            }
            $io->warning('  その列はテーブルにありません。');
        }
        $loginUrl = $io->ask('  ID・パスワードの画面の URL', '/users/login');
        $redirect = $io->ask('  ログイン後に開く URL', '/');
        $io->out();

        // 4. 設定ファイルを作る
        $io->out('[4/5] 設定ファイルを作ります');
        $configPath = CONFIG . 'totp_login.php';
        if (is_file($configPath) && $io->askChoice('  config/totp_login.php はすでにあります。上書きしますか？', ['y', 'n'], 'n') !== 'y') {
            // 設定は元のテーブルのままなので、別のテーブルに列を足すと、設定とデータベースが食い違う
            $configured = (string)Configure::read('TotpLogin.table', 'Users');
            if ($configured !== $alias) {
                $io->error(sprintf('config/totp_login.php のテーブル（%s）と、選んだテーブル（%s）が違います。上書きするか、同じテーブルを選んでやり直してください。', $configured, $alias));

                return static::CODE_ERROR;
            }
            $io->out('  上書きしませんでした。');
            $configNote = 'config/totp_login.php は今のままにしました。';
        } else {
            $config = "<?php\n\n"
                . "// bin/cake totp_login setup で作られた設定ファイルです。\n"
                . "return [\n"
                . "    'TotpLogin' => [\n"
                . "        'table' => " . var_export($alias, true) . ",\n"
                . "        'issuer' => " . var_export($issuer, true) . ",\n"
                . "        'labelField' => " . var_export($labelField, true) . ",\n"
                . "        'loginUrl' => " . var_export($loginUrl, true) . ",\n"
                . "        'redirect' => " . var_export($redirect, true) . ",\n"
                . "    ],\n"
                . "];\n";
            if (file_put_contents($configPath, $config) === false) {
                $io->error('config/totp_login.php を書き込めませんでした。');

                return static::CODE_ERROR;
            }
            $io->out('  config/totp_login.php ... 作成しました');
            $configNote = 'config/totp_login.php は作りました。';
        }
        $io->out();

        // 5. テーブルに列を追加する
        $io->out('[5/5] テーブルに列を追加します');
        $types = [
            'totp_secret' => 'VARCHAR(64) NULL',
            'totp_enabled' => 'SMALLINT NOT NULL DEFAULT 0',
            'totp_last_step' => 'BIGINT NULL',
            'totp_failed_attempts' => 'INTEGER NOT NULL DEFAULT 0',
            'totp_locked_until' => 'BIGINT NOT NULL DEFAULT 0',
            'totp_generation' => 'INTEGER NOT NULL DEFAULT 0',
        ];
        $driver = $table->getConnection()->getDriver();
        $sqls = [];
        foreach ($types as $column => $type) {
            if (in_array($column, $existing, true)) {
                continue;
            }
            $sqls[] = 'ALTER TABLE ' . $driver->quoteIdentifier($table->getTable())
                . ' ADD COLUMN ' . $driver->quoteIdentifier($column) . ' ' . $type;
        }
        if ($sqls === []) {
            $io->out('  必要な列はすでにあります。');
        } elseif ($args->getOption('quiet')) {
            // --quiet では「実行しますか？」に n が返り、案内も表示されないので、列が足りないことをエラーで知らせて止める
            $io->error('--quiet を付けているため、列を追加していません。' . $configNote . '--quiet を付けずに実行するか、次の SQL を自分で実行してください。SQL を実行すると、必要な列がそろいます。初めて入れるときは、そのあと、README のとおりログイン処理に1行足してください。');
            foreach ($sqls as $sql) {
                $io->error('    ' . $sql . ';');
            }

            return static::CODE_ERROR;
        } else {
            $io->out('  次の SQL を実行します。');
            foreach ($sqls as $sql) {
                $io->out('    ' . $sql . ';');
            }
            if ($io->askChoice('  実行しますか？', ['y', 'n'], 'n') !== 'y') {
                $io->out('  実行しませんでした。上の SQL を自分で実行してください。');
            } else {
                foreach ($sqls as $sql) {
                    $table->getConnection()->execute($sql);
                }
                // 古いテーブルの情報が残らないようにする
                if (Cache::getConfig('_cake_model_') !== null) {
                    Cache::clear('_cake_model_');
                }
                $io->out('  列を追加しました。');
            }
        }
        $io->out();

        $io->out('セットアップが終わりました。');
        $io->out();
        $io->out('最後に、ログイン処理に次の1行を足してください。');
        $io->out('（例：src/Controller/UsersController.php の login()）');
        $io->out();
        $io->out('    $result = $this->Authentication->getResult();');
        $io->out('    if ($result && $result->isValid()) {');
        $io->out('        return \TotpLogin\TotpLogin::start($this); // ← この1行を足す');
        $io->out('        ...');
        $io->out();

        return static::CODE_SUCCESS;
    }
}
