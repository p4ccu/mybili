# 全量交叉审计报告（Go 重构文档基线）

> 审计日期：2026-12-25；审计身份：架构审计员；审计方式：只读源码 + `docs/refactor/` 全量交叉核对。未修改任何 PHP/JS/配置/脚本代码；仅新增/更新 `docs/refactor/` 下 Markdown。
> 审计对象：`docs/refactor/api_contract.md`、`docs/refactor/api/01_favorites_subs.md`、`02_videos_media.md`、`03_comments_danmaku.md`、`04_system_tools.md`、新生成 `docs/refactor/rules/01_bilibili_client.md`、`02_sync_and_storage.md`、`03_comments_danmaku.md`、`04_jobs_cron_ops.md`、`docs/refactor/business_rules.md`。
> 源码基线：`routes/api.php`、`routes/web.php`、`routes/console.php`、`docs/refactor/schema_database.sql`、`docs/refactor/schema_comments.sql`、`docs/refactor/comments-db-split.json`、`app/**`、`config/**`、`Dockerfile`、`entrypoint.sh`。

## 0. 审计结论摘要

| 审计项 | 结论 | 复核状态（2026-12-25 已确认） |
| --- | --- | --- |
| API 路由覆盖（46 个 method-path） | `docs/refactor/api/` 4 份子文档 + `api_contract.md` 全覆盖，无遗漏路径；WEB/Auth 12 条（含 `/up`）由 `api_contract.md §5.5` 与 `api/04_system_tools.md §6` 覆盖 | 文档口径冲突（`comments_updated_at`）已按源码修正 `api/02`；`media-usage` 坏路由决定 Go 移除 |
| 26+3 表覆盖 | 26 主库表 + 3 评论表全部覆盖；归属/拆分/旧库兜底均已落盘 | 无 |
| `settings` 全部键覆盖 | 源码实际为 **24 个 `SettingKey`**（任务描述称 23 项）：全部 24 键已覆盖；`installed_datetime` 原仅存于 API 契约，已自动补齐到 `rules/04_jobs_cron_ops.md §4.4.4` | 已确认 Go 按 24 键建模型；`GET /api/settings` 仍只返回 22 项预设 |
| 队列/动态定时/CLI 覆盖 | `app/Jobs/` 21 个类（含 1 个 Legacy 抽象基类）全部覆盖；18 个定时任务、29 个 CLI 命令全部覆盖 | 4 个源码级风险已决策（有限重试、权威评论库、跨库拆分、mail worker 启用） |
| 物理路径与旧版兼容 | 视频/移动端/音频/封面/评论图/头像/表情/弹幕/Emby 硬链路径公式逐条对照源码；**无 NFO、无软链接**已明确记录 | `SendVideoFreezeMessage` 已确认修复为 `frozen`；长期兼容项保持原样 |
| Laravel→Go 序列化/类型踩坑 | 已集中列于 §6（24 项） | 无（`Content-Type` 兼容已确认） |

> 自动补齐记录：`installed_datetime` 仅出现在 `api_contract.md`，原 `rules/` 未解释；已在 `rules/04_jobs_cron_ops.md §4.4.4` 补充（标记：**已自动补齐**）。

---

## 1. 路由覆盖度审计

### 1.1 `routes/api.php`（Laravel 自动加 `/api` 前缀）— 46 个 method-path 全量核对

| 分组 | 方法+路径 | 对应文档 | 审计结果 |
| --- | --- | --- | --- |
| 收藏夹（4） | `GET /api/fav`、`GET /api/fav/{fav}`、`POST /api/fav/reorder`、`GET /api/fav/{id}/videos` | `api/01_favorites_subs.md`、`api_contract.md §5.1` | 已覆盖；方法/路径一致 |
| 订阅（6） | `GET /api/subscription`、`POST /api/subscription`、`GET /api/subscription/{subscription}`、`PUT /api/subscription/{subscription}`、`PATCH /api/subscription/{subscription}`、`DELETE /api/subscription/{subscription}` | `api/01_favorites_subs.md`、`api_contract.md §5.1` | 已覆盖；`PUT/PATCH` 分别记录一致 |
| 视频/媒体（5） | `GET /api/videos`、`GET /api/videos/{id}`、`DELETE /api/videos/{id}`、`GET /api/videos/{id}/tags`、`GET /api/progress` | `api/02_videos_media.md`、`api_contract.md §5.2` | 已覆盖；方法/路径一致 |
| 评论/弹幕（7） | `GET /api/videos/{id}/comments`、`GET /api/comments/{rootId}/replies`、`GET /api/danmaku`、`POST /api/videos/{id}/danmaku/refresh`、`POST /api/videos/{id}/update-danmaku`、`POST /api/videos/{id}/update-comments`、`POST /api/videos/{id}/update-stats` | `api/03_comments_danmaku.md`（主）、`api/02_videos_media.md`（refresh/update 亦有详述）、`api_contract.md §5.2-5.3` | 已覆盖；02 与 03 描述重复但路径/方法一致 |
| Cookie（3） | `GET /api/cookie/exist`、`GET /api/cookie/status`、`POST /api/cookie/upload` | `api/04_system_tools.md`、`api_contract.md §5.4.1` | 已覆盖；API Key 仅该组放行已记录 |
| 设置/安全（9） | `GET /api/settings`、`POST /api/settings`、`GET /api/settings/security/status`、`POST /api/settings/password-login`、`GET /api/settings/api-key`、`POST /api/settings/api-key/rotate`、`POST /api/settings/test-telegram`、`GET /api/system/scheduled-tasks`、`POST /api/settings/test-mail` | `api/04_system_tools.md`、`api_contract.md §5.4.1` | 已覆盖；`scheduled-tasks` 归属 SettingsController 正确 |
| 系统/维护（7） | `GET /api/system/info`、`GET /api/system/logs`、`POST /api/system/logs/clear`、`GET /api/system/queue-stats`、`POST /api/system/maintenance/run-command`、`GET /api/system/maintenance/metadata`、`GET /api/system/media-usage` | `api/04_system_tools.md`、`api_contract.md §5.4.2` | 已覆盖；`media-usage` 已明确标注为坏路由（500） |
| 下载队列（5） | `GET /api/download-queue`、`GET /api/download-queue/stat`、`POST /api/download-queue/{id}/cancel`、`POST /api/download-queue/{id}/retry`、`POST /api/download-queue/{id}/priority` | `api/04_system_tools.md`、`api_contract.md §5.4.3` | 已覆盖；方法/路径一致 |

**审计结论**：`docs/refactor/api/` 文档与 `api_contract.md` 合计覆盖全部 46 个 API method-path，**未发现遗漏或方法不一致**。

### 1.2 `routes/web.php` + 健康检查（12 个路径/方法组合）

