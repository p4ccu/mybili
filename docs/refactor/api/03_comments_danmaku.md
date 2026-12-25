# 03 评论与弹幕（comments / comment_users / emotes / danmaku_files / comments-db-split.json）

> 依据：`docs/refactor/api_contract.md`（总契约）、`docs/refactor/schema_database.sql`、`docs/refactor/schema_comments.sql`、`docs/refactor/comments-db-split.json` 与当前工作区只读源码（Controller / Model / Service / Job / Console / `resources/js/`）。
> 本模块 **不存在** `app/Http/Resources` / `JsonResource`；控制器直接返回 Eloquent 模型、Laravel 分页器或 PHP 数组。
> 本模块不涉及 `covers` / `coverables` 多态关联（`Comment`/`CommentUser`/`Emote`/`Danmaku`/`DanmakuFile` 均未定义封面关系）；仅通过 `video_id` / `cid` 与主库 `videos` / `video_parts` 逻辑关联。

## 0. 模块范围与重点核对结论

### 0.1 涉及数据表与文件

| 对象 | 归属连接 / 路径 | 真实结构（`schema_*.sql`） | 模型 / 读取方 | 用途与路由 |
| --- | --- | --- | --- | --- |
| `comments` | 未拆分：主库 `sqlite`；拆分标记存在：`sqlite_comments`（`comments.sqlite`）；主库同名旧表保留（只读兼容） | `id INTEGER PK AUTOINCREMENT`、`video_id`、`rpid`（唯一索引）、`oid`、`mid`、`uname`、`avatar`、`content`、`like default 0`、`root default 0`、`parent default 0`、`ctime`、`created_at`、`updated_at`、`pictures`、`emotes`、`is_top tinyint(1) default 0`。主库 DDL 带 `FOREIGN KEY(video_id) REFERENCES videos(id) ON DELETE CASCADE`；`schema_comments.sql` 同一表**无外键** | `App\Models\Comment`（`UsesCommentsDatabase`） | 评论/回复；`VideoController@comments`、`VideoController@replies` |
| `comment_users` | 同上（跟随拆分标记） | `mid INTEGER PK`（非自增）、`uname varchar default ''`、`avatar varchar default ''`、`updated_at datetime` | `App\Models\CommentUser`（`UsesCommentsDatabase`） | 评论用户归一化表；`Comment::commentUser()` 按 `mid` 关联 |
| `emotes` | 同上（跟随拆分标记） | `id INTEGER PK AUTOINCREMENT`、`url_hash varchar`（唯一索引）、`filename varchar`、`text varchar`（索引）、`created_at`、`updated_at` | `App\Models\Emote`（`UsesCommentsDatabase`）；`App\Services\Comment\EmoteResolver` | 表情包索引；`Comment::formatEmotes()` 通过 `text IN (...)` 还原完整映射 |
| `danmaku` | **始终主库 `sqlite`**（主库 26 表之一，不参与拆分） | `id INTEGER PK AUTOINCREMENT`、`video_id`、`cid`、`progress`（毫秒）、`mode default 1`、`color` 可空、`content`、`created_at not null`；索引 `danmaku_cid_index(cid)`、`danmaku_video_id_index(video_id)` | `App\Models\Danmaku` | 历史遗留弹幕行；`DanmakuFileStore` 读/合并/迁移清理；`DanmakuService` 统计 |
| `danmaku_files` | **始终主库 `sqlite`**（主库 26 表之一） | `cid INTEGER PK`（非自增）、`video_id INTEGER`、`count integer default 0`、`path varchar`、`updated_at datetime`；索引 `danmaku_files_video_id_index(video_id)` | `App\Models\DanmakuFile` | 弹幕文件索引（cid → 条数/相对路径）；`GET /api/danmaku` 计算 ETag、详情/列表统计 |
| 磁盘弹幕文件 | `config('danmaku.path', storage_path('app/public/danmaku'))` ← `DANMAKU_PATH` 环境变量；Docker 默认 `/app/storage/app/public/danmaku` | `{cid}.json.gz`，gzip 压缩的 JSON 数组，元素见 §1.5 | `App\Services\Danmaku\DanmakuFileStore`；静态路径 `/storage/danmaku/{cid}.json.gz` 由 Caddy 直出 | `GET /api/danmaku` 内部读文件；`/storage/danmaku/*` 为 Caddy 静态直出 |
| `settings` | 主库 `sqlite` | `id`、`name`（唯一）、`value varchar nullable`、`created_at`、`updated_at`；`Setting::$casts=['value'=>'json']` | `App\Services\SettingsService` → `App\Models\Setting` | 本模块只在异步任务/维护命令中读取 `download_comments_enabled`、`comment_download_config`、`danmaku_download_enabled`、`fav_exclude`、`fav_time_exclude`、`cookies_content`（见 §1.6） |
| `videos` / `video_parts` | 主库 `sqlite` | `videos.id`、`videos.comments_updated_at`、`videos.danmaku_downloaded_at`、`videos.type`；`video_parts.video_id`、`cid`、`page`、`danmaku_downloaded_at` | `App\Models\Video`（软删除）、`App\Models\VideoPart` | 评论端点仅用 `video_id` 过滤；弹幕端点用 `video_parts.cid` 定位分 P；`video_parts.danmaku_downloaded_at` 由下载动作更新 |

### 0.2 本模块接口清单（固定结构见 §2）

| # | Method | Path | Controller@Method | 归属小节 |
| --- | --- | --- | --- | --- |
| 1 | `GET` | `/api/videos/{id}/comments` | `VideoController@comments`（`routes/api.php:55`） | §2.1 |
| 2 | `GET` | `/api/comments/{rootId}/replies` | `VideoController@replies`（`routes/api.php:57`） | §2.2 |
| 3 | `GET` | `/api/danmaku` | `VideoController@danmaku`（`routes/api.php:19`） | §2.3 |
| 4 | `POST` | `/api/videos/{id}/update-danmaku` | `VideoController@updateDanmaku`（`routes/api.php:62`） | §2.4 |
| 5 | `POST` | `/api/videos/{id}/update-comments` | `VideoController@updateComments`（`routes/api.php:63`） | §2.5 |
| 6 | `POST` | `/api/videos/{id}/danmaku/refresh` | `VideoController@refreshDanmaku`（`routes/api.php:18`） | §2.6 |

跨模块直接消费本模块数据/文件、或写入本模块表的路由（完整契约以对应子文档为准）：`GET /api/videos/{id}`（`danmaku_count`）、`GET /api/videos`（`sort=danmaku`）、`GET /api/fav/{id}/videos`（轻量 `danmaku_count`）、`GET /api/system/info`（缓存统计）、`POST /api/system/maintenance/run-command`（维护命令）、`DELETE /api/videos/{id}`（永久删除级联清理）；以及 Caddy 静态直出 `GET /storage/danmaku/{cid}.json.gz`。见 §3。

### 0.3 重点核对结论（先看）

1. **评论输出是 `Comment::toArray()` 深度定制后的 Eloquent 结果，不是原始 DB 行**：`uname`/`avatar` 为空时用预加载的 `comment_user` 回填；顶层 `avatar` 与 `pictures`/`emotes` 中的 `/storage/...` 会经 `asset()` 变为浏览器地址（根部署为 `http(s)://<host>/storage/...`，子路径部署为 `{base}/storage/...` 根相对地址）；`comment_user` 关系本身**不经过**该转换（其 `avatar` 保持数据库原样，通常是相对 `/storage/...`）。`is_top` 经 `boolean` cast 输出 `true/false`；`ctime`/`created_at`/`updated_at` 默认序列化为 UTC ISO-8601（`Asia/Shanghai` 的 `2025-06-14 12:00:00` → `2025-06-14T04:00:00.000000Z`）。
2. **`emotes` 是“对象或数组”的双形态字段**：非空旧版完整映射与新版 key 列表展开后的结果都是 JSON 对象 `{"[doge]":{"webp":"...","raw":"..."}}`；空/全部解析不到时输出 JSON 数组 `[]`（不是 `{}`）。`pictures` 始终 JSON 数组（空为 `[]`）。`Comment` 无 `$appends`、无 `$hidden`。
3. **`withCount('replies')` + 手动 `setRelation('replies', ...)` 只出现在主评论分页**：主评论每条一定带 `replies_count`（int，含所有 `root = 主评论.rpid` 的行）和 `replies`（按 `like desc` 取前 5 条的完整 Comment 数组，可为 `[]`）；`/replies` 分页项**不带** `replies_count`/`replies`。子评论查询只按 `root = rpid/rootId` 过滤，**没有 `video_id` 条件**；主评论查询才按 `video_id` + `root=0`。
4. **分页无参数校验、`next_page_url` 会丢 `per_page`**：`per_page` 直接取自 `request->input('per_page', 20|10)`；传非数字字符串/负数在 `LengthAwarePaginator` 内抛异常 → HTTP 500（不是 422）；`per_page=0` 会回落模型默认 `15`。`page` 非正整数回落 1。分页 URL 只带 `?page=N`（不保留 `per_page` 等其他 query）。
5. **拆分路由只看运行期标记文件是否存在**：`comments_db_split_active()` 用进程级静态缓存 `CommentsSplitState::$active`；`docs/refactor/comments-db-split.json` 只是样例，运行时标记默认位于 `dirname(DB_DATABASE)/comments-db-split.json`（Docker 即 `/data/comments-db-split.json`，可被 `COMMENTS_DB_MARKER` 覆盖）。只有 `Comment`/`CommentUser`/`Emote` 三个模型通过 `UsesCommentsDatabase` 路由；`Danmaku`/`DanmakuFile` 始终主库。长驻 worker（Octane/FrankenPHP）切换/回滚后需重启 worker 或调用 `comments_db_split_flush()` 才能感知；**多个维护命令存在 raw `DB::` 未走 `comments_db()` 的跨库缺陷**（见 §1.1、§4）。
6. **`GET /api/danmaku` 读盘文件由配置路径按 `cid` 推导，完全不读 `danmaku_files.path`**：`{DANMAKU_PATH}/{cid}.json.gz` 优先，另把 `danmaku` 表遗留行并入并按 `id` 去重（同 id 后出现的遗留行值覆盖文件值，但保留首次出现位置）；损坏/缺失/解压失败均返回 `[]` 并 `Log::error`。ETag = `md5(cid|file.count|file.updated_at.timestamp|legacyCount)`，加引号返回；`If-None-Match` 严格相等才 304；转换结果缓存 `danmaku:conv:{cid}:{etag}` TTL 604800s。缺 `id`/`id=0` 等假值返回 **HTTP 200** `{code:1,message:'CID 参数不能为空',data:[]}`。
7. **弹幕直接静态暴露**：`deploy/Caddyfile` 把 `/storage/*` 交给 `file_server` 读 `public/storage`，不经过 Laravel/`EnsureSsoAuthenticated`，因此 `GET /storage/danmaku/{cid}.json.gz` 无应用鉴权（Caddy 原生支持 Range；API `/api/danmaku` 不涉及 Range）。
8. **只读开关不对称**：`BILIBILI_SETTING_READ_ONLY=true` 时 `POST /danmaku/refresh` 在控制器入口 `abort(403)`；`POST /update-danmaku`、`POST /update-comments` **完全不检查**只读开关；`GET /danmaku`、`/comments`、`/replies` 也不受影响。
9. **异步投递口径差异**：`POST /update-danmaku` → 每个 part `DownloadDanmakuJob` 到 `fast` 队列（覆盖 job 构造函数里的 `slow`）；`POST /update-comments` → `DownloadCommentsJob` 到 `fast`（覆盖默认 `comments`）；`POST /danmaku/refresh` → `DownloadDanmakuJob` 默认留在 `slow` 队列，第 `index` 个 part（从 0 起）延迟 `index` 分钟。`DownloadCommentsJob::handle` 先读 `settings.download_comments_enabled`（缺失按 `'on'`，非 `'on'` 直接跳过）；`DownloadDanmakuAction` 读 `fav_exclude`/`fav_time_exclude` 做排除且手动/自动任务均不检查 `danmaku_download_enabled`。
10. **前端真实调用**：`resources/js/api/video.ts` 的 `getVideoDanmaku(id)` 请求 `/api/danmaku?id=${id}`（调用方传 `part.id`，即普通视频的 `video_parts.cid`；音频为 `audio_parts.sid`）；`VideoView.downloadDanmaku` 把返回的**已转换**数组按 `time` 排序后序列化为 JSON 下载；`VideoComments.vue` 用分页 `data/total/next_page_url` 无限滚动；`VideoCommentItem.vue` 展开回复用 `/api/comments/{rpid}/replies?page=&per_page=10` 并读 `data/total`。

---

## 1. 评论库拆分路由、数据模型与文件存储精确规则

### 1.1 `comments-db-split.json` 与连接路由

**连接配置**（`config/database.php:32-38,42-55,61-79`）：

| 项 | 主库 `sqlite` | 评论库 `sqlite_comments` |
| --- | --- | --- |
| `database` | `env('DB_DATABASE', database_path('database.sqlite'))`；Docker 为 `/data/database.sqlite` | `env('COMMENTS_DB_DATABASE', dirname(env('DB_DATABASE', database_path('database.sqlite'))).'/comments.sqlite')`；样例 `/data/comments.sqlite` |
| `foreign_key_constraints` | `env('DB_FOREIGN_KEYS', true)`（主库 `comments` 有 FK，级联依赖开启） | **`false`**（拆分库 `comments` 无外键；跨库 FK 不成立） |
| PRAGMA | `journal_mode=wal`（`DB_JOURNAL_MODE`）、`busy_timeout=5000`（`DB_BUSY_TIMEOUT`）、`synchronous=normal`（`DB_SYNCHRONOUS`）；由 `App\Database\PragmaConnector` 在连接建立时执行，另含 `foreign_keys`、`wal_autocheckpoint=2000`、`journal_size_limit=67108864`、主库 `cache_size=-8000`、`temp_store=1`、`mmap_size=33554432` | 同款 WAL/busy/sync；`cache_size=-4000`（约 4MB 页缓存） |
| 拆分标记 | — | `config('database.comments_split_marker')`：`env('COMMENTS_DB_MARKER', dirname(env('DB_DATABASE', database_path('database.sqlite'))).'/comments-db-split.json')` |

**路由判定**（`app/Helper/Helper.php:164-211`、`app/Traits/UsesCommentsDatabase.php:12-17`）：

- `comments_db_marker_path()` 返回上述标记路径；`comments_db_split_active()` 首次调用执行 `file_exists()` 后把结果写入 `CommentsSplitState::$active`（进程级缓存，后续请求不再 stat 文件）；`comments_db_split_flush()` 置 `null`。
- **只检查文件是否存在**，不解析内容；0 字节、非法 JSON、空对象文件同样会激活拆分。
- 激活时：`comments_db()` 返回 `DB::connection('sqlite_comments')`；`Comment`/`CommentUser`/`Emote` 通过 `UsesCommentsDatabase::getConnectionName()` 返回 `sqlite_comments`；未激活时返回主库默认连接（`parent::getConnectionName()` / `config('database.default')`）。
- `Danmaku`、`DanmakuFile` **没有**该 trait，永远走默认主库连接（即使拆分激活）。
- 原生查询必须显式走 `comments_db()`；`DownloadAllComments`、`CommentsBackfillUsers`、`CommentsReclaimSpace` 等命令中仍存在 `DB::select/DB::affectingStatement/DB::table`（默认连接）与 `comments_db()` 混用，属于已知不一致（见 §4）。**Go 决策（已确认）：所有评论原生查询统一走权威评论库（`comments.sqlite`，标记不存在时回落主库），并对 DB busy/locked 做有限重试+退避。**
- **主库旧表**在拆分激活后仍保留（`schema_database.sql` 有 3 张同名表，含 FK）；`app:archive-legacy-comments --execute --drop` 可在校验后删除。删除后若强制回滚（`--force`）会读不到表。`comments` 拆分副本由 `SplitCommentsDb::stripForeignKeyClauses()` 去除 `FOREIGN KEY ... REFERENCES ...` 子句后建表（`SplitCommentsDb.php` 的 `recreateTargetSchema`）。
- 主库 `comments` 的 FK `ON DELETE CASCADE` 只作用于主库旧表；拆分激活后直接从主库删 `videos` **不会**级联删除 `comments.sqlite` 中评论，必须依赖应用层 `VideoService::purgeVideoData()`（其 `Comment::where('video_id',...)->delete()` 走 `Comment` 模型路由）或对应清理命令。
- **跨进程/长驻注意**：标记状态静态缓存不跨进程共享；Web worker（Octane/FrankenPHP worker）不会自动感知 CLI 写入/删除标记，需重启或调用 flush。切换/回滚命令本身在写入/删除标记后调用 `comments_db_split_flush()`，只影响其自身进程。

