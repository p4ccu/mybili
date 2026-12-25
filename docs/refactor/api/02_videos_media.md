# 02 视频与媒体模块 API 契约

> 覆盖范围：`videos`、`video_parts`（含 `video_download_path` / `mobile_download_path`）、`audio_parts`、视频 Range 流（`/storage/*` 静态媒体）与封面/图片路由。
>
> 核对来源（逐行阅读，非凭记忆）：
> - `routes/api.php`、`routes/web.php`、`bootstrap/app.php`
> - `app/Http/Controllers/VideoController.php`、`app/Http/Controllers/FavController.php`
> - `app/Models/{Video,VideoPart,AudioPart,Cover,Coverables,Danmaku,DanmakuFile,Upper,FavoriteList,Subscription,Setting}.php`
> - `app/Traits/{LocalImagePrioritizerTrait,UsesCommentsDatabase}.php`
> - `app/Services/VideoManager/{VideoService,DanmakuService}.php`、`app/Services/Danmaku/DanmakuFileStore.php`、`app/Services/DanmakuConverterService.php`、`app/Services/CoverService.php`、`app/Services/DownloadVideoService.php`、`app/Services/DownloadQueueService.php`、`app/Services/SettingsService.php`
> - `app/Http/Middleware/{EnsureSsoAuthenticated,ForceJsonResponse,ApplyBasePathMiddleware}.php`
> - `app/Listeners/*`、`app/Jobs/{DownloadDanmakuJob,DownloadCommentsJob,PullVideoInfoJob,TranscodeVideoJob}.php`
> - `deploy/Caddyfile`、`Dockerfile`、`entrypoint.sh`、`config/{filesystems,database,danmaku,app,sso,services}.php`
> - `docs/refactor/schema_database.sql`、`docs/refactor/schema_comments.sql`、`docs/refactor/comments-db-split.json`
> - `resources/js/api/{video,fav,cover}.ts`、`resources/js/lib/{url,helper}.ts`、`resources/js/components/{Player,Image,ImageDirect,ProgressVideo,ProgressVideoRow}.vue`、`resources/js/pages/{VideoView,VideoManagement,ProgressView}.vue`
> - 说明：任务书中引用的 `docs/refactor/api_contract.md` 与「重点覆盖表」在仓库中**不存在**（`docs/` 下仅有 `api-key.md`、`optimization-round2.md`、`password-login.md`、`sso-authentik.md` 与 `refactor/` 下 3 个 schema/元数据文件）。本契约依据真实源码 + schema + 内存 SQLite 实测结果编写；下文所有「真实示例」均为按当前代码在内存库实跑 `GET/POST/DELETE` 得到的输出（`APP_DEBUG=false`，根部署）。

---

## 0. 重点核对清单（结论速览）

| 核对项 | 结论 | 代码位置 |
| :--- | :--- | :--- |
| `videos` 序列化（`$appends`/`$casts`/软删除/多态封面） | 无 `$hidden`；`$appends=['cover_info']`；`$casts`: `tags=>array`、`pubtime/fav_time=>UnixTimestamp`；`SoftDeletes` 使 `deleted_at` 为 `datetime` cast | `app/Models/Video.php:23-47` |
| `LocalImagePrioritizerTrait` 对输出改写 | HTTP（非 CLI）自动 `with('coverImage')`（全局 scope `withLocalCover`）；有本地封面时把 `cover`/`face`/`avatar`/`pic` 改写为 `Storage::url(path)`；`unset($array['coverImage'])` 因关系键被蛇形化为 `cover_image` **实际不生效**，故 `cover_image` 数组仍会输出 | `app/Traits/LocalImagePrioritizerTrait.php:13-61` |
| `cover_info` 形态 | Cover 模型 `toArray()`：`id,type,url,filename,path,mime_type,size,width,height,created_at,image_url,pivot{...}`（`pivot` 来自 `morphToMany(...)->withTimestamps()` 的关联透视表水合） | `app/Models/Cover.php`、`Video::coverImage()` |
| `video_parts` 附加访问器 | `$appends=['video_download_url','mobile_url']`；`video_download_url` **不校验文件存在**，`mobile_url` 需 `Storage::disk('public')->exists()` 才返回 URL | `app/Models/VideoPart.php:13-40` |
| `audio_parts` 附加访问器 | `$appends=['audio_download_url']`（不校验存在） | `app/Models/AudioPart.php:12-24` |
| 详情接口的分P组装 | `video_parts` 为手工映射数组（音频稿件结构不同，且**无 `mobile_url` 键**）；同时返回 Eloquent 关系 `parts`（完整字段 + `video_download_url`/`mobile_url`） | `VideoService::getAllPartsVideoForUser()`、`VideoController::show()` |
| `danmaku_count` 统计口径 | `danmaku` 表遗留行 count + `danmaku_files.count` 之和（按该视频全部分 P 的 `cid`），无 part 时返回 `0` | `DanmakuService::getVideoDanmakuCount()` |
| 弹幕接口缓存 | 转换结果 Cache（TTL 7 天，键 `danmaku:conv:{cid}:{md5}`）+ HTTP `ETag`/`Cache-Control: public, max-age=60` + `If-None-Match` 304 | `DanmakuService::getConvertedDanmaku()`、`VideoController::danmaku()` |
| `/api/progress` 数据源 | Redis 分块 List（`video_list:v2`，500 条/块，TTL 86400）+ 总量键 `video_list:v2:total`；无 v2 回退旧键 `video_list`，再无则重建；`stat` 实时聚合 `videos` | `VideoService::updateVideosCache/getVideosCacheSlice` |
| 双库拆分 | 本模块全部表（`videos`/`video_parts`/`audio_parts`/`covers`/`coverables`/`danmaku`/`danmaku_files`/`upper`/`favorite_lists`/`favorite_list_videos`/`subscriptions`/`subscription_videos`/`download_queue`/`settings`）都在主库 `database.sqlite`；仅永久删除清理 `comments` 时经标记路由到 `comments.sqlite`（若拆分激活） | `config/database.php`、`Helper.php:comments_db()`、`UsesCommentsDatabase` |
| 保存/删除时文件与路径 | `video_download_path`/`mobile_download_path`/`audio_download_path` 均为相对 `storage/app/public` 路径；删除视频文件只删 page/cid 两份 mp4 与 `.hash`，**不删 `_mobile.mp4` 且不清 `mobile_download_path`** | `DownloadVideoService::deleteVideoPartFile()`、`VideoService::removeVideoFilesAndResetState()` |
| 鉴权 | 全部 `/api/*` 走 `EnsureSsoAuthenticated`；`/storage/*` 由 Caddy 直接 `file_server` 提供，**不经过 Laravel 门禁** | `bootstrap/app.php`、`deploy/Caddyfile` |
| 前端调用 | `getVideoList/getVideoInfo/getVideoDanmaku/getVideoTags/triggerUpdate*/refreshVideoDanmaku/deleteVideo`（`resources/js/api/video.ts`）与 `getFavVideos`（`fav.ts`）；图片走 `/storage/...` + `withBase()` 前缀 | `resources/js/api/*.ts`、`lib/url.ts` |

---

## 1. 全局约定

### 1.1 路由与中间件链

- 路由定义在 `routes/api.php`，Laravel 默认以 `/api` 为前缀挂载（`bootstrap/app.php::withRouting(api: routes/api.php)`）。
- API 中间件组顺序：`ForceJsonResponse` → `ApplyBasePathMiddleware` → `EnsureSsoAuthenticated`（`bootstrap/app.php:withMiddleware`），外加 Laravel 默认 api 组中间件（含 `SubstituteBindings`）。
- `ForceJsonResponse` 强制设置请求头 `Accept: application/json`、`Content-Type: application/json`，因此校验失败与 `abort()` 都走 JSON 渲染分支。
- 响应编码：所有控制器使用 `response()->json(...)`（`ResponseFactory::json`，`$options = 0`）→
  - 紧凑单行 JSON；非 ASCII 字符转义为 `\uXXXX`；斜杠转义为 `\/`；
  - 浮点整数（如 `1.0`）序列化为 `1`（PHP `serialize_precision=-1`）；
  - `new \stdClass()` 序列化为 `{}`，空数组为 `[]`；
  - 本模块无分页外层包装（`/api/videos` 是 `{stat,list}` 自组装，`/api/progress` 是自定义 `{data,stat,...}`；`paginate()` 的 Laravel 分页外层只出现在评论接口 `/api/videos/{id}/comments`、`/api/comments/{rootId}/replies`，属评论模块）。

### 1.2 鉴权矩阵（`EnsureSsoAuthenticated`）

| 条件 | 行为 |
| :--- | :--- |
| `SSO_ENABLED=false` 且 `PASSWORD_LOGIN_ENABLED=false`（默认） | 全部放行（零鉴权，向后兼容） |
| 开启任一登录方式 | 需要有效 `sso_ticket` Cookie（明文 Cookie，`encryptCookies(except: ['sso_ticket'])`；SSO 票据或密码登录票据共用，密码票据额外比对密码指纹） |
| `auth/*` 路径 | 放行（登录流程端点，本模块无） |
| `/api/cookie/*` | 额外接受 `X-API-Key` / `Authorization: Bearer` / `?apikey=`（**仅此路径组**；本模块接口不接受 API Key） |
| 未登录访问 API | HTTP 401，响应体（紧凑 JSON，实测）：`{"message":"Unauthenticated.","sso_redirect":"\/auth\/sso\/redirect","login_redirect":"\/auth\/sso\/redirect"}`（两字段同值；SSO 关闭、密码登录开启时为 `\/auth\/login`；子路径部署带 base 前缀，如 `/mybili/auth/...`） |
| `/storage/*`（静态媒体） | 由 Caddy `handle_path /storage/*` 直接 `file_server`，**不经 Laravel 门禁**（SSO/密码登录开启时同样免鉴权，见 §4.11） |

### 1.3 错误响应体约定

| 场景 | HTTP | 响应体（`APP_DEBUG=false`） |
| :--- | :--- | :--- |
| `abort(404)`（`show` 找不到视频或已软删除） | 404 | `{\n    "message": ""\n}`（Handler `prepareJsonResponse`，`JSON_PRETTY_PRINT\|JSON_UNESCAPED_SLASHES`，4 空格缩进；`NotFoundHttpException` message 为空串） |
| `abort(403)`（`setting_read_only=true`） | 403 | 同上 `{\n    "message": ""\n}` |
| 参数校验失败（`$request->validate`） | 422 | 紧凑 JSON：`{"message":"The selected sort is invalid.","errors":{"sort":["The selected sort is invalid."]}}`（`message` 取第一条错误，多条时追加 ` (and N more errors)`） |
| 未捕获异常（如 `{id}` 非数字触发 TypeError） | 500 | `{"message":"Server Error"}` |
| `APP_DEBUG=true`（`.env.example` 默认值） | 同上 | 额外含 `exception`、`file`、`line`、`trace` 键（同样 pretty print） |

> 控制器内自定义 `code` 字段的错误（如 `code:404`、`code:1`）一律为 **HTTP 200**，不属于上述异常体。

### 1.4 数据库连接与双库路由

- 默认连接 `sqlite` → `DB_DATABASE`（容器默认 `/data/database.sqlite`，即 **`database.sqlite`**）；WAL、`busy_timeout=5000`、`synchronous=normal`（`config/database.php`）。
- 评论独立库连接 `sqlite_comments` → 默认 `dirname(DB_DATABASE).'/comments.sqlite'`（`/data/comments.sqlite`），可被 `COMMENTS_DB_DATABASE` 覆盖；**是否启用由标记文件存在性判定**：`comments_db_split_active()` = `file_exists(config('database.comments_split_marker'))`，标记默认 `dirname(DB_DATABASE).'/comments-db-split.json'`（`/data/comments-db-split.json`，可用 `COMMENTS_DB_MARKER` 覆盖）。
  - 运行时判定只看标记文件**是否存在**，不解析 JSON 内容；仓库里的 `docs/refactor/comments-db-split.json` 只是**线上元数据快照**（记录被拆分的表为 `comments` / `comment_users` / `emotes`，源 `/data/database.sqlite` → 目标 `/data/comments.sqlite`，复制行数 8,413,529 / 3,068,168 / 24,903），并非运行时路径。
  - 三张表（`comments`、`comment_users`、`emotes`）的 Eloquent 模型使用 `UsesCommentsDatabase` trait：拆分激活时走 `sqlite_comments`，否则回落默认连接。本模块仅在 `DELETE /api/videos/{id}?permanent=true` 的 `purgeVideoData()` 里通过 `Comment::query()->where('video_id', ...)->delete()` 触达 `comments` 表。
- Redis（`phpredis`，`REDIS_DB=3`）：`/api/progress` 的列表缓存与 `/api/danmaku` 的转换缓存（`Cache` 默认 store 为 `redis`，`CACHE_STORE=redis`）。
- 文件盘：`FILESYSTEM_DISK=local`（默认盘，root=`storage/app`），`public` 盘 root=`storage/app/public`、`url=APP_URL./storage`。

### 1.5 `settings` 表与本模块的关系（JSON 编解码精确形态）

- 表：`settings`（主库 `database.sqlite`），列 `id, name(unique), value, created_at, updated_at`；模型 `App\Models\Setting` 有 `protected $casts = ['value' => 'json']`。
- **写**（`SettingsService::put($name, $values)` → `Setting::updateOrCreate(['name'=>$name], ['value'=>$values])`）：
  `setAttribute('value', ...)` 命中 json cast → `json_encode($values)`（`Illuminate\Database\Eloquent\Casts\Json::encode`，默认 flags=0，**中文转义为 `\uXXXX`、斜杠转义为 `\/`**）写入 TEXT 列。
  - 标量字符串：PHP `'on'` → DB 文本 `"on"`（带双引号）；读回 → PHP `'on'`。
  - 关联数组/对象：PHP `['hwaccel'=>'auto','quality'=>26,'preset'=>'veryfast']` → DB 文本 `{"hwaccel":"auto","quality":26,"preset":"veryfast"}`；读回 → PHP 关联数组。
  - 空数组：PHP `[]` → DB 文本 `[]`；读回 → `[]`。
