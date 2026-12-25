# 03 评论归档、表情包归档与磁盘弹幕归档规则

> 审计基线：`app/Helper/Helper.php`、`config/database.php`、`app/Traits/UsesCommentsDatabase.php`、`app/Console/Commands/{SplitCommentsDb,ArchiveLegacyComments,DownloadAllComments,CommentsBackfillUsers,CommentsReclaimSpace,DanmakuMigrateToFiles,DanmakuDownload}.php`、`app/Services/VideoManager/Actions/Video/DownloadCommentsAction.php`、`app/Services/VideoManager/Actions/Danmaku/DownloadDanmakuAction.php`、`app/Services/Comment/EmoteResolver.php`、`app/Services/CommentImageService.php`、`app/Services/Danmaku/DanmakuFileStore.php`、`app/Services/DanmakuConverterService.php`、`app/Services/VideoManager/DanmakuService.php`、`app/Models/{Comment,CommentUser,Emote,Danmaku,DanmakuFile}.php`、`docs/refactor/{schema_comments.sql,schema_database.sql,comments-db-split.json}`。
>
> 基线事实：**主库 `database.sqlite` 的 `danmaku` 表在新设计下是遗留兜底表（不再作为新弹幕写入目标）；新弹幕写入 `storage/app/public/danmaku/{cid}.json.gz` 并登记 `danmaku_files`**。源码仍保留 `legacyRows()` 读取兜底与 `DanmakuMigrateToFiles` 迁移命令，所以「表为空」是生产迁移后的状态，不是代码层强制约束。

---

## 1. `comments.sqlite` 分库路由机制

### 1.1 标记文件与激活判定（唯一开关）

| 项目 | 精确规则 | 源码 |
| --- | --- | --- |
| 标记路径 | `config('database.comments_split_marker')`；默认 `dirname(env('DB_DATABASE', database_path('database.sqlite'))).'/comments-db-split.json'`；可用 `COMMENTS_DB_MARKER` 覆盖 | `config/database.php:35-38` |
| 生产样例 | `docs/refactor/comments-db-split.json`：`{created_at:"2026-10-24 00:29:34", source:"/data/database.sqlite", target:"/data/comments.sqlite", tables:{comments:8413489,comment_users:3068156,emotes:24903}, copied:{comments:8413529,comment_users:3068168,emotes:24903}}` | `docs/refactor/comments-db-split.json:1-15` |
| 激活判定 | `comments_db_split_active()`：进程级静态 `CommentsSplitState::$active`，仅探测一次 `file_exists(comments_db_marker_path())`；**只看文件是否存在，不解析 JSON 内容** | `app/Helper/Helper.php:164-196` |
| 进程缓存清除 | `comments_db_split_flush()` 把静态值置 null（拆分/回滚命令切换后调用） | `Helper.php:185-188` |
| 标记写入 | `app:split-comments-db --execute` 复制+校验通过后 `file_put_contents(marker, json_encode([...], JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE))` | `SplitCommentsDb.php:204-212` |

### 1.2 连接定义

`config/database.php:57-79` 的 `sqlite_comments`：

| 配置 | 值/规则 |
| --- | --- |
| `driver` | `sqlite` |
| `url` | `env('COMMENTS_DB_URL')` |
| `database` | `env('COMMENTS_DB_DATABASE', dirname(env('DB_DATABASE', database_path('database.sqlite'))).'/comments.sqlite')` |
| `foreign_key_constraints` | `false`（评论三表旧 DDL 含指向主库 videos 的外键，拆分后跨库无法成立；同时拆分命令建表剥离外键子句） |
| PRAGMA | `journal_mode` 默认 `wal`、`busy_timeout=5000`、`synchronous=normal`（由 `PragmaConnector` 执行）；`cache_size=-4000`（4MB） |

主库 `sqlite` 连接仍是默认连接（`DB_CONNECTION`），`foreign_key_constraints` 默认 true；评论库与主库**不是同一 SQLite 文件**，不能跨库 JOIN/子查询（SQLite 连接级限制；Eloquent 关系由 PHP 侧匹配）。

### 1.3 读写路由

1. **Eloquent 模型**：只有 `Comment`、`CommentUser`、`Emote` 使用 `UsesCommentsDatabase` trait（`app/Traits/UsesCommentsDatabase.php:12-17`）：
   ```php
   public function getConnectionName() {
       return comments_db_split_active() ? 'sqlite_comments' : parent::getConnectionName();
   }
   ```
   未拆分：落主库同名表；拆分激活：落 `comments.sqlite`。
2. **原生查询**：必须用助手 `comments_db()`（`Helper.php:198-211`）：
   ```php
   $connection = comments_db_split_active() ? 'sqlite_comments' : config('database.default');
   return DB::connection($connection);
   ```
   当前使用者包括 `DownloadAllComments`（批量统计 localCounts/status）、`CommentsBackfillUsers`（统计评论库用户数）、`CommentsReclaimSpace`（更新 emote 字段）、`SplitCommentsDb`/`ArchiveLegacyComments` 状态检查等。
3. **跨库关系注意**：
   - `Video::comments()` 是 `hasMany(Comment::class)`；拆分后 Laravel 关系查询会以关联模型连接（评论库）执行，再 PHP 侧按 video_id 匹配（trait 注释说明）。
   - **不能**在评论模型查询里直接使用 `whereNotIn('video_id', DB::table('videos')->select('id'))` 等跨库子查询；`CleanupOrphanData` 在实际拆分激活时存在此问题（`CleanupOrphanData.php:46,84`：`Comment::query()->whereNotIn(... DB::table('videos')->select('id'))` 会在评论连接上执行子查询，而评论库没有 `videos` 表，会报错）。`DownloadAllComments` 已针对该问题改为「评论库 `distinct video_id` → 主库 `whereIn`」（`DownloadAllComments.php:190-193`）。
   - `DownloadAllComments` 的 `whereDoesntHave('comments')`（`DownloadAllComments.php:109`）也可能受跨连接影响（同源风险）。
