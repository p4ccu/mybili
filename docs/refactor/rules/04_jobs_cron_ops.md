# 04 队列、动态定时、CLI 运维、监控/日志/通知与 Authentik OIDC

> 审计基线：`app/Jobs/`、`config/horizon.php`、`app/Console/Commands/`、`routes/console.php`、`app/Services/ScheduleConfigService.php`、`app/Services/{SystemService,DownloadQueueService,BilibiliSuspendService,TelegramBotService,MailService,UsageStatisticsService}.php`、`app/Http/Controllers/{SystemController,DownloadQueueController,SsoController,PasswordLoginController,LocalLoginController}.php`、`app/Http/Middleware/EnsureSsoAuthenticated.php`、`app/Services/{SsoTicket,SsoUrl,PasswordLoginService,LocalLoginService}.php`、`config/{sso,password_login,horizon}.php`、`Dockerfile`、`entrypoint.sh`、`routes/{api,web,console}.php`。
>
> 运行架构：镜像入口 `entrypoint.sh` 做目录初始化/`migrate`/`db:seed` 后 `exec /usr/local/bin/supervisord`；镜像由 `octane:install --server=frankenphp` 提供 Web 运行时；队列由 Laravel Horizon（Redis）按 `config/horizon.php` 的 supervisor 消费；调度由 `schedule:run` 每分钟驱动 `routes/console.php`。Go 重构需用「SQLite `go_jobs` + 内存 Worker Pool + 内部动态调度器」替换这套 Redis/Horizon/Supervisor 调度面，同时保留业务语义。

---

## 1. 队列全景与 Go `go_jobs` 映射

### 1.1 Laravel Job 清单（全部现有类）

> 未显式写 `$queue` 时由构造器 `onQueue(...)` 或调用方 `->onQueue(...)` 决定；未写 `$tries/$timeout` 时由 supervisor 配置决定。

| Job | 默认/实际队列 | tries / timeout / backoff | 触发与关键行为 | 与 `download_queue` 交互 |
| --- | --- | --- | --- | --- |
| `DownloadVideoJob` | `default` | tries=1 / timeout=3600 | `DownloadVideoPartFileAction`；视频软删/稿件异常→`markFailedByVideoPart`；成功→`markDoneByVideoPart`；成功后 `TriggerProcessDownloadQueueJob` 延迟 1s → `fast` | 读/写 `download_queue` |
| `DownloadAudioJob` | `default` | tries=1 / timeout=3600 | `DownloadAudioPartFileAction`；成功 `markDoneByAudio`；失败回调 `markRetryOrFailedByAudio` | 同上（type=audio） |
| `DownloadCommentsJob` | 构造默认 `comments`；`app:download-all-comments` 传 `comments-batch`；`POST update-comments` 覆盖 `fast` | tries=3 / timeout=1800 / backoff `[60,300,600]` | 检查 `download_comments_enabled ?? 'on'`；执行 `DownloadCommentsAction`（入口 sleep，默认 3；轮询传 0） | 不涉及 |
| `DownloadDanmakuJob` | 构造 `slow`；`update-danmaku` 覆盖 `fast`；`danmaku/refresh` 留 `slow` 且按 part 索引延迟分钟 | tries=3 / timeout 未显式 / backoff `[60,300,600]` | `DownloadDanmakuAction`（Redis 锁 `danmaku_downloading:{cid}` 8h；过滤；写 `.json.gz` + `danmaku_files`） | 不涉及 |
| `DownloadVideoTagsJob` | `default` | tries=3 / maxExceptions=3 / timeout 未显式 | `invalid` 视频 return；`getVideoTags($bvid)`；写入 `videos.tags` 映射 | 不涉及 |
| `PullVideoInfoJob` | 构造 `default`；`POST update-stats` 覆盖 `fast` | tries=3 / timeout=120 | `PullVideoInfoAction` 更新视频信息，可能派发分P/UP/事件 | 不涉及 |
| `TranscodeVideoJob` | `transcode` | timeout=3600 / tries 未显式（supervisor tries=1） | 检查 `transcode_video_enabled`；Redis 锁 `locking:transcode:{cid}` 3600s；ffmpeg；失败仅 log return；成功写 `mobile_download_path` | 不涉及 |
| `UpdateFavListJob` | `default` | tries=3 / timeout=600 | `UpdateFavoritesAction`；`FavoriteUpdated` → 封面下载 | 不涉及 |
| `UpdateFavVideosJob` | `default` | tries=3 / timeout=600 / backoff `[60,120]` | `UpdateFavoriteVideosAction` 每页一个 Job；Redis 页追踪 + 大扫除 | 不涉及 |
| `FixInvalidFavVideosJob` | `default` | tries=3 / timeout=600 | `FixFavoriteInvalidVideoAction($favId,$page)`；源码声明写作 `class ... extends ShouldQueue`（疑为笔误，上线前需验证） | 不涉及 |
| `UpdateSubscriptionJob` | `default` | tries=3 / timeout=600 / backoff `[60,120]` | `SubscriptionService::updateSubscription`，内部 Redis 锁 `subscription:lock:*` 1200s | 不涉及 |
| `DownloadCoverImageJob` | 构造 `default`；`Silenced` | tries=3 / backoff `[60,300,600]` | `CoverService::downloadCover`；成功后 `video_list:rebuild_scheduled` 10s 锁 + `RebuildVideosCacheJob` 延迟 2s `fast` | 不涉及 |
| `RebuildVideosCacheJob` | 由调用方 `onQueue('fast')`；无构造队列 | 未显式 | 重建 `video_list:v2`，SCAN 删 `fav_videos:*` / `sub_videos:*`；finally 删 debounce key | 不涉及 |
| `OptimizeImagesJob` | `slow` | tries=3 / timeout=120 | 处理 `comment` 或 `cover` 图片升级/转 WebP | 不涉及 |
| `ScanCheckVideoLocalFileJob` | `slow` | 未显式（supervisor slow tries=2 timeout=1800） | 查 `VideoPart` 后 `CheckVideoPartFileToDownloadAction($part,$download)` | 经 Action 写 `download_queue`（enqueue） |
| `TriggerProcessDownloadQueueJob` | 由 `DownloadVideoJob` 覆盖 `fast` | 未显式；`Silenced` | Redis 锁 `process_download_queue:trigger` 5s；`Artisan::call('app:process-download-queue')`；异常只 warning | 调 `ProcessDownloadQueue` 消费 `download_queue` |
| `BilibiliSuspendResumeJob` | `default` | tries=3 / backoff `[60,120]` | 延迟 2h 执行；`continueRateLimitSupervisor()` 推 `ContinueWorking` | 不涉及 |
| `SendCookieExpiredMessageJob` | `fast` | 未显式 | 发送 Telegram HTML Cookie 过期通知 | 不涉及 |
| `SendVideoFreezeMessageJob` | `fast` | 未显式 | 读取视频/分 P/文件大小，发送“Video Frozen”Telegram；由 `SendVideoFreezeMessage` 监听触发 | 不涉及 |
| `SendMailNotificationJob` | `mail` | tries=3 / backoff `[10,60]` | `MailService::sendNow()`；失败进 failed_jobs；队列 `mail` 无 Horizon supervisor | 不涉及 |

> 旧版 `app/Jobs/Legacy/BaseScheduledRateLimitedJob` 是抽象限流基类（`bilibili-rate-limit` 队列、Laravel RateLimiter 滑动窗口、重复检查 TTL 7200s、成功记录 3600s 可选）；当前仓库**没有具体 Job 继承它**，`supervisor-bilibili-rate-limit` 主要用于 `BilibiliSuspendService` 的暂停/恢复语义。

### 1.2 Horizon 队列拓扑（`config/horizon.php`）

`defaults` 作为基线，`environments.production`/`local` 覆盖同名 supervisor（生产实际值）：

| Supervisor | Queue(s) | production 并发/尝试/超时 | 备注 |
| --- | --- | --- | --- |
| `supervisor-default` | `fast`, `default` | `processes=10`（defaults `maxProcesses=6`）、`tries=3`、`timeout=1800`、`balance=auto`、`memory=128`（defaults） | 常规任务/下载 Job/封面/缓存/订阅/收藏夹等 |
| `supervisor-slow` | `slow` | `processes=2`、`tries=2`、`timeout=1800`、`balance=simple` | 弹幕（默认）/图片优化/分P扫描 |
| `supervisor-bilibili-rate-limit` | `bilibili-rate-limit` | `processes=2`、`tries=3`、`timeout=60` | 当前无具体 Job；`BilibiliSuspendService` 对其 Pause/Continue |
| `supervisor-transcode` | `transcode` | `processes=2`、`tries=1`、`timeout=3600` | ffmpeg 转码 |
| `supervisor-comments` | `comments`, `comments-batch` | `processes=2`、`tries=3`、`timeout=1800` | 评论抓取 |