- **读**（`SettingsService::get($name)` → `$setting->value`）：`json_decode($text, true)`；行不存在 → `null`；**非法 JSON → `null`（不抛异常）**；`value` 为 SQL `NULL` 或 `''` → `null`。
- 与视频/媒体模块相关的键（本模块接口**不直接返回** settings，仅在下载/转码链路间接依赖）：

| name | DB `value` 原文示例（JSON 文本） | 读取后 PHP 值 | 作用 |
| :--- | :--- | :--- | :--- |
| `video_download_enabled` | `"on"` | `'on'` | `CheckVideoPartFileToDownloadAction` 入队闸门（`== 'on'` 才入队下载） |
| `danmaku_download_enabled` | `"on"` | `'on'` | `VideoPartDanmakuDownload` 监听器（`!= 'on'` 跳过弹幕下载） |
| `transcode_video_enabled` | `"on"` | `'on'` | `TranscodeVideoJob` 开关（关闭则跳过，直接决定 `mobile_download_path` 是否产生） |
| `transcode_config` | `{"hwaccel":"auto","quality":26,"preset":"veryfast"}` | `['hwaccel'=>'auto','quality'=>26,'preset'=>'veryfast']` | 转码参数（`TranscodeVideoJob::buildCommand` 读 `quality`/`preset`，`TranscodeAllVideos` 读 `hwaccel`）；未设置时回落 `quality=26`、`preset=veryfast` |
| `cookies_content` | `"SESSDATA=...; ..."` | 字符串 | 下载器写临时 `storage/app/cookie.txt` |

- 注意：`config('services.bilibili.setting_read_only')`（`BILIBILI_SETTING_READ_ONLY` 环境变量）**不是** `settings` 表项，而是 `config/services.php` 的运行时开关，控制 `DELETE /api/videos/{id}` 与 `POST /api/videos/{id}/danmaku/refresh` 返 403。


---

## 2. 本模块涉及的数据库表（库归属 / 过滤 / 排序 / 统计口径）

| 表 | 所属库 | 说明与过滤条件 |
| :--- | :--- | :--- |
| `videos` | `database.sqlite` | 主表。Eloquent `Video` 带 `SoftDeletes` → 所有 Eloquent/`Video::query()` 查询都会自动追加 `where "videos"."deleted_at" is null`；`/api/progress` 的裸查询显式 `whereNull('videos.deleted_at')`。索引：`idx_videos_fav_time`、`idx_videos_created_at`、`idx_videos_downloaded_num`、`idx_videos_invalid`、`idx_videos_frozen`、`idx_videos_pubtime`、`videos_comments_updated_at_index` |
| `video_parts` | `database.sqlite` | 分 P 表，无软删除、无外键；按 `video_id` 关联 `videos.id`；`cid` 与 `danmaku_files.cid` / `danmaku.cid` 对应；`page` 默认 1 |
| `audio_parts` | `database.sqlite` | 音频稿件（`videos.type=12`）1:1 附属表，`audio_parts.video_id` **唯一索引**；`sid` 有索引 |
| `covers` | `database.sqlite` | 本地封面元数据：`filename` 唯一、`url` 索引；`path` 形如 `images/xxx.webp`；列 `id,type,url,filename,path,mime_type,size,width,height,created_at`（无 `updated_at` 列，`Cover::UPDATED_AT=null`） |
| `coverables` | `database.sqlite` | 多态关联：`cover_id, coverable_type, coverable_id, created_at, updated_at`；唯一索引 `(coverable_id, coverable_type)`；`coverable_type` 为**完整类名**（`App\Models\Video` / `App\Models\Upper` / `App\Models\FavoriteList` / `App\Models\Subscription`），`coverable_id` 为目标模型**主键**（注意 `Upper` 主键是自增 `id`，不是 `mid`） |
| `upper` | `database.sqlite` | UP 主信息：`id`(PK 自增)、`mid`(唯一)、`name`、`face`；`Video::upper()` 为 `belongsTo(Upper::class, 'upper_id', 'mid')`（用 `mid` 关联） |
| `favorite_lists` / `favorite_list_videos` | `database.sqlite` | 详情接口 `favorite` 关系（belongsToMany，`video_id` ↔ `favorite_list_id`），无 `withTimestamps()` → `pivot` 仅两列 |
| `subscriptions` / `subscription_videos` | `database.sqlite` | 详情接口 `subscriptions` 关系（belongsToMany，`video_id` ↔ `subscription_id`） |
| `danmaku` | `database.sqlite` | 历史遗留弹幕正文（`video_id, cid, progress, mode, color, content, created_at`）；`cid` 索引、`video_id` 索引；**不在拆分库中** |
| `danmaku_files` | `database.sqlite` | 弹幕文件索引（PK `cid`，`video_id` 索引，`count`, `path`, `updated_at`）；`count` 参与 `danmaku_count` 与列表排序聚合 |
| `download_queue` | `database.sqlite` | 仅 `DELETE ...?requeue=true` 写入（`unique_key` 唯一，组合索引 `status,priority,id`） |
| `settings` | `database.sqlite` | 见 §1.5 |
| `comments` | `comments.sqlite`（拆分激活时）/ 否则 `database.sqlite` | 仅 `DELETE ?permanent=true` 时 `DELETE FROM comments WHERE video_id = ?`（`Comment` 模型带 `UsesCommentsDatabase`）；`comments.sqlite` 内还有 `comment_users`、`emotes`（本模块不读写） |

> 库归属总结：本模块 10 个接口**不读取** `comments.sqlite`；只有永久删除时可能向 `comments.sqlite` 发一条 DELETE。

---

## 3. 文件、磁盘路径与 URL 解析规则

### 3.1 目录与软链

- 物理根：`storage/app/public/`（容器 `/app/storage/app/public`，`docker-compose.yml` 将其映射到宿主 `./storage/app/public`；`README.md` 官方示例映射 `./data:/app/storage/app/public`）。
- `public/storage` 软链由 `Dockerfile` 构建期 `rm -f public/storage && php artisan storage:link` 创建 → `storage/app/public`。
- `entrypoint.sh` 预创建：`videos/`、`medias/`、`images/`、`emotes/`、`comments/`、`danmaku/`。
- 路径写入约定：`get_relative_path($absolutePath)` 把 `storage/app/public/...` 前缀剥掉 → 存 DB 的相对路径（如 `videos/123.part456.mp4`）。

### 3.2 `video_download_path`（`video_parts`）

- 命名规则（`DownloadVideoService::getDownloadPath($videoId, $part)`）：
  - `$part === 1` → `videos/{video_id}.mp4`
  - 其它 → `videos/{video_id}.part{part}.mp4`
- 写入来源：
  - `DownloadVideoPartFileAction`：`buildVideoPartFilePath()` = `getDownloadPath($video_id, $cid)` → `videos/{video_id}.part{cid}.mp4`（`cid=1` 时退化为 `videos/{video_id}.mp4`）；成功后 `video_download_path = get_relative_path($savePath)`、`video_downloaded_at = Carbon::createFromTimestamp(filectime($savePath))`（入库为 `Y-m-d H:i:s`），并写入 `{savePath}.hash`（sha256）。
  - `CheckVideoPartFileToDownloadAction` / `ScanCheckVideoLocalFileJob`：探测已有文件后回填同一字段（有效性判定：mp4 与 `.hash` 同时存在才算有效，见 `getVideoPartValidFilePath()`：先按 `page` 规则再按 `cid` 规则）。
- 展示侧：
  - `VideoPart::getVideoDownloadUrlAttribute()` → `$this->video_download_path ? Storage::url($path) : null`（**不检查物理文件是否存在**）。
  - `video_parts[].url` = `video_download_url ?: null`（空串折叠为 `null`）。

### 3.3 `mobile_download_path`（移动端兼容转码版）

- 生成：`TranscodeVideoJob`（队列任务，`transcode_video_enabled == 'on'` 时执行）
  - 源文件：`Storage::disk('public')->path($part->video_download_path)`（即 `storage/app/public/{path}`）；源不存在 → 警告并返回。
  - 目标：`preg_replace('/\.(\w+)$/', '_mobile.mp4', $sourcePath)` → 与原文件同目录，如 `videos/123.part456_mobile.mp4`。
  - ffmpeg 参数取 `settings.transcode_config`（`quality` 默认 26、`preset` 默认 `veryfast`；硬件模式 `nvenc` / `qsv` / 软件 x264）；成功后 `mobile_download_path = get_relative_path($targetPath)`。并发用 Redis 锁 `locking:transcode:{cid}`（NX + EX 3600）。
  - 已有非空 `mobile_download_path` 且文件存在 → 直接跳过（幂等）。
- `php artisan app:sync-mobile-videos`：对 `video_download_path` 非空且 `mobile_download_path` 为空的分 P，按同一 `_mobile.mp4` 规则探测磁盘并 `saveQuietly()` 回填。
- 展示侧：`VideoPart::getMobileUrlAttribute()`：
  - `mobile_download_path` 非空 **且** `Storage::disk('public')->exists($mobile_download_path)` → `Storage::url($mobile_download_path)`；
  - 否则 `null`（前端 `Player.vue` 在 `null` 时自动回落原版 `url`）。
  - 注意：`video_parts[].mobile_url` 与 `parts[].mobile_url` 都走该访问器（每次序列化会有一次文件 `stat`）。
  - **删除时不会清理**：`deleteVideoPartFile()` 只删 `videos/{video_id}.mp4` / `videos/{video_id}.part{page}.mp4` / `videos/{video_id}.part{cid}.mp4` 及各自 `.hash`，`_mobile.mp4` 物理文件与 `mobile_download_path` 字段都不会被清空（非永久删除后 `mobile_url` 仍可播放）。


### 3.4 `audio_download_path`（`audio_parts`）

- 命名：`DownloadAudioPartFileAction::buildAudioFilePath()` → `videos/au{sid}.mp3`（沿用 `DownloadVideoService::$downloadFolder='videos'`）。
- 写入：下载成功 `audio_download_path = get_relative_path($savePath)`、`audio_downloaded_at = Carbon::createFromTimestamp(filectime($savePath))`；同时把 `videos.audio_downloaded_num` 置 1。
- 展示：`AudioPart::getAudioDownloadUrlAttribute()` → `audio_download_path ? Storage::url(path) : null`（不校验存在）。
- 删除（`VideoService::removeVideoFilesAndResetState`）：若 `audio_download_path` 形如 `/storage/...` 先 `Str::after(..., '/storage/')`，否则 `ltrim($path,'/')`，再 `Storage::disk('public')->delete($relative)`；随后把 `audio_download_path` / `audio_downloaded_at` 置 null。

### 3.5 `covers` 与图片 URL

- `CoverService::downloadCover()`：下载原图到 `storage/app/public/images/`（`DownloadImageService::getImagesDirIfNotExistCreate()`）→ `ImageOptimizerTrait::optimizeImage()` 转为无损 WebP（失败回落原图）→ `Cover::firstOrCreate(['filename'=>basename], ['type','url','path'=>get_relative_path(...),'mime_type','size','width','height'])` → `Coverables::updateOrCreate(['coverable_id'=>$model->id,'coverable_type'=>get_class($model)], ['cover_id'=>$cover->id])`。
- `Cover::getImageUrlAttribute()` → `path ? Storage::url(path) : null`。
- `OptimizeImagesJob::handleCover()` 会再次转码已存在封面并把 `covers.filename/path/mime_type/size` 更新为 `images/{basename}.webp`、`image/webp`；`app:scan-cover-image` / `app:optimize-images` 可批量重跑。
- 前端历史兼容：`resources/js/lib/helper.ts` 的 `image(path)`：`path` 以 `/` 开头 → `withBase(path)`；否则按 `withBase('/storage/images/' + path)` 拼接（兼容旧版封面相对文件名）。

### 3.6 `danmaku_files` 与磁盘（弹幕正文文件化）

- 存储根：`config('danmaku.path')`（默认 `storage/app/public/danmaku`，可用 `DANMAKU_PATH` 覆盖）；目录不存在时 `@mkdir(0755, true)`。
- 单文件路径：`{base}/{cid}.json.gz`；内容为 JSON 数组，每项 `{id, progress, mode, color, content}`，gzip 压缩（`gzencode($json, 6)`），原子写入（临时文件 + rename）。
- 索引表 `danmaku_files`：`cid`(PK) → `video_id, count, path, updated_at`；`path` 记录相对 `storage/app/public` 的路径（`danmaku/{cid}.json.gz`）。
- 读取（`DanmakuFileStore::merged($cid)`）：文件优先 + `danmaku` 表遗留行兜底 → 按 `id` 去重（无 `id` 时 `md5(content|progress|mode)`），后出现者覆盖先出现者；`content` 做 UTF-8 清洗（`mb_scrub`）；结果统一为 `['id'=>…, 'progress'=>(int)毫秒, 'mode'=>(int), 'color'=>(int), 'content'=>string]`。
- 损坏/缺失防御：文件不存在 → `[]`；读取失败/解压失败/JSON 解析失败 → 记 `Log::error` 并返回 `[]`（不抛异常）。
- 写入（`save($cid, $items, $videoId)`）会与已有文件+遗留行合并去重后落盘，成功后再 `updateOrCreate` 索引并删除该 cid 的 `danmaku` 遗留行（自迁移）。
- 注意：`storage/app/public/danmaku/*.json.gz` 同时位于 `/storage/*` 静态目录下（见 §4.11），可被直接下载。

### 3.7 `Storage::url()` 输出形态（实测核对 Laravel 11.45.1 `FilesystemAdapter::getLocalUrl`）