4. **主库旧表**：
   - 拆分激活后主库 `comments` / `comment_users` / `emotes` 是**只读遗留备份**，模型/助手均不再指向它们；生产数据以 `comments.sqlite` 为准。
   - `docs/refactor/schema_database.sql:23-28` 仍包含旧三表（`comments` 带 `foreign key(video_id) references videos(id) on delete cascade`），`schema_comments.sql` 的三表无 `FOREIGN KEY`（`SplitCommentsDb::stripForeignKeyClauses()` 在建 comments.sqlite 时剥离）。
   - 归档/删除主库旧表：`app:archive-legacy-comments` 硬闸门：必须拆分激活 + 独立库行数与主库旧表逐表一致（`ArchiveLegacyComments.php:82-102`）；`--execute` 仅归档到 `comments-legacy-archive-YYYYmmdd-His.sqlite`（可 `--archive`），三重校验（行数+内容聚合+抽样）；`--execute --drop` 才 `DROP TABLE` 旧表 + `PRAGMA wal_checkpoint(TRUNCATE)` + `VACUUM`；`--restore --from=` 可从归档恢复（`ArchiveLegacyComments.php:38-205`）。
   - `app:split-comments-db --rollback`：仅 `unlink(marker)` + `comments_db_split_flush()`，不删 comments.sqlite；若主库旧表已被 `--drop` 会阻止回滚（除非 `--force`）（`SplitCommentsDb.php:89-121`）。

### 1.4 拆分命令的复制与校验要点

`SplitCommentsDb::executeSplit()`（`SplitCommentsDb.php:127-218`）：
- 仅 `--execute` 显式执行；目标库已存在非空且未 `--force` 则拒绝；目录不可写拒绝；
- 起点快照：三表行数 + `tableChecksum`（`COUNT(*)` + 最多 6 个非 id/mid 文本列 `SUM(LENGTH(COALESCE(...,'')))`）；
- `recreateTargetSchema`：purge 连接、删除旧副本（仅目标副本）、touch、连接 `sqlite_comments`；从源 `sqlite_master` 按 `table → index → trigger → view` 顺序读取三表对象，跳过 `sqlite_autoindex`，表 DDL 经 `stripForeignKeyClauses()` 剥离表级/列级 FK；索引/触发器原样执行；
- 数据复制：源库是真实文件时走 `ATTACH DATABASE ? AS src_split` + `INSERT INTO table SELECT * FROM src_split.table WHERE pk > last ORDER BY pk LIMIT chunk`（`comment_users` pk=`mid`，其余 pk=`id`）；否则 PHP keyset 分批 + 事务插入；
- 增量补偿：按 `updated_at >= startAt`（仅含 `updated_at` 列的表）逐行 `updateOrInsert`；校验最多两轮；
- 校验：三表行数 + `tableChecksum` + 每表随机 20 行逐字段 `json_encode` 比对；任一差异中止且**不写标记**（主库仍权威）；
- 通过后写 marker（结构见 §1.1）并 `comments_db_split_flush()` 切换。

### 1.5 评论库三表结构（`schema_comments.sql`）

| 表 | 字段（真实 DDL） | 主键/索引 |
| --- | --- | --- |
| `comments` | `id` PK autoincrement；`video_id` int not null；`rpid` int not null；`oid` int；`mid` int；`uname` varchar；`avatar` varchar；`content` text；`like` int default 0；`root` int default 0；`parent` int default 0；`ctime` datetime；`created_at`/`updated_at` datetime；`pictures` text；`emotes` text；`is_top` tinyint(1) default 0 | 唯一 `comments_rpid_unique(rpid)`；`comments_video_id_root_like_index(video_id,root,like)`；`idx_video_root_top_like(video_id,root,is_top,like)`；`idx_root_like(root,like)`；`comments_mid_index(mid)` |
| `comment_users` | `mid` PK；`uname` varchar default ''；`avatar` varchar default ''；`updated_at` datetime（无 `created_at`） | 主键 `mid` |
| `emotes` | `id` PK autoincrement；`url_hash` varchar not null；`filename` varchar not null；`text` varchar；`created_at`/`updated_at` | 唯一 `emotes_url_hash_unique(url_hash)`；`emotes_text_index(text)` |

> 主库 `schema_database.sql` 的 `comments` 带 `foreign key(video_id) references videos(id) on delete cascade`；`comments.sqlite` 副本已剥离该约束；Go 侧跨库不能使用 FK 级联，必须按应用层删除（`video_id`/`rpid`）。

---

## 2. 评论归档策略

### 2.1 `download_comments_enabled` 与 `comment_download_config`

**`download_comments_enabled`**：`settings.value` JSON 字符串 `"on"|"off"`，预设默认 `'on'`（`SettingsController.php:26`）；读取处：
- `DownloadAllComments::handle()`：`get(...) ?? 'on'`，严格 `!== 'on'` → 打印跳过并 return；
- `DownloadCommentsJob::handle()`：同样 `?? 'on'`，严格 `!== 'on'` → 日志跳过、不抛异常不重试（`DownloadCommentsJob.php:42-53`）。

