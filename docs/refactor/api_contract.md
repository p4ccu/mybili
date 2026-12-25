# mybili API 契约与双库映射（Go 重构基线）

> 本文基于当前工作区源码只读审计生成（2026-12-25）。所有结论均标注源文件路径/行号；未改动任何 PHP/JS 代码。
> 阅读约束：`routes/api.php` 自动带 `/api` 前缀（`bootstrap/app.php:10-32` + `php artisan route:list` 实测）；`docs/refactor/schema_database.sql` 为主库 26 张业务表的 DDL 快照，`docs/refactor/schema_comments.sql` 为评论库 3 张表 DDL 快照，`docs/refactor/comments-db-split.json` 为拆分标记样例。

## 0. 先看结论：Go 重构最容易踩的 10 个点

1. **没有统一 JSON 包装**：存在「裸对象/数组」「`{code,message,...}`」「`{success:bool}`」「`{message:...}`」四套风格，且失败时 HTTP 状态常常仍是 200（见 §1.4）。
2. **`settings.value` 是 JSON 文本**：`Setting` 使用 `value => json` cast（`app/Models/Setting.php:12-14`），PHP 侧写入标量 `'on'` 时 DB 实际存 `"on"`（带双引号）。Go 若直接写裸 `on`，Laravel 侧 `json_decode` 会得到 `null`（见 §3）。
3. **评论三表路由由标记文件存在性决定**：`comments-db-split.json` 存在即读写走 `sqlite_comments`，否则走默认主库（`app/Helper/Helper.php:164-211`）；评论三表在主库仍有同名旧表（只读兼容/可回滚）。
4. **认证不是用户表登录**：API 门禁使用 `sso_ticket` HMAC cookie（SSO / 密码登录 / 隐藏本地登录共用），不是 Laravel Auth session（`app/Http/Middleware/EnsureSsoAuthenticated.php`）。
5. **API 组没有 CSRF**：`routes/api.php` 路由处于 Laravel `api` 组，不挂 `ValidateCsrfToken`；`routes/web.php` 的表单登录页使用 `@csrf`（`resources/views/auth/*.blade.php`）。
6. **`/storage/*` 由 Caddy 直接托管**：`deploy/Caddyfile:15-18/39-42` 的 `file_server` 直接服务 `public/storage`，不经过 Laravel/PHP；视频 Range 由该静态文件服务承担，应用代码无 Range 处理逻辑（全局搜索无 `Content-Range`/`Accept-Ranges` 处理器）。
7. **`GET /api/system/media-usage` 当前是坏路由**：`SystemController@getMediaUsage` 调用了 `SystemService::getMediaUsage()`，但 `app/Services/SystemService.php` 全文 107 行没有该方法（全局搜索 `function getMediaUsage` 仅控制器 1 处），运行时会抛 `Error: Call to undefined method`（未定义方法，500）；前端 `resources/js/api/system.ts:27-29` 导出但页面未调用。**Go 重构决策（已确认）：前端未调用，移除该路由，不实现。**
8. **`settings` GET 不暴露 Cookie/安装时间**：`GET /api/settings` 只返回预设白名单中的键；`cookies_content` 只能通过 Cookie 上传接口写入，`installed_datetime` 由迁移命令写入（`app/Http/Controllers/SettingsController.php:17-99`）。
9. **排除规则存在代码与校验不一致**：`duration_video_exclude`/`duration_video_part_exclude` 校验允许 `120min`，但 `DownloadFilterService` 只处理 `off/30min/60min/custom`（`SettingsController.php:160-166` vs `app/Services/DownloadFilterService.php:104-146`）；`size_exclude.custom_size` 消费端按 **GB** 乘数计算（`DownloadFilterService.php:57-59`），前端提示文案偏 MB（`resources/js/pages/SettingsView.vue:243`）。**Go 重构决策（已确认）：修复为 `120min` = `7200s` 分支；`custom_size` 按 MB 解释并接入过滤链；`name_exclude` 提前到下载入队前检查（同时保留执行期检查）。**
10. **模型与 schema 存在历史字段差异**：`Subscription` 模型 `$fillable` 含 `season_id`、`FavoriteService` 读取 `fid`/`mid`/`intro` 等 schema 中不存在的列，取值回落为 `null`/空串（`app/Models/Subscription.php:15`、`app/Services/VideoManager/FavoriteService.php:135-146`）。Go 侧以真实 SQLite schema 为唯一写入约束。

---

## 1. 全局请求与响应约定

### 1.1 URL 前缀、路由与中间件

- **API 前缀**：`bootstrap/app.php:10-13` 通过 Laravel `withRouting(api: routes/api.php)` 注册；Laravel 自动给 API 路由加 `/api` 前缀与 `api` 中间件组。`php artisan route:list` 实测所有业务 API 路径均为 `api/...`。
- **Web/SPA/Auth 前缀**：`routes/web.php` 注册 `/auth/sso/*`、`/auth/login`、`/auth/logout`、`/auth/local`、`/` 与 `/{any}`；`routes/web.php:34-42` 的 `POST /{any}` 不是 API，而是 302 重定向到同路径 GET（`redirect('/'.$any)`）。
- **健康检查**：`bootstrap/app.php:12` 注册 `health: '/up'`（`GET|HEAD /up`，无业务 JSON）。
- **API 中间件链**（`bootstrap/app.php:17-20,31-32`）：
  1. `ForceJsonResponse`：强制把请求头 `Accept`、`Content-Type` 设为 `application/json`（`app/Http/Middleware/ForceJsonResponse.php:16-20`）。
  2. `ApplyBasePathMiddleware`：子路径部署时改写服务端生成的资源/存储 URL（见 §4）。
  3. Laravel `api` 组默认 `SubstituteBindings`；**未配置额外 `throttle`**（`bootstrap/app.php` 未调用 `throttleApi`；仅密码登录/改密控制器内部手写 `RateLimiter`）。
  4. `EnsureSsoAuthenticated`：登录门禁（见 §1.2）；未开启任何门禁时直接 `next`。
  - **没有** `ValidateCsrfToken`/`StartSession`/Cookie 加密在该组（前端同源 fetch/axios 不带 CSRF token）。
- **Web 中间件链**（`bootstrap/app.php:21-25,31`）：
  - `ApplyBasePathMiddleware`、`CheckDatabaseIsOkMiddleware`、`CheckCanUpgradedFromRedisMiddleware`，末尾追加 `EnsureSsoAuthenticated`；Laravel 默认 web 组含 `StartSession`、`ValidateCsrfToken`、Cookie 加密等。
  - `CheckDatabaseIsOkMiddleware` 在数据库连接失败或存在待执行迁移时返回升级引导 Blade 视图（`app/Http/Middleware/CheckDatabaseIsOkMiddleware.php:20-36`）；`CheckCanUpgradedFromRedisMiddleware` 检测旧版 Redis 数据且 `installed_datetime` 为空时返回从 Redis 升级的 Blade 视图（`app/Http/Middleware/CheckCanUpgradedFromRedisMiddleware.php:21-27`）。这两个中间件不作用于 `api` 组。
  - `sso_ticket` Cookie 被加入 `EncryptCookies` 例外，保证 web/api 两组读到同一明文（`bootstrap/app.php:29-30`）。
- **子路径前缀（`base_path`）唯一闸门**：`app/Services/SsoUrl.php:21-37`：
  - `SSO_ENABLED=true` 时取 `config('sso.base_path')`；
  - 否则 `PASSWORD_LOGIN_ENABLED=true` 时取 `config('password_login.base_path')`；
  - 两者皆未开时强制返回空串（即使环境残留 `SSO_REDIRECT_URI` 推导出前缀也忽略，避免内网根路径直连白屏）。
  - `SSO_BASE_PATH` 未显式配置时，`config/sso.php:3-9` 从 `SSO_REDIRECT_URI` 路径剥掉 `/auth/sso/callback` 得到子路径（如 `/mybili`）。
  - `ApplyBasePathMiddleware` 在 base 非空时：若无显式 `ASSET_URL` 则设置 `app.asset_url` 并 `URL::useAssetOrigin($base)`；同时把 `filesystems.disks.local.url` 与 `filesystems.disks.public.url` 覆盖为 `"{base}/storage"`，并 `Storage::forgetDisk(['local','public'])`（`app/Http/Middleware/ApplyBasePathMiddleware.php:33-54`）。
  - 页面入口 `resources/views/welcome.blade.php:8-10` 注入 `window.__MYBILI_BASE__ = @json(SsoUrl::base(), ...)`；前端 `installBasePath()` 在挂载前安装 fetch/axios 前缀拦截（`resources/js/main.ts:3-6`、`resources/js/lib/url.ts:54-83`）。


### 1.2 鉴权：Authentik OIDC SSO、密码登录、隐藏本地登录、API Key

#### 1.2.1 门禁总规则 `EnsureSsoAuthenticated`

源：`app/Http/Middleware/EnsureSsoAuthenticated.php:27-89`。

| 条件 | 行为 |
| --- | --- |
| `SSO_ENABLED=false` 且 `PASSWORD_LOGIN_ENABLED=false`（默认） | 完全放行，向后兼容零影响 |
| 请求路径以 `auth/` 开头 | 放行（SSO/密码/本地登录端点） |
| 路径为 `/` 或空 且 `?local=true` | 放行（隐藏本地登录页渲染；其他路径同参数不绕过） |
| 路径以 `api/cookie` 开头且携带有效 API Key | 放行（仅此路径组接受 API Key） |
| Cookie `sso_ticket` 验签且未过期 | 放行；若票据 `sub === "password"` 且 `PASSWORD_LOGIN_ENABLED=true`，额外比对密码指纹 `pwd`（文件缺失/指纹为空即拒绝） |
| 未登录且 `expectsJson()` 或路径以 `api/` 开头 | HTTP **401** JSON：`{"message":"Unauthenticated.","sso_redirect":"<base>/auth/sso/redirect 或 <base>/auth/login","login_redirect":"<同 sso_redirect>"}`（两个字段取同一个 `$redirect`；SSO 开启时即使同时开启密码登录，`login_redirect` 也指向 SSO 跳转） |
| 未登录访问页面 | 302 到 `SsoUrl::to('/auth/sso/redirect')`（SSO 开）或 `SsoUrl::to('/auth/login')`（否则）；session 写 `url.intended` 为带 base 前缀的完整当前 URL |

- 票据 Cookie 名：`sso_ticket`（`app/Services/SsoTicket.php:14`）。
- 票据格式：`base64(json{sub,name,email,exp[,pwd]}) + "." + HMAC-SHA256(payload, config('app.key'))`（`app/Services/SsoTicket.php:23-58`）；`exp` 为 Unix 秒；`verify()` 同时校验签名与过期；`pwd` 仅密码登录票据携带。
- SSO 票据 Cookie 属性：`path='/'`、`domain=null`、`secure=true`、`httpOnly=false`、`raw=false`、`SameSite=Lax`、有效期 `SSO_TICKET_TTL_HOURS * 60` 分钟（`app/Http/Controllers/SsoController.php:132-143`）。

#### 1.2.2 Authentik OIDC SSO 配置与流程

**环境变量**（`config/sso.php:25-49`、`.env.example:84-97`）：

| 变量 | 默认 | 说明 |
| --- | --- | --- |
| `SSO_ENABLED` | `false` | 总开关 |
| `SSO_ISSUER` | `''` | OIDC issuer，配置代码会 rtrim 后补 `/` |
| `SSO_CLIENT_ID` | `''` | authentik Client ID；缺失时 `/auth/sso/redirect` 抛 500 |
| `SSO_CLIENT_SECRET` | `''` | token 交换用客户端密钥 |
| `SSO_REDIRECT_URI` | `''` | 完整回调地址；未配置时回退 `url('/auth/sso/callback')`（`SsoController.php:163-168`） |
| `SSO_BASE_PATH` | 从 `SSO_REDIRECT_URI` 推导 | 子路径前缀（如 `/mybili`），显式配置优先 |
| `SSO_POST_LOGOUT_REDIRECT_URI` | `''` | 登出后回跳（可选） |
| `SSO_SCOPE` | `openid profile email` | authorize scope |
| `SSO_TICKET_TTL_HOURS` | `24` | 票据有效期（小时），本地应急登录也复用 |

**端点解析**（`app/Http/Controllers/SsoController.php:33-71`）：
- 优先 GET `issuer . '.well-known/openid-configuration'`（5s 超时），成功且含 `authorization_endpoint` 时与回退值合并；结果缓存 `cache()->remember('sso.oidc.endpoints', 3600, ...)`（1 小时）。
- 发现失败/异常时回退：`issuer.'authorize/'`、`issuer.'token/'`、`issuer.'userinfo/'`、`issuer.'end_session/'`。Go 实现需保持「发现优先、失败回退派生」。

**流程端点**：

1. `GET /auth/sso/redirect`（`SsoController@redirect`，`SsoController.php:76-97`）：缺少 `SSO_CLIENT_ID` → `abort(500, 'SSO 未配置：缺少 SSO_CLIENT_ID')`；生成随机 32 位 `state`、`nonce` 写入 session（`sso_state`、`sso_nonce`）；302 到 `authorization_endpoint?client_id=&redirect_uri=&response_type=code&scope=&state=&nonce=`。
2. `GET /auth/sso/callback`（`SsoController@callback`，`SsoController.php:102-144`）：校验 query `code`、`state` 非空且 `state === session('sso_state')`，否则 `abort(400, 'SSO 回调校验失败（state/code 无效）')`；POST token 端点（`asForm()`，`grant_type=authorization_code&code=&redirect_uri=&client_id=&client_secret=`），失败或无 `access_token` → `abort(502, 'SSO 换取 token 失败：<响应体>')`；GET userinfo（`Authorization: Bearer <access_token>`），失败或无 `sub` → `abort(502, 'SSO 获取用户信息失败')`；清除 `sso_state`/`sso_nonce`；签发 `sso_ticket` 后 302 到 `redirect()->intended(SsoUrl::to('/'))`。
3. `GET /auth/sso/logout`（`SsoController@logout`，`SsoController.php:149-160`）：拼 `end_session_endpoint?client_id=&post_logout_redirect_uri=`（post logout 为空则过滤掉）；302 到 authentik end_session；以 `expires=-1` 清除 `sso_ticket` Cookie（`secure=true`、`httpOnly=false`、`SameSite=Lax`）；不触碰 session 数据。


#### 1.2.3 密码登录（非 SSO 的访问密码门禁）

源：`app/Http/Controllers/PasswordLoginController.php:33-109`、`app/Services/PasswordLoginService.php`、`config/password_login.php`。

| 变量 | 默认 | 说明 |
| --- | --- | --- |
| `PASSWORD_LOGIN_ENABLED` | `false` | `filter_var(..., FILTER_VALIDATE_BOOLEAN)`，兼容 true/1/yes |
| `PASSWORD_LOGIN_FILE` | 主库同目录 `password-login.txt` | 密码文件（0600，不入库） |
| `PASSWORD_LOGIN_TTL_HOURS` | `24`（最小 1） | 票据有效小时 |
| `PASSWORD_LOGIN_BASE_PATH` | `''` | 子路径前缀（仅 SSO 未开启时由 `SsoUrl::base()` 采用） |