| 方法+路径 | 处理者 | 文档位置 | 审计结果 |
| --- | --- | --- | --- |
| `GET /auth/sso/redirect` | `SsoController@redirect` | `api/04_system_tools.md §6`、`api_contract.md §1.2.2/§5.5`、规则 04 §4.4.2 | 已覆盖 |
| `GET /auth/sso/callback` | `SsoController@callback` | 同上 | 已覆盖 |
| `GET /auth/sso/logout` | `SsoController@logout` | 同上 | 已覆盖 |
| `GET /auth/login` | `PasswordLoginController@show` | `api_contract.md §1.2.3/§5.5`、规则 04 §4.4.2 | 已覆盖 |
| `POST /auth/login` | `PasswordLoginController@login` | 同上 | 已覆盖 |
| `GET /auth/logout` | `PasswordLoginController@logout` | 同上 | 已覆盖 |
| `GET /auth/local` | `LocalLoginController@show` | `api_contract.md §1.2.4/§5.5`、规则 04 §4.4.2 | 已覆盖 |
| `POST /auth/local` | `LocalLoginController@login` | 同上 | 已覆盖 |
| `GET /` | Closure（`?local=true` 渲染本地登录页，否则 SPA） | `api_contract.md §5.5`、规则 04 §4.4.2 | 已覆盖 |
| `GET /{any}` | SPA catch-all（`welcome`） | `api_contract.md §5.5` | 已覆盖 |
| `POST /{any}` | 302 到 `/{any}`（GET） | `api_contract.md §5.5` | 已覆盖 |
| `GET/HEAD /up` | Laravel health（`bootstrap/app.php:12`） | `api_contract.md §1.1/§5.5` | 已覆盖 |

**审计结论**：Web/Auth 路由无遗漏；`/auth/sso/*` 无条件注册、`auth/*` 白名单放行、登录后 intended/base 前缀等均已记录。注意 `/storage/*` 由 Caddy `file_server` 直出（`deploy/Caddyfile`），不是 Laravel 路由，应在 Go 部署/静态文件策略中单独确认（已在 `api_contract.md §0-6/§7` 与规则 04 §4.4.3 标注）。

### 1.3 发现的 API 文档问题（A1/A2 已按人工决策修正）

| # | 文档 | 问题 | 审计结论/处理 |
| --- | --- | --- | --- |
| A1 | `docs/refactor/api/02_videos_media.md:1103` | 描述 `POST /api/videos/{id}/update-comments` 时称 `DownloadCommentsAction` “并更新 `videos.comments_updated_at`” | **与源码不符**：`DownloadCommentsAction.php:20-204` 没有写 `comments_updated_at`；只有 `app:download-all-comments` 轮询分支在 `DownloadAllComments.php:160-163` 写该字段；`api/03_comments_danmaku.md:783` 也已明确“不更新”。**已修正 `api/02`，以源码/`api/03` 为准** |
| A2 | `docs/refactor/api_contract.md` §0 第 7 点 | 称 `media-usage` 抛 `BadMethodCallException` | `SystemController@getMediaUsage` 调用未定义方法，PHP 实际为 `Error: Call to undefined method`（`api/04_system_tools.md` 已准确写）。**已统一修正 `api_contract.md` §0/§7 为“未定义方法 500”，并注明 Go 移除该路由** |
| A3 | `docs/refactor/api_contract.md` / `api/04_system_tools.md` | 任务口径称 `settings` 23 项；源码 `SettingKey` 枚举为 **24** 项（含 `installed_datetime`、`cookies_content`） | **已确认按源码 24 项建模**；API GET 预设只返回 22 项（不含上述 2 项），已记录于 `api/04` §0-2；`installed_datetime` 在规则 04 §4.4.4 已补 |
| A4 | `docs/refactor/api/04_system_tools.md:846` | 提到设置页退出按钮走 `/auth/logout`（密码登录），SSO 纯模式需手动 `/auth/sso/logout` | 与源码一致；待产品确认是否需要在 Go/前端（前端零修改约束下无法改）保持此行为，已列入待确认 |

---

## 2. 26+3 表覆盖度审计

### 2.1 主库 26 张业务表（归属 `database.sqlite`）

| # | 表 | 主要写/读文档 | 审计结果 |
| --- | --- | --- | --- |
| 1 | `migrations` | `api_contract.md §2.2`、`api/04`（DB 维护/启动） | 已覆盖（Laravel 迁移记录，Go 不自动改） |
| 2 | `users` | `api_contract.md §2.2` | 已覆盖（当前门禁不依赖） |
| 3 | `password_reset_tokens` | `api_contract.md §2.2` | 已覆盖（Laravel 默认空表） |
| 4 | `sessions` | `api_contract.md §2.2`、规则 04（SSO state/intended） | 已覆盖（web session；api 组无 session） |
| 5 | `cache` | `api_contract.md §2.2`、规则 04（缓存键/锁） | 已覆盖 |
| 6 | `cache_locks` | `api_contract.md §2.2` | 已覆盖 |
| 7 | `jobs` | `api_contract.md §2.2`、规则 04 §1 | 已覆盖（实际队列 Redis，表为后备） |
| 8 | `job_batches` | `api_contract.md §2.2` | 已覆盖 |
| 9 | `failed_jobs` | `api_contract.md §2.2`、规则 04 | 已覆盖 |
| 10 | `favorite_lists` | 规则 02 §1.1、`api/01` | 已覆盖（`intro/fid/mid` schema 不存在已标注） |
| 11 | `video_parts` | 规则 02 §2.2、`api/02`、规则 03 §3.2 | 已覆盖（`mobile_download_path`/`video_download_path`/`danmaku_downloaded_at`） |
| 12 | `favorite_list_videos` | 规则 02 §1.1、`api/01` | 已覆盖（复合 PK，无自增） |
| 13 | `settings` | 规则 01/02/03/04、`api_contract.md §3`、`api/04` | 已覆盖（24 键；JSON 值规则） |
| 14 | `danmaku`（遗留） | 规则 03 §3.1、`api/03` | 已覆盖（仅 legacy 兜底，新写入文件） |
| 15 | `subscriptions` | 规则 02 §1.2、`api/01` | 已覆盖（`total` varchar、无 `season_id`） |
| 16 | `subscription_videos` | 规则 02 §1.2、`api/01` | 已覆盖（复合 PK） |
| 17 | `videos` | 规则 02 §1/§2、`api/02`、规则 03/04 | 已覆盖（SoftDeletes、casts、appends） |
| 18 | `upper` | 规则 02 §1.2.4、`api/01`、`api/02` | 已覆盖（`mid` 唯一；`videos.upper_id`→`upper.mid`） |
| 19 | `covers` | 规则 02 §2.3、`api/01`/`api/02` | 已覆盖（filename 唯一、path 相对 public） |
| 20 | `coverables` | 规则 02 §2.3、`api/01` | 已覆盖（多态唯一、type=`get_class`） |
| 21 | `comments`（主库旧表） | 规则 03 §1.3、`api/03` | 已覆盖（拆分激活后只读遗留、不再写） |
| 22 | `emotes`（主库旧表） | 规则 03 §1.3、`api/03` | 已覆盖（同上） |
| 23 | `audio_parts` | 规则 02 §2.2、`api/02` | 已覆盖（`video_id` 唯一、`au{sid}.mp3`） |
| 24 | `download_queue` | 规则 04 §1.3、`api/04` | 已覆盖（状态机/unique_key/重试/队列 API） |
| 25 | `danmaku_files` | 规则 03 §3.2、`api/03` | 已覆盖（cid PK、path/count/updated_at） |
| 26 | `comment_users`（主库旧表） | 规则 03 §1.3、`api/03` | 已覆盖（同上） |