- 默认盘 `local` 未配置 `url` 时：`Storage::url('images/a.webp')` → `/storage/images/a.webp`（**根相对路径**）。
- 子路径部署（`SSO_ENABLED=true` 且推导出 base 如 `/mybili`）时，`ApplyBasePathMiddleware` 把 `filesystems.disks.local.url` 与 `filesystems.disks.public.url` 同时改写为 `{base}/storage` 并 `Storage::forgetDisk(['local','public'])` → `Storage::url(...)` 输出 `/mybili/storage/images/a.webp`。
- 未开 SSO 时即使存在残留 `SSO_REDIRECT_URI`，`SsoUrl::base()` 强制返回 `''`（中间件不改配置，输出保持 `/storage/...`）。
- 本模块的 URL 字段（`cover_info.image_url`、`cover_image[].image_url`、`video_download_url`、`mobile_url`、`audio_download_url`、`cover_image_url`）全部走上述规则；前端 `Image.vue` / `image()` 还会用 `window.__MYBILI_BASE__` 做一次幂等 `withBase()` 兜底。


---

## 4. 接口契约

> 公共说明：以下所有 JSON 均为 `response()->json()` 输出（紧凑、unicode/斜杠转义）；示例中为便于阅读把 `\uXXXX`/`\/` 还原为明文，**实际字节流是转义形式**。键顺序按生产 `schema_database.sql` 列序给出，SQLite 实际列序可能因迁移历史不同，**顺序不作为契约，字段集合才作契约**。

### 4.0 公共对象字段字典

#### 4.0.1 `Video` 对象（`GET /api/videos` 列表项 / `GET /api/videos/{id}` 主体）

| 字段 | JSON 类型 | 来源/规则 |
| :--- | :--- | :--- |
| `id` | number(int) | `videos.id` |
| `link` | string | `videos.link` |
| `title` | string | `videos.title` |
| `intro` | string | `videos.intro`（NOT NULL，模型 `$attributes` 默认 `''`） |
| `cover` | string | `videos.cover`（B站外链）；**HTTP 上下文若存在本地封面（`coverImage` 非空）则被替换为本地 URL**（如 `/storage/images/abc.webp`，见 §3.7） |
| `bvid` | string | `videos.bvid` |
| `pubtime` | number(int) | `videos.pubtime` 经 `App\Casts\UnixTimestamp`：DB `Y-m-d H:i:s`（Asia/Shanghai）→ Unix 秒；空 → `null`；**脏数据（纯数字串/非法日期）时 `strtotime()` 返回 `false` → JSON `false`** |
| `attr` | number(int) | `videos.attr`（0 正常；>0 视为失效，`video_has_invalid()` 判定依据） |
| `invalid` | number(int) | `videos.invalid`：**`0`/`1` 数字，非 `true/false`**（模型无 boolean cast） |
| `frozen` | number(int) | `videos.frozen`：同上 `0`/`1` |
| `cache_image` | string | `videos.cache_image`（历史字段，当前代码恒 `''` 或旧值，未参与逻辑） |
| `page` | number(int) | `videos.page`（分 P 总数） |
| `fav_time` | number(int)\|null | `videos.fav_time` 经 `UnixTimestamp`；空 → `null`；脏数据同 `pubtime` 的 `false` 边界 |
| `created_at` | string\|null | `datetime` 自动 cast → **ISO-8601 UTC**：`2025-06-14T04:00:00.000000Z`（DB 存 `2025-06-14 12:00:00` Asia/Shanghai → 减 8 小时 + `Z` + 微秒 `.000000`）；空 → `null` |
| `updated_at` | string\|null | 同上 |
| `video_downloaded_at` | string\|null | **无 cast**，原样 DB `Y-m-d H:i:s` 字符串（如 `2025-06-16 09:00:00`）或 `null` |
| `video_downloaded_num` | number(int) | `videos.video_downloaded_num` |
| `duration` | number(int) | `videos.duration`（秒） |
| `upper_id` | number(int)\|null | `videos.upper_id`（对应 `upper.mid`） |
| `deleted_at` | string\|null | `SoftDeletes` 自动 `datetime` cast → ISO-8601 UTC 或 `null`（正常查询恒 `null`） |
| `comments_updated_at` | string\|null | 无 cast，原样 `Y-m-d H:i:s` 或 `null` |
| `type` | number(int) | `videos.type`：`2`=普通视频，`12`=音频稿件（`Video::isAudio()` 判定 `(int)type === 12`） |
| `audio_downloaded_num` | number(int) | `videos.audio_downloaded_num` |
| `tags` | array\|null | `videos.tags` 经 `casts=['tags'=>'array']`：`null` → `null`；数组元素形如 `{"tag_id":1,"tag_name":"音乐","tag_type":"bgm","jump_url":"https://x"}`（`tag_id` 可 `null`，`tag_name` 为空串兜底，`tag_type` 默认 `ordinary`，`jump_url` 默认 `""`） |
| `view` | number(int) | `videos.view`（播放量） |
| `video_parts` | array | **仅 `GET /api/videos/{id}`**；见 §4.0.2 |
| `danmaku_count` | number(int) | **仅 `GET /api/videos/{id}`**；见 §4.5 统计口径 |
| `cover_info` | object\|null | `$appends`；本地封面 `Cover` 对象（§4.0.3）或 `null`（无本地封面时） |
| `cover_image` | array | **仅 HTTP（非 CLI）上下文**由全局 scope `withLocalCover` 预加载产生；`Model::$snakeAttributes=true` 把关系键 `coverImage` 蛇形化为 `cover_image` → 数组（0 或 1 个 `Cover` 对象）。注意 `LocalImagePrioritizerTrait::toArray()` 里 `unset($array['coverImage'])` 因键名不匹配**不会命中**，因此有本地封面时 `cover_image` 依然出现（与 `cover_info` 内容重复）。CLI（artisan/队列）无全局 scope → 无此键 |
| `parts` | array | **仅 `GET /api/videos/{id}`**；Eloquent 关系，元素为 `VideoPart` 完整对象（§4.0.4） |
| `favorite` | array | **仅 `GET /api/videos/{id}`**；`FavoriteList` 对象数组（§4.0.5），空为 `[]` |
| `subscriptions` | array | **仅 `GET /api/videos/{id}`**；`Subscription` 对象数组（§4.0.6），空为 `[]` |
| `upper` | object\|null | **仅 `GET /api/videos/{id}`**；`Upper` 对象（§4.0.7）或 `null` |
| `audio_part` | object\|null | **仅 `GET /api/videos/{id}`**；`AudioPart` 对象（§4.0.8）或 `null`（注意键名为蛇形 `audio_part`，不是 `audioPart`） |

> 说明：`GET /api/videos` 列表项仅包含上表前 25 个字段（到 `view`）+ `cover_info` + `cover_image`；不含 `video_parts`/`danmaku_count`/`parts`/`favorite`/`subscriptions`/`upper`/`audio_part`。

#### 4.0.2 `video_parts[]` 元素（详情接口手工映射，非 Eloquent 序列化）

| 字段 | JSON 类型 | 说明 |
| :--- | :--- | :--- |
| `id` | number(int) | 普通稿件 = `video_parts.cid`；音频稿件 = `audio_parts.sid` |
| `part` | number(int) | 普通稿件 = `video_parts.page`；音频稿件恒 `1` |
| `url` | string\|null | 普通稿件 = `video_download_url ?: null`；音频稿件 = `audio_download_url`（`null` 或 URL） |
| `mobile_url` | string\|null | **仅普通稿件存在此键**；音频稿件**无该键** |
| `title` | string | 普通稿件 = `video_parts.part ?? 'P'.$page`（`part` 列 NOT NULL，空串时原样输出 `""`）；音频稿件 = `videos.title` |
| `downloaded` | boolean | **JSON `true`/`false`**（`(bool) $video_download_path` / `(bool) $audio_download_path`） |

#### 4.0.3 `Cover` 对象（`cover_info` / `cover_image[]` 元素）

| 字段 | JSON 类型 | 说明 |
| :--- | :--- | :--- |
| `id` | number(int) | `covers.id` |
| `type` | string | `covers.type`（`video` / `avatar` / `favorite` / `subscription` 等） |
| `url` | string | 原始外链（`covers.url`） |
| `filename` | string | `covers.filename`（唯一） |
| `path` | string | 相对 `storage/app/public` 的路径（如 `images/abc.webp`） |
| `mime_type` | string | 如 `image/webp`（默认 `''`） |
| `size` | number(int) | 字节 |
| `width` | number(int) | 像素 |
| `height` | number(int) | 像素 |
| `created_at` | string\|null | ISO-8601 UTC |
| `image_url` | string\|null | `$appends`；`path ? Storage::url(path) : null` |
| `pivot` | object | 多态透视表水合（`Video/FavoriteList/Subscription::coverImage()` 带 `withTimestamps()`）：`{"coverable_type":"App\\Models\\Video","coverable_id":1,"cover_id":11,"created_at":"…ISO…","updated_at":"…ISO…"}`；`Upper` 的 `coverImage()` 无 `withTimestamps()` → 仅 `coverable_type/coverable_id/cover_id` 三键 |


#### 4.0.4 `VideoPart` 对象（详情接口 `parts[]`，Eloquent 序列化）

| 字段 | JSON 类型 | 说明 |
| :--- | :--- | :--- |
| `id` | number(int) | 自增主键 |
| `video_id` | number(int) | 所属视频 |
| `cid` | number(int) | B站分 P cid（弹幕键） |
| `page` | number(int) | 分 P 序号（默认 1） |
| `from` | string | 来源（如 `vupload`） |
| `part` | string | 分 P 标题 |
| `duration` | number(int) | 秒 |
| `vid` | string | 上游 vid |
| `weblink` | string | 上游 weblink |
| `width` / `height` / `rotate` | number(int) | 视频宽高与旋转角 |
| `first_frame` | string | 首帧（默认 `''`） |
| `created_at` / `updated_at` | string\|null | ISO-8601 UTC |
| `danmaku_downloaded_at` | string\|null | 无 cast，原样 `Y-m-d H:i:s` 或 `null` |
| `video_download_path` | string\|null | 无 cast，相对 `storage/app/public` 的原始路径（如 `videos/1.mp4`） |
| `video_downloaded_at` | string\|null | 无 cast，原样 `Y-m-d H:i:s` 或 `null` |
| `mobile_download_path` | string\|null | 无 cast，如 `videos/1.part102_mobile.mp4` |
| `video_download_url` | string\|null | `$appends`：`video_download_path ? Storage::url(path) : null`（**不校验存在**） |
| `mobile_url` | string\|null | `$appends`：`mobile_download_path` 且 `Storage::disk('public')->exists()` → `Storage::url(mobile_download_path)`，否则 `null`（**校验存在**） |

#### 4.0.5 `FavoriteList` 对象（`favorite[]`）

| 字段 | JSON 类型 | 说明 |
| :--- | :--- | :--- |
| `id` | number(int) | 收藏夹 ID |
| `title` | string | 标题 |
| `cover` | string | 封面（HTTP 下若有本地封面会被替换为本地 URL） |
| `ctime` / `mtime` | number(int) | `casts=['ctime'=>'timestamp','mtime'=>'timestamp']` → **Unix 秒整数** |
| `media_count` | number(int) | 视频数 |
| `cache_image` | string | 历史字段（默认 `''`） |
| `created_at` / `updated_at` | string\|null | ISO-8601 UTC |
| `sort_order` | number(int) | 排序值 |
| `cover_info` | object\|null | 同 §4.0.3 |
| `cover_image` | array | 仅 HTTP 上下文（全局预加载），规则同 Video |
| `pivot` | object | `{"video_id":1,"favorite_list_id":31}`（belongsToMany 水合） |

#### 4.0.6 `Subscription` 对象（`subscriptions[]`）

| 字段 | JSON 类型 | 说明 |
| :--- | :--- | :--- |
| `id` | number(int) | 订阅 ID |
| `type` | string | 如 `series`/`season`/`up` 等 |
| `mid` | string | 上游 ID（DB varchar） |
| `list_id` | string\|null | 上游列表 ID |
| `name` / `url` / `cover` / `description` | string | 基础信息（`cover` 在 HTTP 下可被本地 URL 替换） |
| `total` | string | 总数（DB varchar，**JSON 字符串**，如 `"0"`） |
| `status` | number(int) | 1 启用 / 0 禁用 |
| `last_check_at` | string\|null | `casts=['last_check_at'=>'datetime:Y-m-d H:i']` → **`2025-06-20 10:00`** 格式（Asia/Shanghai 本地时间，无秒、无时区） |
| `created_at` / `updated_at` | string\|null | ISO-8601 UTC |
| `cache_image` | string | 历史字段 |
| `media_id` | string\|null | 媒体 ID |
| `sort_order` | number(int) | 排序值 |
| `cover_info` | object\|null | 同 §4.0.3 |
| `cover_image` | array | 仅 HTTP 上下文 |
| `pivot` | object | `{"video_id":1,"subscription_id":41}` |

#### 4.0.7 `Upper` 对象（`upper`）

| 字段 | JSON 类型 | 说明 |
| :--- | :--- | :--- |
| `id` | number(int) | 自增主键 |
| `mid` | number(int) | B站 UID（`casts['mid'=>'integer']`） |
| `name` | string | UP 主名 |
| `face` | string | 头像外链；HTTP 下若有本地头像封面会被替换为本地 URL |
| `created_at` / `updated_at` | string\|null | ISO-8601 UTC |
| `cover_info` | object\|null | `getCoverInfoAttribute()` **不检查 relationLoaded**，每次序列化都会查一次 `coverImage()->first()` |
| `cover_image` | array | 仅 HTTP 上下文（全局预加载 `with('coverImage')`） |

#### 4.0.8 `AudioPart` 对象（`audio_part`）

| 字段 | JSON 类型 | 说明 |
| :--- | :--- | :--- |
| `id` | number(int) | 自增主键 |
| `video_id` | number(int) | 唯一索引 |
| `sid` | number(int) | 音频 sid |
| `duration` | number(int) | 秒 |
| `audio_downloaded_at` | string\|null | 无 cast，原样 `Y-m-d H:i:s` 或 `null` |
| `audio_download_path` | string\|null | 无 cast（如 `videos/au91001.mp3`） |
| `created_at` / `updated_at` | string\|null | ISO-8601 UTC |
| `audio_download_url` | string\|null | `$appends`：`audio_download_path ? Storage::url(path) : null`（不校验存在） |