- Horizon 通过 `HorizonServiceProvider` 注册 `viewHorizon` gate（当前允许邮箱列表为空，非本地默认无权访问 `/horizon/*`）；`waits['redis:default']=60`；`trim` recent/pending/completed 60min，failed 10080min。
- 默认队列连接为 Redis（`.env.example` 的 `QUEUE_CONNECTION=redis`）；`jobs` 表只是 database 队列后备。
- 队列名 `mail` 无 supervisor 配置；`SendMailNotificationJob` 若被生产调用而无人消费会滞留（当前未发现生产调用点，见 §4.3）。**Go 决策（已确认启用）：提供 `mail` 队列 Worker（并发 1）并启用邮件推送链路（见 §4.3.2）。**

### 1.3 `download_queue` 事实表与 `ProcessDownloadQueue`

模型 `DownloadQueue`（`app/Models/DownloadQueue.php:15-62`）：
- 字段：`id, type('video'|'audio'), video_id, video_part_id, status(pending|running|done|failed|cancelled), priority(default0), retry_count(default0), error_msg, unique_key, scheduled_at, completed_at, created_at, updated_at`。
- 常量：`MAX_RETRIES=3`、`STUCK_TIMEOUT=600`；`unique_key = "{type}:{id}"`：视频用 `video:{video_part_id}`，音频用 `audio:{video_id}`。
- `DownloadQueueService`（`DownloadQueueService.php`）：
  - `enqueueVideo($part,$priority=0)`：若存在同 `unique_key` 且 `status in (pending,running)` → 返回 null；否则 `updateOrCreate(['unique_key'], [...当前字段重置])`（可复用 done/failed/cancelled 行，重置 retry/error/scheduled/completed）；`enqueueAudio` 同（`unique_key=audio:{video_id}`, `video_part_id=null`）。
  - `getNextBatch($limit)`：`status=pending ORDER BY priority DESC, id ASC LIMIT`；
  - `markRunning`：`status=running`、`scheduled_at=now()`；
  - `markPendingByVideoPart/Audio`：仅当 running → pending（限流归还槽位，不增 retry_count）；
  - `markDoneByVideoPart/Audio`：`done`、`completed_at=now()`、`error_msg=null`；
  - `markFailedByVideoPart/Audio`：`failed`、`completed_at=now()`、`error_msg=mb_substr(...,0,500)`；
  - `markRetryOrFailedByVideoPart/Audio`：`retry_count+1`；若 `>=3` → failed + completed_at；否则 pending + `error_msg="[retry N] ..."`（不设置下次执行时间，由轮询重新派发）；
  - `cancel($id)`：仅 pending → cancelled；`retry($id)`：仅 failed/cancelled → pending 并重置 retry_count=0/error_msg=null/scheduled_at=null/completed_at=null；`setPriority` 任意状态；`resetStuckTasks()`：`running` 且 `scheduled_at < now-600s` → pending、`error_msg='Reset: stuck timeout'`；`cleanupHistory(7)`：删 `done/cancelled` 且 `updated_at < now-7天`；`getStat`：按 status 分组计数映射五键。
- `ProcessDownloadQueue`（`ProcessDownloadQueue.php:27-99`，定时 `download_queue` 每分钟，`withoutOverlapping()`）：
  1. `resetStuckTasks()`；
  2. 读 `BilibiliSuspendService::getSuspendEndTime()`，未结束则跳过（`Bilibili suspended, skip processing. Resume at: ...`）；
  3. `concurrency = config('services.bilibili.download_concurrency',10)`；`running = DownloadQueue::where('status','running')->count()`；`slots=concurrency-running`；`<=0` 跳过；
  4. 事务内：`getNextBatch($slots)`；逐条 `markRunning`；`type=audio` → 查 `AudioPart::where('video_id',$task->video_id)->first()`，存在 `DownloadAudioJob::dispatch($audioPart)`，不存在 `task->update(status=failed,error_msg='AudioPart not found')`；否则 `VideoPart::find($task->video_part_id)`，存在 `DownloadVideoJob::dispatch($videoPart)`，不存在 failed `'VideoPart not found'`；
  5. 约 1% 概率（`rand(1,100)===1`）执行 `cleanupHistory(7)`。
- 状态机：`pending → running → done`；`running → pending`（限流/slot 归还/卡死重置）；`running/pending → failed`（Job 失败耗尽/找不到资源/稿件异常/删除）；`pending → cancelled`（用户取消）；`failed/cancelled → pending`（用户 retry）；`done` 终态（可 7 天清理）。
- 与 API：`DownloadQueueController` 只读列表/统计；cancel/retry/priority 直接操作 SQLite，不唤醒队列（等待每分钟 `process-download-queue` 或 `TriggerProcessDownloadQueueJob`）。

### 1.4 Go `go_jobs` + Worker Pool 映射方案

建议新增 SQLite 表（与业务表同主库 `database.sqlite`，仅新增不改旧表）：

```sql
CREATE TABLE go_jobs (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  queue TEXT NOT NULL,
  job_type TEXT NOT NULL,
  payload TEXT NOT NULL,
  unique_key TEXT,
  status TEXT NOT NULL DEFAULT 'pending',
  attempts INTEGER NOT NULL DEFAULT 0,
  max_attempts INTEGER NOT NULL DEFAULT 1,
  run_at TEXT NOT NULL,
  locked_at TEXT,
  last_error TEXT,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);
CREATE INDEX idx_go_jobs_pick ON go_jobs(status, queue, run_at, id);
CREATE UNIQUE INDEX idx_go_jobs_unique_active ON go_jobs(unique_key)
  WHERE unique_key IS NOT NULL AND status IN ('pending','running');
```

- **映射原则**：
  - `download_queue` 保留为下载领域队列（API 与 `ProcessDownloadQueue` 兼容），`go_jobs` 中 `DownloadVideoJob`/`DownloadAudioJob` 通过 payload 携带 `download_queue_id`；成功/失败同步更新 `download_queue` 状态，避免双事实源漂移；
  - 其他 Job（评论/弹幕/转码/标签/同步/封面/缓存/通知/维护）全部迁移到 `go_jobs`；`BilibiliSuspendResumeJob` 用 `run_at=now+2h` 的延迟任务表示；
  - 禁止 AutoMigrate 写在业务表上；只允许显式建 `go_jobs` 表（若已有库按 IF NOT EXISTS 或启动时检查）。
- **Worker Pool**：每队列独立 goroutine 池或共享池 + 队列加权；建议并发：`fast/default` 合计 8–10（生产原 10），`slow` 2，`comments/comments-batch` 2（但评论抓取是 B 站高风控，建议受全局令牌桶约束），`transcode` 2（同时 ffmpeg 2 个），`mail` 1（启用）；worker 通过事务抢锁（`status=running, locked_at=now, attempts+1`），心跳/超时回收 `running` 超过 job timeout 的记录回 pending 并累计重试。
- **Job 语义映射表**：

| 原 Job | Go job_type / 关键 payload | 重试/超时/队列 |
| --- | --- | --- |
| DownloadVideoJob / DownloadAudioJob | `download_video` `{video_part_id, download_queue_id}` / `download_audio` `{video_id, download_queue_id}` | attempts1 / timeout3600s / `default`；失败回写 `download_queue` |
| DownloadCommentsJob | `download_comments` `{video_id, limit?, sleep, queue_name}` | 3 次 `[60,300,600]` / 1800s / `comments` 或 `comments-batch` 或 `fast` |
| DownloadDanmakuJob | `download_danmaku` `{video_part_id, delay_seconds?}` | 3 次 `[60,300,600]` / `slow`（或 `fast` 覆盖）；保留 lock key |
| DownloadVideoTagsJob | `download_video_tags` `{video_id}` | 3 次 / `default` |
| PullVideoInfoJob | `pull_video_info` `{bvid}` | 3 次 / 120s / `default` 或 `fast` |
| TranscodeVideoJob | `transcode_video` `{video_part_id, mode}` | 1 次 / 3600s / `transcode`；锁改 DB/进程锁 + 目标存在跳过 |
| UpdateFavListJob / UpdateFavVideosJob / UpdateSubscriptionJob | `update_fav_list` / `update_fav_videos` `{fav,page}` / `update_subscription` `{subscription_id,pull_all}` | tries3 / timeout600 / backoff `[60,120]`（FavList 无 backoff）/ `default` |
| FixInvalidFavVideosJob | `fix_invalid_fav_videos` `{fav,page}` | 3 次 / 600s / `default` |
| DownloadCoverImageJob | `download_cover_image` `{url,type,model_type,model_id}` | 3 次 `[60,300,600]` / `default`；成功后 debounce 2s 重建 |
| RebuildVideosCacheJob | `rebuild_videos_cache` `{}` | 1 次 / `fast`（`go_jobs` 延迟 2s） |
| OptimizeImagesJob | `optimize_images` `{type,model_id}` | 3 次 / 120s / `slow` |
| ScanCheckVideoLocalFileJob | `scan_video_local_file` `{video_part_id, download}` | 2 次 / 1800s / `slow` |
| TriggerProcessDownloadQueueJob | `trigger_process_download_queue` `{}` | 1 次 / `fast`，delay 1s；5s 锁防并发 |
| SendCookieExpiredMessageJob / SendVideoFreezeMessageJob / SendMailNotificationJob | `notify_cookie_expired` / `notify_video_frozen` `{video}` / `send_mail` `{subject,body,to}` | 1/1/3 次 / `fast`/`fast`/`mail` |
| BilibiliSuspendResumeJob | `bilibili_suspend_resume` `{}` | 3 次 `[60,120]` / `default`，run_at +2h；清除熔断并唤醒等待任务 |

