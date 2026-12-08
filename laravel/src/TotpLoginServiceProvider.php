<?php
declare(strict_types=1);

namespace Cit\TotpLogin;

use Cit\TotpLogin\Console\ResetCommand;
use Cit\TotpLogin\Console\SetupCommand;
use Illuminate\Support\ServiceProvider;

/**
 * 6桁の番号の画面（/totp-login/enroll・/totp-login/verify）と、セットアップのコマンドを追加する。
 */
class TotpLoginServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/totp-login.php', 'totp-login');
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__ . '/../routes/web.php');
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'totp-login');

        if ($this->app->runningInConsole()) {
            $this->commands([SetupCommand::class, ResetCommand::class]);
        }
    }
}