---

### 4.1 `GET /api/videos` — 视频列表（后台管理页）

**1) 方法与路径**

- `GET /api/videos`（`routes/api.php:16` → `VideoController@index`）
- 无路径参数。

**2) 鉴权 + Query 参数（`$request->validate`）**

- 鉴权：§1.2（默认免鉴权；开启 SSO/密码登录时需 `sso_ticket` Cookie）。
- 无 Body。

| 参数 | 类型 | 必填 | 默认值 | 校验规则 | 语义 |
| :--- | :--- | :--- | :--- | :--- | :--- |
| `query` | string | 否 | `''` | `nullable\|string` | 搜索：`strtolower` 后以 `bv` 开头 → `bvid = query`（精确）；`/^\d+$/` → `id = query`；否则 `title LIKE %query%`。**注意默认空串也会追加 `title LIKE '%%'`**（`title` 为 NOT NULL，结果等价全量） |
| `page` | int | 否 | `1` | `nullable\|integer\|min:1` | 页码；偏移 `(page-1)*perPage` |
| `page_size` | int | 否 | `30`（代码内 `$perPage = 30`） | `nullable\|integer\|min:1`（**无上限**） | 每页条数 `perPage`；前端未使用该参数 |
| `status` | string | 否 | `''` | `nullable\|string` | `valid` → `invalid=0`；`invalid` → `invalid=1`；`frozen` → `frozen=1`；其它值（含 `all`、`''`）不过滤 |
| `downloaded` | string | 否 | `''` | `nullable\|string` | `yes` → `video_downloaded_num > 0`；`no` → `= 0`；其它不过滤 |
| `multi_part` | string | 否 | `''` | `nullable\|string` | `yes` → `whereHas('parts', page > 1)`；`no` → `whereDoesntHave('parts', page = 1)`；其它不过滤 |
| `fav_id` | int | 否 | `''`（`intval('')=0`） | `nullable\|integer` | `>0` → 仅属于收藏夹 `favorite_list_videos.favorite_list_id = fav_id` 的视频；`<0` → 仅属于订阅 `subscription_videos.subscription_id = abs(fav_id)` 的视频；`0`/缺省不过滤 |
| `sort` | string | 否 | `''` | `nullable\|string\|in:view,danmaku,duration,pubtime,favtime` | 合法值映射：`view→view`、`duration→duration`、`pubtime→pubtime`、`favtime→fav_time`、`danmaku→`相关子查询 `(SELECT COALESCE(SUM(df.count),0) FROM danmaku_files df WHERE df.video_id = videos.id)`；**非法值 → HTTP 422**（`{"message":"The selected sort is invalid.","errors":{"sort":["The selected sort is invalid."]}}`） |
| `order` | string | 否 | `desc` | `nullable\|string\|in:asc,desc` | 仅在 `sort` 命中上述映射时生效；否则忽略 |

**3) 响应 JSON 精确结构**

```json
{
  "stat": {
    "count": 1,
    "downloaded": 1,
    "invalid": 0,
    "valid": 1,
    "frozen": 0
  },
  "list": [ { "…": "Video 对象 §4.0.1（含 cover_info / cover_image）" } ]
}
```

- 外层固定两键：`stat`、`list`（无 `total`/`current_page`/`last_page` 等 Laravel 分页包装）。
- `stat` 五键均为 **int**（`(int)` 强转后的聚合值）。
- `list`：`Video[]`；空结果 → `{"stat":{...全0...},"list":[]}`（**不是 `null`**）。

**真实示例**（内存库实测，非调试模式，`GET /api/videos?status=valid`，为便于阅读已还原 unicode/斜杠转义）：

```json
{
  "stat": { "count": 1, "downloaded": 1, "invalid": 0, "valid": 1, "frozen": 0 },
  "list": [
    {
      "id": 1,
      "link": "https://www.bilibili.com/video/BV1xx411c7mD",
      "title": "测试视频一",
      "intro": "简介内容",
      "cover": "/storage/images/abc.webp",
      "bvid": "BV1xx411c7mD",
      "pubtime": 1749873600,
      "attr": 0,
      "invalid": 0,
      "frozen": 0,
      "cache_image": "",
      "page": 2,
      "fav_time": 1749947400,
      "created_at": "2025-06-14T04:00:05.000000Z",
      "updated_at": "2025-06-15T00:30:00.000000Z",
      "video_downloaded_at": "2025-06-16 09:00:00",
      "video_downloaded_num": 1,
      "duration": 300,
      "upper_id": 2001,
      "deleted_at": null,
      "type": 2,
      "audio_downloaded_num": 0,
      "comments_updated_at": "2025-07-01 10:00:00",
      "tags": [ { "tag_id": 1, "tag_name": "音乐", "tag_type": "bgm", "jump_url": "https://x" } ],
      "view": 1234,
      "cover_info": {
        "id": 11, "type": "video", "url": "https://i0.hdslb.com/bfs/archive/abc.jpg",
        "filename": "abc.webp", "path": "images/abc.webp", "mime_type": "image/webp",
        "size": 12345, "width": 480, "height": 360,
        "created_at": "2025-06-15T17:00:00.000000Z",
        "image_url": "/storage/images/abc.webp",
        "pivot": {
          "coverable_type": "App\\Models\\Video", "coverable_id": 1, "cover_id": 11,
          "created_at": "2025-06-15T17:00:00.000000Z", "updated_at": "2025-06-15T17:00:00.000000Z"
        }
      },
      "cover_image": [ "…与 cover_info 相同的 Cover 对象…" ]
    }
  ]
}
```

> 无本地封面的视频：`cover` 保持 B站外链；`cover_info: null`；`cover_image: []`。CLI 上下文（如测试/命令直接调服务）不会注册全局 scope → `cover_image` 键缺失。

**4) 数据库/缓存逻辑**

- 库：`database.sqlite`，`videos`（+ `video_parts` 仅供 `multi_part` 子查询、`favorite_list_videos`/`favorite_lists`、`subscription_videos`/`subscriptions` 供 `fav_id`；`coverables`+`covers` 由全局 scope `with('coverImage')` 预加载）。
- 过滤：Eloquent `SoftDeletes` 自动 `where videos.deleted_at is null`；`stat` 与 `list` 共享同一过滤条件（`clone $query` 后 `reorder()` 做聚合，避免排序开销）。
- `stat` 单条聚合 SQL：
  `COUNT(*) AS total, SUM(CASE WHEN video_downloaded_num > 0 THEN 1 ELSE 0 END) AS downloaded, SUM(CASE WHEN invalid = 1 ...) AS invalid, SUM(CASE WHEN invalid = 0 ...) AS valid, SUM(CASE WHEN frozen = 1 ...) AS frozen`（`COALESCE(...,0)` 兜底；空表时全 0）。
- 排序：不传 `sort` → **无 `ORDER BY`**（SQLite 自然顺序，通常主键升序但不保证；前端 `VideoManagement.vue` 默认 `sort=''` 走该路径）；传了按白名单列 `asc/desc`。
- 分页：`offset((page-1)*perPage)->limit(perPage)`，无总数返回。
- 缓存：**不读 Redis**，每次实时查库。
- 异步：无。

**5) 边界与异常**

| 场景 | 结果 |
| :--- | :--- |
| 无匹配 / 表空 | `{"stat":{"count":0,"downloaded":0,"invalid":0,"valid":0,"frozen":0},"list":[]}`，HTTP 200 |
| 软删除视频 | 被排除（不参与 `list` 与 `stat`） |
| `sort` 非法值 | HTTP 422（见上），走 Laravel 校验错误体（紧凑 JSON） |
| `page=0` / `page_size=0` / 非整数 | HTTP 422 `{"message":"The page field must be at least 1.","errors":{"page":["The page field must be at least 1."]}}`（字段名随错误项） |
| `page` 超出总页数 | `list: []`，`stat` 仍为过滤后的全量统计（不是 0） |
| `page_size` 极大 | 无上限校验，按 SQLite 承受能力返回 |


---

### 4.2 `GET /api/videos/{id}` — 视频详情（播放页）

**1) 方法与路径**

- `GET /api/videos/{id}`（`routes/api.php:15` → `VideoController@show(Request, int $id)`）
- `{id}`：`videos.id`（路由无 `where` 约束）。

**2) 鉴权 + 参数**

- 鉴权：§1.2。
- Query / Body：**无任何参数**（未调用 `validate`）。
- 路径参数类型：控制器签名为 `int $id`（非 strict_types → 数字串自动转 int；**非数字串直接 TypeError → 500**）。

**3) 响应 JSON 精确结构**

直接返回 `Video` 模型（`response()->json($video)`），字段 = §4.0.1 全量（含 `video_parts`、`danmaku_count`、`cover_info`、`cover_image`、`parts`、`favorite`、`subscriptions`、`upper`、`audio_part`）。

- `video_parts`：§4.0.2 数组；普通视频按 `parts` 关系自然顺序（无 `orderBy`）；无分 P → `[]`；音频且无 `audio_parts` 记录 → `[]`。
- `danmaku_count`：int；口径见 §4.6（`danmaku` 遗留行 count + `danmaku_files.count` 之和）。
- `parts`：Eloquent `VideoPart[]`（§4.0.4），无分 P → `[]`。
- `favorite`：`FavoriteList[]`（§4.0.5），无 → `[]`。
- `subscriptions`：`Subscription[]`（§4.0.6），无 → `[]`。
- `upper`：`Upper` 对象或 `null`（`upper_id` 为空或查不到 `upper.mid`）。
- `audio_part`：`AudioPart` 对象或 `null`（注意键为蛇形 `audio_part`）。
- `cover_info` / `cover_image`：见 §4.0.1。

**真实示例（普通多 P 视频，实测）**

```json
{
  "id": 1,
  "link": "https://www.bilibili.com/video/BV1xx411c7mD",
  "title": "测试视频一",
  "intro": "简介内容",
  "cover": "/storage/images/abc.webp",
  "bvid": "BV1xx411c7mD",
  "pubtime": 1749873600,
  "attr": 0, "invalid": 0, "frozen": 0, "cache_image": "",
  "page": 2,
  "fav_time": 1749947400,
  "created_at": "2025-06-14T04:00:05.000000Z",
  "updated_at": "2025-06-15T00:30:00.000000Z",
  "video_downloaded_at": "2025-06-16 09:00:00",
  "video_downloaded_num": 1,
  "duration": 300,
  "upper_id": 2001,
  "deleted_at": null,
  "type": 2,
  "audio_downloaded_num": 0,
  "comments_updated_at": "2025-07-01 10:00:00",
  "tags": [ { "tag_id": 1, "tag_name": "音乐", "tag_type": "bgm", "jump_url": "https://x" } ],
  "view": 1234,
  "video_parts": [
    { "id": 101, "part": 1, "url": "/storage/videos/1.mp4", "mobile_url": null, "title": "第一P", "downloaded": true },
    { "id": 102, "part": 2, "url": null, "mobile_url": null, "title": "第二P", "downloaded": false }
  ],
  "danmaku_count": 3,
  "cover_info": { "…Cover 对象，见 §4.0.3…" },
  "cover_image": [ "…Cover 对象…" ],
  "parts": [
    {
      "id": 1, "video_id": 1, "cid": 101, "page": 1, "from": "vupload", "part": "第一P",
      "duration": 150, "vid": "v", "weblink": "wb", "width": 1920, "height": 1080, "rotate": 0,
      "first_frame": "",
      "created_at": "2025-06-14T04:00:05.000000Z", "updated_at": "2025-06-16T01:00:00.000000Z",
      "danmaku_downloaded_at": "2025-06-14 13:00:00",
      "video_download_path": "videos/1.mp4",
      "video_downloaded_at": "2025-06-16 09:00:00",
      "mobile_download_path": null,
      "video_download_url": "/storage/videos/1.mp4",
      "mobile_url": null
    },
    {
      "id": 2, "video_id": 1, "cid": 102, "page": 2, "from": "vupload", "part": "第二P",
      "duration": 150, "vid": "v2", "weblink": "wb2", "width": 1920, "height": 1080, "rotate": 0,
      "first_frame": "",
      "created_at": "2025-06-14T04:00:05.000000Z", "updated_at": "2025-06-16T01:00:00.000000Z",
      "danmaku_downloaded_at": null,
      "video_download_path": null,
      "video_downloaded_at": null,
      "mobile_download_path": "videos/1.part102_mobile.mp4",
      "video_download_url": null,
      "mobile_url": null
    }
  ],
  "favorite": [
    {
      "id": 31, "title": "收藏夹甲", "cover": "https://i0.hdslb.com/f.jpg",
      "ctime": 1748707200, "mtime": 1748793600, "media_count": 1, "cache_image": "",
      "created_at": "2025-05-31T16:00:00.000000Z", "updated_at": "2025-06-01T16:00:00.000000Z",
      "sort_order": 0, "cover_info": null,
      "pivot": { "video_id": 1, "favorite_list_id": 31 }
    }
  ],
  "subscriptions": [
    {
      "id": 41, "type": "series", "mid": "1", "list_id": null, "name": "订阅甲",
      "url": "", "cover": "", "description": "", "total": "0", "status": 1,
      "last_check_at": "2025-06-20 10:00",
      "created_at": "2025-05-31T16:00:00.000000Z", "updated_at": "2025-06-01T16:00:00.000000Z",
      "cache_image": "", "media_id": null, "sort_order": 0, "cover_info": null,
      "pivot": { "video_id": 1, "subscription_id": 41 }
    }
  ],
  "upper": {
    "id": 1, "mid": 2001, "name": "UP主甲", "face": "https://i0.hdslb.com/face.jpg",
    "created_at": "2024-12-31T16:00:00.000000Z", "updated_at": "2024-12-31T16:00:00.000000Z",
    "cover_info": null
  },
  "audio_part": null
}
```


**真实示例（音频稿件 `type=12`，实测）**