### 2.2 评论库 3 张表（归属 `comments.sqlite`）

| # | 表 | 归属/路由 | 审计结果 |
| --- | --- | --- | --- |
| 27 | `comments` | `comments.sqlite`（标记存在）；旧表在主库 | 已覆盖（DDL 无 FK；`rpid` 唯一；多索引） |
| 28 | `comment_users` | 同上 | 已覆盖（`mid` PK，无 `created_at`） |
| 29 | `emotes` | 同上 | 已覆盖（`url_hash` 唯一；`filename` basename；`text` 索引） |

**审计结论**：26+3 表全部覆盖，归属无误；`covers`/`coverables`、`upper`、`danmaku_files`、`download_queue`、`audio_parts`、`video_parts.mobile_download_path`、`comments`/`comment_users`/`emotes` 均已落盘。未发现表结构或归属错误。

---

## 3. `settings` 全部配置键覆盖度审计

> 源码核验：`app/Enums/SettingKey.php:7-41` 枚举 **24** 个 case（并非 23）；`settings` 表 `name` 唯一、`value` 为 JSON 文本（`Setting::$casts['value']='json'`）。`GET /api/settings` 预设只返回 22 个键（不含 `cookies_content`、`installed_datetime`）；`setting_read_only` 是 `config/services.php` 环境开关而非表项。以下逐键核对 JSON 编解码/业务规则是否落盘：

| # | 键 | JSON 类型（解码后）/默认 | 规则/API/实现文档覆盖 | 审计结果 |
| --- | --- | --- | --- | --- |
| 1 | `favorite_sync_enabled` | JSON string `"on"` | 规则 02 §1.1（定时闸门）、规则 04 §2.3/§3、`api_contract.md §3` | 已覆盖 |
| 2 | `video_download_enabled` | JSON string `"on"` | 规则 02 §1.4.3（入队条件）、`api_contract.md §3` | 已覆盖 |
| 3 | `danmaku_download_enabled` | JSON string `"on"` | 规则 03 §3.2（事件监听器闸门）、规则 04 §3、`api_contract.md §3` | 已覆盖 |
| 4 | `multi_partition_download_enabled` | JSON string `"on"` | 规则 02 §1.4.1（`isMultiPEnabled`）、`api_contract.md §3` | 已覆盖 |
| 5 | `human_readable_name_enabled` | JSON string `"on"` | 规则 02 §1.4.1/§2.6（定时闸门）、规则 04 §2.3 | 已覆盖 |
| 6 | `download_comments_enabled` | JSON string `"on"` | 规则 03 §2.1（Job/命令 `?? 'on'` 严格）、规则 04 §3、`api_contract.md §3` | 已覆盖 |
| 7 | `transcode_video_enabled` | JSON string `"off"` | 规则 02 §3.1（Job/命令闸门）、规则 04 §3、`api_contract.md §3` | 已覆盖 |
| 8 | `usage_analytics_enabled` | JSON string `"off"` | 规则 04 §3（`stats:send` 严格 `==='on'`）、`api_contract.md §3` | 已覆盖 |
| 9 | `fav_exclude` | JSON object `{enabled:false,selected:[]}` | 规则 02 §1.4.1/§1.4.2、规则 03 §3.2、`api_contract.md §3` | 已覆盖（收藏夹正 ID/订阅负 ID 已记录） |
| 10 | `name_exclude` | JSON object `{contains:"",regex:"",type:"off"}` | 规则 02 §1.4.1/§1.4.2（含未调用链说明）、`api_contract.md §3` | 已覆盖 |
| 11 | `size_exclude` | JSON object `{custom_size:0,type:"off"}` | 规则 02 §1.4.1/§1.4.2（GB 乘数、无调用点）、`api_contract.md §3` | 已覆盖 |
| 12 | `duration_video_exclude` | JSON object `{custom_duration:0,type:"off"}` | 规则 02 §1.4.1/§1.4.2（`120min` 无分支）、`api_contract.md §3` | 已覆盖 |
| 13 | `duration_video_part_exclude` | JSON object `{custom_duration:0,type:"off"}` | 规则 02 §1.4.1/§1.4.2（`120min` 无分支）、`api_contract.md §3` | 已覆盖 |
| 14 | `fav_time_exclude` | JSON object `{custom_date:"",type:"off"}` | 规则 02 §1.4.1/§1.4.2（cutoff 精确公式）、`api_contract.md §3` | 已覆盖 |
| 15 | `installed_datetime` | JSON string / null（不在 GET 预设） | `api_contract.md §3`（原）；规则 04 §4.4.4（**已自动补齐**：旧 Redis 升级命令写入、升级中间件判断） | 已覆盖（规则已补） |
| 16 | `cookies_content` | JSON string（Netscape 文本全文） | 规则 01 §1.1（二次 JSON 解码/7 列解析）、规则 03 §2.1、`api_contract.md §3` | 已覆盖 |
| 17 | `scheduled_tasks` | JSON object（task→{enabled,frequency,time}）/ `[]` | 规则 04 §2.1-2.4（完整 Schema/频率/18 任务）、`api_contract.md §3` | 已覆盖 |
| 18 | `comment_download_config` | JSON object `{auto_update:true,percent:3,incremental:20,limit:0,max_videos:0,interval:0,sleep:0}` | 规则 03 §2.1/§2.2、规则 04 §2.3、`api_contract.md §3` | 已覆盖（含 DB 未保存差异） |
| 19 | `transcode_config` | JSON object `{hwaccel:"auto",quality:26,preset:"veryfast"}` | 规则 02 §3.1/§3.2（FFmpeg 三模板）、`api_contract.md §3` | 已覆盖 |
| 20 | `mail_config` | JSON object `{host:"",port:465,username:"",password:"",encryption:"ssl",from_address:"",from_name:"mybili",to:""}` | 规则 04 §4.3.2、`api_contract.md §3`、`api/04 §2.8` | 已覆盖 |
| 21 | `telegram_bot_api_url` | JSON string `""` | 规则 04 §4.3.1、`api_contract.md §3` | 已覆盖（含默认 `https://api.telegram.org`） |
| 22 | `telegram_bot_enabled` | JSON string `"off"` | 规则 04 §4.3.1、`api_contract.md §3` | 已覆盖 |
| 23 | `telegram_bot_token` | JSON string `""` | 规则 04 §4.3.1、`api_contract.md §3` | 已覆盖 |
| 24 | `telegram_chat_id` | JSON string `""` | 规则 04 §4.3.1、`api_contract.md §3` | 已覆盖 |

**审计结论**：24/24 键均有落盘；`installed_datetime` 已在规则 04 自动补齐（源文件 `SettingKey.php` 为 24 项，任务描述“23 项”按 24 项修正理解）。所有 JSON 编解码规则（含布尔/字符串/数组/空值默认）已覆盖；`GET /api/settings` 仅暴露 22 项、`cookies_content` 仅上传接口写、`installed_datetime` 仅升级命令写均已记录。

---

## 4. 队列、动态定时与 CLI 命令覆盖度审计

### 4.1 `app/Jobs/`（21 个类，含 Legacy 抽象）