**运行期标记 JSON 精确形态**（由 `app:split-comments-db --execute` 在“复制 + 增量补偿 + 双重校验”全部通过后写入；`docs/refactor/comments-db-split.json` 为样例）：

```json
{
  "created_at": "2026-10-24 00:29:34",
  "source": "/data/database.sqlite",
  "target": "/data/comments.sqlite",
  "tables": {
    "comments": 8413489,
    "comment_users": 3068156,
    "emotes": 24903
  },
  "copied": {
    "comments": 8413529,
    "comment_users": 3068168,
    "emotes": 24903
  }
}
```

- 顶层键固定 5 个：`created_at`（写标记时的 `Y-m-d H:i:s` 本地时间字符串）、`source`（主库绝对路径）、`target`（评论库绝对路径）、`tables`（复制前快照行数，按表名）、`copied`（实际复制行数；ATTACH 快路径为 `src_split` 表 `count`，PHP 分批路径为累计插入数；**不包含**增量补偿 upsert 行数）。样例中 `copied > tables` 正是复制期间并发新增行被增量补偿（`updated_at >= startAt` 的 `updateOrInsert`）的体现；应用路由完全不读取该 JSON 内容，只判存在性。
- `app:split-comments-db` 选项：`--status`（只读报告，不建库不写标记）、`--execute`（opt-in：源为真实文件时 `ATTACH DATABASE ... AS src_split` + keyset 批量 `INSERT..SELECT`，源为 `:memory:` 等时 PHP 分批；复制 `sqlite_master` 中三表的表/索引/触发器/视图，剥 FK；双重校验=行数 + 内容聚合 + 随机 20 行逐字段 JSON 对比；任一失败中止且不写标记）、`--rollback`（删除标记，不删数据；主库三张旧表任一缺失时拒绝并返回 1，除非 `--force`）、`--force`（重建目标副本；仅删除 `comments.sqlite` 副本文件，绝不触碰主库）、`--chunk=20000`。
- **回滚不回流增量**：拆分激活后写入 `comments.sqlite` 的新评论/新用户不会自动同步回主库旧表；直接 `--rollback` 后 API 读主库旧表，新写入的数据“不可见”（命令自身提示）。`--rollback` 不删除 `comments.sqlite`，可作为对照或下次迁移起点。
- **校验算法细节**：`tableChecksum()` 取列清单中排除 `id`/`mid` 后的前 6 列做 `SUM(LENGTH(COALESCE(col,'')))`（不是全列校验）；随机抽样用 `inRandomOrder()->limit(20)` 逐字段 `json_encode` 比对；因此只保证抽样与部分长度聚合一致，不保证全量逐字段一致（迁移校验强度边界）。

### 1.2 本模块模型属性逐项核对

| 模型（源） | `$table` / 主键 | 连接 | 时间戳设置 | `$fillable` / `$guarded` | `$casts` | `$appends` / `$hidden` | 关系 / 访问器 |
| --- | --- | --- | --- | --- | --- | --- | --- |
| `App\Models\Comment`（`app/Models/Comment.php:11-113`） | 默认表 `comments` / `id`，自增 | `UsesCommentsDatabase`（拆分激活→`sqlite_comments`，否则默认） | 默认 `$timestamps=true`；`created_at`/`updated_at` 自动维护；`ctime` 为普通 datetime 列 | `$guarded=[]`（全可批量赋值）；无 `$fillable` | `ctime=>datetime`；`pictures=>array`；`emotes=>array`；`is_top=>boolean` | `$appends` 无；`$hidden` 无 | `video()` belongsTo `Video`（`video_id`→`videos.id`，本模块未预加载）；`replies()` hasMany `Comment`（外键 `root`→本地 `rpid`）并 `orderBy('like','desc')`；`commentUser()` belongsTo `CommentUser`（`mid`→`mid`）；重写 `toArray()`（§1.3） |
| `App\Models\CommentUser`（`app/Models/CommentUser.php`） | `comment_users` / `mid`，`$incrementing=false`（非自增） | `UsesCommentsDatabase` | `CREATED_AT=null`、`UPDATED_AT='updated_at'`、默认 `$timestamps=true`（只维护 `updated_at`） | `$fillable=['mid','uname','avatar','updated_at']` | `mid=>integer` | 无 appends / hidden | 无显式关系；nullable `updated_at` 经 Eloquent 日期序列化为 ISO UTC 或 `null` |
| `App\Models\Emote`（`app/Models/Emote.php`） | 默认表 `emotes` / `id`，自增 | `UsesCommentsDatabase` | 默认 timestamps（表有 `created_at`/`updated_at`） | `$guarded=[]` | 无 | 无 | 无；`EmoteResolver` 只查询 `text,filename` |
| `App\Models\Danmaku`（`app/Models/Danmaku.php`） | `danmaku` / `id`，自增 | 默认主库（无 trait） | `UPDATED_AT=null`；`protected $createdAt='created_at'` 为模型自定义属性（Laravel 实际时间戳常量默认 `created_at`/`updated_at`，本表只有 `created_at`） | `$fillable=['id','video_id','cid','progress','mode','color','content','created_at']` | 无 | 无 | 无显式关系（`VideoPart::danmakus()` 在 `VideoPart` 侧定义 hasMany Danmaku `cid`→`cid`） |
| `App\Models\DanmakuFile`（`app/Models/DanmakuFile.php`） | `danmaku_files` / `cid`，`$incrementing=false` | 默认主库（无 trait） | `CREATED_AT=null`；默认 `UPDATED_AT='updated_at'` | `$fillable=['cid','video_id','count','path','updated_at']` | `cid=>integer`、`video_id=>integer`、`count=>integer`、`updated_at=>datetime` | 无 | 无显式关系；`updated_at` 序列化为 ISO UTC 或 `null`（仅内部 ETag 计算用） |

> `Setting`（`app/Models/Setting.php`）在本模块只作只读依赖：`id` PK、`name` 唯一、`value` cast `json`、默认 timestamps；详见 §1.6。

### 1.3 `Comment::toArray()` 精确输出变换（`app/Models/Comment.php:50-112`）

`parent::toArray()` 先得到全部 DB 列（含 casts 结果：`ctime` 为 Carbon，`pictures`/`emotes` 为 PHP 数组，`is_top` 为 bool）+ 已加载关系（蛇形键，如 `comment_user`、`replies`）。随后按顺序执行：

| 字段 | DB 原始列 / 可能值 | `toArray()` 处理 | 最终 JSON 类型与可空 |
| --- | --- | --- | --- |
| `id` | INTEGER PK | 原样 | number，非空 |
| `video_id` | INTEGER NOT NULL | 原样 | number，非空 |
| `rpid` | INTEGER UNIQUE NOT NULL | 原样 | number，非空 |
| `oid` | INTEGER NOT NULL | 原样 | number，非空 |
| `mid` | INTEGER NOT NULL | 原样 | number，非空 |
| `uname` | varchar NOT NULL；新数据通常 `''` | 若 `uname==''` 或 `avatar==''`，取已加载或懒加载的 `commentUser`；仅当当前值为空时回填 `uname`/`avatar`；最后 `?? ''` | string，永远非 null（无用户且行内为空 → `""`） |
| `avatar` | varchar NOT NULL；新数据通常 `''`；旧值可能是 `/storage/...` 或外链 | 同上回填用户 `avatar`；若结果以 `/storage/` 开头则 `asset()` 转成根相对/绝对地址；外链 `https://...` 原样保留 | string，永远非 null；本字段会被 `asset()` 转换 |
| `content` | text NOT NULL | 原样（不转义、不改写） | string |
| `like` | integer default 0 | 原样 | number |
| `root` | integer default 0 | 原样（主评论 0；子评论为主评论 rpid） | number |
| `parent` | integer default 0 | 原样（回复目标 rpid，可为 0 或主评论 rpid） | number |
| `ctime` | datetime 可空 | `datetime` cast → Carbon；经 Eloquent `serializeDate` → Carbon `toJSON()` | string（UTC ISO-8601 `YYYY-MM-DDTHH:MM:SS.uuuuuuZ`）或 `null` |
| `created_at` | datetime 可空 | Eloquent 时间戳日期 cast → 同上 | ISO UTC string 或 `null` |
| `updated_at` | datetime 可空 | 同上 | ISO UTC string 或 `null` |
| `pictures` | text 可空，JSON 文本 | `array` cast（`json_decode(..., true)`）；`formatDualPaths()` 遍历：`{webp,raw}` 对象中 `/storage/` 开头的值转 `asset()`；旧版字符串 `/storage/` 开头也转 `asset()`；其他外链原样 | array；null/非法 JSON→`[]`；非空为 `[{webp:string, raw?:string}, ...]` 或旧字符串数组；空为 `[]` |
| `emotes` | text 可空，JSON 文本 | `array` cast；`formatEmotes()`：若 `array_is_list($emotes)`（新版 key 列表，含 `[]`）→ `EmoteResolver::expand()` 反查 `emotes` 表还原映射（解析不到 key 跳过）；再 `formatDualPaths($emotes)` 对 `webp`/`raw` 中 `/storage/` 路径 `asset()` | **非空映射 → JSON object** `{"[doge]":{"webp":"...","raw":"..."}}`；空、旧 `{}`/`[]`、或全部解析不到 → **JSON array `[]`**（PHP 空数组） |
| `is_top` | tinyint(1) default 0 | `boolean` cast（`(bool)$value`） | boolean `true`/`false`（不是 0/1） |
| `comment_user`（关系键） | `with('commentUser')` 加载的 `CommentUser` 或 null | `parent::toArray()` 序列化关系时使用 `CommentUser::toArray()`：原始列，**不会**做 `asset()`、**不**受 `Comment::$casts` 影响 | object `{mid:int, uname:string, avatar:string, updated_at:ISO string|null}` 或 `null`（无对应 `comment_users.mid`） |
| `replies_count`（仅主评论分页） | `withCount('replies')` 子查询 | 整数聚合，key 蛇形 `replies_count` | number（0 也输出） |
| `replies`（仅主评论分页） | 手动 `setRelation('replies', Comment::where('root',$rpid)->with('commentUser')->orderBy('like','desc')->limit(5)->get())` | 每项递归走 `Comment::toArray()`；子项无 `replies_count`/`replies`，但带自己的 `comment_user` | array（无回复为 `[]`） |
| `replies`（`/replies` 端点） | 不加载该关系 | 无此键 | — |
| `video` | 不加载 | 无此键 | — |

**其他重要细节**：

- `EmoteResolver::toDualPaths()` 真实返回值：`filename` 以 `.webp` 结尾时 `webp='/storage/emotes/{base}.webp'`、`raw='/storage/emotes/{filename}'`（二者字符串相同，如 `doge.webp` → 两个都是 `/storage/emotes/doge.webp`）；`filename` 非 `.webp`（gif/png）时 `webp=raw='/storage/emotes/{filename}'`。因此**当前实现下 `EmoteResolver` 输出的 `webp` 与 `raw` 始终相等**（旧版评论行内未压缩的映射才可能出现 `webp=md5.webp`、`raw=md5.png` 不同）。`Comment::toArray()` 再在此基础上做 `asset()`。
- `asset()` 结果：根部署（`$base === ''`）使用当前请求 root，输出如 `http://localhost/storage/avatars/new.webp`（或实际域名 https）；子路径部署（`$base='/mybili'`）由 `ApplyBasePathMiddleware` 设 `asset_url`/根相对，输出 `/mybili/storage/...`；若 `ASSET_URL` 已显式配置，中间件不覆盖，以其为准。
- `uname`/`avatar` 回填只影响顶层字段，不回写数据库；`CommentUser` 的 `avatar` 原始相对路径不会变成绝对地址。
- `$hidden` 为空，所以 `comment_user`/`replies` 等关系全部出现在响应里；若关系未加载（如某代码直接 `Comment::find()` 且行内有 `uname/avatar`），`toArray()` 仍可能懒加载 `commentUser` 回填顶层，但不会在返回数组补出 `comment_user` 键。
- 前端当前未消费 `comment_user`、`rcount`（后端不返回 `rcount`）；它消费顶层 `avatar/uname/is_top/content/pictures/emotes/ctime/like/replies/replies_count/mid/parent`；`VideoCommentItem.vue:58` 的 `reply.member?.uname` 因后端无 `member` 字段恒回落 `'用户'`。

### 1.4 `EmoteResolver` 精确解析规则（`app/Services/Comment/EmoteResolver.php`）

- 单例（`AppServiceProvider::register()` 注册 `$this->app->singleton(EmoteResolver::class)`），内部 `private array $cache`（`text => ['webp'=>..., 'raw'=>...] | null`）；**长驻 worker 下跨请求保留**，新增/修改 `emotes` 表数据或先前标记为 null 的 key 不会自动刷新，需重启 worker（普通 PHP 生命周期随请求销毁）。
- `prime(array $texts)`：过滤非字符串/空串/已在 cache 的 key，去重后若仍有 `$missing` 执行一次 `Emote::query()->whereIn('text', $missing)->get(['text','filename'])`；先把所有 `$missing` 置 `null`，再把查到的行 `$cache[$row->text] = toDualPaths($row->filename)`（若 `text` 有重复多行，查询返回顺序中最后一行覆盖）。
- `expand(array $keys)`：先 `prime($keys)`；遍历 `$keys`，非 string 跳过；命中非 null 值写入 `$result[$key]`；未命中/非 string 跳过。返回值是关联数组，空时 `[]`。
- `resolve(string $text)`：cache miss 时 `prime([$text])`，返回 `$cache[$text] ?? null`。
- 查询连接：`Emote` 模型使用 `UsesCommentsDatabase`，拆分激活时查 `sqlite_comments`，否则主库。
- `Comment::toArray()` 仅在 `emotes` 为 list 时调用 `expand`；旧版关联映射不查表，`formatDualPaths()` 只做路径转换。
- 写入侧（`DownloadCommentsAction` + `CommentImageService`）：下载到的表情完整映射 `{text: {webp, raw}}` 在**全部值均为带 `webp` 的数组**时压缩为 `array_values(array_keys($emotes))` 存入 `comments.emotes`（JSON 数组）；`emotes` 表 `Emote::firstOrCreate(['url_hash'=>md5(url)], ['filename'=>$paths['webp'], 'text'=>$text])`（`filename` 存优化后文件名）；写入仍走 `Emote` 模型 → 拆分时进 `comments.sqlite`。`comments-reclaim-space` 对旧映射执行同样压缩，且要求所有 key 能在 `emotes` 表解析才压缩；压缩后因 `EmoteResolver` 只读 `filename`，旧 `raw` 原图路径不会再输出（若旧评论行内 `raw` 与 `webp` 不同，压缩后二者变为相同，属于单向瘦身影响）。

### 1.5 弹幕文件存储与读取精确规则（`app/Services/Danmaku/DanmakuFileStore.php`）

**路径解析**：

