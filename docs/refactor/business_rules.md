# mybili Go 重构业务规则总纲（Business Rules Index）

> 适用范围：Laravel 11 + FrankenPHP + SQLite 后端整体迁移为 Go 单二进制、Vue 前端零修改。本文是 `docs/refactor/` 的导航索引与 **10 条不可违背的架构红线**；细节一律以子文档与源码为准。
> 审计基线：`docs/refactor/schema_database.sql`（主库 26 张业务表）、`docs/refactor/schema_comments.sql`（评论库 3 张表）、`docs/refactor/comments-db-split.json`（分库标记样例）、`docs/refactor/api_contract.md`、`docs/refactor/api/` 现有 API 契约与 `docs/refactor/rules/` 规则文档。

---

## 1. 文档导航

### 1.1 业务规则子文档（`docs/refactor/rules/`）

| 文档 | 覆盖范围 | 关键主题 |
| --- | --- | --- |
| [`rules/01_bilibili_client.md`](rules/01_bilibili_client.md) | B 站客户端、WBI、API 清单、风控/重试、弹幕 protobuf、yt-dlp 媒体下载 | Cookie JSON 解码与 Netscape 解析、WBI 混淆表精确算法、全部上游 URL/参数/错误码（-404/-412/62002/62004/62012/-101）、412 暂停 2h/恢复、评论/子评论休眠、BilibiliSuspend 风险、Go 令牌桶+熔断改造映射 |
| [`rules/02_sync_and_storage.md`](rules/02_sync_and_storage.md) | 收藏夹/订阅同步状态机、过滤规则、4.25TB 媒体与 13.28GB 图片路径、FFmpeg/QSV、WebP、Emby 硬链接 | `favorite_lists`/`subscriptions`/`upper` 同步与锁、失效/冻结/软硬删、6 类过滤 JSON Schema 与判定顺序、视频/移动端/音频/哈希/封面/评论图/头像/表情/弹幕路径公式、Emby 无 NFO/无软链、FFmpeg 三模式命令、WebP 80 |
| [`rules/03_comments_danmaku.md`](rules/03_comments_danmaku.md) | 评论分库路由、评论归档、表情包归档、磁盘弹幕归档 | `comments-db-split.json` 存在性路由、3 表结构与 `rpid`/`mid`/`url_hash` 去重、`comment_download_config` 与全量/增量/轮询、`danmaku_files` + `{cid}.json.gz` 格式/去重/ETag/旧库兜底 |
| [`rules/04_jobs_cron_ops.md`](rules/04_jobs_cron_ops.md) | 队列全景、`download_queue`、`go_jobs` 映射、动态 `scheduled_tasks`、CLI 命令、统计/日志/维护工具/Telegram/Mail/OIDC | Horizon supervisor 并发/超时、全部 Job 属性、18 项定时注册表与 cron 映射、`withoutOverlapping`、全部 `app:` 运维命令、`/api/system/*` 缓存口径、维护工具箱、Telegram 触发、SMTP、Authentik OIDC/密码/本地/API Key |

### 1.2 已有 API 契约与环境基线

| 文件 | 用途 |
| --- | --- |
| [`api_contract.md`](api_contract.md) | API 全局约定（前缀/中间件/鉴权/CORS/响应包装/分页）、双库归属、`settings` 与过滤规则、SSO、前端隐式约定、审计结论与已确认决策 |
| [`api/01_favorites_subs.md`](api/01_favorites_subs.md) | 收藏夹与订阅端点详细契约 |
| [`api/02_videos_media.md`](api/02_videos_media.md) | 视频、媒体、下载队列相关端点 |
| [`api/03_comments_danmaku.md`](api/03_comments_danmaku.md) | 评论、楼中楼、弹幕、标签相关端点 |
| [`api/04_system_tools.md`](api/04_system_tools.md) | Cookie、设置、系统统计、日志、维护工具、下载队列端点 |
| [`schema_database.sql`](schema_database.sql) / [`schema_comments.sql`](schema_comments.sql) | SQLite 真实 DDL 快照（26 主库业务表 + 3 评论表；不含 `sqlite_*` 内部对象） |
| [`comments-db-split.json`](comments-db-split.json) | 生产评论库拆分标记样例（路径/行数快照） |
| [`audit_report.md`](audit_report.md) | 阶段 5 全量交叉审计结果（覆盖度/遗漏/自动补齐/待人工确认） |