- `GET /auth/login`：`PASSWORD_LOGIN_ENABLED` 未开启直接 `abort(404)`；首次访问 `ensurePassword()` 生成并持久化 32 字节 base64url 密码（`PasswordLoginService.php:39-47,70-76`）；渲染 `auth.password-login` Blade 视图，`error` 由 query `error` 是否存在决定，表单 `action = SsoUrl::to('/auth/login')`。
- `POST /auth/login`：限流键 `password-login:{ip}`，每分钟 5 次（`RateLimiter::tooManyAttempts($key,5)`）；超限 302 到 `SsoUrl::to('/auth/login?error=1')` 并带 `Retry-After` 响应头（秒）；每次尝试 `RateLimiter::hit($key, 60)`。密码为空或不匹配 → 302 `/auth/login?error=1`；成功清除限流计数，签发 `sub=password, name=local, email='', pwd=fingerprint()` 的 `sso_ticket`（`pwd = substr(sha256(password),0,32)`），302 到 `redirect()->intended(SsoUrl::to('/'))`。Cookie 有效期 `ttl_hours*60` 分钟；`secure` 依据 `$request->isSecure()` 或 `X-Forwarded-Proto: https`（纯 http 内网也可登录）；`httpOnly=false`、`SameSite=Lax`。
- `GET /auth/logout`：未开启 404；否则 302 到 `SsoUrl::to('/auth/login')` 并清除 `sso_ticket` Cookie。设置页退出按钮于是直接跳转 `withBase('/auth/logout')`（`resources/js/pages/SettingsView.vue:1039-1041`）。
- 修改密码接口 `POST /api/settings/password-login` 见 §5.4；改密后旧票据因 `pwd` 指纹不匹配立即失效（`EnsureSsoAuthenticated.php:61-66`）。
- 与 SSO 并存：未登录重定向优先 SSO（`EnsureSsoAuthenticated.php:73`），但 `/auth/login` 仍在 `auth/` 白名单可访问。

#### 1.2.4 隐藏的 SSO 降级本地登录（应急通道）

源：`app/Http/Controllers/LocalLoginController.php:25-69`、`app/Services/LocalLoginService.php`、`tests/Feature/SsoLocalLoginTest.php`。

- `GET /auth/local`：**没有** `?local=true` → 404；带 `?local=true` → 渲染 `auth.local-login`（`action = SsoUrl::to('/auth/local')`），首次进入生成持久化密码文件；`GET /?local=true` 也渲染同一登录页（`routes/web.php:25-30`）。
- `POST /auth/local`：**没有功能开关检查**（`LocalLoginService` 与 SSO 开关解耦；测试要求 `sso.enabled=false` 时仍可用）；限流键 `sso-local:{ip}` 每分钟 5 次，超限 302 `/auth/local?local=true&error=1` + `Retry-After`；密码错误同样 302 error；成功签发 `sub=local,name=local,email=''` 的 `sso_ticket`，TTL `SSO_TICKET_TTL_HOURS`；Cookie `secure=true`（固定 true，`LocalLoginController.php:67-68`）。
- 密码文件路径：`config('sso.local_password_file')`（当前 `config/sso.php` **没有该键**，实际回落）→ `dirname(config('database.connections.sqlite.database')) . '/sso-local-password.txt'`（`LocalLoginService.php:19-28`），权限 0600。

#### 1.2.5 接口 API Key（仅 `api/cookie*`）

源：`app/Services/ApiKeyService.php`、`EnsureSsoAuthenticated.php:45-55`、`SettingsController.php:254-285`、`config/apikey.php`。

- 密钥文件：`API_KEY_FILE` 配置值；未配置则 `dirname(config('database.connections.sqlite.database')) . '/api-key.txt'`（`ApiKeyService.php:23-30`），权限 0600，原子写入（临时文件 + rename）。
- 自动生成：`rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=')`（43 字符）；自定义密钥最短 16 位（`MIN_LENGTH`），禁止换行。
- 校验：SHA-256 后 `hash_equals`；空串恒拒绝（`ApiKeyService.php:77-88`）。
- 提取顺序（`ApiKeyService.php:94-109`）：`X-API-Key` 头 → `Authorization: Bearer <key>` → 请求参数 `apikey`（query 或 form）。
- 权限范围：仅 `str_starts_with($request->path(), 'api/cookie')` 的三个 Cookie 接口；不能作为普通会话访问其他管理 API（`tests/Feature/ApiKeyTest.php:135-144`）。默认门禁关闭时 Cookie 接口完全开放。

### 1.3 CORS

- 仓库 `config/` 目录**没有 `cors.php`**，`bootstrap/app.php` 未添加任何 CORS 配置/中间件。
- Laravel 默认全局中间件包含 `HandleCors`（`vendor/laravel/framework/src/Illuminate/Foundation/Configuration/Middleware.php:453-459`），但它仅当 `config('cors.paths')` 命中请求路径时生效（`vendor/laravel/framework/src/Illuminate/Http/Middleware/HandleCors.php:51-60,84-94`）；仓库无 `cors` 配置，因此**实际不会输出任何 `Access-Control-*` 响应头**。
- 前端所有请求均为同源根相对路径（`/api/...`、`/auth/...`、`/storage/...`），子路径部署靠 `base_path` 前缀。Go 后端保持同源反向代理即可零 CORS；若拆到独立域/端口，需自行补 CORS（现有仓库无允许来源配置可沿用）。


### 1.4 成功/失败 JSON 包装与状态码（无统一信封）

**结论：本仓库没有统一的 `{code,data,message}` 信封；不同控制器混用以下 5 类结构，前端按具体端点读取。**

| 类型 | 形状 | 代表端点（源） |
| --- | --- | --- |
| A. 裸对象/数组/列表对象 | 直接返回 Eloquent 模型、数组或自定义对象 | `GET /api/fav` 数组（`FavController.php:20-28`，缺失返回 `[]`）；`GET /api/subscription` 数组（`SubscriptionController.php:19-43`）；`GET /api/videos` `{stat,list}`（`VideoController.php:51-54`）；`GET /api/videos/{id}` 视频对象或 404（`VideoController.php:94-105`）；`GET /api/progress` `{data,stat}` 或分块 `{data,stat,offset,limit,total,has_more}`（`VideoController.php:107-135`）；`GET /api/settings` 对象（`SettingsController.php:17-99`）；`GET /api/system/info`（`SystemController.php:16-19`）；`GET /api/download-queue` `{list,total,stat}`（`DownloadQueueController.php:53-57`） |
| B. `{code,message,...}` 业务结果 | `code=0` 成功；`code=1`/`404`/`500` 失败；**通常 HTTP 仍为 200** | `POST /api/fav/reorder` `{code:0,message:'success'}`；`DELETE /api/videos/{id}` `{code,message,deleted_ids?}`；`POST /api/videos/{id}/danmaku/refresh` `{code,message,parts_queued}`；`GET /api/danmaku` `{code,data}`；`GET /api/videos/{id}/tags` `{code,data}`；`POST /api/videos/{id}/update-danmaku`、`update-comments`、`update-stats` `{code,message}`；`POST /api/settings/test-mail` `{code,message}`（成功/失败均 HTTP 200，`SettingsController.php:122-134`） |
| C. `{success:boolean,...}` | 动作成功标志（失败常仍 200） | `POST /api/download-queue/{id}/cancel`、`retry`、`priority` `{success}`；`POST /api/system/logs/clear` `{success,message}`（404/500 时非 200，`SystemController.php:50-70`）；`GET /api/system/maintenance/metadata` `{success,data:{favs,subs,queues}}`；`POST /api/system/maintenance/run-command` `{success,message}`（未知命令 400 / 失败 500）；`POST /api/cookie/upload` `{success:true,valid:bool}` |
| D. `{message:...}` / 校验错误 | 简单消息或对象字段 | `POST /api/settings` `{message:'Settings saved successfully'}`；`POST /api/settings/test-telegram` `{message,result}`；`POST /api/subscription` `{message}`；`PUT /api/subscription/{id}` 返回订阅对象，删除返回 `{message}`；Laravel 校验失败 HTTP **422** `{message,errors:{field:[...]}}`；`POST /api/settings/password-login` 错误当前密码 422 `{message}`、限流 429 `{message}` + `Retry-After` |
| E. 特殊响应 | 空响应/协商缓存/HTML/重定向 | `GET /api/danmaku` ETag 命中返回 **304** 无 body（`VideoController.php:202-208`）；`GET /api/system/logs` 返回 `{data:"<文本>"}`（文件缺失也 200 + 提示串，`SystemController.php:24-45`）；登录门禁未登录 401 JSON（§1.2.1）；web 未登录 302；`abort(403)`（只读开关）、`abort(400)`（Cookie 上传缺文件/非 `text/plain`）、`abort(404)`（视频详情/功能未开启） |

**常见细节/状态语义：**
- `FavController@show` 找不到内容返回 **HTTP 200 的 `[]`**，不是 404（`FavController.php:41-56`）；`videos()` 当 `id=0` 返回 `[]`（`FavController.php:102-108`）。
- `DELETE /api/videos/{id}` 控制器默认 `permanent=true`、`requeue=false`（`VideoController.php:76-79`），即使 `deletedIds` 为空也返回 HTTP 200 + `code=1`。
- **只读开关**：`config('services.bilibili.setting_read_only')`（`BILIBILI_SETTING_READ_ONLY`，`config/services.php:51`）为真时以下入口 `abort(403)`：`CookieController@uploadCookieFile`、`VideoController@destroy`、`VideoController@refreshDanmaku`、`SubscriptionController@store/update/destroy`、`SettingsController@saveSettings`（`app/Http/Controllers/*`）。`updateDanmaku/updateComments/updateStats` 未检查该开关（`VideoController.php:320-379`）。
- **错误文案**：`update*` 找不到视频返回 HTTP 200 `{code:404,message:'Video not found'}`；任务投递异常捕获后返回 HTTP 200 `{code:500,message:'任务投递失败: ...'}`（`VideoController.php:317-379`）。
- **422 校验错误**：Laravel 标准 `ValidationException` JSON（`errors` 为字段→消息数组）；`resources/js/api/settings.ts:19-26` 明确读取 `data.errors`。
- **未配置异常**：`SubscriptionController@store` 对不合法 URL 直接抛异常（`SubscriptionService::addSubscription` 抛 `\Exception`），控制器未捕获，按 Laravel 默认 500 处理（`SubscriptionController.php:45-52`、`SubscriptionService.php:79-170`）。

### 1.5 分页结构（精确字段名）

- 使用 Laravel `LengthAwarePaginator` 的端点：`GET /api/videos/{id}/comments`、`GET /api/comments/{rootId}/replies`（`VideoController.php:225-243,265-270`，查询参数 `page`、`per_page`，**未做参数校验**；默认 `per_page` 分别为 20、10）。
- JSON 顶层字段（Laravel 11 `vendor/laravel/framework/src/Illuminate/Pagination/LengthAwarePaginator.php:204-225`）：
  `current_page`、`data`、`first_page_url`、`from`、`last_page`、`last_page_url`、`links`、`next_page_url`、`path`、`per_page`、`prev_page_url`、`to`、`total`。
- `links` 每项（`AbstractPaginator::linkCollection`，`vendor/.../AbstractPaginator.php` `LengthAwarePaginator.php:112-140`）：`{ "url": string|null, "label": "上一个/下一个/页码/..."（英文默认 Previous/Next，取决于 locale）, "active": bool }`。
- `data` 内元素：`comments` 页是 `Comment` 序列化对象（字段见 §2.5），额外含 `replies_count`（`withCount('replies')`）、`replies`（每条主评论最多 5 条高赞子评论，手动 `setRelation`，`VideoController.php:245-252`）、以及 with 加载的 `comment_user` 关系；`replies` 页是 `Comment` 对象数组，带 `comment_user`。
- 前端依赖：`VideoComments.vue:70-79` 用 `response.data.data`、`response.data.total`、`response.data.next_page_url` 做无限滚动（`next_page_url` 为绝对 URL，前端 `apiUrl()` 会去 origin 再补 base path，`resources/js/lib/url.ts:41-52`）；`VideoCommentItem.vue:329-342` 用 `response.data.data` 与 `response.data.total` 做子评论分页；总回复数优先 `replies_count`，其次 `rcount`、`replies.length`（`VideoCommentItem.vue:298-303`）。
- 其他分页非 Laravel Paginator：`GET /api/videos` 返回 `{stat,list}`（控制器手动 `offset/limit`，无分页元数据，`VideoController.php:25-55`）；`GET /api/download-queue` 返回 `{list,total,stat}`（控制器手动 `offset/limit`，`DownloadQueueController.php:17-57`）；`GET /api/progress` 分块模式返回 `{data,stat,offset,limit,total,has_more}`，不传 `limit` 时仅 `{data,stat}`（`VideoController.php:107-135`；`tests/Feature/ProgressApiChunkTest.php` 覆盖）。


---

## 2. 双数据库归属清单

### 2.1 连接配置与评论库拆分路由

**主库 `sqlite`**（`config/database.php:39-56`）：
- `driver=sqlite`，数据库路径 `DB_DATABASE`（默认 `database_path('database.sqlite')`；`.env.example` 未显式设，`docker-compose.yml:22` 设 `DB_DATABASE=/data/database.sqlite`）。
- `foreign_key_constraints` 默认 `true`（`DB_FOREIGN_KEYS`）；`journal_mode=wal`、`busy_timeout=5000`、`synchronous=normal` 由 `App\Database\PragmaConnector` 在每个连接建立后执行（`app/Providers/AppServiceProvider.php:38-44`、`app/Database/PragmaConnector.php:63-113`）。`PragmaConnector` 还会设置 `foreign_keys`、`wal_autocheckpoint=2000`、`journal_size_limit=67108864`、主库 `cache_size=-8000`、`temp_store=1`、`mmap_size=33554432`。

**评论库 `sqlite_comments`**（`config/database.php:58-79`）：
- 数据库路径 `COMMENTS_DB_DATABASE`，默认 `dirname(DB_DATABASE)/comments.sqlite`。
- `foreign_key_constraints=false`（拆分后三表与主库 videos 等跨库外键不成立）；`cache_size=-4000`；其余 PRAGMA 同主库（WAL/busy/sync）。
- 拆分标记文件路径 `COMMENTS_DB_MARKER`，默认 `dirname(DB_DATABASE)/comments-db-split.json`（`config/database.php:31-35`）。
- **激活判定只看文件是否存在**：`comments_db_split_active()` 进程级缓存 `file_exists(comments_db_marker_path())`（`app/Helper/Helper.php:164-188`）。标记内容由 `app:split-comments-db --execute` 写入：`{created_at, source, target, tables:{comments,comment_users,emotes}, copied:{...}}`（`app/Console/Commands/SplitCommentsDb.php:205-211`）；`docs/refactor/comments-db-split.json` 即其生产样例。
- **路由规则**：
  - Eloquent：`App\Traits\UsesCommentsDatabase::getConnectionName()` 在激活时返回 `sqlite_comments`，否则返回父类默认连接（`app/Traits/UsesCommentsDatabase.php:12-17`）。使用该 trait 的模型仅 `Comment`、`CommentUser`、`Emote`（各自文件头 `use UsesCommentsDatabase;`）。
  - 原生查询：`comments_db()` 助手按同一开关返回 `sqlite_comments` 或默认连接（`app/Helper/Helper.php:198-211`）；`DownloadAllComments`、`CommentsBackfillUsers`、`CommentsReclaimSpace` 等命令使用它。
  - 未拆分（无标记文件）：评论三表读写落在主库同名表；已拆分（有标记）：读写走 `comments.sqlite`，主库保留同名旧表（只读兼容）；回滚只需移除标记文件（`SplitCommentsDb.php:89-120`，防呆：旧表已被归档删除时会阻止回滚，除非 `--force`）。
  - 拆分命令建目标库时从源 `sqlite_master` 读取三表 DDL，并**剥离 CREATE TABLE 中的外键子句**（`SplitCommentsDb.php:273-307`）；因此 `schema_comments.sql` 的 `comments` 无 `FOREIGN KEY`，主库 `schema_database.sql` 的 `comments` 有 `foreign key(video_id) references videos(id) on delete cascade`。
  - `Video::comments()` 关系（`app/Models/Video.php:108-111`）在拆分激活后仍可用：Eloquent 按关联模型所在连接查询再 PHP 侧匹配（`UsesCommentsDatabase.php` 注释说明），Go 侧对应「按 video_id 查评论库」。
- **主库旧表清理**：`app:archive-legacy-comments` 可归档/删除主库三张旧表；主库三表仅作兼容，不应作为 Go 新写入目标（拆分激活时）。

### 2.2 主库 26 张业务表（真实 schema 归属）

> `schema_database.sql` 还包含 SQLite 内部对象 `sqlite_sequence`、`sqlite_stat1`，不属于业务 26 张表。以下「模型」为 `app/Models` 下实际存在类。