- **定时调度器**：Go 内部每分钟（或计算下一分钟边界）从 `scheduled_tasks` 读取动态 cron，将到点任务转换成 `go_jobs`（或直接执行短维护命令），再接 `withoutOverlapping` 等价锁；短任务（统计/日志瘦身/DB 维护/清理）可在 scheduler goroutine 执行，长任务/需并发投递的按原命令语义生成任务。
- **Redis 依赖替换**：当前锁/去重/缓存/队列依赖 Redis。Go 单二进制若去掉 Redis，必须为每个用途提供 SQLite 表或进程内锁：`fav_synced_pages`、`favorite_video_saving`、`subscription:lock:*`、`danmaku_downloading:*`、`locking:transcode:*`、`locking:update_all_videos_cache`、`video_list:rebuild_scheduled`、`process_download_queue:trigger`、`job_duplicate_check:*`、`cookie:expired:notification:sent`、`bilibili:suspend`、`video_list:v2`/`fav_videos:*`/`sub_videos:*`、`danmaku:conv:*`、`stat_*`、`sso.oidc.endpoints`、限流计数。建议统一为 `go_cache`/`go_locks` 表或保留可选 Redis（若与原部署并行迁移需兼容原 Redis key）。
- **Go 运行方式（已确认）**：Go 单二进制不使用 supervisord（原 PHP 容器的 `entrypoint.sh` 仍 exec supervisord 是历史实现；仓库本身也无 `/etc/supervisord.conf`），由进程内 scheduler + Worker Pool 承担；原 `mail` 队列 Worker 启用（并发 1）。

---

## 2. 动态定时调度规范（`settings.scheduled_tasks`）

### 2.1 JSON Schema、默认值与解析规则

- 配置键：`scheduled_tasks`（`SettingKey::SCHEDULED_TASKS`）；`Setting.value` JSON 对象；默认 `[]`（空对象/空数组），表示全部任务使用注册表默认值。
- 结构（保存校验见 `SettingsController.php:181-185`）：
```json
{
  "<task_key>": {
    "enabled": true,
    "frequency": "everyTenMinutes",
    "time": "04:00"
  }
}
```
校验规则：
- `scheduled_tasks`：`nullable|array`；
- `scheduled_tasks.*.enabled`：`nullable|boolean`；
- `scheduled_tasks.*.frequency`：`nullable|string|in:everyMinute,everyFiveMinutes,everyTenMinutes,everyThirtyMinutes,hourly,daily,weekly`；
- `scheduled_tasks.*.time`：`nullable|date_format:H:i`；
- 控制器未对任务 key 做白名单校验（未知 key 会被保存但 `ScheduleConfigService::TASKS` 不使用）。

`ScheduleConfigService::task($key)`（`ScheduleConfigService.php:120-139`）解析规则：
- 默认值：若 key 不在 `TASKS`，默认 `default_frequency='daily', default_time='00:00'`；
- 读取 `settings.scheduled_tasks`；若读取抛异常（引导期/DB 未就绪）按空数组；
- `enabled`：配置中存在该键则 `(bool)$cfg['enabled']`，否则 `true`；
- `frequency`：配置值在 `FREQUENCIES` keys 内才采用，否则回落该任务 `default_frequency`；
- `time`：必须匹配 `/^([01]\d|2[0-3]):[0-5]\d$/` 才采用，否则回落 `default_time`（若 `default_time` 为空则 `00:00`）；
- `isEnabled()` = `task()['enabled']`；
- `cron($key)`：取 `FREQUENCIES[frequency]`，将 `{time}` 替换为 `timeToCron($time)`：`HH:MM` → `((int)$minute).' '.((int)$hour)`；
- `apply(Event,$key)`：设置事件名 `$key` 与动态 cron；
- `describe()`：返回 `[{key,name,description,default:{frequency,time},current:{enabled,frequency,time}}]`（`GET /api/system/scheduled-tasks` 直接输出 `frequencies` + `tasks`）。

### 2.2 频率枚举 → Cron 精确映射

`ScheduleConfigService::FREQUENCIES`（`ScheduleConfigService.php:23-31`）：

| 频率枚举 | Cron 表达式 | 说明 |
| --- | --- | --- |
| `everyMinute` | `* * * * *` | 每分钟 |
| `everyFiveMinutes` | `*/5 * * * *` | 每 5 分钟 |
| `everyTenMinutes` | `*/10 * * * *` | 每 10 分钟 |
| `everyThirtyMinutes` | `*/30 * * * *` | 每 30 分钟 |
| `hourly` | `0 * * * *` | 每小时整点 |
| `daily` | `{time} * * *` | 每天 HH:MM；`{time}` 为 `minute hour` |
| `weekly` | `{time} * * 0` | 每周日 HH:MM（`0`=Sunday） |

示例：`daily` + `04:00` → `0 4 * * *`；`weekly` + `05:45` → `45 5 * * 0`。

### 2.3 全部任务注册表（18 项）与执行语义

`ScheduleConfigService::TASKS`（`ScheduleConfigService.php:38-111`）+ `routes/console.php`：

| 任务键 | 名称 | 默认频率/时间 | 执行动作 | 运行时闸门/防重叠 |
| --- | --- | --- | --- | --- |
| `update_fav` | 收藏夹同步 | everyTenMinutes / — | `Artisan::call('app:sync-media',['--fav-list'=>true])` | `favorite_sync_enabled == 'on'`；`withoutOverlapping()` |
| `update_fav_videos` | 收藏视频增量更新 | everyTenMinutes / — | 若 `Video::count()==0` → 全量 `--fav-videos`；若当前小时 `04` → return；否则 `--fav-videos --fav-page=1` | `favorite_sync_enabled == 'on'`；`withoutOverlapping()` |
| `update_fav_videos_all` | 收藏视频全量同步 | daily / 04:00 | `app:sync-media --fav-videos` 全部分页 | `favorite_sync_enabled == 'on'`；`withoutOverlapping()` |
| `fix_invalid_fav_videos` | 失效视频修复 | daily / 04:00 | `app:sync-media --fix-invalid` | 无额外设置闸门；`withoutOverlapping()` |
| `comments_download` | 评论批量下载 | daily / 03:00 | 读 `comment_download_config` 组装参数并 `Artisan::call('app:download-all-comments',$args)`（见 03 §2.1） | 无额外设置闸门；**无 `withoutOverlapping()`** |
| `video_stats` | 播放量更新 | daily / 05:00 | `app:update-video-stats --auto-update --percent=3 --sleep=5` | `withoutOverlapping()` |
| `update_subscription` | 订阅更新 | everyTenMinutes / — | `app:sync-media --subscriptions` | `withoutOverlapping()`；不检查 `favorite_sync_enabled` |
| `download_queue` | 下载队列处理 | everyMinute / — | `app:process-download-queue` | `withoutOverlapping()` |
| `human_readable_names` | 可读文件名 | daily / 06:00 | `app:make-human-readable-names` | `human_readable_name_enabled == 'on'`；`withoutOverlapping()` |
| `cover_scan` | 封面扫描 | hourly / — | `app:scan-cover-image --target=favorite` | 无 `withoutOverlapping()` |
| `no_parts_valid` | 无效视频清理 | hourly / — | `app:update-no-parts-valid-video` | 无 `withoutOverlapping()` |
| `freeze_fix` | 冻结状态修复 | daily / 00:00 | `app:fix-freeze-status` | `withoutOverlapping()` |
| `system_stats` | 系统统计 | daily / 06:00 | `app:calculate-system-stats` | `withoutOverlapping()` |
| `rotate_system_logs` | 日志瘦身 | daily / 03:30 | 若 `storage/logs/laravel.log` 存在且 > `52428800` bytes（50MB）：`exec("tail -n 5000 ... > .tmp && mv .tmp ...")`，随后 `Log::info` | 无 `withoutOverlapping()` |
| `database_analyze` | 数据库统计更新 | daily / 03:40 | `app:database-maintenance --analyze` | `withoutOverlapping()` |
| `database_vacuum` | 数据库空间回收 | weekly / 05:45 | `app:database-maintenance --vacuum` | `withoutOverlapping()` |
| `horizon_snapshot` | 队列监控快照 | everyMinute / — | `horizon:snapshot` | 无 `withoutOverlapping()` |
| `stats_send` | 使用统计上报 | daily / 00:00 | `stats:send`（内部再检查 `usage_analytics_enabled == 'on'`） | 无 `withoutOverlapping()` |

