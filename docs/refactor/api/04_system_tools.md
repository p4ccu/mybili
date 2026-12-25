# 04 系统设置 / 系统信息与日志 / 下载队列与运维工具箱 / Authentik OIDC SSO

> 依据：`docs/refactor/api_contract.md`（总契约）、`docs/refactor/schema_database.sql`、`docs/refactor/schema_comments.sql`、`docs/refactor/comments-db-split.json`，以及当前工作区只读源码（逐行核对 Controller、Service、Model、config、`resources/js/`）。
> 覆盖路由 24 条：`SettingsController` 9 条、`SystemController` 7 条、`DownloadQueueController` 5 条、`SsoController` 3 条（`routes/api.php:24-52,65-72`、`routes/web.php:8-10`）。
> **双库归属**：本模块所有数据库读写均在 **主库 `database.sqlite`（连接 `sqlite`）**；**不读写 `comments.sqlite`，也不经过 `comments-db-split.json` 判定**（该标记只决定 `comments` / `comment_users` / `emotes` 三表走 `sqlite_comments` 还是主库，见 `app/Helper/Helper.php:164-211`、`app/Traits/UsesCommentsDatabase.php:12-17`）。本模块只间接消费 `Comment` / `Emote` 模型的 `count()` 指标（`stat_comments` / `stat_emotes`，跨库由 trait 自动路由，见 §3.2）。
> **非数据库依赖**：缓存（默认 `database`，`.env.example:58` 设 `CACHE_STORE=redis`；键前缀 `config('cache.prefix')` = `CACHE_PREFIX`，`.env.example:59` 为空串）、Redis 队列（`queues:{queue}`）、本地文件（`storage/logs/laravel.log`、`/var/log/supervisord.log`、`{主库同目录}/api-key.txt`、`{主库同目录}/password-login.txt`）、媒体目录（`storage/app/public/videos`、`storage/app/public/images`）。

## 0. 模块范围与重点核对结论

### 0.1 涉及数据表/存储与模型（真实 schema）

| 存储 | 归属 | 模型/服务 | 本模块用途与真实列 |
| --- | --- | --- | --- |
| `settings` | 主库 `database.sqlite` | `App\Models\Setting`（`app/Models/Setting.php`）、`App\Services\SettingsService` | 键值配置；真实列 `id INTEGER PK AUTOINCREMENT, name VARCHAR NOT NULL UNIQUE(settings_name_unique), value VARCHAR NULL, created_at DATETIME, updated_at DATETIME`。`Setting::$casts=['value'=>'json']`，DB 中 `value` 永远是 **JSON 文本**（详见 §2.2 编码表） |
| `download_queue` | 主库 | `App\Models\DownloadQueue`（`app/Models/DownloadQueue.php`） | 下载队列事实源；真实列 `id, type VARCHAR DEFAULT 'video', video_id INT NOT NULL, video_part_id INT NULL, status VARCHAR DEFAULT 'pending', priority INT DEFAULT 0, error_msg TEXT NULL, scheduled_at DATETIME NULL, completed_at DATETIME NULL, created_at DATETIME NULL, updated_at DATETIME NULL, unique_key VARCHAR NOT NULL UNIQUE, retry_count INT DEFAULT 0`；索引 `(status,priority,id)`、`(video_id)`、唯一 `unique_key`。模型**无 `$casts`**；`$fillable` 含 `type,video_id,video_part_id,status,priority,retry_count,error_msg,unique_key,scheduled_at,completed_at` |
| `videos` | 主库 | `App\Models\Video`（`app/Models/Video.php`） | `GET /api/download-queue` 内嵌视频摘要（`video_id` 逻辑关联，**无外键**）；`SoftDeletes`（`deleted_at`）→ 软删视频的 `video_*` 字段全为 `null`；`$appends=['cover_info']`；`coverImage()` morphToMany `covers` via `coverables`（`withTimestamps`）；HTTP 非 CLI 下全局 scope `withLocalCover` 自动预加载 `coverImage`（`app/Traits/LocalImagePrioritizerTrait.php:13-21`） |
| `coverables` / `covers` | 主库 | `App\Models\Coverables` / `App\Models\Cover` | `video_cover` 对象来源。`coverables`：`id, cover_id, coverable_type, coverable_id, created_at, updated_at`（`coverable_type='App\\Models\\Video'`）；`covers`：`id, type, url, filename, path, mime_type, size, width, height, created_at`（**无 `updated_at` 列**，`Cover::UPDATED_AT=null`）。`Cover::$appends=['image_url']` |
| `video_parts` / `audio_parts` | 主库 | `App\Models\VideoPart` / `App\Models\AudioPart` | 仅 `app:process-download-queue` 派发 Job 时按 `video_part_id` / `video_id` 反查；不出现在本模块任何响应 JSON 中 |
| `favorite_lists` / `subscriptions` | 主库 | `App\Models\FavoriteList` / `App\Models\Subscription` | `GET /api/system/maintenance/metadata` 的动态下拉数据源（仅 `id` + 标题/名称） |
| `danmaku` / `danmaku_files` | 主库 | `App\Models\Danmaku` / `App\Models\DanmakuFile`、`App\Services\Danmaku\DanmakuFileStore` | 仅用于 `stat_danmaku` 指标口径：`Danmaku::count() + DanmakuFile::sum('count')` |
| `comments` / `emotes` | 主库旧表或 `comments.sqlite`（由标记文件决定） | `App\Models\Comment` / `App\Models\Emote` | 仅 `stat_comments` / `stat_emotes` 指标口径（`Comment::count()` / `Emote::count()`） |

> `comments-db-split.json`（`{"created_at":"2026-10-24 00:29:34","source":"/data/database.sqlite","target":"/data/comments.sqlite","tables":{"comments":8413489,"comment_users":3068156,"emotes":24903},"copied":{...}}`）只影响上述 `Comment`/`Emote` 的 count 落点；本模块其他全部查询在主库，**Go 实现无需读取该 JSON**。

### 0.2 本模块接口清单（24 条路由，按源码注册顺序）

| # | Method 与完整路径 | 控制器@方法 | 响应包装类型 |
| --- | --- | --- | --- |
| 1 | `GET /api/settings` | `SettingsController@getSettings` | 裸 JSON 对象（22 键预设合并） |
| 2 | `POST /api/settings` | `SettingsController@saveSettings` | `{message}`；校验失败 422 `{message,errors}` |
| 3 | `GET /api/settings/security/status` | `SettingsController@securityStatus` | 裸对象 `{password_login_enabled,sso_enabled}` |
| 4 | `POST /api/settings/password-login` | `SettingsController@changePasswordLogin` | `{message}` / 422 `{message}` / 429 `{message}` |
| 5 | `GET /api/settings/api-key` | `SettingsController@getApiKey` | `{api_key,file}` / 404 |
| 6 | `POST /api/settings/api-key/rotate` | `SettingsController@rotateApiKey` | `{api_key,file}` / 404 |
| 7 | `POST /api/settings/test-telegram` | `SettingsController@testTelegramConnection` | `{message,result}` |
| 8 | `GET /api/system/scheduled-tasks` | `SettingsController@scheduledTasks` | `{frequencies,tasks}` |
| 9 | `POST /api/settings/test-mail` | `SettingsController@testMailConnection` | `{code,message}`（失败也 HTTP 200） |
| 10 | `GET /api/system/info` | `SystemController@getSystemInfo` | 裸对象（版本/语言/指标） |
| 11 | `GET /api/system/logs` | `SystemController@logs` | `{data:"<字符串>"}` |
| 12 | `POST /api/system/logs/clear` | `SystemController@clearLogs` | `{success,message}` |
| 13 | `GET /api/system/queue-stats` | `SystemController@queueStats` | `{data,queue_total,sampled}` / 500 `{error}` |
| 14 | `POST /api/system/maintenance/run-command` | `SystemController@runMaintenanceCommand` | `{success,message}`（未知命令 400） |
| 15 | `GET /api/system/maintenance/metadata` | `SystemController@getMaintenanceMetadata` | `{success,data:{favs,subs,queues}}` |
| 16 | `GET /api/system/media-usage` | `SystemController@getMediaUsage` | **坏路由**：运行期 500（方法不存在，见 §3.3） |
| 17 | `GET /api/download-queue` | `DownloadQueueController@index` | `{list,total,stat}` |
| 18 | `GET /api/download-queue/stat` | `DownloadQueueController@stat` | `{pending,running,done,failed,cancelled}` |
| 19 | `POST /api/download-queue/{id}/cancel` | `DownloadQueueController@cancel` | `{success:bool}` |
| 20 | `POST /api/download-queue/{id}/retry` | `DownloadQueueController@retry` | `{success:bool}` |
| 21 | `POST /api/download-queue/{id}/priority` | `DownloadQueueController@priority` | `{success:bool}`；校验失败 422 |
| 22 | `GET /auth/sso/redirect` | `SsoController@redirect` | 302（Location=authorize 端点）/ 500 |
| 23 | `GET /auth/sso/callback` | `SsoController@callback` | 302（回跳 intended）+ `Set-Cookie: sso_ticket` / 400 / 502 |
| 24 | `GET /auth/sso/logout` | `SsoController@logout` | 302（Location=end_session）+ 清除 `sso_ticket` Cookie |

### 0.3 重点核对结论（Go 重构必须先看）

1. **`settings.value` 是 JSON 文本，且是「JSON 字符串里包 JSON」**：`Setting::$casts=['value'=>'json']`（`app/Models/Setting.php:12-14`）。写入 PHP 字符串 `'on'` 时 DB 实际存 `"on"`（含双引号）；写入 URL `https://api.telegram.org` 时 DB 存 `"https:\/\/api.telegram.org"`（`json_encode` 默认 flags=0，斜杠/中文被转义）；写入数组时存 JSON 对象文本。读取用 `json_decode($value, true)` 得 PHP 数组/字符串（`vendor/.../HasAttributes.php:839-841,1052-1054,1333-1352`、`Illuminate\Database\Eloquent\Casts\Json`）。**Go 侧读写 `settings` 必须逐键 `json.Marshal/Unmarshal`，不能存裸 `on`**（Laravel 读裸 `on` 会得到 `null`）。
2. **`GET /api/settings` 的 22 个键来自写死的预设数组，且用 PHP 真值判断合并**（`app/Http/Controllers/SettingsController.php:17-99`）：`$got = $this->settings->get($key); if ($got) { $presets[$key] = $got; }`。因此 DB 值为 `null`、`''`、`[]`、`0`、`false` 时**保留预设默认值**；`'on'`/`'off'`（非空字符串）、非空数组（含 `{"enabled":false,"selected":[]}`）为真值，使用 DB 值。`cookies_content`、`installed_datetime` **不在响应中**。
3. **预设数组的重复键只保留首次出现位置、末次赋值**：`telegram_bot_api_url / telegram_bot_enabled / telegram_bot_token / telegram_chat_id` 四个键在 `SettingsController.php:31-34` 与 `:57-60` 各出现一次，PHP 结果键顺序固定在 `fav_exclude` 之后、`multi_partition_download_enabled` 之前（见 §2.1 示例），值相同。
4. **`POST /api/settings` 强校验几乎全部顶层键（`required`），但 `scheduled_tasks`/`comment_download_config`/`transcode_config`/`mail_config` 为 `nullable|array`**；`telegram_bot_token`/`telegram_chat_id` 仅在 `telegram_bot_enabled=on` 时 `required_if`（`SettingsController.php:177-179`）。**Laravel `validated()` 只返回请求中存在的键**，控制器遍历 `$data` 逐键 `put`（`:215-217`）→ 请求中缺省的键**不会被写入/覆盖**。
5. **写只读开关只作用于 `POST /api/settings`**：`config('services.bilibili.setting_read_only')`（`BILIBILI_SETTING_READ_ONLY`，`config/services.php:51`）为真时 `abort(403)`（`SettingsController.php:138-140`）。其余本模块接口（含 `test-mail`/`password-login`/`api-key`）不检查该开关。
6. **`/api/system/info` 全是缓存/实时混合口径**：6 个计数指标来自 `Cache::get('stat_*', 0)`（`app/Services/SystemService.php:27-39`）；`db_size` 是**每次请求实时** `PRAGMA page_count × page_size`（仅主库 `sqlite` 连接，**不含 `comments.sqlite`、不含 WAL 文件体积**，`:57-75`）；`videos_size`/`images_size` 是每日 `app:calculate-system-stats` 用 `du -sb storage/app/public/{videos,images}` 统计的字节数缓存后 `formatBytes()` 格式化（`:77-86`、`app/Console/Commands/CalculateSystemStats.php:39-41,71-84`）。缓存未命中时返回数字 `0` 经格式化后是字符串 `"0 B"`。
7. **计数缓存靠模型事件增减，存在漂移面**：`app/Providers/AppServiceProvider.php:75-91` 注册 `Video/VideoPart/Danmaku/Comment/Emote/FavoriteList` 的 `created`→`increment`、`deleted`→`decrement`。软删除（`Video`）会触发 `deleted` 而恢复（`restored`）不触发 `created`；批量 `query()->update/delete`（如 `DanmakuFileStore::save` 里的 `Danmaku::query()->where('cid',...)->delete()`、`purgeVideoData`）不触发事件；`danmaku_files.count` 变更也不改 `stat_danmaku`。**缓存键不存在时**：Redis store `increment` 从 0 建键，database store `increment` 返回 false 不建键 → 需等每日 `system_stats`（`app:calculate-system-stats`，默认 `daily 06:00`）重算（`routes/console.php:194-197`、`ScheduleConfigService.php:87-90`）。
8. **`GET /api/system/logs` 只认 `laravel` / `supervisor` 两种 type，且用 `exec('tail -n 1000 ...')`**（`app/Http/Controllers/SystemController.php:24-45`）。未知 type 或文件不存在时**仍返回 HTTP 200**，body 为 `{"data":"No logs found for [<type>] at path: <path或空>"}`；`type` 不做白名单校验（未知键取 `null`）。`POST /api/system/logs/clear` 对未知/缺失文件返回 **404** `{success:false,message:"日志文件不存在"}`，存在时用 `file_put_contents($logFile, '')` **截断**（`:50-71`）。