| # | 表 | 归属 | 模型 | 关系/用途与约束（源） |
| --- | --- | --- | --- | --- |
| 1 | `migrations` | 主库 | 无 | Laravel 迁移记录；`id` PK autoincrement，`migration`，`batch` |
| 2 | `users` | 主库 | `User` | Laravel 默认用户表；`User` `$hidden=['password','remember_token']`、casts `email_verified_at=>datetime`, `password=>hashed`（`app/Models/User.php`）；应用代码未发现 `Auth::`/`User::` 调用，当前门禁不依赖此表 |
| 3 | `password_reset_tokens` | 主库 | 无 | Laravel 默认；PK `email` |
| 4 | `sessions` | 主库 | 无 | Laravel session 表（`config/session.php:21` 默认 database，`.env.example:48` 设 `SESSION_DRIVER=redis`）；web 组 SSO state/intended 用 session；api 组不启 session |
| 5 | `cache` | 主库 | 无 | Laravel cache 表（`config/cache.php:18` 默认 database，`.env.example:58` 设 `CACHE_STORE=redis`）；应用大量使用 `Cache::`（经 Redis 配置） |
| 6 | `cache_locks` | 主库 | 无 | Laravel cache 锁表（同上） |
| 7 | `jobs` | 主库 | 无 | Laravel 队列表（`config/queue.php:16` 默认 database，`.env.example:56` 设 `QUEUE_CONNECTION=redis`；Horizon 走 Redis） |
| 8 | `job_batches` | 主库 | 无 | Laravel 批处理队列表 |
| 9 | `failed_jobs` | 主库 | 无 | Laravel 失败任务表（`uuid` 唯一索引） |
| 10 | `favorite_lists` | 主库 | `FavoriteList` | 收藏夹；`FavoriteList::videos()` belongsToMany Video via `favorite_list_videos`，按 `fav_time desc`（`app/Models/FavoriteList.php:24-28`）；casts `ctime/mtime=>timestamp`，appends `cover_info`，使用 `LocalImagePrioritizerTrait` |
| 11 | `video_parts` | 主库 | `VideoPart` | 分 P；`VideoPart::video()` belongsTo Video(`video_id`)（`app/Models/VideoPart.php:17-20`）；`danmakus()` hasMany Danmaku(`cid`,`cid`)（22-25）；appends `video_download_url`,`mobile_url`；字段 `cid`、`video_download_path`、`mobile_download_path`、`danmaku_downloaded_at` 等 |
| 12 | `favorite_list_videos` | 主库 | `FavoriteListVideo` | 收藏夹-视频 pivot；复合 PK `(favorite_list_id, video_id)`；无自增、`$timestamps=true`（`app/Models/FavoriteListVideo.php`） |
| 13 | `settings` | 主库 | `Setting` | key/value 配置；`name` 唯一；`value` JSON cast（详见 §3） |


| 14 | `danmaku` | 主库 | `Danmaku` | 弹幕遗留行（新数据文件化见 `danmaku_files`）；字段 `video_id,cid,progress(ms),mode,color,content,created_at`；索引 `danmaku_cid_index(cid)`、`danmaku_video_id_index(video_id)`；`Danmaku` `UPDATED_AT=null`（`app/Models/Danmaku.php`） |
| 15 | `subscriptions` | 主库 | `Subscription` | 订阅（`type`：`up`/`seasons`/`series`/`favorite`；`status` 1 启用/0 禁用）；belongsToMany Video via `subscription_videos`（`app/Models/Subscription.php:28-31`）；casts `last_check_at=>datetime:Y-m-d H:i`；appends `cover_info`；`media_id` 索引；使用 `LocalImagePrioritizerTrait` |
| 16 | `subscription_videos` | 主库 | `SubscriptionVideo` | 订阅-视频 pivot；复合 PK `(subscription_id, video_id)`，无自增（`app/Models/SubscriptionVideo.php`）；另有 `bvid` |
| 17 | `videos` | 主库 | `Video` | 视频主表；`SoftDeletes` + `LocalImagePrioritizerTrait`；关系 `parts()` hasMany VideoPart、`audioPart()` hasOne AudioPart、`favorite()`/`subscriptions()` belongsToMany、`upper()` belongsTo Upper(`upper_id`→`mid`)、`coverImage()` morphToMany Cover via coverables、`comments()` hasMany Comment（`root=0` + `like desc`）（`app/Models/Video.php:49-111`）；`tags` cast array，`pubtime/fav_time` 自定义 UnixTimestamp cast，appends `cover_info` |
| 18 | `upper` | 主库 | `Upper` | UP 主缓存；`mid` 唯一；`Video::upper()` belongsTo（`upper_id`→`mid`）；casts `mid=>integer,name/face=>string`，appends `cover_info`，使用 `LocalImagePrioritizerTrait`（`app/Models/Upper.php`） |
| 19 | `covers` | 主库 | `Cover` | 本地封面元数据；`filename` 唯一、`url` 索引；`path` 为相对 `storage/app/public` 的路径；appends `image_url = Storage::url(path)`（`app/Models/Cover.php:50-53`）；`UPDATED_AT=null` |
| 20 | `coverables` | 主库 | `Coverables` | 多态封面绑定：`(coverable_id, coverable_type)` 唯一 + 联合索引 + `cover_id` 索引；写入 `coverable_type = get_class($model)`（如 `App\Models\Video`，`app/Services/CoverService.php:84-101`）；`Coverables::coverable()` morphTo、`cover()` belongsTo Cover（`app/Models/Coverables.php`） |
| 21 | `comments` | 主库旧表 / 评论库活动表 | `Comment` | 主库旧表带 `FOREIGN KEY(video_id) REFERENCES videos(id) ON DELETE CASCADE`（`schema_database.sql`、迁移 `2026_02_06_000001_create_comments_table.php:13`）；评论库同名表由拆分命令剥掉外键；`Comment` 通过 trait 路由；casts `ctime=>datetime,pictures=>array,emotes=>array,is_top=>boolean`；`replies()` hasMany `Comment(root→rpid)` like desc，`commentUser()` belongsTo `CommentUser(mid→mid)`（`app/Models/Comment.php:17-42`）；自定义 `toArray` 见 §2.5 |
| 22 | `emotes` | 主库旧表 / 评论库活动表 | `Emote` | 表情包索引：`url_hash` 唯一、`text` 索引；`filename` 为 emotes 目录下文件名；`EmoteResolver` 按 `text` 查 `filename` 生成双路径（`app/Services/Comment/EmoteResolver.php`） |
| 23 | `audio_parts` | 主库 | `AudioPart` | 音频分 P（type=12 音频稿件）；`video_id` 唯一；`AudioPart::video()` belongsTo Video；appends `audio_download_url = Storage::url(audio_download_path)`（`app/Models/AudioPart.php`） |
| 24 | `download_queue` | 主库 | `DownloadQueue` | 下载队列持久化（SQLite 为事实源，Redis List 仅唤醒信号，`app/Services/DownloadQueueService.php:12-18`）；`unique_key` 唯一；status 常量 `pending/running/done/failed/cancelled`，type `video/audio`，`MAX_RETRIES=3`、`STUCK_TIMEOUT=600`；`unique_key = "{type}:{id}"`（video 用 video_part_id，audio 用 video_id）；关系 `video()` belongsTo Video、`videoPart()` belongsTo VideoPart（`app/Models/DownloadQueue.php`） |
| 25 | `danmaku_files` | 主库 | `DanmakuFile` | 文件化弹幕索引；PK `cid`（非自增），`video_id` 索引；`path` 为相对 `storage/app/public` 的路径（默认 `danmaku/{cid}.json.gz`）；`count` 条数；`updated_at` datetime；无 `created_at`（`app/Models/DanmakuFile.php`）；`DanmakuService::getVideoDanmakuCount` 统计 `danmaku` 遗留行 + `danmaku_files.count`（`app/Services/VideoManager/DanmakuService.php:21-32`）；`VideoService` 列表按 `danmaku_files` 子查询 `SUM(count)` 得到 `danmaku_count`（`app/Services/VideoManager/VideoService.php:421-422,453-454`） |
| 26 | `comment_users` | 主库旧表 / 评论库活动表 | `CommentUser` | 评论用户归一化表；PK `mid`（非自增）、仅 `updated_at`（`created_at=null`）；casts `mid=>integer`；`CommentUser` 通过 trait 路由（`app/Models/CommentUser.php`）；`DownloadCommentsAction` 写入 `mid,uname,avatar,updated_at`（`app/Services/VideoManager/Actions/Video/DownloadCommentsAction.php:136-189`） |


### 2.3 评论库 3 张表（`schema_comments.sql`）

| 表 | 归属 | 约束/索引 | 与主库关系 |
| --- | --- | --- | --- |
| `comments` | `sqlite_comments`（标记激活后）；否则主库同名表 | 列同主库旧表但**无外键**；索引 `comments_video_id_root_like_index(video_id,root,like)`、唯一 `comments_rpid_unique(rpid)`、`idx_video_root_top_like(video_id,root,is_top,like)`、`idx_root_like(root,like)`、`comments_mid_index(mid)` | 拆分时由主库同表复制；`Comment` 模型按 trait 切换连接 |
| `comment_users` | 同上 | PK `mid`；无额外索引 | `CommentUser` 模型按 trait 切换连接；主库旧表兼容保留 |
| `emotes` | 同上 | 唯一 `emotes_url_hash_unique(url_hash)`、`emotes_text_index(text)` | `Emote` 模型按 trait 切换连接；主库旧表兼容保留 |

### 2.4 核心关系与数据流（源码确认）

- **收藏夹 / 订阅**：`FavoriteList` ←`favorite_list_videos`→ `Video`；`Subscription` ←`subscription_videos`→ `Video`。`FavoriteList::videos()` 排序 `fav_time desc`；`SubscriptionService` 通过 `SubscriptionVideo` 维护 `bvid`、订阅状态与 `total`（`app/Services/SubscriptionService.php:309-321,490-497`）。`favorite_lists.cover` 是历史外链/名，`cover_info` 是通过 `coverables` 关联的本地 Cover（`app/Models/FavoriteList.php:40-53`）。
- **视频 / 分 P / 音轨**：`Video` 1—N `VideoPart(video_id)`；`Video` 1—0/1 `AudioPart(video_id)`（唯一约束）；`VideoPart` 通过 `cid` 对应 `danmaku.cid`（`VideoPart::danmakus()` 定义 `hasMany(Danmaku::class,'cid','cid')`，`app/Models/VideoPart.php:22-25`）。`VideoPart` 的文件下载地址由 `video_download_path` 经 `Storage::url` 生成；移动端兼容版由 `mobile_download_path` 在 public 盘存在时生成，否则 `mobile_url=null`（`app/Models/VideoPart.php:27-40`）。音频类似 `audio_download_url`（`AudioPart.php:21-24`）。
- **弹幕存储**：`danmaku` 表是遗留行；新写入走 `DanmakuFileStore::save`（同时保存 `storage/app/public/danmaku/{cid}.json.gz`、更新 `danmaku_files`、清理该 cid 旧 `danmaku` 行，`app/Services/Danmaku/DanmakuFileStore.php:121-156`）。读取 `DanmakuFileStore::merged(cid)` = 文件 + `danmaku` 行按 id 去重合并（`:105-110`）；`danmaku_files.path` 相对 `storage/app/public`（`:280-288`）。
- **封面多态**：`Video` / `FavoriteList` / `Subscription` / `Upper` 通过 `morphToMany(Cover::class,'coverable','coverables')` 获取封面（`LocalImagePrioritizerTrait.php:26-29`、各模型 `coverImage()`）；`Coverables` 存 `coverable_type=get_class($model)`。`VideoService` 轻量列表用 `leftJoin coverables ON coverable_id=videos.id AND coverable_type=Video::class` + `covers.path`（`VideoService.php:403-423,435-455,482-496`）。
- **`upper`**：`videos.upper_id` 指向 `upper.mid`（不是 `upper.id`）；`Video::upper()` 明确定义 `belongsTo(Upper::class,'upper_id','mid')`（`Video.php:77-80`）；`upper.mid` 唯一索引。
- **`download_queue`**：与 `videos`/`video_parts` 通过 `video_id`/`video_part_id` 关联（模型关系见上）；路由接口仅操作该 SQLite 表，实际下载由 `ProcessDownloadQueue` 调度（`DownloadQueueService.php`）。
- **评论归一化**：`Comment::commentUser()` 以 `mid` 关联 `comment_users`；`Comment::toArray()` 在行内 `uname/avatar` 为空时回退 `commentUser`；新版 `DownloadCommentsAction` 把用户信息写入 `comment_users` 并将评论行内 `uname/avatar` 置空（`DownloadCommentsAction.php:136-170`）。`comments.emotes` 新版存 key 数组（如 `["[doge]"]`），旧版存 `{"[doge]":{...}}`；`Comment::formatEmotes()` + `EmoteResolver` 统一展开（`app/Models/Comment.php:84-112`、`EmoteResolver.php:27-80`）。
- **字段差异提示**：schema 中 `favorite_lists` 无 `intro/fid/mid`、`subscriptions` 无 `season_id/upper_id`；`FavoriteService` 用 `$fav['intro'] ?? ''`、`fid ?? null`、`mid ?? null` 兼容旧数据读取（`FavoriteService.php:35-36,135-146`）。`Subscription` 模型 `$fillable` 的 `season_id` 不在真实列中，Go 写入只应写真实列；API 兼容字段按实际空值/回落保持行为。


### 2.5 模型基类、软删除、`$casts` / `$appends` 全局惯例

- **基类**：`app/Http/Controllers/Controller.php` 是空抽象类；`app/Models` **没有自定义 Model 基类**，业务模型直接继承 `Illuminate\Database\Eloquent\Model`，仅 `User` 继承 `Illuminate\Foundation\Auth\User`（`app/Models/User.php:10`）。跨库行为只通过 `UsesCommentsDatabase` trait（`Comment`/`CommentUser`/`Emote`）注入，非全局基类。
- **软删除**：仅 `Video` 使用 `SoftDeletes`（`app/Models/Video.php:7-12`）；其余模型无软删除字段。`deleted_at` 由 Eloquent 管理；`VideoService` 轻量查询显式 `whereNull('videos.deleted_at')`（`VideoService.php:412,444,488`）；`SubscriptionService` 用 `Video::withTrashed()` 恢复软删视频（`SubscriptionService.php:317,386`）。注意当前 `DELETE /api/videos/{id}` 控制器默认 `permanent=true` → `VideoService::deleteVideos` 调 `forceDelete()` 并 `purgeVideoData()` 清理弹幕/评论/分P/pivot/封面关联；`permanent=false` 分支只清下载文件与 `video_downloaded_num/at`、按 `requeue` 重新入队，并不会写 `deleted_at`（`VideoService.php:241-287`、`VideoController.php:57-92`）。
- **模型 casts/appends 精确表**：