- `basePath()`：`config('danmaku.path', storage_path('app/public/danmaku'))`，即 `env('DANMAKU_PATH', ...)`；每次调用时若目录不存在会 `@mkdir($path, 0755, true)`（**读接口也会触发建目录尝试**），返回配置路径字符串（不校验 mkdir 是否成功）。
- `filePath($cid)`：`basePath() . DIRECTORY_SEPARATOR . $cid . '.json.gz'`；不读取 `danmaku_files.path`；不校验 cid 是否在 `danmaku_files`/`danmaku` 存在。
- 默认 Docker 路径 `/app/storage/app/public/danmaku`；`entrypoint.sh:35-38` 启动时预创建；`docker-compose.yml` 映射 `./storage/app/public:/app/storage/app/public`；`DANMAKU_PATH` 可指向其他持久化目录（此时 `/storage/...` Caddy 静态映射失效，只能走 API）。
- `danmaku_files.path` 由 `save()` 的 `touchIndex()` 写入：若绝对文件路径位于 `storage_path('app/public').'/'` 下，记录相对路径并统一 `/`（默认 `danmaku/{cid}.json.gz`）；否则记录绝对路径。**仅作元数据/统计/排查用途，读取不依赖它**。

**文件格式**（`save()` 写入）：

- `contents = gzencode(json_encode($merged, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 6)`；先写同目录 `{path}.{uniqid('tmp', true)}` 再 `rename` 原子替换；`writeAtomic` 失败或 `json_encode` 失败抛 `\RuntimeException`（不会静默丢弃）。
- 文件 JSON 是数组，每个元素经 `dedupe()` 归一化为固定 5 键：`{id: int|string|null, progress: int(毫秒), mode: int(默认 1；null→1), color: int(默认 16777215；null→默认), content: string}`；`save()` 先过滤 `empty($item['content'])` 的条目（注意 PHP `empty('0') === true`，内容为 `"0"` 也会被过滤），再与现有文件内容 + `danmaku` 遗留行合并去重。
- 去重键：`isset($item['id']) && $item['id'] !== '' && $item['id'] !== null` → `'i:'.$id`；否则 `'s:'.md5($content.'|'.($progress ?? '').'|'.($mode ?? ''))`。重复 key 时后出现项覆盖值但保留先出现顺序；`$result` 最终 `array_values()`。`content` 经 `scrubUtf8()`：合法 UTF-8 原样，非法字节用 `mb_scrub(...,'UTF-8')` 替换为 U+FFFD。
- `save()` 成功后：`DanmakuFile::updateOrCreate(['cid'=>$cid], ['video_id'=>$videoId,'count'=>$count,'path'=>$relative,'updated_at'=>now()])`（**若调用方不传 `$videoId`，会把已有 `video_id` 覆盖为 `null`**），随后 `Danmaku::query()->where('cid',$cid)->delete()` 清理该 cid 遗留行（无模型事件，统计缓存不自动变更）。`save()` 返回最终合并条数 `count($merged)`（含已有文件+遗留+新数据去重后条数）。

**读取与合并**：

- `exists($cid)`：`is_file(filePath)`。
- `read($cid)`：文件不存在 → `[]`；`file_get_contents` 失败 → `Log::error('[弹幕存储] 弹幕文件读取失败', ['cid','path'])` → `[]`；`str_starts_with($raw,"\x1f\x8b")` 时 `gzdecode`，否则按明文 JSON（防御性兼容未压缩）；解压失败 → `Log::error('[弹幕存储] 弹幕文件解压失败')` → `[]`；`json_decode($json, true)` 结果非数组 → `Log::error('[弹幕存储] 弹幕文件内容损坏')` → `[]`；成功 `array_values($items)`（JSON 对象也会被取 values）。
- `legacyRows($cid)`：`Danmaku::query()->where('cid',$cid)->get(['id','progress','mode','color','content'])->toArray()`（主库 `danmaku`；无排序条件；返回 5 字段）。
- `merged($cid)`：`array_values(dedupe(array_merge(read($cid), legacyRows($cid))))`。顺序：文件条目按文件内顺序在前，数据库遗留行按查询返回顺序追加；同 id 时遗留行值覆盖文件值但位置保持在文件原位置；无 id 条目按内容指纹去重。每项都会补全 `id/progress/mode/color/content` 5 键。
- `delete($cid)`：删除文件（存在则 `@unlink`）、`DanmakuFile::where('cid',$cid)->delete()`、`Danmaku::where('cid',$cid)->delete()`；`deleteMany($cids)` 逐个串行执行；均无模型事件。
- `totalFileCount()`：`(int) DanmakuFile::sum('count')`（主库）。

### 1.6 本模块涉及的 `settings` 键与 JSON 编解码

`settings.value` 是 **JSON 文本列**（`Setting::$casts=['value'=>'json']`）：写标量 PHP 字符串 `'on'` 时物理存 `"on"`（带双引号），读取经 `json_decode` 回到 PHP 字符串 `on`；数组写为 JSON 对象/数组。`SettingsService::get($name)` 行不存在返回 `null`。若外部直接写裸 `on`（非 JSON 文本），读取 cast 失败得到 `null`，带 `?? 'on'` 的消费方会把它当作 `'on'`（开启）；Go 写入必须走 JSON 编码。

| key | DB `value` 物理形态（示例） | `SettingsService::get` 解码后 | 本模块消费位置与精确判定 |
| --- | --- | --- | --- |
| `download_comments_enabled` | `"on"` / `"off"`（JSON string） | `'on'` / `'off'` / `null` | `DownloadCommentsJob::handle` 与 `app:download-all-comments`：`get(...) ?? 'on'`，严格 `!== 'on'` 才跳过；即缺失/裸 `on`（解 null）按开启；`"off"` 跳过。`saveSettings` 校验 `required|string|in:on,off`；GET 预设默认 `'on'` |
| `comment_download_config` | JSON object，如 `{"auto_update":true,"percent":3,"incremental":20,"limit":0,"max_videos":0,"interval":0,"sleep":0}` | assoc array；缺失 `null` | 仅 `routes/console.php` 的 `comments_download` 定时任务消费；`SettingsController` 校验各字段范围（`auto_update boolean`、`percent 1..100`、`incremental 0..1000`、`limit 0..20000`、`max_videos 0..5000`、`interval 0..3600`、`sleep 0..60`）；GET 预设默认如左；`DownloadAllComments` 本体不读此键（由调度器转 CLI 参数） |
| `danmaku_download_enabled` | `"on"` / `"off"` | `'on'` / `'off'` / `null` | 仅 `VideoPartDanmakuDownload` 监听器（事件驱动自动下载）检查 `get(...) != 'on'` 跳过；手动 HTTP `update-danmaku`/`refresh` **不检查**该键；`saveSettings`/GET 默认同左；`app:danmaku-download` 命令当前也不检查 |
| `fav_exclude` | `{"enabled":false,"selected":[]}` | assoc array；缺失 `null` | `DownloadDanmakuAction` 经 `DownloadFilterService::shouldExcludeByVideo()` → `shouldExcludeByFav($favId)`：`!$favExclude || $favExclude['enabled']===false` 不排除；`in_array($favId,$selected)`（订阅用 `-$sub->id` 负 ID）排除。若对象 `enabled=true` 但缺 `selected` 键会 PHP warning |
| `fav_time_exclude` | `{"custom_date":"","type":"off"}` | assoc array；缺失 `null` | `DownloadDanmakuAction` 经 `shouldExcludeByFavTime()`：缺失或 `type==='off'` 不排除；`1m/3m/6m` 用当前时间减月数 `startOfDay`；`custom` 用 `custom_date`（`Y-m-d`）；比较 `videos.fav_time`（空回退 `pubtime`，Unix 秒）`< cutoff` 排除；`saveSettings` 校验 `type in:off,1m,3m,6m,custom`、`custom_date required_if:type,custom|date_format:Y-m-d` |
| `cookies_content` | JSON string（Netscape Cookie 文本全文，如 `"# Netscape HTTP Cookie File\n..."`） | 原始文本字符串；缺失 `null` | 本模块异步任务经 `BilibiliService`（`DanmakuClient`/`CommentClient`/`VideoClient`）读取；`parse_netscape_cookie_content()` 按行拆 7 列 tab；空内容在 `BILIBILI_IGNORE_COOKIES` 非真时抛 `InvalidArgumentException('Cookie 内容不能为空')`；无效/缺 Cookie 会导致任务失败/重试；该键不在 `GET /api/settings` 预设中，仅 Cookie 上传接口写入 |

> 其他（`multi_partition_download_enabled`、`name_exclude`、`size_exclude`、`duration_*_exclude`）由视频/音频下载链路消费，本模块的弹幕动作只直接使用上表中的 `fav_exclude`/`fav_time_exclude`；`DownloadDanmakuAction` 不调用 `shouldExcludeByName/Size/Duration`。

---

## 2. 本模块核心接口契约（固定五段结构）

### 2.1 `GET /api/videos/{id}/comments`

#### （1）Method 与完整路径

- `GET /api/videos/{id}/comments`：Laravel `api` 前缀 + `routes/api.php:55`；无 route 参数约束，`VideoController@comments(Request $request, $id)`。

#### （2）鉴权要求与参数

- **鉴权链**：`api` 组中间件 `ForceJsonResponse`（强制 `Accept: application/json`、`Content-Type: application/json`）→ `ApplyBasePathMiddleware`（子路径前缀）→ 默认 `SubstituteBindings`（无 throttle）→ `EnsureSsoAuthenticated`。默认 `SSO_ENABLED=false` 且 `PASSWORD_LOGIN_ENABLED=false` 时完全放行；开启任一后需有效 `sso_ticket` Cookie（HMAC 验签、未过期；密码票据 `sub='password'` 还需 `pwd` 与当前密码指纹一致）。API Key（`X-API-Key`/Bearer/`apikey`）仅对 `api/cookie*` 生效，**不能**访问本接口。未登录时因路径以 `api/` 开头返回 **HTTP 401** JSON：`{"message":"Unauthenticated.","sso_redirect":"<base>/auth/sso/redirect 或 <base>/auth/login","login_redirect":"<同 sso_redirect>"}`；`read_only` 开关不作用于读接口。
- **无 CSRF**（api 组无 ValidateCsrfToken）；无 CORS 配置（同源调用）。

| 参数位置 | 名称 | 类型 | 必填 | 默认值 | 校验/规则 |
| --- | --- | --- | --- | --- | --- |
| path | `{id}` | string（未强类型） | 是 | — | **无校验**；原样传入 `Comment::where('video_id',$id)->where('root',0)`；不存在的视频不报 404，直接返回空分页（SQLite 整数列与非数字字符串不匹配） |
| query | `per_page` | mixed（字符串/数字） | 否 | `20` | **无校验**；直接 `$request->input('per_page',20)` → `paginate($perPage)`。实际行为：`per_page=0` 因 PHP 假值回落到模型默认 `15`；`per_page` 非数字字符串或负数在 `LengthAwarePaginator` 构造中抛异常 → **HTTP 500**（`{"message":"Server Error"}` 或 debug 栈），不是 422；建议只传正整数 |
| query | `page` | string/number | 否 | `1` | Laravel `PaginationState` 解析 `request->input('page')`：`filter_var(..., FILTER_VALIDATE_INT)!==false && >=1` 才采用，否则回落 1（`page=0`、`abc` → 1） |
| query 其他 | `sort`/`order` 等 | — | — | — | 本接口不读取其他 query；分页 URL 不保留其他 query（见下） |

#### （3）响应 JSON 精确结构

**外层：Laravel `LengthAwarePaginator::jsonSerialize()` 原样结构（14 个固定键，蛇形）**

| 字段 | JSON 类型 | 可空 | 说明 |
| --- | --- | --- | --- |
| `current_page` | number | 否 | 当前页（有效正整数，非法回落 1） |
| `data` | array | 否 | 主评论数组；空结果 `[]` |
| `first_page_url` | string | 否 | `<request.url>?page=1`；`request.url()` 为不含 query 的绝对 URL（代理/子路径剥离前缀时前端再经 `apiUrl()` 归一化） |
| `from` | number | 是 | 当前页第一条序号；空页 `null` |
| `last_page` | number | 否 | `max(ceil(total/per_page), 1)`；空结果也是 `1` |
| `last_page_url` | string | 否 | `?...page=<last_page>` |
| `links` | array | 否 | 元素 `{"url": string|null, "label": string, "active": bool}`；首项 `{"url":null,"label":"&laquo; Previous","active":false}`，中间页码项 label 为字符串页码、active 为布尔，末项 `{"url":null|string,"label":"Next &raquo;","active":false}`（`APP_LOCALE` 默认 en；`__('pagination.previous/next')` 实际返回 `&laquo; Previous` / `Next &raquo;`） |
| `next_page_url` | string | 是 | 有下一页时 `<path>?page=N+1`，最后一页/空页 `null`；**不携带 `per_page` 等 query**（控制器未 `withQueryString()`） |
| `path` | string | 否 | 当前请求的基础 URL（`request->url()`，不含 query；如 `http://localhost/api/videos/42/comments`） |
| `per_page` | number | 否 | 实际分页器 `perPage`（`(int)$perPage`；`per_page=0` 时为模型默认 15） |
| `prev_page_url` | string | 是 | 第 1 页/为空 `null`；否则 `?page=N-1` |
| `to` | number | 是 | 当前页最后一条序号；空页 `null` |
| `total` | number | 否 | 满足 `video_id` + `root=0` 的总行数（`getCountForPagination` 的 count） |

**`data[]` 主评论对象**：字段与类型全表见 §1.3。字段顺序为 DB 列顺序（`id, video_id, rpid, oid, mid, uname, avatar, content, like, root, parent, ctime, created_at, updated_at, pictures, emotes, is_top`），随后 `replies_count`、`comment_user`、`replies`（Eloquent 属性顺序 + 关系顺序；JSON key 顺序不影响语义）。关键点：`is_top` 必须是 `true`/`false`；`pictures` 数组；`emotes` 非空为对象、空为数组；`replies_count` 数字；`comment_user` 对象或 `null`；`replies` 数组（子项字段同主评论基础列 + `comment_user`，**无** `replies_count`/`replies`）。

**真实响应示例（根部署，`APP_TIMEZONE=Asia/Shanghai`；HTTP 200）**：

```json
{
  "current_page": 1,
  "data": [
    {
      "id": 8413529,
      "video_id": 42,
      "rpid": 900001,
      "oid": 123456,
      "mid": 233,
      "uname": "新用户",
      "avatar": "http://localhost/storage/avatars/a1b2c3d4.webp",
      "content": "很好看 [doge]",
      "like": 15,
      "root": 0,
      "parent": 0,
      "ctime": "2025-06-14T04:00:00.000000Z",
      "created_at": "2025-06-14T04:00:05.000000Z",
      "updated_at": "2025-06-14T04:00:05.000000Z",
      "pictures": [
        { "webp": "http://localhost/storage/comments/e5f6.webp", "raw": "http://localhost/storage/comments/e5f6.png" }
      ],
      "emotes": {
        "[doge]": { "webp": "http://localhost/storage/emotes/doge.webp", "raw": "http://localhost/storage/emotes/doge.webp" }
      },
      "is_top": true,
      "replies_count": 1,
      "comment_user": {
        "mid": 233,
        "uname": "新用户",
        "avatar": "/storage/avatars/a1b2c3d4.webp",
        "updated_at": "2025-06-14T04:00:05.000000Z"
      },
      "replies": [
        {
          "id": 8413530,
          "video_id": 42,
          "rpid": 900002,
          "oid": 123456,
          "mid": 233,
          "uname": "新用户",
          "avatar": "http://localhost/storage/avatars/a1b2c3d4.webp",
          "content": "补充 [doge]",
          "like": 3,
          "root": 900001,
          "parent": 900001,
          "ctime": "2025-06-14T04:10:00.000000Z",
          "created_at": "2025-06-14T04:10:02.000000Z",
          "updated_at": "2025-06-14T04:10:02.000000Z",
          "pictures": [],
          "emotes": {
            "[doge]": { "webp": "http://localhost/storage/emotes/doge.webp", "raw": "http://localhost/storage/emotes/doge.webp" }
          },
          "is_top": false,
          "comment_user": {
            "mid": 233,
            "uname": "新用户",
            "avatar": "/storage/avatars/a1b2c3d4.webp",
            "updated_at": "2025-06-14T04:00:05.000000Z"
          }
        }
      ]
    }
  ],
  "first_page_url": "http://localhost/api/videos/42/comments?page=1",
  "from": 1,
  "last_page": 2,
  "last_page_url": "http://localhost/api/videos/42/comments?page=2",
  "links": [
    { "url": null, "label": "&laquo; Previous", "active": false },
    { "url": "http://localhost/api/videos/42/comments?page=1", "label": "1", "active": true },
    { "url": "http://localhost/api/videos/42/comments?page=2", "label": "2", "active": false },
    { "url": "http://localhost/api/videos/42/comments?page=2", "label": "Next &raquo;", "active": false }
  ],
  "next_page_url": "http://localhost/api/videos/42/comments?page=2",
  "path": "http://localhost/api/videos/42/comments",
  "per_page": 20,
  "prev_page_url": null,
  "to": 1,
  "total": 21
}
```