> 工作区脚本 `scripts/make_sample.py` 为只读采样工具（Python 3 stdlib），不参与 Go 运行时业务。

---

## 2. Go 重构不可违背的 10 条核心架构红线

### 红线 1：双库归属严格固定（主库 26 表 + 评论库 3 表），不得混写

- 主库 `database.sqlite`：`migrations, users, password_reset_tokens, sessions, cache, cache_locks, jobs, job_batches, failed_jobs, favorite_lists, video_parts, favorite_list_videos, settings, danmaku, subscriptions, subscription_videos, videos, upper, covers, coverables, comments(旧), emotes(旧), audio_parts, download_queue, danmaku_files, comment_users(旧)`（`docs/refactor/schema_database.sql`）。
- 评论库 `comments.sqlite`：`comments, comment_users, emotes`（`docs/refactor/schema_comments.sql`；DDL 无跨库 FK）。
- **拆分激活后**：评论三表读写只走 `comments.sqlite`；主库同名三表是只读遗留备份，不能再作为新写入目标（可归档/删除）。Go 不得在评论库查询里引用主库表（`videos` 等），也不得用跨库 FK/子查询。
- `comments.sqlite` 连接 `foreign_key_constraints=false`；主库默认 `foreign_key_constraints=true`。评论三表外的 23 张表均在主库（含 `covers`/`coverables`/`upper`/`danmaku_files`/`download_queue`/`audio_parts`/`video_parts.mobile_download_path`）。

### 红线 2：`comments-db-split.json` 是评论库唯一路由开关，且只看“是否存在”

- 路径：`COMMENTS_DB_MARKER` 或默认 `dirname(DB_DATABASE)/comments-db-split.json`；目标库：`COMMENTS_DB_DATABASE` 或默认 `dirname(DB_DATABASE)/comments.sqlite`。
- 激活判定 = 文件存在（`file_exists`/`os.Stat` 成功），**不解析 JSON 内容**；进程缓存可刷新（原 `comments_db_split_flush`）。
- 标记存在：`Comment/CommentUser/Emote` 与所有原生评论 SQL → `comments.sqlite`；不存在：回落默认主库同名表（兼容旧部署/回滚）。
- 回滚仅删除标记（并刷新缓存），不删 `comments.sqlite`；主库旧表已被 `--drop` 时回滚被阻止（`--force` 强制）；Go 必须保留该防呆逻辑或在运维文档中明确禁止。
- 新建/迁移不得自动生成标记；标记 JSON 形态保持 `{created_at, source, target, tables:{comments,comment_users,emotes}, copied:{...}}`。

### 红线 3：弹幕正文写磁盘文件（`danmaku_files` + `{cid}.json.gz`），`danmaku` 仅遗留兜底

- 新弹幕写入 `DANMAKU_PATH`（默认 `storage/app/public/danmaku`）下 `{cid}.json.gz`，同步 `danmaku_files(cid PK, video_id, count, path, updated_at)`；`danmaku_files.path` 默认相对 `storage/app/public`（`danmaku/{cid}.json.gz`），自定义路径在 public 外时可为绝对路径。
- 文件格式：JSON 数组，元素固定 `{id, progress, mode, color, content}`；`progress` 毫秒；`mode` 默认 1；`color` 默认 16777215；UTF-8 非法字节用 U+FFFD 清洗；gzip level 6；临时文件 + rename 原子写；去重键 `i:{id}` 或 `s:{md5(content|progress|mode)}`，后出现覆盖先出现。
- 写入成功后清该 cid 的 `danmaku` 遗留行；读取接口必须保留「文件优先 + `danmaku` legacy rows 兜底」并按 id 去重（`DanmakuService::getDanmaku`/`merged`）；`danmaku` 表的旧行不得作为新写入目标（生产表可为空）。
- `/api/danmaku` 输出转换 6 键（`text,time,mode,color,border,style`）与 ETag/304/`Cache-Control: public, max-age=60` 必须保留；`danmaku_files.count` 与 legacy count 的统计/ETag 口径（见 03 §3.3）。
- `danmaku_files` 无 `created_at` 仅 `updated_at`；`DanmakuFile` 主键 `cid` 非自增；`Danmaku` 模型 `UPDATED_AT=null`。