| 模型（源） | `$casts` | `$appends` / 序列化定制 |
| --- | --- | --- |
| `Video`（`Video.php`） | `tags=>array`；`pubtime/fav_time=>UnixTimestamp`（DB `Y-m-d H:i:s` ↔ 输出 Unix 秒 int；写入兼容 int/字符串/Carbon/null，`app/Casts/UnixTimestamp.php:23-46`） | `cover_info`；`LocalImagePrioritizerTrait::toArray()`；`attributes` 默认值 `cache_image=''`, `attr=0`, `invalid=false`, `frozen=false`, `page=1`, `fav_time=null`, `upper_id=null`, `type=2`, `view=0`, `intro=''` |
| `VideoPart`（`VideoPart.php`） | 无 | `video_download_url`（有 `video_download_path` 才非 null）、`mobile_url`（`mobile_download_path` 非空且 public 盘文件存在才非 null） |
| `AudioPart`（`AudioPart.php`） | 无 | `audio_download_url`（有 `audio_download_path` 才非 null） |
| `FavoriteList`（`FavoriteList.php`） | `ctime=>timestamp`、`mtime=>timestamp`（Laravel timestamp cast 输出 int 秒） | `cover_info`；`LocalImagePrioritizerTrait::toArray()` |
| `Subscription`（`Subscription.php`） | `last_check_at=>datetime:Y-m-d H:i`（输出字符串 `YYYY-MM-DD HH:MM`） | `cover_info`；`LocalImagePrioritizerTrait::toArray()`；常量 `STATUS_ACTIVE=1`/`STATUS_DISABLED=0` |
| `Upper`（`Upper.php`） | `mid=>integer`, `name=>string`, `face=>string` | `cover_info`；`LocalImagePrioritizerTrait::toArray()`；注意其 `getCoverInfoAttribute` 未走 relationLoaded 缓存，直接查询（`Upper.php:34-37`） |
| `Cover`（`Cover.php`） | 无 | `image_url`（`path ? Storage::url(path) : null`）；`UPDATED_AT=null` |
| `Comment`（`Comment.php`） | `ctime=>datetime`、`pictures=>array`、`emotes=>array`、`is_top=>boolean` | 自定义 `toArray()`（见下）；无 `LocalImagePrioritizerTrait` |
| `CommentUser`（`CommentUser.php`） | `mid=>integer` | 无；PK `mid`、非自增、`CREATED_AT=null`、`UPDATED_AT='updated_at'` |
| `Danmaku`（`Danmaku.php`） | 无 | 无；PK `id`、`UPDATED_AT=null`、`CREATED_AT='created_at'` |
| `DanmakuFile`（`DanmakuFile.php`） | `cid=>integer`, `video_id=>integer`, `count=>integer`, `updated_at=>datetime` | 无；PK `cid`、非自增、`CREATED_AT=null` |
| `Setting`（`Setting.php`） | `value=>json` | 无；主键 `id`；DB 中 `value` 存 JSON 文本 |
| `User`（`User.php`） | `email_verified_at=>datetime`, `password=>hashed` | `$hidden=['password','remember_token']`；`$fillable=['name','email','password']` |
| `DownloadQueue` / `FavoriteListVideo` / `SubscriptionVideo` / `Coverables` / `Emote` | 无 casts/追加（见各自文件） | `FavoriteListVideo`/`SubscriptionVideo` 复合主键、`incrementing=false`；`Emote` `$guarded=[]`；`Coverables` 见上 |
| `Emote` | 无 | `$guarded=[]`；使用 `UsesCommentsDatabase` |

- **`LocalImagePrioritizerTrait` 序列化规则**（`app/Traits/LocalImagePrioritizerTrait.php:13-60`）：
  - 非 CLI（即 HTTP 请求）自动给模型加全局 scope `with('coverImage')`；CLI 不加（避免队列 N+1/内存）。
  - `toArray()` 中若 `coverImage` 已加载且非空，取第一条 Cover 的 `Storage::url($localCover->path)` 作为 `$localUrl`，把 `cover`、`face`、`avatar`、`pic` 四个字段中非空的值替换为该地址；并 `unset($array['coverImage'])`（不向前端输出原始多态关系数组）。
  - 根部署 `Storage::url` 由 local/public 盘配置决定；子路径部署由 `ApplyBasePathMiddleware` 改成 `"{base}/storage/..."`（§4）。
- **时间字段序列化**：未显式 cast 的 Eloquent 日期（`created_at`/`updated_at`、`Comment.ctime`、`DanmakuFile.updated_at` 等）默认经 Laravel `serializeDate()` → Carbon `toJSON()`（ISO-8601 字符串，带时区/UTC 形式；`vendor/.../HasAttributes.php:1559-1566`）；`Video.pubtime/fav_time` 与 `FavoriteList.ctime/mtime` 输出 int 秒；`Subscription.last_check_at` 固定格式字符串。前端 `Comment` 用 `new Date(timeStr)` 解析 `ctime`（`resources/js/components/VideoCommentItem.vue:283-296`）。
- **`Comment::toArray()` 的强约定**（`app/Models/Comment.php:50-112`）：
  - `uname`/`avatar`：行内为空时取加载的 `commentUser` 的 `uname`/`avatar`，仍无则空串；`avatar` 若以 `/storage/` 开头则 `asset($avatar)`。
  - `pictures`：`formatDualPaths()` 把数组中对象 `{webp,raw}` 里的 `/storage/` 路径转 `asset()`，旧字符串路径同样转 `asset()`。
  - `emotes`：数组为 list（新版 key 列表）时先 `EmoteResolver::expand()` 得到 `{text:{webp,raw}}` 映射，再对 `webp/raw` 做 `asset()` 转换；旧版关联对象原样走路径转换；解析不到的 key 被跳过（`tests/Feature/EmoteResolutionTest.php`、`CommentNormalizationTest.php`）。`EmoteResolver` 对非 `.webp` 文件名（gif/png 动图）让 `webp` 与 `raw` 都指向真实文件；`.webp` 时 `webp=base.webp`、`raw=原 filename`（`EmoteResolver.php:95-109`）。
- **`Comment` 默认键集合**（前端读取）：`id,video_id,rpid,oid,mid,uname,avatar,content,like,root,parent,ctime,created_at,updated_at,pictures,emotes,is_top`；分页附加 `replies_count`、`replies`、`comment_user`（若 with 加载）。前端 `VideoCommentItem` 读取 `avatar,uname,is_top,content,pictures,ctime,like,replies,replies_count,rcount,rpid,parent,mid,emotes`（`resources/js/components/VideoCommentItem.vue`）。


---

## 3. `settings` 表 JSON 编解码规范

### 3.1 存储与编解码机制

- 源：`app/Models/Setting.php:6-15`、`app/Services/SettingsService.php`、`app/Http/Controllers/SettingsController.php:17-99,136-219`、`app/Enums/SettingKey.php`、`database/seeders/DatabaseSeeder.php`。
- 表结构：`settings(id INTEGER PK AUTOINCREMENT, name VARCHAR UNIQUE, value VARCHAR NULL, created_at DATETIME, updated_at DATETIME)`（`schema_database.sql`）。
- **`Setting::$casts = ['value' => 'json']`**：Laravel 写入时 `json_encode($value)`，读取时 `json_decode($value, true)`（`vendor/.../HasAttributes.php:839-841,1052-1054,1314-1330`）。
  - 标量字符串 `'on'` 在 DB `value` 列中物理存为 **`"on"`**（JSON string），`'off'` → `"off"`；读取 `SettingsService::get()` 返回 PHP 字符串 `on`/`off`。
  - 数组/对象：`{"enabled":false,"selected":[]}`、`{"hwaccel":"auto","quality":26,"preset":"veryfast"}`；空 PHP 数组 `[]` 存为 `[]`。
  - 标量 null 存 `null`；`SettingsService::get($name)` 找不到行返回 `null`（不是 `''`）。
- **写入口**：
  - `SettingsService::put($name, $values)` → `Setting::updateOrCreate(['name'=>$name], ['value'=>$values])`（幂等 upsert，`SettingsService.php:15-18`）。
  - `POST /api/settings` 先校验（见 §3.2），再遍历验证后的 `$data` 逐键 `put`（`SettingsController.php:215-217`）；只保存请求中出现的键，未出现键不覆盖。前端保存时发送完整 payload（`SettingsView.vue:1113-1140`）。
  - Cookie 上传直接 `put(cookies_content, file_get_contents(...))`（`CookieController.php:31`），不是 JSON 对象，是 Netscape Cookie 文本（仍被 JSON 编码成字符串存入 `value`）。
- **读出口**：
  - `GET /api/settings` 先构造预设数组 `$presets`，对每个键 `$got = $this->settings->get($key); if ($got) { $presets[$key] = $got; }`（`SettingsController.php:92-99`）。由于 PHP 真值判断：`null`、`''`、`[]`、`0`/`'0'`、`false` 都会使预设默认值保留；`'on'`/`'off'`/非空数组为真，使用 DB 值。
  - `GET /api/settings` **不返回** `cookies_content`、`installed_datetime`（预设中没有这两个键）；Cookie 是否存在/有效走 `/api/cookie/exist`、`/api/cookie/status`。
- **Go 兼容要点**：读写 `settings.value` 必须按 JSON 文本处理（Go `json.Marshal/Unmarshal`）；保存字符串标量时必须带 JSON 引号；读取时按 JSON 解析后按不同键期望类型使用（开关比较精确字符串 `'on'`/`'off'`，详见下）。若 Go 直接存原始 `on`，Laravel `Setting::get()` 会因 JSON 解析失败返回 `null`，进而导致默认值回落与开关失效。

### 3.2 全部 settings 键默认值、序列化与消费规则

> 默认值同时来自 `SettingsController::getSettings` 预设（`SettingsController.php:19-90`）、`DatabaseSeeder`（`database/seeders/DatabaseSeeder.php:14-60`）与各消费服务的 fallback；GET 预设值优先展示，DB 中有真值则覆盖。

| key（`SettingKey` 枚举值） | GET 默认值 | DB JSON 形态 | 消费/校验规则（源） |
| --- | --- | --- | --- |
| `favorite_sync_enabled` | `'on'` | JSON string `"on"` | 比较 `== 'on'`（`routes/console.php:33-35,47-49,68-70`）；`saveSettings` 校验 `in:on,off` |
| `video_download_enabled` | `'on'` | `"on"` | `== 'on'`（`CheckVideoPartFileToDownloadAction.php:99`、`CheckAudioPartFileToDownloadAction.php:67`） |
| `danmaku_download_enabled` | `'on'` | `"on"` | 开关校验；`DanmakuDownload` 命令使用（`SettingKey.php:9`） |
| `multi_partition_download_enabled` | `'on'` | `"on"` | `DownloadFilterService::isMultiPEnabled()` 严格 `=== 'on'`（`DownloadFilterService.php:97-102`） |
| `human_readable_name_enabled` | `'on'` | `"on"` | `== 'on'`（`routes/console.php:110-112`） |
| `download_comments_enabled` | `'on'` | `"on"` | `DownloadAllComments.php:41` / `DownloadCommentsJob.php:45`：`$value ?? 'on'` 后严格 `!== 'on'` 跳过；前端数据 `=== 'off' ? 'off' : 'on'`（`SettingsView.vue:1227`） |
| `transcode_video_enabled` | `'off'` | `"off"` | `?? 'off'` 后与 `'on'` 比较（`TranscodeAllVideos.php:27`、`TranscodeVideoJob.php:34`） |
| `usage_analytics_enabled` | `'off'` | `"off"` | 严格 `=== 'on'`（`Helper.php:126`）；默认关闭、严格 opt-in |
| `telegram_bot_enabled` | `'off'` | `"off"` | 比较 `== 'on'`（`TelegramBotService.php:167-170`）；`saveSettings` 校验 `in:on,off` |
| `telegram_bot_token` | `''` | `""` | 字符串；启用时 `saveSettings` `required_if:telegram_bot_enabled,on`；`TelegramBotService::getBotToken` 读取 |
| `telegram_chat_id` | `''` | `""` | 同上；`required_if:telegram_bot_enabled,on` |
| `telegram_bot_api_url` | `''` | `""` | 可空字符串；服务读取空值时回落 `https://api.telegram.org`（`TelegramBotService.php:197-205`） |

| `fav_exclude` | `{enabled:false,selected:[]}` | JSON object | 校验：`enabled` required boolean；`selected` `required_if:fav_exclude.enabled,true` 且 array。消费：`shouldExcludeByFav($favId)` `in_array($favId,$selected)`（`DownloadFilterService.php:64-72`）；`shouldExcludeByVideo` 对收藏夹用正 ID、订阅用**负 ID**（`-subscription.id`，`:87-94`），与统一列表正/负 ID 约定一致 |
| `name_exclude` | `{contains:'',regex:'',type:'off'}` | JSON object | 校验 `type required in:off,contains,regex`；`contains`/`regex` `required_if:name_exclude.type,对应值` 且 nullable string。消费：`type==='off'` 返回 false；`contains` 用 `strpos`；`regex` 用 `preg_match('/'.$regex.'/')` 并 catch 异常记日志返回 false（`DownloadFilterService.php:20-43`） |
| `size_exclude` | `{custom_size:0,type:'off'}` | JSON object | 校验 `type in:off,1GB,2GB,custom`；`custom_size` `required_if:size_exclude.type,custom` integer。消费：`off` false；`1GB`→`size > 1024^3`；`2GB`→`> 2*1024^3`；`custom`→`size > custom_size * 1024^3`（代码按 **GiB 倍率**，`DownloadFilterService.php:45-62`） |
| `duration_video_exclude` | `{custom_duration:0,type:'off'}` | JSON object | 校验 `type in:off,30min,60min,120min,custom`；`custom_duration` integer。消费实际只实现 `off/30min/60min/custom`（`custom_duration` 单位为分钟，`*60` 秒）；**校验允许的 `120min` 在服务中落入默认 false（不排除）**（`DownloadFilterService.php:104-124`） |
| `duration_video_part_exclude` | `{custom_duration:0,type:'off'}` | JSON object | 同 `duration_video_exclude`，校验与消费同款（`DownloadFilterService.php:126-146`） |
| `fav_time_exclude` | `{custom_date:'',type:'off'}` | JSON object | 校验 `type in:off,1m,3m,6m,custom`；`custom_date` `required_if:fav_time_exclude.type,custom` 且 `date_format:Y-m-d`。消费：`1m/3m/6m` 用 Carbon 当前时间减月数 `startOfDay`；`custom` 用 `Carbon::createFromFormat('Y-m-d', custom_date)->startOfDay()`；比较 `fav_time`（为空回退 `pubtime`）`< cutoff`（`DownloadFilterService.php:148-180`）。注意 `DatabaseSeeder` 未 seed 此键，预设提供默认值，消费端对缺失/null 返回 false |
| `scheduled_tasks` | `[]`（空数组） | JSON object；空配置也可是 `[]` | 校验 `nullable array`；子项 `*.enabled nullable boolean`、`*.frequency in: everyMinute,everyFiveMinutes,everyTenMinutes,everyThirtyMinutes,hourly,daily,weekly`、`*.time date_format:H:i`（`SettingsController.php:182-185`）。详见 §3.3 |
| `comment_download_config` | `{auto_update:true,percent:3,incremental:20,limit:0,max_videos:0,interval:0,sleep:0}` | JSON object | 校验：`auto_update nullable boolean`；`percent 1..100`；`incremental 0..1000`；`limit 0..20000`；`max_videos 0..5000`；`interval 0..3600`；`sleep 0..60`（`SettingsController.php:188-195`）。详见 §3.4 |
| `transcode_config` | `{hwaccel:'auto',quality:26,preset:'veryfast'}` | JSON object | 校验：`hwaccel in:auto,cpu,cuda,qsv`；`quality 0..51`；`preset in:ultrafast,veryfast,faster,fast,medium,slow,p1..p7`（`SettingsController.php:198-201`）。详见 §3.5 |
| `mail_config` | `{host:'',port:465,username:'',password:'',encryption:'ssl',from_address:'',from_name:'mybili',to:''}` | JSON object | 校验：`host/username/password/to` nullable string max；`port 1..65535`；`encryption in:'',ssl,tls,starttls`；`from_address nullable email`；`from_name max:100`（`SettingsController.php:204-212`）。详见 §3.6 |
| `cookies_content` | （不在 GET 预设） | JSON string（Netscape Cookie 文件全文） | `CookieController.php:31` 写入/读取；`parse_netscape_cookie_content` 按行 tab 解析 7 列（`Helper.php:69-105`）；空内容在 `BILIBILI_IGNORE_COOKIES` 非真时会抛 `InvalidArgumentException`（`Helper.php:69-76`） |
| `installed_datetime` | （不在 GET 预设） | JSON string | 仅旧版 Redis 升级命令写入当前时间字符串（`app/Console/Commands/Legacy/UpgradeRedisToSqlite.php:101`）；`CheckCanUpgradedFromRedisMiddleware` 判断是否为空（`CheckCanUpgradedFromRedisMiddleware.php:24`） |

> `SettingKey` 枚举全部值已覆盖（`app/Enums/SettingKey.php:5-41`）；`GET /api/settings` 预设中有重复赋值 `telegram_bot_*`，最终结果等价。`saveSettings` 校验字段全部要求或可空（`SettingsController.php:141-213`）；`telegram_bot_*` 在禁用状态下 `telegram_bot_token`/`telegram_chat_id` 可空（`required_if` 条件）。