> 示例用 1 条主评论混合展示字段形态（真实分页时 `data` 为当前页全部行、`from=1`、`to=20`）。`pictures` 的 `webp`/`raw` 在旧版未压缩评论中可能不同；经 `EmoteResolver` 输出的表情两者相同。Symfony `JsonResponse` 默认 `options=0`，物理文本中 `/` 与中文会被转义（如 `http:\/\/...`、`\u...`），JSON 语义等价。

**空结果示例（实测 `/api/videos/999999/comments`）**：HTTP 200，`data:[]`、`total:0`、`last_page:1`、`from:null`、`to:null`、`prev_page_url:null`、`next_page_url:null`，`first_page_url`/`last_page_url` 为 `...?page=1`，`links` 仍含 Previous(null)/页码 1(active true)/Next(null) 三项。

#### （4）数据库与文件读取逻辑

- 连接由 `Comment` 模型 `UsesCommentsDatabase` 决定：标记不存在 → 主库 `sqlite` 同名 `comments/comment_users`；标记存在 → `sqlite_comments`（`comments.sqlite`）。所有查询（主查询、`withCount` 子查询、`with('commentUser')`、回复查询、`Emote` 查询）均随各模型路由，同库内完成。
- 主查询 SQL 语义：`SELECT ... FROM comments WHERE video_id = ? AND root = 0 ORDER BY is_top DESC, like DESC LIMIT ? OFFSET ?`；总数为同条件 `COUNT(*)`；预期命中 `idx_video_root_top_like(video_id, root, is_top, like)` 及 `comments_video_id_root_like_index`。`withCount('replies')` 生成相关子查询 `SELECT count(*) FROM comments AS <hash> WHERE <hash>.root = comments.rpid`（关系 `replies` 外键 `root`；Laravel 会清空聚合子查询的 orders）。
- `with('commentUser')`：`SELECT * FROM comment_users WHERE mid IN (...)`（主评论 mid 集合），提供 `comment_user` 与顶层回填。
- 回复预加载（控制器逐条执行，不是 Eloquent eager load）：对每条主评论 `Comment::where('root', $comment->rpid)->with('commentUser')->orderBy('like','desc')->limit(5)->get()`；无 `video_id` 条件；按 `like desc`（无次级排序）；每条最多 5 条；预期命中 `idx_root_like(root, like)`。
- 表情预热：`primeEmoteResolver()` 把当前页主评论 + 全部嵌套回复（`pluck('replies')->flatten()` 会把 Collection 扁平化为 Comment 模型）中 `emotes` 为 list 的字符串 key 收集，调用一次 `EmoteResolver::prime()` → `SELECT text, filename FROM emotes WHERE text IN (...)`（拆分激活时查 `comments.sqlite`）。旧版关联映射不预热、不查表。
- 无 Redis/文件缓存参与本接口；无写操作/队列触发；`Comment` 未定义全局 scope / 软删除（无 `deleted_at` 条件）。

#### （5）边界与异常行为

- **空结果**：不存在的 `id`、无主评论、`root` 非 0 的评论都不报错，HTTP 200 + `data:[]`；**不返回 404**。
- **无 422 校验**：控制器未调用 `validate()`；`per_page` 非法仅可能表现为 500 或回退 15（见上表）；`page` 非法回落 1。
- **鉴权失败**：HTTP 401 JSON（§2.1(2)）；开启 `setting_read_only` 不影响本接口。
- **排序不确定性**：`is_top`/`like` 相同的主评论未指定次级排序（SQLite 不保证稳定顺序）；嵌套回复同理。
- **计数/嵌套不一致边界**：嵌套回复只取 5 条、`replies_count` 统计全部 `root=rpid` 行（不限制前 5）；`replies` 查询无 `video_id` 过滤；`replies_count` 不包含 `root` 非 `comment.rpid` 的孤立回复。
- **数据库故障**：拆分标记存在但 `comments.sqlite` 文件/表缺失、权限不可写、主库旧表已归档删除且未激活标记等，Sqlite 异常按 Laravel 500 返回 JSON `{"message":"Server Error"}`（`APP_DEBUG=true` 附带异常/文件/栈）；`ForceJsonResponse` 保证异常响应仍为 JSON。
- **前端依赖**：`VideoComments.vue` 用 `response.data.data`、`response.data.total`、`response.data.next_page_url`；首次请求无 `per_page`（用默认 20），滚动触底请求 `nextPageUrl`（绝对地址经 `lib/url.ts` 的 `apiUrl()` 去 origin + 补 `BASE`）；`VideoCommentItem.vue` 用 `replies` 与 `replies_count`（优先 `rcount || replies_count || replies.length`）展示“共 N 条回复”。

### 2.2 `GET /api/comments/{rootId}/replies`

#### （1）Method 与完整路径

- `GET /api/comments/{rootId}/replies`：`routes/api.php:57`；`VideoController@replies(Request $request, $rootId)`；`{rootId}` 实际是主评论的 `rpid`（字符串，无约束）。

#### （2）鉴权要求与参数

- 鉴权同 §2.1(2)：api 中间件链 + `EnsureSsoAuthenticated`；默认门禁关闭放行，开启后需有效 `sso_ticket` Cookie；未登录 401 JSON；API Key 不适用本路径；无 CSRF；`read_only` 不影响读。
- 请求参数：

| 位置 | 名称 | 类型 | 必填 | 默认 | 校验/规则 |
| --- | --- | --- | --- | --- | --- |
| path | `{rootId}` | string | 是 | — | 无校验；原样 `Comment::where('root',$rootId)`；不存在返回空分页，不 404 |
| query | `per_page` | mixed | 否 | `10` | 无校验；`$request->input('per_page',10)` → `paginate($perPage)`；非数字/负数 → 500；`0` 回落模型默认 15；非整数行为同 §2.1 |
| query | `page` | string/number | 否 | `1` | `PaginationState` 解析，非法/小于 1 回落 1 |

#### （3）响应 JSON 精确结构

- 外层同 §2.1(3) 的 14 键 Laravel 分页器结构（`current_page,data,first_page_url,from,last_page,last_page_url,links,next_page_url,path,per_page,prev_page_url,to,total`），`per_page` 默认 `10`；`next_page_url` 同样只带 `?page=N`、不保留 `per_page`；空结果返回 `data:[]`、`total:0`、`last_page:1`、`from/to=null`。
- `data[]` 每项为完整 `Comment` 模型经 `toArray()` 的结果（含基础 17 列 + `comment_user`），**不含** `replies_count` 与 `replies`（未 `withCount`、未 `setRelation`）；字段类型见 §1.3（`is_top` 布尔、`pictures` 数组、`emotes` 非空对象/空数组、`ctime`/`created_at`/`updated_at` UTC ISO 字符串或 null、`comment_user` 对象或 null）。子评论的 `root` 等于请求的 `rootId`；`parent` 为被回复评论的 rpid。
- 示例（HTTP 200，单条子评论）：

```json
{
  "current_page": 1,
  "data": [
    {
      "id": 8413530,
      "video_id": 42,
      "rpid": 900002,
      "oid": 123456,
      "mid": 233,
      "uname": "新用户",
      "avatar": "http://localhost/storage/avatars/a1b2c3d4.webp",
      "content": "补充 [doge]",
      "like": 3,
      "root": 900001,
      "parent": 900001,
      "ctime": "2025-06-14T04:10:00.000000Z",
      "created_at": "2025-06-14T04:10:02.000000Z",
      "updated_at": "2025-06-14T04:10:02.000000Z",
      "pictures": [],
      "emotes": {
        "[doge]": { "webp": "http://localhost/storage/emotes/doge.webp", "raw": "http://localhost/storage/emotes/doge.webp" }
      },
      "is_top": false,
      "comment_user": {
        "mid": 233,
        "uname": "新用户",
        "avatar": "/storage/avatars/a1b2c3d4.webp",
        "updated_at": "2025-06-14T04:00:05.000000Z"
      }
    }
  ],
  "first_page_url": "http://localhost/api/comments/900001/replies?page=1",
  "from": 1,
  "last_page": 1,
  "last_page_url": "http://localhost/api/comments/900001/replies?page=1",
  "links": [
    { "url": null, "label": "&laquo; Previous", "active": false },
    { "url": "http://localhost/api/comments/900001/replies?page=1", "label": "1", "active": true },
    { "url": null, "label": "Next &raquo;", "active": false }
  ],
  "next_page_url": null,
  "path": "http://localhost/api/comments/900001/replies",
  "per_page": 10,
  "prev_page_url": null,
  "to": 1,
  "total": 1
}
```

#### （4）数据库与文件读取逻辑

- 连接路由同 §2.1：`Comment` / `CommentUser` / `Emote` 均按拆分标记在 `comments.sqlite` 或主库同名表；`EmoteResolver` 的查询同连接。
- 查询：`Comment::where('root', $rootId)->with('commentUser')->orderBy('like','desc')->paginate($perPage)`；无 `video_id` 条件、无 `root=0` 条件、无 `is_top` 排序；预期命中 `idx_root_like(root, like)`。总数是同 `where root` 的 count。
- 表情预热：`primeEmoteResolver($replies->getCollection())` 收集当前页子评论中 list 形态 `emotes` key，调用一次 `Emote` 表查询。
- 无缓存、无写操作、无队列；无软删除/全局 scope。

#### （5）边界与异常行为

- 不存在的 `rootId`、非数字 `rootId`、评论不存在 → HTTP 200 + 空分页，**不返回 404**；无 422 校验。
- `per_page` 非法同 §2.1：非数字/负数 500，`0` 回落 15；`page` 非法回落 1。
- 排序仅 `like desc`，无次级排序；分页结果同点赞数顺序不稳定。
- 鉴权失败 401 JSON；DB 异常 500 JSON（`{"message":"Server Error"}` 或 debug 栈）。
- 前端：`VideoCommentItem.vue` 展开更多回复时调用 `axios.get('/api/comments/${comment.rpid}/replies', { params: { page, per_page: 10 } })`，读取 `response.data.data` 与 `response.data.total`（若有 total 则覆盖 `backendTotal`，否则显示此前 `replies_count`/`replies.length`），并重新初始化回复图片灯箱；不依赖 `next_page_url`，由组件自行按页码翻页。

### 2.3 `GET /api/danmaku`

#### （1）Method 与完整路径

- `GET /api/danmaku`：`routes/api.php:19`；`VideoController@danmaku(Request $request)`；无 path 参数；关键 query 参数名为 `id`，业务含义是分 P 的 `cid`（不是 `videos.id`）。

#### （2）鉴权要求与参数

- 鉴权同 §2.1(2)：默认门禁关闭放行；SSO/密码登录开启后需有效 `sso_ticket` Cookie；未登录 401 JSON；API Key 不适用 `api/danmaku`；`BILIBILI_SETTING_READ_ONLY` 不影响本读接口。
- 请求参数：

| 位置 | 名称 | 类型 | 必填 | 默认 | 校验/规则 |
| --- | --- | --- | --- | --- | --- |
| query（`input()`，query/body 合并） | `id` | mixed（数字/字符串） | 是 | — | 无 validate；`$cid = $request->input('id')`；`if (! $cid)` 把缺失、`""`、`"0"`、`0`、`null`、`false` 都视为缺失 → HTTP 200 `{code:1,message:'CID 参数不能为空',data:[]}`；非数字字符串会继续走查询（SQLite 查不到、文件名 `abc.json.gz`），最终 `code:0,data:[]` |
| 请求头 | `If-None-Match` | string | 否 | — | 与当前计算出的带引号 ETag **严格字符串相等**时才返回 304；`W/"..."`、多值列表、大小写/空白不同均不匹配 → 200 |

#### （3）响应 JSON 精确结构

**成功响应（HTTP 200）**：`Content-Type: application/json`；响应头 `ETag: "<32位md5>"`、`Cache-Control: max-age=60, public`（虽代码传 `public, max-age=60`，Symfony `ResponseHeaderBag` 规范化为 `max-age=60, public`）。JSON 体固定 2 键：

```json
{
  "code": 0,
  "data": [
    {
      "text": "第一条弹幕",
      "time": 45.811,
      "mode": 0,
      "color": "#FFFFFF",
      "border": false,
      "style": {}
    }
  ]
}
```

`data[]` 逐字段（由 `DanmakuConverterService::convertSingle()` 生成，固定 6 键）：

| 字段 | JSON 类型 | 可空 | 取值规则 |
| --- | --- | --- | --- |
| `text` | string | 否 | `content` 尝试 `json_decode`；若是数组且存在索引 `4`，返回 `(string)$decoded[4]`（B 站高级弹幕降级取文本），否则返回原始 `content` |
| `time` | number（float/int） | 否 | `round(progress / 1000, 3)`：毫秒转秒，保留 3 位小数；如 progress=45811 → 45.811，progress=0 → JSON `0`；源码缺失 progress 按 0 |
| `mode` | number（int） | 否 | B 站 mode 映射：`5` → `1`（顶部），`4` → `2`（底部），其他（1-3、6-9、任意其他）→ `0`（滚动）；不是原始 mode |
| `color` | string | 否 | `'#'.strtoupper(str_pad(dechex($color), 6, '0', STR_PAD_LEFT))`；默认色 16777215 → `#FFFFFF`，255 → `#0000FF`；若十进制值超过 6 位十六进制则原样超长（无截断） |
| `border` | boolean | 否 | 恒 `false` |
| `style` | object | 否 | PHP `new \stdClass()`，JSON 恒为 `{}`（不是 `[]`） |

**空数据响应（HTTP 200）**：`{"code":0,"data":[]}`（仍带 ETag/Cache-Control）。**缺 id 响应（HTTP 200，无 ETag/Cache-Control）**：`{"code":1,"message":"CID 参数不能为空","data":[]}`（`message` 中文原文）。**304 协商命中**：`response()->noContent(304)`，HTTP 304 无响应体（body 空），响应头仍带 `ETag` 与 `Cache-Control: max-age=60, public`。

**其他响应头/编码细节**：JSON 由 `response()->json(...)` 生成（Symfony `JsonResponse` 默认 `options=0`，`/`、中文在物理文本中可能转义）；本接口不设置 `Content-Encoding`，返回解码后的播放器 JSON（不是 gzip 文件）。304 只在进入成功分支计算 `$result` 之后判断，缺 id 分支永不 304。

#### （4）数据库与文件读取逻辑

- **没有 `comments.sqlite` 参与**：`Danmaku`、`DanmakuFile` 始终主库 `sqlite`；文件读取走 `DanmakuFileStore`。
- `DanmakuService::getConvertedDanmaku($cid)`：
  1. `danmakuEtag($cid)`：`DanmakuFile::where('cid',$cid)->first(['count','updated_at'])` + `Danmaku::where('cid',$cid)->count()`；`md5(implode('|', [$cid, $meta?->count ?? 0, $meta?->updated_at?->timestamp ?? 0, $legacyCount]))`。
  2. 缓存键 `danmaku:conv:{cid}:{md5}`；`Cache::get($cacheKey)` 若 `is_array` 直接作为转换结果（包括空数组 `[]` 也命中）；否则 `DanmakuFileStore::merged($cid)` 取原始数据 → `DanmakuConverterService::convert()` → `Cache::put($cacheKey, $converted, 604800)`（7 天）。缓存 store 由 `config('cache.default')` 决定（`.env.example` 为 `redis`，未配置默认 `database`）。
  3. 返回 `['data'=>$converted, 'etag'=>$md5]`；控制器拼 `$etag = '"'.$md5.'"'`。