**`comment_download_config`**：`settings.value` JSON 对象；预设默认（`SettingsController.php:62-72`）：
```json
{
  "auto_update": true,
  "percent": 3,
  "incremental": 20,
  "limit": 0,
  "max_videos": 0,
  "interval": 0,
  "sleep": 0
}
```
保存校验（`SettingsController.php:187-195`）：
- `auto_update`: `nullable|boolean`
- `percent`: `nullable|integer|min:1|max:100`
- `incremental`: `nullable|integer|min:0|max:1000`
- `limit`: `nullable|integer|min:0|max:20000`
- `max_videos`: `nullable|integer|min:0|max:5000`
- `interval`: `nullable|integer|min:0|max:3600`
- `sleep`: `nullable|integer|min:0|max:60`

调度器读取（`routes/console.php:154-178`）：
```php
$cfg = (array) SettingsService::get(COMMENT_DOWNLOAD_CONFIG);
$args = ['--sleep' => (int)($cfg['sleep'] ?? 0)];
if ($cfg['auto_update'] ?? true) {
    $args['--auto-update'] = true;
    $args['--percent'] = (int)($cfg['percent'] ?? 3);
}
if ((int)($cfg['incremental'] ?? 0) > 0) { $args['--incremental'] = (int)$cfg['incremental']; }
if ((int)($cfg['limit'] ?? 0) > 0) { $args['--limit'] = (int)$cfg['limit']; }
if ((int)($cfg['max_videos'] ?? 0) > 0) { $args['--max-videos'] = (int)$cfg['max_videos']; }
if ((int)($cfg['interval'] ?? 0) > 0) { $args['--interval'] = (int)$cfg['interval']; }
Artisan::call('app:download-all-comments', $args);
```
**重要差异**：API 预设展示 `incremental=20`，但若 DB 从未保存过该配置，`$cfg=[]`，调度器只传 `--sleep=0 --auto-update --percent=3`，**不会传 `--incremental`**；这是 PHP 现状。**Go 决策（已确认统一默认值）：调度器读取 `comment_download_config` 时先与 API 预设合并（`auto_update=true, percent=3, incremental=20, limit=0, max_videos=0, interval=0, sleep=0`），未保存时也按 `incremental=20` 传 `--incremental=20`；若显式保存 `incremental=0`，则作为“自适应”处理，见 §2.2 Go 决策。** `--auto-update` 分支下 `$cfg['auto_update'] ?? true` 默认 true。

### 2.2 全量/增量/轮询模式（`app:download-all-comments`）

命令签名（`DownloadAllComments.php:24-34`）：`video_id?`、`--force`、`--incremental=`、`--limit=`、`--max-videos=`、`--sleep=3`、`--interval=`、`--auto-update`、`--percent=3`、`--status`。

1. 开关检查（见 §2.1）；`--status` 仅输出统计（见下）。
2. 基础查询：`Video::where('invalid',0)`；指定 `video_id` 时加 `where('id',$videoId)`。
3. `isPollingMode = ($incremental !== null || $isAutoUpdate) && !$videoId && !$force`：
   - `auto-update`：`totalValidVideos = Video::where('invalid',0)->count()`；`calculatedMax = max(50, (int)($totalValidVideos * ($percent / 100)))`；`maxVideos = $maxVideosOpt ?: $calculatedMax`；
   - 否则传统轮询（有 `--incremental`）：`maxVideos = $maxVideosOpt ?: 3000`；
   - 共同：`orderBy('comments_updated_at','asc')->limit($maxVideos)` 取最久未更新的视频。
4. 非轮询模式：
   - 默认（无 force、无 video_id、无 auto、无 incremental）：`whereDoesntHave('comments')`（跳过已有评论的视频；跨库风险见 §1.3）；
   - `--force`：不跳过，打印强制覆盖/追加；
   - `total = query->count()`。
5. 无视频时返回。
6. 轮询投递（`DownloadAllComments.php:126-163`）：
   - `totalJobs = count(videos)`；`$interval = (int)($this->option('interval') ?: max(1, intdiv(72000, max(1,$totalJobs))))`（72000 秒=20 小时；若 interval 传入 0 视为 falsy → 自动）；
   - `localCounts = comments_db()->table('comments')->selectRaw('video_id,COUNT(*) c')->whereIn('video_id', ids)->groupBy('video_id')->pluck('c','video_id')`（走评论库）；
   - 每个视频：`localCount = (int)($localCounts[$video->id] ?? 0)`；`$jobLimit = $localCount + (int)$incremental`（**当 `--incremental` 未传时 `(int)null=0`，仍然传入非 null 的 `jobLimit`（等于 localCount）**；不是注释所说的“交由 Action 自适应”）；dispatch `(new DownloadCommentsJob($video,$jobLimit,0,'comments-batch'))->delay(now()->addSeconds($index*$interval))`；
   - 投递后 `Video::whereIn('id',...)->update(['comments_updated_at'=>now()])`（**只有轮询模式刷新 `comments_updated_at`**）。
7. 非轮询投递（`DownloadAllComments.php:164-176`）：`chunkById(100)` 遍历：`$jobLimit=$limit`；若 `$incremental !== null` 则 `$jobLimit = $video->comments()->count() + (int)$incremental`（`comments()` 跨库计数风险）；dispatch `new DownloadCommentsJob($video,$jobLimit,$sleep,'comments-batch')`。
8. `--status`（`DownloadAllComments.php:184-213`）：有效视频总数；`videoIdsWithComments = comments_db()->table('comments')->distinct()->pluck('video_id')`；主库 `Video::where('invalid',0)->whereIn('id',$ids)->count()`；总评论 `Comment::count()`（模型路由）；输出覆盖进度。