```json
{
  "id": 2, "link": "l2", "title": "无封面视频", "intro": "",
  "cover": "https://i0.hdslb.com/b.jpg", "bvid": "BV2",
  "pubtime": 1735660800, "attr": 0, "invalid": 1, "frozen": 1, "cache_image": "",
  "page": 1, "fav_time": null,
  "created_at": "2024-12-31T16:00:00.000000Z", "updated_at": "2024-12-31T16:00:00.000000Z",
  "video_downloaded_at": null, "video_downloaded_num": 0, "duration": 60,
  "upper_id": null, "deleted_at": null, "type": 12, "audio_downloaded_num": 0,
  "comments_updated_at": null, "tags": null, "view": 0,
  "video_parts": [
    { "id": 91001, "part": 1, "url": null, "title": "无封面视频", "downloaded": false }
  ],
  "danmaku_count": 0,
  "cover_info": null,
  "cover_image": [],
  "parts": [],
  "favorite": [],
  "subscriptions": [],
  "upper": null,
  "audio_part": {
    "id": 1, "video_id": 2, "sid": 91001, "duration": 60,
    "audio_downloaded_at": null, "audio_download_path": null,
    "created_at": "2024-12-31T16:00:00.000000Z", "updated_at": "2024-12-31T16:00:00.000000Z",
    "audio_download_url": null
  }
}
```

> 音频的 `video_parts[0]` **没有 `mobile_url` 键**（对比普通视频项）。

**4) 数据库/文件读取逻辑**

- 查询：`Video::query()->where('id', $id)->first()`（SoftDeletes 过滤软删除 → 已软删除返回 404）→ `load('parts')` → `load(['favorite','subscriptions','upper','audioPart'])`。
- HTTP 上下文额外由全局 scope 预加载 `coverImage`（`morphToMany` 经 `coverables`）。
- `video_parts`：`VideoService::getAllPartsVideoForUser($video)`：
  - `type=12`：取 `audioPart`（已预加载）；无记录 → `[]`；有记录 → 单元素（`id=sid, part=1, url=audio_download_url, title=videos.title, downloaded=(bool) audio_download_path`）。
  - 其它：遍历 `parts` 关系映射（含 `mobile_url`，见 §4.0.2）；`url` 为 `video_download_url ?: null`。
- `danmaku_count`：`DanmakuService::getVideoDanmakuCount($video)`：
  - `cids = $video->parts->pluck('cid')`；`empty($cids)` → `0`（音频稿件无分 P → `0`）；
  - `Danmaku::whereIn('cid',$cids)->count()`（主库 `danmaku`）+ `(int) DanmakuFile::whereIn('cid',$cids)->sum('count')`（主库 `danmaku_files`）。
- 文件：`video_download_url`/`mobile_url`/`audio_download_url` 见 §3.2-§3.4（仅 `mobile_url` 做 `Storage::disk('public')->exists()` 探测）。
- 缓存：无 Redis（每个请求实时查询）。

**5) 边界与异常**

| 场景 | 结果 |
| :--- | :--- |
| 不存在 / 已软删除 | HTTP 404，`{\n    "message": ""\n}`（`abort(404)`；debug 时含 trace） |
| `{id}` 非数字（如 `/api/videos/abc`） | HTTP 500，`{"message":"Server Error"}`（TypeError，实测） |
| 未登录（门禁开启时） | HTTP 401，见 §1.2 |
| 无分 P / 无音频 / 无收藏 / 无订阅 / 无 UP | 对应字段分别为 `[]` / `[]` / `[]` / `[]` / `null`，不省略键 |
| 无本地封面 | `cover_info: null`，`cover_image: []`（HTTP），`cover` 为 B站外链 |

---

### 4.3 `DELETE /api/videos/{id}` — 删除视频（单删 / 批量）

**1) 方法与路径**

- `DELETE /api/videos/{id}`（`routes/api.php:17` → `VideoController@destroy(Request, string $id)`）
- `{id}`：`videos.id`（字符串入参，内部 `array_map('intval', ...)`）。

**2) 鉴权 + Body 参数**

- 鉴权：§1.2；额外开关：`config('services.bilibili.setting_read_only')`（`BILIBILI_SETTING_READ_ONLY`）为真时 **`abort(403)`**。
- Body（JSON，`$request->validate`）：

| 字段 | 类型 | 必填 | 默认值 | 校验规则 | 语义 |
| :--- | :--- | :--- | :--- | :--- | :--- |
| `extend_ids` | array\<int\> | 否 | `null` | `nullable\|array` + `extend_ids.*` => `integer` | 批量删除的追加 ID（与路径 `{id}` 合并为 `ids`） |
| `permanent` | boolean | 否 | `true`（`(bool)($validated['permanent'] ?? true)`） | `nullable\|boolean` | `true`=彻底删除（清理全部关联数据 + 强制删除行）；`false`=只删本地文件并重置下载状态，**不软删除视频记录** |
| `requeue` | boolean | 否 | `false` | `nullable\|boolean` | 仅 `permanent=false` 时有效：清空后若视频被软删除则 `restore()`，并把分 P/音频重新入下载队列（`download_queue`） |

- 前端（`resources/js/api/video.ts::deleteVideo`）固定发送 `{extend_ids, permanent: options?.permanent ?? true, requeue: options?.requeue ?? false}`；`VideoView.vue` 弹窗默认 `permanent=false`、`requeue=false`；`VideoManagement.vue` 批量删除走默认（`permanent=true`）。

**3) 响应 JSON 精确结构**

成功（`$deletedIds` 非空）：

```json
{ "code": 0, "message": "Video deleted successfully", "deleted_ids": [1] }
```

失败/无匹配（`$deletedIds` 为空）：

```json
{ "code": 1, "message": "Video deletion failed" }
```

- 两种均为 **HTTP 200**。
- `deleted_ids`：int 数组（处理成功的 `videos.id`，含 `extend_ids` 中命中的 ID；不存在的 ID 被静默忽略）。
- `message` 为英文固定串（与其它接口中文 message 风格不同）。


**4) 数据库/文件逻辑（`VideoService::deleteVideos`）**

逐条视频执行：

1. `removeVideoFilesAndResetState($video)`（**两种模式都会执行**）：
   - 每个分 P：`DownloadVideoService::deleteVideoPartFile()` 删除 `videos/{video_id}.mp4` / `videos/{video_id}.part{page}.mp4` / `videos/{video_id}.part{cid}.mp4` 及其 `.hash`（**`_mobile.mp4` 不删**）；随后 `video_download_path=null`、`video_downloaded_at=null` 并保存。
   - 音频：按 §3.4 规则删除 `audio_download_path` 对应文件，置 `audio_download_path=null`、`audio_downloaded_at=null` 并保存。
2. `permanent=true`：
   - `purgeVideoData($video)`：按 `video_parts.cid` 集合 `DanmakuFileStore::deleteMany($cids)`（删除 `{danmaku.path}/{cid}.json.gz` 文件 + `danmaku_files` 索引行 + `danmaku` 该 cid 行）；`Danmaku::where('video_id',...)->delete()`；`DanmakuFile::where('video_id',...)->delete()`；`Comment::where('video_id',...)->delete()`（**经 `UsesCommentsDatabase` → 拆分激活时删 `comments.sqlite.comments`，否则删主库 `comments`**）；`VideoPart`/`AudioPart` 按 `video_id` 删除；`favorite_list_videos` / `subscription_videos` 按 `video_id` 删除；`coverables` 按 `coverable_id + coverable_type='App\Models\Video'` 删除（`covers` 本体不删，可能被其它对象共享）。
   - `forceDelete()` 真删 `videos` 行；派发事件 `VideoUpdated($video->getAttributes(), [])`。
   - 涉及库/表：`database.sqlite`（`videos`, `video_parts`, `audio_parts`, `danmaku`, `danmaku_files`, `favorite_list_videos`, `subscription_videos`, `coverables`）+ 可选 `comments.sqlite.comments`。
3. `permanent=false`：
   - `video.video_downloaded_num = 0`、`video.video_downloaded_at = null` 并保存（**不软删除、`deleted_at` 仍为 null**）。
   - 若 `requeue=true`：`$video->trashed()` 时 `restore()`；`enqueueVideoDownloadTasks($video)`：
     - 音频（`type=12` 且有 `audioPart`）→ `DownloadQueueService::enqueueAudio($audioPart)`；
     - 否则遍历 `parts` → `enqueueVideo($part)`；
     - 队列行写入 `database.sqlite.download_queue`：`type='video'|'audio'`、`unique_key="video:{video_part_id}"` / `"audio:{video_id}"`、`status='pending'`、`priority=0`、`retry_count=0`；若已存在 `pending`/`running` 的同 `unique_key` 记录则跳过（返回 null）。
   - 事件 `VideoUpdated($video->getAttributes(), [])`。
4. 收尾 `Log::info('Delete videos completed', ['ids','deleted_ids','permanent','requeue'])`。

**异步队列/监听器副作用**（事件自动发现）：`VideoUpdated(old, new=[])` 触发：
- `UpdateVideosCache`（`ShouldQueue`，`$queue='fast'`）：抢 `Cache::lock('locking:update_all_videos_cache', 20)` 成功才重建整张 `/api/progress` 缓存（`video_list:v2` + 总数键；20 秒防抖，抢不到直接跳过）。
- `VideoPartUpdate`（`ShouldQueue`）：`newVideo` 为空 → 直接返回。
- `VideoImageDownload` / `SendVideoFreezeMessage`（同步监听）：`newVideo` 为空 → 直接返回。

**5) 边界与异常**

| 场景 | 结果 |
| :--- | :--- |
| `setting_read_only=true` | HTTP 403，`{\n    "message": ""\n}`（实测） |
| `permanent`/`requeue` 非布尔（如 `"abc"`）、`extend_ids` 非数组或元素非整数 | HTTP 422（Laravel 校验错误体） |
| `id` 不存在 / 已软删除 | 不处理该 ID；若全部 ID 都未命中 → `{"code":1,"message":"Video deletion failed"}`（HTTP 200，实测） |
| 非永久删除 | 视频记录保留、`deleted_at` 不变、`video_downloaded_num=0`；**`mobile_download_path` 与其 `_mobile.mp4` 文件保留** |
| 永久删除后再次 GET 详情 | 404 |
| 队列未启动（redis worker 缺失） | `video_list:v2` 缓存不会立即刷新，`/api/progress` 仍返回旧缓存直至 TTL(86400s) 过期或下次重建 |


---

### 4.4 `GET /api/videos/{id}/tags` — 视频标签

**1) 方法与路径**

- `GET /api/videos/{id}/tags`（`routes/api.php:59` → `VideoController@tags($id)`）
- `{id}`：`videos.id`。

**2) 鉴权 + 参数**

- 鉴权：§1.2。
- 无 Query / Body 参数；`$id` 无类型约束（非数字串不 TypeError，走查不到分支）。

**3) 响应 JSON 精确结构**

成功：

```json
{
  "code": 0,
  "data": [
    { "tag_id": 1, "tag_name": "音乐", "tag_type": "bgm", "jump_url": "https://x" }
  ]
}
```

- `code`：int `0`。
- `data`：`videos.tags` 经 `array` cast 后的数组；`tags` 为 SQL `NULL` 时 `?? []` → **`[]`**（不会返回 `null`）。
- 元素字段与写入端（`DownloadVideoTagsJob`）严格一致：`tag_id`(int|null)、`tag_name`(string)、`tag_type`(string，`bgm`/`topic`/`ordinary` 等，默认 `ordinary`)、`jump_url`(string，默认 `""`)。

真实示例（实测）：

```json
{"code":0,"data":[{"tag_id":1,"tag_name":"音乐","tag_type":"bgm","jump_url":"https://x"}]}
```

视频不存在（HTTP 200）：

```json
{ "code": 404, "message": "Video not found" }
```

**4) 数据库读取逻辑**

- 库：`database.sqlite`，表 `videos`；`Video::select('id','tags')->find($id)`（SoftDeletes 生效：已软删除查不到）。
- 缓存/队列：无。
- 前端：`resources/js/api/video.ts::getVideoTags` 取 `data.data || []`；`VideoView.vue` 在 `videoInfo.id` 变化时调用并回填 `videoInfo.tags`（详情接口本身已带 `tags`，此处为二次刷新）。

**5) 边界与异常**

| 场景 | 结果 |
| :--- | :--- |
| 视频不存在 / 已软删除 | HTTP 200，`{"code":404,"message":"Video not found"}`（实测） |
| `tags` 为 `NULL` | `{"code":0,"data":[]}` |
| `tags` 为 `[]` | `{"code":0,"data":[]}` |

---

### 4.5 `GET /api/progress` — 进度页视频列表（支持全量 / 分块）

**1) 方法与路径**

- `GET /api/progress`（`routes/api.php:20` → `VideoController@progress(Request)`）
- 无路径参数。

**2) 鉴权 + Query 参数**

- 鉴权：§1.2。
- **未调用 `validate`**，参数不做类型校验（全部 `(int)` 强转）。

| 参数 | 类型 | 必填 | 默认值 | 规则/语义 |
| :--- | :--- | :--- | :--- | :--- |
| `limit` | int | 否 | 无（不传 = 全量模式） | 只要 `limit` 非 `null` 且非 `''` 即进入**分块模式**；`limit = max(1, min(5000, (int)$input))`（上限 5000） |
| `offset` | int | 否 | `0` | 分块模式生效；`max(0, (int)$input)` |

**3) 响应 JSON 精确结构**

**分块模式**（带 `limit`）：

```json
{
  "data": [ { "…§4.5.1 轻量视频元素…" } ],
  "stat": { "count": 2, "downloaded": 1, "invalid": 1, "valid": 1, "frozen": 0 },
  "offset": 0,
  "limit": 1,
  "total": 2,
  "has_more": true
}
```

- `offset`/`limit`/`total`：int；`has_more`：**boolean**（`($offset + $limit) < $total`）。

**全量模式**（不带 `limit`）：

```json
{
  "data": [ { "…§4.5.1 轻量视频元素…" } ],
  "stat": { "count": 2, "downloaded": 1, "invalid": 1, "valid": 1, "frozen": 0 }
}
```

