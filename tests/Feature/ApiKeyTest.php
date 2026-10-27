<?php

namespace Tests\Feature;

use App\Services\ApiKeyService;
use App\Services\PasswordLoginService;
use App\Services\SsoTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * 接口 API Key 测试（Cookie 自动化接口凭证）。
 *
 * 覆盖：门禁关闭零影响、密码登录/SSO 开启后 Cookie 接口必须携带 API Key、
 * 三种携带方式（X-API-Key / Bearer / ?apikey=）、会话票据可替代、
 * 最小权限（其它 API 不接受 Key）、持久化与轮换失效、设置接口与 CLI。
 */
class ApiKeyTest extends TestCase
{
    use RefreshDatabase;

    private string $keyFile;

    protected function setUp(): void
    {
        parent::setUp();

        // web 组中间件的 Redis 依赖假客户端（同 SsoAuthTest）
        $fake = new class
        {
            public function __call($name, $args)
            {
                return null;
            }
        };
        Redis::shouldReceive('connection')->andReturn(new class($fake)
        {
            public function __construct(private object $fake) {}

            public function client()
            {
                return $this->fake;
            }
        });

        $this->keyFile = sys_get_temp_dir().'/api-key-'.uniqid().'.txt';
        config([
            'apikey.file' => $this->keyFile,
            'password_login.enabled' => true,
            'password_login.password_file' => sys_get_temp_dir().'/password-login-'.uniqid().'.txt',
            'sso.enabled' => false,
        ]);
    }

    protected function tearDown(): void
    {
        @unlink($this->keyFile);
        @unlink((string) config('password_login.password_file'));
        parent::tearDown();
    }

    // ===== 兼容性：门禁关闭零行为变化 =====

    public function test_disabled_by_default_cookie_api_needs_no_key(): void
    {
        config(['password_login.enabled' => false]);

        // 无 key 直达控制器（400 = 业务拒绝缺文件，而非 401 门禁），与旧版一致
        $this->post('/api/cookie/upload', [])->assertStatus(400);
        $this->getJson('/api/cookie/exist')->assertStatus(200);

        // 管理接口不暴露
        $this->getJson('/api/settings/api-key')->assertStatus(404);
        $this->postJson('/api/settings/api-key/rotate')->assertStatus(404);
    }

    // ===== 门禁开启后 Cookie 接口必须携带 API Key =====

    public function test_cookie_api_requires_api_key_when_password_login_enabled(): void
    {
        // 无 key / 错 key → 401
        $this->postJson('/api/cookie/upload', [])->assertStatus(401);
        $this->withHeaders(['X-API-Key' => 'wrong-key-00000000'])
            ->postJson('/api/cookie/upload', [])->assertStatus(401);

        // 正确 key → 通过门禁到达控制器（400 为业务拒绝缺文件）
        $key = app(ApiKeyService::class)->ensureKey();
        $this->withHeaders(['X-API-Key' => $key])
            ->postJson('/api/cookie/upload', [])->assertStatus(400);
        $this->withHeaders(['X-API-Key' => $key])
            ->getJson('/api/cookie/exist')->assertStatus(200);
    }

    public function test_cookie_api_requires_api_key_when_sso_enabled(): void
    {
        config(['password_login.enabled' => false, 'sso.enabled' => true, 'sso.client_id' => 'cid']);

        $this->postJson('/api/cookie/upload', [])->assertStatus(401);

        $key = app(ApiKeyService::class)->ensureKey();
        $this->withHeaders(['X-API-Key' => $key])
            ->postJson('/api/cookie/upload', [])->assertStatus(400);
    }

    public function test_key_accepts_bearer_and_query_param(): void
    {
        $key = app(ApiKeyService::class)->ensureKey();

        // Authorization: Bearer
        $this->withHeaders(['Authorization' => 'Bearer '.$key])
            ->getJson('/api/cookie/exist')->assertStatus(200);

        // ?apikey= 参数（兼容无法自定义请求头的工具）
        $this->getJson('/api/cookie/exist?apikey='.$key)->assertStatus(200);

        // 空 key 恒拒绝（flushHeaders 清掉此前累积的凭证，确保单测隔离）
        $this->flushHeaders()->withHeaders(['X-API-Key' => ' '])
            ->getJson('/api/cookie/exist')->assertStatus(401);
    }