### 3.3 `scheduled_tasks`（定时任务配置）精确规则

- 源：`app/Services/ScheduleConfigService.php`、`app/Http/Controllers/SettingsController.php:108-114`、`routes/console.php:18-26` 及后续各任务注册。
- 形态：JSON 对象，**键为任务 key**，值为 `{enabled: bool, frequency: string, time: "HH:MM"}`；空配置 `[]`/缺失表示全部使用注册表默认值（`SettingsController.php:61-62`、`ScheduleConfigService.php:120-139`）。
- `FREQUENCIES` 枚举（合法频率，`ScheduleConfigService.php:23-31`）：`everyMinute => "* * * * *"`、`everyFiveMinutes => "*/5 * * * *"`、`everyTenMinutes => "*/10 * * * *"`、`everyThirtyMinutes => "*/30 * * * *"`、`hourly => "0 * * * *"`、`daily => "{time} * * *"`、`weekly => "{time} * * 0"`（`time` 转 cron 为「分 时」，`timeToCron` `:196-201`）。
- `task($key)` 回落规则（`:120-139`）：`enabled` 若未提供默认 `true`；`frequency` 不在 `FREQUENCIES` 键中时回落注册表 `default_frequency`；`time` 不匹配 `/^([01]\d|2[0-3]):[0-5]\d$/` 时回落注册表 `default_time`，若注册表为空则 `'00:00'`。
- 任务注册表（`ScheduleConfigService::TASKS`，`ScheduleConfigService.php:38-111`；`routes/console.php` 逐项注册并 `$task($key)->apply($e,$key)`）：

| task key | 名称 | 默认频率 | 默认 time |
| --- | --- | --- | --- |
| `update_fav` | 收藏夹同步 | `everyTenMinutes` | `''` |
| `update_fav_videos` | 收藏视频增量更新 | `everyTenMinutes` | `''` |
| `update_fav_videos_all` | 收藏视频全量同步 | `daily` | `04:00` |
| `fix_invalid_fav_videos` | 失效视频修复 | `daily` | `04:00` |
| `comments_download` | 评论批量下载 | `daily` | `03:00` |
| `video_stats` | 播放量更新 | `daily` | `05:00` |
| `update_subscription` | 订阅更新 | `everyTenMinutes` | `''` |
| `download_queue` | 下载队列处理 | `everyMinute` | `''` |
| `human_readable_names` | 可读文件名 | `daily` | `06:00` |
| `cover_scan` | 封面扫描 | `hourly` | `''` |
| `no_parts_valid` | 无效视频清理 | `hourly` | `''` |
| `freeze_fix` | 冻结状态修复 | `daily` | `00:00` |
| `system_stats` | 系统统计 | `daily` | `06:00` |
| `rotate_system_logs` | 日志瘦身 | `daily` | `03:30` |
| `database_analyze` | 数据库统计更新 | `daily` | `03:40` |
| `database_vacuum` | 数据库空间回收 | `weekly` | `05:45` |
| `horizon_snapshot` | 队列监控快照 | `everyMinute` | `''` |
| `stats_send` | 使用统计上报 | `daily` | `00:00` |

- `GET /api/system/scheduled-tasks` 响应（`SettingsController.php:108-114` + `ScheduleConfigService::describe` `:174-191`）：
  `{ "frequencies": ["everyMinute",...], "tasks": [ { "key": "...", "name": "...", "description": "...", "default": {"frequency": "...", "time": "..."}, "current": {"enabled": bool, "frequency": "...", "time": "..."} } ] }`。
- 运行时闸门：`routes/console.php:18-25` 的 `$taskGate` 在 `isEnabled($key)` 为 false 时直接跳过任务闭包；配置修改约 1 分钟内由 `schedule:work` 重建生效（文件注释 `ScheduleConfigService.php:13-15`）。

### 3.4 `comment_download_config`（评论下载配置）精确规则

- 源：`SettingsController.php:63-72,187-195`、`routes/console.php:154-178`、`app/Console/Commands/DownloadAllComments.php:24-35,41-55,76-175`。
- 默认值（GET 预设）：`auto_update=true, percent=3, incremental=20, limit=0, max_videos=0, interval=0, sleep=0`。校验范围见 §3.2 表。
- 调度器消费（`routes/console.php:155-176`）直接读原始 `SettingsService::get(COMMENT_DOWNLOAD_CONFIG)`（不做 GET 预设合并）：
  - 总是传 `--sleep = (int)($cfg['sleep'] ?? 0)`；
  - 仅当 `auto_update ?? true` 为真时传 `--auto-update` 与 `--percent = (int)($cfg['percent'] ?? 3)`；
  - `incremental`、`limit`、`max_videos`、`interval` 仅在 `(int) > 0` 时传对应选项。
  - **重要差异**：若从未保存过该配置，DB 无行 → `$cfg=[]`：API `GET /api/settings` 显示预设 `incremental=20`，但调度器不会传 `--incremental`（命令默认 `--incremental=` 无值 → `$this->option('incremental')` 为 null），也不会覆盖 `--sleep` 默认 3（调度器显式传 `--sleep=0`）。Go 若要严格复刻现有调度行为，需区分「API 预设展示值」与「DB 原始值 + 命令默认值」。
  - `DownloadAllComments` 命令本身默认值（`app/Console/Commands/DownloadAllComments.php:24-33`）：`--sleep=3`、`--percent=3`、`--incremental=`（null）、`--limit=`（null）、`--max-videos=`（null）、`--interval=`（null）、`--auto-update` 开关、`--force`、`--status`。
  - 智能模式（auto-update）计算：`calculatedMax = max(50, (int)($totalValidVideos * ($percent/100)))`，`$maxVideos = $maxVideosOpt ?: $calculatedMax`（`:76-86`）；传统轮询 `$maxVideos = $maxVideosOpt ?: 3000`（`:87-93`）；轮询按 `comments_updated_at asc` 取视频；`interval` 未传时 `max(1, intdiv(72000, max(1, totalJobs)))` 秒（`:155-176` 中的命令实现 `:133`）。


### 3.5 `transcode_config`（转码配置）精确规则

- 源：`SettingsController.php:73-78,197-201`、`app/Console/Commands/TranscodeAllVideos.php:27,48`、`app/Jobs/TranscodeVideoJob.php:34,102-155`、`tests/Feature/TranscodeConfigTest.php`。
- 默认值（GET 预设）：`hwaccel='auto'`、`quality=26`、`preset='veryfast'`。
- 消费规则：
  - `TranscodeAllVideos` 读取 `TRANSCODE_VIDEO_ENABLED ?? 'off'`，仅 `'on'` 执行；读取 `transcode_config['hwaccel'] ?? 'auto'` 并 `strtolower`，映射实际编码模式（`auto/cpu/cuda/qsv`；旧命令通过 `TranscodeVideoJob` 的 `mode` 执行）。
  - `TranscodeVideoJob::buildCommand()` 读取 `quality ?? 26`、`preset ?? 'veryfast'`；CPU 分支 x264 合法 preset 白名单为 `ultrafast,veryfast,faster,fast,medium,slow`，非法回落 `veryfast`；QSV 同理；NVENC 只接受 `p1..p7`，否则回落 `p4`（`TranscodeVideoJob.php:102-155`）。
  - 任务启用判断：`TranscodeVideoJob.php:34` `$transcodeEnabled = get(TRANSCODE_VIDEO_ENABLED) ?? 'off'`（与 `'on'` 比较）。

### 3.6 `mail_config`（SMTP 配置）精确规则

- 源：`SettingsController.php:79-89,203-212`、`app/Services/MailService.php:23-104`。
- 默认值（GET 预设）：`host=''`, `port=465`, `username=''`, `password=''`, `encryption='ssl'`, `from_address=''`, `from_name='mybili'`, `to=''`。
- `MailService::config()` 的读取 fallback：`host ?? ''`、`port ?? 465`、`username ?? ''`、`password ?? ''`、`encryption ?? 'ssl'`、`from_address ?? ''`、`from_name ?? 'mybili'`、`to ?? ''`（`MailService.php:30-44`）。
- `configured()`：`host !== '' && to !== ''`（`:49-54`）；`sendNow()` 未配置抛 `RuntimeException('邮件推送未配置：请填写 SMTP 服务器与收件人')`（`:61-67`），否则运行时把配置注入 `mail.mailers.smtp`（`host,port,encryption,username,password`），用 `GenericNotificationMail` 同步发送；`queue()` 未配置时记日志跳过，已配置则投递 `SendMailNotificationJob`（`:77-86`）。
- `POST /api/settings/test-mail`：调用 `sendNow('mybili 邮件推送测试', ...)`；成功返回 `{code:0,message:'测试邮件已发送，请检查收件箱'}`；捕获 `Throwable` 返回 HTTP **200** `{code:1,message:'发送失败：'.$e->getMessage()}`（`SettingsController.php:122-134`）。

### 3.7 settings 相关 API 精确校验/响应

- `GET /api/settings`：返回 §3.2 的预设合并结果；前端 `SettingsView.vue:1215-1250` 直接读取各字段（`download_comments_enabled` 缺省转 on、`transcode_video_enabled`/`telegram_bot_enabled` 缺省转 off；`comment_download_config`/`transcode_config`/`mail_config` 与前端默认对象浅合并）。
- `POST /api/settings` 校验规则（`SettingsController.php:141-213`）：
  - 必填字符串 `in:on,off`：`multi_partition_download_enabled`, `danmaku_download_enabled`, `video_download_enabled`, `favorite_sync_enabled`, `human_readable_name_enabled`, `usage_analytics_enabled`, `transcode_video_enabled`, `download_comments_enabled`, `telegram_bot_enabled`；
  - 必填数组：`name_exclude`(`contains`/`regex` 条件必填、`type in:off,contains,regex`), `size_exclude`(`custom_size` 条件必填、`type in:off,1GB,2GB,custom`), `duration_video_exclude` 与 `duration_video_part_exclude`(`custom_duration` 条件必填、`type in:off,30min,60min,120min,custom`), `fav_time_exclude`(`custom_date` 条件必填 `Y-m-d`、`type in:off,1m,3m,6m,custom`), `fav_exclude`(`enabled` required boolean、`selected` `required_if:enabled,true` array)；
  - 可空字段：`telegram_bot_api_url` nullable string；`telegram_bot_token`/`telegram_chat_id` 在 `telegram_bot_enabled=on` 时必填；`scheduled_tasks` nullable array（子项见 §3.3）；`comment_download_config`/`transcode_config`/`mail_config` nullable array（子项见 §3.2/3.4/3.5/3.6）。
  - 成功返回 `{message:'Settings saved successfully'}`（HTTP 200）；`setting_read_only` 为真时 `abort(403)`（`SettingsController.php:138-140`）。
- `GET /api/system/scheduled-tasks` 见 §3.3；`POST /api/settings/test-telegram` 校验 `telegram_bot_token required|string`、`telegram_chat_id required|string`、`telegram_bot_api_url nullable|string`，调用 `TelegramBotService::testConnection` 返回 `{message:'Telegram connection test successful', result:bool}`（`SettingsController.php:222-237`）；`testConnection` 调 `getMe` 成功后同步 `sendMessage`，最终返回 `sendResponse->successful()`（`TelegramBotService.php:255-300`）。
- `GET /api/settings/security/status` 返回 `{password_login_enabled:bool, sso_enabled:bool}`；`GET /api/settings/api-key` 返回 `{api_key,file}`（首次自动生成）；`POST /api/settings/api-key/rotate` 返回 `{api_key,file}`（旧 key 立即失效）；两个 API Key 管理接口在 `sso.enabled || password_login.enabled` 为 false 时 `abort(404)`（`SettingsController.php:246-285`）。


---

## 4. 静态资源与媒体路由

### 4.1 SPA 入口与前端路由

- 入口模板：`resources/views/welcome.blade.php`，包含 `window.__MYBILI_BASE__ = @json(SsoUrl::base(), ...)`（`:8-10`）、`@vite(['resources/css/app.css','resources/js/main.ts'])`（`:11`）、`<div id="app"></div>`；可选 umami 统计脚本（仅 `app.website_id` 且 `usage_analytics_enabled()` 为真，`:12-14`）。
- 服务端 catch-all：`routes/web.php:34-36` `GET /{any}` 返回 `view('welcome')`；`POST /{any}` 302 到 `'/'.$any`（`:39-42`）；刷新前端任意 history 路由由该 GET 兜底。
- 前端路由：`resources/js/router.ts:16-38` 使用 `createWebHistory(BASE || undefined)`；路径包含 `/`, `/fav/:id`, `/fav/:id/video/:video_id`, `/video/:id`, `/about`, `/progress`, `/videos`, `/download-queue`, `/cookie`, `/settings`, `/subscription`, `/subscription/:id`, `/subscription/:id/video/:video_id`, `/logs`。
- 静态资源由 Caddy `root * ../public` + `php_server` `try_files {path} frankenphp-worker.php` 服务（`deploy/Caddyfile:13-29,37-52`）；Vite 构建产物在 `public/build`（`Dockerfile:258-259`）；前端 `resources/js/lib/url.ts` 处理子路径前缀。

### 4.2 `/storage/*` 静态托管与 HTTP Range

- `config/filesystems.php:31-45`：`local` 盘根 `storage_path('app')`；`public` 盘根 `storage_path('app/public')`，`url=env('APP_URL').'/storage'`，`visibility=public`；`links` 定义 `public/storage => storage_path('app/public')`（`:72-74`）。Dockerfile 构建时执行 `rm -f public/storage && php artisan storage:link`（`Dockerfile:262-265`），`entrypoint.sh:3-38` 预创建 `videos/medias/images/emotes/comments/danmaku` 目录。
- `deploy/Caddyfile` 在两个 server 块（`http://` 与 `https://`）中都配置：
  ```caddy
  handle_path /storage/* {
      uri strip_prefix /storage
      root * ../public/storage/
      file_server
  }
  ```
  （`deploy/Caddyfile:15-18,39-42`）。`/storage/...` 由 **Caddy `file_server` 直接读取 `public/storage` 下文件**，不进入 Laravel/PHP，也不经过 `EnsureSsoAuthenticated`；Caddy `file_server` 原生支持 HTTP Range（`Accept-Ranges`/`206`/`416`，满足 `<video>` 拖动）。应用代码中**没有**自定义 Range 逻辑（`app/` 搜索无 `Content-Range`/Range 处理器），Go 重构若替换 Caddy 必须自行在静态文件处理器中实现同等 Range 语义（ArtPlayer/VideoView 依赖）。
- 子路径部署：`ApplyBasePathMiddleware` 把两个盘 URL 都改为 `"{base}/storage"`（`ApplyBasePathMiddleware.php:47-53`），因此模型生成根相对地址 `/mybili/storage/...`；nginx 剥前缀后 Caddy 仍看到 `/storage/...`。`FILESYSTEM_DISK` 默认 `local`（`.env.example:55`），本地适配器无显式 url 时 Laravel 默认生成 `/storage/{path}`（`vendor/.../FilesystemAdapter.php:758-780`）；`public` 盘默认 `APP_URL/storage`，但 base 非空时被中间件覆盖。


### 4.3 媒体 URL 与字段规则（视频 / 移动转码 / 音频 / 封面 / 表情 / 弹幕）