- `merged($cid)`：`read($cid)`（§1.5：`{DANMAKU_PATH}/{cid}.json.gz`，gzip 或明文 JSON；错误返回 `[]` 并写入 `Log::error`）+ `legacyRows($cid)`（`danmaku` 表按 `cid` 取 `id,progress,mode,color,content`，无排序）→ `dedupe()` 按 `id`（无 id 按 `content|progress|mode` md5）去重，后者覆盖值但保留首次位置 → `array_values`。因此遗留行存在时会被并入，哪怕文件不存在；同一 `id` 在两处都存在时采用 **`danmaku` 表遗留行的值**、位置沿用文件顺序；`danmaku_files` 的 `count`/`updated_at` **只参与 ETag，不参与内容合并**。
- 文件目录：`basePath()` 在目录不存在时会尝试 `mkdir`（读接口也调用）；`filePath()` 不使用 `danmaku_files.path`；`DANMAKU_PATH` 可覆盖默认 `storage/app/public/danmaku`。
- 无数据库写入、无队列触发（读接口；仅可能创建弹幕目录/写错误日志）。

#### （5）边界与异常行为

- 缺失/空/0 的 `id`：HTTP 200 + `code:1`，不是 422/400；此时响应无 ETag/Cache-Control。
- 文件不存在/读取失败/解压失败/JSON 损坏：`read()` 返回 `[]`（损坏场景写 `laravel.log` 的 `[弹幕存储] ...` 错误），最终可能只返回遗留行或 `data:[]`；ETag 仍按元数据计算；若 `danmaku_files` 与 `danmaku` 均无记录则 ETag 为 `md5("{cid}|0|0|0")`。
- 文件与 DB 状态不一致：`danmaku_files` 有记录但文件缺失 → ETag 仍含索引 `count/updated_at`，data 可能为空；文件存在但无索引 → ETag 按 0 元数据计算，缓存键可能与无文件状态相同（文件内容变化不会自动改变 ETag，除非索引更新）；同 cid 同时有文件与遗留行时 `danmaku_files.count + legacy` 的统计口径可能重复（见 §3.1），而本接口内容按 id 去重。
- 非数字/任意字符串 cid：不报错，查询无匹配、文件不存在 → `{"code":0,"data":[]}` 带 ETag；超大 cid 文件会整文件读入内存并解压后再 JSON 解码（无分页/流式；数万条弹幕时响应体较大）。
- `If-None-Match`：仅严格等于当前带引号 ETag 才 304；客户端缓存 `max-age=60` 秒；命中 304 时无 body，前端 `fetch` 需按 200 分支读取 `data.data`（当前 `getVideoDanmaku` 直接 `response.json()`，若浏览器 304 命中 fetch 会向缓存层重放 200 body，浏览器行为）。
- 其他 500：主库 SQLite 不可用/权限异常/缓存 store 异常时按 Laravel 500 JSON（`ForceJsonResponse` 保证 JSON）；`id` 传数组时 `(string)$cid` 产生 `"Array"` 与 PHP warning（仍可能走空结果）。

### 2.4 `POST /api/videos/{id}/update-danmaku`

#### （1）Method 与完整路径

- `POST /api/videos/{id}/update-danmaku`：`routes/api.php:62`；`VideoController@updateDanmaku($id)`（方法无 `Request` 参数，参数 `$id` 未强类型，来自 route 字符串）。

#### （2）鉴权要求与参数

- 鉴权同 §2.1(2)：api 门禁 + `sso_ticket`；默认关闭放行；开启后需登录 Cookie，API Key 不适用；未登录 401 JSON。
- **不检查** `services.bilibili.setting_read_only`（只读开关不影响本接口）；无 CSRF。
- 无 query/body 参数读取、无 `validate()`：不读 `per_page` 等；仅 path `{id}`。返回前不对 body 做任何解析（前端发送 `Content-Type: application/json` 但无 body）。

#### （3）响应 JSON 精确结构

固定业务信封 `{code, message}`（HTTP 状态始终 200；不同分支键不同）：

| 场景 | HTTP | 响应 JSON | 字段类型 |
| --- | --- | --- | --- |
| 成功派发（视频存在，所有 parts 已 dispatch） | 200 | `{"code":0,"message":"弹幕更新任务已优先插队执行"}` | `code` number 0；`message` string |
| 视频不存在/已软删除 | 200 | `{"code":404,"message":"Video not found"}` | `code` number 404（不是 HTTP 404） |
| 派发抛 `\Exception` | 200 | `{"code":500,"message":"任务投递失败: <异常消息>"}` | `code` number 500；`message` 拼接 `$e->getMessage()` |
| 视频存在但无任何 `video_parts` | 200 | `{"code":0,"message":"弹幕更新任务已优先插队执行"}`（循环为空，仍成功） | 同成功 |

> 未捕获 `\Throwable`（只 `catch (\Exception $e)`）；若队列/代码抛 `Error` 则会按 Laravel 500 JSON。视频为音频（`type==12`）时无特殊拦截，按 `parts` 是否为空处理（通常无 parts → 仍返回 code 0）。

#### （4）数据库与文件读取/异步逻辑

- `Video::with('parts')->find($id)`：`Video` 软删除全局作用域排除 `deleted_at IS NOT NULL`；`parts` 关系 `hasMany(VideoPart, 'video_id','id')`，无排序（SQLite 默认顺序，不保证 `page` 顺序）。仅读主库 `videos` / `video_parts`。
- 对 `$video->parts` 中每个 part 执行 `DownloadDanmakuJob::dispatch($part)->onQueue('fast')`；`PendingDispatch::onQueue('fast')` 覆盖 job 构造函数中的 `$this->onQueue('slow')`，最终队列为 `fast`。
- `DownloadDanmakuJob` 属性：`$tries=3`、`$backoff=[60,300,600]`（秒）；构造接收 `public VideoPart $videoPart`；`handle()` → `DownloadDanmakuAction::execute($videoPart)`。
- 异步动作 `DownloadDanmakuAction::execute()`（不在这里同步执行）：
  1. Redis 锁 `danmaku_downloading:{cid}`：`setnx(...,1)` 失败则记日志返回；成功 `expire(..., 28800)`（8h）；`finally` `del`。
  2. 读 `$videoPart->video`（主库）；若存在：`DownloadFilterService::shouldExcludeByFavTime($video)`（`fav_time_exclude`）、`shouldExcludeByVideo($video)`（`fav_exclude` + favorite/subscriptions 关系），命中任一排除则日志后 return（任务视为成功、不抓取）。
  3. `BilibiliService::getDanmaku($cid, (int)$duration)` 远端拉取；成功调 `saveDanmaku()`：按 `VideoPart::where('cid',$cid)->first()` 取 `video_id`（可为 null）→ `DanmakuFileStore::save($cid, $items, $videoId)`：过滤空内容、与已有文件+遗留 `danmaku` 行合并按 id 去重、写 `storage/app/public/danmaku/{cid}.json.gz`（gzip JSON，临时文件+rename）、`DanmakuFile::updateOrCreate` 同步 `cid/video_id/count/path/updated_at`、删除该 cid 的 `danmaku` 遗留行；**然后** `$videoPart->danmaku_downloaded_at = now(); save()`。
  4. 异常分类：`InvalidArgumentException`、`ApiGetVideoStatusException` 为非重试业务错误（记录 error 后 return）；其余异常记录 warning 后 **rethrow** 交给队列 `tries=3`/`backoff` 重试。`save()` 的序列化/写盘失败是 `RuntimeException`（可重试路径）。
- `BilibiliService` 读取 `settings.cookies_content`（经 `parse_netscape_cookie_content`）；Cookie 为空且 `BILIBILI_IGNORE_COOKIES` 非真会抛 `InvalidArgumentException`（在本任务中按不可重试处理并跳过）。Redis/队列不可用时 `dispatch` 在控制器 try 中抛 `\Exception` → 返回 code 500（HTTP 200）。

#### （5）边界与异常行为

- 无 422：控制器无 validate；body 内容被忽略。
- 视频不存在/软删除 → HTTP 200 `code:404`，前端 `handleUpdateDanmaku` 以 `res.code === 0` 判定成功，否则显示 `res.message`。
- 派发失败捕获为 HTTP 200 `code:500`；`refresh` 不同，它不捕获 dispatch 异常。
- 只读开关不拦截本接口（即使 `BILIBILI_SETTING_READ_ONLY=true` 仍会入队；Go 重构若统一只读语义需确认差异）。
- `parts` 无排序：任务检查/日志顺序按 SQLite 返回顺序；所有 part 同时入队无延迟。
- 横跨两库：视频/分 P 读主库；评论库无关；弹幕最终写主库 `danmaku_files` + 文件系统（不写 `comments.sqlite`）。
- 前端 `resources/js/api/video.ts:101-106` `triggerUpdateDanmaku(id)` POST `/api/videos/${id}/update-danmaku`，仅设置 `Content-Type: application/json`，读取 `res.code===0` 与 `res.message`（`VideoView.vue` 的 `handleUpdateDanmaku`）。

### 2.5 `POST /api/videos/{id}/update-comments`

#### （1）Method 与完整路径

- `POST /api/videos/{id}/update-comments`：`routes/api.php:63`；`VideoController@updateComments($id)`。

#### （2）鉴权要求与参数

- 鉴权同 §2.1(2)；**不检查** `services.bilibili.setting_read_only`；无 CSRF。
- 无 query/body 参数读取、无 `validate()`；仅 path `{id}`（未强类型）。前端 `triggerUpdateComments(id)` 发送 `Content-Type: application/json` 空 body。

#### （3）响应 JSON 精确结构

固定 `{code, message}`，HTTP 始终 200：

| 场景 | HTTP | 响应 JSON | 字段类型 |
| --- | --- | --- | --- |
| 成功派发 | 200 | `{"code":0,"message":"评论更新任务已优先插队执行"}` | code number 0；message string |
| 视频不存在/已软删除 | 200 | `{"code":404,"message":"Video not found"}` | code number 404 |
| 派发抛 `\Exception` | 200 | `{"code":500,"message":"任务投递失败: <异常消息>"}` | code number 500 |

> 同样只 `catch (\Exception)`，不捕获 `Error`（Laravel 500）。派发成功仅表示 job 入队；若之后 `settings.download_comments_enabled !== 'on'`，job 会静默跳过，接口仍已返回 code 0。

#### （4）数据库与文件读取/异步逻辑

- `Video::find($id)`：主库 `videos`，排除软删除；不存在返回 `code:404`（HTTP 200）。
- `DownloadCommentsJob::dispatch($video)->onQueue('fast')`：覆盖 job 构造函数默认队列 `comments`，最终队列 `fast`；构造参数默认 `limit=null`、`sleep=3`、`queueName='comments'`（本次调用只传 video，故 `sleep=3`，Action 入口先 `sleep(3)`）。
- `DownloadCommentsJob`：`$tries=3`、`$timeout=1800`、`$backoff=[60,300,600]`；`handle(DownloadCommentsAction $action)` 先读 `SettingsService::get(SettingKey::DOWNLOAD_COMMENTS_ENABLED) ?? 'on'`，`!== 'on'` 记录日志并 `return`（**不抛异常、不重试**）。注意该 setting 读取的是主库 `settings` 表（`Setting::value` JSON 文本）。
- `DownloadCommentsAction::execute($video, $limit=null, $sleep=3)`（异步执行）：
  - 远端 `BilibiliService::getVideoInfo($video->bvid)`；捕获 `ApiGetVideoStatusException`（62002/62012/62004 等稿件状态异常）日志后 return；普通异常若 code 为 `-404`/`-403` 日志后 return，其他记录 error 并 **rethrow**（队列重试）。
  - 拉取 `getVideoComments($aid, $targetCount)`：`$limit` 非 null 用传入值；默认自适应：`min(100, 20 + min(40, floor(log10(view)*2)) + min(40, floor(log10(reply)*3)))`，view/reply 取视频 stat；空结果直接 return（不写库）。
  - 逐条评论处理：`CommentImageService::processEmotes/processPictures/processAvatar()`（下载图片到 `storage/app/public/{emotes,comments,avatars}`；写 `Emote::firstOrCreate` 到评论库；失败保留远端 URL）；用户信息收集到 `$userRows[$mid]`；表情完整映射仅当全部值为带 `webp` 的数组时压缩为 `array_keys()` 列表（`emotes => ["[doge]",...]`）。
  - 写出：
    - `CommentUser::query()->upsert(array_values($userRows), ['mid'], ['uname','avatar','updated_at'])` → 拆分激活时写 `comments.sqlite` 的 `comment_users`（否则主库旧表）。
    - `Comment::query()->upsert($commentRows, ['rpid'], ['oid','mid','uname','avatar','content','like','root','parent','ctime','pictures','emotes','is_top','updated_at'])` → 拆分激活时写 `comments.sqlite` 的 `comments`。
    - 评论行 `uname`/`avatar`：`mid > 0` 时存 `''`（权威值在 `comment_users`）；`mid=0` 异常行保留原值；`pictures`/`emotes` 手动 `json_encode(..., JSON_UNESCAPED_UNICODE)`（upsert 绕过 Eloquent casts）；`is_top` 存 `(int)(bool)`；`ctime` 取接口值（原字符串/时间）。
  - **不更新** `videos.comments_updated_at`（仅 `DownloadAllComments` 的轮询模式会更新）。
  - `upsert` 绕过 Eloquent 模型事件：`AppServiceProvider` 中 `Comment::created/deleted` 维护的 `stat_comments` 不会因本任务写入而递增（`Emote::firstOrCreate` 会触发 `Emote::created` 递增 `stat_emotes`）；需 `app:calculate-system-stats` 重置统计缓存。
- 本接口控制器本身不写 `comments`/`comment_users`/`emotes`，只入队；所有远端 HTTP/写库/文件写入发生在异步 job。

#### （5）边界与异常行为

- 无 422、无 body 校验；视频不存在 HTTP 200 `code:404`；派发失败 HTTP 200 `code:500`（捕获 `\Exception`）。
- 只读开关不拦截；`download_comments_enabled` 关闭时异步 job 会跳过但接口仍成功。
- 异步 job 初始 `sleep(3)`；`timeout=1800`；可重试异常走 3 次指数退避（60/300/600 秒）；Cookie 缺失/无效、B 站风控、稿件状态异常按动作/Job 日志与重试规则表现；评论图片下载失败不阻断评论入库（保留原 URL 字符串）；`comment_users` 中同一 mid 多条评论只保留最后一条用户信息（循环覆盖）。
- `rpid` 唯一约束：upsert 冲突时按更新列更新；`comments.sqlite` 无外键，`video_id` 不存在的孤儿行不会被数据库拒绝。
- 前端 `triggerUpdateComments`（`resources/js/api/video.ts:110-115`）读取 `{code,message}`，`VideoView.handleUpdateComments` 以 `code===0` 判定成功；不展示 `parts_queued` 等额外字段。

### 2.6 `POST /api/videos/{id}/danmaku/refresh`

#### （1）Method 与完整路径

- `POST /api/videos/{id}/danmaku/refresh`：`routes/api.php:18`；`VideoController@refreshDanmaku(Request $request, int $id)`；**注意 `$id` 有 PHP 标量类型 `int`**（非严格模式下数字字符串可强转；非数字字符串会抛 `TypeError` → Laravel 500）。

#### （2）鉴权要求与参数

- 鉴权同 §2.1(2)；**检查只读开关**：`config('services.bilibili.setting_read_only')` 为真（`BILIBILI_SETTING_READ_ONLY`）时在查找视频前 `abort(403)` → HTTP 403 JSON（因 `ForceJsonResponse` 强制 JSON；生产 `APP_DEBUG=false` 响应体 `{"message":""}`，`HttpException` 空 message）。
- 无 body/query 参数读取、无 `validate()`；仅 path `{id}`（int 强类型）。

#### （3）响应 JSON 精确结构

