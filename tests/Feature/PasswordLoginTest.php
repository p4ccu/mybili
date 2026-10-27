<?php

namespace Tests\Feature;

use App\Services\PasswordLoginService;
use App\Services\SsoTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * 密码登录（非 SSO）功能测试。
 *
 * 覆盖：默认关闭零影响（兼容旧版升级）、开启后页面 302 / API 401、
 * 登录页渲染与密码持久化、错误密码拒绝、正确密码签发票据过门禁、
 * 防爆破限流、设置页改密（校验/限流/失败场景）、改密后旧票据立即失效、
 * 登出、SSO 并存兼容、子路径部署前缀。
 */
class PasswordLoginTest extends TestCase
{
    use RefreshDatabase;

    private string $passwordFile;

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

        $this->passwordFile = sys_get_temp_dir().'/password-login-'.uniqid().'.txt';
        config([
            'password_login.enabled' => true,
            'password_login.password_file' => $this->passwordFile,
            'password_login.base_path' => '',
            'sso.enabled' => false,
        ]);
    }

    protected function tearDown(): void
    {
        @unlink($this->passwordFile);
        parent::tearDown();
    }

    /** 便捷登录：返回签发的票据值 */
    private function loginAndGetTicket(): string
    {
        $password = app(PasswordLoginService::class)->ensurePassword();
        $resp = $this->post('/auth/login', ['password' => $password]);
        $resp->assertStatus(302);
        $cookie = collect($resp->headers->getCookies())
            ->first(fn ($c) => $c->getName() === SsoTicket::COOKIE);
        $this->assertNotNull($cookie, '登录应签发票据 cookie');

        return (string) $cookie->getValue();
    }

    // ===== 兼容性：默认关闭零行为变化 =====

    public function test_disabled_by_default_has_zero_impact(): void
    {
        config(['password_login.enabled' => false]);

        // 未开启时与旧版完全一致（兼容旧版本向上自动升级）
        $this->get('/')->assertStatus(200);
        $this->get('/auth/login')->assertStatus(404);
        $this->post('/auth/login', ['password' => 'x'])->assertStatus(404);
        $this->get('/auth/logout')->assertStatus(404);

        // 设置页"修改密码"入口不出现：状态恒 false、修改接口 404
        $this->getJson('/api/settings/security/status')
            ->assertStatus(200)
            ->assertJsonPath('password_login_enabled', false)
            ->assertJsonPath('sso_enabled', false);
        $this->postJson('/api/settings/password-login', [
            'current_password' => 'a',
            'new_password' => 'abcdefgh',
            'new_password_confirmation' => 'abcdefgh',
        ])->assertStatus(404);
    }

    // ===== 开启后门禁行为 =====

    public function test_guest_pages_redirect_to_login(): void
    {
        $this->get('/')->assertRedirect('/auth/login');
        $this->get('/fav/123')->assertRedirect('/auth/login');
        $this->get('/settings')->assertRedirect('/auth/login');
    }

    public function test_guest_api_returns_401_with_login_redirect(): void
    {
        $this->getJson('/api/videos')
            ->assertStatus(401)
            ->assertJsonPath('login_redirect', '/auth/login')
            ->assertJsonPath('sso_redirect', '/auth/login');
    }

    public function test_auth_paths_bypass_gate(): void
    {
        $this->get('/auth/login')->assertStatus(200);
    }

    public function test_status_endpoint_reports_enabled(): void
    {
        // 门禁保护：未登录 401（设置页本身在门禁后）
        $this->getJson('/api/settings/security/status')->assertStatus(401);

        $ticket = $this->loginAndGetTicket();
        $this->withCredentials()->withUnencryptedCookie(SsoTicket::COOKIE, $ticket)
            ->getJson('/api/settings/security/status')
            ->assertStatus(200)
            ->assertJsonPath('password_login_enabled', true)
            ->assertJsonPath('sso_enabled', false);
    }

    // ===== 登录页与密码持久化 =====

    public function test_login_page_renders_modern_form(): void
    {
        $resp = $this->get('/auth/login');
        $resp->assertStatus(200)
            ->assertSee('action="/auth/login"', false)
            ->assertSee('id="password"', false)
            // 现代化样式要点：渐变背景卡片、密码可见切换、防重复提交
            ->assertSee('backdrop-filter', false)
            ->assertSee('id="toggle"', false)
            ->assertSee('id="submitBtn"', false);

        // 错误态：错误提示 + 入场抖动容器
        $this->get('/auth/login?error=1')
            ->assertStatus(200)
            ->assertSee('密码不正确', false)
            ->assertSee('id="errorBox"', false);
    }

    public function test_password_file_created_in_persistent_dir_with_0600(): void
    {
        $this->assertFileDoesNotExist($this->passwordFile);
        $this->get('/auth/login')->assertStatus(200);
        $this->assertFileExists($this->passwordFile, '首次进入应生成持久化密码');
        $this->assertNotSame('', trim((string) file_get_contents($this->passwordFile)));
        $this->assertSame(0600, fileperms($this->passwordFile) & 0777, '密码文件应为 0600');
    }

    public function test_password_is_stable_across_visits(): void
    {
        $svc = app(PasswordLoginService::class);
        $first = $svc->ensurePassword();
        $second = $svc->ensurePassword();
        $this->assertSame($first, $second, '密码应稳定复用，不得每次生成');
    }

    // ===== 登录校验 =====

    public function test_wrong_password_is_rejected_without_ticket(): void
    {
        app(PasswordLoginService::class)->ensurePassword();

        $this->post('/auth/login', ['password' => 'wrong-password'])
            ->assertRedirect('/auth/login?error=1');
    }

    public function test_empty_password_is_rejected(): void
    {
        app(PasswordLoginService::class)->ensurePassword();

        $this->post('/auth/login', ['password' => ''])
            ->assertRedirect('/auth/login?error=1');
    }

    public function test_correct_password_issues_ticket_and_passes_gate(): void
    {
        $ticket = $this->loginAndGetTicket();
        $user = SsoTicket::verify($ticket);
        $this->assertSame('password', $user['sub'] ?? null, '密码登录票据 sub=password');
        $this->assertNotEmpty($user['pwd'] ?? '', '票据应携带密码指纹（改密失效用）');

        // 票据过门禁：页面与 API 都不再跳登录
        $this->withUnencryptedCookie(SsoTicket::COOKIE, $ticket)
            ->get('/')->assertStatus(200);
        // withCredentials：模拟浏览器同源 fetch 携带 cookie
        $this->withCredentials()->withUnencryptedCookie(SsoTicket::COOKIE, $ticket)
            ->getJson('/api/settings')->assertStatus(200);
    }

    public function test_tampered_ticket_is_rejected(): void
    {
        $ticket = $this->loginAndGetTicket();
        $tampered = substr($ticket, 0, -2).($ticket[-1] === 'a' ? 'b' : 'a');

        $this->withUnencryptedCookie(SsoTicket::COOKIE, $tampered)
            ->get('/')->assertRedirect('/auth/login');
    }

    public function test_expired_ticket_is_rejected(): void
    {
        app(PasswordLoginService::class)->ensurePassword();
        $fingerprint = app(PasswordLoginService::class)->fingerprint();

        // 手工构造已过期票据（格式同 SsoTicket::make）
        $payload = base64_encode((string) json_encode([
            'sub' => 'password', 'name' => 'local', 'email' => '',
            'exp' => time() - 10, 'pwd' => $fingerprint,
        ]));
        $ticket = $payload.'.'.hash_hmac('sha256', $payload, (string) config('app.key'));

        $this->withUnencryptedCookie(SsoTicket::COOKIE, $ticket)
            ->get('/')->assertRedirect('/auth/login');
    }

    public function test_brute_force_is_rate_limited(): void
    {
        app(PasswordLoginService::class)->ensurePassword();

        foreach (range(1, 5) as $i) {
            $this->post('/auth/login', ['password' => 'bad-'.$i])->assertRedirect('/auth/login?error=1');
        }
        $resp = $this->post('/auth/login', ['password' => 'bad-6']);
        $this->assertTrue($resp->headers->has('Retry-After'), '连续错误应触发限流');
    }

    // ===== 设置页修改密码 =====

    public function test_change_password_requires_authentication(): void
    {
        $this->postJson('/api/settings/password-login', [
            'current_password' => 'whatever',
            'new_password' => 'abcdefgh',
            'new_password_confirmation' => 'abcdefgh',
        ])->assertStatus(401);
    }

    public function test_change_password_with_wrong_current_is_rejected(): void
    {
        $ticket = $this->loginAndGetTicket();

        $this->withCredentials()->withUnencryptedCookie(SsoTicket::COOKIE, $ticket)
            ->postJson('/api/settings/password-login', [
                'current_password' => 'wrong-current',
                'new_password' => 'new-password-1',
                'new_password_confirmation' => 'new-password-1',
            ])->assertStatus(422);
    }

    public function test_change_password_validates_new_password(): void
    {
        $ticket = $this->loginAndGetTicket();
        $password = app(PasswordLoginService::class)->ensurePassword();

        // 新密码过短 → 422
        $this->withCredentials()->withUnencryptedCookie(SsoTicket::COOKIE, $ticket)
            ->postJson('/api/settings/password-login', [
                'current_password' => $password,
                'new_password' => 'short',
                'new_password_confirmation' => 'short',
            ])->assertStatus(422);

        // 两次输入不一致 → 422
        $this->withCredentials()->withUnencryptedCookie(SsoTicket::COOKIE, $ticket)
            ->postJson('/api/settings/password-login', [
                'current_password' => $password,
                'new_password' => 'new-password-1',
                'new_password_confirmation' => 'new-password-2',
            ])->assertStatus(422);
    }

    public function test_change_password_success_and_revokes_old_sessions(): void
    {
        $ticket = $this->loginAndGetTicket();
        $svc = app(PasswordLoginService::class);
        $old = $svc->ensurePassword();

        $this->withCredentials()->withUnencryptedCookie(SsoTicket::COOKIE, $ticket)
            ->postJson('/api/settings/password-login', [
                'current_password' => $old,
                'new_password' => 'brand-new-pass',
                'new_password_confirmation' => 'brand-new-pass',
            ])->assertStatus(200);

        // 密码文件已更新
        $this->assertTrue($svc->verify('brand-new-pass'), '新密码应生效');
        $this->assertFalse($svc->verify($old), '旧密码应失效');

        // 旧票据立即失效（无需等 TTL）
        $this->withUnencryptedCookie(SsoTicket::COOKIE, $ticket)
            ->get('/')->assertRedirect('/auth/login');

        // 新密码可正常登录
        $this->post('/auth/login', ['password' => 'brand-new-pass'])->assertStatus(302);
    }

    public function test_change_password_is_rate_limited(): void
    {
        $ticket = $this->loginAndGetTicket();
        $password = app(PasswordLoginService::class)->ensurePassword();

        foreach (range(1, 5) as $i) {
            $this->withCredentials()->withUnencryptedCookie(SsoTicket::COOKIE, $ticket)
                ->postJson('/api/settings/password-login', [
                    'current_password' => 'wrong-'.$i,
                    'new_password' => 'abcdefgh',
                    'new_password_confirmation' => 'abcdefgh',
                ]);
        }

        $this->withCredentials()->withUnencryptedCookie(SsoTicket::COOKIE, $ticket)
            ->postJson('/api/settings/password-login', [
                'current_password' => $password,
                'new_password' => 'abcdefgh',
                'new_password_confirmation' => 'abcdefgh',
            ])->assertStatus(429);
    }

    // ===== 登出 =====

    public function test_logout_clears_ticket(): void
    {
        $ticket = $this->loginAndGetTicket();

        $resp = $this->withUnencryptedCookie(SsoTicket::COOKIE, $ticket)->get('/auth/logout');
        $resp->assertRedirect('/auth/login');
        $cookie = collect($resp->headers->getCookies())
            ->first(fn ($c) => $c->getName() === SsoTicket::COOKIE);
        $this->assertNotNull($cookie);
        $this->assertSame('', $cookie->getValue(), '登出应清空票据');
    }

    // ===== 与 SSO 并存（向后兼容） =====

    public function test_sso_takes_priority_when_both_enabled(): void
    {
        config([
            'sso.enabled' => true,
            'sso.client_id' => 'cid',
        ]);

        // 门禁跳转保持 SSO 行为不变（既有部署升级零影响）
        $this->get('/')->assertRedirect('/auth/sso/redirect');
        $this->getJson('/api/videos')
            ->assertStatus(401)
            ->assertJsonPath('sso_redirect', '/auth/sso/redirect');
    }

    public function test_sso_ticket_passes_gate_when_both_enabled(): void
    {
        config([
            'sso.enabled' => true,
            'sso.client_id' => 'cid',
        ]);

        // SSO 票据（sub 非 password）不做密码指纹校验，行为不变
        $ticket = SsoTicket::make(['sub' => 'user-1', 'name' => 'n', 'email' => 'e'], 24);
        $this->withUnencryptedCookie(SsoTicket::COOKIE, $ticket)
            ->get('/')->assertStatus(200);
    }

    // ===== 子路径部署（nginx 剥前缀） =====

    public function test_subpath_prefix_in_form_action_and_redirects(): void
    {
        config(['password_login.base_path' => '/mybili']);

        $this->get('/auth/login')
            ->assertStatus(200)
            ->assertSee('action="/mybili/auth/login"', false);

        $this->get('/fav/123')->assertRedirect('/mybili/auth/login');

        $this->post('/auth/login', ['password' => 'wrong'])
            ->assertRedirect('/mybili/auth/login?error=1');
    }

    public function test_subpath_intended_redirect_keeps_prefix(): void
    {
        config(['password_login.base_path' => '/mybili']);

        $this->get('/fav/123')->assertRedirect('/mybili/auth/login');

        $password = app(PasswordLoginService::class)->ensurePassword();
        $resp = $this->post('/auth/login', ['password' => $password]);
        $this->assertSame(
            'http://localhost/mybili/fav/123',
            (string) $resp->headers->get('Location'),
            '登录成功应回到带前缀的原目标页'
        );
    }

    public function test_login_page_hidden_when_disabled_even_with_stale_base_path(): void
    {
        // 门禁关闭 + compose 残留前缀：子路径语义整体失效（白屏回归红线）
        config(['password_login.enabled' => false, 'password_login.base_path' => '/mybili']);

        $this->get('/')->assertStatus(200);
        $this->get('/auth/login')->assertStatus(404);
    }

    // ===== 命令行 =====

    public function test_cli_set_and_rotate(): void
    {
        $svc = app(PasswordLoginService::class);
        $this->artisan('app:password-login', ['--set' => 'cli-set-pass'])->assertExitCode(0);
        $this->assertTrue($svc->verify('cli-set-pass'));

        // 过短密码拒绝
        $this->artisan('app:password-login', ['--set' => 'short'])->assertExitCode(1);

        // 轮换后旧密码失效
        $this->artisan('app:password-login', ['--rotate' => true])->assertExitCode(0);
        $this->assertFalse($svc->verify('cli-set-pass'));
    }
}