已在 `rules/04_jobs_cron_ops.md §1.1` 逐项列出并核对（队列/tries/timeout/backoff/触发/`download_queue` 交互）：
`BilibiliSuspendResumeJob`、`DownloadAudioJob`、`DownloadCommentsJob`、`DownloadCoverImageJob`、`DownloadDanmakuJob`、`DownloadVideoJob`、`DownloadVideoTagsJob`、`FixInvalidFavVideosJob`、`OptimizeImagesJob`、`PullVideoInfoJob`、`RebuildVideosCacheJob`、`ScanCheckVideoLocalFileJob`、`SendCookieExpiredMessageJob`、`SendMailNotificationJob`、`SendVideoFreezeMessageJob`、`TranscodeVideoJob`、`TriggerProcessDownloadQueueJob`、`UpdateFavListJob`、`UpdateFavVideosJob`、`UpdateSubscriptionJob`、`Legacy/BaseScheduledRateLimitedJob`（抽象，无具体子类）。

- 队列配置/并发/超时：`rules/04 §1.2` 已照录 `config/horizon.php` defaults + production/local 覆盖；`supervisor-default(fast,default)`、`supervisor-slow(slow)`、`supervisor-bilibili-rate-limit`、`supervisor-transcode(transcode)`、`supervisor-comments(comments,comments-batch)` 均已覆盖。
- `download_queue` 表、`unique_key`、状态机、stuck 600s、MAX_RETRIES=3、7 天清理、`ProcessDownloadQueue` 流程：`rules/04 §1.3` 已覆盖；API 下载队列 5 个路由由 `api/04 §5` 覆盖。
- Go 映射：`rules/04 §1.4` 给出 `go_jobs` DDL、Worker Pool 并发/抢锁/超时回收、21 个 Job 的 job_type/payload 映射、Redis 锁/缓存替换清单。

**审计结论**：Job 覆盖无遗漏。发现源码级问题（已全部决策，详见 §7.2）：
1. `app/Jobs/FixInvalidFavVideosJob.php:13` 为 `class FixInvalidFavVideosJob extends ShouldQueue`，而 `ShouldQueue` 是接口（`use Illuminate\Contracts\Queue\ShouldQueue`）；正常应为 `implements ShouldQueue`。**已确认：Go 按正常异步 Job 实现**（原 PHP 是否 fatal 未做运行时验证，不阻塞 Go）。
2. `app/Listeners/SendVideoFreezeMessage.php:24-28` 检查 `oldVideo['freeze']`/`newVideo['freeze']`，但 `videos` 字段/模型属性为 `frozen`，该监听器很可能永不触发“Video Frozen”通知（`rules/04 §4.3.1` 已标注）。**已确认：Go 修正为 `frozen`（`old=false && new=true`）。**
3. `app/Services/MailService.php:77-86` 的 `queue()` 在当前仓库没有生产调用者（仅 `MailPushTest`），`SendMailNotificationJob` 使用 `mail` 队列且 `config/horizon.php` 无 `mail` supervisor。**已确认：Go 启用 `mail` Worker（并发 1）并接入通知事件。**
4. `app/Services/SubscriptionService.php:359-373` 的 UP 主重试循环每个 `while(1)` 迭代都 `$retry=0`，`$retry > 3` 永不成立；持续失败可能无限循环（`rules/02 §1.2.3` 已记录）。**已确认：Go 改为有限重试（默认 3 次）+ 退避。**
5. 仓库没有 `/etc/supervisord.conf` 原文件（`Dockerfile` 仅下载 supervisord 二进制，`entrypoint.sh` exec `/usr/local/bin/supervisord -c /etc/supervisord.conf`）。**已确认：Go 不使用 supervisord，改由单二进制内部 scheduler + Worker Pool 运行，不再作为阻塞项。**
6. `app/Console/Commands/CommentsBackfillUsers.php:50-77`、`CommentsReclaimSpace.php:45-52` 的主体 SQL 使用默认连接（`DB::select`/`DB::affectingStatement`），拆分激活时可能操作主库旧表而非 `comments.sqlite`（`rules/03 §2.5` 已标注）。**已确认：Go 按权威评论库 `comments.sqlite` 修正，并对 DB busy 做有限重试+退避。**
7. `app/Console/Commands/CleanupOrphanData.php:46,84` 在拆分激活时 `Comment` 连接执行含 `DB::table('videos')` 子查询会报“无 videos 表”（`rules/03 §1.3` 已标注）。**已确认：Go 拆成“主库取 `videos.id` 集合 + 评论库过滤/删除”。**
8. `app/Console/Commands/DownloadAllComments.php:145-148` 轮询模式在 `--incremental` 未传时 `$jobLimit = localCount + 0` 传非 null 的 0 增量（Action 用 customLimit 而非自适应），与命令注释语义不一致（`rules/03 §2.2`、`rules/04 §2.4` 已标注）。**已确认：Go 统一默认值；`incremental=20` 为默认，显式 0/空时传 null 走自适应。**
9. `app:split-comments-db --execute`/`ArchiveLegacyComments` 依赖主库旧表与独立库行数校验；若生产主库旧表已 `--drop` 且需要回滚，行为见 `rules/03 §1.3`（防呆），Go 需保留提示/防呆，不要静默回退。

### 4.2 动态定时任务（18 个）

`ScheduleConfigService::TASKS` 18 项全部在 `rules/04_jobs_cron_ops.md §2.3` 覆盖：
`update_fav`、`update_fav_videos`、`update_fav_videos_all`、`fix_invalid_fav_videos`、`comments_download`、`video_stats`、`update_subscription`、`download_queue`、`human_readable_names`、`cover_scan`、`no_parts_valid`、`freeze_fix`、`system_stats`、`rotate_system_logs`、`database_analyze`、`database_vacuum`、`horizon_snapshot`、`stats_send`。

- 频率枚举 7 项 → cron 映射、`timeToCron`、非法值回落、`enabled` 默认 true、`$taskGate` 双重闸门、`withoutOverlapping` 清单、热重载约 1 分钟：均已落盘（`rules/04 §2.1-2.4`）。
- 特别行为已记录：`update_fav_videos` 首次（视频数 0）全量、04 点让位全量；`cover_scan` 仅 `--target=favorite`；`video_stats` 固定 `--auto-update --percent=3 --sleep=5`；`comments_download` 读 `comment_download_config` 且无 `withoutOverlapping()`；`rotate_system_logs` 50MB/5000 行；`daily`/`weekly` 时间拼接。

**审计结论**：18/18 任务覆盖无遗漏；`routes/console.php` 全部闭包与 `Schedule::call` 已核对（文件 264 行，无其他任务）；`ScheduleConfigService::TASKS` 与 `routes/console.php` 任务键一一对应。

### 4.3 CLI 命令（29 个）