- **视频与移动端转码流**：
  - 下载落盘目录 `storage/app/public/videos`（`DownloadVideoService::$downloadFolder='videos'`，`app/Services/DownloadVideoService.php:11-65`）；`video_parts.video_download_path` / `mobile_download_path` 存**相对 `storage/app/public`** 的路径（下载用 `get_relative_path()`，`DownloadVideoPartFileAction.php:147`；转码用 `get_relative_path($targetPath)`，`TranscodeVideoJob.php:84-86`；规则见 `Helper.php:107-120`）。
  - 移动端转码文件命名：源文件同目录把扩展名替换为 `_mobile.mp4`（`TranscodeVideoJob.php:66-68`），成功后写 `mobile_download_path`。
  - `VideoPart` 追加字段（`app/Models/VideoPart.php:13-40`）：`video_download_url = video_download_path ? Storage::url(path) : null`；`mobile_url = (mobile_download_path && Storage::disk('public')->exists(mobile_download_path)) ? Storage::url(path) : null`（不存在文件则 null，前端降级原版）。
  - `GET /api/videos/{id}` 的 `video_parts` 不是完整 Eloquent 数组，而是 `VideoService::getAllPartsVideoForUser()` 组装（`app/Services/VideoManager/VideoService.php:180-210`）：
    - 普通视频每分 P：`{id: cid, part: page, url: video_download_url ?: null, mobile_url, title: part ?? "P{page}", downloaded: bool(video_download_path)}`；
    - 音频视频（`Video::type == 12`）：单条 `{id: sid, part: 1, url: audio_download_url, title: video.title, downloaded: bool(audio_download_path)}`（无 `mobile_url`）。
  - 前端选源：`VideoView.vue:570-576` 把 `part.url`/`part.mobile_url`/弹幕传给 `Player.switchVideo`；`Player.vue:71-84,133-138` 当屏幕 `<768px` 或移动 UA（含 iPadOS 触屏）且 `mobileUrl` 存在时优先用 `mobileUrl`，否则 `url`；播放器通过静态 URL（Caddy `/storage/...`）拉流。
  - 音频：`audio_parts.audio_download_path`；`AudioPart::getAudioDownloadUrlAttribute` 返回 `Storage::url(audio_download_path)`；删除时对以 `/storage/` 开头的历史路径做 `Str::after` 后 public 盘删除（`VideoService.php:296-305`）。
- **封面**：
  - 下载目录 `storage/app/public/images`（`DownloadImageService::getImagesDirIfNotExistCreate()`，`app/Services/DownloadImageService.php:117-124`）；`CoverService::downloadCover` 下载/优化（WebP 优先）后用 `get_relative_path($finalPath)` 存 `covers.path`（`app/Services/CoverService.php:38-82`）；`covers.filename` 唯一、`covers.url` 索引。
  - API 输出：`Cover::$appends=['image_url']`，`image_url = path ? Storage::url(path) : null`；模型 `cover_info` 是 `coverImage()->first()` 的 Cover 对象（完整列 `id,type,url,filename,path,mime_type,size,width,height,created_at,image_url`）；`LocalImagePrioritizerTrait::toArray()` 在 `coverImage` 预加载非空时把 `cover/face/avatar/pic` 替换为本地 `Storage::url(localCover->path)` 并移除 `coverImage`（`:34-60`）；`VideoService` 轻量列表输出 `cover_image_url = cover_path ? Storage::url(cover_path) : null` 并 unset `cover_path`（`:463-474`）。
  - 子路径：`Storage::url` 输出 `"{base}/storage/images/..."`（`tests/Feature/SsoBasePathUrlTest.php:204-217` 断言 Cover/VideoPart 带前缀）；前端 `Image.vue:40` 统一 `withBase()`，`helper.ts:9-14` 对历史相对文件名兜底拼 `/storage/images/{path}`。
- **评论图片 / 头像 / 表情包**：
  - `CommentImageService` 将图片存入 `storage/app/public/{folder}`：表情 `emotes/`、评论配图 `comments/`、头像 `avatars/`（`app/Services/CommentImageService.php:19-79,121-162`）；返回/存储相对路径 `/storage/emotes/...`、`/storage/comments/...`、`/storage/avatars/...`（双路径对象 `{webp,raw}`，原始文件名 `md5(url).{ext}`，优化器生成 `.webp`，动图可能单文件 `.gif`）。
  - `emotes` 表 `filename` 存 emotes 目录下文件名（如 `md5.webp`）；`EmoteResolver::toDualPaths()`：非 `.webp` → `webp=raw='/storage/emotes/{filename}'`；`.webp` → `webp='/storage/emotes/{base}.webp'`、`raw='/storage/emotes/{filename}'`（`EmoteResolver.php:95-109`）。`Comment::toArray()` 再把其中 `/storage/...` 经 `asset()` 变成最终浏览器地址（§2.5/§4.2）。
  - `Comment::toArray()` 头像若以 `/storage/` 开头转 `asset()`；`pictures`/`emotes` 同样转换；旧版完整映射 `{"[doge]":{"webp":...,"raw":...}}` 与新版 key 数组 `["[doge]"]` 均归一为完整映射（`Comment.php:50-112`）。


- **弹幕文件（`danmaku_files`）**：
  - 存储目录 `config('danmaku.path', storage_path('app/public/danmaku'))`（`config/danmaku.php:19`）；文件 `{cid}.json.gz`（`DanmakuFileStore.php:37-43`）；`danmaku_files.path` 为相对 `storage/app/public`（如 `danmaku/{cid}.json.gz`），`count` 为条数，`video_id` 供聚合。
  - 文件内容：gzip 的 JSON 数组，去重后元素 `{id: int|null, progress: int(ms), mode: int, color: int, content: string}`（`DanmakuFileStore::dedupe` `:214-235`）。
  - 读取 API：`GET /api/danmaku?id=<cid>`（query 参数名为 `id`，值实际是 `cid`）调用 `DanmakuService::getConvertedDanmaku($cid)`；内部 `DanmakuFileStore::merged($cid)` 合并文件 + 遗留 `danmaku` 行去重，再由 `DanmakuConverterService::convert` 转为播放器格式 `[{text,time(秒,3位小数),mode(0滚动/1顶部/2底部),color("#RRGGBB"),border:false,style:{}}]`（`app/Services/DanmakuConverterService.php:16-41`、`app/Services/VideoManager/DanmakuService.php:34-64`）。
  - 响应：`{code:0,data:[...]}`；`ETag = "\"<md5(cid|file.count|file.updated_at.timestamp|legacyCount)>\""`、`Cache-Control: public, max-age=60`；`If-None-Match` 相等返回 **304 无 body** 并带同响应头；缺 `id` 返回 HTTP 200 `{code:1,message:'CID 参数不能为空',data:[]}`（`VideoController.php:187-217`、`DanmakuService.php:52-81`；`tests/Feature/DanmakuApiCacheTest.php`）。转换结果缓存键 `danmaku:conv:{$cid}:{$etag}`，TTL 604800s（7 天）；ETag 变化即换键，无主动失效。
  - 详情 `danmaku_count` = `DanmakuService::getVideoDanmakuCount($video)`（`danmaku` 遗留行 + `danmaku_files.count`，按视频所有分 P cid，`DanmakuService.php:21-32`）；列表 `danmaku_count` 由 `danmaku_files` 按 `video_id` 子查询聚合（§2.2 第 25 行）。
  - 前端下载弹幕按钮（`VideoView.vue:471-482`）先调 `GET /api/danmaku?id=<cid>` 拿转换后数组，再本地按 `time` 排序生成 JSON 下载；**不是**直接访问 `danmaku_files.path` 静态文件。
- **静态访问权限边界**：`/storage/*` 由 Caddy 直接返回，不检查 `sso_ticket`；如需私有化媒体/图片，当前架构无法通过中间件实现（需改 Caddy/反代或改 Go 统一静态处理器；`tests/Feature/SsoBasePathUrlTest.php` 只约束 URL 前缀，不涉及鉴权）。


---

## 5. 全量 API 路由总表（按 4 份子文档归类）

> 路由清单来自 `routes/api.php`、`routes/web.php` 与 `php artisan route:list --json` 实测；`routes/api.php` 全部在 `api` 中间件组（含 §1.1 的 `ForceJsonResponse`/`ApplyBasePathMiddleware`/`EnsureSsoAuthenticated`），`routes/web.php` 在 `web` 组。以下按目标拆分的 4 份子文档归类（可据此拆分独立文件）：**01 收藏夹与订阅、02 视频与媒体、03 评论与弹幕、04 系统统计与维护工具**。

### 5.1 子文档 01：收藏夹与订阅

| Method | Path | Controller@Method | 关键约定（源） |
| --- | --- | --- | --- |
| GET | `/api/fav` | `FavController@index` | 返回统一收藏夹+订阅数组（`FavoriteService::getUnifiedContentList`）；字段 `id`（收藏夹正数、订阅为负数）、`type`(`favorite`/`subscription`)、`title`、`description`、`cover`、`media_count`、`created_at`(Unix 秒/null)、`updated_at`(Unix 秒/null)、`ctime`、`mtime`、`cover_info`(此处恒 null)、`sort_order`；排序 `sort_order asc` 后按 `abs(id) desc`（`FavoriteService.php:15-77`） |
| GET | `/api/fav/{fav}` | `FavController@show` | 正数收藏夹/负数订阅统一详情；含 `videos`（按 `fav_time desc` 或 `pubtime desc` 的轻量字段数组）；不存在返回 HTTP 200 `[]`；订阅详情额外 `subscription_type`（实际取的 `type`）、`mid`、`season_id`(schema 无此列→null)、`status`、`last_check_at`(Unix 秒)（`FavoriteService.php:85-163`、`FavController.php:41-56`） |
| POST | `/api/fav/reorder` | `FavController@reorder` | body `{ids: number[]}`：正数更新 `favorite_lists.sort_order`，负数更新 `subscriptions.sort_order=abs(id)`；`sort_order` 取数组下标（0 起）；返回 `{code:0,message:'success'}`；`ids` 非数组静默忽略（`FavController.php:75-92`） |
| GET | `/api/fav/{id}/videos` | `FavController@videos` | 正数收藏夹走 `getFavVideosLightweight`，负数订阅走 `getSubVideosLightweight(abs)`，0 返回 `[]`；返回轻量数组（`cover_image_url`、`upper_name`、`danmaku_count`、`pubtime/fav_time` 转 Unix 秒）；Redis 缓存 600s（键 `fav_videos:v2:{id}` / `sub_videos:{id}`）；SQL 过滤 `videos.deleted_at IS NULL`（`FavController.php:97-111`、`VideoService.php:369-474`） |
| GET | `/api/subscription` | `SubscriptionController@index` | 返回 Subscription 模型数组；每项追加 `cover_info`，并额外计算 `dominant_color`（仅 `type==='up'` 且有本地封面 path 时调 `ColorExtractionService::extractDominantColor`，否则 null；`SubscriptionController.php:19-43`）；`last_check_at` 经 cast 输出 `YYYY-MM-DD HH:MM` |
| POST | `/api/subscription` | `SubscriptionController@store` | body 原始 `type`、`url`（无 FormRequest 校验）；`SubscriptionService::addSubscription` 解析 b23.tv 短链、UP/合集/系列/收藏夹 URL 并创建/更新订阅、派发 `UpdateSubscriptionJob`；成功 `{message:'Subscription added successfully'}`；非法 URL 抛异常（默认 500）（`SubscriptionController.php:45-52`、`SubscriptionService.php:73-171`） |
| GET | `/api/subscription/{subscription}` | `SubscriptionController@show` | 返回订阅模型 + eager `videos`（仅 select `videos.id,title,cover,pubtime,frozen,page,video_downloaded_num,audio_downloaded_num,bvid,duration,invalid,view`，按 `pubtime desc`）；不存在 404 `{message:'Subscription not found'}`（`SubscriptionController.php:80-99`） |
| PUT/PATCH | `/api/subscription/{subscription}` | `SubscriptionController@update` | `$request->all()` 直接 `fill()`（受 `$fillable` 限制）+ `save()`，返回订阅模型；不存在 404 `{message:'Subscription not found'}`；`setting_read_only` 时 403（`SubscriptionController.php:54-65`、`SubscriptionService.php:190-195`） |
| DELETE | `/api/subscription/{subscription}` | `SubscriptionController@destroy` | 删除订阅：遍历其视频，未被任何收藏夹/其他订阅引用的视频调用 `deleteVideos($removeIds)`（默认 permanent=true 永久清理）；删除 `subscription_videos`、解除封面多态关联、删除订阅；返回 `{message:'Subscription deleted successfully'}`；不存在 404；只读时 403（`SubscriptionController.php:67-78`、`SubscriptionService.php:22-67`） |

### 5.2 子文档 02：视频与媒体

| Method | Path | Controller@Method | 关键约定（源） |
| --- | --- | --- | --- |
| GET | `/api/videos` | `VideoController@index` | query 校验：`query` 可空字符串；`page` min1 默认 1；`status`（`valid`/`invalid`/`frozen`）；`downloaded`（`yes`/`no` 对应 `video_downloaded_num > 0`/`=0`）；`multi_part`（`yes`/`no`）；`fav_id`（正收藏夹/负订阅，按关联过滤）；`page_size` min1（默认 30）；`sort in view,danmaku,duration,pubtime,favtime`；`order in asc,desc` 默认 desc。响应 `{stat:{count,downloaded,invalid,valid,frozen}, list:[Video...]}`；`query` 匹配规则：`bv` 开头按 bvid、纯数字按 id、否则 title LIKE %...%；默认无排序（自然顺序），`sort` 才排序（danmaku 用 `danmaku_files` 子查询 SUM）（`VideoController.php:25-55`、`VideoService.php:77-178`） |
| GET | `/api/videos/{id}` | `VideoController@show` | 视频详情：`getVideoInfo(id,true)` 加载 parts，再 load `favorite,subscriptions,upper,audioPart`；附加 `video_parts`（见 §4.3 自定义结构）与 `danmaku_count`；返回 Video JSON；不存在 `abort(404)`（`VideoController.php:94-105`） |
| DELETE | `/api/videos/{id}` | `VideoController@destroy` | body（JSON）可选 `extend_ids: int[]`、`permanent: bool`（默认 true）、`requeue: bool`（默认 false）；成功 `{code:0,message:'Video deleted successfully',deleted_ids:[...]}`；无删除 `{code:1,message:'Video deletion failed'}`（均 200）；`setting_read_only` 403（`VideoController.php:57-92`、`VideoService.php:241-371`） |
| GET | `/api/videos/{id}/tags` | `VideoController@tags` | `Video::select('id','tags')->find`；存在 `{code:0,data: tags??[]}`；不存在 HTTP200 `{code:404,message:'Video not found'}`（`VideoController.php:301-315`） |
| GET | `/api/progress` | `VideoController@progress` | 无 `limit`：`{data:[...全量 v2 缓存],stat}`；有 `limit`：`limit` 夹紧 1..5000、`offset` max0，返回 `{data:[分片],stat,offset,limit,total,has_more}`；data 来自 Redis `video_list:v2` 分块（500/块，TTL 86400）；每项字段：`id,title,bvid,pubtime,fav_time,page,video_downloaded_num,audio_downloaded_num,frozen,invalid,cover,created_at,duration,view,cover_image_url`（`VideoController.php:107-135`、`VideoService.php:476-617`、`tests/Feature/ProgressApiChunkTest.php`） |
| POST | `/api/videos/{id}/update-stats` | `VideoController@updateStats` | 加载 Video；不存在 HTTP200 `{code:404,message:'Video not found'}`；成功派发 `PullVideoInfoJob($video->bvid)` 到 `fast` 队列，返回 `{code:0,message:'数据更新任务已优先插队执行'}`；异常 HTTP200 `{code:500,message:'任务投递失败: ...'}`（`VideoController.php:361-379`） |


### 5.3 子文档 03：评论与弹幕