**`$taskGate` 运行时闸门**（`routes/console.php:18-25`）：每个 `Schedule::call` 外层包 `$taskGate($key,...)`，执行时再调用 `ScheduleConfigService::isEnabled($key)`；`enabled=false` 时直接 return（即使 cron 命中）。这是双重闸门：调度器按 `apply()` 的 cron 触发 + 闭包检查 `enabled`。

### 2.4 修改设置后的热重载与 Go 实现

- Laravel 的 `schedule:run` 每分钟重新加载 `routes/console.php`，`ScheduleConfigService` 读取数据库配置并生成新 cron；因此修改 `scheduled_tasks` 后**约 1 分钟内生效，无需重启容器**（代码注释与设计一致）。
- 没有 `schedule:clear-cache` 依赖；`withoutOverlapping()` 的互斥锁由 Laravel 缓存锁（Redis）在任务执行期间持有，默认过期时间按 schedule 事件默认 1440 分钟/或任务执行时间，防止同一任务重叠。
- Go 侧实现要求：
  - 用每 10–60 秒 tick 的 scheduler 读取 `settings.scheduled_tasks`，按上述 cron 映射解析（支持 5 字段 cron 或直接按频率/时间计算），到点且 `enabled` 时执行；
  - 保留任务级闸门（`favorite_sync_enabled`、`human_readable_name_enabled`、`usage_analytics_enabled`）；
  - 对原带 `withoutOverlapping()` 的任务实现 DB/内存锁（例如 `go_locks` key `schedule:{task_key}`，带 owner + 过期时间），原无锁的任务不要擅自加锁（如 `comments_download`、`cover_scan`、`no_parts_valid`、`rotate_system_logs`、`stats_send`、`horizon_snapshot`）除非产品确认；
  - 配置非法值（未知 frequency/time/非 bool）必须按原规则回落默认值，而不是报错中断调度；
  - `comments_download` 的参数组装按 Go 已确认决策“统一默认值”：配置先与 API 预设合并（缺省 `incremental=20/auto_update=true/percent=3`），未保存时传 `--incremental=20`；`incremental=0/空` 时轮询传 null 走自适应（详见规则 03 §2.2）。

---

## 3. CLI 运维命令清单（Go 需保留语义）

> 全部位于 `app/Console/Commands/`（含 Legacy）；`php artisan list` 会显示。Go 单二进制可用子命令/HTTP 运维工具箱等价实现，但业务参数、跳过条件与防刷屏/防风控行为需保持一致。

| 命令 | 关键参数 | 行为、跳过与防风控规则 | 源码 |
| --- | --- | --- | --- |
| `app:sync-media` | `--fav-list`,`--fav-videos`,`--fav=`,`--fav-page=`,`--subscriptions`,`--subscription=`,`--pull-all`,`--video-parts`,`--video-id=`,`--download`,`--fix-invalid` | 至少一个动作否则 FAILURE；`--fav-videos` 按收藏夹 `media_count/pageSize` 派发每页 `UpdateFavVideosJob`（可 `--fav-page` 单页）；`--subscriptions` 全部/单订阅 `UpdateSubscriptionJob`；`--download` 遍历 `VideoPart` 调 `CheckVideoPartFileToDownloadAction($part,true)`（不检查 `--video-id` 的软删? 仅 video_parts.video_id）；`--fix-invalid` 派发 `FixInvalidFavVideosJob` | `SyncMedia.php:20-216` |
| `app:process-download-queue` | 无 | 见 §1.3；stuck 600s 重置；suspend 跳过；并发 `download_concurrency`；1% 清历史 | `ProcessDownloadQueue.php:15-100` |
| `app:download-all-comments` | `video_id?`,`--force`,`--incremental=`,`--limit=`,`--max-videos=`,`--sleep=3`,`--interval=`,`--auto-update`,`--percent=3`,`--status` | 见 03 §2.2；开关 `download_comments_enabled`（`?? 'on'` 严格）；仅 `invalid=0`；auto-update 按 `comments_updated_at asc` 抽 `max(50, total*percent%)`；传统轮询默认 3000；默认跳过已有评论（`whereDoesntHave('comments')`）；轮询类型 `comments-batch`、`sleep=0`、`interval` 默认 `max(1,intdiv(72000,totalJobs))`；非轮询 `comments-batch` 且 `sleep=$sleep` | `DownloadAllComments.php:24-213` |
| `app:danmaku-download` | `video_id?`,`--force`,`--status` | 指定 video_id 时不过滤 invalid/已下载；否则只 `invalid=0` 且非 force 仅 `danmaku_downloaded_at IS NULL`；`chunkById(100)` 派发 `DownloadDanmakuJob`（slow）；**不检查 `danmaku_download_enabled`** | `DanmakuDownload.php:17-112` |
| `app:download-tags` | `video_id?`,`--force`,`--max-videos=3000`,`--status` | 仅 `invalid=0`；非 force 仅 `whereNull('tags')`；未指定 video_id 时 `limit(maxVideos)`；派发 `DownloadVideoTagsJob`（default）；无休眠/无 412 熔断（见 01 风险） | `DownloadVideoTags.php:12-93` |
| `app:update-video-stats` | `video_id?`,`--force`,`--status`,`--auto-update`,`--percent=3`,`--sleep=5` | 仅 `invalid=0`；指定 id 单视频；auto-update：`limit=max(1,ceil(total*percent%))` 按 `updated_at asc`；默认修复 `view=0 OR duration=0`；force 全量；均以 `delay(index*sleep)` 错峰派发 `PullVideoInfoJob`（默认队列） | `UpdateVideoStats.php:11-153` |
| `app:transcode-all` | `video_id?`,`--force`,`--hwaccel=cpu`,`--status` | 先查 `transcode_video_enabled`，非 `on` 跳过；查 `video_download_path NOT NULL`（可指定 video_id）；非 force 追加 `mobile_download_path IS NULL`；`--status` 统计；模式：`--hwaccel` 默认 cpu（实际忽略 transcode_config.hwaccel，仅显式 `auto` 才读配置/探测）；每 part `TranscodeVideoJob($part,$mode)` 到 transcode | `TranscodeAllVideos.php:16-154` |
| `app:make-human-readable-names` | 无 | 全量重建 `medias` 硬链接目录（删除所有一级子目录）；不检查 `human_readable_name_enabled`；需 `HUMAN_READABLE_DIR` 存在否则异常 | `MakeHumanReadableNames.php`、`HumanReadableNameService.php` |
| `app:scan-cover-image` | `--target=favorite\|subscription\|video\|upper`、`--id=` | 按目标全表/指定 id 扫描，派发 `DownloadCoverImageJob`（空 cover 跳过 warning）；`up` 类型订阅传 `avatar`，其余订阅 `video`；target 缺失/非法报错 | `ScanCoverImage.php:18-93` |
| `app:scan-video-file` | `--video-id=`,`--force`,`--download` | 指定 video_id 查分P；否则默认只查 `video_download_path IS NULL`（`--force` 不限）；`chunk(100)` 派发 `ScanCheckVideoLocalFileJob($partId,$download)`（slow） | `ScanVideoFile.php:15-54` |
| `app:sync-mobile-videos` | 无 | 扫描 `video_download_path NOT NULL && mobile_download_path IS NULL`；推算 `_mobile.mp4`；文件存在则回填 `mobile_download_path`（saveQuietly）；不转码 | `SyncMobileVideos.php:11-51` |
| `app:optimize-images` | 无 | 所有 Comment id 分 1000 派发 `OptimizeImagesJob('comment',id)`；所有 `covers.filename NOT LIKE '%.webp'` 派发 `('cover',id)`；均 `slow` | `OptimizeImages.php:12-54` |
| `app:fix-freeze-status` | 无 | 查 `frozen=1 && invalid=1` 且下载数=0 的视频，重算 `video_parts.video_downloaded_at`/`audio_parts.audio_downloaded_at` 计数与 frozen；最后 `RebuildVideosCacheJob` 延迟 2s `fast` | `FixFreezeStatus.php:21-56` |
| `app:update-no-parts-valid-video` | `--id=`,`--force` | 查无 `video_parts`、`video_downloaded_num=0`、`frozen=0`、`invalid=0` 的视频；默认 24h Redis 缓存 `update-no-parts-valid-video:{id}` 跳过（`--force` 绕过）；若收藏夹全部被 `fav_exclude` 排除则跳过；执行 `UpdateVideoPartsAction` | `UpdateNoPartsValidVideo.php:18-81` |