`app/Console/Commands/`（含 Legacy）共 29 个命令全部在 `rules/04_jobs_cron_ops.md §3` 列名/签名/行为/跳过规则：
`app:api-key`、`app:archive-legacy-comments`、`app:calculate-system-stats`、`app:cleanup-orphan-data`、`app:comments-backfill-users`、`app:comments-reclaim-space`、`app:danmaku-download`、`app:danmaku-migrate-to-files`、`app:database-maintenance`、`app:download-all-comments`、`app:download-diagnose`、`app:download-tags`、`app:fix-freeze-status`、`scheduled-rate-limit:status`（Legacy）、`app:upgrade-redis-to-sqlite`（Legacy/UpgradeRedisToSqlite）、`app:make-human-readable-names`、`app:optimize-images`、`app:password-login`、`app:process-download-queue`、`app:scan-cover-image`、`app:scan-video-file`、`stats:send`、`app:split-comments-db`、`app:sso-local-password`、`app:sync-media`、`app:sync-mobile-videos`、`app:transcode-all`、`app:update-no-parts-valid-video`、`app:update-video-stats`。

- 防风控/跳过规则已覆盖：评论 `invalid=0`+`comments_updated_at`/`--incremental`/`--auto-update`/20h 错峰；弹幕 `invalid`+下载时间戳；标签 `invalid`+`tags IS NULL`+`--max-videos`；播放量 `invalid`+`updated_at asc`+`delay`；转码开关+已下载+`mobile_download_path`；同步 `favorite_sync_enabled` 等。
- 需注意：`app:update-video-stats` 在 `routes/console.php` 固定传参数（未从 settings 读取）；`app:download-all-comments` 与 `comment_download_config` 的 DB 未保存差异（03 §2.1）；`app:transcode-all` 默认 `--hwaccel=cpu` 忽略 `transcode_config`（02 §3.1/04 §3）；`app:make-human-readable-names`/`app:scan-cover-image`/`app:scan-video-file` 不检查设置开关（语义已记录）。

---

## 5. 物理路径与旧版兼容分支核对

| 路径类别 | 源码公式/规则（核对结果） | 文档位置 | 结论 |
| --- | --- | --- | --- |
| 视频新版路径 | `DownloadVideoService::getDownloadPath($id,$part)`：`part===1` → `videos/{video_id}.mp4`，否则 `videos/{video_id}.part{part}.mp4`；`buildVideoPartFilePath($part)` 传入 `$part->cid`；`getOldDownloadPath($id,$part)` 传 page/索引 | 规则 02 §2.2 | 一字不差（注意 `cid=1` 退化） |
| 视频旧版兼容查找 | `getVideoPartValidFilePath`：先 `{id}.mp4` 或 `{id}.part{page}.mp4`（要求同目录 `.hash`），再 `{id}.part{cid}.mp4`（要求 `.hash`）；`hasVideoFile` 依赖该结果 | 规则 02 §2.2 | 一致 |
| 哈希/下载登记 | `saveDownloadHash` 写 `{savePath}.hash`（sha256 文本）；`updateVideoPartDownloaded` 写 `video_download_path=get_relative_path($savePath)`、`video_downloaded_at=filectime`、更新 `videos.video_downloaded_num`；下载后 `Cache::increment('stat_videos_size',filesize)` | 规则 02 §2.2/§4 | 一致 |
| 移动端副本 | `preg_replace('/\.(\w+)$/','_mobile.mp4',$sourcePath)`；`TranscodeVideoJob`/`SyncMobileVideos` 均同公式；`mobile_download_path` 存相对 `storage/app/public`；`VideoPart::mobile_url` 文件存在才返回 URL | 规则 02 §2.2/§3.2、规则 04 §3 | 一致 |
| 音频 | `DownloadAudioPartFileAction::buildAudioFilePath` → `storage/app/public/videos/au{sid}.mp3`；`audio_download_path=get_relative_path`；`sid=(int)video.id`；`audio_downloaded_num=1` | 规则 02 §2.2 | 一致 |
| 封面 | `DownloadImageService::getImageLocalPath` → `storage/app/public/images/{convertToFilename(url)}`；`convertToFilename` 精确正则 `/[^a-zA-Z90-9](?!(jpg|png|gif|svg|webp))/`；`CoverService` 查 `filename in [original, base.webp]`（无 avif）→ 下载 → `optimizeImage`（WebP 80；jpeg/png 非 APNG）→ `covers.path=get_relative_path(finalPath)`、`covers.filename=basename`、`coverables` `(coverable_id,coverable_type=get_class($model))` | 规则 02 §2.3 | 一致；`images/` 根 + 相对 path |
| 评论配图 | `CommentImageService::downloadAndSave($url,'comments')` → `storage/app/public/comments/{md5(url)}.{ext}`；`optimizeImage` 同目录 `{md5}.webp`；`comments.pictures` 项 `{webp:'/storage/comments/...',raw:'/storage/comments/...'}`；失败项丢弃 | 规则 02 §2.4 | 一致 |
| 头像 | `processAvatar` → `avatars/{md5}.{ext}` + `.webp`；返回字符串 `/storage/avatars/{webp}`；失败保留原 URL；新版 `comment_users.avatar`，`comments.avatar` 行内空（mid>0） | 规则 02 §2.4、规则 03 §2.4 | 一致 |
| 表情包 | `processEmotes` → `emotes/{md5}.{ext}` + `.webp`；`Emote::firstOrCreate(url_hash=md5(url), filename=$paths['webp'], text)`；`filename` basename；`comments.emotes` 全本地化压缩 key 列表；`EmoteResolver` 非 `.webp`（动图）双路径同指向原文件；缓存分支 `processEmotes` 对 `.gif` 仍按 `base.webp` 有旧缺陷（读取侧已修正） | 规则 02 §2.4、规则 03 §2.4/§2.5 | 一致；缺陷已标注 |
| 弹幕 | `DANMAKU_PATH` 默认 `storage/app/public/danmaku`；`{cid}.json.gz`；`danmaku_files.path` 相对 `danmaku/{cid}.json.gz`（外部路径可绝对）；gzip level 6、JSON 5 字段、去重键/原子写/自迁移均核对 | 规则 03 §3.1-3.2、规则 02 §2.5 | 一致 |
| Emby | `HUMAN_READABLE_DIR` 默认 `storage/app/public/medias`；标题/收藏夹名 `sanitizeFileName`；单 P `movies` `{title}.mp4`/`{title}.jpg`/`{title} - Mobile.mp4`；多 P `tvs` `{part} S00E{page2}.mp4/.jpg` + 总 `{title}.jpg`；硬链接 `link()`/`ln`，**无符号链接**，**无 NFO**；每次清空一级子目录重建 | 规则 02 §2.6、business §红线 8 | 一致；已明确 NFO/软链不存在 |
| 删除清理 | `VideoService::deleteVideos` 先删视频/哈希（含 page/cid 两套；不删 `_mobile.mp4`）、音频；`permanent=true` `purgeVideoData`（弹幕文件/索引/遗留行、评论、分P/音频、pivot、coverables；不删 covers 本体）+ `forceDelete`；`permanent=false` 只置下载计数/时间 0，不写 deleted_at | 规则 02 §1.3.2、`api/02` | 一致；`permanent=false` 语义已标注 |
| 临时 Cookie | `storage/app/cookie.txt`（`ignore_cookies=false` 时写入 `settings.cookies_content`），下载命令传 `--cookies`；非 public | 规则 01 §2.6、规则 02 §2.2 | 一致 |
| 旧版兼容分支 | `getVideoPartValidFilePath` page→cid 双查；`getOldDownloadPath`；`Cover` 不查 avif；`EmoteResolver` 非 webp 动图；`DanmakuFileStore::legacyRows()` + `merged()`；`Cover` 旧原图保留、不删；`OptimizeImagesJob` 封面转 `images/{basename}` | 规则 02/03 多处 | 全部覆盖 |