**Go 决策（已确认统一默认值）**：
- 调度器/手动命令共享“有效配置”= API 预设与 DB `comment_download_config` 合并（缺省 `incremental=20`），因此未保存配置时调度器会传 `--incremental=20`，与 `GET /api/settings` 展示一致。
- 轮询投递：`incremental > 0` 时 `targetLimit = localCount + incremental`（非 null，沿用数量阈值语义）；`incremental == 0`（或配置显式为 0）时传 `limit = null`，由 `DownloadCommentsAction` 走自适应公式，**不再传 `localCount+0`**。`localCount` 仍从评论库 `GROUP BY video_id` 统计。
- 非轮询 `--incremental` 同样按 >0 计算 `localCount + incremental`；`limit` 优先显式传入；`force` 不改变该公式。
- 该决策属于相对 PHP 的行为修复，Go 发布说明需标注。

### 2.3 远端抓取、游标截止与楼中楼

`DownloadCommentsJob`（`DownloadCommentsJob.php:16-54`）：
- `$tries=3`、`$timeout=1800`、`$backoff=[60,300,600]`；
- 构造 `(Video $video, ?int $limit=null, int $sleep=3, string $queueName='comments')`；默认队列 `comments`（调用方常覆盖为 `comments-batch` 或 `fast`）；handle 检查 `download_comments_enabled` 后调用 `DownloadCommentsAction::execute($video,$limit,$sleep)`。

`DownloadCommentsAction::execute(Video $video, ?int $customLimit=null, int $sleep=3)`（`DownloadCommentsAction.php:20-204`）：
1. `sleep($sleep)`（**阻塞 worker**；命令传 `--sleep` 默认 3；轮询模式传 0）；
2. `getVideoInfo($video->bvid)`：
   - `ApiGetVideoStatusException`（62002/62004/62012 等）→ warning 日志后 **return**（不重试，任务正常结束）；
   - 普通异常 code in `[-404,-403]` → warning 后 return；
   - 其他异常 → error 日志并 **rethrow**（队列重试）；
   - 返回空 → warning 后 return；
3. `$aid = $videoInfo['aid']`；
4. 目标条数：
   - `$customLimit !== null` → `$targetCount = $customLimit`；
   - 否则自适应：`$viewCount = stat.view ?? 0`，`$replyCount = stat.reply ?? 0`，`$viewScore = view>0 ? min(40, floor(log10(view)*2)) : 0`，`$replyScore = reply>0 ? min(40, floor(log10(reply)*3)) : 0`，`$targetCount = min(100, 20 + viewScore + replyScore)`（代码实际上限 100；注释中“总上限 60”与代码不一致）；
5. `getVideoComments($aid,$targetCount)`（见下）；空返回则日志后 return，不写库；
6. 图片/表情/头像本地化 + 批量写（见 §2.4）。

**“游标/截止”真实规则**：
- **远端分页游标**：评论主接口响应 `cursor.next`/`cursor.is_end`；客户端把 `next` 作为下一页请求参数，只有 `is_end=false` 且有 `next` 才继续；主评论最多 20 页；当累计主评论数（含置顶，`$fetchedRootCount`）`>= $minCount` 即停止。**没有基于 `ctime`/`rpid` 的增量时间游标**，也没有持久化游标；`minCount` 是目标根评论数量阈值，不是“抓取最新 N 条”的严格截断（热排序下可能重复/漏项）。
- **楼中楼**：主评论（含置顶 `data.top.upper`）若 `rcount > 0` 则 `getAllSubComments($oid,$rootId,$client)`：`pn` 从 1 起、`ps=20`、每页前 `usleep(rand(1000000,2000000))`、最多 3 页；当页 `replies` 为空、或 `page*20 >= data.page.count` 时停止；任意异常静默 break；子评论的 `root` 写为父评论 `rpid`，`parent` 保留 B 站返回值。主评论数不因子评论增加。
- **排序**：远端主评论 `mode=3`（热度排序）；置顶评论单独 `is_top=true`；子评论接口不带显式排序参数；`Comment::replies()` 读取时按 `like desc`；`DownloadCommentsAction` 写入时保持返回顺序。
- **本地调度游标**：`videos.comments_updated_at` 升序选最久未更新视频；轮询投递时刷新为当前时间；`DownloadCommentsAction` 更新评论数据本身**不写** `comments_updated_at`（仅 `DownloadAllComments` 轮询分支更新）。
- **评论读取前端分页**：`comments` 按 `is_top desc, like desc`；主评论 `withCount('replies')` 取 `replies` 前 5 条（`like desc`）；单个 root 回复按 `like desc` 分页；分页元数据为 Laravel LengthAwarePaginator（见 `api_contract.md` §1.5）。

### 2.4 三表去重写入、评论图与表情包归档

`DownloadCommentsAction` 写库（`DownloadCommentsAction.php:114-203`）：

1. 逐条评论执行：
   - `emotes` 非空 → `CommentImageService::processEmotes($data['emotes'])`；
   - `pictures` 非空 → `processPictures`；
   - `avatar` 非空 → `processAvatar`；