| `app:download-diagnose` | `--prune-invalid`,`--reset-stale`,`--stale-hours=6` | 默认只读报告：失效视频遗留分P/有效待下载/滞留 running/失效队列残留；`--prune-invalid` 将失效视频的 pending/running video 队列行置 cancelled（不删数据）；`--reset-stale` 把 running 超过 stale-hours 置 pending | `DownloadDiagnose.php:24-89` |
| `app:calculate-system-stats` | 无 | 全量写缓存（见 §4.1）；`du -sb` 统计 `videos`/`images`；`PRAGMA page_count*page_size` | `CalculateSystemStats.php:18-84` |
| `app:database-maintenance` | `--init`,`--analyze`,`--vacuum` | 非 SQLite 跳过；`--init`: WAL/busy_timeout=5000/synchronous NORMAL/foreign_keys ON；`--analyze`: `PRAGMA optimize`；`--vacuum`: `wal_checkpoint(TRUNCATE)` + `VACUUM` + `ANALYZE`（VACUUM 阻塞写） | `DatabaseMaintenance.php:22-139` |
| `app:split-comments-db` | `--status`,`--execute`,`--rollback`,`--chunk=20000`,`--force` | 见 03 §1.1-1.4；`--execute` 复制+增量补偿+校验+写 marker；`--rollback` 仅删 marker（旧表被 drop 时默认阻止，`--force` 强制） | `SplitCommentsDb.php:27-481` |
| `app:archive-legacy-comments` | `--status`,`--execute`,`--drop`,`--archive=`,`--restore`,`--from=`,`--chunk=20000` | 见 03 §1.3；必须拆分激活+两侧行数一致才能归档；`--drop` 才删旧表+VACUUM；`--restore` 从归档恢复 | `ArchiveLegacyComments.php:25-260` |
| `app:comments-backfill-users` | `--batch=500` | 见 03 §2.5；只加不删；keyset mid 游标；`INSERT OR IGNORE` | `CommentsBackfillUsers.php:26-95` |
| `app:comments-reclaim-space` | `--chunk=1000`,`--vacuum` | 见 03 §2.5；先回填；清空行内 uname/avatar（仅 comment_users 已存在）；压缩可解析表情映射；可选 `--vacuum` | `CommentsReclaimSpace.php:24-104` |
| `app:cleanup-orphan-data` | `--force` | 默认只报告：软删视频、真孤儿评论/分P/音频/收藏夹关联/订阅关联/遗留弹幕；`--force` 才清理：`purgeVideoData` + `forceDelete` 软删视频，删除孤儿行；拆分激活时评论 orphan 查询存在跨库风险 | `CleanupOrphanData.php:28-104` |
| `app:danmaku-migrate-to-files` | `--cid=`,`--limit=0`,`--dry-run` | 见 03 §3.2；先写文件校验后清该 cid 的 `danmaku` 行 | `DanmakuMigrateToFiles.php:24-112` |
| `app:password-login` | `--set=`,`--rotate` | 查看/设置/轮换 `password_login` 访问密码（至少 8 位，禁用换行；文件 0600 原子写）；未开启功能时提示入口不可用 | `PasswordLoginCommand.php:17-59`、`PasswordLoginService.php` |
| `app:sso-local-password` | `--rotate` | 查看/轮换 SSO 降级本地登录密码（`sso-local-password.txt`，0600）；入口 `/auth/local?local=true` | `SsoLocalPassword.php:16-36`、`LocalLoginService.php` |
| `app:api-key` | `--set=`,`--rotate` | 查看/设置/轮换 API Key（至少 16 位，文件 0600；`X-API-Key`）；仅 Cookie 接口使用 | `ApiKeyCommand.php:16-57`、`ApiKeyService.php` |
| `stats:send` | 无 | `usage_analytics_enabled == 'on'` 才上报；否则打印跳过；上报 `UsageStatisticsService`（Umami endpoint `https://api-gateway.umami.dev/api/send`，需 `WEBSITE_ID` 非空，匿名 ID cache 1 年） | `SendUsageStatistics.php:8-33`、`UsageStatisticsService.php` |
| `scheduled-rate-limit:status`（Legacy） | `--reset=`,`--list` | 旧版限流状态查看/重置（残留在 `app/Console/Commands/Legacy/`）；Go 新调度不需要保留兼容（除非有运维依赖） | `Legacy/ScheduledRateLimitStatusCommand.php` |
| `Legacy/UpgradeRedisToSqlite` | 旧版 Redis→SQLite 升级命令 | 历史迁移工具，Go 重构不需复刻；仅作为数据兼容背景 | `Legacy/UpgradeRedisToSqlite.php` |

**Go 必须保留的重点运维能力**（按产品优先级）：
1. 全量/增量评论下载（`download-all-comments`）与状态统计；
2. 全量转码（`transcode-all`）、移动端副本同步（`sync-mobile-videos`）；
3. 弹幕全量下载/迁移（`danmaku-download`/`danmaku-migrate-to-files`）；
4. 统计校准（`calculate-system-stats`）、DB 维护（analyze/vacuum）；
5. 收藏夹/订阅/视频分 P 同步（`sync-media`）；
6. 评论拆分/归档/回填/瘦身、孤儿清理；
7. 可读文件名（Emby 硬链接）；
8. 认证/密钥管理（password-login/sso-local-password/api-key）；
9. 诊断（download-diagnose）与封面/标签/播放量补齐。

---

## 4. 监控、日志、维护工具箱、通知与 Authentik OIDC

### 4.1 `/api/system/info` 统计指标与缓存口径

`SystemService::getSystemInfo()`（`SystemService.php:12-86`）返回字段：

| 字段 | 取值公式/来源 | 缓存/更新方式 |
| --- | --- | --- |
| `app_version` | `config('app.version')`（`APP_VERSION`，默认 `1.0.0`） | 配置 |
| `php_version` | `phpversion()`（Web SAPI 版本） | 实时 |
| `php_sapi` | `php_sapi_name()` | 实时 |
| `php_cli_version` | `PHP_VERSION` | 实时 |
| `laravel_version` | `app()->version()` | 实时 |
| `database_version` | `DB::connection()->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION)` | 实时 |
| `timezone` | `config('app.timezone')`（默认 `Asia/Shanghai`） | 配置 |
| `time_now` | `Carbon::now()->toDateTimeString()` | 实时 |
| `database_usage.favorite_lists` | `Cache::get('stat_favorite_lists',0)` | `CalculateSystemStats` 全量 `FavoriteList::count()`；`FavoriteList::created/deleted` 增量 |
| `database_usage.videos` | `Cache::get('stat_videos',0)` | 全量 `Video::count()`（SoftDeletes 排除软删）；`Video::created/deleted` 增量（软删也触发 deleted；restore 不触发 created） |
| `database_usage.video_parts` | `Cache::get('stat_video_parts',0)` | 全量 `VideoPart::count()`；`VideoPart::created/deleted` 增量 |
| `database_usage.danmaku` | `Cache::get('stat_danmaku',0)` | 全量 `Danmaku::count() + DanmakuFileStore::totalFileCount()`；`Danmaku::created/deleted` 增量；`DanmakuFile` 变更不触发 |
| `database_usage.comments` | `Cache::get('stat_comments',0)` | 全量 `Comment::count()`（拆分激活走 comments.sqlite）；`Comment::created/deleted` 增量；批量 upsert/delete 不触发 |
| `database_usage.emotes` | `Cache::get('stat_emotes',0)` | 全量 `Emote::count()`；`Emote::created/deleted` 增量；`firstOrCreate` 触发 created |
| `database_usage.db_size` | `formatBytes(liveDatabaseSize())`：实时 `PRAGMA page_count * page_size`（默认主库 `sqlite`）；失败回退 `database_path('database.sqlite')` 文件大小或 `Cache::get('stat_db_size',0)` | 每请求实时；**不含 comments.sqlite 与 WAL/SHM 体积** |
| `media_usage.videos_size` | `formatBytes(Cache::get('stat_videos_size',0))` | `CalculateSystemStats`：`du -sb storage/app/public/videos`；下载视频/音频成功后 `Cache::increment('stat_videos_size', filesize)`；手工删文件不递减 |
| `media_usage.images_size` | `formatBytes(Cache::get('stat_images_size',0))` | `CalculateSystemStats`：`du -sb storage/app/public/images`（不含 comments/avatars/emotes）；`DownloadImageService`/`CommentImageService` 写入后按字节增量 `inc`；重建统计后回退为仅 images 目录 |

- `formatBytes($bytes,$precision=2)`（`SystemService.php:77-86`）：单位 `['B','KB','MB','GB','TB','PB']`，`pow = min(floor(log(bytes)/log(1024)), 5)`（bytes=0 时 pow=0），`bytes /= 1 << (10*pow)`，`round(bytes,2).' '.unit`；浮点转字符串会去掉末尾零（如 `"0 B"`、`"1.5 KB"`、`"2.34 GB"`）。
- `CalculateSystemStats::getDatabaseSize()`：SQLite `PRAGMA page_count*page_size`，失败回退 `database_path('database.sqlite')` 文件大小；`getMediaSizeBytes($directory)`：`storage/app/public/{directory}` 存在则 `exec('du -sb {escaped}')` 取第一列 int，失败/不存在返回 0。
- `AppServiceProvider::boot()`（`AppServiceProvider.php:74-91`）增量回调仅覆盖 6 类模型 created/deleted：`Video, VideoPart, Danmaku, Comment, Emote, FavoriteList`；无 `restored`、无 `DanmakuFile`、无批量 SQL 事件；缓存可能漂移，需 `app:calculate-system-stats` 校准。
- `GET /api/system/info` 直接返回上述数组；`GET /api/system/media-usage` 当前坏路由（`SystemService::getMediaUsage()` 不存在，见 `api_contract.md` §7）；**Go 决策（已确认）：移除该路由，不实现**。