| 场景 | HTTP | 响应 JSON | 字段类型 |
| --- | --- | --- | --- |
| 只读开关开启 | 403 | `{"message":""}`（`abort(403)`；debug 时含 exception/file/line/trace） | message string |
| 视频不存在/已软删除 | 404 | `{"message":""}`（`abort(404)`，`NotFoundHttpException` 空 message；debug 时带调试字段） | message string |
| 音频稿件（`(int)$video->type === 12`） | 200 | `{"code":1,"message":"音频稿件不支持分 P 弹幕同步","parts_queued":0}` | code number 1；message string；parts_queued number 0 |
| 普通视频但无 `video_parts` | 200 | `{"code":1,"message":"暂无可更新的分 P","parts_queued":0}` | code number 1；parts_queued number 0 |
| 成功入队 | 200 | `{"code":0,"message":"弹幕更新任务已加入队列","parts_queued":<N>}` | code number 0；parts_queued number = `$parts->count()` |
| dispatch 异常（未捕获） | 500 | Laravel 通用 JSON `{"message":"Server Error"}`（debug 带栈） | 非业务信封 |

#### （4）数据库与文件读取/异步逻辑

- 只读检查 → `Video::query()->with(['parts' => fn ($q) => $q->orderBy('page')])->find($id)`（`Video` 软删除全局作用域生效；`parts` 按 `video_parts.page` 升序）。
- 音频判断：`$video->isAudio()` 即 `(int)$this->type === 12`；音频直接返回 code 1，不派发。
- `$parts = $video->parts;` 为空 → 返回 code 1；否则遍历 `$parts->values()`：
  - 每个 part 执行 `DownloadDanmakuJob::dispatch($part)->delay(now()->addMinutes($index))`；`$index` 从 0 开始：P1 无延迟（`addMinutes(0)`），P2 延迟 1 分钟，P3 延迟 2 分钟……；**未指定队列**，因此采用 job 构造函数里的 `onQueue('slow')`（最终队列 `slow`）。
  - 返回 `parts_queued = $parts->count()`（所有已派发 part 数）。
- `DownloadDanmakuJob` 执行逻辑、锁/过滤/写文件/更新 `video_parts.danmaku_downloaded_at` 与异常重试规则同 §2.4(4)。
- 本接口不同步读写评论库/files；派发只读主库视频/分 P。

#### （5）边界与异常行为

- 只读 403 优先于视频不存在检查；视频不存在/软删除 404（空 message）；非数字 `id` 触发 `TypeError`（HTTP 500）；负数/超大整数 `id` 按普通查询，无视频则 404。
- 音频/无 parts 返回 HTTP 200 + `code:1`（业务失败不是 HTTP 错误）；前端 `refreshVideoDanmaku` 以 `code===0` 判定成功并展示 `message`，`parts_queued` 可读但不参与成功判定。
- `delay` 依赖队列驱动：Redis 队列会真正延迟；`sync` 测试驱动下延迟可能忽略并同步执行（测试环境差异）。派发失败未 `try/catch` → HTTP 500。
- 多 P 视频会为每个分 P 投递独立 job（延迟 1 分钟递增），无最大分 P 限制；若 `parts` 数量大，延迟跨度大，且调度不校验 `danmaku_download_enabled`/排除规则（排除规则在 Action 执行时才判定）。
- 前端 `resources/js/api/video.ts:133-141` `refreshVideoDanmaku(videoId)` POST `/api/videos/${videoId}/danmaku/refresh`，显式 `Content-Type`/`Accept: application/json`，解读 `{code,message,parts_queued}`。

---

## 3. 跨模块消费点、维护入口与静态文件（影响本模块）

### 3.1 视频详情/列表/收藏夹轻量列表中的弹幕聚合

**`GET /api/videos/{id}`（`VideoController@show`，`VideoController.php:94-105`）**

- 鉴权同 api 链；无参数校验；`VideoService::getVideoInfo($id, true)` → `Video::where('id',$id)->first()`（软删除排除）并加载 `parts`；不存在 `abort(404)` → HTTP 404 JSON `{"message":""}`（非 debug）。
- 存在时 `$video->load(['favorite','subscriptions','upper','audioPart'])`，再赋 `video_parts = VideoService::getAllPartsVideoForUser($video)` 与 `danmaku_count = DanmakuService::getVideoDanmakuCount($video)`，返回 **整个 Video 模型 JSON**（含 `cover_info`、casts/`pubtime`/`fav_time` Unix 秒等；详见 02 视频文档）。
- `video_parts` 精确结构（`VideoService.php:180-210`）：普通视频每 part `{id: int(cid), part: int(page), url: string|null(video_download_url), mobile_url: string|null, title: string(part ?? 'P'.page), downloaded: bool(video_download_path)}`；音频视频（`type==12` 且 `audioPart` 存在）单条 `{id: int(sid), part: 1, url: audio_download_url, title: video.title, downloaded: bool(audio_download_path)}`（无 `mobile_url`）；无 `audioPart` 则 `[]`。`id` 是 `cid`（或音频 `sid`），不是 `video_parts.id`；前端据此调用 `/api/danmaku?id=<part.id>`。
- `danmaku_count` 口径（`DanmakuService.php:21-32`）：取 `$video->parts->pluck('cid')`；为空返回 `0`；否则 `Danmaku::whereIn('cid',$cids)->count()`（主库遗留行）+ `DanmakuFile::whereIn('cid',$cids)->sum('count')`（主库文件索引）之和。**同一 cid 同时存在文件与遗留行会重复计数**（与 `/api/danmaku` 按 id 去重合并口径不同）；不读 `comments.sqlite`；无缓存（每次详情实时 2 条 SQL）。`danmaku_count` 作为视频模型动态属性输出为 JSON number，key 蛇形。

**`GET /api/videos`（`VideoController@index`，`VideoController.php:25-55`）**

- 校验后的 query：`query` nullable string、`page` nullable integer min:1（默认 1）、`status` nullable string、`downloaded` nullable string、`multi_part` nullable string、`fav_id` nullable integer、`page_size` nullable integer min:1（默认 30）、`sort` `in:view,danmaku,duration,pubtime,favtime`、`order` `in:asc,desc`（默认 desc）。非法 `sort`/`order`/`page`/`page_size` 由 `validate()` 返回 HTTP 422 `{message, errors:{field:[...]}}`。
- 响应仅 `{stat:{count,downloaded,invalid,valid,frozen}, list:[Video...]}`（`stat` 为聚合查询结果，均 number）。`list` 是 Video 模型数组，**不附加 `danmaku_count` 属性**（`getVideosByPage` 只做过滤/排序/分页，未 select 弹幕聚合子查询）。
- `sort=danmaku` 时排序 SQL（`VideoService.php:154-172`）：`orderByRaw('(SELECT COALESCE(SUM(df.count), 0) FROM danmaku_files df WHERE df.video_id = videos.id) ' . ($order==='asc'?'asc':'desc'))`；**仅统计 `danmaku_files`，不含 `danmaku` 遗留行**；用子查询排序导致大表查询成本高于默认（不传 `sort` 时无 ORDER BY，SQLite 自然顺序）。`order` 只有严格 `'asc'` 才升序，其余（含缺失）降序。

**`GET /api/fav/{id}/videos`（`FavController@videos` → `VideoService::getFavVideosLightweight`，`VideoService.php:368-436`）**

- `FavController@videos(string $id)` 先 `intval($id)`：`>0` 调 `getFavVideosLightweight($id)`，`<0` 调 `getSubVideosLightweight(abs($id))`（同一路径兼容订阅轻量列表），`=0` 直接 `response()->json([])`；响应是轻量行数组（非模型、非分页器）。
- 每行选中：`videos.id,title,bvid,pubtime,fav_time,page,video_downloaded_num,audio_downloaded_num,frozen,invalid,cover,created_at,duration,view,upper_id, upper.name as upper_name, covers.path as cover_path, (SELECT COALESCE(SUM(df.count),0) FROM danmaku_files df WHERE df.video_id = videos.id) as danmaku_count`；`transformLightweightVideo()` 把 `cover_path` 转为 `cover_image_url`（无 path 为 `null` 后 unset `cover_path`）、`pubtime`/`fav_time` 以 `strtotime` 转 Unix 秒或 `null`；其余值来自 SQLite 原始类型（`danmaku_count` 为数字）。缓存：收藏夹 `fav_videos:v2:{favId}`、订阅 `sub_videos:{subId}`，均为 Redis，TTL 600 秒（无旧版缓存回退）；`danmaku_count` **只含 `danmaku_files.count`，不含 `danmaku` 遗留行**；与详情 `danmaku_count` 口径可能不同。排序：fav 按 `COALESCE(strftime('%s',fav_time), CAST(fav_time AS INTEGER), strftime('%s',created_at)) DESC, created_at DESC`；sub 按 `pubtime DESC, created_at DESC`；均 `whereNull(videos.deleted_at)`。前端 `FavlistView.vue` 用该 `danmaku_count` 做客户端排序。

**`GET /api/system/info`（`SystemController@getSystemInfo` → `SystemService::getSystemInfo`，`SystemService.php:12-44`）**

- 响应固定字段（模块相关子集）：`database_usage` 对象含 `{favorite_lists, videos, video_parts, danmaku, comments, emotes, db_size}`；`danmaku`、`comments`、`emotes` 值为 `Cache::get('stat_danmaku'|'stat_comments'|'stat_emotes', 0)`；`db_size` 为字符串（如 `"12.34 MB"`，`formatBytes` 2 位小数）；`media_usage` 为 `{videos_size, images_size}` 字符串。
- 统计口径：
  - `stat_danmaku` = `Danmaku::count()`（主库遗留行）+ `DanmakuFileStore::totalFileCount()`（`danmaku_files.sum(count)`，主库），由 `app:calculate-system-stats` 写入 `Cache::forever`；`danmaku_files` 文件条数不会触发模型事件自动增减。
  - `stat_comments` = `Comment::count()`，`stat_emotes` = `Emote::count()`（`CalculateSystemStats` 中均经模型路由 → 拆分激活时统计 `comments.sqlite`）；默认缓存值 `0`（未跑过统计或无缓存）。
  - 模型事件（`AppServiceProvider::boot`）：`Comment::created/deleted` → `Cache::increment/decrement('stat_comments')`；`Emote::created/deleted` → `stat_emotes`；`Danmaku::created/deleted` → `stat_danmaku`（仅 `Danmaku` 模型事件；`DanmakuFileStore::save` 的 `Danmaku::query()->delete()`、`DanmakuFile::updateOrCreate` 不触发这些缓存增减）。批量 `Comment::query()->delete()`（永久删视频）、`Comment::upsert`（下载评论）同样不触发 `Comment` 事件 → 缓存数可能短暂偏离真实值，需运行统计命令刷新。
  - `db_size` 由 `liveDatabaseSize()` 实时读取**默认主库** SQLite `PRAGMA page_count * page_size`（不合并 `comments.sqlite` 文件大小；非 SQLite 回退 `database/database.sqlite` 文件大小或缓存 `stat_db_size`）；`database_version` 等其余字段属于系统模块。缓存值来自 Redis 等 store 时未做 `(int)` 强转（无 serializer 的 Redis 可能表现为数字字符串，前端 `toLocaleString()` 可处理；数据库 cache store 通常返回 int）。
  - `GET /api/system/media-usage` 当前为坏路由（`SystemService::getMediaUsage()` 不存在，调用会抛 `Error: Call to undefined method`/500），与上方 `media_usage` 字段无关；**Go 决策（已确认）：前端未调用，移除该路由**。

### 3.2 `POST /api/system/maintenance/run-command`（HTTP 维护入口）

- **鉴权**：api 中间件 + `EnsureSsoAuthenticated`；不检查 `BILIBILI_SETTING_READ_ONLY`（只读开关不能阻止维护命令）；无 CSRF。
- **请求体**（JSON；`$request->input` 读取，无 `validate()`）：

| 字段 | 类型 | 必填 | 默认 | 说明 |
| --- | --- | --- | --- | --- |
| `command` | string | 是（实际必需） | — | switch 白名单；`null`/未知值走 `default` 返回 HTTP 400 `{"success":false,"message":"未知命令"}` |
| `limit` | mixed | 否 | `200` | 仅 `command='danmaku-migrate'` 使用：`(int) $request->input('limit', 200)` 传给 `--limit`；0 表示不限制（但 API 默认 200） |
| `vacuum` | bool 风格 | 否 | `false` | 仅 `comments-reclaim` 使用：`$request->boolean('vacuum')` 传 `--vacuum`；其余命令不用 |
| `force` | bool 风格 | 否 | `false` | 仅 `cleanup-orphans` 使用：`$request->boolean('force')` 传 `--force`；其余命令不用 |

- **响应**：`set_time_limit(0)` 后**同步**执行 `Artisan::call(...)`，完成才响应。成功：HTTP 200 `{"success":true,"message":"命令 [<command>] 触发成功，请查看日志关注进度。"}`；未知命令：HTTP 400 `{"success":false,"message":"未知命令"}`；执行抛 `\Exception`：HTTP 500 `{"success":false,"message":"执行失败: <消息>"}`。取消/重试不存在；长命令（迁移/回填/清理）会长时间占用 HTTP 请求。
- **与本模块相关的命令分支**（其余分支如 sync-fav/tags/clear-queue 等见系统文档）：

| `command` | 实际调用 | 本模块影响与注意 |
| --- | --- | --- |
| `download-comments` | `Artisan::call('app:download-all-comments')`（无参数） | 使用默认模式 `--sleep=3`、`limit=null`：先检查 `download_comments_enabled`；非轮询默认走 `$query->whereDoesntHave('comments')`（**跨库缺陷**：关系子查询在主库执行，命中主库旧表而非 `comments.sqlite`）；逐视频派发 `DownloadCommentsJob` 到 `comments-batch` 队列，`chunkById(100)` 同步投递；不更新 `comments_updated_at`；不改 `comment_download_config` 调度参数（只走 CLI 默认值） |
| `comments-backfill` | `Artisan::call('app:comments-backfill-users')` | 回填 `comment_users`（INSERT OR IGNORE）；命令内 `DB::select/DB::affectingStatement` 走**默认主库连接**而 `Comment::count()`/最终 `comments_db()->table('comment_users')->count()` 走路由；拆分激活时可能写错库（见 §4 缺陷） |
| `comments-reclaim` | `Artisan::call('app:comments-reclaim-space', ['--vacuum'=>$request->boolean('vacuum')])` | 先调用 backfill；清空 `comments.uname/avatar` 的 `DB::affectingStatement` 走**默认主库连接**；表情压缩读 `Comment` 模型走路由、最终 update 用 `comments_db()` 走路由（两阶段连接不一致）；`--vacuum` 会再调用 `app:database-maintenance --vacuum`（只对默认主库执行 VACUUM，不处理 `comments.sqlite`）；无 `--chunk` 参数传入（用命令默认 1000） |
| `danmaku-migrate` | `Artisan::call('app:danmaku-migrate-to-files', ['--limit'=>(int)$request->input('limit',200)])` | 按 `danmaku.cid` 分组（`orderBy('cid')`）取前 `limit` 个 cid；每个 cid 合并写文件、`danmaku_files` upsert、清理该 cid `danmaku` 行；不设置 `video_parts.danmaku_downloaded_at`；API 无 `--dry-run`/`--cid` 参数（只能 CLI 使用）；失败 cid 保留数据库行继续下一个；返回成功不代表全部 cid 迁移成功 |
| `download-danmaku` | `Artisan::call('app:danmaku-download')` | 无 `--force`：`VideoPart::whereHas('video', invalid=0)->whereNull('danmaku_downloaded_at')->chunkById(100)` 逐个 `dispatch(new DownloadDanmakuJob($part))`（job 默认队列 `slow`）；不检查 `danmaku_download_enabled`/排除规则（Action 执行时检查排除规则）；不指定 video_id 时仅扫未下载过的 part |
| `calc-stats` | `Artisan::call('app:calculate-system-stats')` | 刷新 `stat_*` 缓存（含 `stat_comments`/`stat_emotes` 走评论库、`stat_danmaku` 主库遗留+文件）；不改数据库 |
| `cleanup-orphans` | `Artisan::call('app:cleanup-orphan-data', ['--force'=>$request->boolean('force')])` | 默认仅报告；`force=true` 时删除孤儿评论/弹幕行等。**拆分激活时 `Comment::whereNotIn('video_id', DB::table('videos')->select('id'))` 跨连接子查询**会在 `comments.sqlite` 连接上执行 `select "id" from "videos"`（该库无 `videos` 表）→ 报错；同时永久删除孤儿前会清理关联与 `danmaku_files` |

