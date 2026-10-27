<?php

namespace App\Http\Controllers;

use App\Services\PasswordLoginService;
use App\Services\SsoTicket;
use App\Services\SsoUrl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * 密码登录控制器（非 SSO 的简单访问密码门禁）。
 *
 * 流程：未登录访问任意页面 → 302 /auth/login → 输入密码
 *      → 校验通过签发与 SSO 同款 sso_ticket 票据（HMAC 签名 cookie）
 *      → 回到 originally intended 页面。门禁/业务对凭证来源零感知。
 *
 * 安全要点（公网环境）：
 *  - 防爆破：同 IP 每分钟 5 次，失败计数、成功即清；
 *  - 校验定长比较（PasswordLoginService::verify）；
 *  - 票据携带密码指纹（pwd 声明）：改密/轮换后旧票据立即失效；
 *  - cookie：httpOnly + SameSite=Lax（跨站请求不携带，防 CSRF 盗用），
 *    secure 标志按请求通道判定（https 置位、纯 http 内网直连也能用）；
 *  - 功能关闭（默认）时全部 404，不暴露任何入口。
 */
class PasswordLoginController extends Controller
{
    public function __construct(private PasswordLoginService $passwords) {}

    /**
     * 登录页。
     */
    public function show(Request $request)
    {
        abort_unless(config('password_login.enabled'), 404);

        // 首次进入即确保存在密码（幂等，只生成一次），保证开启即用
        $this->passwords->ensurePassword();

        return view('auth.password-login', [
            'error' => $request->query('error') !== null,
            'action' => SsoUrl::to('/auth/login'),
        ]);
    }

    /**
     * 校验密码并签发票据。
     */
    public function login(Request $request)
    {
        abort_unless(config('password_login.enabled'), 404);

        // 防爆破：同 IP 每分钟 5 次（公网环境）
        $key = 'password-login:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return redirect(SsoUrl::to('/auth/login?error=1'))
                ->withHeaders(['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 60);

        $password = (string) $request->input('password', '');
        if ($password === '' || ! $this->passwords->verify($password)) {
            return redirect(SsoUrl::to('/auth/login?error=1'));
        }

        RateLimiter::clear($key);

        // 与 SSO 同款票据 + 密码指纹（改密后旧票据立即失效）
        $ticket = SsoTicket::make([
            'sub' => 'password',
            'name' => 'local',
            'email' => '',
            'pwd' => $this->passwords->fingerprint(),
        ], (int) config('password_login.ttl_hours', 24));

        return redirect()->intended(SsoUrl::to('/'))
            ->cookie(
                SsoTicket::COOKIE,
                $ticket,
                (int) config('password_login.ttl_hours', 24) * 60,
                '/',                              // path
                null,                             // domain（当前域）
                $this->secure($request),          // secure（https 置位）
                false,                            // httpOnly（仅服务端校验）
                false,                            // raw
                'Lax'                             // sameSite
            );
    }

    /**
     * 登出：清除票据 cookie 并回到登录页。
     */
    public function logout(Request $request)
    {
        abort_unless(config('password_login.enabled'), 404);

        return redirect(SsoUrl::to('/auth/login'))
            ->cookie(SsoTicket::COOKIE, '', -1, '/', null, $this->secure($request), false, false, 'Lax');
    }

    /**
     * cookie secure 标志：https（含 TLS 反代的 X-Forwarded-Proto）置位；
     * 纯 http 内网直连不置位，保证 NAS 内网 http://ip:5151 也能正常登录。
     */
    private function secure(Request $request): bool
    {
        return $request->isSecure()
            || strtolower((string) $request->header('X-Forwarded-Proto')) === 'https';
    }
}