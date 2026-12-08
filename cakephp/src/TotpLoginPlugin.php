<?php
declare(strict_types=1);

namespace TotpLogin;

use Cake\Core\BasePlugin;
use Cake\Core\Configure;
use Cake\Core\PluginApplicationInterface;
use Cake\Routing\RouteBuilder;

/**
 * TotpLogin プラグイン。
 * 6桁の番号の画面（/totp-login/enroll・/totp-login/verify）と、セットアップのコマンドを追加する。
 */
class TotpLoginPlugin extends BasePlugin
{
    public function bootstrap(PluginApplicationInterface $app): void
    {
        // セットアップのコマンドが作る設定ファイル（config/totp_login.php）があれば読み込む
        if (is_file(CONFIG . 'totp_login.php')) {
            Configure::load('totp_login');
        }
    }

    public function routes(RouteBuilder $routes): void
    {
        $routes->plugin('TotpLogin', ['path' => '/totp-login'], function (RouteBuilder $builder): void {
            $builder->connect('/enroll', ['controller' => 'Totp', 'action' => 'enroll']);
            $builder->connect('/verify', ['controller' => 'Totp', 'action' => 'verify']);
        });
        parent::routes($routes);
    }
}