2. 用户归一化：`$userId = (int)($data['mid'] ?? 0)`；`$userId > 0` 时 `$userRows[$userId] = ['mid'=>$userId,'uname'=>(string)($data['uname'] ?? ''),'avatar'=>(string)($data['avatar'] ?? ''),'updated_at'=>now()]`（同批同 mid 后写覆盖先写）；`mid=0` 不入 `comment_users`；
3. 表情压缩：`if (!empty($emotes) && is_array($emotes))`：`$allLocalized = !in_array(false, array_map(fn($v)=>is_array($v)&&isset($v['webp']), $emotes), true)`（逐项必须为数组且有 `webp` 键）；若全本地化则 `$emotes = array_values(array_keys($emotes))`；否则保留完整映射；
4. 评论行：
   - `rpid` int；`video_id=$video->id`；`oid` int；`mid=$userId`；
   - `uname = $userId > 0 ? '' : (string)($data['uname'] ?? '')`；`avatar = $userId > 0 ? '' : (string)($data['avatar'] ?? '')`（有 mid 时行内清空，权威在 `comment_users`）；
   - `content`、`like` int、`root` int、`parent` int；
   - `ctime = $data['ctime'] ?? now()`（来自 `CommentClient` 的 `date('Y-m-d H:i:s', ...)` 字符串，或当前时间）；
   - `pictures = json_encode($data['pictures'] ?? [], JSON_UNESCAPED_UNICODE)`；
   - `emotes = json_encode($emotes ?? [], JSON_UNESCAPED_UNICODE)`；
   - `is_top = (int)(bool)($data['is_top'] ?? false)`；
   - `created_at/updated_at = now()`（注意：upsert 更新列不包含 `created_at`，只更新 `oid,mid,uname,avatar,content,like,root,parent,ctime,pictures,emotes,is_top,updated_at`）。
5. 批量 upsert：
   - `CommentUser::query()->upsert(array_values($userRows), ['mid'], ['uname','avatar','updated_at'])`；
   - `Comment::query()->upsert($commentRows, ['rpid'], ['oid','mid','uname','avatar','content','like','root','parent','ctime','pictures','emotes','is_top','updated_at'])`；
   - **按 `rpid` 去重**（唯一索引 `comments_rpid_unique`）；重复抓取只更新内容字段，不新增行；批量 upsert 不触发 Eloquent 模型事件，因此 `stat_comments`/`stat_emotes` 增量缓存可能滞后（需 `app:calculate-system-stats`）。
6. 本地图片路径与压缩规则见 `02_sync_and_storage.md` §2.4：
   - `comments.pictures` 每项 `{webp:'/storage/comments/{md5}.webp', raw:'/storage/comments/{md5}.{ext}'}`；失败项不写入；
   - `comment_users.avatar` / 旧行 `comments.avatar`：`/storage/avatars/{md5}.webp`；失败保留远链；
   - `emotes` 表 `Emote::firstOrCreate(['url_hash'=>md5($url)], ['filename'=>$paths['webp'],'text'=>$text])`；`filename` 为 basename（通常 `{md5}.webp`，动图可能 `.gif`）；`comments.emotes` 全本地化后以 key 列表存储，否则完整映射。
   - 表情图 URL 若含 `.hdslb.com/bfs/emote/`/`garb/` 且以 `.png` 结尾，先尝试 `.webp`，失败回退原 URL（`CommentImageService.php:103-125`）。

**EmoteResolver（读取时还原）**（`EmoteResolver.php:27-110`）：
- `prime($texts)`：一次 `Emote::whereIn('text',$texts)->get(['text','filename'])`，把每条转 `toDualPaths(filename)` 缓存，未命中缓存为 null；
- `expand($keys)`：按 key 查缓存，只返回可解析项（`{text:{webp,raw}}`），不可解析的 key 被跳过；
- `toDualPaths($filename)`：若 `!str_ends_with($filename,'.webp')`（如 `.gif`）→ `webp` 与 `raw` 都返回 `/storage/emotes/{filename}`；否则 `base=pathinfo(...FILENAME)` → `webp=/storage/emotes/{base}.webp`，`raw=/storage/emotes/{filename}`；
- `Comment::toArray()`（`Comment.php:50-112`）：`uname/avatar` 行内为空时回退 `commentUser`；`avatar` 以 `/storage/` 开头转 `asset()`；`pictures` 调 `formatDualPaths`；`emotes`：`array_is_list` 时 `EmoteResolver::expand()`，再 `formatDualPaths(..., true)`；双路径对象中的 `/storage/` 转 `asset()`；`ctime` 经 datetime cast 输出 ISO（默认 UTC），`is_top` boolean。

### 2.5 评论用户回填与空间回收

**`app:comments-backfill-users`**（`CommentsBackfillUsers.php`）：
- 只加不删；`--batch` 最小 50（默认 500）；
- 若 `Comment::count()===0` 返回；
- keyset 按 `comments.mid` 索引游标升序，查询 `SELECT c.mid, MAX(c.uname), MAX(c.avatar) FROM comments c WHERE c.mid > ? AND NOT EXISTS (SELECT 1 FROM comment_users cu WHERE cu.mid=c.mid) GROUP BY c.mid ORDER BY c.mid LIMIT ?`；
- `INSERT OR IGNORE INTO comment_users(mid,uname,avatar,updated_at) VALUES ...`；已存在用户不覆盖；`comments` 表不修改；
- **真实连接细节**：命令主体使用 `DB::select` / `DB::affectingStatement`（默认主库连接），只有最后的 `comment_users` 计数用 `comments_db()`（`CommentsBackfillUsers.php:50,74,90`）；在拆分激活时可能操作主库旧表而非 comments.sqlite。**Go 决策（已确认）：所有评论读写按权威评论库 `comments.sqlite`（标记不存在时回落主库）；DB busy/locked 使用有限重试+退避。**
- 典型用法：升级后执行一次；之后 `app:comments-reclaim-space` 清理行内冗余。