### 4.2 实时日志、队列统计、维护工具箱

**日志读取 `GET /api/system/logs`**（`SystemController.php:24-45`）：
- `type = query('type','laravel')`；仅支持：
  - `laravel` → `storage_path('logs/laravel.log')`；
  - `supervisor` → `/var/log/supervisord.log`；
  - 其他未知 type → `$logFile=null`；
- 文件不存在/未知 type → HTTP 200 `{data:"No logs found for [{$type}] at path: {$logFile}"}`（`$logFile` 为 null 时拼空串）；
- 文件存在 → `exec('tail -n 1000 '.escapeshellarg($logFile), $output)`，返回 `{data: implode("\n",$output)}`；不做格式解析/过滤/脱敏。
- 日志瘦身定时任务 `rotate_system_logs`（`routes/console.php:204-223`）：`laravel.log` 存在且 `filesize > 52428800`（50MB）时，`tail -n 5000` 写临时文件再 `mv` 覆盖，并 `Log::info('系统日志文件已成功瘦身...')`。

**清空日志 `POST /api/system/logs/clear`**（`SystemController.php:50-70`）：
- `type` 默认 `laravel`，路径同上；
- 未知/文件不存在 → HTTP **404** `{success:false,message:'日志文件不存在'}`；
- 存在 → `file_put_contents($logFile,'')` 截断；成功 HTTP 200 `{success:true,message:'日志已清空'}`；异常 HTTP 500 `{success:false,message:'清空失败: ...'}`。

**队列积压 `GET /api/system/queue-stats`**（`SystemController.php:76-129`）：
- query `queue` 默认 `default`，无校验；
- Redis 连接 `app('queue')->connection('redis')->getRedis()->connection()`；`queueKey='queues:'.$queueName`；
- `LLEN` 得 `queue_total`；`LRANGE 0 499` 取样（最多 500）；每条 `json_decode` 取 `payload['displayName'] ?? 'Unknown'`，按 `\` 分割取最后一段作为 `name`（带动态标题的 displayName 会成为完整独立 name）；按 count 降序；
- 返回 `{data:[{name,count}], queue_total, sampled}`；异常 HTTP 500 `{error: message}`。

**维护元数据 `GET /api/system/maintenance/metadata`**（`SystemController.php:139-183`）：
- `favs = FavoriteList::all()` → `{id, name: title ?? name ?? 'Unknown'}`；
- `subs = Subscription::all()` → `{id, name: name ?? title ?? 'Unknown'}`；
- `queues`：固定基础 `['default','fast','slow','comments','comments-batch','transcode']` + `config('horizon.environments')` 与 `config('horizon.defaults')` 各 supervisor 的 `queue`（数组/逗号字符串拆分）合并去重（当前额外得到 `bilibili-rate-limit`）；
- 成功 `{success:true,data:{favs,subs,queues}}`；异常 HTTP500 `{success:false,message}`。

**运维工具箱 `POST /api/system/maintenance/run-command`**（`SystemController.php:188-322`）：
- `set_time_limit(0)`；同步执行 `Artisan::call`（不是异步入队，可能长请求超时）；未知 command → HTTP400 `{success:false,message:'未知命令'}`；异常 → HTTP500 `{success:false,message:'执行失败: ...'}`；成功 → HTTP200 `{success:true,message:'命令 [x] 触发成功，请查看日志关注进度。'}`；
- 命令映射（完整）：
  - `sync-fav-list` → `app:sync-media --fav-list`
  - `sync-target` → `type==='fav'` 用 `--fav-videos`，否则 `--subscriptions`；`favId` → `--fav`；`page1` 布尔 → `--fav-page=1`
  - `sync-all-favs` → `app:sync-media --fav-videos`
  - `sync-all-subs` → `app:sync-media --subscriptions`
  - `scan-cover` → `app:scan-cover-image --target=<input target>`
  - `make-readable` → `app:make-human-readable-names`
  - `transcode-all` → `app:transcode-all`
  - `download-comments` → `app:download-all-comments`
  - `download-tags` → `app:download-tags`
  - `download-danmaku` → `app:danmaku-download`
  - `update-stats` → `app:update-video-stats`
  - `clear-queue`：`queue==='all'` → `Artisan::call('queue:flush')`（清空 failed jobs，不清 pending）；否则队列名必须匹配 `/^[a-zA-Z0-9_-]+$/`，否则抛异常；通过后 `exec("php {artisan} horizon:clear --queue={escapeshellarg($queue)}")`（production 非交互可能被确认取消，源码未加 `--force`）
  - `calc-stats` → `app:calculate-system-stats`
  - `danmaku-migrate` → `app:danmaku-migrate-to-files --limit=(int)input('limit',200)`
  - `comments-backfill` → `app:comments-backfill-users`
  - `comments-reclaim` → `app:comments-reclaim-space --vacuum=(bool)input('vacuum')`
  - `db-vacuum` → `app:database-maintenance --vacuum`
  - `cleanup-orphans` → `app:cleanup-orphan-data --force=(bool)input('force')`

### 4.3 Telegram 与邮件通知（触发事件与配置）

#### 4.3.1 Telegram（`telegram_*`）

配置键与默认（`SettingsController.php:31-34,57-60,176-179`、`TelegramBotService.php:167-204`）：
- `telegram_bot_api_url`：默认 `''` → 服务回落 `https://api.telegram.org`；
- `telegram_bot_enabled`：`"on"|"off"` 默认 `off`；
- `telegram_bot_token`、`telegram_chat_id`：启用时必填；服务读取 settings（`TelegramBotService::getBotToken/getChatId`）；
- 发送接口：`POST {botUrl}/bot{token}/sendMessage`，表单 `chat_id,text,parse_mode=HTML`（`disable_notification` 可选）；`Http::timeout(10)`；返回 `{ok:true}` 记成功日志，失败记 error 并返回 false；`sendMarkdownMessage` 同接口 `parse_mode=MarkdownV2`；`testConnection` 先 GET `getMe`，成功后 POST `sendMessage` 测试消息并返回 `sendResponse->successful()`（`TelegramBotService.php:25-160,255-300`）。

触发事件：
1. **Cookie 过期**：B 站响应 JSON `code === -101`（`BilibiliClient` 响应中间件）→ `CookieControlService::checkAndNotifyCookieExpired()`：
   - Redis key `cookie:expired:notification:sent` 存在则跳过；否则 `dispatch(new SendCookieExpiredMessageJob())`（`fast` 队列），随后 `Redis::setex(key,86400,1)`（24h 防重复）；
   - Job 构造 HTML 文案（`🤖 Mybili Notification / ⚠️ Cookie Expired / Time: now()`）并 `sendHtmlMessage`（服务内部检查 `telegram_bot_enabled`，未开启返回 false）。
2. **视频分 P 下载完成**：`VideoPartDownloaded` 事件 → `SendVideoDownloadedMessage`（`ShouldQueue`，`$queue='fast'`，`Silenced`）：
   - 取 `videoPart->video`，`VideoService::getVideoPartFileSize()`，`format_file_size`、`format_duration($videoPart->duration)`；构造 HTML（`Video Download Completed / Title / Part / Duration / File Size / Source`），`sendHtmlMessage`；
   - 未开启 Telegram 时仍会执行 listener/job，仅发送返回 false。
3. **视频冻结**：`VideoUpdated` → `SendVideoFreezeMessage`（同步监听；源码判断 `isset($event->oldVideo['freeze']) && isset($event->newVideo['freeze'])` 且 `old=false,new=true`；但模型/SQLite 字段名为 **`frozen`**，`freeze` 键通常不存在，因此此监听实际几乎不会触发）。**Go 决策（已确认修复）：监听判断改为 `frozen`（`old=false && new=true`）**；触发则执行 `SendVideoFreezeMessageJob` 等价逻辑（汇总分 P 文件大小/时长并发送“Video Frozen”HTML，`fast` 队列）。
4. `SendVideoFreezeMessageJob`/`SendCookieExpiredMessageJob`/`SendVideoDownloadedMessage` 都通过 `TelegramBotServiceInterface` 单例；服务内部 `isEnabled()` 读取 `settings.telegram_bot_enabled == 'on'`（`==` 非严格）。

#### 4.3.2 邮件（`mail_config`）

