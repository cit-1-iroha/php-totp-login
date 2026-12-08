<?php
declare(strict_types=1);

namespace Cit\TotpLogin\Console;

use chillerlan\QRCode\QRCode;
use Cit\TotpLogin\TotpLogin;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * セットアップウィザード
 * 使い方: php artisan totp-login:setup
 */
class SetupCommand extends Command
{
    protected $signature = 'totp-login:setup';

    protected $description = 'TotpLogin（6桁の番号による2要素認証）のセットアップをします。';

    public function handle(): int
    {
        $this->line('==============================');
        $this->line(' TotpLogin セットアップ');
        $this->line('==============================');
        $this->newLine();

        // 1. 動かすための条件を確認する
        $this->line('[1/5] 動かすための条件を確認します');
        if (!class_exists(QRCode::class)) {
            $this->error('QR コードの部品（chillerlan/php-qrcode）が見つかりません。README の手順で composer require を実行してください。');

            return self::FAILURE;
        }
        $this->line('  OK');
        $this->newLine();

        // 2. ユーザーのテーブルを確かめる
        $this->line('[2/5] ユーザーのテーブルを確かめます');
        while (true) {
            $table = (string)$this->ask('  ユーザーのテーブル', (string)config('totp-login.table', 'users'));
            if (Schema::hasTable($table)) {
                break;
            }
            // 質問なしのモード（--no-interaction）では同じ答えが返り続けるので、くり返さずに止める
            if (!$this->input->isInteractive()) {
                $this->error(sprintf('テーブル（%s）がありません。config/totp-login.php の table を直すか、質問ありのモードで実行してください。', $table));

                return self::FAILURE;
            }
            $this->warn('  そのテーブルはありません。');
        }
        // テーブルの列は1回だけ読む。名前は、Laravel の Schema::hasColumn() と同じく、大文字・小文字を区別せずに比べる
        $rawColumns = Schema::getColumnListing($table);
        $columns = array_map(strtolower(...), $rawColumns);
        // ログインの処理は列を小文字の名前で読むので、大文字を含む名前の2要素認証の列があれば止める
        $wrongCase = array_values(array_filter(
            $rawColumns,
            fn(string $c): bool => in_array(strtolower($c), TotpLogin::COLUMNS, true) && $c !== strtolower($c),
        ));
        if ($wrongCase !== []) {
            $this->error('2要素認証の列の名前に大文字が含まれています: ' . implode(', ', $wrongCase) . '。列の名前を小文字（' . implode(', ', array_map(strtolower(...), $wrongCase)) . '）に変えてから、もう一度実行してください。');

            return self::FAILURE;
        }
        $existing = array_values(array_intersect(TotpLogin::COLUMNS, $columns));
        $this->newLine();

        // 3. 設定を決める
        $this->line('[3/5] 設定を決めます');
        $issuer = (string)$this->ask('  Google Authenticator に表示するアプリ名', (string)config('app.name', 'Laravel'));
        while (true) {
            // 既定値は設定ファイルの値（設定ファイルがなければ email）
            $labelField = (string)$this->ask('  Google Authenticator に表示する、ユーザーを見分ける列', (string)config('totp-login.label_field', 'email'));
            // ログインの処理はこの名前のまま列を読むので、大文字・小文字までテーブルと同じ名前のときだけ受け付ける
            if (in_array($labelField, $rawColumns, true)) {
                break;
            }
            // 質問なしのモード（--no-interaction）では同じ答えが返り続けるので、くり返さずに止める
            if (!$this->input->isInteractive()) {
                $this->error(sprintf('ユーザーを見分ける列（%s）がテーブルにありません。質問ありのモードで実行して、列を選んでください。', $labelField));

                return self::FAILURE;
            }
            $this->warn(in_array(strtolower($labelField), $columns, true)
                ? '  列の名前を、テーブルと同じ大文字・小文字で入力してください。'
                : '  その列はテーブルにありません。');
        }
        $loginUrl = (string)$this->ask('  ID・パスワードの画面の URL', '/login');
        $redirect = (string)$this->ask('  ログイン後に開く URL', '/');
        $this->newLine();

        // 4. 設定ファイルを作る
        $this->line('[4/5] 設定ファイルを作ります');
        $configPath = config_path('totp-login.php');
        if (is_file($configPath) && !$this->confirm('  config/totp-login.php はすでにあります。上書きしますか？', false)) {
            // 設定は元のテーブルのままなので、別のテーブルに列を足すと、設定とデータベースが食い違う
            $configured = (string)config('totp-login.table', 'users');
            if ($configured !== $table) {
                $this->error(sprintf('config/totp-login.php のテーブル（%s）と、選んだテーブル（%s）が違います。上書きするか、同じテーブルを選んでやり直してください。', $configured, $table));

                return self::FAILURE;
            }
            $this->line('  上書きしませんでした。');
        } else {
            $config = "<?php\n\n"
                . "// php artisan totp-login:setup で作られた設定ファイルです。\n"
                . "return [\n"
                . "    'table' => " . var_export($table, true) . ",\n"
                . "    'issuer' => " . var_export($issuer, true) . ",\n"
                . "    'label_field' => " . var_export($labelField, true) . ",\n"
                . "    'login_url' => " . var_export($loginUrl, true) . ",\n"
                . "    'redirect' => " . var_export($redirect, true) . ",\n"
                . "];\n";
            if (file_put_contents($configPath, $config) === false) {
                $this->error('config/totp-login.php を書き込めませんでした。');

                return self::FAILURE;
            }
            $this->line('  config/totp-login.php ... 作成しました');
        }
        $this->newLine();

        // 5. テーブルに列を追加する（マイグレーションを作って実行する）
        $this->line('[5/5] テーブルに列を追加します');
        $missing = array_values(array_diff(TotpLogin::COLUMNS, $existing));
        if ($missing === []) {
            $this->line('  必要な列はすでにあります。');
        } else {
            // 前に作って、まだ実行していないマイグレーションがあれば使い回す（同じ列を足すファイルを2つ作らない）
            $suffix = '_add_totp_login_columns_to_' . $table . '_table.php';
            $migrator = $this->laravel['migrator'];
            $ran = $migrator->repositoryExists() ? $migrator->getRepository()->getRan() : [];
            $found = array_values(array_filter(
                glob(database_path('migrations/*' . $suffix)) ?: [],
                fn(string $path): bool => !in_array(basename($path, '.php'), $ran, true),
            ));
            if ($found !== []) {
                // まだ実行していないファイルが、今足りない列をちょうど足すものかを確かめる
                $file = basename($found[0]);
                preg_match_all("/->[a-zA-Z]+\\('(totp_[a-z_]+)'/", (string)file_get_contents($found[0]), $m);
                $inFile = array_values(array_unique($m[1]));
                sort($inFile);
                $need = $missing;
                sort($need);
                if (count($found) > 1 || $inFile !== $need) {
                    $this->error('まだ実行していない database/migrations/' . $file . ' などが、今足りない列（' . implode(', ', $missing) . '）と合っていません。そのファイルを消してから、もう一度実行してください。');

                    return self::FAILURE;
                }
                $this->line('  database/migrations/' . $file . ' ... 前に作ったものを使います');
            } else {
                $file = date('Y_m_d_His') . $suffix;
                if (file_put_contents(database_path('migrations/' . $file), $this->migration($table, $missing)) === false) {
                    $this->error('database/migrations/' . $file . ' を書き込めませんでした。');

                    return self::FAILURE;
                }
                $this->line('  database/migrations/' . $file . ' ... 作成しました');
            }
            // 質問なしのモードでは「実行しますか？」に「いいえ」が返る。-q では案内も表示されないので、列が足りないことをエラーで知らせて止める
            if (!$this->input->isInteractive()) {
                $this->error('質問なしのモードのため、php artisan migrate を実行していません。足りない列（' . implode(', ', $missing) . '）を追加するには、php artisan migrate を実行してください（database/migrations/' . $file . '）。', 'quiet');

                return self::FAILURE;
            }
            if ($this->confirm('  php artisan migrate を今すぐ実行しますか？（ほかにまだ実行していないマイグレーションがあれば、それも実行されます）', false)) {
                if ($this->call('migrate', ['--force' => true]) !== self::SUCCESS) {
                    $this->error('php artisan migrate に失敗しました。');

                    return self::FAILURE;
                }
                $still = array_values(array_diff(TotpLogin::COLUMNS, array_map(strtolower(...), Schema::getColumnListing($table))));
                if ($still !== []) {
                    $this->error('列を追加できませんでした: ' . implode(', ', $still));

                    return self::FAILURE;
                }
                $this->line('  列を追加しました。');
            } else {
                $this->line('  実行しませんでした。あとで php artisan migrate を実行してください。');
            }
        }
        $this->newLine();

        $this->line('セットアップが終わりました。');
        $this->newLine();
        if ($this->laravel->configurationIsCached()) {
            // 設定のキャッシュがあると、書き換えた config/totp-login.php が読まれない
            $this->warn('設定のキャッシュが有効です。php artisan config:cache をもう一度実行して、書き換えた設定を反映してください。');
            $this->newLine();
        }
        $this->line('最後に、ログイン処理の Auth::attempt() を、次のように置き換えてください。');
        $this->line('（パスワードが違えば null が返るので、そのあとに今までの失敗の処理を書く）');
        $this->newLine();
        // コードは字下げや記号を崩さずに、そのまま出す
        $raw = $this->output->getOutput();
        $raw->writeln('    if ($response = \Cit\TotpLogin\TotpLogin::attempt($request, $credentials, $request->boolean(\'remember\'))) {', OutputInterface::OUTPUT_RAW);
        $raw->writeln('        return $response;', OutputInterface::OUTPUT_RAW);
        $raw->writeln('    }', OutputInterface::OUTPUT_RAW);
        $this->newLine();

        return self::SUCCESS;
    }

    /**
     * @param list<string> $columns 追加する列
     */
    private function migration(string $table, array $columns): string
    {
        $defs = [
            'totp_secret' => "\$table->string('totp_secret', 64)->nullable();",
            'totp_enabled' => "\$table->smallInteger('totp_enabled')->default(0);",
            'totp_last_step' => "\$table->bigInteger('totp_last_step')->nullable();",
            'totp_failed_attempts' => "\$table->integer('totp_failed_attempts')->default(0);",
            'totp_locked_until' => "\$table->bigInteger('totp_locked_until')->default(0);",
            'totp_generation' => "\$table->integer('totp_generation')->default(0);",
        ];
        $up = implode("\n", array_map(fn(string $c): string => '            ' . $defs[$c], $columns));
        $down = "            \$table->dropColumn(['" . implode("', '", $columns) . "']);";
        $tableExport = var_export($table, true);

        return <<<PHP
<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

// php artisan totp-login:setup で作られたマイグレーションです。
return new class extends Migration
{
    public function up(): void
    {
        Schema::table({$tableExport}, function (Blueprint \$table) {
{$up}
        });
    }

    public function down(): void
    {
        Schema::table({$tableExport}, function (Blueprint \$table) {
{$down}
        });
    }
};

PHP;
    }
}