- 其他分支：`db-vacuum` → `app:database-maintenance --vacuum`（仅默认主库）；`update-stats` → `app:update-video-stats`；`clear-queue` → 队列清理（`exec` 调用 `horizon:clear --queue=<校验后队列>`）；`sync-fav-list` / `sync-target` / `sync-all-favs` / `sync-all-subs` / `scan-cover` / `make-readable` / `transcode-all` / `download-tags` 与本模块无直接表关系。

### 3.3 CLI 维护命令（不在 HTTP 路由中，但直接改本模块数据/路由）

| 命令 | 关键参数 | 精确行为 / 本模块影响 |
| --- | --- | --- |
| `php artisan app:split-comments-db` | `--status`、`--execute`、`--rollback`、`--force`、`--chunk=20000` | 见 §1.1。`--execute` 复制 `comments/comment_users/emotes` + 增量补偿 + 双重校验（行数/部分长度聚合/20 行抽样）→ 写标记并 flush；`--rollback` 删标记（旧表缺失且无 `--force` 时拒绝）；`--status` 只读统计（目标库文件存在才查询，避免 Laravel 自动建库） |
| `php artisan app:archive-legacy-comments` | `--status`、`--execute`、`--drop`、`--archive=<path>`、`--restore`、`--from=<path>`、`--chunk=20000` | 仅作主库旧表（三表）归档/恢复。`--execute` 前置硬闸门：必须 `comments_db_split_active()` 且独立库三表行数 == 主库旧表行数，否则拒绝；复制到独立归档 SQLite（默认主库同目录 `comments-legacy-archive-YYYYmmdd-His.sqlite`）+ 三重校验；不删旧表。`--drop` 与 `--execute` 同用时校验通过后才 DROP 主库旧表 + VACUUM 回收。`--restore --from=<archive>` 恢复主库旧表（供 `split --rollback` 防呆联锁）；`--status` 只读报告 |
| `php artisan app:comments-backfill-users` | `--batch=500`（最小 50） | 分批把 `comments` 行内 `uname/avatar` 回填 `comment_users`（`INSERT OR IGNORE`，只加不删、幂等）。**实现缺陷**：`DB::select(...)`（行查询）与 `DB::affectingStatement(...)`（INSERT）未用 `comments_db()`，拆分激活时实际读写主库旧表；`Comment::count()` 与最终 `comments_db()->table('comment_users')->count()` 走路由 → 报告/操作目标不一致。游标按 `mid` 递增、`NOT EXISTS comment_users` 过滤 |
| `php artisan app:comments-reclaim-space` | `--chunk=1000`（最小 100）、`--vacuum` | 先 `$this->call('app:comments-backfill-users')`；然后按 `id` 区间 `UPDATE comments SET uname='', avatar='' WHERE ... EXISTS (SELECT 1 FROM comment_users ...)`（**`DB::affectingStatement` 默认主库连接**，拆分时清的是主库旧表）；随后 `Comment::whereNotNull('emotes')->where('emotes','LIKE','{%')->chunkById` 读模型（路由）→ 对全为已本地化对象且 `EmoteResolver::expand($keys)` 全部可解析的旧映射执行 `comments_db()->table('comments')->update(['emotes'=>json_encode(array_values($keys))])`（路由）；跳过 partially localized / 不可解析项；`--vacuum` 调 `app:database-maintenance --vacuum`（仅默认主库）。**单向瘦身** |
| `php artisan app:danmaku-migrate-to-files` | `--cid=`、`--limit=0`（0 不限）、`--dry-run` | 按 `danmaku.cid` 分组（`orderBy('cid')`）逐 cid：取 5 列遗留行 → `VideoPart::where('cid')->value('video_id')` → `DanmakuFileStore::save()`（合并写 gzip 文件 + index + 清该 cid 遗留行）；随后 `read($cid)` 校验文件存在且条数 `>= min($expected, $count)`，不满足则 error 并 continue（但 `save()` 已删遗留行，只对已写入文件的 cid 安全）；序列化/写盘失败 `save()` 抛 `RuntimeException` → 捕获并 continue，遗留下数据库行；不更新 `video_parts.danmaku_downloaded_at`；`--dry-run` 只统计待迁移 cid/总数，不写不删；可反复执行幂等；不处理 `danmaku_files` 中已存在但文件丢失的条目 |
| `php artisan app:danmaku-download` | `video_id?`、`--force`、`--status` | `--status` 只读实时统计（总 `video_parts`、`danmaku_downloaded_at` 非空数、`Danmaku::count()+DanmakuFileStore::totalFileCount()`、覆盖率）；非 status：未指定 video_id 时仅 `whereHas('video', invalid=0)` 且（非 force）`whereNull('danmaku_downloaded_at')`；`chunkById(100)` 派发 `DownloadDanmakuJob`（默认 `slow` 队列）；不检查 `danmaku_download_enabled`；Action 内仍会按 `fav_exclude`/`fav_time_exclude` 过滤并写文件/`danmaku_files`/清遗留行 |
| `php artisan app:download-all-comments` | `video_id?`、`--force`、`--incremental=`、`--limit=`、`--max-videos=`、`--sleep=3`、`--interval=`、`--auto-update`、`--percent=3`、`--status` | 先检查 `download_comments_enabled`（`?? 'on'`，非 `'on'` 直接返回）；`--status` 用 `comments_db()->table('comments')->distinct()->pluck('video_id')` + `Video` 主库匹配，正确跨库；轮询模式（`--incremental` 或 `--auto-update` 且无 video_id/force）按 `comments_updated_at asc` 取最多 `max_videos` 条，`comments_db()` 聚合本地评论数，投递 `DownloadCommentsJob` 到 `comments-batch` 并 `delay(index*interval)`（默认 interval `max(1, 72000/totalJobs)` 秒，摊约 20h），之后批量更新 `videos.comments_updated_at=now()`；常规模式分支：`whereDoesntHave('comments')`（**跨库缺陷**：子查询在主库执行，拆分时读旧表；主库旧表被归档删除会 SQL 报错）、`force` 不跳过、`--incremental` 用 `$video->comments()->count()`（关系查询走评论库）；`chunkById(100)` 投递 `comments-batch` |
| `php artisan app:calculate-system-stats` | — | 写 `stat_favorite_lists/stat_videos/stat_video_parts/stat_comments/stat_emotes/stat_danmaku/stat_db_size/stat_videos_size/stat_images_size` 永久缓存；其中 `stat_danmaku = Danmaku::count() + DanmakuFileStore::totalFileCount()`，`stat_comments = Comment::count()`（路由），`stat_emotes = Emote::count()`（路由），`stat_db_size` 仅默认主库 `page_count*page_size`，媒体大小用 `du -sb storage/app/public/{videos,images}` |
| `php artisan app:cleanup-orphan-data` | `--force` | 默认只报告；`--force` 时：先清理软删除视频（`VideoService::purgeVideoData` 含 `Comment::where('video_id')` 路由删除、`DanmakuFileStore::deleteMany($cids)`、`Danmaku`/`DanmakuFile` 主库删除）；再按 `whereNotIn('video_id', DB::table('videos')->select('id'))` 清理孤儿——**`Comment` 的 `whereNotIn` 子查询随外层在 `comments.sqlite` 执行但 `videos` 表只在主库，拆分激活时会失败**（同理 `danmaku` 是按 `video_id` 主库，正常）；无模型事件，统计缓存不更新 |
| `php artisan app:database-maintenance` | `--init`、`--analyze`、`--vacuum` | 仅作用于默认主库连接（`PRAGMA optimize` / `wal_checkpoint(TRUNCATE)` + `VACUUM` + `ANALYZE` 等）；不处理 `comments.sqlite`（拆分后评论库空间回收需另行处理，`comments-reclaim --vacuum` 也只对主库 VACUUM） |

**定时任务相关**（`routes/console.php:154-178`）：`comments_download` 任务由 `$taskGate('comments_download')` 控制；任务体读 `SettingsService::get(COMMENT_DOWNLOAD_CONFIG)`（原始值，不合并 GET 预设默认；缺失时 `$cfg=[]`）：`--sleep` 总传（`intval($cfg['sleep'] ?? 0)`）；`auto_update` 默认 `true` → `--auto-update --percent=(int)($cfg['percent'] ?? 3)`；`incremental/limit/max_videos/interval` 仅当 >0 才传；随后 `Artisan::call('app:download-all-comments', $args)`。`scheduled_tasks.comments_download` 的 `enabled/frequency/time` 由 `ScheduleConfigService::task()` 解释（未配置默认启用/默认频率），与 `comment_download_config` 是两个独立 settings 键。`danmaku_download_enabled` 仅影响 `VideoPartDanmakuDownload` 监听器（事件驱动自动弹幕下载），不影响上述 `app:danmaku-download` 命令或 HTTP `update-danmaku/refresh`。

### 3.4 `DELETE /api/videos/{id}` 与本模块数据清理

- **请求**（`VideoController@destroy`，`VideoController.php:57-92`）：`setting_read_only` 为真 → `abort(403)`；`validate`：`extend_ids` nullable array、`extend_ids.*` integer、`permanent` nullable boolean、`requeue` nullable boolean；默认 `permanent=true`、`requeue=false`；`$ids = array_merge([$id], extend_ids ?? [])` 并 `array_map('intval', ...)`（非数字变 0）。
- **响应**：有删除记录 → HTTP 200 `{"code":0,"message":"Video deleted successfully","deleted_ids":[...]}`；无任何匹配视频（视频不存在或已软删除）→ HTTP 200 `{"code":1,"message":"Video deletion failed"}`（无 `deleted_ids`）。
- **`permanent=true` 时 `VideoService::purgeVideoData($video)`（`VideoService.php:318-351`）对评论/弹幕的精确动作**：
  1. 取 `VideoPart::where('video_id',$video->id)->pluck('cid')`；`DanmakuFileStore::deleteMany($cids)`（逐 cid 删磁盘 `{cid}.json.gz`、`danmaku_files` 行、`danmaku` 该 cid 行）；
  2. `Danmaku::where('video_id',$video->id)->delete()` + `Danmaku::whereIn('cid',$cids)->delete()`；`DanmakuFile::where('video_id',$video->id)->delete()`（主库）；
  3. `Comment::where('video_id',$video->id)->delete()`：`Comment` 有 `UsesCommentsDatabase` → **拆分激活时删 `comments.sqlite`**；主库 `comments` 的 FK 级联仅在未拆分时也生效（拆分后不跨库）；
  4. 删 `video_parts`、`audio_parts`、`favorite_list_videos`、`subscription_videos`、`coverables`（`coverable_type=Video::class`）；最后 `$video->forceDelete()`。
- **`permanent=false`**：先 `removeVideoFilesAndResetState()`（删除各分 P 视频文件与 `audio_parts` 文件并清 `video_download_path`/`audio_download_path` 等，重置 `video_downloaded_num=0`/`video_downloaded_at=null`）；**不清理**评论、弹幕、`danmaku_files`、`video_parts`；`requeue=true` 时若软删除则 restore 并再入队下载任务；成功也会进 `deleted_ids`。
- **缓存统计影响**：批量 `Comment::query()->delete()`、`Danmaku::query()->delete()`、`danmaku_files` 删除均不触发模型事件，`stat_comments`/`stat_danmaku` Redis 缓存不会自动扣减；`CommentUser`/`emotes` 不清理（共享用户/表情不删）；`calculate-system-stats` 才会刷新。

### 3.5 Caddy 静态直出 `/storage/danmaku/{cid}.json.gz`

- `deploy/Caddyfile:15-18,39-42`（HTTP/HTTPS 两个 server 块）：`handle_path /storage/* { uri strip_prefix /storage; root * ../public/storage/; file_server }`；`public/storage` 是 Dockerfile 构建时 `php artisan storage:link` 创建的指向 `storage/app/public` 的符号链接（本地开发需手动 `storage:link` 才存在）。
- 文件系统映射：`storage/app/public/danmaku/{cid}.json.gz` ↔ URL `/storage/danmaku/{cid}.json.gz`（子路径部署外层 nginx 剥前缀后同样是 `/storage/...`；路由基路径由 `BASE`/`ApplyBasePathMiddleware` 在前端/模型地址中体现）。DANMAKU_PATH 若改到 `storage/app/public` 之外，该静态 URL 不再对应文件。
- **内容与响应头**：返回磁盘上的 gzip 二进制文件（不是 `/api/danmaku` 的转换后 JSON）；无 `Content-Encoding` 语义保证、无 Laravel ETag/Cache-Control；Content-Type 由 Caddy 内置 MIME 表按 `.gz` 决定（通常 `application/gzip`/`application/x-gzip`，并受 `encode zstd br gzip` 中间件影响）；Caddy `file_server` 自带 `ETag`/`Last-Modified`/`Range` 处理（`Accept-Ranges`/206/416），但**不经过 `EnsureSsoAuthenticated`**，开启 SSO 后该路径仍公开（仅依赖网络/反代限制）。应用代码无此静态路由，Go 重构若替换 Caddy 需自行决定是否保留公开静态直出与 Range 语义；前端当前不直接访问该路径（评论/弹幕下载走 `/api/danmaku`）。

---

## 4. `resources/js/` 前端调用与字段依赖逐文件核对