**审计结论**：物理路径公式与源码一致，**未发现 NFO/软链接实现**（文档已明确说明任务假设与源码差异）；旧版兼容查找/覆盖逻辑、移动端、磁盘弹幕、评论图/头像/表情均无断链风险点遗漏。**已确认决策**：`HumanReadableNameService::createCoverLink` 对 `cover_info=null` 的 PHP 报错行为在 Go 中改为安全跳过（不报错、不中断 Emby 生成）；`CommentImageService::processEmotes` 缓存分支动图 webp 路径缺陷按用户确认“保持原样”复刻（读取侧 `EmoteResolver` 已修正，新写入一般不会触发；作为已知兼容风险记录）。

---

## 6. Laravel 转 Go 序列化与类型踩坑清单

| # | 主题 | 现状（Laravel/PHP） | Go 必须处理 |
| --- | --- | --- | --- |
| 1 | `settings.value` | `Setting::$casts=['value'=>'json']`：DB 是 JSON 文本；字符串值存 `"on"`、`cookies_content` 存 JSON 字符串、数组存 JSON 对象；Go 写裸值会让 Laravel 读为 null | 统一 `json.Marshal/Unmarshal`；标量带引号；读取缺失键按调用方默认（`?? 'on'`/`?? 'off'`/空对象） |
| 2 | `$casts` JSON 列 | `videos.tags` array；`comments.pictures`、`comments.emotes` array；`Comment.is_top` bool；`Video.invalid/frozen` SQLite tinyint 数值 0/1；`FavoriteList.ctime/mtime` timestamp；`Subscription.last_check_at` `datetime:Y-m-d H:i` | Go 扫描时按列实际类型处理（SQLite 动态类型/字符串/整数）；JSON 字段 `json.Unmarshal`；`invalid/frozen` 输出为 0/1 而非 bool（嵌入视频对象） |
| 3 | `appends` 计算属性 | `Video/FavoriteList/Subscription/Upper` append `cover_info`；`Cover` append `image_url`；`VideoPart` append `video_download_url`/`mobile_url`；`AudioPart` append `audio_download_url` | Go 需逐端点生成这些派生字段；`cover_info` 可为 null；`mobile_url` 只有文件存在才非 null；`image_url=Storage::url(path)` |
| 4 | `LocalImagePrioritizerTrait` | `toArray()` 用本地 `coverImage` 覆盖 `cover/face/avatar/pic` 为 `Storage::url(path)`，`unset($array['coverImage'])`（实际关系序列化键为 `cover_image`，unset 失效，HTTP 可能同时出现 `cover_info` 与 `cover_image`） | 保留 `cover_info`/`cover_image` 双键历史行为（或经前端确认后统一）；本地封面 URL 使用 base_path 前缀规则 |
| 5 | 时间混合 | `Video.pubtime/fav_time` 通过 `UnixTimestamp`：DB `Y-m-d H:i:s`，API Unix 秒；`Comment.ctime` 存 `Y-m-d H:i:s`，datetime cast 输出 UTC ISO `...Z`；`last_check_at` 输出 `YYYY-MM-DD HH:MM`；`comments_updated_at` 无 cast 原样本地字符串；Eloquent 默认日期（`created_at`/`deleted_at`/`covers.created_at`）输出 UTC ISO；`danmaku.progress` 毫秒、converted `time` 秒 3 位小数 | 不能统一 UTC 或统一 RFC3339；按字段逐一复刻字符串/数字类型与精度；`Asia/Shanghai` 默认时区 |
| 6 | `subscriptions.total` | `subscriptions.total` 是 varchar，无 cast → JSON 字符串（如 `"12"`）；`videos.page` int；`video_downloaded_num/audio_downloaded_num` int | Go 字段用 string/自定义 Marshal，避免变成整数；保持 `total` 字符串 |
| 7 | 分页对象 | 评论接口返回 Laravel `LengthAwarePaginator` 14 顶层键：`current_page,data,first_page_url,from,last_page,last_page_url,links,next_page_url,path,per_page,prev_page_url,to,total`；`links[]` 含 `url/label/active`（英文 Previous/Next） | 完整构造分页外壳；绝对 URL 的 `next_page_url` 可保留 host（前端 `apiUrl` 会剥 origin 再补 base）；不能只返回 `{data,total}` |
| 8 | `Collection`/关系字段 | `favorite`/`subscriptions`/`parts`/`replies`/`comment_user`/`upper`/`audioPart` 关系；多对多带 `pivot`（字段随关联 select 变化）；`Comment.replies` 手动 setRelation 最多 5 条 | 关系字段名使用 snake_case（`audio_part`、`comment_user`、`cover_image`）；未查询时不要凭空输出；空关系 `[]` 或 `null` 按原模型语义 |
| 9 | `Comment.toArray` | `uname/avatar` 行内空回退 `commentUser`（懒加载/预加载）；`/storage/` 开头转 `asset()` 绝对 URL；`pictures` 双路径对象转绝对；`emotes` list→`EmoteResolver::expand()`，对象直接保留并转绝对；`ctime` ISO；`is_top` bool | 先查 `comment_users`（拆分时 comments 库）展开；`asset()` 需包含 base_path；`emotes` 未解析 key 被跳过；`replies`/`comment_user` 预加载行为影响 N+1 但不影响结果 |
| 10 | `settings` 真值合并 | `Setting::get()` 返回 null/值；GET 预设用 PHP 真值：`''`,`[]`,`0`,`false` 会保留预设默认；`'off'` 非空为真 | Go 合并 GET 预设时按 PHP 真值规则（或与前端确认真值差异，特别是空数组 `scheduled_tasks` 显示预设 `[]` 无区别） |
| 11 | 空数组 vs null | Eloquent 空 collection 序列化为 `[]`；missing append 可能 `null`；`GET /api/fav` 无结果 `[]`；`cover_info` null；`video_parts` 空 `[]`；`replies`/`tags`/`pictures`/`emotes` 空 `[]`；`video.parts` 缺失可能未加载 | Go 初始化空 slice 为 `make([]T,0)`，但需保留真 null 字段（`cover_info`、`video_parts[].url/mobile_url`、`audioPart`、`upper` 等） |
| 12 | `json_encode` flags | 多处输出 `JSON_UNESCAPED_UNICODE`（中文不转义）；`Comment` Eloquent JSON 默认转义；`danmaku` 文件 `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE` | Go `json.Marshal` 默认不转义 HTML 但会转义 `<>&`；如需与 PHP 字面一致，可考虑 `SetEscapeHTML(false)`（注意 `<`/`&` 输出差异）并保持 UTF-8 |

