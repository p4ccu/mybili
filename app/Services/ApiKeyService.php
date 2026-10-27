<?php

namespace App\Services;

use Illuminate\Support\Facades\File;

/**
 * 接口 API Key：自动化调用方（如 Cookie 同步扩展）的长期凭证。
 *
 * 设计（与 PasswordLoginService 同模式，公网安全 + 生产可靠性）：
 *  - 密钥保存在"本地持久化目录"（默认与主库同目录，即 compose 持久化卷内），
 *    容器升级/重建不丢；文件权限 0600、不在 Web 根下，不入数据库；
 *  - 写入采用"临时文件 + rename"原子替换，并发读写下不会读到半个密钥；
 *  - 首次生成 32 字节 base64url 强随机（256 位熵，暴力枚举不可行）；
 *  - 校验 SHA-256 后 hash_equals（定长比较，抗时序侧信道）。
 */
class ApiKeyService
{
    /** 自定义密钥最短长度 */
    public const MIN_LENGTH = 16;

    /** 密钥文件默认路径：主库同目录（必然在持久化卷内） */
    public function keyFilePath(): string
    {
        $configured = (string) config('apikey.file');

        return $configured !== ''
            ? $configured
            : dirname((string) config('database.connections.sqlite.database')).'/api-key.txt';
    }

    /**
     * 确保密钥存在：首次调用生成并持久化，之后稳定返回同一密钥。
     */
    public function ensureKey(): string
    {
        $stored = $this->readStored();
        if ($stored !== '') {
            return $stored;
        }

        return $this->rotate();
    }

    /**
     * 设置指定密钥（CLI --set 共用）。
     *
     * @throws \InvalidArgumentException 密钥过短或含换行符
     */
    public function setKey(string $key): void
    {
        $key = trim($key);
        if (mb_strlen($key) < self::MIN_LENGTH) {
            throw new \InvalidArgumentException('API Key 至少 '.self::MIN_LENGTH.' 位');
        }
        if (str_contains($key, "\n") || str_contains($key, "\r")) {
            throw new \InvalidArgumentException('API Key 不能包含换行符');
        }

        $this->write($key);
    }

    /**
     * 轮换密钥（重新生成强随机并覆盖保存，旧密钥立即失效）。
     */
    public function rotate(): string
    {
        $key = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->write($key);

        return $key;
    }

    /**
     * 定长比较校验（sha256 后 hash_equals）。空输入恒拒绝。
     */
    public function verify(?string $input): bool
    {
        if ($input === null || trim($input) === '') {
            return false;
        }
        $stored = $this->readStored();
        if ($stored === '') {
            return false;
        }

        return hash_equals(hash('sha256', $stored), hash('sha256', trim($input)));
    }

    /**
     * 从请求中提取 API Key：X-API-Key 头（首选）→ Authorization: Bearer
     * → apikey 参数（query/form，兼容无法自定义请求头的简单工具）。
     */
    public function extractFromRequest(\Illuminate\Http\Request $request): ?string
    {
        $header = trim((string) $request->header('X-API-Key'));
        if ($header !== '') {
            return $header;
        }

        $auth = trim((string) $request->header('Authorization'));
        if (stripos($auth, 'Bearer ') === 0) {
            return trim(substr($auth, 7));
        }

        $param = $request->input('apikey');

        return is_string($param) && trim($param) !== '' ? trim($param) : null;
    }

    /** 读取已存密钥（文件缺失/为空返回空串，不在此处生成） */
    private function readStored(): string
    {
        $path = $this->keyFilePath();
        if (! is_file($path)) {
            return '';
        }

        return trim((string) File::get($path));
    }

    /**
     * 原子写入：先写同目录临时文件再 rename 覆盖（同 PasswordLoginService）。
     */
    private function write(string $key): void
    {
        $path = $this->keyFilePath();
        File::ensureDirectoryExists(dirname($path));

        $tmp = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
        File::put($tmp, $key.PHP_EOL);
        @chmod($tmp, 0600);
        rename($tmp, $path);
        @chmod($path, 0600);
    }
}