配置（`SettingsController.php:79-89,203-212`、`MailService.php:23-104`）：
- `mail_config` JSON：`host`(默认 `''`), `port`(默认 465), `username`, `password`, `encryption`(默认 `ssl`；校验 `in:,ssl,tls,starttls`), `from_address`(校验 email), `from_name`(默认 `mybili`), `to`；
- `MailService::config()` fallback 同上；`configured()` = `host !== '' && to !== ''`；
- `sendNow($subject,$body,$to=null)`：未配置抛 `RuntimeException('邮件推送未配置：请填写 SMTP 服务器与收件人')`；否则运行时写 `mail.default=smtp`、`mail.mailers.smtp.{host,port,encryption,username,password}`（空 encryption → null），`Mail::to($to ?: to)->send(new GenericNotificationMail($subject,$body,$fromAddress ?: null,$fromName))`；
- `queue($subject,$body,$to=null)`：未配置记 `[邮件推送] 未配置 SMTP，跳过发送`；已配置 `SendMailNotificationJob::dispatch($subject,$body,$to)`（`mail` 队列，tries3，backoff `[10,60]`；失败记 `[邮件推送] 发送最终失败（已耗尽重试）` 进 failed_jobs）；
- `POST /api/settings/test-mail`：同步 `sendNow('mybili 邮件推送测试', ...)`；成功 `{code:0,message:'测试邮件已发送，请检查收件箱'}`；异常 HTTP200 `{code:1,message:'发送失败：...'}`；
- **触发事件（PHP 现状）**：当前源码中未发现生产路径调用 `MailService::queue()`（仅测试文件 `MailPushTest` 调用），也无其他监听器自动发邮件；`SendMailNotificationJob` 的 `mail` 队列在 `config/horizon.php` 无 supervisor。
- **Go 决策（已确认启用）**：提供 `mail` 队列 Worker（并发 1）；统一邮件发送入口 `MailService::sendNow/queue` 对应 Go 服务；`mail_config` 已配置（`host` 与 `to` 非空）时，将现有通知事件（Cookie 过期、视频分 P 下载完成、视频冻结（按 `frozen` 修正））同时投递邮件通知；`test-mail` 仍同步发送；未配置则记日志跳过、不报错。

### 4.4 Authentik OIDC、密码登录、隐藏本地登录与 API Key

#### 4.4.1 门禁矩阵（`EnsureSsoAuthenticated`）

`app/Http/Middleware/EnsureSsoAuthenticated.php:27-89`（`api` 与 `web` 均挂载；`sso_ticket` 在 `EncryptCookies` 例外）：

| 条件 | 行为 |
| --- | --- |
| `SSO_ENABLED=false && PASSWORD_LOGIN_ENABLED=false` | 直接 `next`（完全放行） |
| 路径以 `auth/` 开头 | 放行（SSO 流程/密码登录/本地登录） |
| 路径 `/` 或空 且 `?local=true` | 放行（隐藏本地登录页渲染；其他路径同参数不绕过） |
| 路径以 `api/cookie` 开头且有效 API Key | 放行（仅此路径组接受 API Key） |
| `sso_ticket` 验签通过且未过期；若 `sub==='password'` 且 `PASSWORD_LOGIN_ENABLED=true` 额外比对 `pwd` 指纹（文件缺失/空指纹即拒绝） | 放行 |
| 未登录且 `expectsJson()` 或路径以 `api/` 开头 | HTTP 401 `{"message":"Unauthenticated.","sso_redirect":"<base>/auth/sso/redirect 或 <base>/auth/login","login_redirect":"<同 sso_redirect>"}`（SSO 开启时优先 SSO，即使同时开启密码登录） |
| 未登录访问页面 | 302 到 `SsoUrl::to('/auth/sso/redirect')`（SSO 开）或 `SsoUrl::to('/auth/login')`；session 写 `url.intended` 为 `scheme://host{base}{requestUri}` |
| `SSO_ENABLED` 为字符串 `off/no` 等 | `config('sso.php')` 用裸 `env()` + `(bool)` 强转，非空字符串会被视为 true；`PASSWORD_LOGIN_ENABLED` 用 `filter_var(...FILTER_VALIDATE_BOOLEAN)` |

`SsoTicket`（`SsoTicket.php:12-64`）：
- Cookie 名 `sso_ticket`；
- 格式 `base64(json{sub,name,email,exp[,pwd]}) + "." + HMAC-SHA256(payload, config('app.key'))`；`exp = time()+max(1,ttlHours)*3600`；`pwd` 仅密码票据携带；
- `verify()` 校验格式、HMAC（`hash_equals`）、`exp >= time()`；失败返回 null。

`SsoUrl`（`SsoUrl.php:18-46`）：
- `base()`：`SSO_ENABLED` 真 → `rtrim(config('sso.base_path'),'/')`；否则若 `PASSWORD_LOGIN_ENABLED` 真 → `rtrim(config('password_login.base_path'),'/')`；两者皆关 → `''`（避免内网根路径白屏）；
- `to($path)` = `base().'/'.ltrim($path,'/')`。

#### 4.4.2 Authentik OIDC 配置与流程

环境变量（`config/sso.php:25-49`）：

| 变量 | 默认 | 说明 |
| --- | --- | --- |
| `SSO_ENABLED` | `false`（裸 env，非 `filter_var`） | 总开关 |
| `SSO_ISSUER` | `''`；配置读取时 `rtrim` 后补 `/` | issuer，如 `https://host/authentik/application/o/mybili/` |
| `SSO_CLIENT_ID` | `''` | 缺失时 `/auth/sso/redirect` 返回 500 `SSO 未配置：缺少 SSO_CLIENT_ID` |
| `SSO_CLIENT_SECRET` | `''` | token 交换 |
| `SSO_REDIRECT_URI` | `''` | 完整回调地址（含子路径）；未配置时 `url('/auth/sso/callback')` |
| `SSO_BASE_PATH` | 从 `SSO_REDIRECT_URI` 路径剥掉 `/auth/sso/callback` 并 rtrim `/` 推导 | 子路径前缀（如 `/mybili`）；显式配置优先 |
| `SSO_POST_LOGOUT_REDIRECT_URI` | `''` | 登出回跳（可选） |
| `SSO_SCOPE` | `openid profile email` | authorize scope |
| `SSO_TICKET_TTL_HOURS` | `24` | 票据有效小时（本地应急也复用） |

**端点发现**（`SsoController::endpoints()`，`SsoController.php:33-71`）：
- `cache()->remember('sso.oidc.endpoints', 3600, closure)`；
- 先 GET `issuer . '.well-known/openid-configuration'`（`Http::timeout(5)`），成功且含 `authorization_endpoint` 时，与回退表 `array_merge($fallback, array_intersect_key($json,$fallback))`；失败/异常记 warning 并返回回退；
- 回退端点：`authorize => issuer.'authorize/'`、`token => issuer.'token/'`、`userinfo => issuer.'userinfo/'`、`end_session => issuer.'end_session/'`；
- `endpoint($name)` 用映射取对应 URL。

**流程端点**（`routes/web.php:8-10`，`SsoController.php:76-168`）：
1. `GET /auth/sso/redirect`（`redirect`）：
   - `SSO_CLIENT_ID === ''` → `abort(500,'SSO 未配置：缺少 SSO_CLIENT_ID')`；
   - 生成 `Str::random(32)` 的 `state`、`nonce`，写入 session `sso_state`/`sso_nonce`；
   - 302 到 `authorization_endpoint . '?' . http_build_query(['client_id'=>..., 'redirect_uri'=>redirectUri(), 'response_type'=>'code', 'scope'=>..., 'state'=>..., 'nonce'=>...])`；
   - 注意：SSO 路由无条件注册，不受 `SSO_ENABLED` 短路；`SSO_ENABLED=false` 且配了 Client ID 仍可走 redirect。
2. `GET /auth/sso/callback`（`callback`）：
   - 取 query `code`、`state`；任一为空或 `state !== session('sso_state')` → `abort(400,'SSO 回调校验失败（state/code 无效）')`；
   - `Http::asForm()->post(token_endpoint, ['grant_type'=>'authorization_code','code','redirect_uri'=>redirectUri(),'client_id','client_secret'])`；
   - 失败或无 `access_token` → `abort(502,'SSO 换取 token 失败：'.$body)`；
   - `Http::withToken(access_token)->get(userinfo_endpoint)`；失败或 user 无 `sub` → `abort(502,'SSO 获取用户信息失败')`；
   - 清除 `sso_state`/`sso_nonce`；`SsoTicket::make($user, ticket_ttl_hours)`；302 到 `redirect()->intended(SsoUrl::to('/'))`；设置 `sso_ticket` cookie：`ttl_hours*60` 分钟、`path='/'`、`domain=null`、`secure=true`、`httpOnly=false`、`raw=false`、`SameSite=Lax`；
   - `redirectUri()`：`config('sso.redirect_uri')` 非空用配置，否则 `url('/auth/sso/callback')`。
3. `GET /auth/sso/logout`（`logout`）：
   - 拼 `end_session_endpoint` + query：`client_id`；若配置了 `post_logout_redirect_uri` 则带上；空则过滤；
   - `redirect()->away($endSession)` + 清除 `sso_ticket` cookie（`expires=-1`、`secure=true`、`httpOnly=false`、`SameSite=Lax`）；不清 session。