| Method | Path | Controller@Method | 关键约定（源） |
| --- | --- | --- | --- |
| GET | `/api/danmaku` | `VideoController@danmaku` | query `id` = 分 P `cid`；返回 `{code:0,data:[{text,time,mode,color,border,style}]}` + `ETag`/`Cache-Control`；`If-None-Match` 命中 304；缺 id 返回 HTTP200 `{code:1,message:'CID 参数不能为空',data:[]}`（`VideoController.php:187-217`、`DanmakuConverterService.php`、`DanmakuService.php`） |
| GET | `/api/videos/{id}/comments` | `VideoController@comments` | query `per_page` 默认 20（未校验）；只查 `root=0` 主评论；`withCount('replies')` + `with('commentUser')`；按 `is_top desc, like desc`；`paginate($perPage)` 返回 §1.5 分页结构；每条主评论手动 `setRelation('replies', ...)` 取高赞前 5 条子评论；表情包批量预热 `EmoteResolver`（`VideoController.php:220-260`） |
| GET | `/api/comments/{rootId}/replies` | `VideoController@replies` | query `per_page` 默认 10（未校验）；`Comment::where('root',$rootId)->with('commentUser')->orderBy('like','desc')->paginate($perPage)`；返回标准分页结构（`VideoController.php:263-276`） |
| POST | `/api/videos/{id}/danmaku/refresh` | `VideoController@refreshDanmaku` | 加载 `parts`（按 page 排序）；不存在 404；`Video::isAudio()`（`type==12`）返回 HTTP200 `{code:1,message:'音频稿件不支持分 P 弹幕同步',parts_queued:0}`；无分 P 返回 `{code:1,message:'暂无可更新的分 P',parts_queued:0}`；否则每个 part `DownloadDanmakuJob::dispatch($part)->delay(now()->addMinutes($index))`（第 N 个延迟 N 分钟），返回 `{code:0,message:'弹幕更新任务已加入队列',parts_queued:count}`；只读时 403（`VideoController.php:140-177`） |
| POST | `/api/videos/{id}/update-danmaku` | `VideoController@updateDanmaku` | 加载 `parts`；不存在 HTTP200 `{code:404,message:'Video not found'}`；每个 part 派发 `DownloadDanmakuJob` 到 `fast` 队列；成功 `{code:0,message:'弹幕更新任务已优先插队执行'}`；异常 `{code:500,message:'任务投递失败: ...'}`（HTTP200）（`VideoController.php:320-339`） |
| POST | `/api/videos/{id}/update-comments` | `VideoController@updateComments` | 加载 Video；不存在 HTTP200 `{code:404,...}`；派发 `DownloadCommentsJob($video)` 到 `fast` 队列；成功 `{code:0,message:'评论更新任务已优先插队执行'}`；异常 `{code:500,...}`（HTTP200）（`VideoController.php:344-359`） |

### 5.4 子文档 04：系统统计与维护工具

#### 5.4.1 Cookie 与设置

| Method | Path | Controller@Method | 关键约定（源） |
| --- | --- | --- | --- |
| GET | `/api/cookie/exist` | `CookieController@checkFileExist` | `{exist: bool}`（`settings.cookies_content` 非空即 true）（`CookieController.php:51-56`） |
| GET | `/api/cookie/status` | `CookieController@checkCookieValid` | `{logged: bool}`（解析 `cookies_content` 后 `BilibiliService::checkCookieExpired`）（`CookieController.php:58-65`） |
| POST | `/api/cookie/upload` | `CookieController@uploadCookieFile` | multipart 字段 `file`；仅 `getMimeType()==='text/plain'` 接受，写入 `settings.cookies_content`（JSON 字符串）；随后校验 Cookie 有效性；有效则清除过期通知并 `dispatch(new UpdateFavListJob())`；成功 `{success:true,valid:bool}`；缺文件/非 text/plain `abort(400)`；只读 403；允许 API Key（§1.2.5）（`CookieController.php:21-49`） |
| GET | `/api/settings` | `SettingsController@getSettings` | 返回 §3.2 预设合并对象（不含 cookies_content/installed_datetime）（`SettingsController.php:17-99`） |
| POST | `/api/settings` | `SettingsController@saveSettings` | JSON body 字段/校验见 §3.7；成功 `{message:'Settings saved successfully'}`；校验失败 422；只读 403（`SettingsController.php:136-220`） |
| GET | `/api/settings/security/status` | `SettingsController@securityStatus` | `{password_login_enabled:bool, sso_enabled:bool}`（`SettingsController.php:246-252`） |
| POST | `/api/settings/password-login` | `SettingsController@changePasswordLogin` | 功能未开启 404；同 IP 每分钟 5 次（`password-login-change:{ip}`），超限 429 `{message:'尝试过于频繁，请稍后再试'}` + `Retry-After`；校验 `current_password` required、`new_password`（required / min:8 / max:128 / confirmed，需 `new_password_confirmation`）；当前密码错误 422 `{message:'当前密码不正确'}`；成功 `{message:'密码已修改，其他登录会话已失效'}`（`SettingsController.php:296-322`） |
| GET | `/api/settings/api-key` | `SettingsController@getApiKey` | `sso.enabled` 或 `password_login.enabled` 为假时 404；否则 `{api_key,file}`（首次自动生成）（`SettingsController.php:260-270`） |
| POST | `/api/settings/api-key/rotate` | `SettingsController@rotateApiKey` | 同上 404 条件；返回 `{api_key,file}`，旧密钥立即失效（`SettingsController.php:275-285`） |
| POST | `/api/settings/test-telegram` | `SettingsController@testTelegramConnection` | 校验 `telegram_bot_token` required string、`telegram_chat_id` required string、`telegram_bot_api_url` nullable string；返回 `{message:'Telegram connection test successful', result:bool}`（`SettingsController.php:222-237`、`TelegramBotService.php:255-300`） |
| POST | `/api/settings/test-mail` | `SettingsController@testMailConnection` | 同步发送测试邮件；成功 `{code:0,message:'测试邮件已发送，请检查收件箱'}`；失败 HTTP200 `{code:1,message:'发送失败：...'}`（`SettingsController.php:122-134`） |
| GET | `/api/system/scheduled-tasks` | `SettingsController@scheduledTasks` | 注册表元数据 `{frequencies:[...],tasks:[{key,name,description,default:{frequency,time},current:{enabled,frequency,time}}]}`（`SettingsController.php:108-114`、`ScheduleConfigService.php:174-191`） |


#### 5.4.2 系统统计、日志、维护工具

| Method | Path | Controller@Method | 关键约定（源） |
| --- | --- | --- | --- |
| GET | `/api/system/info` | `SystemController@getSystemInfo` | `SystemService::getSystemInfo()`：`app_version,php_version,php_sapi,php_cli_version,laravel_version,database_version,timezone,time_now,database_usage:{favorite_lists,videos,video_parts,danmaku,comments,emotes,db_size},media_usage:{videos_size,images_size}`；usage 计数来自 Cache（非实时 count）；`db_size` 用 `PRAGMA page_count * page_size` 实时算（`app/Services/SystemService.php:12-86`；`tests/Feature/SystemInfoAccuracyTest.php`） |
| GET | `/api/system/logs` | `SystemController@logs` | query `type=laravel`（默认）或 `supervisor`；只支持 `storage/logs/laravel.log` 与 `/var/log/supervisord.log`；用 `tail -n 1000`；返回 `{data:"<日志文本>"}`；文件不存在也 HTTP200 `{data:"No logs found for [type] at path: ..."}`（`SystemController.php:24-45`） |
| POST | `/api/system/logs/clear` | `SystemController@clearLogs` | body `{type:'laravel' 或 'supervisor'}` 默认 laravel；文件存在则截断；成功 `{success:true,message:'日志已清空'}`；文件不存在 HTTP404 `{success:false,message:'日志文件不存在'}`；异常 HTTP500 `{success:false,message:'清空失败: ...'}`（`SystemController.php:50-70`） |
| GET | `/api/system/queue-stats` | `SystemController@queueStats` | query `queue` 默认 `default`；读取 Redis 列表 `queues:{queue}`：`LLEN` 总量 + 前 500 条统计 `displayName` 短类名计数；返回 `{data:[{name,count}],queue_total,sampled}`；失败 HTTP500 `{error:...}`（`SystemController.php:76-129`） |
| GET | `/api/system/maintenance/metadata` | `SystemController@getMaintenanceMetadata` | 返回 `{success:true,data:{favs:[{id,name}],subs:[{id,name}],queues:[...]}}`；favs 来自 `FavoriteList::all()`（`name=title ?? name ?? 'Unknown'`），subs 来自 `Subscription::all()`（`name ?? title ?? 'Unknown'`），queues 为 Horizon 配置队列 + 固定基础队列 `default,fast,slow,comments,comments-batch,transcode` 去重；异常 HTTP500 `{success:false,message}`（`SystemController.php:139-183`） |
| POST | `/api/system/maintenance/run-command` | `SystemController@runMaintenanceCommand` | body `command` + 命令参数；`set_time_limit(0)`；命令白名单分支（`SystemController.php:197-315`）：`sync-fav-list`、`sync-target`（`type=fav` 用 `--fav-videos` 否则 `--subscriptions`，可带 `favId`→`--fav`、`page1`→`--fav-page=1`）、`sync-all-favs`、`sync-all-subs`、`scan-cover`（`target`）、`make-readable`、`transcode-all`、`download-comments`、`download-tags`、`download-danmaku`、`update-stats`、`clear-queue`（`queue==='all'` → `queue:flush`，否则队列名必须匹配 `/^[a-zA-Z0-9_-]+$/` 后 `horizon:clear --queue=...`）、`calc-stats`、`danmaku-migrate`（`limit` 默认 200）、`comments-backfill`、`comments-reclaim`（`vacuum` bool）、`db-vacuum`、`cleanup-orphans`（`force` bool）。成功 `{success:true,message:'命令 [x] 触发成功，请查看日志关注进度。'}`；未知命令 HTTP400 `{success:false,message:'未知命令'}`；异常 HTTP500 `{success:false,message:'执行失败: ...'}`（同步 `Artisan::call`，可能请求超时但后台继续） |
| GET | `/api/system/media-usage` | `SystemController@getMediaUsage` | **当前代码调用 `SystemService::getMediaUsage()`，但该方法不存在于 `app/Services/SystemService.php`（仅 107 行，仅 `getSystemInfo`/私有方法）→ 运行时报错/500**；`resources/js/api/system.ts:27-29` 有封装但页面未调用。Go 重构需先与产品确认期望返回结构；现有 `getSystemInfo().media_usage` 仅提供 `{videos_size,images_size}` 格式化字符串（`SystemService.php:37-40`），统计缓存由 `CalculateSystemStats` 命令生成（`app/Console/Commands/CalculateSystemStats.php`） |

#### 5.4.3 下载队列

| Method | Path | Controller@Method | 关键约定（源） |
| --- | --- | --- | --- |
| GET | `/api/download-queue` | `DownloadQueueController@index` | query `status` 默认 `pending,running`（逗号分隔）；`page` 默认 1；`per_page` 默认 30；排序 `CASE status WHEN running 0 WHEN pending 1 ELSE 2 END`, `priority desc`, `id desc`；返回 `{list:[{id,type,video_id,video_part_id,status,priority,error_msg,scheduled_at,completed_at,created_at,video_title,video_cover,video_bvid,video_type}],total,stat}`；`video_cover` 取 `video?->cover_info`（`DownloadQueueController.php:17-58`） |
| GET | `/api/download-queue/stat` | `DownloadQueueController@stat` | 返回 `{pending,running,done,failed,cancelled}` 各状态计数（`DownloadQueueService::getStat`，`DownloadQueueController.php:91-94`、`DownloadQueueService.php:322-335`） |
| POST | `/api/download-queue/{id}/cancel` | `DownloadQueueController@cancel` | 仅 pending 可取消；返回 `{success:bool}`（不存在或非 pending 为 false，HTTP200）（`DownloadQueueController.php:63-66`、`DownloadQueueService.php:249-258`） |
| POST | `/api/download-queue/{id}/retry` | `DownloadQueueController@retry` | 仅 failed/cancelled 可重试，重置 `status=pending,retry_count=0,error_msg=null,scheduled_at=null,completed_at=null`；返回 `{success:bool}`（`DownloadQueueController.php:72-76`、`DownloadQueueService.php:263-278`） |
| POST | `/api/download-queue/{id}/priority` | `DownloadQueueController@priority` | body JSON `{priority:int}` 校验 `required / integer / min:0 / max:9999`；返回 `{success:bool}`（`DownloadQueueController.php:81-86`） |


### 5.5 非 `/api` 路由（认证 / 登录页 / SPA / 健康检查）

> 源：`routes/web.php`、`bootstrap/app.php:12`、`php artisan route:list --json`。均属于 `web` 中间件组（`/up` 为 Laravel 健康检查路由）。

| Method | Path | 处理者 | 关键约定（源） |
| --- | --- | --- | --- |
| GET | `/auth/sso/redirect` | `SsoController@redirect` | 302 authentik authorize；缺 client_id 500（§1.2.2） |
| GET | `/auth/sso/callback` | `SsoController@callback` | code 换 token → userinfo → 签发 `sso_ticket` → 302 intended；state 失败 400，token/userinfo 失败 502 |
| GET | `/auth/sso/logout` | `SsoController@logout` | 302 authentik end_session + 清除 `sso_ticket` |
| GET | `/auth/login` | `PasswordLoginController@show` | 功能关闭 404；开启渲染 `auth.password-login` Blade（含 `@csrf`） |
| POST | `/auth/login` | `PasswordLoginController@login` | form-urlencoded（`password`，含 `_token` CSRF）；成功 302 intended + 设置 `sso_ticket`；失败 302 `?error=1`；限流 5/min/IP |
| GET | `/auth/logout` | `PasswordLoginController@logout` | 功能关闭 404；清除 `sso_ticket` 并 302 `/auth/login` |
| GET | `/auth/local` | `LocalLoginController@show` | 无 `?local=true` 404；带参渲染 `auth.local-login`（含 `@csrf`） |
| POST | `/auth/local` | `LocalLoginController@login` | form-urlencoded（`password`，含 `_token`）；成功签发 `sub=local` 票据 302 intended；失败 302 `/auth/local?local=true&error=1`；限流 5/min/IP |
| GET | `/` | `routes/web.php` Closure | 带 `?local=true` 时渲染本地登录页（`LocalLoginController@show`）；否则返回 `view('welcome')` |
| GET | `/{any}` | `routes/web.php` Closure | SPA catch-all：返回 `view('welcome')`（`where any .*`，位于 auth 路由之后） |
| POST | `/{any}` | `routes/web.php` Closure | 302 重定向到 `/{any}`（GET），兼容表单/URL 误用；`where any .*` |
| GET/HEAD | `/up` | Laravel health Closure | 应用健康检查（`bootstrap/app.php:12`），无 JSON body；Go 需保留（容器/探针可能依赖） |

> 另有 Laravel Horizon 自带路由 `/horizon/*`（`php artisan route:list` 可见，vendor 注册，`web` + `Horizon\Http\Middleware\Authenticate`），不属于 `routes/*.php` 业务契约；前端页面未调用（`resources/js` 无 `/horizon` 请求）。


---

## 6. 前端强依赖的隐式约定（`resources/js/` 审计）

### 6.1 全局封装与请求拦截

- **唯一全局请求拦截**：`resources/js/lib/url.ts` 的 `installBasePath()` 由 `main.ts:3-6` 在 Vue 挂载前调用：
  - 读取 `window.__MYBILI_BASE__`（`welcome.blade.php:8-10` 注入），`BASE = String(raw).replace(/\/+$/,'')`；根部署为空串时 `installBasePath()` **直接 return，不 patch 任何东西**（`:61-65`）。
  - `withBase(path)`：跳过空串、协议相对 `//host`、带 scheme 的绝对地址（`http:`/`data:`/`blob:` 等）、已带前缀的幂等路径；其余补 `BASE + '/' + path`（`:26-35`）。
  - `apiUrl(url)`：对绝对 `http(s)://` URL 用 `new URL` 取 `pathname+search+hash` 后再 `withBase`（解决分页 `next_page_url` 绝对地址在剥前缀部署丢前缀问题）；相对路径直接 `withBase`（`:41-52`）。
  - `window.fetch` 仅当 `input` 为 string 时经 `apiUrl`（Request/URL 对象不处理）；`axios.interceptors.request` 对所有 `config.url` 做 `apiUrl`（不用 `baseURL`，防止绝对分页 URL 二次拼接；`:67-82`）。
  - `router.ts:36` 使用 `createWebHistory(BASE || undefined)`；`Image.vue:40` 用 `withBase(originalSrc ?? src)`；`helper.ts:9-14` 历史相对图片路径补 `/storage/images/`。