### 红线 4：`settings` 的 `value` 强制 JSON 编解码，禁止裸文本直写

- 表结构：`settings(name UNIQUE, value varchar NULL)`；`Setting` 模型 `value => json` cast。PHP 读取时把 DB 中 JSON 文本解码为 PHP 值，写入时再 `json_encode`。
- 标量配置（如开关 `'on'`/`'off'`、`cookies_content` 文本、telegram token/chat id）在 DB 中是**带引号的 JSON 字符串**；对象/数组配置（过滤规则、`scheduled_tasks`、`comment_download_config`、`transcode_config`、`mail_config`）是 JSON 对象/数组。Go 读写必须统一 `json.Unmarshal` / `json.Marshal` 到 `settings.value`，禁止写入裸 `on` 或未转义 Netscape 文本。
- `cookies_content` 是二次读取：先 `settings.value` JSON 解码得到 Netscape Cookie 文本，再按行 tab 7 列解析；Go 写入该键时必须 `json.Marshal(text)`。
- 读缺失键返回 null/默认值：API 预设由 `SettingsController::presets` 提供默认；调度/任务读取时保留 `?? 'on'` / `?? 'off'` / 空对象回退（例如 `download_comments_enabled` 默认 on、`transcode_video_enabled` 默认 off）。**`comment_download_config` 的 Go 决策（已确认）**：调度器读取前先与 API 预设合并（缺省 `incremental=20/auto_update=true/percent=3`），未保存时也传 `--incremental=20`；轮询 `incremental=0/空` 传 null 走自适应（不再传 `localCount+0`），详见 §3 与规则 03 §2.2。
- 保存时 `validated()` 只返回请求中存在的键，Go 对应「按请求中出现的键逐个 upsert，不覆盖未提供的键」。

### 红线 5：`mobile_download_path` 与 QSV 转码必须兼容既有文件/命令

- 移动端文件命名：源文件扩展名替换为 `_mobile.mp4`（`preg_replace('/\.(\w+)$/','_mobile.mp4',$source)`）；`video_parts.mobile_download_path` 存相对 `storage/app/public` 路径（如 `videos/123.part12345_mobile.mp4`）；`VideoPart.mobile_url` 仅当文件实际存在才返回 URL，否则 null。
- 转码任务：`transcode` 队列；Redis 锁 `locking:transcode:{cid}` TTL 3600s（Go 用等价 DB/进程锁）；源文件 `video_download_path` 不存在或目标已存在（`mobile_download_path` 且文件存在）则跳过；`transcode_video_enabled` 非 `on` 跳过；失败仅记录日志，不重试、不删除半成品（现状）。
- QSV 精确命令：`ffmpeg -y -hwaccel qsv -i {source} -c:v h264_qsv -global_quality {quality} -preset {qsvPreset} -c:a aac -b:a 128k -movflags +faststart {target}`；`qsvPreset` 仅接受 `ultrafast|veryfast|faster|fast|medium|slow`，否则 `veryfast`；质量来自 `transcode_config.quality` 默认 26；`transcode_config.preset` 默认 `veryfast`；参数校验 `hwaccel in auto,cpu,cuda,qsv`。
- 设备探测：`file_exists('/dev/nvidia0')` → nvenc；`is_dir('/dev/dri')` → qsv；否则 cpu。**现状默认路径**：下载后 `TranscodeVideoJob($part)` 默认 mode=`cpu`；`app:transcode-all` 的 `--hwaccel` 默认值 `cpu` 导致默认不读 `transcode_config.hwaccel`，只有显式 `--hwaccel=auto` 才读配置/探测；Go 若改为自动读取配置必须显式记录为行为变更。
- 转码失败不视为下载失败；转码成功才写 `mobile_download_path`；`app:sync-mobile-videos` 只扫描磁盘已有 `_mobile.mp4` 回填，不转码。

### 红线 6：Authentik OIDC / 密码登录 / 隐藏本地登录共用 `sso_ticket`，子路径唯一闸门不可破坏