- 仅两键，**没有** `offset/limit/total/has_more`（`ProgressApiChunkTest::test_default_mode_returns_full_list_for_compat` 断言 `has_more` 不存在）。


**4.5.1 轻量视频元素（`data[]`，非 Eloquent 序列化，字段与类型实测）**

| 字段 | JSON 类型 | 说明 |
| :--- | :--- | :--- |
| `id` | number(int) | `videos.id` |
| `title` | string | `videos.title` |
| `bvid` | string | `videos.bvid` |
| `pubtime` | number(int)\|null\|false | `strtotime(pubtime)`；空 → `null`；非 datetime 文本 → `false` |
| `fav_time` | number(int)\|null\|false | `strtotime(fav_time)`；空 → `null`；历史纯数字串（如 `"1750000000"`）时 `strtotime` 返回 `false` → **JSON `false`**（排序不受影响，见下） |
| `page` | number(int) | 分 P 数 |
| `video_downloaded_num` | number(int) | 已下载分 P 数 |
| `audio_downloaded_num` | number(int) | 音频已下载数 |
| `frozen` | number(int) | `0`/`1` |
| `invalid` | number(int) | `0`/`1` |
| `cover` | string | `videos.cover` 原始值（**不替换为本地图**，本查询为裸 SQL） |
| `created_at` | string | **原样 DB 字符串** `"2025-06-14 12:00:00"`（不是 ISO-8601） |
| `duration` | number(int) | 秒 |
| `view` | number(int) | 播放量 |
| `cover_image_url` | string\|null | `covers.path ? Storage::url(path) : null`（LEFT JOIN `coverables`+`covers`，`coverable_type='App\Models\Video'`）；无本地封面 → `null` |

> 注意：`data[]` **不含** `cover_info`、`upper_name`、`danmaku_count`（`upper_name`/`danmaku_count` 仅 `/api/fav/{id}/videos` 的轻量查询带出）。`ProgressVideo.vue` 里写的 `item.cover_info?.image_url` 在该接口下恒为 `undefined`（`ProgressView.vue` 已用 `video.cover_image_url ?? video.cover_info?.image_url ?? …` 兜底）。

**真实示例（实测）**

```json
{"data":[{"id":1,"title":"视频A","bvid":"BV1","pubtime":1749873600,"fav_time":1749947400,"page":1,"video_downloaded_num":1,"audio_downloaded_num":0,"frozen":0,"invalid":0,"cover":"https://i0.hdslb.com/a.jpg","created_at":"2025-06-14 12:00:00","duration":10,"view":100,"cover_image_url":"/storage/images/a.webp"}],"stat":{"count":2,"downloaded":1,"invalid":1,"valid":1,"frozen":0},"offset":0,"limit":1,"total":2,"has_more":true}
```

```json
{"data":[{"id":1,"title":"视频A","bvid":"BV1","pubtime":1749873600,"fav_time":1749947400,"page":1,"video_downloaded_num":1,"audio_downloaded_num":0,"frozen":0,"invalid":0,"cover":"https://i0.hdslb.com/a.jpg","created_at":"2025-06-14 12:00:00","duration":10,"view":100,"cover_image_url":"/storage/images/a.webp"},{"id":2,"title":"视频B","bvid":"BV2","pubtime":1749787200,"fav_time":null,"page":1,"video_downloaded_num":0,"audio_downloaded_num":0,"frozen":0,"invalid":1,"cover":"https://i0.hdslb.com/b.jpg","created_at":"2025-06-13 12:00:00","duration":20,"view":50,"cover_image_url":null}],"stat":{"count":2,"downloaded":1,"invalid":1,"valid":1,"frozen":0}}
```

**4) 数据来源 / 缓存 / SQL 逻辑**

- `stat`：`getVideosStat([])` → 实时聚合 `database.sqlite.videos`（含 `SoftDeletes` 过滤；`COUNT(*)`/`SUM(CASE ...)` 五项，`(int)` 强转）。
- `data` 来源（Redis 分块缓存）：
  1. 首选 `video_list:v2`（Redis List，每元素是一块 500 条的 JSON 数组，TTL 86400s）+ `video_list:v2:total`；
     - 全量模式：逐块 `lIndex` 解码拼装（`getVideosCache()`）；
     - 分块模式：只解码 `offset..offset+limit` 命中的块（`getVideosCacheSlice()`）；
     - 总量：`getVideosCacheTotal()` 读 `video_list:v2:total`（**若该键丢失 → `(int)null = 0`**，`has_more` 变 `false`、`total` 为 0，前端循环会在第一块后停止）。
  2. 无 v2 时回退旧键 `video_list`（整体 JSON 字符串，`json_decode`）。
  3. 两者皆无 → `getAllVideosLightweight()` 实时重建（单条 SQL：`videos LEFT JOIN coverables ON coverable_id=videos.id AND coverable_type='App\Models\Video' LEFT JOIN covers`，`whereNull('videos.deleted_at')`）并写回 v2 缓存。
- 重建时 SQL 排序：`ORDER BY COALESCE(strftime('%s', videos.fav_time), CAST(videos.fav_time AS INTEGER), strftime('%s', videos.created_at)) DESC`（`fav_time` 三种历史形态统一归一到 epoch，空回退 `created_at`；见 `VideoListDefaultOrderTest`）。
- 缓存写入端：`VideoService::updateVideosCache()`（`RebuildVideosCacheJob` 与监听器 `UpdateVideosCache` 调用；写前 `del` 两个 v2 键，按 500 条分块 `rPush`，最后 `set total` 并 `expire 86400`）。
- 本接口不主动失效缓存；`stat` 永不缓存。

**5) 边界与异常**

| 场景 | 结果 |
| :--- | :--- |
| 无数据 | `{"data":[],"stat":{"count":0,...}}`（`data` 为 `[]` 不是 `null`） |
| `limit=99999` | 夹紧为 5000；数据不足时返回实际条数，`has_more=false` |
| `limit=0` / 负数 | `max(1, ...)` → `limit=1` |
| `limit=abc` | `(int)'abc'=0` → 进入分块模式且 `limit=1`（无 422） |
| `offset` 超出总数 | `data: []`，`has_more: false`，`total` 正常 |
| `video_list:v2:total` 缺失（仅 List 在） | `total: 0`、`has_more: false` |
| 前端行为 | `ProgressView.vue` 以 `CHUNK_SIZE=3000` 循环拉取 `fetch('/api/progress?offset=…&limit=3000')`，`while (offset < total)`，并用 `stat` 计算下载进度条百分比 |


---

### 4.6 `GET /api/danmaku` — 获取指定 cid 的播放器弹幕（含 ETag 协商缓存）

**1) 方法与路径**

- `GET /api/danmaku`（`routes/api.php:19` → `VideoController@danmaku(Request)`）
- 无路径参数；cid 走 Query `id`。

**2) 鉴权 + Query 参数**

- 鉴权：§1.2。
- 无 `validate`。

| 参数 | 类型 | 必填 | 默认值 | 说明 |
| :--- | :--- | :--- | :--- | :--- |
| `id` | int\|string（分 P `cid`） | 是（逻辑必填） | 无 | `$request->input('id')`；`null`/`''`/`0`/`"0"` 等 falsy 值 → 错误分支（`code:1`）。**不校验该 cid 是否属于某视频**，任意 cid 都可查询 |

**3) 响应 JSON 精确结构**

成功（HTTP 200，响应头 `ETag: "<32位md5>"`、`Cache-Control: public, max-age=60`）：

```json
{
  "code": 0,
  "data": [
    {
      "text": "遗留弹幕",
      "time": 1.5,
      "mode": 0,
      "color": "#FFFFFF",
      "border": false,
      "style": {}
    }
  ]
}
```

| 字段 | JSON 类型 | 转换规则（`DanmakuConverterService`） |
| :--- | :--- | :--- |
| `text` | string | `content`；若内容是 JSON 数组且含索引 4（高级弹幕）→ 降级取 `decoded[4]`，否则原文 |
| `time` | number(秒，浮点) | `round(progress / 1000, 3)`（DB/文件 `progress` 为毫秒）；整数秒输出为整数数值（如 `1`），有小数则如 `1.5` |
| `mode` | number(int) | B站 `mode` 映射：`5→1`（顶部）、`4→2`（底部）、其余（1-3 滚动、6-9 高级降级）→ `0` |
| `color` | string | 十进制整数 → `#RRGGBB` 大写十六进制（`16777215` → `#FFFFFF`） |
| `border` | boolean | 恒 `false` |
| `style` | object | 恒空对象 `{}`（`new \stdClass()`，**不是 `[]`**） |

- 缺少 `id`（HTTP 200，无 ETag 头）：

```json
{ "code": 1, "message": "CID 参数不能为空", "data": [] }
```

- 协商缓存命中（`If-None-Match` 与当前 ETag 字符串**完全相等**，含双引号）：**HTTP 304，空响应体**，仍带 `ETag` 与 `Cache-Control: public, max-age=60`（实测 `DanmakuApiCacheTest::test_etag_not_modified_returns_304` 验证）。
- 未知 cid（无文件、无遗留行）：HTTP 200，`{"code":0,"data":[]}`，仍返回 ETag/Cache-Control（实测）。

**真实示例（实测，cid=101 含 1 条 `danmaku` 遗留行）**

```
HTTP/1.1 200
ETag: "57d4146f9e9fa86c7b8fa9e581b49773"
Cache-Control: max-age=60, public

{"code":0,"data":[{"text":"遗留弹幕","time":1.5,"mode":0,"color":"#FFFFFF","border":false,"style":{}}]}
```

**4) 数据库/文件/缓存逻辑**

- 数据读取（`DanmakuFileStore::merged($cid)`，均为主库/本地盘）：
  - 文件：`config('danmaku.path')`（默认 `storage/app/public/danmaku`，可用 `DANMAKU_PATH` 覆盖）下 `{cid}.json.gz`；无扩展名限制；`gzdecode` 后 `json_decode`；读取/解压/解析失败 → `Log::error` + `[]`。
  - 遗留行：`database.sqlite.danmaku` 表 `where cid = ?`（`id, progress, mode, color, content`）；**不涉及 `comments.sqlite`**。
  - 合并去重：文件项在前、遗留行在后；按 `id` 去重（无 `id` 用 `md5(content|progress|mode)`），后者覆盖前者；统一字段 `{id, progress(int 毫秒), mode(int), color(int), content(string)}`。
- 转换缓存：`Cache::get('danmaku:conv:{cid}:{etag}')`；未命中则 `DanmakuConverterService::convert()` 后 `Cache::put(..., 604800)`（7 天；`CACHE_STORE=redis` 时落 Redis）。
- ETag 计算（`danmakuEtag`）：`md5(cid . '|' . danmaku_files.count(无则0) . '|' . danmaku_files.updated_at 的 Unix 时间戳(无则0) . '|' . danmaku 遗留行 count)`；两次轻量查询（`danmaku_files` 主键查询 + `danmaku.cid` 索引 count）。
- 响应头：`ETag: "<md5>"`（PHP 双引号包裹）、`Cache-Control: public, max-age=60`。
- 内容变更（重新下载/迁移/删除）→ 指纹变化 → 新缓存键 + 新 ETag，旧键自然过期，无脏读。

**5) 边界与异常**

| 场景 | 结果 |
| :--- | :--- |
| 缺 `id` / `id=0` / `id=""` | HTTP 200，`{"code":1,"message":"CID 参数不能为空","data":[]}`（实测） |
| 未知 cid / 文件损坏 / 无遗留行 | HTTP 200，`{"code":0,"data":[]}`（+ ETag 头） |
| `If-None-Match` 命中 | HTTP 304，空体；`If-None-Match` 不匹配/缺失 → 200 全量 |
| `id` 传数组（`?id[]=1`） | `(string)$cid` 转换告警/`Array` 字符串 → 查不到 → `data: []`（未做类型校验） |
| 前端用法 | `resources/js/api/video.ts::getVideoDanmaku(cid)` 取 `data.data`；`VideoView.vue` 点击分 P 时拉取并按 `time` 升序排序后交给 ArtPlayer 弹幕插件 |

---

### 4.7 `POST /api/videos/{id}/danmaku/refresh` — 按分 P 排队刷新弹幕

**1) 方法与路径**

- `POST /api/videos/{id}/danmaku/refresh`（`routes/api.php:18` → `VideoController@refreshDanmaku(Request, int $id)`）
- `{id}`：`videos.id`（int 签名，非数字 → 500）。

**2) 鉴权 + 参数**

- 鉴权：§1.2；`setting_read_only=true` → HTTP 403。
- 无 Query / Body 参数（不读取请求体）。

**3) 响应 JSON 精确结构**

| 场景 | 响应体（HTTP 200） |
| :--- | :--- |
| 成功入队 | `{"code":0,"message":"弹幕更新任务已加入队列","parts_queued":2}` |
| 音频稿件 | `{"code":1,"message":"音频稿件不支持分 P 弹幕同步","parts_queued":0}` |
| 无分 P | `{"code":1,"message":"暂无可更新的分 P","parts_queued":0}` |

- `parts_queued`：int（该视频 `video_parts` 数量）。
- 视频不存在/已软删除 → HTTP 404 `{\n    "message": ""\n}`（`abort(404)`）。

**真实示例（实测）**

```json
{"code":0,"message":"弹幕更新任务已加入队列","parts_queued":2}
```

```json
{"code":1,"message":"音频稿件不支持分 P 弹幕同步","parts_queued":0}
```

**4) 数据库/队列逻辑**

- 查询：`Video::query()->with(['parts' => fn($q) => $q->orderBy('page')])->find($id)`（`database.sqlite.videos` + `video_parts`，按 `page` 升序；SoftDeletes 过滤）。
- 判定顺序：`$video->isAudio()`（`type===12`）→ 音频错误分支；`$video->parts->isEmpty()` → 无分 P 分支。
- 入队：`foreach ($parts as $index => $part) DownloadDanmakuJob::dispatch($part)->delay(now()->addMinutes($index))`：
  - 每个分 P 一个 `DownloadDanmakuJob`（构造器 `onQueue('slow')`，本处不覆盖队列名 → 落 **`slow`** 队列）；延迟 `index` 分钟（第 0 个立即，后续每 P 递增 1 分钟，避免集中触发 B站风控）；
  - `DownloadDanmakuJob` 属性：`$tries=3`、`$backoff=[60,300,600]`；执行 `DownloadDanmakuAction`（写 `{danmaku.path}/{cid}.json.gz`、更新 `danmaku_files`、自迁移清 `danmaku` 遗留行、更新 `video_parts.danmaku_downloaded_at`）。
