<?php

namespace Tests\Unit;

use App\Services\PasswordLoginService;
use Tests\TestCase;

/**
 * PasswordLoginService 单元测试：
 * 密码持久化、原子写入、校验与指纹（改密失效机制的基础）。
 */
class PasswordLoginServiceTest extends TestCase
{
    private string $passwordFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->passwordFile = sys_get_temp_dir().'/password-login-unit-'.uniqid().'.txt';
        config(['password_login.password_file' => $this->passwordFile]);
    }

    protected function tearDown(): void
    {
        @unlink($this->passwordFile);
        parent::tearDown();
    }

    public function test_default_path_is_next_to_database(): void
    {
        config(['password_login.password_file' => '']);
        $svc = app(PasswordLoginService::class);
        $this->assertSame(
            dirname((string) config('database.connections.sqlite.database')).'/password-login.txt',
            $svc->passwordFilePath()
        );
    }

    public function test_set_password_rejects_too_short(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        app(PasswordLoginService::class)->setPassword('short');
    }

    public function test_set_password_rejects_newline(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        app(PasswordLoginService::class)->setPassword("pass\nword-1");
    }

    public function test_verify_accepts_trimmed_input(): void
    {
        $svc = app(PasswordLoginService::class);
        $svc->setPassword('my-strong-pass');
        $this->assertTrue($svc->verify('my-strong-pass'));
        $this->assertTrue($svc->verify('  my-strong-pass  '), '输入首尾空白应被容错');
        $this->assertFalse($svc->verify('my-strong-pass2'));
    }

    public function test_fingerprint_changes_after_password_change(): void
    {
        $svc = app(PasswordLoginService::class);
        $svc->setPassword('first-password');
        $before = $svc->fingerprint();
        $this->assertNotSame('', $before);

        $svc->setPassword('second-password');
        $this->assertNotSame($before, $svc->fingerprint(), '改密后指纹应变化（旧票据失效）');
    }

    public function test_fingerprint_empty_when_password_file_missing(): void
    {
        $this->assertSame('', app(PasswordLoginService::class)->fingerprint());
        $this->assertFalse(app(PasswordLoginService::class)->verify('anything'));
    }

    public function test_write_leaves_no_temp_files_behind(): void
    {
        $svc = app(PasswordLoginService::class);
        $svc->setPassword('atomic-write-pass');
        $svc->rotate();

        $dir = dirname($this->passwordFile);
        $leftovers = array_values(array_filter(scandir($dir) ?: [], fn ($f) => str_starts_with($f, basename($this->passwordFile)) && str_ends_with($f, '.tmp')));
        $this->assertSame([], $leftovers, '原子写入不应残留临时文件');
    }
}