- 入口与优先级：`SSO_ENABLED` 或 `PASSWORD_LOGIN_ENABLED` 任一为真即启用门禁；SSO 开时未登录跳 `/auth/sso/redirect`（即使同时开密码登录）；否则跳 `/auth/login`；两者都关完全放行。
- OIDC：`SSO_ENABLED`、`SSO_ISSUER`（末尾 `rtrim` 补 `/`）、`SSO_CLIENT_ID`、`SSO_CLIENT_SECRET`、`SSO_REDIRECT_URI`、`SSO_POST_LOGOUT_REDIRECT_URI`、`SSO_SCOPE`（默认 `openid profile email`）、`SSO_TICKET_TTL_HOURS`（默认 24）；端点发现 `issuer . '.well-known/openid-configuration'` 5s 超时、缓存 3600s，失败回退 `authorize/ token/ userinfo/ end_session/`。
- `GET /auth/sso/redirect`（缺 client_id 500）→ authorize（state/nonce 写 session）；`GET /auth/sso/callback`（state/code 校验失败 400、token/userinfo 失败 502）→ 签发 `sso_ticket`（`path=/`, `secure=true`, `httpOnly=false`, `SameSite=Lax`, TTL 小时*60 分钟）；`GET /auth/sso/logout` 清 ticket 并 302 end_session（带可选 post_logout_redirect_uri）。
- `sso_ticket` 格式：`base64(json{sub,name,email,exp[,pwd]}) + "." + HMAC-SHA256(payload, APP_KEY)`；`verify()` 必须校验签名与 `exp >= now`；密码票据 `sub=password` 且 `pwd` 与当前密码 `sha256(password)` 前 32 位比较，改密后立即失效；本地票据 `sub=local` 不检查开关。
- 子路径：`SsoUrl::base()` 只在 SSO 开（取 `sso.base_path`）或密码登录开（取 `password_login.base_path`）时返回前缀，两者皆关**强制空串**；`SSO_BASE_PATH` 未配置时由 `SSO_REDIRECT_URI` 剥掉 `/auth/sso/callback` 推导。Go 的前端资源/跳转/登录表单/Cookie 回调地址都必须带同一 base，避免剥前缀部署 404/白屏。

### 红线 7：禁止 AutoMigrate 改写业务表，DDL 与历史数据以现状为唯一约束

- Go 启动**禁止**自动创建/修改/删除 26+3 张业务表（包括 GORM AutoMigrate、自动加列/索引、自动删列、自动建旧 `comments` 表）。表结构以 `docs/refactor/schema_database.sql` 与 `schema_comments.sql` 为基线；可以显式执行幂等初始化（如 `CREATE TABLE IF NOT EXISTS go_jobs/go_cache/go_locks` 且仅限新增自有表），但不得对既有表做迁移式改动。
- 历史字段差异按现有真实 schema 处理：`favorite_lists` 无 `intro/fid/mid`、`subscriptions` 无 `season_id/upper_id`（模型 `$fillable` 中的 `season_id` 写入会 500）；Go 只写真实列，API 兼容字段按现有回落（null/空串）保持。
- 生产数据库已有 4.25 TB 媒体/13.28 GB 图片与大量历史行；Go 不能做破坏性重命名/搬移/重建索引（除显式运维命令 `VACUUM/ANALYZE/optimize`）；`comments.sqlite` 的 FK 约束必须保持关闭（拆库无跨库 FK）。
- 若必须新增索引/字段，应作为独立手工运维步骤（如 `CREATE INDEX IF NOT EXISTS`）并记录到迁移说明，不放入应用启动隐式流程。

### 红线 8：物理路径零变更（4.25 TB 视频 + 13.28 GB 图片零断链）