**密码登录（`PASSWORD_LOGIN_ENABLED`）**（`config/password_login.php`、`PasswordLoginController.php`、`PasswordLoginService.php`）：
- 配置：`PASSWORD_LOGIN_ENABLED`（`filter_var` 兼容 true/1/yes）、`PASSWORD_LOGIN_FILE`（默认主库同目录 `password-login.txt`）、`PASSWORD_LOGIN_TTL_HOURS`（默认 24，最小 1）、`PASSWORD_LOGIN_BASE_PATH`（rtrim `/`）；
- `GET /auth/login`：功能关闭 404；首次访问 `ensurePassword()` 生成 32 字节 base64url 密码（原子写临时文件+rename、0600、末尾换行）；渲染 `auth.password-login`，`error = query('error')!==null`，表单 action `SsoUrl::to('/auth/login')`；
- `POST /auth/login`：功能关闭 404；限流键 `password-login:{ip}`，每分钟 5 次（`RateLimiter::tooManyAttempts`），超限 302 `?error=1` + `Retry-After`（秒）；每次 `hit(...,60)`；密码空或 `verify` 失败 → 302 `?error=1`；成功 `clear` 限流，签发 `sub=password,name=local,email='',pwd=fingerprint()`（`fingerprint=substr(sha256(stored),0,32)`）；302 `redirect()->intended(SsoUrl::to('/'))`；cookie 同上但 `secure` 按 `$request->isSecure() || X-Forwarded-Proto === https`（纯 http 内网也可用）；
- `GET /auth/logout`：功能关闭 404；302 `/auth/login` + 清除 `sso_ticket`；
- `POST /api/settings/password-login`：功能未开启 404；限流 `password-login-change:{ip}` 5/min；校验 `current_password required`、`new_password required|min:8|max:128|confirmed`（需 `new_password_confirmation`）；当前密码错 422 `{message:'当前密码不正确'}`；成功 `{message:'密码已修改，其他登录会话已失效'}`；改密后旧密码票据因 `pwd` 指纹不匹配立即失效。

**隐藏本地登录（SSO 降级应急通道）**（`LocalLoginController.php`、`LocalLoginService.php`）：
- `GET /auth/local`：无 `?local=true` → 404；带参渲染 `auth.local-login`，首次生成/读取 `sso-local-password.txt`（路径 `config('sso.local_password_file')`，当前 `config/sso.php` 无该键 → 默认 `dirname(DB_DATABASE)/sso-local-password.txt`；0600；不依赖 SSO 开关）；
- `GET /?local=true` 也渲染同一登录页（`routes/web.php:25-31`）；
- `POST /auth/local`：**不检查任何功能开关**；限流 `sso-local:{ip}` 5/min；密码错误 302 `/auth/local?local=true&error=1`；成功签发 `sub=local,name=local,email=''` 票据（TTL `sso.ticket_ttl_hours`），cookie `secure=true`（固定 true）、`httpOnly=false`、`SameSite=Lax`；302 intended。

**接口 API Key**（`ApiKeyService.php`、`config/apikey.php`、`CookieController`）：
- 密钥文件 `API_KEY_FILE`；未配置默认 `dirname(DB_DATABASE)/api-key.txt`；0600；原子写；自动生成 `rtrim(strtr(base64_encode(random_bytes(32)),'+/','-_'),'=')`（43 字符）；自定义最短 16 位，禁止换行；校验 SHA-256 后 `hash_equals`；空串恒拒绝；
- 提取顺序：`X-API-Key` 头 → `Authorization: Bearer <key>` → 参数 `apikey`（query/form）；
- 仅 `api/cookie*` 路径在接受 API Key 后放行；其他 API 仍需 session/票据；默认门禁关闭时 Cookie 接口本来就开放；`GET /api/settings/api-key` / `POST .../rotate` 仅在 `sso.enabled || password_login.enabled` 时可用（否则 404）。

#### 4.4.3 Go 实现注意

- SSO 路由需保持路径与错误状态码（400/500/502）、cookie 属性与 `sso_ticket` 格式（HMAC key = `APP_KEY`，base64 JSON + `.` + hex HMAC）；`pwd` 指纹逻辑必须保留。
- OIDC 发现缓存 TTL 3600s；发现失败回退 issuer+固定后缀；`Http::timeout(5)` 超时语义。
- `SSO_BASE_PATH`/`PASSWORD_LOGIN_BASE_PATH` 推导与 `SsoUrl::base()` 的“两者都关则空串”规则必须保留，避免根部署白屏。
- 前端没有全局 401 拦截（见 `api_contract.md` §6）；页面入口仍应 302 跳登录，API 未登录返回 401 JSON。`/storage/*` 当前由 Caddy 公开直出；**Go 决策（已确认）：保持不鉴权，静态文件服务实现 Range 与 base_path 前缀一致性**。
- 隐藏本地登录的“无开关检查”是测试明确要求（`SsoLocalLoginTest`），Go 不要擅自加 `SSO_ENABLED` 条件；其 cookie `secure=true` 固定与密码登录不同。
- **Go 决策（已确认）**：兼容前端 `Subscription.vue` 创建/更新以 `text/plain` 发送 JSON 的情况（按原始请求体尝试 JSON 解析）；后端不强制要求 `Content-Type: application/json`。

#### 4.4.4 `settings` 键补充（`installed_datetime`）

- `installed_datetime`：`SettingKey::INSTALLED_DATETIME`（`installed_datetime`），存储为 JSON 字符串（当前时间 `Y-m-d H:i:s`）；由旧版 Redis 升级命令 `Legacy/UpgradeRedisToSqlite::setUpgradeFinished()` 写入（`UpgradeRedisToSqlite.php:101`）；`CheckCanUpgradedFromRedisMiddleware` 用它判断是否仍处于旧库未升级状态（`installed_datetime` 为空且检测到旧 Redis 数据时渲染升级引导页）。不在 `GET /api/settings` 预设中，也不参与任何定时任务/过滤规则；Go 只需保持该键 JSON 字符串读写兼容与中间件判断语义。
- 至此 `SettingKey` 枚举 24 个键（源文件 `app/Enums/SettingKey.php:7-41`，比任务描述中的 23 项多 1 项：实际枚举为 24 项；**Go 决策已确认按 24 项建模**）均已在规则/API 文档中索引：开关类 8 个（`favorite_sync_enabled,video_download_enabled,danmaku_download_enabled,multi_partition_download_enabled,human_readable_name_enabled,download_comments_enabled,transcode_video_enabled,usage_analytics_enabled`）、排除类 6 个（`fav_exclude,name_exclude,size_exclude,duration_video_exclude,duration_video_part_exclude,fav_time_exclude`）、内部类 2 个（`installed_datetime,cookies_content`）、复合 JSON 4 个（`scheduled_tasks,comment_download_config,transcode_config,mail_config`）、Telegram 4 个（`telegram_bot_api_url,telegram_bot_enabled,telegram_bot_token,telegram_chat_id`）。

### 4.5 Go 运维/数据兼容决策（已确认）

1. **`GET /api/system/media-usage`**：前端未调用，Go 移除该路由（不实现）。
2. **`FixInvalidFavVideosJob`**：PHP 源码 `extends ShouldQueue`（接口）视为笔误，Go 按普通异步 Job 实现（`fix_invalid_fav_videos`，队列 `default`，tries=3/timeout=600），不因原类加载问题阻断同步/修复功能。
3. **订阅 UP 主重试**：Go 实现为有限重试（默认最多 3 次）并采用退避（例如 1s→2s→4s，上限 60s + jitter），修复 PHP `$retry=0` 永不复位的死循环问题；重试耗尽记错误并结束本次订阅更新。
4. **评论回填/瘦身/孤儿清理的跨库修正**：`CommentsBackfillUsers`、`CommentsReclaimSpace` 的主查询/更新和 `CleanupOrphanData` 的评论孤儿查询全部限定到权威评论库（`comments.sqlite`，标记不存在时回落主库）；`CleanupOrphanData` 先从主库取 `videos.id` 集合（或子查询结果）再在评论库按 `video_id` 删除，禁止跨连接 SQL 子查询；数据库 busy/locked 采用有限重试+退避（不得死循环）；`comments-reclaim-space --vacuum` 如需回收评论库空间，应同时对 `comments.sqlite` 执行 `VACUUM`（与主库维护分开）。
5. **弹幕/转码/路径长期兼容**：保持 `app:transcode-all` 默认 `--hwaccel=cpu`、`--hwaccel=auto` 才读 `transcode_config.hwaccel` 的现状；保持 `DownloadVideoService` 要求 `.mp4`+`.hash` 同时存在、page/cid 双路径探测；保持 `CommentImageService::processEmotes` 缓存分支现状（含 `.gif` 下 webp 路径行为）——以上均按用户确认“保持原样”。
6. **封面双键与无封面 Emby**：保留 `cover_info` 与 `cover_image` 双键历史行为；Emby 生成遇到 `cover_info` 为空时安全跳过封面硬链接（不报错、不中断视频链接生成）。
7. **静态文件与请求体兼容**：`/storage/*` 保持无鉴权并提供 Range/base_path；`POST`/`PUT` 订阅接口兼容 `text/plain` 裸 JSON body。