**`app:comments-reclaim-space`**（`CommentsReclaimSpace.php`）：
1. 先 `$this->call('app:comments-backfill-users')`；
2. 按 `comments.id` 范围 chunk（默认 1000）执行：`UPDATE comments SET uname='', avatar='' WHERE id BETWEEN ? AND ? AND (uname!='' OR avatar!='') AND EXISTS (SELECT 1 FROM comment_users cu WHERE cu.mid=comments.mid)`（仅当该 mid 已在 comment_users 才清空，避免丢数据；SQL 走默认连接，未用 comments_db，同上风险）。**Go 决策（已确认）：改用权威评论库连接；`--vacuum` 时按需对 `comments.sqlite` 单独执行 `VACUUM`。**
3. 压缩旧版表情映射：只处理 `emotes LIKE '{%'`（关联对象）；`array_is_list` 跳过；`$keys=array_keys($emotes)`；要求所有值为带 `webp` 的数组且 `EmoteResolver::expand($keys)` 能解析全部 keys；满足则 `comments_db()->table('comments')->where('id',...)->update(['emotes'=>json_encode(array_values($keys),JSON_UNESCAPED_UNICODE)])`；否则跳过（保留旧映射）；
4. `--vacuum` → `app:database-maintenance --vacuum`；否则提示；
5. 可重复执行（幂等）；清空行内 `uname/avatar` 是单向操作。

### 2.6 评论相关入口补充

- `POST /api/videos/{id}/update-comments` → `DownloadCommentsJob($video)` 到 `fast` 队列（不检查 `download_comments_enabled`，由 Job 内部检查）；`DownloadCommentsJob` 构造默认 `sleep=3`；`limit=null`（Action 自适应）；`DownloadCommentsAction` 不更新 `videos.comments_updated_at`；`setting_read_only` 不检查（`VideoController.php:344-359`）。
- `app:download-all-comments --status` 用 `comments_db()` 读评论库。

---

## 3. 磁盘弹幕归档策略（`danmaku_files`）

### 3.1 主库 `danmaku` 表现状与文件化设计

- 主库仍存在 `danmaku` 表（`schema_database.sql:15`：`id` PK autoincrement, `video_id`, `cid`, `progress` default 0, `mode` default 1, `color`, `content`, `created_at` not null；索引 `danmaku_cid_index(cid)`、`danmaku_video_id_index(video_id)`）。`Danmaku` 模型 `UPDATED_AT=null`，只维护 `created_at`。
- 基线口径：**生产主库 `danmaku` 表已废弃为空，新弹幕不在该表累积**；`DanmakuFileStore` 设计目标是把弹幕正文迁到 `storage/app/public/danmaku/{cid}.json.gz`，数据库只保留 `danmaku_files` 索引（`cid` PK, `video_id`, `count`, `path`, `updated_at`）。
- 代码层仍保留兜底：
  - `DanmakuFileStore::legacyRows($cid)` 读取 `Danmaku` 表该 cid 的行（`id,progress,mode,color,content`）；
  - `merged($cid)` = 文件 + legacy 行按 id 去重；`DanmakuService::getDanmaku()` 使用 `merged()`；
  - `DanmakuService::getVideoDanmakuCount()` = legacy count + `danmaku_files.count` 求和；
  - `DownloadDanmakuAction::saveDanmaku()` 保存后删除该 cid 的 `Danmaku` 行（自迁移）；
  - `app:danmaku-migrate-to-files` 全量迁移 legacy 行。
  因此「表为空」是迁移/自迁移后的结果，不是 `danmaku` 表被删除或代码禁止读取。

### 3.2 新弹幕落盘与 `danmaku_files` 写入

**触发入口**：
- `app:danmaku-download [video_id?] [--force] [--status]`：
  - `--status`：`totalParts = VideoPart::count()`；`downloadedParts = whereNotNull('danmaku_downloaded_at')->count()`；总条数 = `Danmaku::count() + DanmakuFileStore::totalFileCount()`；
  - 指定 `video_id`：不过滤 invalid，只过滤该 video_id，且即使非 force 也不按 `danmaku_downloaded_at` 过滤（显式指定尊重用户）；
  - 未指定 `video_id`：`whereHas('video', invalid=0)` 跳过失效视频；非 force 追加 `whereNull('danmaku_downloaded_at')`；`chunkById(100)` 派发 `new DownloadDanmakuJob($part)`（Job 构造默认 `slow` 队列）；
  - 不检查 `danmaku_download_enabled` 设置（命令本身不检查；`VideoPartDanmakuDownload` 监听器检查）。
- 事件自动触发：`VideoPartUpdated` → `VideoPartDanmakuDownload`（`$queue='default'`，ShouldQueue）：
  - `newVideoPart['cid']` 存在则查 `VideoPart::where('cid',...)`；
  - `settings.danmaku_download_enabled != 'on'` → 日志跳过；
  - 若 `danmaku_downloaded_at > now()-7 days` → 跳过；
  - `dispatch(new DownloadDanmakuJob($part))`。
- HTTP：`POST /api/videos/{id}/danmaku/refresh`（部分控制，见 API 契约）；`POST /api/videos/{id}/update-danmaku`（每 part `fast` 队列）；均不检查只读/不直接检查 `danmaku_download_enabled`；`DownloadDanmakuAction` 自身检查 `fav_time_exclude`/`fav_exclude`（`DownloadDanmakuAction.php:55-68`）。

**`DownloadDanmakuJob`**（`DownloadDanmakuJob.php:16-45`）：
- `$tries=3`、`$backoff=[60,300,600]`；构造 `onQueue('slow')`；
- `handle()` → `DownloadDanmakuAction::execute($videoPart)`。

