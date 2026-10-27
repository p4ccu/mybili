<?php

namespace App\Console\Commands;

use App\Services\PasswordLoginService;
use Illuminate\Console\Command;

/**
 * 密码登录密码管理（PASSWORD_LOGIN_ENABLED）。
 *
 * 密码默认由系统首次自动生成并保存在本地持久化目录（默认主库同目录），
 * 本命令用于查看路径/密码、指定设置与轮换，避免手工翻文件。
 * 登录成功后也可在设置页"安全"分组修改密码。
 */
class PasswordLoginCommand extends Command
{
    protected $signature = 'app:password-login
                                {--set= : 设置指定密码（至少 8 位）}
                                {--rotate : 轮换（重新生成强密码）}';

    protected $description = '查看/设置/轮换密码登录密码（PASSWORD_LOGIN_ENABLED）';

    public function handle(PasswordLoginService $service): int
    {
        if (($set = $this->option('set')) !== null && $set !== '') {
            try {
                $service->setPassword((string) $set);
            } catch (\InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return 1;
            }

            $this->info('密码登录密码已设置。');
            $this->line('  文件: '.$service->passwordFilePath());
            $this->comment('提示：所有已登录会话已失效，需重新登录。');

            return 0;
        }

        if ($this->option('rotate')) {
            $password = $service->rotate();
            $this->info('已轮换密码登录密码：');
        } else {
            $password = $service->ensurePassword();
            $this->info('密码登录密码（不存在时已自动生成）：');
        }

        $this->line('  密码: '.$password);
        $this->line('  文件: '.$service->passwordFilePath());

        if (! config('password_login.enabled')) {
            $this->comment('提示：PASSWORD_LOGIN_ENABLED 未开启，登录入口当前不可用（默认关闭）。');
        } else {
            $this->line('  登录入口: /auth/login');
        }

        return 0;
    }
}