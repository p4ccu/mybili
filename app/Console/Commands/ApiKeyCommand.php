<?php

namespace App\Console\Commands;

use App\Services\ApiKeyService;
use Illuminate\Console\Command;

/**
 * 接口 API Key 管理（自动化调用方凭证，如 Cookie 同步扩展）。
 *
 * 密钥默认由系统首次自动生成并保存在本地持久化目录（默认主库同目录），
 * 本命令用于查看路径/密钥、指定设置与轮换。
 */
class ApiKeyCommand extends Command
{
    protected $signature = 'app:api-key
                                {--set= : 设置指定 API Key（至少 16 位）}
                                {--rotate : 轮换（重新生成强随机密钥）}';

    protected $description = '查看/设置/轮换接口 API Key（Cookie 等自动化接口凭证）';

    public function handle(ApiKeyService $service): int
    {
        if (($set = $this->option('set')) !== null && $set !== '') {
            try {
                $service->setKey((string) $set);
            } catch (\InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return 1;
            }

            $this->info('API Key 已设置。');
            $this->line('  文件: '.$service->keyFilePath());
            $this->comment('提示：旧 API Key 已失效，调用方需同步更新。');

            return 0;
        }

        if ($this->option('rotate')) {
            $key = $service->rotate();
            $this->info('已轮换 API Key（旧密钥立即失效）：');
        } else {
            $key = $service->ensureKey();
            $this->info('API Key（不存在时已自动生成）：');
        }

        $this->line('  密钥: '.$key);
        $this->line('  文件: '.$service->keyFilePath());
        $this->line('  用法: X-API-Key: '.$key);

        if (! config('sso.enabled') && ! config('password_login.enabled')) {
            $this->comment('提示：密码登录/SSO 均未开启，Cookie 接口当前无需 API Key（默认关闭）。');
        }

        return 0;
    }
}