**`DownloadDanmakuAction::execute(VideoPart $videoPart)`**（`DownloadDanmakuAction.php:43-137`）：
1. Redis 锁：`setnx('danmaku_downloading:'.$cid, 1)`；抢不到日志 return；成功 `expire(..., 3600*8)`（8h）；`finally` `del`；
2. 取 `$videoPart->video`；若存在：`shouldExcludeByFavTime($video)` / `shouldExcludeByVideo($video)` 命中则日志 return；
3. `$video ??= Video::where('id',$videoPart->video_id)->first()`；若无视频日志 return；
4. `$partDanmakus = BilibiliService::getDanmaku($cid, intval($videoPart->duration))`（见 01 §4.1；protobuf 分包 + 每段 WBI；返回 `content,mode,color,progress,id`）；
5. `saveDanmaku($cid,$partDanmakus)` → 查 `VideoPart::where('cid',$cid)->first()` 得到 `$videoId`（可空）；调用 `DanmakuFileStore::save($cid,$partDanmakus,$videoId)`；
6. 成功后 `$videoPart->danmaku_downloaded_at = now(); save()`；
7. 异常分类（`DownloadDanmakuAction.php:93-137`）：
   - `InvalidArgumentException`、`ApiGetVideoStatusException` → 非可重试：`Log::error('Download danmaku failed (non-retryable, skipped)')` 并 return；
   - 其他（网络/磁盘/风控）→ `Log::warning('Download danmaku failed (retryable, rethrow to queue)')` 并 **rethrow**，交队列重试（`tries=3`/`backoff=[60,300,600]`）。

**`DanmakuFileStore::save($cid,$items,$videoId)`**（`DanmakuFileStore.php:121-156`）：
1. `$items = array_values(array_filter($items, fn($item) => !empty($item['content'])))`（过滤空 content）；
2. `$merged = array_values($this->dedupe(array_merge($this->read($cid), $this->legacyRows($cid), $items)))`（文件+旧表+新弹幕合并；后出现覆盖先出现）；
3. 序列化：`json_encode($merged, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)`；失败 `Log::error` 并抛 `RuntimeException('弹幕序列化失败: ...')`（不写库不清数据）；
4. 写文件：`gzencode($json, 6)`（gzip 级别 6）；`writeAtomic($path, $gzipped)`：临时文件 `$path.'.'.uniqid('tmp', true)` → `file_put_contents` → `rename`；失败清理临时文件并抛 `RuntimeException('弹幕文件写入失败: '.$path)`；
5. 写成功：`touchIndex($cid,$count,$relative,$videoId)` → `DanmakuFile::updateOrCreate(['cid'=>$cid], ['video_id'=>$videoId,'count'=>$count,'path'=>$relative,'updated_at'=>now()])`；
6. 自迁移：`Danmaku::where('cid',$cid)->delete()`（该 cid 遗留行已并入文件，安全清理）；
7. 返回合并后的总条数 `$count`。

**文件路径与格式**：
- `basePath()`：`config('danmaku.path', storage_path('app/public/danmaku'))`；不存在则 `@mkdir($path, 0755, true)`；
- `filePath($cid)` = `basePath() . DIRECTORY_SEPARATOR . $cid . '.json.gz'`；
- `relativePath($absolute)`：若以 `storage_path('app/public').DIRECTORY_SEPARATOR` 开头 → 去前缀并把 `DIRECTORY_SEPARATOR` 换为 `/`；否则返回绝对路径原样；因此默认 `danmaku_files.path='danmaku/{cid}.json.gz'`；自定义 `DANMAKU_PATH` 在 public 外时为绝对路径；
- 文件内容 JSON 数组，每项固定 `{id, progress, mode, color, content}`：`id` 可 null；`progress` int（毫秒）；`mode` int 默认 1；`color` int 默认 16777215；`content` 经 `scrubUtf8()`（合法 UTF-8 原样；非法用 `mb_scrub($value,'UTF-8')` 替换为 U+FFFD）；
- `dedupe()` 键：有 `id` 且非空串/非 null → `'i:'.$id`；否则 `'s:'.md5($content.'|'.($item['progress'] ?? '').'|'.($item['mode'] ?? ''))`；后出现覆盖先出现。

**读取（文件优先 + 旧库兜底）**（`DanmakuFileStore.php:55-109`）：
- `read($cid)`：文件不存在返回 `[]`；`@file_get_contents` 失败记 error 返回 `[]`；若首字节为 `\x1f\x8b` 用 `@gzdecode`（非 gzip 原样兼容），解压失败记 error 返回 `[]`；`json_decode(...,true)` 非数组记 `corrupt` error 返回 `[]`；`array_values`；
- `legacyRows($cid)`：`Danmaku::where('cid',$cid)->get(['id','progress','mode','color','content'])->toArray()`；
- `merged($cid)`：`array_values(dedupe(array_merge(read($cid), legacyRows($cid))))`；
- 删除：`delete($cid)` 删除 `{cid}.json.gz`、`danmaku_files` 该 cid 行、`danmaku` 该 cid 行；`deleteMany($cids)` 循环；`totalFileCount()` = `DanmakuFile::sum('count')`。

**全量迁移命令 `app:danmaku-migrate-to-files`**（`DanmakuMigrateToFiles.php`）：
- 选项 `--cid=` 单个、`--limit=0` 限制 cid 数、`--dry-run` 只统计；
- 按 `Danmaku::select('cid')->selectRaw('COUNT(*) total')->groupBy('cid')->orderBy('cid')` 分组；
- 每个 cid 读出 `id,progress,mode,color,content`，由 `VideoPart::where('cid',$cid)->value('video_id')` 反查 video_id；
- `$store->save($cid,$rows,$videoId)`（内部会合并已有文件/旧表、写文件、更新索引、删旧行）；异常则记 error 并 continue（保留数据库行）；
- 校验：`$store->exists($cid)` 且 `count($store->read($cid)) >= min($expected,$count)`；失败记 error 保留数据；通过则统计；
- 最终打印已迁移 cid/条数与剩余 `Danmaku::count()`；
- 因 `save()` 内部会删旧行，迁移后 `danmaku` 表逐步清空（`--dry-run` 不写不删）。

### 3.3 读取、转换与 ETag/缓存