- 无去重：重复调用会重复投递任务。
- 缓存/DB 写入：本接口同步阶段不写库，只入队。

**5) 边界与异常**

| 场景 | 结果 |
| :--- | :--- |
| `setting_read_only=true` | HTTP 403 `{\n    "message": ""\n}`（实测） |
| 视频不存在 / 已软删除 | HTTP 404 `{\n    "message": ""\n}` |
| `{id}` 非数字 | HTTP 500 `{"message":"Server Error"}` |
| 音频（`type=12`） | `code:1` 文案提示，HTTP 200 |
| 无 `video_parts` 记录 | `code:1` 文案提示，HTTP 200 |
| 队列/Horizon 未运行 | 返回成功但任务滞留 Redis（`slow` 队列） |


---

### 4.8 `POST /api/videos/{id}/update-danmaku` — 手动插队更新弹幕

**1) 方法与路径**

- `POST /api/videos/{id}/update-danmaku`（`routes/api.php:62` → `VideoController@updateDanmaku($id)`）
- `{id}`：`videos.id`（无类型约束）。

**2) 鉴权 + 参数**

- 鉴权：§1.2。**注意：此接口未检查 `setting_read_only`**（与 `danmaku/refresh` 不同）。
- 无 Query / Body 参数。

**3) 响应 JSON 精确结构**

| 场景 | 响应体（均 HTTP 200） |
| :--- | :--- |
| 成功 | `{"code":0,"message":"弹幕更新任务已优先插队执行"}`（实测） |
| 视频不存在/软删除 | `{"code":404,"message":"Video not found"}` |
| 投递异常 | `{"code":500,"message":"任务投递失败: <异常信息>"}`（`catch (\Exception)`） |

**4) 数据库/队列逻辑**

- 查询：`Video::with('parts')->find($id)`（`database.sqlite.videos` + `video_parts`，SoftDeletes 过滤；HTTP 下另有 `coverImage` 预加载）。
- 对每个 part 执行 `DownloadDanmakuJob::dispatch($part)->onQueue('fast')`（覆盖构造器的 `slow` 队列 → **`fast`**，无延迟）。
- **不区分音频稿件**、**无 `parts` 为空判断**（Collection 恒真 → 空集合时不投递任何任务但仍返回 `code:0`）。
- 同步阶段不写库、不改缓存。

**5) 边界与异常**

| 场景 | 结果 |
| :--- | :--- |
| 视频不存在 | HTTP 200 `{"code":404,"message":"Video not found"}` |
| 音频稿件 / 无分 P | HTTP 200 `{"code":0,...}`（实际未投递任务） |
| `setting_read_only=true` | 不受限（仍会入队） |
| 前端 | `resources/js/api/video.ts::triggerUpdateDanmaku` → `VideoView.vue::handleUpdateDanmaku`（`code===0` 才提示成功） |

---

### 4.9 `POST /api/videos/{id}/update-comments` — 手动插队更新评论

**1) 方法与路径**

- `POST /api/videos/{id}/update-comments`（`routes/api.php:63` → `VideoController@updateComments($id)`）
- `{id}`：`videos.id`。

**2) 鉴权 + 参数**

- 鉴权：§1.2；未检查 `setting_read_only`。
- 无 Query / Body 参数。

**3) 响应 JSON 精确结构**

| 场景 | 响应体（均 HTTP 200） |
| :--- | :--- |
| 成功 | `{"code":0,"message":"评论更新任务已优先插队执行"}`（实测） |
| 视频不存在 | `{"code":404,"message":"Video not found"}` |
| 投递异常 | `{"code":500,"message":"任务投递失败: <异常信息>"}` |

**4) 数据库/队列逻辑**

- 查询：`Video::find($id)`（`database.sqlite.videos`，SoftDeletes 过滤）。
- 投递：`DownloadCommentsJob::dispatch($video)->onQueue('fast')`（构造器默认 `comments` 队列，被覆盖为 **`fast`**；`$tries=3`、`$timeout=1800`、`$backoff=[60,300,600]`）。
- 任务执行（`DownloadCommentsJob::handle`）：先读 `settings.download_comments_enabled`（`SettingsService::get`；缺省视为 `'on'`，非 `'on'` 直接跳过并写日志）；随后 `DownloadCommentsAction` 拉取评论写入评论三表（拆分激活时落 `comments.sqlite`，否则 `database.sqlite`），**不更新 `videos.comments_updated_at`**（仅 `app:download-all-comments` 轮询分支在 `DownloadAllComments.php:160-163` 更新；以源码与 `api/03_comments_danmaku.md:783` 为准）。本接口本身不同步写库。

**5) 边界与异常**

| 场景 | 结果 |
| :--- | :--- |
| 视频不存在 | HTTP 200 `{"code":404,"message":"Video not found"}` |
| `download_comments_enabled != 'on'` | 接口仍返回 `code:0`，任务执行期跳过（日志记录） |
| 前端 | `triggerUpdateComments` → `VideoView.vue::handleUpdateComments` |

---

### 4.10 `POST /api/videos/{id}/update-stats` — 手动插队更新播放量/基础信息

**1) 方法与路径**

- `POST /api/videos/{id}/update-stats`（`routes/api.php:64` → `VideoController@updateStats($id)`）
- `{id}`：`videos.id`。

**2) 鉴权 + 参数**

- 鉴权：§1.2；未检查 `setting_read_only`。
- 无 Query / Body 参数。

**3) 响应 JSON 精确结构**

| 场景 | 响应体（均 HTTP 200） |
| :--- | :--- |
| 成功 | `{"code":0,"message":"数据更新任务已优先插队执行"}`（实测） |
| 视频不存在 | `{"code":404,"message":"Video not found"}`（实测） |
| 投递异常 | `{"code":500,"message":"任务投递失败: <异常信息>"}` |

**4) 数据库/队列逻辑**

- 查询：`Video::find($id)`（`database.sqlite.videos`，SoftDeletes 过滤）。
- 投递：`PullVideoInfoJob::dispatch($video->bvid)->onQueue('fast')`（默认队列 `default` 被覆盖为 **`fast`**；`$tries=3`、`$timeout=120`）。
- 任务执行：`PullVideoInfoAction::execute($bvid)` 拉取 B站视频信息，更新 `videos`（标题/简介/封面/`view`/`frozen`/`invalid` 等）与 `video_parts`（`UpdateVideoPartsAction`），并派发 `VideoUpdated` 事件（触发封面下载、缓存重建等）。本接口本身只入队。

**5) 边界与异常**

| 场景 | 结果 |
| :--- | :--- |
| 视频不存在 | HTTP 200 `{"code":404,"message":"Video not found"}`（实测） |
| 前端 | `triggerUpdateStats` → `VideoView.vue::handleUpdateStats` |


---

### 4.11 静态媒体路由：`GET/HEAD /storage/*` — 视频 Range 流、封面/图片、音频、弹幕文件

**1) 方法与路径**

- `GET /storage/{relativePath}`、`HEAD /storage/{relativePath}`（以及 `Range` / 条件请求头）。
- **不是 Laravel 路由**：由容器内 Caddy 直接提供（`deploy/Caddyfile`，http 与 https 两个站点块内容一致）：

```caddy
respond /.* 404                      # 仅匹配以 "/." 开头的点文件（前缀匹配 "/."），屏蔽 .env/.git 等
root * ../public
handle_path /storage/* {
    uri strip_prefix /storage
    root * ../public/storage/
    file_server
}
encode zstd br gzip
php_server { root ../public; index frankenphp-worker.php; try_files {path} frankenphp-worker.php; resolve_root_symlink }
```

- 说明：`../public/storage` 是构建期 `php artisan storage:link` 生成的软链 → `../storage/app/public`；`resolve_root_symlink` 仅作用于 `php_server`，`/storage/*` 由 `file_server` 直接读软链目录。
- 因此 `/storage/...` 与 Laravel 的 `/api/...`、SPA catch-all 完全分离；`routes/web.php` 的 `/{any}` 不会接管它。

**2) 鉴权 + 参数**

- **免鉴权白名单（隐式）**：`/storage/*` 不经过 `EnsureSsoAuthenticated`（`bootstrap/app.php` 只给 web/api 组挂门禁）。开启 SSO / 密码登录后，只要知道 URL 仍可直接下载/播放（包括 `danmaku/*.json.gz`、`videos/*.mp4`、`images/*.webp`、`videos/au*.mp3`）。
- 无 Query / Body 参数（Caddy 忽略额外查询串）。
- 支持的请求头：标准 HTTP 缓存/分段头（见 3）。

**3) 响应形态（响应头 / 状态码 / Content-Type）**

| 场景 | 状态码 | 响应头 | 说明 |
| :--- | :--- | :--- | :--- |
| 完整下载/播放 | 200 | `Content-Type`（按扩展名）、`Content-Length`、`Last-Modified`、`Accept-Ranges: bytes` | Caddy `file_server` 基于 Go `http.ServeContent` |
| 带 `Range: bytes=start-end` | **206 Partial Content** | `Content-Range: bytes start-end/total`、`Content-Length`（分段长度）、`Accept-Ranges: bytes`、`Content-Type` | 浏览器 `<video>` / ArtPlayer 拖动进度条即依赖此能力；`Range` 不可满足 → **416**（`Content-Range: bytes */total`） |
| `HEAD` | 200（无响应体） | 同 GET | 探测文件大小/类型 |
| `If-Range` / `If-Modified-Since` | 304 或 206/200 | 标准条件请求语义 | 由 `http.ServeContent` 处理 |
| 文件不存在 | 404 | Caddy 默认文本体 `404 page not found`（非 JSON） | 无 `try_files` 回退 |
| 路径以 `/.` 开头（如 `/.env`、`/.git/config`） | 404 | 由 `respond /.* 404` 直接返回（不进入 `file_server`） | 点文件防护（`/.*` 在 Caddy 中按前缀 `/.` 匹配） |
| `encode zstd br gzip` | — | 对可压缩文本（如 `.json`、SVG）可能附加 `Content-Encoding` | 已压缩的 `.mp4`/`.webp`/`.gz` 不会重复压缩 |

**Content-Type 由文件扩展名决定（Go `mime` 表）**，与 `covers.mime_type` 字段无关：

| 扩展名 | 典型 Content-Type | 来源路径示例 |
| :--- | :--- | :--- |
| `.mp4` | `video/mp4` | `video_download_path`（如 `videos/1.mp4`、`videos/1.part102.mp4`）、`mobile_download_path`（`videos/1.part102_mobile.mp4`） |
| `.webm` / `.mkv` | `video/webm` / `video/x-matroska` | 若下载器产出其它封装 |
| `.mp3` | `audio/mpeg` | `audio_download_path`（`videos/au{sid}.mp3`） |
| `.webp` / `.jpg` / `.jpeg` / `.png` / `.gif` | `image/webp` / `image/jpeg` / `image/png` / `image/gif` | `covers.path`（`images/{filename}`） |
| `.json.gz` | `application/gzip`（或 `application/octet-stream`） | `config('danmaku.path')/{cid}.json.gz` → URL `/storage/danmaku/{cid}.json.gz`（通常由 `/api/danmaku` 读取，此路径属于顺带暴露） |

**URL 形态（实测核对 §3.7）**

- 根部署：`/storage/images/abc.webp`、`/storage/videos/1.mp4`、`/storage/videos/1.part102_mobile.mp4`、`/storage/videos/au91001.mp3`、`/storage/danmaku/101.json.gz`。
- 子路径部署（SSO 开启 + base `/mybili`）：同一文件为 `/mybili/storage/...`（由 `ApplyBasePathMiddleware` 改写 `local`/`public` 盘 `url` 后 `Storage::url()` 生成；Caddy 侧仍以 `/storage/*` 匹配，需前置反代先剥掉 `/mybili` 前缀，见 `docs/sso-authentik.md` §6）。
- 前端不做真实拼接（除旧数据兜底 `image()` 拼 `/storage/images/{path}`），图片统一由 `Image.vue`/`ImageDirect.vue` 插入 `<img src>`，视频由 ArtPlayer 直接设置 `art.url`（`Player.vue`），浏览器自行发起 Range 请求。

**4) 文件读取逻辑（磁盘路径解析）**

- 磁盘根：`storage/app/public/`（软链到 `public/storage/`）。
- `video_download_path` → `storage/app/public/{video_download_path}`（例：`videos/1.mp4` / `videos/1.part{cid}.mp4`；§3.2）。
- `mobile_download_path` → `storage/app/public/{mobile_download_path}`（例：`videos/1.part102_mobile.mp4`；§3.3，由 `TranscodeVideoJob` 生成或 `app:sync-mobile-videos` 回填）。
- `audio_download_path` → `storage/app/public/{audio_download_path}`（`videos/au{sid}.mp3`；§3.4）。
- `covers.path` → `storage/app/public/{covers.path}`（`images/{filename}`；§3.5）。
- 弹幕文件 → `config('danmaku.path')/{cid}.json.gz`（默认 `storage/app/public/danmaku`；§3.6）。
- 本模块**无任何 PHP 端流式/分段/图片代理路由**（无 `/api/cover`、无 `/api/video/stream`）；Range 完全由 Caddy 处理，PHP 只负责给出 URL。

**5) 边界与异常**