| 13 | `style` 空对象 | `DanmakuConverterService` 输出 `style: new \stdClass()` → `{}`，不是 `[]`；`border:false`；`mode` int；`color` `#` 大写 6 位 | Go 用 `map[string]any{}`/`struct{}{}` 输出 `{}`，不能输出 `null`；`color` 补齐 6 位大写 |
| 14 | `cover_info` vs `cover_image` | append `cover_info` 输出单对象/null；morphToMany 关系 `cover_image` 输出数组（含 `pivot` 的 `coverable_type/coverable_id/cover_id/created_at/updated_at`）；`toArray` unset 失败 => 双键 | 按端点决定是否输出 `cover_image`；不要随意改动前端未读键，先按现有双键兼容；`pivot` 时间戳格式注意 |
| 15 | `VideoPart` 派生 URL | `video_download_url = path ? Storage::url(path) : null`；`mobile_url` 仅 path 且 `Storage::disk('public')->exists()` 时 URL；`getAllPartsVideoForUser` 返回 `id=cid,part=page,url,mobile_url,title,downloaded`；音频 part 返回 `id=sid,part=1,url,title,downloaded`（无 `mobile_url`） | Go 保持字段缺失/值为 null 区别；`id` 是 cid/sid，不是 `video_parts.id`；音频 part 不要补 `mobile_url` |
| 16 | 文件 URL / base path | PHP `Storage::url(path)` 在 `ApplyBasePathMiddleware` 下把 public/local 盘 URL 设为 `"{base}/storage"`；`asset()` 对 `/storage/` 返回绝对 URL | Go URL 生成统一 `{base}/storage/{relative}`（或绝对 `scheme://host...`，按现有端点/环境）；图片/视频/弹幕/封面 URL 一致 |
| 17 | 状态字段非布尔 | `videos.invalid`/`frozen` 在 SQLite 存储 0/1；`Comment.is_top` cast boolean；`DownloadQueue.status` 字符串；`subscriptions.status` int 1/0 | 不要用 Go bool 扫描/输出到 `videos.invalid/frozen`；`is_top` 输出 JSON bool |
| 18 | `settings` 数值/字符串 | `comment_download_config.incremental` 等来自 JSON number；`GET /api/settings` 可能返回字符串/数字混合；`telegram_bot_enabled` 是 `"on"` 非 bool | Go 用 `map[string]any` 或明确字段类型保持原 JSON 值；开关按字符串精确比较 `"on"`/`"off"` |
| 19 | `favorite_lists` | `ctime/mtime` cast timestamp 输出 Unix 秒；`created_at/updated_at` 默认 UTC ISO；`FavoriteService` 的 `description=''`、`fid/mid=null` 为兼容字段 | 按模型输出；缺失旧列不要输出或按逻辑回落；`GET /api/fav` 统一列表排序（`sort_order asc, abs(id) desc`） |
| 20 | `Subscription` | `last_check_at` 字符串 `Y-m-d H:i`；`videos` 内嵌对象仅 select 字段；`SubscriptionController@index` 额外 `dominant_color`（只在 type=up 且本地封面 path 时）；`season_id=null` 兼容字段 | 逐端点保持；`last_check_at` 不要输出 ISO；`dominant_color` 只需按原逻辑 |
| 21 | 错误响应 | 4 种风格：裸对象/`{code,message}`/`{success}`/`{message}`；错误常 HTTP 200；`abort(403)`/`404` 等状态码多样；Laravel 422 校验错误 `{message,errors:{field:[...]}}` | 按 `api_contract.md §1.4` 逐端点保留精确状态与形状；不要统一包 `{code,data,message}` |
| 22 | 排序 NULL/数值混合 | `videos.fav_time` 历史格式混合；`VideoService` 用 `COALESCE(strftime('%s',fav_time), CAST(fav_time AS INTEGER), strftime('%s',created_at))` 归一排序；`getFavVideosLightweight` 按该表达式；`SubscriptionController@show` 按 `pubtime desc,created_at desc` | Go 查询要复刻 SQL 排序表达式（SQLite `strftime`）与 NULL 顺序；不能简单按字符串排序 |
| 23 | `cover_info` 关联未加载 | `Video/FavoriteList/Subscription/Upper` 的 `getCoverInfoAttribute` 在未预加载时会懒加载；CLI 下无全局 `withLocalCover` scope（HTTP 自动 eager） | 结果一致但 N+1 风险；Go 用 JOIN/批量预取；不要依赖 HTTP 全局 scope 副作用 |
| 24 | 字段名/大小写 | `pivot`/`cover_info`/`cover_image`/`comment_user`/`audioPart`（PHP 序列化关系名是 `audio_part`，模型名为 `audioPart`）需以实际 JSON 输出为准；`api_contract.md §6.3` 列前端最小读取集 | 逐端点核对已有 `api/` 文档 JSON 示例；新增字段避免破坏；不要靠 Go 默认字段名（需显式 tag） |

**审计结论**：以上 24 项覆盖任务要求的 `settings.value` 二次解析、`$casts` JSON、`$appends`、可空时间、整型/布尔混用、空切片 `[]` vs `null`、路径/URL 及分页/错误信封；Go 实现前应以 `api_contract.md` + `api/` 子文档逐端点建立“字段类型/可空/空值”契约测试。

---

## 7. 阶段 5 完成清单与人工复核条目

### 7.1 已生成/更新的文档（全部位于 `docs/refactor/`）

| 文件 | 状态 | 说明 |
| --- | --- | --- |
| `docs/refactor/rules/01_bilibili_client.md` | 新增 | 鉴权/Cookie/请求头、WBI 精确算法、19 类上游 API、412/429/重试、弹幕 protobuf、yt-dlp 媒体流、Go 令牌桶+熔断映射 |
| `docs/refactor/rules/02_sync_and_storage.md` | 新增 | 收藏夹/订阅状态机与锁、失效/冻结/软硬删、6 类过滤 Schema/顺序、全部物理路径与示例、Emby 硬链（无 NFO/软链）、FFmpeg/QSV/WebP |
| `docs/refactor/rules/03_comments_danmaku.md` | 新增 | `comments-db-split.json` 路由、评论/表情归档、`comment_download_config`、`danmaku_files` + `.json.gz`、转换/ETag/旧库兜底 |
| `docs/refactor/rules/04_jobs_cron_ops.md` | 新增（含 `installed_datetime` 自动补齐 §4.4.4） | 21 个 Job、Horizon 队列、`download_queue`、`go_jobs` 映射、18 个动态定时任务、29 个 CLI、统计/日志/维护/Telegram/Mail/OIDC/密码/本地/API Key |
| `docs/refactor/business_rules.md` | 新增 | 4 份规则文档导航 + API/基线导航 + Go 重构 10 条核心架构红线 |
| `docs/refactor/audit_report.md` | 新增 | 本文（路由/表/settings/队列/路径/序列化/17 项已确认决策） |

> 未创建/修改任何 PHP、JS、配置、脚本文件；既有 `docs/refactor/api/*.md` 与 `api_contract.md` 除人工确认的 A1/A2 两处口径修正外未改动（其余问题仅记录）。

### 7.2 人工复核条目与决策（共 17 项，已全部确认）