- **请求头**：没有全局 Axios/Fetch 请求头注入、没有全局 Authorization/API Key 注入、没有全局响应拦截器。同源 Cookie 默认随 fetch/axios 请求发送（`sso_ticket` 由浏览器自动携带，前端不读取该 cookie）。
- **各 API 文件显式设置的请求头**（逐文件核对）：
  - `resources/js/api/video.ts`：`getVideoList` GET 显式 `Content-Type: application/json`；`deleteVideo` DELETE 显式 `Content-Type: application/json` + JSON body `{extend_ids,permanent,requeue}`；`refreshVideoDanmaku` POST 显式 `Content-Type: application/json` + `Accept: application/json`；`update-danmaku/update-comments/update-stats` POST 仅 `Content-Type: application/json`（无 body）；`getVideoDanmaku/getVideoInfo/getVideoTags` GET 不设头。
  - `resources/js/api/settings.ts`：`saveSettings` POST JSON + `Content-Type: application/json`；`testTelegramConnection` POST JSON + Content-Type；`testMailConnection` POST JSON `{}` + Content-Type；`changePasswordLogin` POST JSON + Content-Type；`rotateApiKey` POST `{}` + Content-Type；GET 不设头。
  - `resources/js/api/system.ts`：`clearSystemLogs` POST JSON `{type}` + `Content-Type: application/json` + `Accept: application/json`；GET 不设头。
  - `resources/js/api/downloadQueue.ts`：`setQueuePriority` POST JSON `{priority}` + `Content-Type: application/json`；cancel/retry POST 无 body/无头；GET 无头。
  - `resources/js/pages/CookieView.vue:59-66`：`POST /api/cookie/upload` 使用 `FormData` 字段 `file`，**不手动设 Content-Type**（浏览器自动 `multipart/form-data; boundary=...`）。
  - `resources/js/pages/LogView.vue:378-386`：`run-command` POST JSON + `Content-Type: application/json` + `Accept: application/json`；`fetchMetadata` GET 无头。
  - `resources/js/api/fav.ts`：`getFavList/getFavDetail/getFavVideos` 用 fetch 无头；`reorderFavs` 用 `axios.post('/api/fav/reorder',{ids})`（axios 自动 JSON Content-Type）。
  - `resources/js/api/subscription.ts`：**注意实际代码**：`createNewSubscription` 与 `updateSubscription` 的 POST/PUT 使用 `JSON.stringify(data)` 但**没有设置 Content-Type**（浏览器按 `text/plain;charset=UTF-8` 发送）；`removeSubscription` DELETE 无 body/头；GET 无头。Go 若在「前端零修改」约束下兼容前端，需接受无 JSON Content-Type 的裸 JSON body（或保持 Laravel 当前行为）。
  - `resources/js/api/upper.ts` / `cover.ts`：仅 TS 类型定义，无请求。
- **分页 URL 特殊处理**：`VideoComments.vue:67-68` 直接 `axios.get(nextPageUrl.value)`，依赖全局 axios `apiUrl` 把绝对 `http://host/api/videos/1/comments?page=2` 转成带 base 的 `/api/videos/1/comments?page=2`；Go 返回 `next_page_url` 的 host 可保持与 Laravel 一致（前端会剥离 origin）。


### 6.2 错误处理与特殊状态码（无全局拦截）

- **没有全局错误拦截器**：`resources/js/lib/url.ts` 只注册了 axios **request** 拦截器；没有 axios response interceptor，没有对 401/403/422/429/500 的统一跳转或 toast。`sso_redirect`/`login_redirect` 字段在 `resources/js` 中**无任何读取**（全局搜索仅后端控制器/文档出现）；SPA 页面鉴权主要依赖服务端 web 路由 302（刷新/进入页面时），API 401 在已加载页面上的处理未实现（Go 重构若保持前端零修改，需保留 web 302 行为；不要把页面入口改成 401 JSON）。
- **各文件显式状态/错误处理**：

| 文件/函数 | 处理方式（源） |
| --- | --- |
| `api/settings.ts` `saveSettings` | 检查 `!res.ok` → `await res.json()` → `console.error(data)`，构造 `Error(data.message ?? 'Failed to save settings')` 并挂 `err.errors = data.errors`（供 422 字段错误展示）；`SettingsView.vue:1143-1156` 读取 `err.errors` 展开提示，否则显示 `err.message` |
| `api/settings.ts` `changePasswordLogin` | `res.json()` 后若 `!res.ok` 抛 `Error(data.message ?? 'Failed to change password')` 并挂 `err.errors`；成功返回 data；`SettingsView.vue:1015-1035` 本地校验必填/最小 8 位/两次一致后调用，失败显示 `detail` |
| `api/settings.ts` `rotateApiKey` | `res.json()` 后若 `!res.ok` 抛 `Error(data.message ?? 'Failed to rotate API key')`；成功返回 data |
| `api/settings.ts` 其他 GET / testTelegram / testMail | 直接 `.then(res => res.json())`，**不检查 `res.ok`**；`SettingsView.vue:1094-1105` 邮件测试按 `res?.code !== 0` 判定失败；Telegram 测试按 `response.result === true` 判定成功，否则失败；`getSecurityStatus` `.catch(()=>{})` 失败按未开启隐藏安全分组（`:1183-1191`）；`getApiKey` 失败在 `SettingsView.vue:1043-1051` catch 显示 apiKeyLoadFailed；`getSettings`/`getScheduledTasks`/`getFavList` 无 catch |
| `api/subscription.ts` `createNewSubscription` | 检查 `!response.ok` → `await response.json()` → `throw new Error(error.message)`；外层 catch 再 throw；`Subscription.vue:236-247` catch 后 `alert(createSubscriptionFailed)`。`updateSubscription`/`removeSubscription`/`getSubscriptionDetail`/`getSubscriptionList` 不检查 `res.ok`；页面 catch console/alert（`Subscription.vue:258-330`、`SubscriptionVideo.vue:118`） |
| `api/video.ts` | 所有方法都不检查 `res.ok`；`getVideoDanmaku` 返回 `data.data`（即使 `code:1` 时 data 为 [] 也安全）；`getVideoTags` 返回 `data.data || []`；`deleteVideo` 返回 json 给调用方检查 `res.code === 0`；`VideoView.vue:508-548` 更新操作按 `res && res.code === 0` 判定成功，否则展示 `res.message`；`VideoView.vue:830-845` 删除按 `res.code === 0`；`VideoManagement.vue:364-372` 删除不检查返回 code（仅 catch 网络错误） |
| `api/downloadQueue.ts` | 不检查 `res.ok`；`DownloadQueueView.vue:295-340` 按 `res.success` 更新本地状态；列表自动刷新 `getQueueList(...).catch(()=>null)` 失败静默 |

| `api/system.ts` + `LogView.vue` | 不检查 `res.ok`；`LogView.vue:295-302` 日志按 `res.data?.data` 或 `res.data` 或 `res` 容错取值；`:279-294` 队列统计同时兼容 `res.data` 为数组或嵌套 `{data:[...]}`（`res.data?.data`），并兼容 `res.queue_total`/`res.data.queue_total`、`res.sampled`/`res.data.sampled`；`:260-273` 清空日志调用 `clearSystemLogs` 后不检查 `success` 直接提示并延迟刷新（HTTP404/500 也不会抛，因不检查 `res.ok`）；`:352-365` maintenance metadata 按 `json.success` 取 `json.data.favs/subs/queues`；`:378-395` run-command 按 `data.success` 判断，否则 `alert('执行失败: '+data.message)`；网络异常仅 console |
| `api/fav.ts` + 页面 | 不检查 `res.ok`；`FavlistView.vue:415-416` `getFavDetail/getFavVideos` 直接赋值无 catch；`Home.vue:74-76,111` `getFavList` 直接赋值、`reorderFavs` await（失败未捕获）；`FavlistView.vue:192` 本地过滤 `invalid === 1`（仅未开启 showInvalid 时） |
| `CookieView.vue` | `/api/cookie/exist`、`/api/cookie/status` 检查 `rsp.ok` 后才 `rsp.json()` 并读 `data.exist` / `data.logged`；upload 不检查响应、不处理 400/403，完成后无条件重新 checkFile/checkValid |
| `ProgressView.vue` | 分块循环 `if (!rsp.ok) break`；读 `jsonData.data/jsonData.stat/jsonData.total ?? videoList.length`；`limit` 固定 3000，`offset += 3000` 直到 `offset >= total`；不使用 `has_more`（但后端返回） |
| `VideoComments.vue` / `VideoCommentItem.vue` | axios GET 失败 catch console（不弹错）；分页字段依赖 `data`/`total`/`next_page_url`；回复分页用 axios `params:{page,per_page}` |
| `VideoView.vue` | `getVideoInfo` `.then(data => if (data) videoInfo.value=data)`，**不检查 HTTP 状态**（404 时 fetch 仍 resolve，存在把 Laravel JSON 错误体 `{message}` 当 data 处理的风险）；tags 获取失败 console；播放分 P 依赖 `video_parts[0].id` 与 `getVideoDanmaku(cid)`；`deleteVideo` 的 `permanent`/`requeue` 选项来自页面复选框 |
| `SettingsView.vue` | 保存 payload 完整字段见 `:1113-1140`；退出用 `window.location.href = withBase('/auth/logout')`；API key 获取/轮换按上述；修改密码前本地校验，确认密码字段名 `new_password_confirmation`（`api/settings.ts:62-71`，匹配后端 `confirmed` 规则） |
| `Image.vue` / `ImageDirect.vue` | 图片懒加载 IntersectionObserver；`withBase()` 处理相对/绝对地址；无 `onerror` 兜底（失败保留占位图/默认 data GIF；页面显式 fallback 多为 `/assets/images/notfound.webp`） |


### 6.3 前端页面实际读取的 API 字段（兼容性最小集）

- **首页 `Home.vue`**：`GET /api/fav` 每项读 `id`（正/负决定跳 `/fav/{id}` 或 `/subscription/{abs(id)}`）、`title`、`cover`、`ctime`、`mtime`、`media_count`；`image(path)` 对非 http 路径拼 `/storage/images/{path}` 再 `withBase`。
- **收藏夹页 `FavlistView.vue`**：`GET /api/fav/{id}` 的 `title/cover/cover_info` 等；`GET /api/fav/{id}/videos` 每项读 `id,title,bvid,cover,cover_image_url,pubtime,fav_time,page,video_downloaded_num,audio_downloaded_num,frozen,invalid,duration,view,upper_id,upper_name,danmaku_count`；默认过滤 `invalid===1`（可切换显示）。
- **订阅页 `Subscription.vue`**：`GET /api/subscription` 每项读 `id,type(up/favorite/series/seasons),name,description,cover,cover_info.image_url,status(1/0),total,last_check_at,videos` 等；`toggleStatus` 调用 `PUT /api/subscription/{id}` body `{status}`；创建用 `{type,url}` 并提交后无论成功失败都刷新列表（`Subscription.vue:236-250`）。
- **订阅详情 `SubscriptionVideo.vue`**：`GET /api/subscription/{id}` 的 `videos` 列表（字段同 `SubscriptionController@show` select）。
- **视频管理 `VideoManagement.vue`**：`GET /api/videos` 的 `stat` 和 `list`；表格读 `id,title,bvid,cover/cover_info,invalid,view,fav_time` 等；删除调用 `DELETE /api/videos/{id}` 可带 `extend_ids`。
- **视频详情 `VideoView.vue`**：`GET /api/videos/{id}` 读 `id,bvid,title,cover,cover_info,type,tags,upper_id,upper,view,duration,pubtime,fav_time,video_parts,danmaku_count,favorite,subscriptions,audioPart`；`video_parts[]` 读 `id,part,url,mobile_url,title,downloaded`；`GET /api/videos/{id}/tags` 返回数组替换 `videoInfo.tags`；`GET /api/danmaku?id=<cid>` 返回 `{code,data}`；`POST update-*` 读 `{code,message}`；`DELETE` 读 `{code,message}`。
- **进度页 `ProgressView.vue`**：分页 fetch 读 `{data,stat,total}`；筛选 `valid/invalid/frozen` 本地过滤；进度条用 `stat.count/downloaded/invalid/valid/frozen`。
- **设置页 `SettingsView.vue`**：`GET /api/settings` 读 §3.2 字段；保存完整 payload（含 `scheduled_tasks`、`comment_download_config`、`transcode_config`、`mail_config`）；`GET /api/system/scheduled-tasks` 读 `frequencies`、`tasks[].{key,name,description,default,current}`；`GET /api/settings/security/status` 读两个布尔；`GET /api/settings/api-key` 读 `api_key,file`；`POST settings/test-telegram` 读 `result`；`POST settings/test-mail` 读 `code,message`。
- **系统日志页 `LogView.vue`**：`GET /api/system/logs?type=laravel|supervisor` 读 `res.data`；`GET /api/system/queue-stats?queue=` 读 `data/queue_total/sampled`（兼容旧嵌套）；`POST /api/system/logs/clear`；`GET /api/system/maintenance/metadata` 读 `json.success/json.data.{favs,subs,queues}`；`POST /api/system/maintenance/run-command` 读 `data.success/data.message`。
- **关于页 `About.vue`**：`GET /api/system/info` 读 `app_version,php_version,php_sapi,php_cli_version,laravel_version,database_version,timezone,time_now,database_usage.{favorite_lists,videos,video_parts,emotes,comments,danmaku,db_size},media_usage.{videos_size,images_size}`（`resources/js/pages/About.vue:52-84,116-140`）。
- **Cookie 页 `CookieView.vue`**：`GET /api/cookie/exist` 读 `exist`；`GET /api/cookie/status` 读 `logged`；`POST /api/cookie/upload` 提交 `FormData('file')`。
- **评论组件 `VideoComments.vue` / `VideoCommentItem.vue`**：见 §1.5、§2.5；字段读取无 `member` 时回落 `'用户'`（`VideoCommentItem.vue:58` 中 `reply.member?.uname`，后端目前未返回 `member`）。

---

## 7. 审计结论与已确认决策（供 Go 实现对齐）

1. **`GET /api/system/media-usage`**：当前 PHP 代码为坏路由（§5.4.2），前端未实际调用。**Go 决策（已确认）：移除该路由，不实现。**
2. **排除规则 `120min` / `custom_size` 单位**：当前校验与消费不一致（§0-9、§3.2）。**Go 决策（已确认）：修复——`120min` 按 7200 秒排除；`size_exclude.custom_size` 按 MB 解释并接入过滤链；`name_exclude` 提前到入队前检查。**
3. **`comment_download_config` 未保存时的调度默认值差异**：API 展示 `incremental=20`，调度器原始读取时未传 `--incremental`（§3.4）。**Go 决策（已确认）：统一默认值——未保存时按 API 预设（含 `incremental=20`、`auto_update=true`、`percent=3`）执行并传 `--incremental=20`；轮询中 `incremental=0/空` 时改用自适应（传 null，不再传 `localCount+0`）。**
4. **`FavoriteService` / `SubscriptionService` 旧字段读取**：`favorite_lists` 的 `intro/fid/mid`、`subscriptions` 的 `season_id/upper_id` 不在真实 schema；Go 只能按真实列建表，API 兼容字段按现实际空值/null 返回。
5. **`/storage/*` 公开直出**：当前 Caddy 无鉴权；若 Go 统一处理静态文件，需同时实现 Range、`base_path` 前缀一致性以及是否延续公开访问策略（现有契约未鉴权）。**Go 决策（已确认）：保持不鉴权；实现 Range 与 base_path 前缀一致性。**
6. **前端无 401 全局处理**：保持页面入口 302 跳登录（web 门禁）是前端零修改前提；API 401 JSON 的 `sso_redirect/login_redirect` 目前前端不消费。
7. **`Subscription.vue` 创建/更新的 Content-Type 缺失**：前端实际以 `text/plain` 发送 JSON。**Go 决策（已确认）：兼容无 JSON Content-Type 的裸 JSON body（按原始 body 尝试 JSON 解析）。**
8. **`GET /api/videos/{id}/comments` 与 `/replies` 分页 URL**：Laravel 生成的绝对 `next_page_url` 依赖前端 `apiUrl` 归一化；Go 需保持字段名及分页行为（`page`、`per_page`）不变。