- 根目录以 `/app/storage/app/public` 为基准（`storage/app/public`）：`videos/`、`images/`、`comments/`、`avatars/`、`emotes/`、`danmaku/`、`medias/`；`storage/app/cookie.txt` 仅临时。
- 视频：`videos/{video_id}.part{cid}.mp4`（cid=1 退化 `{video_id}.mp4`）、旧 page 路径 `videos/{video_id}.mp4` / `videos/{video_id}.part{page}.mp4`、哈希 `{savePath}.hash`、移动端 `videos/{...}_mobile.mp4`；`video_parts.video_download_path`/`mobile_download_path` 存相对 `storage/app/public` 的路径；音频 `videos/au{sid}.mp3`，`audio_parts.audio_download_path` 相对路径。
- 图片：封面 `images/{convertToFilename(url)}`（优化后 `images/{base}.webp`；gif/webp/APNG 不转）；评论图 `comments/{md5(url)}.{ext}`/`.webp`、头像 `avatars/{md5(url)}.{ext}`/`.webp`、表情 `emotes/{md5(url)}.{ext}`/`.webp`；`covers.path` 存 `images/...`；`comments.pictures`/`comments.emotes`/`comment_users.avatar` 对外保存 `/storage/...` 相对 URL；`emotes.filename` 存 basename。
- 弹幕：`danmaku/{cid}.json.gz`，`danmaku_files.path` 默认 `danmaku/{cid}.json.gz`；自定义 `DANMAKU_PATH` 外部时保存绝对路径。
- Emby：`medias/{sanitizedFav}/{sanitizedTitle}/...` 硬链接树（单 P `movies`：`{title}.mp4`/`{title}.jpg`/`{title} - Mobile.mp4`；多 P `tvs`：`{part} S00E{page2}.mp4/.jpg` + 总封面）；**无 NFO/无软链接**（如需新增必须另立产品需求）；`sanitizeFileName` 非法字符/控制字符/空白/80 字符/空 `untitled` 规则原样保留。
- 传给外部下载器的 URL/参数与 headers 不可悄悄改变：`yt-dlp -f "bestvideo+bestaudio/best"` / `bestaudio/best`、`--playlist-items`、`--cookies`（`ignore_cookies` 分支）；Go 若继续调用同一 yt-dlp 或替换实现，需重新验证（现实现没有 B 站 playurl 直连）。

### 红线 9：`Asia/Shanghai` 混合时间兼容，禁止归一为纯 UTC 破坏前端/历史格式

- 应用时区默认 `Asia/Shanghai`（`config('app.timezone')`）；PHP `date()/Carbon::now()->toDateTimeString()` 产生本地 `Y-m-d H:i:s` 字符串。
- 现有时间存储/输出混合：
  - `videos.pubtime/fav_time` 通过 `UnixTimestamp` cast：DB 存 `Y-m-d H:i:s`，API 输出 Unix 秒；`comments.ctime` 存 B 站 `Y-m-d H:i:s` 字符串，Eloquent `datetime` cast 输出 UTC ISO（如 `2024-12-31T16:00:00.000000Z`）；`comments_updated_at` 无 cast 原样字符串；`last_check_at` cast `datetime:Y-m-d H:i` → `"YYYY-MM-DD HH:MM"`；其他 Eloquent 默认日期（`created_at/updated_at`、`covers.created_at` 等）输出 UTC ISO 8601。
  - `danmaku.progress` 为毫秒；转换输出 `time=round(ms/1000,3)`；`danmaku_files.updated_at` timestamp 参与 ETag。
  - `subscriptions.total` 是 varchar 字符串（无 cast）；`favorite_lists.ctime/mtime` cast timestamp（Unix 秒）；`videos.invalid/frozen` SQLite tinyint 数值 0/1。
- Go 必须按字段逐一保持现有输出格式（JSON 字段与字符串/数字类型），不能统一改成 RFC3339 或统一 UTC；`Asia/Shanghai` 的 `startOfDay`/月减法（`subMonthsNoOverflow`）语义需用同一时区实现。`APP_TIMEZONE` 可覆盖但默认必须 `Asia/Shanghai`。

### 红线 10：防 Go nil 切片/空值改变 JSON 契约，未知/空关系保持 `[]` 或 `null` 原语义