    public function test_session_ticket_still_works_for_cookie_api(): void
    {
        // 已登录浏览器会话不受影响（Cookie 页/设置页正常上传）
        $password = app(PasswordLoginService::class)->ensurePassword();
        $resp = $this->post('/auth/login', ['password' => $password]);
        $cookie = collect($resp->headers->getCookies())
            ->first(fn ($c) => $c->getName() === SsoTicket::COOKIE);
        $this->assertNotNull($cookie);

        $this->withCredentials()->withUnencryptedCookie(SsoTicket::COOKIE, $cookie->getValue())
            ->getJson('/api/cookie/exist')->assertStatus(200);
    }

    public function test_api_key_only_grants_cookie_endpoints(): void
    {
        // 最小权限：API Key 不能当会话票据用（其它 API 仍须登录）
        $key = app(ApiKeyService::class)->ensureKey();

        $this->withHeaders(['X-API-Key' => $key])->getJson('/api/settings')->assertStatus(401);
        $this->withHeaders(['X-API-Key' => $key])->getJson('/api/videos')->assertStatus(401);
        // 不能借此删除视频等
        $this->withHeaders(['X-API-Key' => $key])->deleteJson('/api/videos/1')->assertStatus(401);
    }

    // ===== 密钥持久化与轮换 =====

    public function test_key_file_created_with_0600_and_stable(): void
    {
        $this->assertFileDoesNotExist($this->keyFile);
        $svc = app(ApiKeyService::class);
        $first = $svc->ensureKey();
        $this->assertFileExists($this->keyFile);
        $this->assertSame(0600, fileperms($this->keyFile) & 0777, '密钥文件应为 0600');
        $this->assertSame($first, $svc->ensureKey(), '密钥应稳定复用，不得每次生成');
    }

    public function test_rotate_revokes_old_key(): void
    {
        $svc = app(ApiKeyService::class);
        $old = $svc->ensureKey();

        $this->withHeaders(['X-API-Key' => $old])->getJson('/api/cookie/exist')->assertStatus(200);

        $svc->rotate();

        $this->withHeaders(['X-API-Key' => $old])->getJson('/api/cookie/exist')->assertStatus(401);
        $this->withHeaders(['X-API-Key' => $svc->ensureKey()])
            ->getJson('/api/cookie/exist')->assertStatus(200);
    }

    // ===== 设置页管理 =====

    public function test_settings_api_key_requires_authentication(): void
    {
        $this->getJson('/api/settings/api-key')->assertStatus(401);
        $this->postJson('/api/settings/api-key/rotate')->assertStatus(401);
    }

    public function test_settings_shows_and_rotates_key(): void
    {
        // 登录后可查看（首次自动生成）
        $password = app(PasswordLoginService::class)->ensurePassword();
        $resp = $this->post('/auth/login', ['password' => $password]);
        $ticket = collect($resp->headers->getCookies())
            ->first(fn ($c) => $c->getName() === SsoTicket::COOKIE)->getValue();

        $shown = $this->withCredentials()->withUnencryptedCookie(SsoTicket::COOKIE, $ticket)
            ->getJson('/api/settings/api-key')
            ->assertStatus(200)
            ->assertJsonStructure(['api_key', 'file'])
            ->json('api_key');
        $this->assertNotSame('', $shown);

        // 轮换返回新密钥，旧密钥立即失效
        $rotated = $this->withCredentials()->withUnencryptedCookie(SsoTicket::COOKIE, $ticket)
            ->postJson('/api/settings/api-key/rotate', [])
            ->assertStatus(200)
            ->json('api_key');
        $this->assertNotSame($shown, $rotated);
        $this->assertFalse(app(ApiKeyService::class)->verify($shown));
        $this->assertTrue(app(ApiKeyService::class)->verify($rotated));
    }

    // ===== 命令行 =====

    public function test_cli_set_and_rotate(): void
    {
        $svc = app(ApiKeyService::class);

        $this->artisan('app:api-key', ['--set' => 'cli-set-api-key-0001'])->assertExitCode(0);
        $this->assertTrue($svc->verify('cli-set-api-key-0001'));

        // 过短密钥拒绝
        $this->artisan('app:api-key', ['--set' => 'short'])->assertExitCode(1);

        // 轮换后旧密钥失效
        $this->artisan('app:api-key', ['--rotate' => true])->assertExitCode(0);
        $this->assertFalse($svc->verify('cli-set-api-key-0001'));
    }
}