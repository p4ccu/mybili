<?php

namespace App\Services;

use Illuminate\Support\Facades\File;

/**
 * 密码登录（非 SSO）：密码持久化与校验。
 *
 * 设计（公网安全 + 生产可靠性）：
 *  - 密码保存在"本地持久化目录"（默认与主库同目录，即 compose 持久化卷内），
 *    容器升级/重建不丢；文件权限 0600、目录不在 Web 根下，不入数据库
 *    —— 视频/弹幕/评论大库场景零表写入，不增加 SQLite 锁竞争；
 *  - 写入采用"临时文件 + rename"原子替换，并发读写下不会读到半个密码；
 *  - 首次启用自动生成强密码（32 字节 base64url），保证开启即用、不会锁死；
 *    之后稳定复用，可在设置页修改，或 app:password-login 设置/轮换；
 *  - 校验 SHA-256 后 hash_equals（定长比较，抗时序侧信道）；
 *  - fingerprint() = 当前密码指纹，随票据签发并逐请求校验，
 *    改密/轮换后旧票据立即失效（无需等待票据 TTL）。
 */
class PasswordLoginService
{
    /** 新密码最短长度（设置页与 CLI 共用） */
    public const MIN_LENGTH = 8;

    /** 密码文件默认路径：主库同目录（必然在持久化卷内） */
    public function passwordFilePath(): string
    {
        $configured = (string) config('password_login.password_file');

        return $configured !== ''
            ? $configured
            : dirname((string) config('database.connections.sqlite.database')).'/password-login.txt';
    }

    /**
     * 确保密码存在：首次调用生成并持久化，之后稳定返回同一密码。
     */
    public function ensurePassword(): string
    {
        $stored = $this->readStored();
        if ($stored !== '') {
            return $stored;
        }

        return $this->rotate();
    }

    /**
     * 设置指定密码（设置页修改密码 / CLI --set 共用）。
     *
     * @throws \InvalidArgumentException 密码过短或含换行符
     */
    public function setPassword(string $password): void
    {
        $password = trim($password);
        if (mb_strlen($password) < self::MIN_LENGTH) {
            throw new \InvalidArgumentException('密码至少 '.self::MIN_LENGTH.' 位');
        }
        if (str_contains($password, "\n") || str_contains($password, "\r")) {
            throw new \InvalidArgumentException('密码不能包含换行符');
        }

        $this->write($password);
    }

    /**
     * 轮换密码（重新生成强密码并覆盖保存）。
     */
    public function rotate(): string
    {
        $password = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->write($password);

        return $password;
    }

    /**
     * 定长比较校验（sha256 后 hash_equals）。
     */
    public function verify(string $input): bool
    {
        $stored = $this->readStored();
        if ($stored === '') {
            return false;
        }

        return hash_equals(hash('sha256', $stored), hash('sha256', trim($input)));
    }

    /**
     * 当前密码指纹（前 32 位十六进制）：嵌入登录票据、逐请求比对，
     * 改密后旧票据立即失效。密码文件缺失时返回空串（票据一并失效）。
     */
    public function fingerprint(): string
    {
        $stored = $this->readStored();

        return $stored === '' ? '' : substr(hash('sha256', $stored), 0, 32);
    }

    /** 读取已存密码（文件缺失/为空返回空串，不在此处生成） */
    private function readStored(): string
    {
        $path = $this->passwordFilePath();
        if (! is_file($path)) {
            return '';
        }

        return trim((string) File::get($path));
    }

    /**
     * 原子写入：先写同目录临时文件再 rename 覆盖，
     * 读方要么看到旧密码、要么看到新密码，绝不会读到写了一半的内容。
     */
    private function write(string $password): void
    {
        $path = $this->passwordFilePath();
        File::ensureDirectoryExists(dirname($path));

        $tmp = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
        File::put($tmp, $password.PHP_EOL);
        @chmod($tmp, 0600);
        rename($tmp, $path);
        @chmod($path, 0600);
    }
}