- 原 API 大量直接返回 Eloquent 模型/数组；Go 结构体 `nil slice` 会序列化成 `null`，而前端期望数组（`GET /api/fav` 空结果 `[]`、`video_parts` `[]`、`videos` 列表、`comments` 分页 `data:[]`、`tags`、`replies`、`pictures`/`emotes`、`favs/subs/queues`、`history` 等）；列表字段必须初始化 `make([]T,0)` 或自定义 Marshal 保证 `[]`。
- 同时不可把所有 null 强转为空：`cover_info` 可为 `null`；`video_parts[].url/mobile_url` 可为 `null`；`video_parts[].title` 空回落规则；`GET /api/fav/{fav}` 缺失返回 HTTP 200 `[]`（不是 404）；`GET /api/videos/{id}` 缺失 404；`GET /api/system/logs` 缺失返回文本提示；这些已被前端依赖，Go 需逐端点对照 `api_contract.md` 与 `api/` 子文档验证。
- 字段类型：`last_check_at` 是字符串（`Y-m-d H:i`）；`subscriptions.total` 是字符串；`invalid/frozen` 在嵌入视频中是 0/1 数字；`is_top` 是布尔；`podcast`/`pivot` 等额外键需按现有模型序列化保留（`cover_image` 与 `cover_info` 双键历史行为见 API 契约，不要擅自删除除非确认前端不读）。
- 优先使用显式 `json:"snake_case"` 标签与 `sql.Null*`/指针控制可空字段；对 `omitempty` 要逐个端点确认（不得给值为 0/""/false 的必填字段加 omitempty 导致缺键）。

---

## 3. 已确认的 Go 行为决策（人工复核结论）

> 2026-12-25 人工复核 17 项后已确认；详细决策与上下文见 [audit_report.md §7.2/§7.4](audit_report.md)。Go 实现按以下执行，属于相对 PHP 现状的行为修复需写入 Go 变更说明：

1. **`GET /api/system/media-usage`**：前端未调用，Go 移除该路由，不实现。
2. **过滤规则修复**：`duration_video_exclude`/`duration_video_part_exclude` 补齐 `120min` = `7200s`；`size_exclude.custom_size` 按 **MB** 解释并接入过滤链；`name_exclude` 提前到下载入队前检查（保留执行期兜底）。
3. **评论下载配置统一默认值**：调度器与 API 共用 `comment_download_config` 预设（未保存时 `incremental=20/auto_update=true/percent=3`）；轮询 `incremental=0/空` 传 null 走自适应，不再传 `localCount+0`。
4. **API 文档修正**：`api/02_videos_media.md` 的评论任务说明以源码/`api/03` 为准（`DownloadCommentsAction` 不更新 `videos.comments_updated_at`）；`api_contract.md` 的 `media-usage` 异常措辞统一为未定义方法 `Error: Call to undefined method`。
5. **配置键数量**：`SettingKey` 实际为 **24 项**（非 23），Go 模型与文档按 24 项实现。
6. **`FixInvalidFavVideosJob`**：Go 按正常异步 Job 实现（`fix_invalid_fav_videos`，tries=3/timeout=600），不复制 PHP 的 `extends ShouldQueue` 笔误。
7. **视频冻结通知修复**：Go 监听判断改为 `frozen`（`old=false && new=true`），触发冻结通知。
8. **邮件推送启用**：Go 提供 `mail` 队列 Worker（并发 1），`mail_config` 已配置时对 Cookie 过期、视频分 P 下载完成、视频冻结事件发送邮件；`test-mail` 同步可用。
9. **订阅 UP 主重试**：Go 改为有限重试（默认 3 次）+ 退避，修复 PHP `$retry` 重置死循环。
10. **评论库运维连接**：`CommentsBackfillUsers`/`CommentsReclaimSpace`/`CleanupOrphanData` 的评论读写走权威 `comments.sqlite`；孤儿清理跨库拆分查询，禁止跨连接子查询；DB busy 使用有限重试+退避；`comments-reclaim-space --vacuum` 按需同时 VACUUM `comments.sqlite`。
11. **不使用 supervisord**：Go 单二进制使用内部 scheduler + Worker Pool；原 PHP 镜像的 supervisord 属历史实现，仓库无 `/etc/supervisord.conf` 不再作为阻塞项。
12. **`/storage/*` 静态文件**：保持无鉴权，实现 Range 与 base_path 前缀一致性。
13. **封面与 Emby**：保留 `cover_info`/`cover_image` 双键；`cover_info=null` 时 Emby 安全跳过封面硬链接。
14. **Content-Type 兼容**：兼容 `Subscription.vue` 以 `text/plain` 发送的裸 JSON body。
15. **长期兼容保持原样**：`app:transcode-all` 默认 `--hwaccel=cpu`（仅显式 `auto` 读配置/探测）；`CommentImageService::processEmotes` 缓存分支行为；`DownloadVideoService` 的 `.mp4`+`.hash` 与 page/cid 双路径有效性规则。