**`DanmakuService`**（`app/Services/VideoManager/DanmakuService.php`）：
- `getDanmaku(string $cid): array` → `DanmakuFileStore::merged($cid)`（**保留旧库兜底分支**）；
- `getVideoDanmakuCount(Video $video): int` → 取该视频所有 `video_parts.cid`；`legacyCount = Danmaku::whereIn('cid',$cids)->count()`；`fileCount = DanmakuFile::whereIn('cid',$cids)->sum('count')`；返回两者之和；
- `getConvertedDanmaku(string $cid): array{data,etag}`：
  - `etag = md5(implode('|', [$cid, meta.count (or 0), meta.updated_at?->timestamp (or 0), legacyCount]))`（`DanmakuFile` 按 cid 取 `count/updated_at` + `Danmaku::where('cid',$cid)->count()`；仅 2 次轻量查询）；
  - 缓存键 `danmaku:conv:{cid}:{etag}`；命中数组直接返回；否则 `DanmakuConverterService::convert(getDanmaku($cid))`，`Cache::put(..., 604800)`（7 天）；内容变化→etag 变化→新键，旧键自然过期，无主动失效。

**`DanmakuConverterService::convert()`**（`DanmakuConverterService.php:16-112`）：
- 每条输出固定 6 键：`text`, `time`, `mode`, `color`, `border`, `style`；
  - `text = downgradeAdvancedDanmaku(content)`：`json_decode(content,true)` 若为数组且存在索引 `4` → 返回 `(string)$decoded[4]`；否则原字符串；
  - `time = round(progress / 1000, 3)`（毫秒转秒，保留 3 位小数）；
  - `mode`：`5 => 1`（顶部），`4 => 2`（底部），`default => 0`（1–3 滚动、6–9 高级降级滚动）；
  - `color = '#' . strtoupper(str_pad(dechex($color), 6, '0', STR_PAD_LEFT))`（如 16777215 → `#FFFFFF`，255 → `#0000FF`）；
  - `border = false`；
  - `style = new \stdClass()`（JSON `{}`）。
- 默认字段：`progress ?? 0`、`mode ?? 1`、`color ?? 16777215`、`content ?? ''`。

**HTTP `GET /api/danmaku`**（`VideoController.php:187-217`）：
- 缺 `id`（falsy）返回 HTTP 200 `{code:1,message:'CID 参数不能为空',data:[]}`；
- 计算 `etag = '"'.$result['etag'].'"'`；
- `If-None-Match === $etag` → HTTP **304** 无 body，头 `ETag` + `Cache-Control: public, max-age=60`；
- 否则 HTTP 200 `{code:0,data:[...]}` + 相同头；`Cache-Control: public, max-age=60`；
- 返回体是转换后的数组（每条 6 键）；不包含原始 `progress/id`。

### 3.4 与 Go 重构相关的关键点

1. **双库判定只看标记文件**：Go 必须保留 `comments_db_split_active = os.Stat(marker) 成功` 的语义（含「不解析 JSON」）；标记位置必须支持 `COMMENTS_DB_MARKER` 与默认 `dirname(DB_DATABASE)/comments-db-split.json`；不能在启动时缓存一次后永不刷新（PHP 有 `comments_db_split_flush` 供切换命令后刷新；Go 启动后可每次检查存在性，或在运维切换后重启）。
2. **评论三表固定归属**：`comments`/`comment_users`/`emotes` 必须按 §1 路由；Go 不能把新评论写回主库旧三表（除非用户明确回滚且没有标记文件）；跨库一般禁止 JOIN/子查询，需按 `video_id` 分别查询；`DownloadCommentsAction` 的批量 upsert、`CommentUser` PK `mid`、`Comment` 唯一 `rpid` 必须保留。
3. **评论文本/JSON 字段**：`pictures`、`emotes` 存 JSON 文本；`emotes` 兼容完整映射对象与 key 列表数组两种形态；`Comment::toArray` 输出时把 `/storage/` 转绝对 URL、`emotes` key 列表需查 emotes 表展开；`ctime` 为字符串（B 站时间 `Y-m-d H:i:s`，Eloquent cast 输出 UTC ISO），Go 要注意时间格式与前端/现有 API 一致。
4. **`download_comments_enabled` 与 `comment_download_config`**：保留 `?? 'on'` 和严格 `!== 'on'` 语义；**Go 统一默认值（已确认）**：调度器与 API 共用预设合并，未保存时按 `incremental=20/auto_update=true/percent=3` 执行；轮询 `incremental=0/空` 改传 null 走自适应（见 §2.2 Go 决策）。`videos.comments_updated_at` 仍只在轮询投递时由调度命令更新（`DownloadCommentsAction` 不更新）。
5. **弹幕文件格式**：`{cid}.json.gz` 的 JSON 数组字段固定 5 键（`id,progress,mode,color,content`），gzip level 6，UTF-8 替换非法字节，原子临时文件+rename；去重键 `i:{id}` / `s:{md5(content|progress|mode)}`；写成功后才更新 `danmaku_files` 并清理旧 `danmaku` 行；读接口必须保留 `legacyRows()` 兜底（即使生产表为空）。
6. **弹幕索引/统计口径**：`danmaku_files.path` 相对或绝对；`count` 为合并后总条数；`danmaku_files` 主键 `cid` 无 `created_at`；`DanmakuService::danmakuEtag` 含 `updated_at` timestamp、`count`、legacyCount；转换缓存 TTL 604800、ETag/Cache-Control/304 语义必须保留。
7. **`DownloadDanmakuAction` 的 7 天 check 只在事件监听器，不在 HTTP/命令**；手动接口与 `app:danmaku-download` 不走 `danmaku_download_enabled` 设置，Go 需按端点/命令分别保留（不能统一加开关）。