9. **`GET /api/system/queue-stats` 直接读 Redis 队列 List**：`app('queue')->connection('redis')->getRedis()->connection()` → `LLEN queues:{queue}` + `LRANGE queues:{queue} 0 499`（`SystemController.php:76-129`）。`queue` 参数**无校验**（默认 `default`），Redis 键前缀来自 `config('database.redis.options.prefix')`（`REDIS_PREFIX`，`.env.example:98` 空串）且队列连接 `queue.connections.redis.connection='default'`（`config/queue.php:66-72`、`config/database.php:180-215`）。聚合键为 payload 的 `displayName` 按 `\` 分割后的**最后一段**，缺失记 `Unknown`；本仓库 Job 若实现了 `displayName()`（如 `DownloadVideoJob`）该字段含视频标题等动态文本，会被当作独立 name 分组统计。Redis 异常（含 `WRONGTYPE`）被 `catch (\Exception)` 捕获 → HTTP 500 `{error: <message>}`。
10. **运维工具箱 `run-command` 是同步 `Artisan::call`（HTTP 请求内执行），不是异步入队**（`SystemController.php:188-322`）：`set_time_limit(0)` 后按命令映射执行；多数命令自身再向 Redis 队列 `dispatch` Job（如 `app:sync-media`、`app:transcode-all`、`app:download-all-comments`、`app:scan-cover-image`、`app:update-video-stats`、`app:danmaku-download`、`app:download-tags`），少数在请求内直接完成（`app:calculate-system-stats`、`app:comments-reclaim-space`、`app:comments-backfill-users`、`app:database-maintenance --vacuum`、`app:cleanup-orphan-data`、`app:danmaku-migrate-to-files`、`app:make-human-readable-names`）。逐条映射见 §5.9。
11. **`clear-queue` 两个分支语义与前端文案不一致（重大差异）**：`queue=all` → `Artisan::call('queue:flush')`，Laravel 的 `queue:flush` 是**清空失败任务**（`FlushFailedCommand`：`queue.failer->flush()`），**不清 pending 任务**；`queue=<单队列>` → `exec("php {artisan} horizon:clear --queue={escapeshellarg}")`，`horizon:clear` 在 `APP_ENV=production` 且**未带 `--force`** 时会走确认流程，非交互 `exec` 下被取消（stdout 被忽略），但接口仍返回 `success:true`（`SystemController.php:256-281`、`vendor/laravel/horizon/src/Console/ClearCommand.php`、`ConfirmableTrait`）。队列名白名单正则 `^[a-zA-Z0-9_-]+$`，非法抛异常落 500。`queue` 缺失/为 `null` 时 `preg_match` 不过（等价空串）→ 500“安全警告”。
12. **`GET /api/download-queue` 的列表项是手工映射的 14 个键**（`app/Http/Controllers/DownloadQueueController.php:34-51`）：不含 `unique_key`、`retry_count`、`updated_at`；时间字段（`scheduled_at/completed_at/created_at`）无 cast → 直接输出 DB 里的本地时间原串 `"YYYY-MM-DD HH:MM:SS"`（或 `null`）；`video_cover` 是 `Cover` **模型对象**（含 `pivot` 与 `image_url`，见 §5.1），视频被软删或缺失时为 `null`。
13. **下载队列写接口无 404**：`cancel`/`retry`/`priority` 对不存在/状态不符的记录一律 HTTP 200 `{success:false}`（`DownloadQueueController.php:63-86`、`app/Services/DownloadQueueService.php:249-292`）；`priority` 先过 `required|integer|min:0|max:9999` 否则 422。`cancel` 仅 `pending` 可取消；`retry` 仅 `failed`/`cancelled` 可重试且重置 `retry_count=0,error_msg=null,scheduled_at=null,completed_at=null`；**两者都不会唤醒 Redis/派发 Job**（由每分钟计划任务 `app:process-download-queue` 或 `DownloadVideoJob` 完成后的 `TriggerProcessDownloadQueueJob` 驱动）。
14. **`GET /api/system/media-usage` 当前 500**：`SystemController@getMediaUsage` 调用 `SystemService::getMediaUsage()`，而 `app/Services/SystemService.php`（107 行）并无该方法（全局搜索仅控制器 1 处引用）→ `Error: Call to undefined method`（非 `\Exception`）由框架渲染为 500；前端 `resources/js/api/system.ts:27-29` 有导出但无页面调用。**Go 决策（已确认）：前端未调用，移除该路由，不实现。**
15. **SSO 三条路由无条件注册（`routes/web.php:8-10`），由中间件 `auth/*` 白名单放行，不受 `SSO_ENABLED` 开关短路**：`GET /auth/sso/redirect` 只在 `SSO_CLIENT_ID` 为空时 `abort(500)`（`SsoController.php:76-81`），`SSO_ENABLED=false` 时若仍配了 Client ID 依然会 302（issuer 默认 `'/'`，端点回退 `/authorize/` 等）；`callback` 校验 `code` + `state === session('sso_state')`（缺失/不匹配 400），换取 token/userinfo 失败 502；`logout` 不清 session、不校验票据，直接清 `sso_ticket` Cookie 并 302 到 `end_session`。
16. **`SSO_ENABLED` 是裸 `env()` 再 `(bool)` 强转**（`config/sso.php:26`、`app/Http/Middleware/EnsureSsoAuthenticated.php:29`）：`true/1/(true)` 被 Dotenv 解析为 bool true，`false/(false)` 解析为 bool false；若配成 `off`/`no` 等普通字符串则 `(bool)'off' === true`（会被当作开启）。而 `PASSWORD_LOGIN_ENABLED` 用 `filter_var(..., FILTER_VALIDATE_BOOLEAN)`（`config/password_login.php:18`），`off/no/0/''` 均为 false。
17. **子路径前缀唯一闸门 `SsoUrl::base()`**（`app/Services/SsoUrl.php:21-37`）：SSO 开启→`sso.base_path`（未配 `SSO_BASE_PATH` 时由 `SSO_REDIRECT_URI` 去掉 `/auth/sso/callback` 推导，`config/sso.php:5-9,41`）；SSO 关、密码登录开→`password_login.base_path`；都关→`''`（残留 `SSO_REDIRECT_URI` 不生效）。`api` 与 `web` 组首部均挂 `ApplyBasePathMiddleware`，把 `filesystems.disks.local.url` 与 `public.url` 改为 `{base}/storage`（`app/Http/Middleware/ApplyBasePathMiddleware.php:33-54`）→ `Cover::image_url`、`Storage::url()` 输出 `{base}/storage/...`。
18. **API 组中间件顺序**（`bootstrap/app.php:14-33` + 框架默认组）：`ForceJsonResponse`（强制请求头 `Accept`/`Content-Type` 为 `application/json`）→ `ApplyBasePathMiddleware` → `SubstituteBindings` → `EnsureSsoAuthenticated`；**无 CSRF、无 `throttle`、无 CORS 配置**（`Middleware.php:494-498` 的 `api` 默认组在本项目未启用 `throttleApi()`）。`web` 组默认含 `StartSession`/`ValidateCsrfToken`/`EncryptCookies`（`sso_ticket` 例外不加密，`bootstrap/app.php:30`），并追加 `ApplyBasePathMiddleware`、`CheckDatabaseIsOkMiddleware`、`CheckCanUpgradedFromRedisMiddleware`、`EnsureSsoAuthenticated`。

---

## 1. 通用约定（本模块全部接口共用）

### 1.1 鉴权：`EnsureSsoAuthenticated` 门禁矩阵

源：`app/Http/Middleware/EnsureSsoAuthenticated.php:27-89`。`api` 组与 `web` 组都追加该中间件（`bootstrap/app.php:31-32`）。

| 条件 | 行为 |
| --- | --- |
| `SSO_ENABLED=false` 且 `PASSWORD_LOGIN_ENABLED=false`（默认） | 直接放行（`next`），所有本模块接口完全开放、无鉴权 |
| 请求路径（`$request->path()`，无前导 `/`）以 `auth/` 开头 | 放行（`/auth/sso/redirect\|callback\|logout`、`/auth/login\|logout`、`/auth/local`） |
| 路径为 `/` 或空且 query `local=true` | 放行（隐藏本地登录页） |
| 路径以 `api/cookie` 开头且 `X-API-Key`/`Authorization: Bearer`/`apikey` 参数校验通过 | 放行（**仅 `api/cookie*`** 接受 API Key；其它 API 携带 API Key 仍须票据，`tests/Feature/ApiKeyTest.php:135-144`） |
| Cookie `sso_ticket` 存在且 `SsoTicket::verify()` 通过（HMAC-SHA256 签名 + `exp >= time()`） | 放行；若 `PASSWORD_LOGIN_ENABLED=true` 且票据 `sub === 'password'`，还须 `pwd` 等于当前密码指纹（前 32 位 hex，文件缺失/空串拒绝） |
| 未登录且 `$request->expectsJson()` 为真，或路径以 `api/` 开头 | **HTTP 401 JSON**：`{"message":"Unauthenticated.","sso_redirect":"<R>","login_redirect":"<R>"}`；`<R>` = SSO 开 → `SsoUrl::to('/auth/sso/redirect')`，否则 `SsoUrl::to('/auth/login')`（**两个字段相同**，即使 SSO 与密码登录同时开启，`login_redirect` 也指向 SSO 跳转） |
| 未登录访问 web 页面 | 302 到 `<R>`，并向 session 写 `url.intended = schemeAndHttpHost + SsoUrl::to('/' + ltrim(requestUri,'/'))`（含 base 前缀与原始 query） |

> 本模块全部 `/api/*` 路由在门禁开启（任一开关为真）时未携带有效 `sso_ticket` 一律 401（`tests/Feature/PasswordLoginTest.php:121-132`、`ApiKeyTest.php:174-178`）。因 `config('sso.enabled')` 为真值强转，非典型字符串见 §0.3 第 16 条。

### 1.2 登录票据 `sso_ticket` 精确格式

源：`app/Services/SsoTicket.php`。

- Cookie 名：`sso_ticket`（`SsoTicket::COOKIE`）；**不参与 `EncryptCookies` 加密**（`bootstrap/app.php:30`），web/api 两组读到同一明文。
- 值格式：`base64(json(sub,name,email,exp[,pwd])) . "." . hash_hmac('sha256', payload, config('app.key'))`；`exp` 为 Unix 秒整数；`name`/`email` 缺失补 `''`；`pwd` 仅在传入时编码（密码登录票据携带，SSO 票据不带）；`json_encode` 带 `JSON_UNESCAPED_UNICODE`。
- 校验：`explode('.', $ticket, 2)` 两段均非空、`hash_equals` 比对 HMAC、`json_decode` 为数组且 `exp >= time()`；否则返回 `null`。
- SSO 回调签发属性：`path='/'`、`domain=null`、`secure=true`、`httpOnly=false`、`raw=false`、`SameSite=Lax`、有效期分钟 = `SSO_TICKET_TTL_HOURS * 60`（默认 1440 分钟）。

### 1.3 子路径部署（base_path）与响应 URL

- 前缀来源见 §0.3 第 17 条。`ApplyBasePathMiddleware` 在 `base !== ''` 时：无显式 `app.asset_url` 则设置 `app.asset_url` 并 `URL::useAssetOrigin(base)`；把 `filesystems.disks.local.url` 与 `public.url` 覆盖为 `{base}/storage`；`Storage::forgetDisk(['local','public'])`。
- 因此 `Cover::image_url`（`Storage::url($path)`；默认盘 `local` 无 `url` 配置时 Laravel 兜底 `/storage/{path}`）根部署输出 `/storage/covers/xxx.webp`，子路径部署输出 `/mybili/storage/covers/xxx.webp`。
- `SSO_REDIRECT_URI` 未配置时 `SsoController::redirectUri()` 回退 `url('/auth/sso/callback')`（`SsoController.php:163-168`）。

### 1.4 通用响应/错误格式

- 所有 `/api/*` 请求先过 `ForceJsonResponse`：请求头被强制改为 `Accept: application/json`、`Content-Type: application/json`（`app/Http/Middleware/ForceJsonResponse.php:16-21`）。因此 **API 组表单编码 body（`application/x-www-form-urlencoded`）不会被 Laravel 解析为表单字段**（`multipart/form-data` 由 PHP SAPI 在中间件前已解析到 `$_FILES`，Cookie 上传仍可用）；前端 `resources/js/api/settings.ts` 因此显式声明 JSON 头。
- Laravel 校验失败（`$request->validate`）：HTTP **422**，body `{"message":"<英文默认消息>","errors":{"<字段>":["<消息>",...]}}`（如 `priority`、`telegram_bot_token`）。
- `abort(code, msg)`：`ExpectsJson` 下返回 HTTP `code` + `{"message":"<msg>"}`（`APP_DEBUG=true` 时额外含 `exception/file/line/trace`，`vendor/.../Exceptions/Handler.php:970-997`）。`abort(403)`/`abort(404)` 无消息时 `message` 为 `""`。
- **没有统一信封**：成功响应可能是裸对象（`/api/settings`、`/api/system/info`、`/api/download-queue/stat`）、`{success,...}`、`{code,message}`、`{message}`；失败状态码随接口而异（200/400/404/422/429/500/502）。
- 响应 `Content-Type: application/json`（Laravel `JsonResponse` 默认 `application/json`），无 CORS 头。

### 1.5 时间/数值/空值序列化约定

- **无 cast 的模型时间字段**（`DownloadQueue.scheduled_at/completed_at/created_at/updated_at`）：直接输出 SQLite 中存储的字符串 `"YYYY-MM-DD HH:MM:SS"`（应用时区 `Asia/Shanghai`，由 `now()` 生成）或 `null`；**不是** ISO-8601。
- **有 datetime cast 的模型时间字段**（`Cover.created_at`、`Comment.ctime` 等）：输出 UTC ISO-8601 字符串（如 `"2026-10-24T04:00:00.000000Z"`，Laravel `serializeDate`）。
- **`Coverables` pivot 的 `created_at`/`updated_at`**：`Pivot` 模型 `$timestamps` 由属性判定开启，序列化同样走 ISO-8601 UTC；`coverable_id`/`cover_id` 为 int。
- **整数**：SQLite INTEGER 列经 PDO 返回原生 int → JSON number（如 `priority`、`id`、`size`）；`DownloadQueue` 模型无 cast 仍为 int。
- **可空字符串 vs null**：`error_msg`、`scheduled_at`、`completed_at`、`video_*`（视频缺失/软删）为 `null`；`settings` 中 `telegram_bot_*` 默认 `""`（空串），`mail_config` 中字符串默认 `""`。
- **布尔**：`fav_exclude.enabled`、`comment_download_config.auto_update`、`scheduled_tasks.*.enabled`、`security/status` 两字段、`success`/`result` 均为 JSON `true/false`（**不是 `0/1`**）；`DownloadQueue`/`settings` 的开关值是字符串 `"on"/"off"`，不是布尔。`sso_ticket` 无关。
- **空结果**：本模块无分页器（无 `LengthAwarePaginator` 包装）；`/api/download-queue` 空列表返回 `{"list":[],"total":0,"stat":{...全 0}}`，`maintenance/metadata` 空表返回 `"favs":[],"subs":[]`。

### 1.6 缓存与 Redis 键约定

- Cache store：`config('cache.default')` = `CACHE_STORE`（`.env.example:58` 为 `redis`；框架默认 `database`）；键前缀 `config('cache.prefix')` = `CACHE_PREFIX`（`.env.example:59` 为空串；框架默认 `laravel_cache_`）。
- 本模块使用的缓存键：`stat_favorite_lists`、`stat_videos`、`stat_video_parts`、`stat_danmaku`、`stat_comments`、`stat_emotes`、`stat_videos_size`、`stat_images_size`、`stat_db_size`（兜底）、`sso.oidc.endpoints`（TTL 3600s）、限流键 `password-login-change:{ip}`（TTL 60s）。
- Redis 连接：`default`（队列/缓存默认）与 `cache`（`config/database.php:189-215`）；队列连接 `redis` 使用 `connection=default`（`config/queue.php:66-72`）；队列 List 键 `queues:{queue}`（Laravel `RedisQueue`），前缀 `database.redis.options.prefix`（`REDIS_PREFIX`）。

---

## 2. `settings` JSON 读写接口

### 2.1 `GET /api/settings` — 读取设置（预设 + DB 合并）

1. **Method 与路径**：`GET /api/settings`（`routes/api.php:24` → `SettingsController@getSettings`，`SettingsController.php:17-100`）。
2. **鉴权与参数**：受 §1.1 门禁保护（任一登录开关开启时须 `sso_ticket` 票据，否则 401；默认全关时公开）。无 query/body 参数、无校验。
3. **响应 JSON（精确结构）**：顶层裸对象，**22 个键，全部为 snake_case**；无 `data`/`code`/分页包装：
```json
{
  "danmaku_download_enabled": "on",
  "video_download_enabled": "on",
  "favorite_sync_enabled": "on",
  "human_readable_name_enabled": "on",
  "usage_analytics_enabled": "off",
  "transcode_video_enabled": "off",
  "download_comments_enabled": "on",
  "fav_exclude": { "enabled": false, "selected": [] },
  "telegram_bot_api_url": "",
  "telegram_bot_enabled": "off",
  "telegram_bot_token": "",
  "telegram_chat_id": "",
  "multi_partition_download_enabled": "on",
  "name_exclude": { "contains": "", "regex": "", "type": "off" },
  "size_exclude": { "custom_size": 0, "type": "off" },
  "duration_video_exclude": { "custom_duration": 0, "type": "off" },
  "duration_video_part_exclude": { "custom_duration": 0, "type": "off" },
  "fav_time_exclude": { "custom_date": "", "type": "off" },
  "scheduled_tasks": [],
  "comment_download_config": {
    "auto_update": true, "percent": 3, "incremental": 20,
    "limit": 0, "max_videos": 0, "interval": 0, "sleep": 0
  },
  "transcode_config": { "hwaccel": "auto", "quality": 26, "preset": "veryfast" },
  "mail_config": {
    "host": "", "port": 465, "username": "", "password": "",
    "encryption": "ssl", "from_address": "", "from_name": "mybili", "to": ""
  }
}
```
   - 每个键的取值规则：预设默认值见上；若 `SettingsService::get($key)` 返回**真值**则替换为 DB 解码值。因此开关值为字符串 `"on"`/`"off"`；`fav_exclude.enabled` / `comment_download_config.auto_update` / `scheduled_tasks.<task>.enabled` 为 JSON `true/false`；`scheduled_tasks` 在从未保存或保存为空数组时输出 `[]`（JSON 数组），保存过具体任务时输出对象 `{"<task_key>":{"enabled":true,"frequency":"daily","time":"03:00"}}`；`fav_exclude.selected` 为空时输出 `[]`、非空时输出整数数组 `[1,2]`；`mail_config.port`/`size_exclude.custom_size`/`duration_*_exclude.custom_duration`/`comment_download_config` 数值字段为 JSON number（保存的是字符串时按客户端提交原样返回，见 §2.2）。
   - 仅当 DB 里曾写入非默认值时键值变化，键集合与键顺序不变。
4. **数据库读取逻辑**：主库 `database.sqlite` 的 `settings` 表；对上述 22 个键逐个 `SELECT * FROM settings WHERE name = ? LIMIT 1`（**逐键查询，共 22 次**，无缓存、无批量 IN 查询，`app/Services/SettingsService.php:20-25`），再经 `Setting::$casts['value']='json'` 执行 `json_decode($value, true)`。不触发任何 `comments.sqlite` / `comments-db-split.json` 逻辑。
5. **边界与异常**：
   - 表为空/缺行 → 返回全部预设值（HTTP 200）。
   - DB 值为 JSON `null`，或解码后为 PHP 假值（`""`、`[]`、`0`、`0.0`、`false`）→ 该键回落预设值（`if ($got)`）；特别注意 `scheduled_tasks` 保存为 `[]` 时仍返回预设 `[]`。
   - **复杂配置键不做字段级合并**：`mail_config` / `comment_download_config` / `transcode_config` / `scheduled_tasks` / `fav_exclude` / `name_exclude` / `size_exclude` / `duration_*` / `fav_time_exclude` 以**整个 JSON 值**参与 `if ($got)` 判断并整体替换预设。若 DB 中只存了部分子键（例如 `mail_config` 仅 `{"host":"smtp.x"}`），响应就只返回该部分子键（缺少 `port`/`encryption` 等），**不会**与预设逐字段合并；`mail_config.encryption=""` 这类空串在整体对象非空时原样返回（不再回落 `"ssl"`）。
   - 若 `settings.value` 存了非法 JSON 文本，`json_decode` 返回 `null` → 回落预设（不报错）。
   - 数据库不可用 → Laravel 异常 500（`api` 组不挂 `CheckDatabaseIsOkMiddleware`）。

### 2.2 `POST /api/settings` — 保存设置（`settings` JSON 编解码核心）

1. **Method 与路径**：`POST /api/settings`（`routes/api.php:25` → `SettingsController@saveSettings`，`SettingsController.php:136-220`）。
2. **鉴权与参数**：受 §1.1 门禁保护；请求体 **JSON 对象**（`Content-Type: application/json`）。先判只读开关：`config('services.bilibili.setting_read_only')` 为真 → `abort(403)`（`{"message":""}`）。随后 `$request->validate([...])` 全量规则如下（`:141-213`）：

| 请求字段 | 规则（Laravel 语法，精确） | 类型/取值 |
| --- | --- | --- |
| `multi_partition_download_enabled` | `required\|string\|in:on,off` | 字符串枚举 |
| `danmaku_download_enabled` | `required\|string\|in:on,off` | 字符串枚举 |
| `video_download_enabled` | `required\|string\|in:on,off` | 字符串枚举 |
| `favorite_sync_enabled` | `required\|string\|in:on,off` | 字符串枚举 |
| `human_readable_name_enabled` | `required\|string\|in:on,off` | 字符串枚举 |
| `usage_analytics_enabled` | `required\|string\|in:on,off` | 字符串枚举 |
| `transcode_video_enabled` | `required\|string\|in:on,off` | 字符串枚举 |
| `download_comments_enabled` | `required\|string\|in:on,off` | 字符串枚举 |
| `name_exclude` | `required\|array` | 对象/数组 |
| `name_exclude.contains` | `required_if:name_exclude.type,contains\|nullable\|string` | 字符串（`type=contains` 时非空必填） |
| `name_exclude.regex` | `required_if:name_exclude.type,regex\|nullable\|string` | 字符串（`type=regex` 时非空必填，不校验正则合法性） |
| `name_exclude.type` | `required\|string\|in:off,contains,regex` | 字符串枚举 |
| `size_exclude` | `required\|array` | 对象/数组 |
| `size_exclude.custom_size` | `required_if:size_exclude.type,custom\|integer` | 整数 |
| `size_exclude.type` | `required\|string\|in:off,1GB,2GB,custom` | 字符串枚举 |
| `duration_video_exclude` | `required\|array` | 对象/数组 |
| `duration_video_exclude.custom_duration` | `required_if:duration_video_exclude.type,custom\|integer` | 整数（单位分钟） |
| `duration_video_exclude.type` | `required\|string\|in:off,30min,60min,120min,custom` | 字符串枚举（注：`120min` 通过校验但消费端 `DownloadFilterService` 未实现该分支） |
| `duration_video_part_exclude` | `required\|array` | 对象/数组 |
| `duration_video_part_exclude.custom_duration` | `required_if:duration_video_part_exclude.type,custom\|integer` | 整数（单位分钟） |
| `duration_video_part_exclude.type` | `required\|string\|in:off,30min,60min,120min,custom` | 字符串枚举 |
| `fav_time_exclude` | `required\|array` | 对象/数组 |
| `fav_time_exclude.custom_date` | `required_if:fav_time_exclude.type,custom\|nullable\|date_format:Y-m-d` | 字符串 `YYYY-MM-DD` |
| `fav_time_exclude.type` | `required\|string\|in:off,1m,3m,6m,custom` | 字符串枚举 |
| `fav_exclude` | `required\|array` | 对象/数组 |
| `fav_exclude.enabled` | `required\|boolean` | 接受 `true/false/0/1/"0"/"1"`（原值入库） |
| `fav_exclude.selected` | `required_if:fav_exclude.enabled,true\|array` | 数组（元素无校验；消费端用 `in_array($favId, $selected)` 非严格比较） |
| `telegram_bot_api_url` | `nullable\|string` | 可空字符串 |
| `telegram_bot_enabled` | `required\|string\|in:on,off` | 字符串枚举 |
| `telegram_bot_token` | `required_if:telegram_bot_enabled,on\|string` | 启用时非空必填；禁用时可缺省 |
| `telegram_chat_id` | `required_if:telegram_bot_enabled,on\|string` | 启用时非空必填；禁用时可缺省 |
| `scheduled_tasks` | `nullable\|array` | 可省略；`{ <task_key>: {enabled?,frequency?,time?} }` |
| `scheduled_tasks.*.enabled` | `nullable\|boolean` | 布尔 |
| `scheduled_tasks.*.frequency` | `nullable\|string\|in:everyMinute,everyFiveMinutes,everyTenMinutes,everyThirtyMinutes,hourly,daily,weekly` | 字符串枚举 |
| `scheduled_tasks.*.time` | `nullable\|date_format:H:i` | `HH:MM` 24 小时制 |
| `comment_download_config` | `nullable\|array` | 可省略 |
| `comment_download_config.auto_update` | `nullable\|boolean` | 布尔 |
| `comment_download_config.percent` | `nullable\|integer\|min:1\|max:100` | 整数 |
| `comment_download_config.incremental` | `nullable\|integer\|min:0\|max:1000` | 整数 |
| `comment_download_config.limit` | `nullable\|integer\|min:0\|max:20000` | 整数 |
| `comment_download_config.max_videos` | `nullable\|integer\|min:0\|max:5000` | 整数 |
| `comment_download_config.interval` | `nullable\|integer\|min:0\|max:3600` | 整数 |
| `comment_download_config.sleep` | `nullable\|integer\|min:0\|max:60` | 整数 |
| `transcode_config` | `nullable\|array` | 可省略 |
| `transcode_config.hwaccel` | `nullable\|string\|in:auto,cpu,cuda,qsv` | 字符串枚举 |
| `transcode_config.quality` | `nullable\|integer\|min:0\|max:51` | 整数 |
| `transcode_config.preset` | `nullable\|string\|in:ultrafast,veryfast,faster,fast,medium,slow,p1,p2,p3,p4,p5,p6,p7` | 字符串枚举 |
| `mail_config` | `nullable\|array` | 可省略 |
| `mail_config.host` | `nullable\|string\|max:255` | 可空字符串 |
| `mail_config.port` | `nullable\|integer\|min:1\|max:65535` | 整数 |
| `mail_config.username` | `nullable\|string\|max:255` | 可空字符串 |
| `mail_config.password` | `nullable\|string\|max:255` | 可空字符串（明文回显于 `GET /api/settings`） |
| `mail_config.encryption` | `nullable\|string\|in:,ssl,tls,starttls` | `""`（空串）允许 |
| `mail_config.from_address` | `nullable\|email\|max:255` | 邮箱字符串 |
| `mail_config.from_name` | `nullable\|string\|max:100` | 可空字符串 |
| `mail_config.to` | `nullable\|string\|max:500` | 可空字符串（未校验 `email` 格式） |

   - 注意：`name_exclude.contains`/`regex` 的 `required_if` 在 `type=contains|regex` 时**空字符串会判失败**（`required_if` 视空串为未填）。
   - 数组内**未声明的多余子键**会保留：`validated()` 对父键 `fav_exclude`/`mail_config` 等直接取整个输入数组（`data_get`），子规则只是覆盖其中已声明子键 → `fav_exclude.foo`、`mail_config.extra` 等多余子键会随父键原样入库。
   - 请求中**完全缺省**的顶层键不会出现在 `$data` 中，不会写入（典型：`telegram_bot_enabled=off` 时不传 `telegram_bot_token`/`telegram_chat_id`；见 `tests/Feature/ScheduledTasksConfigTest.php:96-117`、`MailPushTest.php:95-118`）。

3. **响应 JSON**：成功固定 `HTTP 200`：
```json
{ "message": "Settings saved successfully" }
```
   不返回保存后的设置内容；失败为 403（只读，`{"message":""}`）或 422 校验错误（`{"message":"<英文默认>","errors":{...}}`）。
4. **数据库与 JSON 编解码逻辑**：
   - 主库 `database.sqlite` 的 `settings` 表。控制器遍历 `$data` 逐键执行 `SettingsService::put($key, $value)`（`app/Services/SettingsService.php:15-18`）→ `Setting::updateOrCreate(['name'=>$key], ['value'=>$value])`：`name` 命中则 UPDATE（`updated_at=now()`），未命中则 INSERT（`created_at/updated_at=now()`，应用时区 `Asia/Shanghai` 的 `"YYYY-MM-DD HH:MM:SS"`）。**幂等 upsert，每键 1 次 SELECT + 1 次写**，无事务包裹。
   - `Setting::$casts['value']='json'`（`app/Models/Setting.php:12-14`）：写入时 `Illuminate\Database\Eloquent\Casts\Json::encode($value)` = `json_encode($value)`（**默认 flags=0**：非 ASCII 转 `\uXXXX`、`/` 转 `\/`）；读取时 `json_decode($value, true)`（关联数组）。
   - **精确形态对照表（请求 JSON → DB `settings.value` 文本 → `GET /api/settings` 还原）**：

| 键 | 请求 JSON 值（类型） | DB `settings.value` 文本（示例） | GET 解码后 JSON 值 |
| --- | --- | --- | --- |
| `*_enabled`（8 个开关） | `"on"` / `"off"`（string） | `"on"` / `"off"`（**带双引号**，即 4/5 字节文本） | `"on"` / `"off"`（string） |
| `fav_exclude` | `{"enabled":false,"selected":[]}` | `{"enabled":false,"selected":[]}` | `{"enabled":false,"selected":[]}` |
| `fav_exclude`（选中） | `{"enabled":true,"selected":[1,2]}` | `{"enabled":true,"selected":[1,2]}` | 同左 |
| `name_exclude` | `{"contains":"测试","regex":"","type":"contains"}` | `{"contains":"\u6d4b\u8bd5","regex":"","type":"contains"}` | `{"contains":"测试","regex":"","type":"contains"}` |
| `size_exclude` | `{"custom_size":1024,"type":"custom"}` | `{"custom_size":1024,"type":"custom"}` | 同左（number） |
| `duration_video_exclude` | `{"custom_duration":45,"type":"custom"}` | `{"custom_duration":45,"type":"custom"}` | 同左 |
| `duration_video_part_exclude` | `{"custom_duration":10,"type":"30min"}` | `{"custom_duration":10,"type":"30min"}` | 同左 |
| `fav_time_exclude` | `{"custom_date":"2024-01-01","type":"custom"}`（`off` 时 `custom_date:""`） | 同左 JSON 文本 | 同左 |
| `telegram_bot_enabled` | `"off"` / `"on"`（string） | `"off"` / `"on"` | 同左 |
| `telegram_bot_api_url` | `"https://api.telegram.org"` | `"https:\/\/api.telegram.org"` | `"https://api.telegram.org"` |
| `scheduled_tasks` | `{"comments_download":{"enabled":false,"frequency":"daily","time":"03:00"}}` | `{"comments_download":{"enabled":false,"frequency":"daily","time":"03:00"}}`；若为 `[]` 存 `[]` | 同左（对象或 `[]`） |
| `comment_download_config` | `{"auto_update":true,"percent":5,"incremental":30,"limit":0,"max_videos":0,"interval":0,"sleep":0}` | 同左 JSON 文本（`auto_update` 为 `true/false`；若客户端传 `1` 则存 `1`，GET 原样返回 `1`） | 同左 |
| `transcode_config` | `{"hwaccel":"cpu","quality":24,"preset":"fast"}` | 同左 | 同左 |
| `mail_config` | `{"host":"smtp.example.com","port":465,"username":"u","password":"p","encryption":"ssl","from_address":"noreply@example.com","from_name":"mybili","to":"me@example.com"}` | 同左 JSON 文本（`encryption:""` 存 `""`） | 同左 |
   - 注意 `updated_at` 仅随 upsert 更新；`settings` 没有 `deleted_at`，删除只能手写 SQL。

5. **边界与异常行为**：
   - 只读开关 `config('services.bilibili.setting_read_only')`（`config/services.php:51`，`env('BILIBILI_SETTING_READ_ONLY', false)` **未做 `filter_var`**）：未设置/`false`/`(false)` 为 `false`；`true`/`(true)`/`1` 为真；`off`/`yes`/`false`（普通字符串）在 PHP 中为真、仅空串与 `'0'` 为假。为真 → `HTTP 403` `{"message":""}`（debug 时含异常字段），不写任何键。
   - 校验失败任一字段 → 422，**不写入任何键**（校验先于写入）。
   - 写入过程无事务：若中途写库异常（例如 SQLite 被锁超 `DB_BUSY_TIMEOUT=5000`），之前已 `put` 的键**已生效**，接口 500（`ConvertExceptionToArray` 会给出 `"Server Error"`，debug 时含异常）。
   - 空字符串/缺省子键不会补默认值（写库即提交值）；`scheduled_tasks` 传 JSON 空对象 `{}` 经 `json_decode(assoc)` 变 PHP 空数组 → 入库文本为 `[]`（GET 也返回 `[]`）。
   - `fav_exclude.selected` 传对象（如 `{"0":1}`）在校验 `array` 下通过，`json_encode` 后为对象；消费端 `in_array` 按值查。
   - 保存后调度器的生效延迟 ≤ 约 1 分钟（`schedule:work` 每分钟重建调度，`ScheduleConfigService.php:13-15`）；`sso`/`password_login`/`apikey` 配置不来自 `settings` 表，本接口无法修改它们。

### 2.3 `GET /api/settings/security/status` — 安全入口可见性

1. **Method 与路径**：`GET /api/settings/security/status`（`routes/api.php:27` → `SettingsController@securityStatus`，`SettingsController.php:246-252`）。
2. **鉴权与参数**：受 §1.1 门禁保护（任一开关开启时未登录 401；默认全关时公开，`tests/Feature/PasswordLoginTest.php:88-96`）。无参数。
3. **响应 JSON**：`HTTP 200` 裸对象，两字段均为 JSON 布尔（`(bool)` 强转）：
```json
{ "password_login_enabled": false, "sso_enabled": false }
```
   - `password_login_enabled` = `(bool) config('password_login.enabled')`（`PASSWORD_LOGIN_ENABLED`，`filter_var` 布尔）。
   - `sso_enabled` = `(bool) config('sso.enabled')`（`SSO_ENABLED` 裸 `env()` 后强转；见 §0.3 第 16 条）。
4. **数据库与文件逻辑**：**不读写数据库**、不读文件、不写缓存；纯配置读取。前端 `SettingsView.vue:1184-1191` 据此决定是否展示“安全”分组。
5. **边界与异常**：无异常分支；门禁开启时未登录 401 体见 §1.1。

### 2.4 `POST /api/settings/password-login` — 修改密码登录密码

1. **Method 与路径**：`POST /api/settings/password-login`（`routes/api.php:29` → `SettingsController@changePasswordLogin`，`SettingsController.php:296-322`）。
2. **鉴权与参数**：
   - 受 §1.1 门禁保护（门禁开启时须票据，否则 401）。
   - 功能开关：`PASSWORD_LOGIN_ENABLED` 未开启（`filter_var` 为 false）→ **`abort(404)`**（先于限流与校验，`SettingsController.php:298`）。
   - 限流：缓存键 `password-login-change:{ip}`，`RateLimiter::tooManyAttempts($key, 5)` 为真 → `HTTP 429`，body `{"message":"尝试过于频繁，请稍后再试"}`，响应头 `Retry-After: <剩余秒数字符串>`；每次请求在校验前先 `RateLimiter::hit($key, 60)`（TTL 60 秒，因此**校验失败也计数**）。
   - 请求体 JSON：`current_password`（`required|string`；`required` 拒绝缺省与空串）、`new_password`（`required|string|min:8|max:128|confirmed` → 必须同时提供 `new_password_confirmation`，且与 `new_password` 相等）、`new_password_confirmation`（`confirmed` 隐含必填）。
3. **响应 JSON**：
   - 成功：`HTTP 200` `{"message":"密码已修改，其他登录会话已失效"}`。
   - 当前密码不匹配：`HTTP 422` `{"message":"当前密码不正确"}`（**没有 `errors` 字段**）。
   - 校验失败：`HTTP 422` `{"message":"<英文默认>","errors":{...}}`。
   - 限流：`HTTP 429`（见上）。功能未开启：`HTTP 404`。
4. **数据库与文件逻辑**：**不写数据库**。密码保存在文件 `{dirname(DB_DATABASE)}/password-login.txt`（`PASSWORD_LOGIN_FILE` 可覆盖；`.env.example`/`docker-compose.yml` 默认主库同目录 `/data/password-login.txt`，`config/password_login.php:21`、`app/Services/PasswordLoginService.php:27-34`）。校验 `PasswordLoginService::verify()` 读取文件 trim 后 `hash_equals(sha256(stored), sha256(trim(input)))`；成功时 `setPassword()` 原子写（同目录临时文件 + `chmod 0600` + `rename`，`PasswordLoginService.php:54-65,117-127`），并 `RateLimiter::clear($key)`。改密后所有旧 `sso_ticket`（`sub=password`）因票据内 `pwd` 指纹与新 `fingerprint()=substr(sha256(stored),0,32)` 不一致立即失效（`EnsureSsoAuthenticated.php:61-66`、`tests/Feature/PasswordLoginTest.php:285-308`）。
5. **边界与异常行为**：`PasswordLoginService::setPassword` 在 trim 后长度 <8 或含换行时抛 `InvalidArgumentException`（`PasswordLoginService.php:54-62`）→ 控制器未捕获 → 500（正常经 422 `min:8` 已拦下，含换行且长度≥8 时可触发）。`current_password` 正确但 `new_password` 与旧密码相同也允许（无“不得与旧密码相同”规则）。写入文件失败抛异常 → 500。限流计数成功改密后清零；失败/422 不清。

### 2.5 `GET /api/settings/api-key` — 查看接口 API Key

1. **Method 与路径**：`GET /api/settings/api-key`（`routes/api.php:31` → `SettingsController@getApiKey`，`SettingsController.php:260-270`）。
2. **鉴权与参数**：
   - 受 §1.1 门禁保护（任一登录开关开启即须票据；`tests/Feature/ApiKeyTest.php:174-178` 断言 401）。
   - 功能可见性：`abort_unless(config('sso.enabled') || config('password_login.enabled'), 404)` → 两者都关时 **404**（默认情形，`ApiKeyTest.php:74`）。无 query/body 参数。
3. **响应 JSON**：`HTTP 200` 裸对象：
```json
{ "api_key": "Q2hhbmdlTWU...43位base64url", "file": "/data/api-key.txt" }
```
   - `api_key`：字符串，43 字符（`rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=')`，256 位熵）。
   - `file`：密钥文件**绝对路径**（`ApiKeyService::keyFilePath()`：`API_KEY_FILE` 配置非空则用它；否则 `dirname(config('database.connections.sqlite.database')).'/api-key.txt'`，`app/Services/ApiKeyService.php:23-30`）。
4. **数据库与文件逻辑**：不读写数据库。`ApiKeyService::ensureKey()`：读取密钥文件（`trim(File::get(...))`）非空则直接返回；文件不存在/为空时调用 `rotate()` 生成并原子写入（同目录 `*.tmp` + `chmod 0600` + `rename`，`ApiKeyService.php:35-72,112-135`）。该密钥仅用于 `/api/cookie*` 门禁（§1.1），提取顺序 `X-API-Key` 头 → `Authorization: Bearer <key>` → 请求参数 `apikey`（`ApiKeyService.php:94-109`），校验为 `hash_equals(sha256(stored), sha256(trim(input)))`。
5. **边界与异常行为**：两个开关同时关闭 → 404（`{"message":""}`）；门禁开启但未登录 → 401；首次查看会在磁盘生成文件（目录不存在时自动 `ensureDirectoryExists`）；文件系统只读/无权限抛异常 → 500。注意接口把服务器绝对路径回显给前端。

### 2.6 `POST /api/settings/api-key/rotate` — 轮换接口 API Key

1. **Method 与路径**：`POST /api/settings/api-key/rotate`（`routes/api.php:32` → `SettingsController@rotateApiKey`，`SettingsController.php:275-285`）。
2. **鉴权与参数**：同 §2.5（门禁保护 + `sso.enabled || password_login.enabled` 否则 404，`ApiKeyTest.php:75,176-177`）。请求体无字段要求（前端传 `{}`）。
3. **响应 JSON**：`HTTP 200` 与 §2.5 同形 `{ "api_key": "<新43位字符串>", "file": "<绝对路径>" }`（`rotate()` 每次都重新生成）。
4. **数据库与文件逻辑**：不读写数据库；`ApiKeyService::rotate()` 生成新密钥并原子覆盖密钥文件（0600），**旧密钥立即失效**（`verify()` 重新读文件比对，`ApiKeyTest.php:158-170,195-203`）。
5. **边界与异常行为**：同 §2.5；轮换后所有外部调用方（浏览器扩展等）需同步更新，无并发保护（“读-写”非 CAS，并发轮换以最后写入为准）。

### 2.7 `POST /api/settings/test-telegram` — 测试 Telegram Bot 连接

1. **Method 与路径**：`POST /api/settings/test-telegram`（`routes/api.php:33` → `SettingsController@testTelegramConnection`，`SettingsController.php:222-237`）。
2. **鉴权与参数**：受 §1.1 门禁保护。请求体 JSON（**不读 `settings` 表已有值，须显式提交三项**）：
   | 字段 | 规则 | 必需 |
   | --- | --- | --- |
   | `telegram_bot_token` | `required\|string` | 是 |
   | `telegram_chat_id` | `required\|string` | 是 |
   | `telegram_bot_api_url` | `nullable\|string` | 否（可缺省/null/空串） |
   校验失败 → 422。
3. **响应 JSON**：固定 `HTTP 200`（`false` 时也是 200）：
```json
{ "message": "Telegram connection test successful", "result": true }
```
   `result` 为 JSON 布尔：`TelegramBotService::testConnection()` 的返回值（`app/Services/TelegramBotService.php:255-302`）。成功时先 `GET {bot_url}/bot{token}/getMe`（`Http::timeout(10)`），`ok` 为真后再 `POST {bot_url}/bot{token}/sendMessage`（`chat_id`、`text="Test Message - Your Telegram Bot has been connected successfully!"`），第二次请求 `successful()` 才 `true`。`message` 恒为 `"Telegram connection test successful"`，**不随 result 变化**。
4. **数据库与文件逻辑**：**不读写 `settings` 表**（使用请求参数，不校验 DB 配置）。出站 HTTP：`bot_url` 为空/缺省时控制器传 `null`，服务端 `$args['bot_url'] ?? 'https://api.telegram.org'` 回落默认地址；**若显式传空串 `""` 不会回落**，URL 变为 `/bot{token}/getMe`（无主机）→ 请求异常被 `catch (\Exception)` 吞掉 → `result:false`（前端 `resources/js/pages/SettingsView.vue:1156-1178` 在输入框为空时会传 `''`，需注意）。
5. **边界与异常行为**：网络超时（10s）/非 2xx/`ok=false`/任一请求异常 → `result:false`（HTTP 仍 200）；不发 Telegram 消息以外的副作用；日志仅 `Log::info('[Telegram...` / `Log::error`（含 token 的 URL 被写入日志，属敏感信息泄露面）。

### 2.8 `POST /api/settings/test-mail` — 发送测试邮件

1. **Method 与路径**：`POST /api/settings/test-mail`（`routes/api.php:37` → `SettingsController@testMailConnection`，`SettingsController.php:122-134`）。
2. **鉴权与参数**：受 §1.1 门禁保护。**无参数校验**，不读请求字段（前端传 `{}` 即可，任何 body 被忽略）。
3. **响应 JSON**：**始终 HTTP 200**，两分支：
   - 成功：`{"code": 0, "message": "测试邮件已发送，请检查收件箱"}`（`code` 为 JSON number）。
   - 失败：`{"code": 1, "message": "发送失败：<异常消息>"}`（`catch (\Throwable)`，`tests/Feature/MailPushTest.php:82-87` 断言未配置时 `code:1`）。
4. **数据库与文件逻辑**：读取主库 `settings` 表 `mail_config` 键（`SettingsService::get('mail_config')` → `MailService::config()`，字段 fallback：`host ''`、`port 465`、`username ''`、`password ''`、`encryption 'ssl'`、`from_address ''`、`from_name 'mybili'`、`to ''`，`app/Services/MailService.php:30-44`）；未配置判定 `host !== '' && to !== ''`，否则抛 `RuntimeException('邮件推送未配置：请填写 SMTP 服务器与收件人')`（`:49-66`）→ 被控制器捕获成 `code:1`。已配置时运行时注入 `mail.default=smtp` 及 `mail.mailers.smtp.{host,port,encryption,username,password}`（`encryption===''` 时传 `null`），用 `GenericNotificationMail('mybili 邮件推送测试', '这是一封测试邮件。...' + PHP_EOL + '发送时间：'.now()->toDateTimeString(), from_address ?: null, from_name)` **同步**发送（不入队，`MailService.php:61-72,92-104`）。不读写文件。
5. **边界与异常行为**：任意 `\Throwable`（配置缺失、SMTP 连接/认证失败、超时）都被捕获为 `code=1` + HTTP 200；发送成功也不落库、不写 `settings`；无频率限制（可被反复调用造成邮件轰炸，仅受门禁保护）；同步发送可能耗时数秒（受 SMTP 服务器/网络影响）。

### 2.9 `GET /api/system/scheduled-tasks` — 定时任务注册表元数据

1. **Method 与路径**：`GET /api/system/scheduled-tasks`（`routes/api.php:35` → `SettingsController@scheduledTasks`，`SettingsController.php:108-114`）。
2. **鉴权与参数**：受 §1.1 门禁保护。无参数。
3. **响应 JSON**：`HTTP 200` 裸对象：
```json
{
  "frequencies": ["everyMinute","everyFiveMinutes","everyTenMinutes","everyThirtyMinutes","hourly","daily","weekly"],
  "tasks": [
    {
      "key": "comments_download",
      "name": "评论批量下载",
      "description": "按\"评论下载设置\"批量下载/增量刷新视频评论，任务错峰投递避免堆积",
      "default": { "frequency": "daily", "time": "03:00" },
      "current": { "enabled": true, "frequency": "daily", "time": "03:00" }
    }
  ]
}
```
   - `frequencies`：`array_keys(ScheduleConfigService::FREQUENCIES)`，顺序固定 `everyMinute, everyFiveMinutes, everyTenMinutes, everyThirtyMinutes, hourly, daily, weekly`（`app/Services/ScheduleConfigService.php:23-31`）。
   - `tasks`：按 `ScheduleConfigService::TASKS` 常量顺序的 18 项（`ScheduleConfigService.php:38-111`）：`update_fav`、`update_fav_videos`、`update_fav_videos_all`、`fix_invalid_fav_videos`、`comments_download`、`video_stats`、`update_subscription`、`download_queue`、`human_readable_names`、`cover_scan`、`no_parts_valid`、`freeze_fix`、`system_stats`、`rotate_system_logs`、`database_analyze`、`database_vacuum`、`horizon_snapshot`、`stats_send`（各条 `name`/`description`/`default_frequency`/`default_time` 见常量原文；`default.time` 对非 daily/weekly 任务为空串 `""`，`database_vacuum` 为 `"05:45"`，`update_fav_videos_all`/`fix_invalid_fav_videos` 为 `"04:00"` 等）。
   - `default`：`{frequency: <registry default_frequency>, time: <registry default_time>}`（**恒为 `""` 或 `"HH:MM"`，不补 `00:00`**）。
   - `current`：`ScheduleConfigService::task($key)` 三字段 `{enabled: bool, frequency: string, time: string}`：
     - `enabled`：`settings.scheduled_tasks[key].enabled` 存在则 `(bool)`，不存在默认 `true`；
     - `frequency`：仅当值在 `FREQUENCIES` 键中才采用，否则回落 `default_frequency`；
     - `time`：仅当匹配 `/^([01]\d|2[0-3]):[0-5]\d$/` 才采用，否则回落 `default_time`，若仍为空串则返回 `"00:00"`（`ScheduleConfigService.php:120-139`）。
4. **数据库与文件逻辑**：只读主库 `settings` 表 `scheduled_tasks` 键（一次 `SELECT`，解码为关联数组；键不存在/为空时全部走注册表默认值）。不经过 `comments.sqlite`。`describe()` 为纯内存拼装（`ScheduleConfigService.php:174-191`）。运行时调度器（`routes/console.php:18-26` 的 `$taskGate` + `$task($key)->apply($e,$key)`）与 `cron()` 使用同一份 `task()` 计算结果，修改 `POST /api/settings` 的 `scheduled_tasks` 后约 1 分钟内生效。
5. **边界与异常行为**：`scheduled_tasks` 在 DB 中为非法 JSON → `get()` 返回 `null` → 全部按默认值输出（`try/catch` 亦兜底数据库不可用时的 `(array)` 读取，`ScheduleConfigService.php:124-130`）；`current.frequency` 永远落在 7 个枚举内、`current.time` 永远匹配 `HH:MM`；`tasks` 永远 18 项、`frequencies` 永远 7 项，与 DB 内容无关。若 `settings` 中写了未注册的任务键（如 `foo`），**不会**出现在 `tasks` 中（`describe()` 只遍历 `TASKS`）。

---

## 3. `/api/system/info` 与指标缓存

### 3.1 `GET /api/system/info` — 系统信息与用量指标

1. **Method 与路径**：`GET /api/system/info`（`routes/api.php:42` → `SystemController@getSystemInfo`，`SystemController.php:16-19` → `SystemService::getSystemInfo()`，`app/Services/SystemService.php:12-44`）。
2. **鉴权与参数**：受 §1.1 门禁保护；无 query/body 参数。
3. **响应 JSON**：`HTTP 200` 裸对象（无信封），**全部 snake_case**：
```json
{
  "app_version": "1.0.0",
  "php_version": "8.5.12",
  "php_sapi": "frankenphp",
  "php_cli_version": "8.5.12",
  "laravel_version": "11.x.y",
  "database_version": "3.45.1",
  "timezone": "Asia/Shanghai",
  "time_now": "2026-12-25 23:59:59",
  "database_usage": {
    "favorite_lists": 12,
    "videos": 3456,
    "video_parts": 4001,
    "danmaku": 789012,
    "comments": 8413489,
    "emotes": 24903,
    "db_size": "2.34 GB"
  },
  "media_usage": {
    "videos_size": "180.21 GB",
    "images_size": "2.34 GB"
  }
}
```
   | 字段 | 类型 | 取值来源（精确） |
   | --- | --- | --- |
   | `app_version` | string | `config('app.version')` = `APP_VERSION` env，默认 `"1.0.0"`（`config/app.php:5`；Dockerfile `ENV APP_VERSION=${APP_VERSION}`） |
   | `php_version` | string | `phpversion()`（当前 SAPI 进程 PHP 版本） |
   | `php_sapi` | string | `php_sapi_name()`（FrankenPHP 下为 `"frankenphp"`；CLI 为 `"cli"`） |
   | `php_cli_version` | string | `PHP_VERSION` 常量（与 `php_version` 在同一进程内一致；源码注释称“CLI/任务运行时版本”，实际取的是当前进程常量，**只有 CLI 上下文才等于镜像 CLI 版本**；`tests/Feature/SystemInfoAccuracyTest.php:39+` 断言两者与 `phpversion()/PHP_VERSION` 一致） |
   | `laravel_version` | string | `app()->version()`（框架版本） |
   | `database_version` | string | `DB::connection()->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION)`（主库 `sqlite` 连接的 SQLite 库版本，如 `"3.45.1"`） |
   | `timezone` | string | `config('app.timezone')` = `APP_TIMEZONE`（默认 `"Asia/Shanghai"`，`config/app.php:71`） |
   | `time_now` | string | `Carbon::now()->toDateTimeString()` → `"YYYY-MM-DD HH:MM:SS"`（应用时区，非 ISO8601） |
   | `database_usage.favorite_lists` | int | `Cache::get('stat_favorite_lists', 0)`（`FavoriteList::count()` 缓存） |
   | `database_usage.videos` | int | `Cache::get('stat_videos', 0)`（`Video::count()`；SoftDeletes 生效，主库 `videos`） |
   | `database_usage.video_parts` | int | `Cache::get('stat_video_parts', 0)`（`VideoPart::count()`） |
   | `database_usage.danmaku` | int | `Cache::get('stat_danmaku', 0)`（`Danmaku::count() + DanmakuFile::sum('count')`，即遗留行 + 文件化索引条数） |
   | `database_usage.comments` | int | `Cache::get('stat_comments', 0)`（`Comment::count()`；拆分激活时查 `comments.sqlite`） |
   | `database_usage.emotes` | int | `Cache::get('stat_emotes', 0)`（`Emote::count()`；拆分激活时查 `comments.sqlite`） |
   | `database_usage.db_size` | string | `formatBytes(liveDatabaseSize())`：实时 `PRAGMA page_count × PRAGMA page_size`（主库 `sqlite` 连接）；失败回退 `database_path('database.sqlite')` 文件大小；再失败回退 `Cache::get('stat_db_size', 0)`（`SystemService.php:34,57-75`） |
   | `media_usage.videos_size` | string | `formatBytes(Cache::get('stat_videos_size', 0))`（`du -sb storage/app/public/videos` 缓存） |
   | `media_usage.images_size` | string | `formatBytes(Cache::get('stat_images_size', 0))`（`du -sb storage/app/public/images` 缓存） |
   - `formatBytes(int $bytes, $precision=2)`（`SystemService.php:77-86`）：单位 `['B','KB','MB','GB','TB','PB']`，1024 进制，`round($bytes,2).' '.$unit`（如 `"0 B"`、`"1.5 KB"`、`"2.34 GB"`；浮点转串会去掉末尾零）。
4. **数据库与文件逻辑**：计数**不实时查表**，全部读缓存（6 个 `stat_*` 键）；`db_size` 实时读主库 PRAGMA（O(1) 元数据），**不包含 `comments.sqlite` 与 `-wal`/`-shm` 体积**；`media_usage` 读每日任务缓存（`du -sb` 产物），缓存未命中为 `"0 B"`。刷新来源（`app:calculate-system-stats` + 模型事件 + 下载动作增量）见 §3.2。
5. **边界与异常行为**：缓存空/被清 → 计数全为 `0`（不自动回源），`db_size` 仍实时准确；`database_version` 在 PDO 取版本失败或非 SQLite 时可能为空串；`liveDatabaseSize()` 在 `DB::selectOne` 抛 `\Throwable` 时静默回退，不会让接口失败；`PRAGMA page_count×page_size` 包含空闲页（不等于磁盘文件字节数）；`media_usage` 在媒体目录不存在时为 `"0 B"`。

### 3.2 指标缓存口径与刷新矩阵（`/api/system/info` 专用）

| 缓存键 | 写入/刷新点 | 统计口径 | 漂移/注意 |
| --- | --- | --- | --- |
| `stat_favorite_lists` | `app:calculate-system-stats`；`FavoriteList::created/deleted` ±1 | `favorite_lists` 行数（主库） | 批量删除/事务回滚不触发事件 |
| `stat_videos` | 同上；`Video::created/deleted` ±1 | 主库 `videos` 非软删行数（`Video::count()` 含 SoftDeletingScope） | 软删触发 `deleted` 会 -1；`restore()` 不 +1；`forceDelete` 会再 -1；`purgeVideoData`/批量 `delete()` 不变 → 与 `Video::count()` 可能不一致直至每日重算 |
| `stat_video_parts` | 同上；`VideoPart::created/deleted` ±1 | `video_parts` 行数 | 同上 |
| `stat_danmaku` | 同上；`Danmaku::created/deleted` ±1 | `danmaku` 遗留行数 + `danmaku_files.count` 之和（`DanmakuFileStore::totalFileCount()`，`DanmakuFileStore.php:186-189`） | 文件化写入（`DanmakuFileStore::save`）批量删遗留行不触发事件、也不更新 `stat_danmaku` → 仅在每日重算后准确 |
| `stat_comments` | 同上；`Comment::created/deleted` ±1 | `Comment::count()`（拆分激活 → `comments.sqlite`） | 批量导入评论（`Comment::insert` 等）不触发事件 |
| `stat_emotes` | 同上；`Emote::created/deleted` ±1 | `Emote::count()`（拆分激活 → `comments.sqlite`） | 同上 |
| `stat_videos_size` | `app:calculate-system-stats`（`du -sb`）；下载视频/音频后 `Cache::increment` 文件字节 | `storage/app/public/videos` 目录总字节（`du -sb`） | 手工删文件不减缓存 |
| `stat_images_size` | `app:calculate-system-stats`；`DownloadImageService`/`CommentImageService` 写入后 `increment` | `storage/app/public/images` 目录总字节 | 同上 |
| `stat_db_size` | `app:calculate-system-stats`（SQLite `PRAGMA page_count×page_size` 或文件大小） | 仅作 `liveDatabaseSize()` 最终兜底；`/api/system/info` 正常路径不使用 | 旧值可能严重偏低，不应作为展示依据 |
| `sso.oidc.endpoints` | `SsoController::endpoints()` `cache()->remember(..., 3600, ...)` | OIDC 发现结果（4 个端点 URL） | TTL 1 小时 |

> `app:calculate-system-stats` 由每日 `system_stats` 任务触发（`routes/console.php:194-197`，默认 `daily 06:00`），也可经 `POST /api/system/maintenance/run-command` 的 `command=calc-stats` 立即执行。

### 3.3 `GET /api/system/media-usage` — 坏路由（当前 500）

1. **Method 与路径**：`GET /api/system/media-usage`（`routes/api.php:65` → `SystemController@getMediaUsage`，`SystemController.php:131-134`）。
2. **鉴权与参数**：受 §1.1 门禁保护；无参数。
3. **响应 JSON**：**无正常响应**。`SystemService` 不存在 `getMediaUsage()` 方法 → PHP `Error: Call to undefined method App\Services\SystemService::getMediaUsage()` → 框架渲染 `HTTP 500`（`APP_DEBUG=false` 时 `{"message":"Server Error"}`；debug 时含 `exception/file/line/trace`）。
4. **数据库与文件逻辑**：不执行任何查询（失败发生在方法解析阶段）。
5. **边界与异常行为**：前端 `resources/js/api/system.ts:27-29` 导出 `getMediaUsage()` 但全仓库无页面调用；Go 重构时可不实现该路由，或按 `/api/system/info` 的 `media_usage` 字段实现（现状是坏接口，需产品确认）。

---

## 4. 实时日志接口

### 4.1 `GET /api/system/logs` — 读取日志尾部

1. **Method 与路径**：`GET /api/system/logs`（`routes/api.php:44` → `SystemController@logs`，`SystemController.php:24-45`）。
2. **鉴权与参数**：受 §1.1 门禁保护。Query 参数 `type`（`$request->input('type', 'laravel')`，GET 即 query，默认 `laravel`；无校验、无枚举白名单）。
   白名单映射（硬编码）：`laravel` → `storage_path('logs/laravel.log')`（即 `/app/storage/logs/laravel.log`，对应 `config/logging.php:62-67` single 通道）；`supervisor` → `/var/log/supervisord.log`。其他任何 `type` → `$logFile = null`。
3. **响应 JSON**：始终 `HTTP 200`，裸对象仅一个 `data` 字段（**字符串**，不是数组）：
```json
{ "data": "[2026-12-25 23:59:00] production.INFO: ...\n[2026-12-25 23:59:01] production.INFO: ..." }
```
   - 文件存在：`exec('tail -n 1000 ' . escapeshellarg($logFile), $output)` 后 `implode("\n", $output)`（最多最后 1000 行，行间 `\n`，不带末尾换行；空文件 → `{"data":""}`）。
   - 文件不存在或未知 type：
```json
{ "data": "No logs found for [foo] at path: " }
```
     （`$logFile` 为 `null`，PHP 字符串插值输出空串；已知 type 但文件缺失则 `at path: /app/storage/logs/laravel.log`）。
4. **数据库与文件逻辑**：**不读写数据库**（不涉及任何 sqlite / `comments-db-split.json`）。只读文件系统：`storage_path('logs/laravel.log')` 与 `/var/log/supervisord.log`，通过系统 `tail` 子进程读取（不整体载入内存）。当前日志通道 `stack = ['single','stderr']`（`config/logging.php:55-60`），`single` 写到 `storage/logs/laravel.log`；`rotate_system_logs` 每日任务在文件 > 50MB 时用 `tail -n 5000` 瘦身（`routes/console.php:204-223`）。
5. **边界与异常行为**：
   - 未知 `type` / 文件不存在 / `$logFile === null` → HTTP 200 + 提示串（**不是 404**）。
   - 文件存在但无读权限 / `exec` 被禁用（`disable_functions`）→ `$output` 未定义或为空 → `implode` 得到 `""` 或警告；若 PHP 报未定义变量警告并返回 `null`，`implode("\n", null)` 在 PHP 8 抛 `TypeError` → 500（部署需保证 `exec` 可用，Dockerfile 未禁用）。
   - 日志含非法 UTF-8 字节时 `response()->json` 的 `json_encode` 失败 → Laravel 抛 `InvalidArgumentException` → 500（日志被截断写入的脏字节可触发）。
   - 只返回末 1000 行且非流式（前端 `LogView.vue:434` 每 5 秒轮询）。
   - 无鉴权时该接口会读取并输出服务器日志（含配置脱敏后的敏感线索），依赖登录门禁保护。

### 4.2 `POST /api/system/logs/clear` — 清空日志文件

1. **Method 与路径**：`POST /api/system/logs/clear`（`routes/api.php:46` → `SystemController@clearLogs`，`SystemController.php:50-71`）。
2. **鉴权与参数**：受 §1.1 门禁保护。Body JSON/参数 `type`（`$request->input('type', 'laravel')`，默认 `laravel`；无校验，同样只认 `laravel`/`supervisor`）。
3. **响应 JSON**：
   - 成功：`HTTP 200` `{"success": true, "message": "日志已清空"}`。
   - 文件不存在或 `type` 未知：`HTTP 404` `{"success": false, "message": "日志文件不存在"}`（注意 HTTP 404 但仍是该 JSON 信封，不是 Laravel 默认 404 页）。
   - `file_put_contents` 抛异常（如权限不足）：`HTTP 500` `{"success": false, "message": "清空失败: <异常信息>"}`（仅 catch `\Exception`）。
4. **数据库与文件逻辑**：不读写数据库。对白名单文件执行 `file_put_contents($logFile, '')`（**原地截断为 0 字节**，不删除文件、不轮转、不动 `supervisord.log` 以外的日志）。既不清空 `storage/logs` 下其它 Laravel 日志（如 `laravel.log.1`），也不清空 `stderr` 输出。
5. **边界与异常行为**：`type` 未知 → 404；文件不存在 → 404；清空后并发写日志可能立即有新行写入（前端 `LogView.vue:262-267` 等 500ms 后重新拉取）；无频率限制；`APP_ENV`/`--force` 等无确认机制。

---

## 5. `download_queue` 与队列维护工具箱

### 5.1 `GET /api/download-queue` — 队列列表（过滤 + 偏移分页 + 统计）

1. **Method 与路径**：`GET /api/download-queue`（`routes/api.php:68` → `DownloadQueueController@index`，`app/Http/Controllers/DownloadQueueController.php:17-58`）。
2. **鉴权与参数**：受 §1.1 门禁保护。Query 参数（**全部无校验**，直接 `(int)` 强转/原样使用）：
   | 参数 | 类型 | 默认 | 说明 |
   | --- | --- | --- | --- |
   | `status` | string | `pending,running` | 逗号分隔状态列表，`array_filter(explode(',', $status))`；空串 `""` 得到 `[]` → **不加 `whereIn`（返回所有状态）**；元素不 trim（`"pending, running"` 中 `" running"` 匹配不到）；不校验枚举 |
   | `page` | int | `1` | `offset = (page - 1) * per_page`（`page<=0` 时为负 offset，SQLite 按 0 处理；非数字强转 0） |
   | `per_page` | int | `30` | `LIMIT per_page`（`0` → 返回空 `list` 但 `total` 仍为总数；负数行为由 SQLite LIMIT 决定） |
3. **响应 JSON**：`HTTP 200` 裸对象 `{list, total, stat}`（**无分页器 URL 字段**）：
```json
{
  "list": [
    {
      "id": 101,
      "type": "video",
      "video_id": 1001,
      "video_part_id": 2001,
      "status": "pending",
      "priority": 5,
      "error_msg": null,
      "scheduled_at": null,
      "completed_at": null,
      "created_at": "2026-12-25 10:00:00",
      "video_title": "示例视频标题",
      "video_cover": {
        "id": 7,
        "type": "video",
        "url": "https://i0.hdslb.com/bfs/archive/xxx.jpg",
        "filename": "abc123.webp",
        "path": "covers/abc123.webp",
        "mime_type": "image/webp",
        "size": 45678,
        "width": 1280,
        "height": 720,
        "created_at": "2026-10-24T04:00:00.000000Z",
        "image_url": "/storage/covers/abc123.webp",
        "pivot": {
          "coverable_type": "App\\Models\\Video",
          "coverable_id": 1001,
          "cover_id": 7,
          "created_at": "2026-10-24T04:00:00.000000Z",
          "updated_at": "2026-10-24T04:00:00.000000Z"
        }
      },
      "video_bvid": "BV1xx411c7mD",
      "video_type": 2
    }
  ],
  "total": 1,
  "stat": { "pending": 1, "running": 0, "done": 0, "failed": 0, "cancelled": 0 }
}
```
   逐字段说明（**列表项固定 14 个键，顺序同下；无 `unique_key`/`retry_count`/`updated_at`**）：
   | 字段 | 类型 | 来源与形态 |
   | --- | --- | --- |
   | `id` | int | `download_queue.id` |
   | `type` | string | `video` / `audio` |
   | `video_id` | int | `download_queue.video_id` |
   | `video_part_id` | int \| null | audio 任务为 `null` |
   | `status` | string | `pending` / `running` / `done` / `failed` / `cancelled` |
   | `priority` | int | 默认 `0` |
   | `error_msg` | string \| null | 失败/重试时 `mb_substr($error,0,500)`；`done`/`pending` 时通常 `null` |
   | `scheduled_at` | string \| null | DB 原串 `"YYYY-MM-DD HH:MM:SS"`（进入 running 时写 `now()`）或 `null` |
   | `completed_at` | string \| null | done/failed 时 `now()` 原串，否则 `null` |
   | `created_at` | string | DB 原串 `"YYYY-MM-DD HH:MM:SS"`（非 ISO） |
   | `video_title` | string \| null | `$item->video?->title`；`video` 缺失或已软删（SoftDeletingScope）→ `null` |
   | `video_cover` | object \| null | `$item->video?->cover_info` → `Cover` 模型对象（含 `pivot` 与追加的 `image_url`）：键 `id,type,url,filename,path,mime_type,size,width,height,created_at,image_url` + `pivot{coverable_type,coverable_id,cover_id,created_at,updated_at}`；无本地封面或视频缺失 → `null`。`image_url` = `Storage::url(path)`（根部署 `/storage/covers/...`，子路径部署 `{base}/storage/covers/...`） |
   | `video_bvid` | string \| null | `$item->video?->bvid` |
   | `video_type` | int \| null | `$item->video?->type`（`2` 普通视频 / `12` 音频） |
4. **数据库与文件读取逻辑**：主库 `database.sqlite` 单表查询 `download_queue` + `with(['video:id,title,cover,type,bvid'])` 一次性预加载 `videos`（**不含 `comments.sqlite`，不涉及 `comments-db-split.json`**）。排序规则：`ORDER BY CASE status WHEN 'running' THEN 0 WHEN 'pending' THEN 1 ELSE 2 END, priority DESC, id DESC`（`DownloadQueueController.php:25-29`）；`total = (clone $query)->count()` 与列表用同一过滤条件；`offset/limit` 手工分页。`video` 关系为 `belongsTo(Video::class,'video_id','id')`（`DownloadQueue.php:44-47`），`Video` 的全局 `SoftDeletingScope` 排除 `deleted_at IS NOT NULL`；`coverImage` morphToMany 通过 `coverables`（`coverable_type='App\\Models\\Video'`）查 `covers`，HTTP（非 CLI）下由 `LocalImagePrioritizerTrait` 全局 scope `with('coverImage')` 预加载（`app/Traits/LocalImagePrioritizerTrait.php:13-21`）。`stat` 来自 `DownloadQueueService::getStat()`：`SELECT status, COUNT(*) cnt FROM download_queue GROUP BY status` 后映射五状态（缺失补 0，`app/Services/DownloadQueueService.php:322-335`）。
5. **边界与异常行为**：空表 → `{"list":[],"total":0,"stat":{全 0}}`（HTTP 200）；`status` 传入不存在的值 → 空列表；`page` 超出范围 → 空列表；`download_queue.video_id` 指向不存在的视频（无外键）或已软删 → `video_title/video_cover/video_bvid/video_type` 均为 `null`；`video` 在 HTTP 下自动 eager load 时仍会为每页的 `coverables` 触发一次额外查询（批量）、若处于 CLI/测试上下文（`runningInConsole()` 为真实）则无全局 scope，逐行懒加载 `coverImage`（N+1，但结果一致）；模型 `toArray()` 中 `cover_image` 键因 `unset($array['coverImage'])` 失效（键名实际是 `cover_image`）不影响本接口，因控制器只取 `cover_info` 并显式映射 14 键。

### 5.2 `GET /api/download-queue/stat` — 队列统计

1. **Method 与路径**：`GET /api/download-queue/stat`（`routes/api.php:69` → `DownloadQueueController@stat`，`DownloadQueueController.php:91-94`）。
2. **鉴权与参数**：受 §1.1 门禁保护；无参数。
3. **响应 JSON**：`HTTP 200` 裸对象，5 个键恒存在、值为 int：
```json
{ "pending": 3, "running": 1, "done": 120, "failed": 2, "cancelled": 4 }
```
4. **数据库与文件逻辑**：主库 `download_queue` 全表 `GROUP BY status` 计数（`DownloadQueueService::getStat()`，`DownloadQueueService.php:322-335`），其他状态值（若手写库出现）不返回；不使用缓存、不涉及 `comments.sqlite`。
5. **边界与异常行为**：空表/状态缺失 → 全部 `0`（int，不是 `null`）；无分页、无过滤参数；数据库异常 → 500。

### 5.3 `POST /api/download-queue/{id}/cancel` — 取消任务

1. **Method 与路径**：`POST /api/download-queue/{id}/cancel`（`routes/api.php:70` → `DownloadQueueController@cancel`，`DownloadQueueController.php:63-67`）。路由参数 `{id}` 绑定到 `int $id`（无模型绑定）。
2. **鉴权与参数**：受 §1.1 门禁保护。无 body/query 参数；`{id}` 必须为数字字符串（PHP 弱类型转换），非数字（如 `abc`）会抛 `TypeError` → 500。
3. **响应 JSON**：始终 `HTTP 200`，仅一个布尔字段：
```json
{ "success": true }
```
   失败（记录不存在、或状态不是 `pending`）→ `{"success": false}`（仍 HTTP 200）。
4. **数据库逻辑**：主库 `download_queue`。`DownloadQueueService::cancel($id)`：`SELECT * FROM download_queue WHERE id = ? LIMIT 1`；仅当存在且 `status === 'pending'` 时 `UPDATE download_queue SET status='cancelled', updated_at=? WHERE id=?`（`app/Services/DownloadQueueService.php:249-258`）。不写 `completed_at`、不写 `error_msg`、不删除行、不涉及 `comments.sqlite`。
5. **边界与异常行为**：不存在 → `success:false`（无 404）；`running`/`done`/`failed`/`cancelled` → `success:false`（不可取消，前端只在 pending/running 的“待下载”页签提供按钮，`DownloadQueueView.vue:295-311`）；**不触发 Redis 通知/Job 派发**，只改表；并发取消同一行以最后一次 update 为准（无条件 update，两个请求都返回 true 的竞态存在：先读后写非原子）。

### 5.4 `POST /api/download-queue/{id}/retry` — 重试失败/已取消任务

1. **Method 与路径**：`POST /api/download-queue/{id}/retry`（`routes/api.php:71` → `DownloadQueueController@retry`，`DownloadQueueController.php:72-76`）。
2. **鉴权与参数**：同 §5.3（`{id}` 数字；无 body）。
3. **响应 JSON**：始终 `HTTP 200` `{ "success": true }` 或 `{ "success": false }`。
4. **数据库逻辑**：主库 `download_queue`。`DownloadQueueService::retry($id)`：仅存在且状态为 `failed` 或 `cancelled` 时更新 `status='pending', retry_count=0, error_msg=null, scheduled_at=null, completed_at=null, updated_at=now()`（`DownloadQueueService.php:263-278`）；`unique_key` 不变（若已有同 `unique_key` 的 `pending`/`running` 行，`updateOrCreate` 逻辑不参与，直接按 id 更新，可能造成同 key 多状态并存的风险不在此处处理）。
5. **边界与异常行为**：`pending`/`running`/`done` 或不存在的 id → `success:false`（无 404）；**不派发 Job、不 push Redis**，需等 `app:process-download-queue` 每分钟调度（或 `DownloadVideoJob` 完成触发的 `TriggerProcessDownloadQueueJob`）才会被取出；重置 `retry_count=0` 会重新获得最多 `MAX_RETRIES=3` 次失败重试机会。

### 5.5 `POST /api/download-queue/{id}/priority` — 调整优先级

1. **Method 与路径**：`POST /api/download-queue/{id}/priority`（`routes/api.php:72` → `DownloadQueueController@priority`，`DownloadQueueController.php:81-86`）。
2. **鉴权与参数**：受 §1.1 门禁保护。Body JSON：`priority`（`required|integer|min:0|max:9999`），缺省/非整数/越界 → **HTTP 422** `{"message":"<英文>","errors":{"priority":["..."]}}`。`{id}` 非数字 → 500。
3. **响应 JSON**：校验通过后始终 `HTTP 200` `{ "success": true }` 或 `{ "success": false }`。
4. **数据库逻辑**：`DownloadQueueService::setPriority($id, (int)$priority)`：`SELECT ... WHERE id=?`；存在则 `UPDATE download_queue SET priority=?, updated_at=? WHERE id=?`（`DownloadQueueService.php:283-292`）。不限制状态（对 running/done 也生效）、不改排序字段以外的任何列、不涉及 `comments.sqlite`。排序权重见 §5.1（`priority DESC`，其次 `CASE status running=0/pending=1/else=2`，再 `id DESC`）。
5. **边界与异常行为**：不存在 → `success:false`；`priority` 为数字字符串 `"5"` 通过 `integer` 校验并入库为 5；传入 `null`/`""` → 422；无上限之外的语义（9999 封顶）；不触发 Redis 通知；前端成功后本地按 `priority desc, id asc` 重排（与后端 `id desc` 次序相反，属前端展示差异，`DownloadQueueView.vue:333-345`）。

### 5.6 `download_queue` 表调度与维护口径（非 HTTP 接口）

- **状态机**（`app/Models/DownloadQueue.php:9-37`）：`pending → running`（`ProcessDownloadQueue` 事务内 `markRunning` 并写 `scheduled_at=now()`）→ `done`（`markDoneByVideoPart/ByAudio`，写 `completed_at=now(), error_msg=null`）/ `failed`（重试耗尽：`retry_count >= MAX_RETRIES(3)` 时写 `status=failed,retry_count,completed_at=now(),error_msg=mb_substr(...,0,500)`）；`pending → cancelled`（用户取消）；限流归还（`markPendingByVideoPart/ByAudio`：`running → pending`，不增 `retry_count`）；Job 失败未耗尽（`markRetryOrFailedByVideoPart/ByAudio`：`pending` + `retry_count+1` + `error_msg="[retry N] ..."`）。
- **unique_key**：`"{type}:{id}"`；video 用 `video_part_id`、audio 用 `video_id`（`DownloadQueue::buildUniqueKey`，`DownloadQueueService.php:27,62`）；入队前检查同 key 且 `status IN (pending,running)` 则跳过（`:29-35,64-70`）；`updateOrCreate(['unique_key'=>...], ...)` 复用旧行（含 done/failed/cancelled 行）。
- **调度**：`routes/console.php:182-189` 每分钟 `app:process-download-queue`（受 `scheduled_tasks.download_queue.enabled` 闸门控制，默认 `everyMinute`）：先 `resetStuckTasks()`（`running` 且 `scheduled_at < now()-STUCK_TIMEOUT(600s)` 重置为 `pending`，`error_msg='Reset: stuck timeout'`），再检查 B 站风控暂停（`BilibiliSuspendService::getSuspendEndTime()`），再按 `services.bilibili.download_concurrency`（默认 10）计算空槽，事务内 `getNextBatch($slots)`（`status=pending ORDER BY priority DESC, id ASC LIMIT slots`）→ `markRunning` → 派发 `DownloadVideoJob`（`default` 队列）或 `DownloadAudioJob`；找不到分P/音频时直接标记 `failed`（`error_msg='VideoPart not found'`/`'AudioPart not found'`）；约 1% 概率执行 `cleanupHistory(7)`（删除 `done`/`cancelled` 且 `updated_at < now()-7 天` 的行）。`DownloadVideoJob` 完成后 `TriggerProcessDownloadQueueJob::dispatch()->delay(1s)->onQueue('fast')` 立即唤醒（`app/Jobs/DownloadVideoJob.php:48-50`）。
- **不涉及** `comments.sqlite`；`download_queue` 与 `videos`/`video_parts`/`audio_parts` **无外键约束**（schema 无 FK）。

### 5.7 `GET /api/system/queue-stats` — Redis 队列积压统计

1. **Method 与路径**：`GET /api/system/queue-stats`（`routes/api.php:48` → `SystemController@queueStats`，`SystemController.php:76-129`）。
2. **鉴权与参数**：受 §1.1 门禁保护。Query 参数 `queue`（`$request->input('queue','default')`，默认 `default`；**无校验、无枚举**，原样拼进 Redis 键 `queues:{queue}`）。
3. **响应 JSON**：`HTTP 200` 裸对象：
```json
{
  "data": [
    { "name": "DownloadVideoJob", "count": 3 },
    { "name": "Unknown", "count": 1 }
  ],
  "queue_total": 4,
  "sampled": 4
}
```
   - `queue_total`：`LLEN queues:{queue}`（int，真实积压总数，含超出抽样的部分）。
   - `sampled`：`count($jobs)`，本次实际取回并解析的条数 = `min(queue_total, 500)`（`LRANGE queues:{queue} 0 499`）。
   - `data`：按 payload 的 `displayName` 统计的任务类型构成，名称 = `explode('\\', $displayName)` 后 `end()` 的**最后一段**（如 `App\Jobs\X` → `X`；本仓库多数 Job 的 `displayName()` 返回带视频标题/分P的动态串，因此会按完整字符串分组）；`displayName` 缺失/为 `null` → `"Unknown"`；按 `count` **降序**（`arsort`）后映射为 `[{name,count}]`；空队列 → `"data":[]`、`"queue_total":0`、`"sampled":0`。
   - Redis 异常时：`HTTP 500` `{"error":"<异常消息>"}`（仅一层 `error`，无 `message`）。
4. **数据库与文件逻辑**：**不读任何 sqlite 表**（不涉及 `download_queue`/`comments.sqlite`/`comments-db-split.json`）；读取 Redis：`app('queue')->connection('redis')->getRedis()->connection()` → Laravel `RedisQueue` 连接 `redis`（`config/queue.php:66-72`，底层 `connection=default`，`config/database.php:189-197`，默认 DB `REDIS_DB=3`，键前缀 `REDIS_PREFIX`/`database.redis.options.prefix`）。`queue_total` 用 `LLEN` O(1)；`jobs` 用 `LRANGE 0 499` 只抽样前 500 条（源码注释：旧版 `LRANGE 0 99999` 内存峰值数十 MB，已改为 500 抽样，`SystemController.php:88-92`）。payload 解码 `json_decode($jobJson, true)` 后取 `displayName`。
5. **边界与异常行为**：
   - 队列不存在/为空 → `{data:[], queue_total:0, sampled:0}`（HTTP 200）。
   - `queue` 传非 List 类型键（如 `queue=foo` 命中 String key）→ Redis `WRONGTYPE` 异常被捕 → 500 `{error:...}`；`queue` 可含任意字符（如冒号）→ 直接作为键的一部分，无白名单（Go 侧建议校验 `^[a-zA-Z0-9_-]+$`）。
   - Job payload 无 `displayName` 字段（未定义 `displayName()` 方法的 Job）→ 计为 `Unknown`；非法 JSON payload → `json_decode` 得 `null` → `?? 'Unknown'` 安全 → `Unknown`。
   - 前端 `LogView.vue:274-291` 读取 `res.data`（数组）、`res.queue_total`、`res.sampled`（并兼容 `res.data.data` 旧包装）；`resources/js/api/system.ts:23-25` 默认 `queue='default'`。
   - 统计仅覆盖前 500 条的构成，`queue_total` 与 `data` 之和可能不等（前端会同时展示提示）。

### 5.8 `GET /api/system/maintenance/metadata` — 运维工具箱元数据

1. **Method 与路径**：`GET /api/system/maintenance/metadata`（`routes/api.php:52` → `SystemController@getMaintenanceMetadata`，`SystemController.php:139-183`）。
2. **鉴权与参数**：受 §1.1 门禁保护；无参数。
3. **响应 JSON**：`HTTP 200`：
```json
{
  "success": true,
  "data": {
    "favs": [ { "id": 1, "name": "默认收藏夹" } ],
    "subs": [ { "id": 2, "name": "某 UP 主" } ],
    "queues": ["default","fast","slow","comments","comments-batch","transcode","bilibili-rate-limit"]
  }
}
```
   - `favs`：`FavoriteList::all()` 映射 `{id: int, name: $item->title ?? $item->name ?? 'Unknown'}`（`favorite_lists.title` 为真实列，实际恒为标题）。
   - `subs`：`Subscription::all()` 映射 `{id: int, name: $item->name ?? $item->title ?? 'Unknown'}`（`subscriptions.name` 为真实列）。
   - `queues`：`array_values(array_unique(array_merge($baseQueues, $fromEnvironments, $fromDefaults)))`，`$baseQueues = ['default','fast','slow','comments','comments-batch','transcode']` 固定在前；再遍历 `config('horizon.environments')` 与 `config('horizon.defaults')` 的每个 supervisor 的 `queue`（数组或逗号字符串拆开）追加；当前配置可产生 `bilibili-rate-limit`（`config/horizon.php:191-250`）。顺序按合并先后去重。
4. **数据库与文件逻辑**：主库 `favorite_lists`、`subscriptions` 全表读取（`FavoriteList::all()`/`Subscription::all()`，各 1 次查询，无排序、无分页、**不触发**模型 `cover_info` 访问器——映射只取 `title/name/id`）；不读 `comments.sqlite`、不受 `comments-db-split.json` 影响；不读文件；`queues` 来自 `config/horizon.php` 静态配置（与 Redis 实际连接无关）。
5. **边界与异常行为**：空表 → `favs:[]`/`subs:[]`；任何 `\Exception` → `HTTP 500` `{"success":false,"message":"<异常消息>"}`；`horizon.php` 缺失/无 `environments` → 至少返回 6 个基础队列；非 CLI 下 `FavoriteList::all()`/`Subscription::all()` 会触发 `LocalImagePrioritizerTrait` 全局 scope `with('coverImage')`（额外 `coverables`/`covers` 查询，虽未使用）——大数据量时成本随收藏夹/订阅数量线性增长。

### 5.9 `POST /api/system/maintenance/run-command` — 执行运维维护命令

1. **Method 与路径**：`POST /api/system/maintenance/run-command`（`routes/api.php:50` → `SystemController@runMaintenanceCommand`，`SystemController.php:188-322`）。
2. **鉴权与参数**：受 §1.1 门禁保护。**无 `validate()`**，参数由 `$request->input(...)` / `$request->boolean(...)` 直接读取；核心字段 `command`（string，必填；未知/缺省走 default 分支）。
   | `command` | 其他参数（来源：`$request->input/boolean`） | 实际调用（`Artisan::call` / `exec`） | 同步动作/异步副作用 |
   | --- | --- | --- | --- |
   | `sync-fav-list` | 无 | `app:sync-media --fav-list` | 派发 `UpdateFavListJob`（队列） |
   | `sync-target` | `type`（`fav` → `--fav-videos`；其他任何值/缺省 → `--subscriptions`）、`favId`（filled 时 → `--fav=<value>`）、`page1`（boolean 真 → `--fav-page=1`） | `app:sync-media` + 上述选项 | type=fav：对指定/全部收藏夹派发 `UpdateFavVideosJob`（每页 1 个 Job，`favId` 过滤；`page1=true` 只第 1 页）；type=sub：**忽略 `favId`**，走 `updateSubscriptions()` 更新全部订阅（未传 `--subscription`） |
   | `sync-all-favs` | 无 | `app:sync-media --fav-videos` | 对全部收藏夹所有分页派发 `UpdateFavVideosJob` |
   | `sync-all-subs` | 无 | `app:sync-media --subscriptions` | 更新全部订阅（派发 `UpdateSubscriptionJob` 或同步策略） |
   | `scan-cover` | `target`（原样 → `--target`，可空） | `app:scan-cover-image --target=<target>` | 应用内扫描并 `dispatch(DownloadCoverImageJob)`（队列）；`target=favorite` 为收藏夹封面等 |
   | `make-readable` | 无 | `app:make-human-readable-names` | 同步（请求内）整理硬链接/可读文件名 |
   | `transcode-all` | 无 | `app:transcode-all` | 先查 `transcode_video_enabled` 设置（非 `on` 则跳过），再 `dispatch(TranscodeVideoJob)`（`transcode` 队列） |
   | `download-comments` | 无 | `app:download-all-comments` | 查 `download_comments_enabled`（≠`on` 跳过）；按策略向 `comments` / `comments-batch` 队列 `dispatch(DownloadCommentsJob)` |
   | `download-tags` | 无 | `app:download-tags` | 派发 `DownloadVideoTagsJob` |
   | `download-danmaku` | 无 | `app:danmaku-download` | 先查 `danmaku_download_enabled`（≠`on` 跳过）；筛选缺失/失效视频分P后 `dispatch(DownloadDanmakuJob)` |
   | `update-stats` | 无 | `app:update-video-stats`（未传 `--auto-update/--force/--sleep`） | 默认模式只选 `view=0 OR duration=0` 且 `invalid=0` 的视频，`dispatch(PullVideoInfoJob)` 并按 `sleep`（命令默认 5）设置延迟 |
   | `clear-queue` | `queue`（字符串；`all` 特殊分支） | `queue=all` → `Artisan::call('queue:flush')`；否则正则 `^[a-zA-Z0-9_-]+$` 校验后 `exec("php {base_path('artisan')} horizon:clear --queue=".escapeshellarg($queue))` | 见 §0.3 第 11 条：`all` 实际清空**失败任务**（`queue.failer->flush()`）；单队列为 `horizon:clear`（production 缺 `--force` 被取消；stdout/exit code 忽略） |
   | `calc-stats` | 无 | `app:calculate-system-stats` | 同步全量统计并写 `stat_*` 缓存（§3.2） |
   | `danmaku-migrate` | `limit`（int，默认 `200`，作为 `--limit` 传入；命令自身默认 `--limit=0` 不限） | `app:danmaku-migrate-to-files --limit=<limit>` | 同步：将 `danmaku` 遗留行合并写入 `danmaku/{cid}.json.gz` + 更新 `danmaku_files` + 删遗留行 |
   | `comments-backfill` | 无 | `app:comments-backfill-users` | 同步：评论用户信息回填 `comment_users`（只加不删；按拆分标记走 `comments.sqlite`） |
   | `comments-reclaim` | `vacuum`（boolean） | `app:comments-reclaim-space --vacuum=<bool>` | 同步：先调 `app:comments-backfill-users`，再清空 `comments.uname/avatar` 并压缩 `emotes`；`vacuum=false` 时命令内不执行 VACUUM，为真时再调 `app:database-maintenance --vacuum` |
   | `db-vacuum` | 无 | `app:database-maintenance --vacuum=true` | 同步：主库 WAL checkpoint + `VACUUM` + `ANALYZE`（大库耗时数分钟并阻塞写入） |
   | `cleanup-orphans` | `force`（boolean） | `app:cleanup-orphan-data --force=<bool>` | 同步：`force=false`（含缺省）仅报告（统计软删视频/孤儿关联）；`force=true` 才真正删除 |
   | 其他/缺省 | — | — | 返回 400 `{"success":false,"message":"未知命令"}` |
3. **响应 JSON**：
   - 已知命令（无论底层退出码）：`HTTP 200` `{"success": true, "message": "命令 [<command>] 触发成功，请查看日志关注进度。"}`。
   - 未知命令/缺省：`HTTP 400` `{"success": false, "message": "未知命令"}`。
   - 命令抛 `\Exception`（含 `clear-queue` 正则拦截生成的 `Exception("安全警告：检测到非法的队列名称参数，操作已拦截！")`）：`HTTP 500` `{"success": false, "message": "执行失败: <异常消息>"}`。
4. **数据库与文件逻辑**：控制器本身不直接读写数据库，全部委托给上述 Artisan 命令（各命令的库归属见命名字段：主库 `database.sqlite`；涉及评论的命令经 `Comment`/`CommentUser`/`Emote` 模型 trait 与 `comments_db()` 按 `comments-db-split.json` 路由到 `comments.sqlite`；`danmaku-migrate` 同时写 `storage/app/public/danmaku/*.json.gz`）；`clear-queue` 调用外部 `php artisan` 子进程与本机 `horizon:clear`；`AppServiceProvider` 的 PRAGMA 连接解析保证子进程与 HTTP 进程都使用 WAL/busy_timeout。调用前 `set_time_limit(0)` 防止 PHP 30 秒超时。
5. **边界与异常行为**：
   - **同步阻塞**：命令未结束时 HTTP 请求不返回；前端 `LogView.vue:369-398` 提示“耗时任务可能超时”，并忽略 fetch 异常。
   - `Artisan::call` 使用 `setCatchExceptions(false)` 的 Laravel Console Application（`vendor/laravel/framework/src/Illuminate/Console/Application.php:77`）→ 命令抛出的异常会冒泡；控制器只 `catch (\Exception)`，`Error`/`TypeError` 等 `\Throwable` 走框架默认 500（`{"message":"Server Error"}` 或 debug 栈）。
   - **退出码被忽略**：命令返回 `FAILURE`（如 `app:sync-media` 无动作、`danmaku-migrate` 存储目录不可用）仍返回 `success:true`（只有异常才反映为 500）。
   - `sync-target` 的 `favId` 对订阅类型无效（见上表）；`type` 缺省即按订阅分支执行。
   - `danmaku-migrate` 的 `limit` 传 `0` 表示不限（`--limit=0` 命令语义）；负数/非数字被 `(int)` 强转为 0/0。
   - `clear-queue` 的 `queue` 缺失/空串 → 正则不通过 → 500；`queue=all` 不会清空 Redis 里 pending 队列（详见 §0.3 第 11 条），其实际删除的是失败任务（`QUEUE_FAILED_DRIVER` 默认 `database-uuids` → 主库 `failed_jobs` 表，`config/queue.php:110-115`；若配 `QUEUE_FAILED_DRIVER=null` 则无效果）。
   - 无频率限制、无确认弹层（确认仅在前端 `execCmdConfirm`），任意已登录用户可触发 `db-vacuum`/`cleanup-orphans` 等高影响操作。

---

## 6. Authentik OIDC（`SSO_*`）认证回调与登出

> 本组 3 条路由在 `routes/web.php:8-10`（**web 组**：`StartSession`、`EncryptCookies`（`sso_ticket` 例外）、`ValidateCsrfToken`、`SubstituteBindings`、`ApplyBasePathMiddleware`、`CheckDatabaseIsOkMiddleware`、`CheckCanUpgradedFromRedisMiddleware`、`EnsureSsoAuthenticated`），路径以 `auth/` 开头被门禁放行（§1.1）。**路由注册不受 `SSO_ENABLED` 控制**（仅业务行为/门禁受开关影响）。与 `SSO_ENABLED` 相关但属于认证模块的其它路由：`/auth/login`、`/auth/logout`（密码登录，`PasswordLoginController`）、`/auth/local` 与 `/?local=true`（隐藏本地登录，`LocalLoginController`）、`/auth/sso/redirect|callback|logout` 之外还有 `routes/web.php:34-41` 的 SPA 兜底 `GET/POST /{any}`（POST 为 302 到同路径 GET）。本文档只展开 SSO 三条。

### 6.0 `SSO_*` 配置项与端点发现（源：`config/sso.php`、`SsoController.php:33-71,163-168`）

| 环境变量 | 配置键 | 默认值 | 说明 |
| --- | --- | --- | --- |
| `SSO_ENABLED` | `sso.enabled` | `false` | 裸 `env()`（非 `filter_var`）；门禁与 `SsoUrl::base()` 的总开关；`off`/`no` 等字符串会被 `(bool)` 当 `true`（§0.3 第 16 条） |
| `SSO_ISSUER` | `sso.issuer` | `''` → 配置中 `rtrim(...,'/').'/'` = `'/'` | OIDC 颁发者；发现文档 `{issuer}.well-known/openid-configuration`（注意末尾 `/` 后直接拼 `.well-known`） |
| `SSO_CLIENT_ID` | `sso.client_id` | `''` | authentik Client ID；缺失时 `/auth/sso/redirect` 500；`/auth/sso/logout` 仍 302（空 `client_id` 被 `array_filter` 过滤，不出现在 query） |
| `SSO_CLIENT_SECRET` | `sso.client_secret` | `''` | token 交换表单中的 `client_secret` |
| `SSO_REDIRECT_URI` | `sso.redirect_uri` | `''` | 完整外部回调地址；未配时 `SsoController::redirectUri()` 回退 `url('/auth/sso/callback')`（`APP_URL` + 路径）；同时用于推导 `base_path`（去掉 `/auth/sso/callback` 后缀，`config/sso.php:5-9`） |
| `SSO_BASE_PATH` | `sso.base_path` | 由 `SSO_REDIRECT_URI` 推导（可能 `''`） | 子路径前缀（如 `/mybili`），显式配置优先；`SsoUrl::base()` 仅在 `sso.enabled` 为真时采用（§1.3） |
| `SSO_POST_LOGOUT_REDIRECT_URI` | `sso.post_logout_redirect_uri` | `''` | 登出后回跳；空则不带该 query 参数 |
| `SSO_SCOPE` | `sso.scope` | `'openid profile email'` | authorize `scope` |
| `SSO_TICKET_TTL_HOURS` | `sso.ticket_ttl_hours` | `24` | `(int)`；票据 `exp = time() + max(1, ttl)*3600`，Cookie `Max-Age = ttl*60` 分钟 |

**端点解析（发现优先、失败回退派生，结果缓存 1 小时）**（`app/Http/Controllers/SsoController.php:33-71`）：
- `endpoints()` = `cache()->remember('sso.oidc.endpoints', 3600, fn)`：先 `Http::timeout(5)->get($issuer.'.well-known/openid-configuration')`；若 2xx 且 JSON 含非空 `authorization_endpoint` → 用 `array_merge($fallback, array_intersect_key($json, $fallback))`（即仅取 `authorization_endpoint`/`token_endpoint`/`userinfo_endpoint`/`end_session_endpoint` 四个键覆盖回退值）；否则记录 warning（`[SSO] OIDC 发现失败/异常，回退派生端点`）并返回 `$fallback`。
- `$fallback` = `issuer.'authorize/'`、`issuer.'token/'`、`issuer.'userinfo/'`、`issuer.'end_session/'`（issuer 已带尾 `/`）。
- 实测（`tests/Feature/SsoAuthTest.php`）：默认 issuers 如 `https://paccu.cn/authentik/application/o/mybili/` 回退到 `.../mybili/authorize/`；新版 authentik 发现文档可能给出不带 slug 的 `.../o/authorize/` 与连字符 `.../mybili/end-session/`，实现必须逐字使用发现结果（不可自行拼后缀）。
- `endpoint('authorize'|'token'|'userinfo'|'end_session')` 映射到上述 4 个键；发现失败/缺键时取 `''`（`endpoint('authorize')` 为 `''` 时 redirect URL 以 `?` 开头）。
- `cache()` 使用默认缓存 store（§1.6），键 `sso.oidc.endpoints`（前缀 `CACHE_PREFIX`）。

### 6.1 `GET /auth/sso/redirect` — 跳转 authentik 授权页

1. **Method 与路径**：`GET /auth/sso/redirect`（`routes/web.php:8` → `SsoController@redirect`，`SsoController.php:76-97`）。
2. **鉴权与参数**：web 组但 `auth/*` 路径被 `EnsureSsoAuthenticated` 放行；**无登录要求**；无 query/body 参数。行为前置：`config('sso.client_id')` 为空串 → `abort(500, 'SSO 未配置：缺少 SSO_CLIENT_ID')`（HTML 错误页或 JSON，取决于 `Accept`）。
3. **响应**：成功 `HTTP 302`，`Location` = 绝对授权 URL（`redirect()->away($authorizeUrl)`）；URL query 顺序固定（`http_build_query`）：
   `authorization_endpoint?client_id=<SSO_CLIENT_ID>&redirect_uri=<redirectUri()>&response_type=code&scope=<SSO_SCOPE>&state=<32位随机>&nonce=<32位随机>`（`redirect_uri` 经 urlencode 如 `https%3A%2F%2Fpaccu.cn%2Fmybili%2Fauth%2Fsso%2Fcallback`；`scope=openid+profile+email`）。
   同时写 session：`sso_state=<state>`、`sso_nonce=<nonce>`（`$request->session()->put([...])`，server 侧 session；`.env.example:48` `SESSION_DRIVER=redis`）。
   无 JSON body。
4. **数据库与文件逻辑**：不读数据库、不读文件；session 写入（`sessions` 表或配置的 redis/database 会话存储，取决于 `SESSION_DRIVER`）；缓存读取/写入 `sso.oidc.endpoints`；出站 HTTP 仅 OIDC 发现（5s 超时）。
5. **边界与异常行为**：
   - `SSO_CLIENT_ID` 缺失 → 500 `SSO 未配置：缺少 SSO_CLIENT_ID`（不跳转、不写 session）。
   - 发现文档不可达（超 5s/非 2xx/非 JSON/无 `authorization_endpoint`）→ 静默回退 issuer 派生端点（不报错），日志 warning。
   - `SSO_ENABLED=false` 且未配 `SSO_CLIENT_ID` → 500；配了 Client ID 但 `SSO_ENABLED=false` → 仍 302（issuer 默认 `'/'` 时 Location 为 `/?client_id=...` 或 `/authorize/?...`，取决于发现是否成功）。
   - 每次请求都会覆盖 session 中旧的 `sso_state`/`sso_nonce`（多标签页并发登录会互相失效 state）。
   - `Str::random(32)` 为字母数字随机串（非 UUID）。

### 6.2 `GET /auth/sso/callback` — OIDC 回调（换 token → userinfo → 签发 `sso_ticket`）

1. **Method 与路径**：`GET /auth/sso/callback`（`routes/web.php:9`，路由名 `sso.callback` → `SsoController@callback`，`SsoController.php:102-144`）。
2. **鉴权与参数**：`auth/*` 放行，无登录要求。Query 参数（**仅从 query 读取**，POST body 无效）：`code`（string）、`state`（string）。校验：`code === '' || state === '' || state !== (string) session('sso_state')` → `abort(400, 'SSO 回调校验失败（state/code 无效）')`。`nonce` 仅写入 session 从未校验；`error`/`error_description` 等 OIDC 错误参数不处理（走同一 400）。
3. **响应**：
   - 成功：`HTTP 302`，`Location` = `redirect()->intended(SsoUrl::to('/'))`：
     - 若 session 存在 `url.intended`（由 `EnsureSsoAuthenticated` 在未登录访问 web 页面时写入，含 base 前缀的完整 URL 与 query）→ 跳该地址并 `session()->pull('url.intended')`（消费一次）；
     - 否则跳 `SsoUrl::to('/')`：根部署 `Location: /`，子路径部署 `Location: /mybili/`（base + `/`）。
     - 同时 `Set-Cookie: sso_ticket=<base64payload>.<hmac>; path=/; secure; samesite=lax; expires=...; Max-Age=<ttl*3600>`（Laravel cookie 序列化；`httpOnly` 未设置即 `false`、`raw=false`、`domain=null`）。Cookie 值结构见 §1.2。
     - 清除 session 键 `sso_state`、`sso_nonce`（`$request->session()->forget([...])`）。
   - 无 JSON body。
4. **数据库与文件逻辑**：
   - 不读写任何 sqlite 表（含 `comments.sqlite`、`settings`）。
   - 缓存：`endpoints()` 读/写 `sso.oidc.endpoints`（TTL 3600s）；发现文档请求 `Http::timeout(5)->get(issuer.'.well-known/openid-configuration')`。
   - **换取 token**（`Http::asForm()->post($tokenEndpoint, [...])`；Laravel Http 默认 `connect_timeout=10s`、`timeout=30s`；`asForm()` 覆盖为 `application/x-www-form-urlencoded`）：表单字段 `grant_type=authorization_code`、`code`、`redirect_uri`（`redirectUri()`）、`client_id`、`client_secret`。判定失败：`$tokenResponse->failed()`（HTTP 状态 ≥ 400）或 `$tokenResponse->json('access_token')` 为空 → `abort(502, 'SSO 换取 token 失败：'.$tokenResponse->body())`（网络/连接异常不符合此分支，见第 5 项）。
   - **获取用户信息**：`Http::withToken($access_token)->get($userinfoEndpoint)`（`Authorization: Bearer <token>`，`Accept: application/json`，默认超时同上）；失败或 `empty($user['sub'])` → `abort(502, 'SSO 获取用户信息失败')`。
   - 票据字段：`SsoTicket::make($user, (int) config('sso.ticket_ttl_hours', 24))` 只取 `sub`/`name`/`email`（缺失补 `''`），`exp = time() + max(1, ttl)*3600`；**不保存用户到 `users` 表、不写 `sessions` 之外的用户态**（身份完全由 Cookie 票据承载，后续请求由 `EnsureSsoAuthenticated` 验签即可）。
5. **边界与异常行为**：
   - `state` 不匹配/缺失/`code` 缺失 → 400（`state` 依赖 session Cookie；无 session 或 session 过期时 `sso_state` 为 `null` → 必定 400）。
   - token 端点非 2xx / 无 `access_token` → **502**，body 为 Symfony 错误页（`Accept: application/json` 时为 `{"message":"SSO 换取 token 失败：<上游响应原文>"}`）；userinfo 失败或无 `sub` → **502**。
   - 出站 HTTP 连接异常（DNS/超时/连接拒绝）：`Http::asForm()->post` 抛 `Illuminate\Http\Client\ConnectionException`，控制器未捕获 → 框架 500（不是 502）。
   - 成功回调后同一 `state` 在 session 中被清除（`forget`），重放同一回调 URL → 400。
   - `redirect_uri` 必须与 authentik 登记值逐字一致（`SSO_REDIRECT_URI` 或 `APP_URL`+`/auth/sso/callback`），否则上游 token 端点返回 400 → 本接口 502。
   - Cookie 恒为 `secure=true`：纯 http 内网环境下浏览器不会回传该 Cookie（与密码登录票据按 `$request->isSecure()` 判定不同）。

### 6.3 `GET /auth/sso/logout` — 登出（清本地票据 + 跳 authentik end_session）

1. **Method 与路径**：`GET /auth/sso/logout`（`routes/web.php:10` → `SsoController@logout`，`SsoController.php:149-160`）。
2. **鉴权与参数**：`auth/*` 放行，无登录要求（不校验 `sso_ticket` 是否有效/存在）；无参数。
3. **响应**：始终 `HTTP 302`（即使未配置/未登录）：
   - `Location` = `end_session_endpoint . '?' . http_build_query(array_filter(['client_id' => (string)config('sso.client_id'), 'post_logout_redirect_uri' => $postLogout !== '' ? $postLogout : null]))`：`array_filter` 无回调按 PHP 假值过滤 → `post_logout_redirect_uri` 未配置（`null`）或 `client_id` 为空串时**都不出现在 query**；两者皆空时 `Location` 为 `end_session_endpoint.'?'`（尾部仍带 `?`）。
   - `Set-Cookie: sso_ticket=; expires=<过去时间>; Max-Age=-1; path=/; secure; samesite=lax`（`cookie(SsoTicket::COOKIE, '', -1, '/', null, true, false, false, 'Lax')`）。
   - 无 JSON body、无 HTML。
4. **数据库与文件逻辑**：不读写数据库、不读写文件、不调用缓存发现结果之外的数据库；通过 `endpoints()` 读取/缓存 `sso.oidc.endpoints` 取 `end_session_endpoint`（发现失败回退 `issuer.'end_session/'`）；**不清空 Laravel session**（`sso_state`/`sso_nonce`/`url.intended` 保留）、不写 `sessions` 表。
5. **边界与异常行为**：
   - `SSO_CLIENT_ID` 为空仍 302（空 `client_id` 被 `array_filter` 过滤掉）。
   - 与密码登录票据共用 Cookie 名：调用本接口会一并清掉密码登录票据（本地退出）；SSO 期间若 `SSO_ENABLED=false` 但调用该路由仍会 302 并清 Cookie。
   - 不做 authentik 侧会话校验（仅依赖上游 end_session 页面）；无 `id_token_hint`、无 `state` 校验。
   - 子路径部署 `SSO_POST_LOGOUT_REDIRECT_URI` 必须是外部完整地址（含子路径），服务端不会补 `base_path`（直接原样进 query）。

---

## 7. 前端（`resources/js/`）调用对照与差异清单

### 7.1 `resources/js/api/*.ts` 封装（精确入参/出参）

| 前端函数（源） | 请求 | 读取/期望的响应字段 | 备注 |
| --- | --- | --- | --- |
| `getSettings()`（`api/settings.ts:1-3`） | `GET /api/settings` | 整对象（22 键，`res.json()`） | 同源 fetch 默认携带 Cookie |
| `saveSettings(settings)`（`api/settings.ts:10-28`） | `POST /api/settings`，headers `Content-Type: application/json`，body `JSON.stringify(settings)` | 成功 `res.ok` 后 `res.json()`（`{message}`）；失败 `data.errors` 挂到 `Error.errors` 并抛出 | 422 时 `err.errors` 用于展示字段级错误 |
| `getScheduledTasks()`（`api/settings.ts:6-8`） | `GET /api/system/scheduled-tasks` | `data.tasks`（数组）与 `data.frequencies`（字符串数组） | `SettingsView.vue:1201-1213` 用 `task.current.enabled/frequency/time` 初始化表单 |
| `testTelegramConnection(token, chatId, botUrl)`（`api/settings.ts:30-42`） | `POST /api/settings/test-telegram` JSON `{telegram_bot_token, telegram_chat_id, telegram_bot_api_url}` | `response.result === true` 判成功 | **总是发送 `telegram_bot_api_url`（空串也会发）** → 见 §2.7 空串回退失效的注意点 |
| `testMailConnection()`（`api/settings.ts:45-53`） | `POST /api/settings/test-mail` JSON `{}` | `res?.message`、`res?.code !== 0` 判失败 | 不检查 HTTP 状态码（接口恒 200） |
| `getSecurityStatus()`（`api/settings.ts:56-58`） | `GET /api/settings/security/status` | `password_login_enabled`、`sso_enabled` | `SettingsView.vue:1184-1191` 任一为真才渲染“安全”分组并 `loadApiKey()` |
| `changePasswordLogin(current, new)`（`api/settings.ts:61-80`） | `POST /api/settings/password-login` JSON `{current_password, new_password, new_password_confirmation}`（confirmation 自动复制 new） | `!res.ok` → 抛 `Error(data.message)` 并挂 `errors` | 前端未单独处理 429（走通用 message 提示） |
| `getApiKey()`（`api/settings.ts:83-85`） | `GET /api/settings/api-key` | `data.api_key` | 前端本地做掩码显示（前 6 + `••••••••` + 后 4） |
| `rotateApiKey()`（`api/settings.ts:88-101`） | `POST /api/settings/api-key/rotate` JSON `{}` | `!res.ok` 抛错；成功 `data.api_key` | 成功后前端重置掩码 |
| `getSystemInfo()`（`api/system.ts:1-3`） | `GET /api/system/info` | `About.vue` 整体赋给 `systemInfo`（字段：`app_version, php_version, php_sapi?, php_cli_version?, laravel_version, database_version, timezone, time_now, database_usage{favorite_lists,videos,video_parts,danmaku,comments,emotes,db_size}, media_usage{videos_size,images_size}`） | `About.vue:100-149` 定义 interface，`db_size`/`*_size` 按 string 渲染 |
| `getSystemLogs(type='laravel')`（`api/system.ts:6-8`） | `GET /api/system/logs?type=<type>` | `LogView.vue:295-296` 取 `res.data?.data \|\| res.data \|\| res` 作为纯文本 | 每 5 秒轮询；切换 `laravel`/`supervisor` |
| `clearSystemLogs(type='laravel')`（`api/system.ts:11-20`） | `POST /api/system/logs/clear` JSON `{type}`（带 Accept/Content-Type） | 不解析返回值（`LogView.vue:262` 忽略结果，500ms 后重拉日志） | 失败不提示 |
| `getQueueStats(queue='default')`（`api/system.ts:23-25`） | `GET /api/system/queue-stats?queue=<queue>` | `LogView.vue:282-284`：`res.data`（数组，兼容 `res.data.data`）、`res.queue_total`、`res.sampled` | 挂载时查 `default`，队列下拉来自 metadata `queues` |
| `getMediaUsage()`（`api/system.ts:27-29`） | `GET /api/system/media-usage` | 无页面调用 | 坏接口（§3.3） |
| `getQueueList({status,page,per_page})`（`api/downloadQueue.ts:37-48`） | `GET /api/download-queue?status=&page=&per_page=`（`URLSearchParams`，falsy 值不带） | `res.list`（`QueueItem[]`）、`res.total`、`res.stat` | TS 声明 `QueueItem.video_cover: Cover \| null`，而 `Cover` interface（`api/cover.ts:1-6`）只有 `url,width,height,image_url`（实际对象另含 `id,type,filename,path,mime_type,size,created_at,pivot`，TS 不完整但运行时不校验） |
| `getQueueStat()`（`api/downloadQueue.ts:50-53`） | `GET /api/download-queue/stat` | `QueueStat{pending,running,done,failed,cancelled}` | 声明但 `DownloadQueueView.vue` 未直接调用 |
| `cancelQueueItem(id)`（`api/downloadQueue.ts:55-58`） | `POST /api/download-queue/{id}/cancel`（无 body） | `{success:boolean}` | 成功后前端乐观更新状态与本地 `stat` |
| `retryQueueItem(id)`（`api/downloadQueue.ts:60-63`） | `POST /api/download-queue/{id}/retry` | `{success:boolean}` | 同上 |
| `setQueuePriority(id, priority)`（`api/downloadQueue.ts:65-72`） | `POST /api/download-queue/{id}/priority` JSON `{priority}` | `{success:boolean}` | 后端 422 时前端 `res.success` 为 `undefined`（静默失败，无错误提示） |

### 7.2 `SettingsView.vue` 保存 payload 与读取映射（`resources/js/pages/SettingsView.vue:1107-1154,1180-1249`）

- 保存 payload（固定 20 个键）：`name_exclude, size_exclude, duration_video_exclude, duration_video_part_exclude, fav_time_exclude, fav_exclude, multi_partition_download_enabled, danmaku_download_enabled, video_download_enabled, favorite_sync_enabled, human_readable_name_enabled, download_comments_enabled, transcode_video_enabled, usage_analytics_enabled, telegram_bot_enabled, telegram_bot_token, telegram_chat_id, telegram_bot_api_url, scheduled_tasks, comment_download_config, transcode_config, mail_config`。
  - 类型：8 个开关为字符串 `'on'/'off'`；`fav_exclude = {enabled: boolean, selected: number[]}`；`name_exclude = {type, contains, regex}`；`size_exclude = {type, custom_size:number}`；`duration_* = {type, custom_duration:number}`；`fav_time_exclude = {type, custom_date:string}`；`scheduled_tasks` 是 `Record<taskKey,{enabled:boolean, frequency:string, time:string}>`（由注册表 18 项生成；`time` 对非 daily/weekly 也会随表单带上当前值，如 `"00:00"` 或注册表原值）；`comment_download_config = {auto_update:boolean, percent:number, incremental:number, limit:number, max_videos:number, interval:number, sleep:number}`；`transcode_config = {hwaccel:string, quality:number, preset:string}`；`mail_config = {host, port:number, username, password, encryption, from_address, from_name, to}`。
  - 保存前前端仅一条前置校验：`telegram_bot_enabled==='on'` 时 token/chatId 不能为空（`SettingsView.vue:1110-1113`）；其余依赖后端 422。
- 读取映射（`SettingsView.vue:1215-1248`）：`download_comments_enabled` 特殊处理 `=== 'off' ? 'off' : 'on'`；`transcode_video_enabled = data.transcode_video_enabled || 'off'`；`telegram_bot_enabled = data.telegram_bot_enabled || 'off'`；`telegram_bot_token/chat_id/api_url` 用 `|| ''`；`comment_download_config`/`transcode_config`/`mail_config` 用对象展开合并到本地默认值（后端返回缺字段时前端兜底）。
- 安全分组：`getSecurityStatus()` 任一为真即显示“安全”分组和 API Key 卡片；登出按钮 `window.location.href = withBase('/auth/logout')`（`SettingsView.vue:1039-1041`，走密码登录的 `/auth/logout`，**不是** `/auth/sso/logout`；SSO 纯模式需另行访问 `/auth/sso/logout`）。

### 7.3 `LogView.vue` / `DownloadQueueView.vue` 行为要点

- `LogView.vue`：`onMounted` 时 `fetchLogs()` + `fetchMetadata()`（`fetch('/api/system/maintenance/metadata')`，读 `json.success` 与 `json.data.{favs,subs,queues}`，`LogView.vue:352-364`）+ `checkQueue('default')`；每 5 秒 `setInterval(fetchLogs, 5000)`（`:426-442`）；`execCmd(command, params)` POST `run-command` body `{command, ...params}`，成功后 1 秒重拉日志，失败 `alert('执行失败: '+data.message)`；`execClearQueue` 二次弹窗后 `execCmd('clear-queue', {queue: clearQueueName})`（下拉默认 `slow`，可选 `all`），文案宣称“清空队列中积压的任务”，实际语义见 §5.9。
- `DownloadQueueView.vue`：5 个页签 `pending/running/done/failed/cancelled` + 前端逻辑页签 `active` 映射 `status=pending,running`；`per_page=30`；`items.length < res.total` 判定 `hasMore`；自动刷新（`active/pending/running` 时每 5 秒 `page=1&per_page=max(30, items.length)`，`DownloadQueueView.vue:350-379`），按 `id` 合并并过滤掉不在当前状态的条目；操作按钮只对 `pending` 显示取消、对 `failed/cancelled` 显示重试。

### 7.4 Go 重构必须对齐的差异/风险清单（按优先级）

1. **`settings` JSON 双引号编码**（§0.3-1、§2.2 表）：读写必须成对 `json.Marshal/json.Unmarshal`，保持 DB 与 Laravel 互读兼容；`GET` 的 `if ($got)` 真值回落逻辑（空数组/空串/`0` 回落预设）需逐键复刻。
2. **SSO 路由无开关短路 + `base_path` 闸门 + 401 `sso_redirect/login_redirect` 同值**（§0.3-15/16/17、§1.1）。
3. **`SSO_ENABLED` 强转语义**：若沿用环境变量字符串，建议显式兼容 `true/1/on/yes`；若保持 Laravel 现状，只有 `false`/`(false)`/空/未设置才为关。
4. **`download-queue` 列表字段裁剪与 `video_cover` 对象形态**（含 `pivot`、`image_url` 前缀），以及时间字段为本地 `"YYYY-MM-DD HH:MM:SS"` 原串而非 ISO8601（§5.1）。
5. **`clear-queue` 语义错误**（`all`→清失败任务；单队列→`horizon:clear` 生产未 `--force` 被取消；API 均报成功）——Go 需决定严格复刻还是修复并在文档标注行为变更。
6. **`/api/system/media-usage` 坏接口**（§3.3）：**已确认决策：Go 移除该路由，不实现**（前端未调用；`media_usage` 仍通过 `/api/system/info` 返回）。
7. **计数缓存漂移**（§3.2）：`stat_danmaku` 含 `danmaku_files` 索引和、`db_size` 仅主库/不含 WAL、不含 `comments.sqlite`；若 Go 改为实时查询，数值口径会与现有缓存不同。
8. **`/api/system/logs` 未知 type/缺文件返回 200 提示串**，`clear` 缺文件返回 404 JSON；两日志路径硬编码（`storage_path('logs/laravel.log')`、`/var/log/supervisord.log`）。
9. **`run-command` 同步阻塞与退出码忽略**：Go 若改成异步入队/立即返回，需与前端提示与产品预期对齐；`sync-target` 订阅分支忽略 `favId` 是现存缺陷（`SyncMedia` 只认 `--subscription`，控制器传 `--fav`）。
10. **`test-telegram` 空串 `telegram_bot_api_url` 不回退默认 URL**（§2.7）；`test-mail` 恒 200 `{code,message}`；`testConnection` 失败仍返回固定成功文案。
11. **密钥/密码文件位于 `{主库同目录}`**，需持久化卷与 0600 权限；`GET /api/settings/api-key` 回显绝对路径；`/auth/sso/callback` 签发的 Cookie 恒 `secure=true`（纯 http 内网不回传）。
12. **前端零修改约束**：`getQueueStats` 读 `{data,queue_total,sampled}`；`getSystemLogs` 读 `{data:"..."}`；`getSettings` 读 22 键；`getScheduledTasks` 读 `{tasks,frequencies}`；`maintenance/metadata` 读 `{success,data}`；`run-command` 读 `{success,message}`——以上包装形态不可改动。
