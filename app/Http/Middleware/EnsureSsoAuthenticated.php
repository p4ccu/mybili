<?php

namespace App\Http\Middleware;

use App\Services\ApiKeyService;
use App\Services\PasswordLoginService;
use App\Services\SsoTicket;
use App\Services\SsoUrl;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 登录门禁（SSO 单点登录 + 密码登录，两者共用一套票据）。
 *
 * 行为矩阵：
 *  - SSO_ENABLED 与 PASSWORD_LOGIN_ENABLED 都未开启：直接放行
 *    （向后兼容，零行为变化，兼容旧版本向上自动升级）；
 *  - /auth/* 路径：放行（SSO 流程端点 + 本地应急登录 + 密码登录）；
 *  - 携带有效 sso_ticket cookie：放行（web 与 api 组通用，票据不依赖 session）；
 *    其中密码登录票据（sub=password）额外比对密码指纹，改密后旧票据立即失效；
 *  - 未登录访问页面：302 → SSO 开启时跳 /auth/sso/redirect，否则跳 /auth/login；
 *  - 未登录访问 API：401 JSON 附 sso_redirect/login_redirect，由前端跳转登录。
 */
class EnsureSsoAuthenticated
{
    public function handle(Request $request, Closure $next): Response
    {
        $ssoEnabled = (bool) config('sso.enabled');
        $passwordLoginEnabled = (bool) config('password_login.enabled');
        if (! $ssoEnabled && ! $passwordLoginEnabled) {
            return $next($request);
        }

        $path = $request->path();
        // auth/* 全放行：SSO 流程端点 + 本地应急登录 + 密码登录
        if (str_starts_with($path, 'auth/')) {
            return $next($request);
        }
        // 短链兼容：仅"根路径 + ?local=true"放行到隐藏登录页渲染（不构成其它路径的绕过）
        if (($path === '/' || $path === '') && $request->query('local') === 'true') {
            return $next($request);
        }

        // Cookie 自动化接口（/api/cookie/*）：凭 API Key 放行。
        // 浏览器扩展等自动化调用方无法走交互式登录，携带 X-API-Key（或
        // Authorization: Bearer / ?apikey=）即可访问；已登录会话同样可用。
        // 最小权限：仅此路径组接受 API Key，其余 API 仍须会话票据
        if (str_starts_with($path, 'api/cookie')) {
            $apiKeys = app(ApiKeyService::class);
            $key = $apiKeys->extractFromRequest($request);
            if ($key !== null && $apiKeys->verify($key)) {
                return $next($request);
            }
        }

        $user = SsoTicket::verify($request->cookie(SsoTicket::COOKIE));
        // 密码登录票据绑定密码指纹：改密/轮换后旧票据立即失效（无需等 TTL）。
        // 指纹比对为一次小文件读取 + 内存 SHA-256（仅密码票据且功能开启时发生），
        // 远小于请求生命周期本身的开销，对大库/高并发场景无磁盘压力
        if ($user && $passwordLoginEnabled && ($user['sub'] ?? '') === 'password') {
            $fingerprint = app(PasswordLoginService::class)->fingerprint();
            if ($fingerprint === '' || ! hash_equals($fingerprint, (string) ($user['pwd'] ?? ''))) {
                $user = null;
            }
        }
        if ($user) {
            return $next($request);
        }

        // 子路径感知：登录入口与回跳目标都必须带 base 前缀（如 /mybili），
        // 否则 nginx 剥前缀部署下 Location 丢失前缀 → 404
        $redirect = $ssoEnabled ? SsoUrl::to('/auth/sso/redirect') : SsoUrl::to('/auth/login');
        if ($request->expectsJson() || str_starts_with($path, 'api/')) {
            return response()->json([
                'message' => 'Unauthenticated.',
                'sso_redirect' => $redirect,
                'login_redirect' => $redirect,
            ], 401);
        }

        // 手工记录 intended（redirect()->guest 存的是剥前缀后的 fullUrl，子路径部署会丢前缀）
        $request->session()->put(
            'url.intended',
            $request->getSchemeAndHttpHost().SsoUrl::to('/'.ltrim($request->getRequestUri(), '/'))
        );

        return redirect($redirect);
    }
}