| 文件 | 调用/读取 | 字段与行为细节 |
| --- | --- | --- |
| `resources/js/api/video.ts` | `getVideoDanmaku(id)`：`GET /api/danmaku?id=${id}`（无自定义头），`.json()` 后返回 **`data.data`**（不检查 `code`） | 调用方传 `part.id`（普通视频即 `video_parts` 的 `cid`）；预期元素 `{text,time,mode,color,border,style}`；无论 `code` 值如何，函数始终 `return data.data`（缺 id 时后端 `data:[]`，函数返回 `[]`；仅响应非预期时才会得到 `undefined`） |
| 同上 | `triggerUpdateDanmaku(id)`：`POST /api/videos/${id}/update-danmaku`，`Content-Type: application/json`，无 body | 返回原始 JSON `{code,message}`；`VideoView.handleUpdateDanmaku` 以 `res.code===0` 判定成功 |
| 同上 | `triggerUpdateComments(id)`：`POST /api/videos/${id}/update-comments`，`Content-Type: application/json`，无 body | 同样 `{code,message}`；`handleUpdateComments` 以 `res.code===0` 判定 |
| 同上 | `triggerUpdateStats(id)`：`POST /api/videos/${id}/update-stats`（非本模块，但同一 `fast` 队列模式） | 读 `{code,message}` |
| 同上 | `refreshVideoDanmaku(videoId)`：`POST /api/videos/${videoId}/danmaku/refresh`，`Content-Type: application/json` + `Accept: application/json`，`response.json()` | 类型 `RefreshDanmakuResponse{code:number,message?:string,parts_queued:number}` |
| 同上 | `getVideoList(data)`：`GET /api/videos` + URLSearchParams（`sort`/`order` 透传）；`deleteVideo`：`DELETE /api/videos/${id}` body JSON `{extend_ids,permanent,requeue}` | 见 02 视频文档；排序下拉含 `danmaku`（服务端 `danmaku_files` 子查询） |
| `resources/js/pages/VideoView.vue` | 顶部显示 `(videoInfo.danmaku_count ?? 0).toLocaleString()`（`:32`）；`onPlayerReady` 默认播 `video_parts[0].id`；`playPart(partId)`（`:565-578`）找 `part` 后 `getVideoDanmaku(part.id)` → `playerRef.switchVideo({url: part.url, mobileUrl: part.mobile_url, danmaku})` | 普通视频 `part.id=cid`；音频视频 `part.id=sid` 仍会调用 `/api/danmaku?id=sid`（通常无数据 → 空数组）；`downloadDanmaku()`（`:470-482`）对每个 `video_parts` 调 `getVideoDanmaku(part.id)`，若返回数组则 `sort((a,b)=>a.time-b.time)`，`JSON.stringify(danmaku)` 生成 `<part.title>.json` 下载（下载内容是已转换播放器格式，非原始 DB/文件格式）；`handleUpdateDanmaku`/`handleUpdateComments` 见上 |
| `resources/js/components/Player.vue` | props `danmaku: any[]`、`url`、`mobileUrl`；`artplayer-plugin-danmuku` 配置 `danmuku: props.danmaku`；`switchVideo(param)` 调 `(art.plugins).artplayerPluginDanmuku.config({danmuku: param.danmaku})` + `.load()`；`art.url=targetUrl; play()` | 依赖转换后数组的 `text/time(秒)/mode(0/1/2)/color('#RRGGBB')/border/style`；`style` 为 `{}`；无额外字段；移动端/窄屏 (`<768` 或移动 UA/iPadOS 触屏) 优先 `mobileUrl`。`DANMAKU_CONFIG_KEY='mybili_danmaku_config'` localStorage 仅保存速度/防重叠/同步/字号/主题等配置，不涉及后端字段 |
| `resources/js/components/VideoComments.vue` | `axios.get('/api/videos/${props.videoId}/comments')`（首次）或 `axios.get(nextPageUrl.value)`（加载更多）；`comments.value = response.data.data` 或 `push(...response.data.data)`；`totalCount.value = response.data.total`；`nextPageUrl.value = response.data.next_page_url` | `IntersectionObserver` `rootMargin:'200px'` 触底自动加载；`nextPageUrl` 是后端绝对 URL，经 `lib/url.ts` 请求拦截 `apiUrl()` 处理子路径前缀；未传 `per_page`；无错误 UI，仅 console.error；`comments.length===0` 显示“暂无评论” |
| `resources/js/components/VideoCommentItem.vue` | 模板读 `comment.avatar,uname,is_top,content,pictures,ctime,like,replies`，`reply.avatar,uname,mid,parent,content,pictures,ctime,like`；脚本读 `comment.emotes`、`comment.mid`、`comment.rpid`、`comment.rcount`、`comment.replies_count`、`comment.replies` | `parseContent`：先 HTML 转义 `& < >`，URL 自动 `<a>`，纯文本段识别 `BV[0-9A-Za-z]{10}` 转 B 站链接，再按 `/\[(.*?)\]/g` 查 `emotes['['+name+']']` 取 `getWebpUrl`（对象取 `.webp`，字符串直接用）生成 `<img class="bili-emoji">`；`pictures` 通过 `getWebpUrl/getRawUrl` 兼容对象/字符串并接 PhotoSwipe；`ctime` 用 `new Date(timeStr)` 本地格式化为 `YYYY-MM-DD HH:mm`（依赖后端 UTC ISO）；`is_top` 真值显示置顶；`totalReplyCount` 计算 `props.comment.rcount || props.comment.replies_count || props.comment.replies?.length || 0`（`rcount` 后端不返回，实际取 `replies_count`）；`expandReplies` 调 `axios.get('/api/comments/${rpid}/replies', {params:{page,per_page:10}})`，读取 `response.data.total` 写入 `backendTotal`、`response.data.data` 写入 `displayedReplies`；`reply.member?.uname` 后端不返回 → 显示 `'用户'` |
| `resources/js/pages/FavlistView.vue` | `GET /api/fav/{id}/videos` 数据本地排序：`danmaku: (v)=>Number(v.danmaku_count ?? 0)` | 因此 `fav` 轻量接口的 `danmaku_count`（仅 `danmaku_files` 聚合）直接决定前端弹幕排序；默认过滤 `invalid===1` |
| `resources/js/pages/VideoManagement.vue` | `sort` 下拉含 `danmaku`，把 `filters.sort/order` 传给 `GET /api/videos` | 服务端排序（`danmaku_files` 子查询）；列表项无 `danmaku_count` 字段不影响（页面不显示/不本地按弹幕数排序，仅用服务端顺序） |
| `resources/js/pages/About.vue` | `GET /api/system/info` 读 `database_usage.danmaku`、`database_usage.comments`、`database_usage.emotes`（以及 `db_size` 等） | 调用 `.toLocaleString()`，缺失/null/字符串均可渲染；系统统计缓存需 `app:calculate-system-stats` 刷新 |
| `resources/js/pages/LogView.vue` | 维护工具按钮 `execCmd('download-comments')`、`execCmd('download-danmaku')` 等 POST `/api/system/maintenance/run-command`（JSON body） | 读 `data.success` / `data.message`；按钮调用可能长时间阻塞（同步 Artisan） |

---

## 5. 已知不一致、缺陷与 Go 重构对齐清单

> 下列均为当前源码可复现的行为/缺陷（非建议“应该如此”）；Go 重构若要求前端零修改与行为等价，应按下表明确取舍并补测试。

1. **API 响应模型无 Resource 层**：`Comment`/`CommentUser` 直接序列化，无字段白名单、无 `$hidden`、无 `$appends`；`comment_user` 原始相对 `avatar` 与顶层 `asset()` 后的 `avatar` 不同。Go 结构体需显式模拟 `Comment::toArray()` 的字段替换/`asset()` 拼接与 PHP 空数组 `[]` 语义（Go 空 slice 若要编码 `[]` 需初始化非 nil）。
2. **分页实现是 Laravel 方言**：`page`/`per_page` 行为、`per_page=0` 回落 15、非数字/负数 500、`next_page_url` 不保留 query、`links` 含 `&laquo; Previous`/`Next &raquo;` 标签、分页 URL 为带 host 的绝对地址（子路径依赖前端 `apiUrl()` 剥离 origin 再补 `BASE`）。Go 需逐字段复刻而非用通用分页封装随机字段名。
3. **`replies` 查询作用域不含 `video_id`**：主评论/回复的关联只按 `root` 匹配（`Comment::replies()` 定义 `root → rpid`）；`withCount('replies')` 也只数 `root = rpid`。若数据中存在跨视频同 root（非法）会串；Go 查询保持相同 where（或明确修复并回归）。
4. **评论拆分路由的进程缓存与跨库缺陷**：
   - `comments_db_split_active()` 静态缓存导致多 worker 不实时感知切换/回滚；`--rollback` 后拆分期间新写入的评论/用户不再可见且不回流（单向）。
   - `CommentsBackfillUsers` 的 `DB::select/DB::affectingStatement`、`CommentsReclaimSpace` 的 `DB::affectingStatement` 走默认主库连接；`CleanupOrphanData` 的 `Comment::whereNotIn(..., DB::table('videos')->select('id'))` 外层在 `comments.sqlite`、子查询引用 `videos`（该库无表）会报错；`DownloadAllComments` 常规模式 `whereDoesntHave('comments')` 在主库执行子查询（旧表）；`app:download-all-comments --status` 已显式规避（用 `comments_db()->table('comments')->distinct()->pluck('video_id')`）。Go 应统一所有评论三表原生访问走路由连接，并用 `comments.sqlite` 测试这些维护路径。
   - 归档 `--execute --drop` 删除主库旧表后，`split --rollback` 会被防呆拒绝（无 `--force`）；`--force` 回退将无旧表可读；归档 `--restore` 可恢复。
5. **`CommentUser`/`Emote`/`Comment` 时间与类型**：未显式 cast 的时间列（`created_at`/`updated_at`、`CommentUser.updated_at`）按应用时区（`APP_TIMEZONE` 默认 `Asia/Shanghai`）解析并序列化为 **UTC ISO-8601**（`...Z`，6 位微秒）；`is_top` 为 bool；其余整型来自 SQLite 原生 int（PDO `ATTR_STRINGIFY_FETCHES=false`）。Go 若存 UTC/本地时间需输出同格式（前端 `new Date()` 可解析 ISO；不要输出 Unix 给 `ctime`）。
6. **表情解析缓存与双路径**：`EmoteResolver` 是进程级单例（长驻 worker 下新表情/更新表情不会自动生效）；`expand()` 跳过解析不到 key；`toDualPaths()` 当前使 `webp===raw`（`.webp` 时都指 `{base}.webp`，非 `.webp` 时都指原扩展名文件）；`comments` 行内旧映射压缩后 `raw` 原图信息丢失；空映射输出 `[]` 而非 `{}`。**Go 决策（已确认）：保持原样，不列为行为改进**（含 `CommentImageService::processEmotes` 缓存分支现状，见规则 04 §4.5）。
7. **`GET /api/danmaku`**：
   - 文件路径由 `DANMAKU_PATH` + `cid.json.gz` 推导（不用 `danmaku_files.path`）；文件缺失/损坏静默返回 `[]`（仅日志），不返回 404。
   - 合并文本：`danmaku` 遗留行后覆盖同 id 值；`danmaku_files.count/updated_at` 只进 ETag；ETag 依赖元数据而非文件内容/大小/mtime（若文件被手工替换而索引未更新，ETag 不变）。
   - 缓存 `danmaku:conv:{cid}:{etag}` TTL 7 天；无主动失效，靠 etag 变化换 key；`Cache::get` 判断 `is_array`，空数组也会命中。
   - 缺失 `id` 返回 HTTP 200 `code=1`（非 422/404），`id=0` 同样；`If-None-Match` 严格带引号比较；`Cache-Control` 规范化为 `max-age=60, public`。
   - 详情 `danmaku_count`（遗留+文件，可能重复计数）、视频列表 `sort=danmaku`（仅文件）、fav/sub 轻量 `danmaku_count`（仅文件）三处统计口径不一致；Go 需决定统一口径或按端保持。
8. **读接口与只读开关/写接口不对称**：`refresh` 403；`update-danmaku`/`update-comments` 不检查只读且无 body 校验、不返回 `parts_queued`；`refresh` 不捕获队列异常（500）而 update* 捕获为 HTTP 200 `code=500`；`update*` 找不到视频是 HTTP 200 `code=404`；`refresh` 是 HTTP 404 JSON `{"message":""}`；`refresh` 对音频/无 parts 返回 HTTP 200 `code=1`。
9. **异步任务与 settings**：`DownloadCommentsJob` 读 `download_comments_enabled`（`?? 'on'`，strict `!== 'on'` 跳过）；`DownloadDanmakuAction` 读 `fav_time_exclude`/`fav_exclude`（缺失处理不对称）；`danmaku_download_enabled` 只控制事件监听器不控制手动接口/`app:danmaku-download`；`DownloadCommentsAction` 不更新 `videos.comments_updated_at`；`DownloadDanmakuAction` 更新 `video_parts.danmaku_downloaded_at`；`DownloadDanmakuJob` 手动 `onQueue('fast')` 覆盖构造默认 `slow`，`refresh` 不覆盖（`slow`）+ 每分钟延迟。
10. **统计缓存口径**：`stat_comments`/`stat_emotes`/`stat_danmaku` 依赖模型事件；`upsert`/bulk delete/`DanmakuFileStore` 操作不触发，故 `GET /api/system/info` 可能滞后实际值；`db_size` 仅主库不含 `comments.sqlite`；`CalculateSystemStats` 的 `stat_db_size` 与 `SystemService` 实时 `db_size` 算法不同（后者实时 `page_count*page_size`）。`app:calculate-system-stats` 生产建议定期跑（`system_stats` 定时任务默认每日 06:00 等，受 `scheduled_tasks` 配置影响）。
11. **静态文件无鉴权**：`/storage/*` 由 Caddy 直接服务，不经过 Laravel 认证；`/storage/danmaku/{cid}.json.gz` 可被任意知道路径者下载；与 `EnsureSsoAuthenticated` 隔离。**Go 决策（已确认）：保持不鉴权，并实现 Range 与 base_path 前缀一致性。**
12. **`GET /api/videos/{id}/comments` 与 `/replies` 错误面**：无 404/422；空视频/空 root 一律空分页；`per_page` 非数字/负数 500；`per_page=0` 回退 15；`page` 非法回退 1；DB 连接/表缺失为 500 JSON。前端对错误无全局拦截/提示（评论组件只 console.error）。
13. **前端已兼容但 Go 勿臆造字段**：响应无 `member`（前端 `reply.member?.uname` 回落 `'用户'`）、无 `rcount`（前端依次回退 `replies_count`/`replies.length`）、无 `video` 关系对象、Comment 无 `$hidden` 过滤；`CommentUser` 返回 `updated_at` 但无 `created_at`。`pictures`/`emotes` 的 `asset()` 形式随部署（根绝对 URL / 子路径根相对）变化，Go 需复用相同 base_path/asset 构造规则。

### 5.1 审计与测试证据（现工作区）

- 只读源码路径：`routes/api.php:15-20,54-64`、`app/Http/Controllers/VideoController.php:94-105,140-177,187-217,220-299,320-359`、`app/Models/{Comment,CommentUser,Emote,Danmaku,DanmakuFile,Setting}.php`、`app/Traits/UsesCommentsDatabase.php`、`app/Helper/Helper.php:164-211`、`config/{database,danmaku,filesystems,cache,sso,password_login,services}.php`、`app/Services/{Comment/EmoteResolver,Danmaku/DanmakuFileStore,DanmakuConverterService,VideoManager/DanmakuService,VideoManager/VideoService,CommentImageService,SystemService,SettingsService,DownloadFilterService}.php`、`app/Services/VideoManager/Actions/{Danmaku/DownloadDanmakuAction,Video/DownloadCommentsAction}.php`、`app/Jobs/{DownloadDanmakuJob,DownloadCommentsJob}.php`、`app/Console/Commands/{SplitCommentsDb,ArchiveLegacyComments,CommentsBackfillUsers,CommentsReclaimSpace,DanmakuMigrateToFiles,DanmakuDownload,DownloadAllComments,CalculateSystemStats,CleanupOrphanData}.php`、`routes/console.php:154-178`、`deploy/Caddyfile`、`entrypoint.sh`、`resources/js/**`（详见各节引用）。
- 已存在自动化用例（与本节相关）：`tests/Feature/CommentNormalizationTest.php`（Comment `toArray` 用户/表情归一）、`EmoteResolutionTest.php`（gif/png/webp 路径与未解析 null）、`DanmakuApiCacheTest.php`（`/api/danmaku` data/ETag/304/缓存/缺 id）、`DanmakuFileStoreTest.php`（写入/去重/自迁移/损坏/UTF-8/删除）、`tests/Unit/DanmakuConverterServiceTest.php`（mode/time/color/高级弹幕）、`SplitCommentsDbTest.php`（拆分/回滚/模型路由）、`ArchiveLegacyCommentsTest.php`（归档/恢复/回滚联锁）、`DownloadCommentsActionTest.php`、`VideoDeleteCleanupTest.php`（永久删除清理评论/弹幕文件/索引）、`VideoListSortTest.php`（`sort=danmaku` 子查询）、`SystemInfoAccuracyTest.php`（`db_size` 实时计算）。
- 本次审计补充的实测（内存 SQLite 只读内核启动，不写仓库数据）：`GET /api/videos/999999` → HTTP 404 `{"message":""}`；`/api/videos/999999/comments` 与 `/api/comments/123/replies` → HTTP 200 空分页（含 14 键与 `&laquo; Previous`/`Next &raquo;` links）；`/api/danmaku` 无 id → HTTP 200 `{"code":1,"message":"CID 参数不能为空","data":[]}`；`per_page=abc`/`-1` → HTTP 500（`{"message":"Server Error"}`），`per_page=0` → 200 且 `per_page=15`；`Comment` 序列化实测含 `comment_user`、`comment_user.avatar` 相对路径、顶层 `avatar`/`emotes` 绝对地址、`is_top` 布尔、UTC ISO 日期。
- 本次只读审计未修改任何源码/配置/其它文档；仅新增本文件 `docs/refactor/api/03_comments_danmaku.md`。