1. **`GET /api/system/media-usage`**：当前为坏路由（`SystemService::getMediaUsage()` 不存在，运行期未定义方法 500；前端未调用，现有 `media_usage` 仅在 `/api/system/info`）。**决策（已确认）：Go 移除该路由，不实现。**
2. **过滤规则不一致**：`duration_*_exclude` 校验允许 `120min` 但无分支（静默 false）；`size_exclude.custom_size` 按 GB 乘数且无调用点（前端提示偏 MB）；`name_exclude` 只在下载执行阶段检查。**决策（已确认）：修复。Go 补齐 `120min > 7200s`；`custom_size` 按 MB 解释并接入过滤链；`name_exclude` 提前到入队前检查（保留执行期兜底）。详见规则 02 §1.4.4。**
3. **评论调度默认值/轮询参数**：配置未保存时 API 展示 `incremental=20` 但调度器不传 `--incremental`；轮询 `--incremental` 为空时传 `jobLimit=localCount+0`。**决策（已确认）：统一默认值。Go 以 API 预设合并 DB 配置（未保存也传 `--incremental=20`）；`incremental=0/空` 时轮询传 null 走自适应，不再传 `localCount+0`。详见规则 03 §2.2。**
4. **API 文档 A1**：`api/02_videos_media.md:1103` 称 `DownloadCommentsAction` 更新 `videos.comments_updated_at`，源码未更新。**决策（已确认）：以源码/`api/03` 为准；已修正 `api/02`，明确仅轮询命令更新该字段、Action 不更新。**
5. **API 文档 A2**：`api_contract.md` §0 对 `media-usage` 写 `BadMethodCallException`。**决策（已确认）：统一措辞；已修正 `api_contract.md` §0/§7 为 `Error: Call to undefined method`（未定义方法，500），并注明 Go 移除路由。**
6. **`settings` 键数量**：任务描述称 23 项，源码 `SettingKey` 实际 24 项。**决策（已确认）：Go 模型与文档按 24 项实现；`GET /api/settings` 仍仅返回 22 个预设键。**
7. **`FixInvalidFavVideosJob` 声明异常**：源码 `extends ShouldQueue`（接口）疑为笔误，正常应为 `implements`。**决策（已确认）：Go 按正常异步 Job 实现 `fix_invalid_fav_videos`（`default` 队列、tries=3、timeout=600）；不复制 PHP 声明问题。原 PHP 是否在生产 fatal 未做运行时验证（只读审计），但不阻塞 Go。**
8. **视频冻结通知**：`SendVideoFreezeMessage` 检查 `freeze` 键而字段为 `frozen`，导致 Telegram 冻结通知几乎不触发。**决策（已确认）：修复。Go 监听判断改为 `frozen`（`old=false && new=true`）并触发冻结通知。**
9. **邮件推送链路**：`MailService::queue()` 无生产调用者；`SendMailNotificationJob` 的 `mail` 队列无 supervisor。**决策（已确认）：启用。Go 提供 `mail` 队列 Worker（并发 1）；`mail_config` 已配置时对 Cookie 过期、视频分 P 下载完成、视频冻结事件发送邮件；`test-mail` 同步可用；未配置记日志跳过。**
10. **订阅 UP 重试死循环**：`SubscriptionService.php:359-373` 每轮重置 `$retry=0`，持续失败不退出。**决策（已确认）：Go 改为有限重试（默认最多 3 次）+ 退避（1s→2s→4s，上限 60s + jitter），耗尽后记录错误并结束本次订阅更新。**
11. **评论回填/瘦身连接**：`CommentsBackfillUsers`/`CommentsReclaimSpace` 主体 SQL 用默认连接，拆分激活时可能操作主库旧表。**决策（已确认）：Go 按权威评论库 `comments.sqlite` 修正（标记不存在时回落主库）；DB busy/locked 采用有限重试+退避，不得无限循环；必要时对 `comments.sqlite` 单独 VACUUM。**
12. **孤儿清理跨库**：`CleanupOrphanData` 拆分激活时 `Comment` 查询中的 `DB::table('videos')` 子查询会报错。**决策（已确认）：Go 拆成“主库读取 `videos.id` 集合 + 评论库过滤/删除”，禁止跨库子查询。**
13. **supervisord 配置不可见**：仓库无 `/etc/supervisord.conf`（Dockerfile 仅下载二进制、entrypoint 直接 exec）。**决策（已确认）：Go 不使用 supervisord，改由单二进制内部 scheduler + Worker Pool 运行；原容器 supervisord 属历史实现，不再作为 Go 阻塞项。**
14. **`/storage/*` 公开直出**：Caddy `file_server` 无 `sso_ticket` 鉴权、Range 由 Caddy 处理。**决策（已确认）：保持不鉴权；Go 静态文件服务实现 Range 与 base_path 前缀一致性。**
15. **封面双键与空值**：现有响应可能同时带 `cover_info` 与 `cover_image`；`HumanReadableNameService` 对 `cover_info=null` 无判空。**决策（已确认）：保留 `cover_info`/`cover_image` 双键；`cover_info=null` 时 Emby 安全跳过封面硬链接（不报错、不中断）。**
16. **前端请求 Content-Type**：`Subscription.vue` 以 `JSON.stringify` 发送但未设 `Content-Type`（浏览器发 `text/plain;charset=UTF-8`）。**决策（已确认）：Go 兼容无 JSON Content-Type 的裸 JSON body（按原始 body 尝试 JSON 解析）。**
17. **长期运行兼容项**：`CommentImageService::processEmotes` 缓存分支对 `.gif` 生成 `{base}.webp`；`app:transcode-all` 默认 `--hwaccel=cpu` 忽略 `transcode_config.hwaccel`；`DownloadVideoService` 的 page/cid 双路径以 `.hash` 共存为有效。**决策（已确认）：保持原样，不列为行为改进；Go 按现有行为复刻（详见规则 04 §4.5）。**

### 7.3 审计校验方式

- 只读检索/读取 `app/**`、`routes/**`、`config/**`、`docs/refactor/**`；未调用终端命令（遵循任务铁律）；
- 路由清单逐条对照 `routes/api.php`（46 method-path）与 `routes/web.php`（11 路径 + `/up`）；
- 表清单逐条对照 `schema_database.sql`（26 业务表）与 `schema_comments.sql`（3 表）；
- `SettingKey` 枚举逐项对照 24 键；
- 物理路径/FFmpeg 命令/WebP 参数逐字对照源码行号（见各规则文档引用）；
- 发现的源码风险与文档差异全部记入本报告，未擅自改动业务代码；既有 API 文档仅按人工决策修正 A1/A2 两处口径。

### 7.4 复核结论与签收

- 17 项人工复核条目已于 2026-12-25 全部确认，无阻塞项；Go 实现按 §7.2 决策及 [`business_rules.md`](business_rules.md) §3 执行。§1.3 A4（设置页退出按钮 `/auth/logout` 行为）不在本轮 17 项范围内，作为既有记录保留。
- 文档同步状态：`api/02_videos_media.md`（A1）、`api_contract.md`（A2 + §7 决策）、规则 02 §1.4.4、规则 03 §2.2、规则 04 §1.4/§4.3.2/§4.4.3/§4.5、`business_rules.md` §3 已更新。
- 属于相对 PHP 现状的行为修复项（过滤、评论默认值、邮件启用、冻结字段、UP 重试、评论库运维连接、跨库清理、media-usage 移除）须在 Go 版本变更说明中逐条列明。