| 场景 | 结果 |
| :--- | :--- |
| 数据库记录了路径但磁盘文件不存在 | `/storage/...` 返回 404；JSON 字段仍会给出 URL（`video_download_url`/`audio_download_url`/`image_url` 不校验存在；`mobile_url` 会返回 `null`） |
| 磁盘文件存在但 `mobile_download_path` 为空（未转码/未同步） | `mobile_url: null`，前端回落 `url`；`/storage/..._mobile.mp4` 手工访问仍可下载 |
| 非公开 `.env`/`.git` 探测 | `respond /.* 404` 拦截（仅匹配以 `/.` 开头的路径） |
| SSO/密码登录开启 | `/storage/*` **不鉴权**，与 `/api/*` 的 401 形成对比（安全提示，见 §8） |
| 目录请求（如 `/storage/images/`） | `file_server` 默认不列出目录（无 `browse`）→ 403/404 |


---

## 5. 关联接口（消费本模块表结构，契约归属其它模块）

### 5.1 `GET /api/fav/{id}/videos` — 收藏夹/订阅的轻量视频列表（`FavController@videos`）

- 路径：`GET /api/fav/{id}/videos`；`{id} > 0` → 收藏夹 `favorite_list_videos.favorite_list_id`；`{id} < 0` → 订阅 `subscription_videos.subscription_id = abs(id)`；`{id} = 0` → `[]`。
- 鉴权：§1.2。
- 响应：**裸数组**（无 `stat` 外层），元素字段（实测）：

```json
[{"id":1,"title":"V1","bvid":"BV1","pubtime":1749873600,"fav_time":1749947400,"page":1,"video_downloaded_num":1,"audio_downloaded_num":0,"frozen":0,"invalid":0,"cover":"https://e/c.jpg","created_at":"2025-06-14 12:00:00","duration":10,"view":100,"upper_id":2001,"upper_name":"UP甲","danmaku_count":8,"cover_image_url":"/storage/images/a.webp"}]
```

- 数据源：`database.sqlite`，单条 SQL：`videos JOIN favorite_list_videos/subscription_videos LEFT JOIN coverables+covers LEFT JOIN upper`，`whereNull('videos.deleted_at')`；`danmaku_count` 为 `(SELECT COALESCE(SUM(df.count),0) FROM danmaku_files df WHERE df.video_id = videos.id)`；排序：收藏夹路径 `COALESCE(strftime('%s',videos.fav_time), CAST(videos.fav_time AS INTEGER), strftime('%s',videos.created_at)) DESC, videos.created_at DESC`；订阅路径 `videos.pubtime DESC, videos.created_at DESC`。
- 缓存：Redis 键 `fav_videos:v2:{favId}` / `sub_videos:{subId}`，`set` 后 `expire 600`（600 秒）；`RebuildVideosCacheJob` 会按 `fav_videos:*`/`sub_videos:*` 扫描清除。
- 边界：空结果 `[]`；`pubtime`/`fav_time` 经 `strtotime()` 转 int（脏数据 → `false`）；`cover_image_url` 无本地封面为 `null`；`upper_name` 无 UP 记录为 `null`（`leftJoin`）。
- 前端：`resources/js/api/fav.ts::getFavVideos`；`VideoView.vue` 用它构建"同收藏夹播放清单"（过滤 `invalid !== 1`）、`FavlistView.vue` 用它渲染卡片并按 `danmaku_count` 排序。

### 5.2 评论接口（属评论模块，仅列边界）

- `GET /api/videos/{id}/comments`（`VideoController@comments`）：`per_page` 默认 20；`Comment::where('video_id',$id)->where('root',0)->withCount('replies')->with('commentUser')`，按 `is_top desc, like desc` 排序；`paginate()` 返回 Laravel 标准分页外层（`current_page/data/first_page_url/…`）；数据来自 `comments.sqlite`（拆分激活时）或 `database.sqlite`。
- `GET /api/comments/{rootId}/replies`（`VideoController@replies`）：`per_page` 默认 10；`root = rootId`、`like desc`、`paginate()`；数据源同上。
- 这两个接口**不在本模块**的字段核对范围内，仅说明其与本模块 `videos.id` 的关联及跨库读取路径。

---

## 6. 前端调用对照（`resources/js/`）

| 前端文件 | 调用 | 用到的响应字段 |
| :--- | :--- | :--- |
| `api/video.ts::getVideoList` | `GET /api/videos`（自动过滤空值参数，`fav_id` 以字符串传） | `stat.{count,downloaded,invalid,valid,frozen}`、`list[]`（`id,title,cover_info.image_url,...`） |
| `api/video.ts::getVideoInfo` | `GET /api/videos/{id}` | `title, intro, cover, cover_info.image_url, upper.{name,mid,cover_info.image_url}, upper_id, pubtime, fav_time, view, danmaku_count, type, tags, video_parts, favorite, subscriptions` |
| `api/video.ts::deleteVideo` | `DELETE /api/videos/{id}`（body `{extend_ids, permanent, requeue}`） | `code`、`message`、`deleted_ids` |
| `api/video.ts::getVideoDanmaku` | `GET /api/danmaku?id={cid}` | 取 `data`（`{text,time,mode,color,border,style}` 数组；下载弹幕时 `sort((a,b)=>a.time-b.time)` 后导出 JSON 文件） |
| `api/video.ts::getVideoTags` | `GET /api/videos/{id}/tags` | `data[]`（`tag_id/tag_name/tag_type/jump_url`） |
| `api/video.ts::triggerUpdateDanmaku/triggerUpdateComments/triggerUpdateStats` | 三个 `update-*` POST | `code`、`message` |
| `api/video.ts::refreshVideoDanmaku` | `POST /api/videos/{id}/danmaku/refresh` | `code`、`message`、`parts_queued` |
| `api/fav.ts::getFavVideos` | `GET /api/fav/{id}/videos` | `id,title,bvid,cover_image_url,cover,duration,view,danmaku_count,upper_name,invalid` |
| `pages/VideoView.vue` | 上述全部 + `Player.vue` | `video_parts[].{id,url,mobile_url,title,downloaded}` 传入 `Player.switchVideo({url, mobileUrl, danmaku})`；`downloadVideo` 用 `part.url`；`downloadCover` 用 `cover_info.image_url`；`downloadDanmaku` 按 `part.id`（=cid）取弹幕 |
| `pages/VideoManagement.vue` | `getVideoList` + `deleteVideo` | 筛选项：`favId`（正数收藏夹；`''` 不传）、`status`（`all/valid/invalid/frozen`，默认 `valid`）、`downloaded`（`all/yes/no`）、`multiPart`（`all/yes/no`）、`sort`（空/`view`/`danmaku`/`duration`/`pubtime`/`favtime`）、`order`（`desc/asc`）；默认 `sort=''` → 后端不排序 |
| `pages/ProgressView.vue` | `fetch('/api/progress?offset=&limit=3000')` 循环 | `data[]`（`id,title,bvid,pubtime,fav_time,page,video_downloaded_num,audio_downloaded_num,frozen,invalid,cover,created_at,duration,view,cover_image_url`）、`stat`、`total`、`has_more`（按 `offset < total` 循环，未用 `has_more`） |
| `components/Player.vue` | 无直接 HTTP | 小屏/移动端 UA（`<768px` 或移动 UA 或 iPadOS）且 `mobileUrl` 非空 → 用 `mobile_url` 播放，否则 `url` |
| `lib/url.ts` + `components/Image.vue` | 静态资源 | `withBase()` 为站内根相对路径补 `window.__MYBILI_BASE__` 前缀（根部署空串时零变化） |
| `lib/helper.ts::image` | 旧封面兜底 | 非 `/` 开头 → `/storage/images/{path}` |


---

## 7. 边界与异常汇总

| 接口 | 空/缺失结果 | 主要错误 |
| :--- | :--- | :--- |
| `GET /api/videos` | `{"stat":{全0},"list":[]}` | `sort`/`order`/`page`/`page_size`/`fav_id` 非法 → 422；`read_only` 不影响 |
| `GET /api/videos/{id}` | 不存在/软删 → 404 `{"message":""}`；无关系 → `[]`/`null` | `{id}` 非数字 → 500 `{"message":"Server Error"}` |
| `DELETE /api/videos/{id}` | 无命中 → `{"code":1,"message":"Video deletion failed"}`（200） | `read_only` → 403；body 非法 → 422 |
| `GET /api/videos/{id}/tags` | 不存在 → `{"code":404,...}`（200）；`tags=null` → `data:[]` | 无 |
| `GET /api/progress` | `data:[]`；`limit` 夹紧 1..5000；`total` 键缺失 → 0 | 无（无校验、无 422） |
| `GET /api/danmaku` | 无 `id` → `{"code":1,"message":"CID 参数不能为空","data":[]}`（200）；未知 cid → `data:[]` | 无 404；304 走 `If-None-Match` |
| `POST /api/videos/{id}/danmaku/refresh` | 音频/无分P → `code:1`（200）；不存在 → 404 | `read_only` → 403；`{id}` 非数字 → 500 |
| `POST .../update-danmaku` | 不存在 → `{"code":404,...}`（200）；空 parts → `code:0` 但无任务 | 抛异常 → `{"code":500,"message":"任务投递失败: …"}` |
| `POST .../update-comments` | 不存在 → `{"code":404,...}`（200） | 同上 |
| `POST .../update-stats` | 不存在 → `{"code":404,...}`（200） | 同上 |
| `/storage/*` | 文件缺失 → 404（Caddy 文本）；点文件 → 404 | 无鉴权 |

**异步任务/维护动作清单**

- `POST /api/videos/{id}/danmaku/refresh` → `DownloadDanmakuJob`（队列 `slow`，第 i 个分 P 延迟 i 分钟）。
- `POST /api/videos/{id}/update-danmaku` → `DownloadDanmakuJob`（队列 `fast`，立即）。
- `POST /api/videos/{id}/update-comments` → `DownloadCommentsJob`（队列 `fast`）。
- `POST /api/videos/{id}/update-stats` → `PullVideoInfoJob`（队列 `fast`）。
- `DELETE /api/videos/{id}` → `VideoUpdated` 事件 → `UpdateVideosCache`（队列 `fast`，20s 防抖锁重建 `video_list:v2`）；`requeue=true` 时写 `download_queue`（`pending`，`unique_key=video:{partId}` / `audio:{videoId}`）。
- 转码/同步（非本模块接口触发，但写入本模块字段）：`TranscodeVideoJob`（写 `mobile_download_path`）、`app:sync-mobile-videos`（回填）、`app:scan-video-file` / `CheckVideoPartFileToDownloadAction`（回填 `video_download_path`）、`app:scan-cover-image` / `OptimizeImagesJob`（更新 `covers.path/filename`）、`DanmakuFileStore::save()`（写 `danmaku_files` 并清理 `danmaku` 遗留行）。

---

## 8. 核对发现的风险点 / 需评审确认项

1. **`cover_image` 未按预期被剔除**：`LocalImagePrioritizerTrait::toArray()` 中 `unset($array['coverImage'])`，但 Eloquent `relationsToArray()` 因 `$snakeAttributes=true` 输出的键是 `cover_image`，导致 `cover_image` 与 `cover_info` 同时出现在 HTTP 响应中（每个视频多一份完整 Cover 对象，含 `pivot`）。属既有行为，前端未依赖；若后续「瘦身」需同步前端。
2. **`cover_info.pivot` 暴露内部关联结构**：`morphToMany(...)->withTimestamps()` 使 `cover_info` 内含 `pivot{coverable_type,coverable_id,cover_id,created_at,updated_at}`（含内部类名 `App\Models\Video`）。契约按现状记录。
3. **`Video` 未给 `invalid`/`frozen` 加 boolean cast**：JSON 为 `0/1` 数字（`VideoView.vue` 用 `favorite`/`type === 12` 与 `v.invalid !== 1`、`VideoManagement.vue` 用真值判断，均兼容）。文档已明确为 `0/1`。
4. **`strtotime()` 对纯数字 `fav_time`/`pubtime` 返回 `false`**：历史数据若把 `fav_time` 存为 Unix 整数文本，详情/列表/进度/收藏夹视频接口该字段会输出 `false`（而非 `null` 或时间戳）；排序已用 `strftime/CAST` 兜底不受影响，但字段值本身仍异常。
5. **删除不清理 `_mobile.mp4` 与 `mobile_download_path`**：非永久删除后 `mobile_url` 仍可播放；永久删除时随记录消失但磁盘 `_mobile.mp4` 成为孤儿文件（无清理逻辑）。
6. **`/storage/*` 静态目录免鉴权**：开启 SSO/密码登录后，`videos/*`、`images/*`、`danmaku/*.json.gz` 仍可被匿名直接访问（Caddy 不经过 Laravel 门禁）。如属安全红线需在反代层补鉴权或改为受控下发。
7. **`/api/videos/{id}/update-*` 三个接口未做 `setting_read_only` 保护、`update-danmaku` 不区分音频/空分P**：只读模式下仍会入队；音频/无分 P 时返回 `code:0` 但无任务（`refresh` 接口则有相应提示）。契约按现状记录。
8. **`/api/progress` 依赖 Redis `video_list:v2:total` 键**：该键缺失时 `total=0`、`has_more=false`，`ProgressView.vue` 的 `while (offset < total)` 会只取第一块（最多 3000 条）后停止；建议运维侧知晓该耦合。
9. **非整数 `{id}` 触发 500 而非 404/422**：`show(Request, int $id)` / `refreshDanmaku(..., int $id)` 在无 `where('id', '[0-9]+')` 约束下遇非数字路径会 TypeError（`APP_DEBUG=false` 时 `{"message":"Server Error"}`）。
10. **`video_parts[].title` 与 `part` 列**：`part` 为 NOT NULL，若上游写入空串，`title` 输出 `""`（`??` 不会回退 `'P{page}'`）。
11. **契约基准文件缺失**：任务引用的 `docs/refactor/api_contract.md` 与「重点覆盖表」在仓库中不存在；本文件按「字段要求 + 现有源码/schema 实测」补齐，若后续补入总契约请复核鉴权白名单与统一错误体约定是否与本文件 §1 一致。
12. **`settings` 不在本模块响应中**：已按「若涉及 settings」要求记录其 JSON 编解码形态与本模块间接依赖键（§1.5），接口层不返回 settings。

