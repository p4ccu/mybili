# 01 收藏夹与订阅（favorite_lists / favorite_list_videos / subscriptions / subscription_videos / upper / covers / coverables）

> 依据：`docs/refactor/api_contract.md`（总契约）、`docs/refactor/schema_database.sql`、`docs/refactor/schema_comments.sql`、`docs/refactor/comments-db-split.json`，以及当前工作区只读源码。
> 本模块所有表均位于 **主库 `database.sqlite`（`sqlite` 连接）**，不涉及 `comments.sqlite` / `comments-db-split.json` 路由；`comments-db-split.json` 只影响 `comments` / `comment_users` / `emotes` 三表（`app/Traits/UsesCommentsDatabase.php`、`app/Helper/Helper.php:164-211`）。
> 本模块接口不读写 `settings` 表；仅 `BILIBILI_SETTING_READ_ONLY`（`config/services.php:51`）影响 `POST/PUT/PATCH/DELETE /api/subscription*` 写接口（`abort(403)`）。

## 0. 模块范围与重点核对项

### 0.1 涉及数据表（主库）

| 表 | 真实列（`schema_database.sql`） | 模型 | 本模块用途 |
| --- | --- | --- | --- |
| `favorite_lists` | `id,title,cover,ctime,mtime,media_count,cache_image,created_at,updated_at,sort_order` | `App\Models\FavoriteList` | 收藏夹主表；统一列表/详情/排序 |
| `favorite_list_videos` | `favorite_list_id,video_id,created_at,updated_at`；PK `(favorite_list_id,video_id)` | `App\Models\FavoriteListVideo` | 收藏夹-视频 pivot；无直接 API |
| `subscriptions` | `id,type,mid,list_id,name,url,cover,description,total,status,last_check_at,created_at,updated_at,cache_image,media_id,sort_order` | `App\Models\Subscription` | 订阅主表；列表/详情/增删改/排序 |
| `subscription_videos` | `subscription_id,video_id,bvid,created_at,updated_at`；PK `(subscription_id,video_id)` | `App\Models\SubscriptionVideo` | 订阅-视频 pivot；无直接 API |
| `upper` | `id,mid,name,face,created_at,updated_at`；唯一索引 `upper_mid_unique(mid)` | `App\Models\Upper` | UP 主缓存；内嵌于视频详情/轻量列表 `upper_name` |
| `covers` | `id,type,url,filename,path,mime_type,size,width,height,created_at`；唯一 `covers_filename_unique(filename)`、索引 `covers_url_index(url)` | `App\Models\Cover` | 本地封面元数据；`cover_info` / `cover_image` / `image_url` |
| `coverables` | `id,cover_id,coverable_type,coverable_id,created_at,updated_at`；唯一 `(coverable_id,coverable_type)`、索引 `(coverable_type,coverable_id)`、`cover_id` | `App\Models\Coverables` | 多态封面绑定；`coverable_type=get_class($model)` |

### 0.2 本模块接口清单（9 个路由条目）

1. `GET /api/fav` — `FavController@index`
2. `GET /api/fav/{fav}` — `FavController@show`
3. `POST /api/fav/reorder` — `FavController@reorder`
4. `GET /api/fav/{id}/videos` — `FavController@videos`
5. `GET /api/subscription` — `SubscriptionController@index`
6. `POST /api/subscription` — `SubscriptionController@store`
7. `GET /api/subscription/{subscription}` — `SubscriptionController@show`
8. `PUT|PATCH /api/subscription/{subscription}` — `SubscriptionController@update`
9. `DELETE /api/subscription/{subscription}` — `SubscriptionController@destroy`

### 0.3 重点核对结论（先看）

- **多态封面输出是双份的**：`LocalImagePrioritizerTrait::toArray()` 试图 `unset($array['coverImage'])`，但 Laravel 关系序列化默认 `snakeAttributes=true`，实际键是 `cover_image`（`vendor/.../HasAttributes.php:371-408`），所以 HTTP 响应中模型同时带 `cover_info`（Cover 对象或 `null`）与 `cover_image`（Cover 数组或 `[]`）；有封面时 `cover`/`face` 字段被替换为本地 `Storage::url(path)`（`/storage/...`，子路径部署为 `{base}/storage/...`）。CLI/队列上下文不注册 `withLocalCover` 全局 scope，`cover_image` 键不出现且 `cover` 保持原始远程 URL（`app/Traits/LocalImagePrioritizerTrait.php:13-60`）。
- **`cover_info` 内含 `pivot`**：`morphToMany(...)->withTimestamps()` 加载的 Cover 序列化时带 `pivot: {coverable_type, coverable_id, cover_id, created_at, updated_at}`（`app/Models/FavoriteList.php:34-38`、`Subscription.php:37-41`、`Upper.php:26-30`、`Video.php:86-90`）。
- **`FavoriteService` 的顶层详情/统一列表不返回 `cover_info`/`cover_image`**：统一列表显式把 `cover_info` 写死为 `null`（`app/Services/VideoManager/FavoriteService.php:43,61`）；详情对象没有这两个键；详情内嵌 `videos` 是 Eloquent 模型，仍带 `cover_info`/`cover_image`/`pivot`。
- **`FavoriteService` 顶层 `cover` 与 `SubscriptionController` 顶层 `cover` 取值不同**：统一列表/订阅列表/订阅详情/订阅更新返回的 `cover` 是模型 `toArray()` 后的本地 URL（有封面时）；`FavoriteService` 详情返回的 `cover` 是模型属性原始远程 URL（`$fav->cover` / `$subscription->cover`，`FavoriteService.php:140,100`）。
- **`FavoriteList` 详情 `description` 恒为 `""`**：schema 无 `intro` 列，`$fav->intro ?? ''` 回落空串；`fid`/`mid` 恒为 `null`（`FavoriteService.php:139,144-145`）。`Subscription` 详情 `season_id` 恒为 `null`（schema 无该列，`FavoriteService.php:106`）。
- **`Subscription` 的 `total` 是字符串**：schema `varchar`，模型无 cast；`GET /api/subscription` 返回 `"2"` 而非 `2`（`Subscription.php:15`、`schema_database.sql`）。`last_check_at` 经 `datetime:Y-m-d H:i` cast 输出 `"YYYY-MM-DD HH:MM"` 或 `null`（`Subscription.php:20-22`）。
- **`FavoriteList` 的 `ctime`/`mtime` 是 Unix 秒 int**（`timestamp` cast）；`created_at`/`updated_at` 默认 Eloquent 日期输出 UTC ISO-8601 字符串（如 `2024-12-31T16:00:00.000000Z`，DB 存 `2025-01-01 00:00:00` Asia/Shanghai）；`FavoriteService` 统一列表/详情把 `created_at`/`updated_at` 用 `strtotime()` 转成 Unix 秒 int。
- **`FavoriteListVideo` / `SubscriptionVideo` 没有独立 API**：只通过 `FavoriteList::videos()` / `Subscription::videos()` 的 `pivot` 字段暴露 `{favorite_list_id, video_id}` / `{subscription_id, video_id}`（无时间戳，因为关系未 `withTimestamps()`）；`coverables` 的 `pivot` 有时间戳（`withTimestamps()`）。
- **`FavController@videos` 返回的是轻量 SQL 结果，不是模型**：没有 `cover_info`/`cover_image`/`pivot`，只有 `cover_image_url`、`upper_name`、`danmaku_count`；`created_at` 是原始 DB 字符串，`pubtime`/`fav_time` 被 `strtotime()` 转 Unix 秒（`VideoService.php:401-474`）。
- **`FavController@reorder` 不校验 `ids`、不检查 `setting_read_only`、不触发缓存清理**；`ids` 非数组时静默返回成功（`FavController.php:75-92`）。
- **`SubscriptionController@store` 无参数校验**：`type`/`url` 直接传给 `SubscriptionService::addSubscription`，非法 URL 抛 `\Exception` 未捕获（默认 500）；成功只返回 `{message}`，不返回新订阅 ID（`SubscriptionController.php:45-52`、`SubscriptionService.php:79-171`）。
- **`SubscriptionController@update` 无参数校验**：`$request->all()` 直接 `fill()`；`Subscription::$fillable` 含 schema 不存在的 `season_id`（若传入会尝试写库导致 SQL 错误），而 `list_id`/`sort_order`/`cache_image` 不在 `$fillable` 会被忽略（`Subscription.php:15`、`SubscriptionService.php:190-195`）。
- **前端 `Subscription.vue` 的创建/更新请求未设置 `Content-Type: application/json`**：`resources/js/api/subscription.ts:23-53` 使用 `JSON.stringify(data)` 但无 headers；**Go 决策（已确认）：兼容前端零修改，接受无 JSON Content-Type 的裸 JSON body（按原始 body 尝试 JSON 解析）。**


---

## 1. 数据模型与双库归属

### 1.1 连接与分库判定

- 所有本模块表均在主库 `sqlite` 连接：`config/database.php:39-56`，数据库路径 `DB_DATABASE`（默认 `database_path('database.sqlite')`，Docker `DB_DATABASE=/data/database.sqlite`）。
- 本模块模型均**未使用** `UsesCommentsDatabase` trait；`comments_db_split_active()` 仅影响 `Comment`/`CommentUser`/`Emote`（`app/Traits/UsesCommentsDatabase.php:12-17`、`app/Helper/Helper.php:164-211`）。`comments-db-split.json` 存在与否不改变本模块任何查询连接。
- 主库 `foreign_key_constraints=true`（`DB_FOREIGN_KEYS` 默认 true，`config/database.php:47`），但本模块 7 张表在 `schema_database.sql` 中**均无外键约束**；关联完整性由应用层维护（`app/Console/Commands/CleanupOrphanData.php:19-88` 专门清理孤儿 pivot）。
- 主库连接 PRAGMA 由 `App\Database\PragmaConnector` 统一设置：`journal_mode=wal`、`busy_timeout=5000`、`synchronous=normal`、`foreign_keys=ON`、`cache_size=-8000`、`temp_store=1`、`mmap_size=33554432`（`app/Database/PragmaConnector.php:63-113`）。

### 1.2 模型属性逐项核对（`$fillable` / `$casts` / `$appends` / `$hidden` / 时间戳 / 关系）

| 模型（源） | `$table` / 主键 | `$fillable` | `$casts` | `$appends` | `$hidden` | 时间戳 | 关系/访问器 |
| --- | --- | --- | --- | --- | --- | --- | --- |
| `FavoriteList`（`app/Models/FavoriteList.php`） | `favorite_lists` / `id` | `id,title,cover,ctime,mtime,media_count`（**不含** `sort_order`、`cache_image`、`created_at`、`updated_at`） | `ctime=>timestamp`、`mtime=>timestamp`（输出 Unix 秒 int） | `cover_info` | 无 | 默认 `$timestamps=true`（`created_at`/`updated_at`） | `videos()` belongsToMany `Video` via `favorite_list_videos`，`orderBy('fav_time','desc')`；`coverImage()` morphToMany `Cover` via `coverables` + `withTimestamps()`；`getCoverInfoAttribute()`：relationLoaded 时取 `coverImage->first()`，否则 `coverImage()->first()`；使用 `LocalImagePrioritizerTrait` |
| `FavoriteListVideo`（`app/Models/FavoriteListVideo.php`） | `favorite_list_videos` / 复合 `['favorite_list_id','video_id']` | `favorite_list_id,video_id,created_at` | 无 | 无 | 无 | `$timestamps=true`；`$incrementing=false` | 无 Eloquent 关系；`created_at`/`updated_at` 由 Eloquent 自动维护 |
| `Subscription`（`app/Models/Subscription.php`） | `subscriptions` / `id` | `type,mid,season_id,media_id,name,description,cover,url,total,status,last_check_at`（**不含** `list_id`、`sort_order`、`cache_image`；`season_id` 在 schema 中不存在） | `last_check_at=>datetime:Y-m-d H:i`（输出 `"YYYY-MM-DD HH:MM"` 或 `null`） | `cover_info` | 无 | 默认 `$timestamps=true` | 常量 `STATUS_ACTIVE=1`、`STATUS_DISABLED=0`；`videos()` belongsToMany `Video` via `subscription_videos`（无排序）；`coverImage()` morphToMany `Cover` via `coverables` + `withTimestamps()`；`getCoverInfoAttribute()` 同 FavoriteList；使用 `LocalImagePrioritizerTrait` |
| `SubscriptionVideo`（`app/Models/SubscriptionVideo.php`） | `subscription_videos` / 复合 `['subscription_id','video_id']` | `subscription_id,video_id,bvid` | 无 | 无 | 无 | 默认 `$timestamps=true`（schema 有 `created_at`/`updated_at`）；`$incrementing=false` | `subscription()` belongsTo `Subscription(subscription_id→id)`；`video()` belongsTo `Video(video_id→id)` |
| `Upper`（`app/Models/Upper.php`） | `upper` / `id` | `mid,name,face` | `mid=>integer`、`name=>string`、`face=>string` | `cover_info` | 无 | 默认 `$timestamps=true` | `coverImage()` morphToMany `Cover` via `coverables` + `withTimestamps()`；`getCoverInfoAttribute()` **不检查 relationLoaded，始终执行 `$this->coverImage()->first()`**（额外查询）；使用 `LocalImagePrioritizerTrait` |
| `Cover`（`app/Models/Cover.php`） | `covers` / `id` | `url,type,filename,path,mime_type,size,width,height`（`id`/`created_at` 不可批量赋值） | 无 | `image_url` | 无 | `UPDATED_AT=null`，仅 `created_at` | `coverables()` hasMany `Coverables(cover_id)`；`videos()`/`favoriteLists()`/`uppers()` morphedByMany；`getImageUrlAttribute()`：`path ? Storage::url(path) : null` |
| `Coverables`（`app/Models/Coverables.php`） | `coverables` / `id` | `cover_id,coverable_id,coverable_type` | 无 | 无 | 无 | 默认 `$timestamps=true` | `cover()` belongsTo `Cover(cover_id)`；`coverable()` morphTo |

> `FavoriteList`/`Subscription`/`Upper` 的 `cover_info` 访问器在 `coverImage` 关系已加载时取集合第一条；`LocalImagePrioritizerTrait` 在 HTTP 请求自动 `with('coverImage')`（`!app()->runningInConsole()`），CLI 不自动加载（`LocalImagePrioritizerTrait.php:13-21`）。`Cover` 的 `created_at` 默认 Eloquent 日期序列化为 UTC ISO-8601 字符串（`2024-12-31T16:00:00.000000Z` 对应 DB `2025-01-01 00:00:00` Asia/Shanghai）；`Cover` 无 `updated_at` 字段。


### 1.3 `covers` / `coverables` 多态封面精确规则

- 写入（`app/Services/CoverService.php:30-101`）：
  - 下载/优化图片到 `storage/app/public/images`（`DownloadImageService::getImageLocalPath`，`app/Services/DownloadImageService.php:117-129`）；`covers.path` 存相对 `storage/app/public` 的路径（`get_relative_path($finalPath)`，`Helper.php:107-120`，如 `images/xxx.webp`）；`covers.filename` 唯一（WebP 优先，失败保留原扩展名）；`covers.url` 为原始远程 URL；`covers.type` 由调用方传入：`favorite`（`FavoriteImageDownload.php:35`）、`subscription`（`SubscriptionImageDownload.php:41`）、`video`（`VideoImageDownload.php:52`）、`avatar`（`UpperService.php:33` 用于 Upper）。
  - `Coverables::updateOrCreate(['coverable_id'=>$model->id,'coverable_type'=>get_class($model)], ['cover_id'=>$cover->id])`（`CoverService.php:84-94`）；`coverable_type` 实际值：`App\Models\FavoriteList`、`App\Models\Subscription`、`App\Models\Video`、`App\Models\Upper`；唯一约束 `(coverable_id, coverable_type)` 保证一个模型最多一条封面绑定。
  - 触发事件 `CoverImageStored`（`CoverService.php:97`）；`DownloadCoverImageJob` 队列 `default`、`tries=3`、`backoff=[60,300,600]`；成功后以 10 秒 Redis 锁 `video_list:rebuild_scheduled` 防抖，延迟 2 秒派发 `RebuildVideosCacheJob` 到 `fast` 队列，后者重建 `video_list:v2` 并删除 `fav_videos:*` / `sub_videos:*` 缓存（`app/Jobs/DownloadCoverImageJob.php:45-70`、`app/Jobs/RebuildVideosCacheJob.php:14-45`）。
- 读取/序列化（HTTP 请求）：
  - `Cover` 序列化字段：`id,type,url,filename,path,mime_type,size,width,height,created_at,image_url`（`created_at` ISO UTC 或 `null`；`image_url` 为 `Storage::url(path)`，根部署 `/storage/images/...`，子路径部署 `{base}/storage/images/...`）。
  - `cover_info`：`Cover` 对象（含 `pivot`）或 `null`；`cover_image`：`Cover` 对象数组（含 `pivot`）或 `[]`（`snakeAttributes` 导致 trait 的 `unset($array['coverImage'])` 未生效）。
  - `cover`/`face` 字段：若 `coverImage` 非空，`LocalImagePrioritizerTrait::toArray()` 用 `Storage::url(localCover->path)` 覆盖 `cover`/`face`/`avatar`/`pic` 中非空字段；无封面时保持 DB 原始值（远程 URL 或空串）。
  - `cover_info.pivot` 字段：`{coverable_type, coverable_id, cover_id, created_at, updated_at}`（`created_at`/`updated_at` ISO UTC）；`cover_image[]` 元素同样带该 `pivot`。
- 异步封面下载触发：
  - 收藏夹：`FavoriteUpdated` → `FavoriteImageDownload`（`app/Listeners/FavoriteImageDownload.php:17-39`），仅当 `oldCover != newCover && newCover != ''` 且 `isCoverable` 为 false 时派发 `DownloadCoverImageJob($newCover,'favorite',$resource)`。
  - 订阅：`SubscriptionUpdated` → `SubscriptionImageDownload`（`app/Listeners/SubscriptionImageDownload.php:21-45`），同上，type=`subscription`。
  - 视频：`VideoUpdated` → `VideoImageDownload`（`app/Listeners/VideoImageDownload.php:22-56`），无效视频跳过，type=`video`。
  - UP 主：`UpperTryUpdated` → `UpperUpdate` → `UpperService::saveUpperInfo`，保存后派发 `DownloadCoverImageJob($face,'avatar',$upper)`（`app/Listeners/UpperUpdate.php:24-34`、`app/Services/UpperService.php:21-38`）。
  - `isCoverable` 只检查 `coverables` 是否已有该 `(coverable_id, coverable_type)` 记录，不检查 URL 是否变化（`CoverService.php:150-160`）。

### 1.4 软删除、排序、缓存与异步动作（本模块）

- **软删除**：本模块 7 张表均无 `deleted_at` 列，模型均未使用 `SoftDeletes`；但内嵌 `videos` 是 `Video` 模型（使用 `SoftDeletes`），Eloquent 关系查询自动排除 `deleted_at IS NOT NULL` 的视频；`FavController@videos` 的轻量 SQL 显式 `whereNull('videos.deleted_at')`（`VideoService.php:412,444`）。`FavoriteList`/`Subscription` 本身无软删除。
- **排序**：
  - `GET /api/fav`：`FavoriteList` 查询 `sort_order asc, id desc`；`Subscription` 查询 `id desc`；合并后 `usort` 按 `sort_order asc`，相同则 `abs(id) desc`（`FavoriteService.php:17-74`）。
  - `GET /api/fav/{fav}` 收藏夹详情 `videos`：`FavoriteList::videos()` 已 `orderBy('fav_time','desc')`，查询再 `orderBy('videos.fav_time','desc')->orderBy('videos.created_at','desc')`（`FavoriteService.php:150-160`）。
  - `GET /api/fav/{fav}` 订阅详情 `videos`：`orderBy('videos.pubtime','desc')->orderBy('videos.created_at','desc')`（`FavoriteService.php:113-123`）。
  - `GET /api/fav/{id}/videos`：收藏夹 `COALESCE(strftime('%s', videos.fav_time), CAST(videos.fav_time AS INTEGER), strftime('%s', videos.created_at)) DESC, videos.created_at DESC`；订阅 `videos.pubtime DESC, videos.created_at DESC`（`VideoService.php:426-427,456-457`）。
  - `GET /api/subscription`：`Subscription::query()->get()` **无显式 ORDER BY**（SQLite 自然顺序，通常按 rowid/id 升序，但 SQL 不保证）；`GET /api/subscription/{id}` 的 `videos` 按 `videos.pubtime desc`（`SubscriptionController.php:88-96`）。
- **缓存**：
  - `GET /api/fav/{id}/videos` 走 Redis：收藏夹键 `fav_videos:v2:{favId}`，订阅键 `sub_videos:{subId}`，TTL 600 秒；命中直接 `json_decode` 返回，未命中查询后 `json_encode` 写入（`VideoService.php:369-399`）。`RebuildVideosCacheJob` 会扫描删除 `fav_videos:*`、`sub_videos:*`（`app/Jobs/RebuildVideosCacheJob.php:36-45`）；`UpdateVideosCache` 监听器只重建全局 `video_list:v2`，不清理这两个键（`app/Listeners/UpdateVideosCache.php:27-44`）。
  - `GET /api/fav`、`GET /api/fav/{fav}`、`GET /api/subscription`、`GET /api/subscription/{id}` 无 Redis 缓存；`GET /api/subscription` 的 `dominant_color` 每次实时读取本地封面文件计算（`SubscriptionController.php:21-40`）。
- **异步动作**：
  - `POST /api/subscription`：`UpdateSubscriptionJob($subscription, true)`，队列 `default`，`tries=3`、`timeout=600`、`backoff=[60,120]`（`app/Jobs/UpdateSubscriptionJob.php:12-40`）；job 内 `SubscriptionService::updateSubscription` 更新订阅/视频并触发 `SubscriptionUpdated`（进而可能派发封面下载 `DownloadCoverImageJob`）。
  - `DELETE /api/subscription/{id}`：`SubscriptionService::deleteSubscription` 对未被收藏夹/其他订阅引用的视频调用 `VideoService::deleteVideos($removeIds)`（默认 `permanent=true`，会 `forceDelete` 并清理弹幕/评论/分P/pivot/封面关联，触发 `VideoUpdated` 事件）；`UpdateVideosCache` 监听器（队列 `fast`，20 秒锁）重建全局视频缓存（`app/Services/SubscriptionService.php:22-67`、`app/Services/VideoManager/VideoService.php:241-371`、`app/Listeners/UpdateVideosCache.php`）。
  - `PUT/PATCH /api/subscription/{id}`：只 `fill()+save()`，不派发 `UpdateSubscriptionJob`，不触发 `SubscriptionUpdated`（因此不会自动下载新封面）；`POST /api/fav/reorder` 只更新 `sort_order`，无异步动作。


---

## 2. 通用响应片段（逐字段，HTTP 请求实测）

### 2.1 `Cover` / `cover_info` / `cover_image` / `pivot`

`Cover` 对象（`cover_info` 或 `cover_image[]` 元素）完整字段：

```json
{
  "id": 3,
  "type": "video",
  "url": "https://remote/v.jpg",
  "filename": "v.webp",
  "path": "images/v.webp",
  "mime_type": "image/webp",
  "size": 10,
  "width": 1,
  "height": 1,
  "created_at": "2024-12-31T16:00:00.000000Z",
  "image_url": "/storage/images/v.webp",
  "pivot": {
    "coverable_type": "App\\Models\\Video",
    "coverable_id": 1,
    "cover_id": 3,
    "created_at": "2024-12-31T16:00:00.000000Z",
    "updated_at": "2024-12-31T16:00:00.000000Z"
  }
}
```

- `id` int；`type` string（`favorite`/`subscription`/`video`/`avatar`）；`url` string（原始远程 URL）；`filename` string；`path` string（相对 `storage/app/public`）；`mime_type` string；`size`/`width`/`height` int；`created_at` ISO-8601 UTC 字符串或 `null`；`image_url` string（`Storage::url(path)`，根部署 `/storage/...`，子路径部署 `{base}/storage/...`）；`pivot` 对象（`coverables` 关联字段，`created_at`/`updated_at` ISO UTC）。
- 无封面时：`cover_info: null`、`cover_image: []`；有封面时：`cover_info` 为上述对象、`cover_image` 为 `[上述对象]`（HTTP 请求下两者同时出现；CLI/队列上下文无 `cover_image` 键）。
- `coverables` 表本身不直接暴露；其字段仅通过 `pivot` 出现：`coverable_type` string、`coverable_id` int、`cover_id` int、`created_at`/`updated_at` ISO UTC。

### 2.2 `Upper`（内嵌于 `GET /api/videos/{id}` 的 `upper` 字段）

`VideoController@show` 执行 `$video->load(['favorite','subscriptions','upper','audioPart'])`（`app/Http/Controllers/VideoController.php:94-105`）；`Video::upper()` 是 `belongsTo(Upper::class,'upper_id','mid')`（`Video.php:77-80`）。HTTP 请求下 `Upper` 序列化字段：

```json
{
  "id": 1,
  "mid": 123,
  "name": "UP",
  "face": "/storage/images/face.webp",
  "created_at": "2024-12-31T16:00:00.000000Z",
  "updated_at": "2024-12-31T16:00:00.000000Z",
  "cover_info": {
    "id": 4,
    "type": "avatar",
    "url": "https://remote/face.jpg",
    "filename": "face.webp",
    "path": "images/face.webp",
    "mime_type": "image/webp",
    "size": 10,
    "width": 1,
    "height": 1,
    "created_at": "2024-12-31T16:00:00.000000Z",
    "image_url": "/storage/images/face.webp",
    "pivot": {
      "coverable_type": "App\\Models\\Upper",
      "coverable_id": 123,
      "cover_id": 4,
      "created_at": "2024-12-31T16:00:00.000000Z",
      "updated_at": "2024-12-31T16:00:00.000000Z"
    }
  },
  "cover_image": []
}
```

- `id` int；`mid` int（`$casts`）；`name` string；`face` string（有本地封面时被替换为本地 URL，否则原始远程 URL/空串）；`created_at`/`updated_at` ISO UTC 或 `null`；`cover_info` Cover 对象或 `null`；`cover_image` 数组（HTTP，有封面时为含 Cover 对象的数组）。
- `Upper::getCoverInfoAttribute()` 不检查 `relationLoaded`，即使全局 scope 已预加载 `coverImage` 仍会额外执行一次 `coverImage()->first()` 查询（`app/Models/Upper.php:34-37`）。
- `GET /api/fav/{id}/videos` 不返回 `upper` 对象，只返回 `upper_id`（int|null）与 `upper_name`（string|null，来自 `leftJoin upper ON upper.mid = videos.upper_id` 的 `upper.name`）；`upper` 表无 `upper_id` 外键，`videos.upper_id` 指向 `upper.mid`。
- 前端 `VideoView.vue:54-62` 读取 `videoInfo.upper.cover_info?.image_url`、`videoInfo.upper.mid`、`videoInfo.upper.name`；`resources/js/api/upper.ts` 仅定义类型（`mid,name,face,cover_info`），无独立接口。


### 2.3 收藏夹/订阅内嵌 `Video` 对象（`videos` 数组元素）

**收藏夹详情 `GET /api/fav/{positive}` 的 `videos[]`**（`FavoriteService.php:150-160`，HTTP 实测）：

```json
{
  "id": 1,
  "title": "Video1",
  "cover": "/storage/images/v.webp",
  "pubtime": 1735660800,
  "fav_time": 1735747200,
  "frozen": 0,
  "page": 1,
  "video_downloaded_num": 1,
  "audio_downloaded_num": 0,
  "bvid": "BV1",
  "duration": 100,
  "invalid": 0,
  "view": 50,
  "cover_info": { "id": 3, "type": "video", "url": "https://remote/v.jpg", "filename": "v.webp", "path": "images/v.webp", "mime_type": "image/webp", "size": 10, "width": 1, "height": 1, "created_at": "2024-12-31T16:00:00.000000Z", "image_url": "/storage/images/v.webp", "pivot": { "coverable_type": "App\\Models\\Video", "coverable_id": 1, "cover_id": 3, "created_at": "2024-12-31T16:00:00.000000Z", "updated_at": "2024-12-31T16:00:00.000000Z" } },
  "pivot": { "favorite_list_id": 1, "video_id": 1 },
  "cover_image": [ /* 同上 Cover 对象数组，无封面时为 [] */ ]
}
```

**订阅详情 `GET /api/fav/{negative}` 与 `GET /api/subscription/{id}` 的 `videos[]`**（`FavoriteService.php:113-123`、`SubscriptionController.php:88-96`）：

```json
{
  "id": 1,
  "title": "Video1",
  "cover": "/storage/images/v.webp",
  "pubtime": 1735660800,
  "frozen": 0,
  "page": 1,
  "video_downloaded_num": 1,
  "audio_downloaded_num": 0,
  "bvid": "BV1",
  "duration": 100,
  "invalid": 0,
  "view": 50,
  "cover_info": { /* 同收藏夹详情 Cover 对象含 pivot，或 null */ },
  "pivot": { "subscription_id": 1, "video_id": 1 },
  "cover_image": [ /* Cover 对象数组，或 [] */ ]
}
```

- 字段类型：`id` int；`title` string；`cover` string（有本地封面时 `LocalImagePrioritizerTrait` 替换为本地 URL，否则原始远程 URL）；`pubtime` int Unix 秒（`UnixTimestamp` cast）；收藏夹详情额外有 `fav_time` int|null（订阅详情无 `fav_time`）；`frozen`/`invalid` 为 SQLite tinyint 数值 **`0`/`1`**（不是布尔 `true/false`）；`page` int；`video_downloaded_num`/`audio_downloaded_num` int；`bvid` string；`duration` int；`view` int；`cover_info` Cover 对象或 `null`；`pivot` 仅含关联键（无时间戳）；`cover_image` Cover 数组或 `[]`。
- 未 select 的字段不会出现：`link,intro,attr,cache_image,created_at,updated_at,video_downloaded_at,upper_id,deleted_at,comments_updated_at,type,tags` 等均不在内嵌视频对象中（`FavoriteService.php:113-123,150-160`、`SubscriptionController.php:88-96`）。
- 排序：收藏夹详情 `videos` 按 `fav_time desc, created_at desc`；订阅详情 `videos` 按 `pubtime desc, created_at desc`；`Video` 的 `SoftDeletes` 全局 scope 自动排除 `deleted_at IS NOT NULL` 的视频。

### 2.4 日期、布尔、可空与 `pivot` 约定

- **Unix 秒 int**：`FavoriteList.ctime/mtime`（`timestamp` cast）；`FavoriteService` 统一列表/详情的 `created_at`/`updated_at`（`strtotime`）；`FavoriteService` 订阅详情 `last_check_at`（`strtotime($subscription->last_check_at)`，Carbon 可被 `strtotime` 转 int）；内嵌视频 `pubtime`/`fav_time`（`UnixTimestamp` cast）；`FavController@videos` 的 `pubtime`/`fav_time`（`strtotime`）。
- **UTC ISO-8601 字符串**：Eloquent 默认日期字段 `created_at`/`updated_at`（`FavoriteList`/`Subscription`/`Upper`/`Cover`/`Coverables`/`Cover` 的 `created_at`、`pivot.created_at/updated_at`）经 `serializeDate()` → Carbon `toJSON()`，形如 `2024-12-31T16:00:00.000000Z`（DB 存 Asia/Shanghai 本地时间 `2025-01-01 00:00:00`）。
- **自定义格式字符串**：`Subscription.last_check_at` 经 `datetime:Y-m-d H:i` cast 输出 `"2025-01-03 12:34"`（无秒、无时区）或 `null`。
- **原始 DB 字符串**：`FavController@videos` 的 `created_at` 未转换，输出 `"2025-01-01 00:00:00"`（SQLite 存储格式）。
- **布尔/数值**：`frozen`/`invalid` 为 `0`/`1` 数值；`status` 为 `0`/`1` 数值；`media_count`/`page`/`duration`/`view`/`video_downloaded_num`/`audio_downloaded_num`/`danmaku_count`/`sort_order` 为 int；`total`（Subscription）为 string；`mid`（Subscription）为 string；`upper_id` 为 int|null。
- **可空**：`cover_info` 无封面为 `null`；`cover_image` 无封面为 `[]`；`cover` 无封面为原始远程 URL（可能为空串）；`description` 收藏夹统一列表/详情为 `""`；`fid`/`mid`（收藏夹详情）为 `null`；`season_id`（订阅详情）为 `null`；`last_check_at` 为 `null`；`list_id`/`media_id` 为 `null`；`upper_name`/`upper_id` 可为 `null`；`fav_time` 可为 `null`。
- **`pivot`**：`FavoriteList::videos()`/`Subscription::videos()` 的 pivot 只有外键两列（无时间戳）；`coverables` 的 pivot 含 `coverable_type,coverable_id,cover_id,created_at,updated_at`（`withTimestamps()`）。


---

## 3. 接口契约（逐接口固定 5 项）

### 3.1 `GET /api/fav`

#### 1) Method 与完整路径
`GET /api/fav`（`routes/api.php:12`，`Route::apiResource('/fav', FavController::class)->only(['show','index'])` 的 index；无路由参数）。

#### 2) 鉴权要求与 Query/Body 参数
- 鉴权：`api` 中间件组 + `EnsureSsoAuthenticated`（`bootstrap/app.php:17-20,31-32`）。`SSO_ENABLED=false` 且 `PASSWORD_LOGIN_ENABLED=false` 时免鉴权；任一开启时需有效 `sso_ticket` Cookie（API Key 仅对 `/api/cookie*` 生效，不适用于本接口）；未登录返回 HTTP 401 JSON `{message:"Unauthenticated.",sso_redirect:"...",login_redirect:"..."}`（`EnsureSsoAuthenticated.php:73-79`）。
- Query 参数：无（控制器 `index()` 不读取任何参数）。
- Body：无。
- 无 `setting_read_only` 检查；无分页参数；无 CSRF（`api` 组）。

#### 3) 响应 JSON 精确结构与真实示例
返回 **JSON 数组**（非对象、无分页包装、无 `code`/`data` 包装）；每项为收藏夹或订阅的统一结构（`FavoriteService::getUnifiedContentList`，`app/Services/VideoManager/FavoriteService.php:15-77`）。HTTP 实测示例（含一个订阅、一个收藏夹）：

```json
[
  {
    "id": -1,
    "type": "subscription",
    "title": "UP",
    "description": "desc",
    "cover": "/storage/images/u.webp",
    "media_count": 2,
    "created_at": 1735660800,
    "updated_at": 1735747200,
    "ctime": 1735660800,
    "mtime": 1735747200,
    "cover_info": null,
    "sort_order": 0
  },
  {
    "id": 1,
    "type": "favorite",
    "title": "Fav",
    "description": "",
    "cover": "/storage/images/f.webp",
    "media_count": 2,
    "created_at": 1735660800,
    "updated_at": 1735747200,
    "ctime": 1735660800,
    "mtime": 1735747200,
    "cover_info": null,
    "sort_order": 1
  }
]
```

逐字段：
- `id`：int；收藏夹为正数 `favorite_lists.id`，订阅为负数 `-subscriptions.id`（`FavoriteService.php:33,51`）。
- `type`：string，固定 `"favorite"` 或 `"subscription"`。
- `title`：string；收藏夹 `favorite_lists.title`，订阅 `subscriptions.name`。
- `description`：string；收藏夹取 `$fav['intro'] ?? ''`（schema 无 `intro` 列，**恒为 `""`**）；订阅取 `subscriptions.description`。
- `cover`：string；来自模型 `toArray()` 的 `cover` 字段——有本地封面时被 `LocalImagePrioritizerTrait` 替换为本地 URL（`/storage/images/...` 或 `{base}/storage/...`），无封面时为 DB 原始远程 URL/空串（HTTP 实测）。
- `media_count`：int；收藏夹 `favorite_lists.media_count`；订阅 `intval(subscriptions.total)`（`total` 是 varchar，转 int）。
- `created_at`/`updated_at`：int Unix 秒或 `null`；由模型 `toArray()` 的 ISO 字符串经 `strtotime()` 转换（`FavoriteService.php:39-40,57-58`）。
- `ctime`/`mtime`：int Unix 秒或 `null`；收藏夹来自 `FavoriteList` 的 `timestamp` cast（`ctime`/`mtime`）；订阅取 `strtotime(created_at)`/`strtotime(updated_at)`（`FavoriteService.php:41-42,59-60`）。
- `cover_info`：**恒为 `null`**（服务显式写死，不返回实际 Cover 对象，`FavoriteService.php:43,61`）；不包含 `cover_image` 键。
- `sort_order`：int；收藏夹/订阅 `sort_order` 列（`FavoriteService.php:44,62`）。

#### 4) 数据库与文件读取逻辑
- 数据库：主库 `database.sqlite`（`sqlite` 连接）；读取 `favorite_lists`、`subscriptions` 两张表；不涉及 `comments.sqlite` / `comments-db-split.json`。
- 查询：`FavoriteList::query()->orderBy('sort_order','asc')->orderBy('id','desc')->get()->toArray()`；`Subscription::query()->orderBy('id','desc')->get()->toArray()`（`FavoriteService.php:17-26`）。HTTP 请求下 `LocalImagePrioritizerTrait` 全局 scope 自动 `with('coverImage')`，因此 `cover` 可能被替换为本地 URL；`cover_info` 虽被模型追加但服务丢弃并写 `null`。
- 合并排序：`usort` 先按 `sort_order` 升序；相同则按 `abs(id)` 降序（`FavoriteService.php:66-74`）。`sort_order` 相同且 `abs(id)` 相同的收藏夹/订阅相对顺序由 `usort` 稳定性决定（PHP 8 稳定排序，收藏夹先于订阅加入数组）。
- 无软删除过滤（两表无 `deleted_at`）；无聚合统计；无 Redis 缓存；无文件读取（封面 URL 仅字符串拼接，不检查文件存在）。

#### 5) 边界与异常行为
- 空结果：无收藏夹且无订阅时返回 HTTP 200 `[]`（`FavController.php:22-27`）。
- 鉴权失败：HTTP 401 JSON（见上）；`setting_read_only` 不影响本接口。
- 数据库异常：未捕获，Laravel 默认 500 JSON（`APP_DEBUG` 决定是否含堆栈）。
- 无异步队列/维护动作。


### 3.2 `GET /api/fav/{fav}`

#### 1) Method 与完整路径
`GET /api/fav/{fav}`（`routes/api.php:12` 的 `show`；路由参数 `{fav}` 为字符串，控制器 `show(string $id)` 内 `intval($id)`；`FavController.php:41-56`）。

#### 2) 鉴权要求与 Query/Body 参数
- 鉴权同 §3.1（`api` 组 + `EnsureSsoAuthenticated`；API Key 不适用；未登录 401 JSON）。
- Path 参数：`fav`（string，必填，无校验）；`intval` 后：正数=收藏夹 ID，负数=订阅 ID（取 `abs`），`0`/非数字→按收藏夹 ID 0 查询→不存在。
- Query/Body：无。
- 无 `setting_read_only` 检查；无分页；无 CSRF。

#### 3) 响应 JSON 精确结构与真实示例
- 正数 `fav`：收藏夹统一详情对象（`FavoriteService::getUnifiedContentDetail`，`FavoriteService.php:126-163`）；负数 `fav`：订阅统一详情对象（`FavoriteService.php:87-125`）；不存在返回 HTTP 200 `[]`（不是 404）。
- **顶层字段（收藏夹详情）**：`id`(int 正数)、`type`(`"favorite"`)、`title`(string)、`description`(string，恒 `""`)、`cover`(string，**原始 DB 远程 URL**，不是本地 URL)、`media_count`(int)、`created_at`(int Unix 秒|null)、`updated_at`(int Unix 秒|null)、`fid`(null)、`mid`(null)、`videos`(数组)。**顶层没有 `cover_info`、`cover_image`、`ctime`、`mtime`、`sort_order`、`url`、`total` 等键**。
- **顶层字段（订阅详情）**：`id`(int 负数)、`type`(`"subscription"`)、`title`(string，`subscriptions.name`)、`description`(string)、`cover`(string，**原始 DB 远程 URL**)、`media_count`(int，`intval(total)`)、`created_at`(int Unix 秒|null)、`updated_at`(int Unix 秒|null)、`subscription_type`(string，`subscriptions.type`)、`mid`(string)、`season_id`(null，schema 无此列)、`status`(int 0/1)、`last_check_at`(int Unix 秒|null)、`videos`(数组)。**顶层没有 `cover_info`、`cover_image`、`url`、`list_id`、`media_id`、`total`、`sort_order`、`cache_image` 等键**。
- 内嵌 `videos` 字段与 §2.3 完全一致（收藏夹详情 `pivot` 为 `{favorite_list_id,video_id}` 且含 `fav_time`；订阅详情 `pivot` 为 `{subscription_id,video_id}` 且无 `fav_time`）；`videos` 元素带 `cover_info`（Cover 对象含 `pivot` 或 `null`）、`cover_image`（Cover 数组或 `[]`）、`cover`（有本地封面时为本地 URL，否则原始远程 URL）。

HTTP 实测收藏夹详情（`GET /api/fav/1`）：

```json
{
  "id": 1,
  "type": "favorite",
  "title": "Fav",
  "description": "",
  "cover": "https://remote/f.jpg",
  "media_count": 2,
  "created_at": 1735660800,
  "updated_at": 1735747200,
  "fid": null,
  "mid": null,
  "videos": [
    {
      "id": 1,
      "title": "Video1",
      "cover": "/storage/images/v.webp",
      "pubtime": 1735660800,
      "fav_time": 1735747200,
      "frozen": 0,
      "page": 1,
      "video_downloaded_num": 1,
      "audio_downloaded_num": 0,
      "bvid": "BV1",
      "duration": 100,
      "invalid": 0,
      "view": 50,
      "cover_info": {
        "id": 3,
        "type": "video",
        "url": "https://remote/v.jpg",
        "filename": "v.webp",
        "path": "images/v.webp",
        "mime_type": "image/webp",
        "size": 10,
        "width": 1,
        "height": 1,
        "created_at": "2024-12-31T16:00:00.000000Z",
        "image_url": "/storage/images/v.webp",
        "pivot": {
          "coverable_type": "App\\Models\\Video",
          "coverable_id": 1,
          "cover_id": 3,
          "created_at": "2024-12-31T16:00:00.000000Z",
          "updated_at": "2024-12-31T16:00:00.000000Z"
        }
      },
      "pivot": { "favorite_list_id": 1, "video_id": 1 },
      "cover_image": [ /* 同 cover_info 的 Cover 对象数组 */ ]
    },
    {
      "id": 2,
      "title": "Video2",
      "cover": "https://remote/v2.jpg",
      "pubtime": 1735747200,
      "fav_time": null,
      "frozen": 0,
      "page": 1,
      "video_downloaded_num": 0,
      "audio_downloaded_num": 0,
      "bvid": "BV2",
      "duration": 200,
      "invalid": 1,
      "view": 10,
      "cover_info": null,
      "pivot": { "favorite_list_id": 1, "video_id": 2 },
      "cover_image": []
    }
  ]
}
```

HTTP 实测订阅详情（`GET /api/fav/-1`）：

```json
{
  "id": -1,
  "type": "subscription",
  "title": "UP",
  "description": "desc",
  "cover": "https://remote/u.jpg",
  "media_count": 2,
  "created_at": 1735660800,
  "updated_at": 1735747200,
  "subscription_type": "up",
  "mid": "123",
  "season_id": null,
  "status": 1,
  "last_check_at": 1735878840,
  "videos": [
    {
      "id": 2,
      "title": "Video2",
      "cover": "https://remote/v2.jpg",
      "pubtime": 1735747200,
      "frozen": 0,
      "page": 1,
      "video_downloaded_num": 0,
      "audio_downloaded_num": 0,
      "bvid": "BV2",
      "duration": 200,
      "invalid": 1,
      "view": 10,
      "cover_info": null,
      "pivot": { "subscription_id": 1, "video_id": 2 },
      "cover_image": []
    }
  ]
}
```

#### 4) 数据库与文件读取逻辑
- 数据库：主库 `database.sqlite`；`favorite_lists` / `subscriptions` 主表 + `favorite_list_videos` / `subscription_videos` pivot + `videos` + `covers` / `coverables`（HTTP 全局 scope 预加载 `coverImage`）。
- 收藏夹详情：`FavoriteList::where('id',$id)->first(['*'])`；`videos()` 查询 select `videos.id,title,cover,pubtime,fav_time,frozen,page,video_downloaded_num,audio_downloaded_num,bvid,duration,invalid,view`，`orderBy('videos.fav_time','desc')->orderBy('videos.created_at','desc')`（`FavoriteService.php:150-160`）；`Video` 的 `SoftDeletes` 全局 scope 自动排除 `deleted_at IS NOT NULL`。
- 订阅详情：`Subscription::where('id',abs($id))->first(['*'])`；`videos()` select `videos.id,title,cover,pubtime,frozen,page,video_downloaded_num,audio_downloaded_num,bvid,duration,invalid,view`，`orderBy('videos.pubtime','desc')->orderBy('videos.created_at','desc')`（`FavoriteService.php:113-123`）；同样排除软删除视频。
- 顶层 `cover` 取模型属性原始值（`$fav->cover` / `$subscription->cover`），不经过 `toArray()` 的本地 URL 替换；内嵌 `videos` 经 Eloquent 序列化，HTTP 下 `cover` 被替换为本地 URL、`cover_info`/`cover_image` 出现。
- 无 Redis 缓存；无文件读取（封面 URL 仅字符串）；无 `comments.sqlite` 访问。

#### 5) 边界与异常行为
- 不存在（含 `fav=0`、非数字、正数无对应收藏夹、负数无对应订阅）：HTTP 200 `[]`（`FavController.php:46-55`）。
- 收藏夹/订阅存在但无视频：`videos: []`。
- 鉴权失败：HTTP 401 JSON；`setting_read_only` 不影响本接口；无异步动作。


### 3.3 `POST /api/fav/reorder`

#### 1) Method 与完整路径
`POST /api/fav/reorder`（`routes/api.php:13`，`FavController@reorder`；无路由参数）。

#### 2) 鉴权要求与 Query/Body 参数
- 鉴权同 §3.1（`api` 组 + `EnsureSsoAuthenticated`；API Key 不适用；未登录 401 JSON）。
- Body（JSON；前端 `axios.post('/api/fav/reorder',{ids})` 自动 `Content-Type: application/json`，`resources/js/api/fav.ts:81-83`）：
  - `ids`：array，**非必填、无校验**（`$request->input('ids')`；`FavController.php:77`）；元素为数字或数字字符串；正数=收藏夹 ID，负数=订阅 ID（`abs` 后更新）；`0` 被忽略；缺失/非数组时静默不执行任何更新。
- 无 `setting_read_only` 检查；无 CSRF；无 Query 参数。

#### 3) 响应 JSON 精确结构与真实示例
固定返回：

```json
{ "code": 0, "message": "success" }
```

- `code`：int 固定 `0`；`message`：string 固定 `"success"`；HTTP 200；无 `data`、无 `ids`、无更新条数。即使 `ids` 缺失/非数组/全部不存在也返回同一响应（`FavController.php:91`）。

#### 4) 数据库与文件读取逻辑
- 数据库：主库 `database.sqlite`；`favorite_lists` 与 `subscriptions` 两张表；不涉及 `comments.sqlite` / `comments-db-split.json`。
- 逻辑（`FavController.php:78-90`）：若 `is_array($ids)`，在 `DB::transaction` 内遍历 `$ids as $index => $id`：
  - `$id > 0`：`FavoriteList::where('id',$id)->update(['sort_order'=>$index])`；
  - `$id < 0`：`Subscription::where('id',abs($id))->update(['sort_order'=>$index])`；
  - `sort_order` 取数组下标（从 `0` 开始）；使用 Query Builder `update`，绕过 `$fillable`（`FavoriteList`/`Subscription` 的 `$fillable` 均不含 `sort_order`）。
- 无软删除过滤（两表无 `deleted_at`）；无缓存清理（`GET /api/fav` 无缓存；`fav_videos`/`sub_videos` 缓存与排序无关）；无文件读取；无异步动作。

#### 5) 边界与异常行为
- `ids` 缺失、`null`、字符串、对象：不进入更新分支，HTTP 200 `{code:0,message:"success"}`。
- `ids` 含不存在的正/负 ID：`update` 影响 0 行，不报错；重复 ID：后出现的下标覆盖前一次 `sort_order`；`0` 忽略。
- 数据库异常：事务回滚，异常未捕获，Laravel 默认 500 JSON。
- 鉴权失败：HTTP 401 JSON；`setting_read_only` 不拦截本接口（与 `SubscriptionController` 写接口不同）。


### 3.4 `GET /api/fav/{id}/videos`

#### 1) Method 与完整路径
`GET /api/fav/{id}/videos`（`routes/api.php:14`，`FavController@videos`；路由参数 `{id}` 为字符串，控制器 `intval($id)`；`FavController.php:97-111`）。

#### 2) 鉴权要求与 Query/Body 参数
- 鉴权同 §3.1（`api` 组 + `EnsureSsoAuthenticated`；API Key 不适用；未登录 401 JSON）。
- Path 参数：`id`（string，必填，无校验）；`intval` 后：`>0` 收藏夹、`<0` 订阅（取 `abs`）、`0` 直接返回 `[]`。
- Query/Body：无。
- 无 `setting_read_only` 检查；无分页；无 CSRF。

#### 3) 响应 JSON 精确结构与真实示例
返回 **JSON 数组**（轻量 SQL 结果，非 Eloquent 模型；无 `cover_info`/`cover_image`/`pivot`/`upper` 对象）。HTTP 实测（`GET /api/fav/1/videos`）：

```json
[
  {
    "id": 2,
    "title": "Video2",
    "bvid": "BV2",
    "pubtime": 1735747200,
    "fav_time": null,
    "page": 1,
    "video_downloaded_num": 0,
    "audio_downloaded_num": 0,
    "frozen": 0,
    "invalid": 1,
    "cover": "https://remote/v2.jpg",
    "created_at": "2025-01-02 00:00:00",
    "duration": 200,
    "view": 10,
    "upper_id": 999,
    "upper_name": null,
    "danmaku_count": 0,
    "cover_image_url": null
  },
  {
    "id": 1,
    "title": "Video1",
    "bvid": "BV1",
    "pubtime": 1735660800,
    "fav_time": 1735747200,
    "page": 1,
    "video_downloaded_num": 1,
    "audio_downloaded_num": 0,
    "frozen": 0,
    "invalid": 0,
    "cover": "https://remote/v.jpg",
    "created_at": "2025-01-01 00:00:00",
    "duration": 100,
    "view": 50,
    "upper_id": 123,
    "upper_name": "UP",
    "danmaku_count": 0,
    "cover_image_url": "/storage/images/v.webp"
  }
]
```

逐字段（`VideoService::queryFavVideosLightweight`/`querySubVideosLightweight` + `transformLightweightVideo`，`app/Services/VideoManager/VideoService.php:401-474`）：
- `id` int；`title` string；`bvid` string；`pubtime` int Unix 秒（`strtotime`）；`fav_time` int Unix 秒或 `null`（`strtotime`）；`page` int；`video_downloaded_num` int；`audio_downloaded_num` int；`frozen` int `0/1`；`invalid` int `0/1`；`cover` string（DB 原始远程 URL，**不替换为本地 URL**）；`created_at` string（原始 DB 字符串 `"YYYY-MM-DD HH:MM:SS"`，未转 ISO/Unix）；`duration` int；`view` int；`upper_id` int|null；`upper_name` string|null（`upper.name`，无匹配 UP 主为 `null`）；`danmaku_count` int（`danmaku_files` 按 `video_id` 的 `SUM(count)`，无记录为 `0`）；`cover_image_url` string|null（`covers.path` 经 `Storage::url()`，无本地封面为 `null`）。
- 无 `cover_info`、`cover_image`、`pivot`、`upper`、`tags`、`link`、`intro`、`type`、`deleted_at` 等字段。

#### 4) 数据库与文件读取逻辑
- 数据库：主库 `database.sqlite`；`videos` JOIN `favorite_list_videos`（正 ID）或 `subscription_videos`（负 ID）；`LEFT JOIN coverables ON coverables.coverable_id=videos.id AND coverables.coverable_type='App\\Models\\Video'`；`LEFT JOIN covers ON covers.id=coverables.cover_id`；`LEFT JOIN upper ON upper.mid=videos.upper_id`；子查询 `(SELECT COALESCE(SUM(df.count),0) FROM danmaku_files df WHERE df.video_id=videos.id) AS danmaku_count`（`VideoService.php:401-458`）。
- 过滤：`whereNull('videos.deleted_at')`（排除软删除视频）；无 `invalid` 过滤（失效视频也返回，前端自行过滤）。
- 排序：收藏夹 `ORDER BY COALESCE(strftime('%s', videos.fav_time), CAST(videos.fav_time AS INTEGER), strftime('%s', videos.created_at)) DESC, videos.created_at DESC`；订阅 `ORDER BY videos.pubtime DESC, videos.created_at DESC`（`VideoService.php:426-427,456-457`）。
- 文件/路径：`cover_image_url = cover_path ? Storage::url(cover_path) : null`，`cover_path` 为 `covers.path`（相对 `storage/app/public`，如 `images/v.webp`）；根部署 `/storage/images/v.webp`，子路径部署 `{base}/storage/images/v.webp`；不检查文件是否存在。`danmaku_count` 仅读 `danmaku_files.count`，不读取 `danmaku` 遗留行、不读取弹幕文件、无 Content-Type/Range 响应头（JSON 接口）。
- 缓存：Redis 键 `fav_videos:v2:{favId}`（收藏夹）/`sub_videos:{subId}`（订阅），TTL 600 秒；命中返回 `json_decode($cached,true)`，未命中查询后 `json_encode` 写入（`VideoService.php:369-399`）。`RebuildVideosCacheJob` 会删除 `fav_videos:*`/`sub_videos:*`；`UpdateVideosCache` 监听器不清理这两个键（见 §1.4）。
- 无 `comments.sqlite` / `comments-db-split.json` 访问；无异步动作。

#### 5) 边界与异常行为
- `id=0` 或非数字：`intval` 为 0，直接 HTTP 200 `[]`（`FavController.php:102-108`）。
- 收藏夹/订阅不存在或无视频：查询无行，HTTP 200 `[]`（不报 404）。
- Redis 不可用/异常：`redis()` 调用抛异常未捕获，Laravel 默认 500；无 DB 回退。
- 缓存陈旧：删除/更新视频后若未触发 `RebuildVideosCacheJob`，最多 600 秒内可能返回旧列表；`GET /api/fav/{id}/videos` 不主动失效缓存。
- 鉴权失败：HTTP 401 JSON；`setting_read_only` 不影响本接口。


### 3.5 `GET /api/subscription`

#### 1) Method 与完整路径
`GET /api/subscription`（`routes/api.php:39`，`Route::apiResource('/subscription', SubscriptionController::class)->only(['index','store','update','destroy','show'])` 的 index；无路由参数）。

#### 2) 鉴权要求与 Query/Body 参数
- 鉴权同 §3.1（`api` 组 + `EnsureSsoAuthenticated`；API Key 不适用；未登录 401 JSON）。
- Query/Body：无（控制器 `index()` 不读取参数）。
- 无 `setting_read_only` 检查；无分页；无 CSRF。

#### 3) 响应 JSON 精确结构与真实示例
返回 **JSON 数组**（Subscription 模型 `toArray()` + 追加 `dominant_color`；无分页包装、无 `code`/`data` 包装）。HTTP 实测示例（含 UP 主订阅与收藏夹类型订阅）：

```json
[
  {
    "id": 1,
    "type": "up",
    "mid": "123",
    "list_id": null,
    "name": "UP",
    "url": "https://space.bilibili.com/123",
    "cover": "/storage/images/u.webp",
    "description": "desc",
    "total": "2",
    "status": 1,
    "last_check_at": "2025-01-03 12:34",
    "created_at": "2024-12-31T16:00:00.000000Z",
    "updated_at": "2025-01-01T16:00:00.000000Z",
    "cache_image": "",
    "media_id": null,
    "sort_order": 0,
    "cover_info": {
      "id": 2,
      "type": "subscription",
      "url": "https://remote/u.jpg",
      "filename": "u.webp",
      "path": "images/u.webp",
      "mime_type": "image/webp",
      "size": 10,
      "width": 1,
      "height": 1,
      "created_at": "2024-12-31T16:00:00.000000Z",
      "image_url": "/storage/images/u.webp",
      "pivot": {
        "coverable_type": "App\\Models\\Subscription",
        "coverable_id": 1,
        "cover_id": 2,
        "created_at": "2024-12-31T16:00:00.000000Z",
        "updated_at": "2024-12-31T16:00:00.000000Z"
      }
    },
    "cover_image": [ /* 同 cover_info 的 Cover 对象数组 */ ],
    "dominant_color": null
  },
  {
    "id": 2,
    "type": "favorite",
    "mid": "456",
    "list_id": null,
    "name": "FavSub",
    "url": "https://x",
    "cover": "https://remote/fs.jpg",
    "description": "d2",
    "total": "3",
    "status": 0,
    "last_check_at": null,
    "created_at": "2025-01-03T16:00:00.000000Z",
    "updated_at": "2025-01-04T16:00:00.000000Z",
    "cache_image": "",
    "media_id": "999",
    "sort_order": 2,
    "cover_info": null,
    "cover_image": [],
    "dominant_color": null
  }
]
```

逐字段：
- `id` int；`type` string（`up`/`seasons`/`series`/`favorite`）；`mid` string；`list_id` string|null；`name` string；`url` string；`cover` string（有本地封面时 `LocalImagePrioritizerTrait` 替换为本地 URL，否则原始远程 URL）；`description` string；`total` **string**（schema varchar，无 cast）；`status` int `0/1`；`last_check_at` string `"YYYY-MM-DD HH:MM"` 或 `null`（`datetime:Y-m-d H:i` cast）；`created_at`/`updated_at` ISO-8601 UTC 字符串或 `null`；`cache_image` string；`media_id` string|null；`sort_order` int；`cover_info` Cover 对象（含 `pivot`）或 `null`；`cover_image` Cover 对象数组或 `[]`（HTTP）；`dominant_color` string（`#RRGGBB`）或 `null`。
- **不包含 `videos` 键**（`getSubscriptions()` 未加载 `videos` 关系，`SubscriptionController.php:19-43`）。
- `dominant_color` 规则：仅当 `type === 'up'` 且 `cover_info.path` 存在时，取 `Storage::disk('public')->path(cover_info.path)` 调 `ColorExtractionService::extractDominantColor()`；成功返回 `color['hex']`（如 `"#aabbcc"`），文件不存在/提取失败/非 up 类型均为 `null`（`SubscriptionController.php:23-40`、`ColorExtractionService.php:39-66`）。前端 `Subscription.vue:291-315` 对 `dominant_color` 做提亮处理，无值回退 `#f3f4f6`。

#### 4) 数据库与文件读取逻辑
- 数据库：主库 `database.sqlite`；`subscriptions` 表 + `covers`/`coverables`（HTTP 全局 scope 预加载 `coverImage`）；不涉及 `comments.sqlite` / `comments-db-split.json`。
- 查询：`SubscriptionService::getSubscriptions()` = `Subscription::query()->get()`（`app/Services/SubscriptionService.php:173-176`）；**无显式 ORDER BY**（SQLite 自然顺序，通常 id 升序，但 SQL 不保证）；无软删除过滤（表无 `deleted_at`）。
- 文件读取：`dominant_color` 读取 `storage/app/public/{cover_info.path}`（`Storage::disk('public')->path`）；文件不存在时 `extractDominantColor` 记 warning 并返回 `null`（`ColorExtractionService.php:41-44`）；不读取 `danmaku_files`、不涉及 `mobile_download_path`、无 Content-Type/Range 响应头（JSON 接口）。
- 无 Redis 缓存；无异步动作。

#### 5) 边界与异常行为
- 无订阅：HTTP 200 `[]`。
- 无封面：`cover_info: null`、`cover_image: []`、`cover` 保持原始远程 URL；`dominant_color: null`。
- 封面文件缺失：`dominant_color: null`（不报错）；若 GD 扩展缺失导致 `ColorExtractionService` 内部 `Error`（非 `Exception`）未被捕获，可能 500（生产镜像通常带 GD，代码只 catch `Exception`，`ColorExtractionService.php:54-63`）。
- 鉴权失败：HTTP 401 JSON；`setting_read_only` 不影响本接口。


### 3.6 `POST /api/subscription`

#### 1) Method 与完整路径
`POST /api/subscription`（`routes/api.php:39` 的 `store`；无路由参数；`SubscriptionController@store`，`app/Http/Controllers/SubscriptionController.php:45-52`）。

#### 2) 鉴权要求与 Query/Body 参数
- 鉴权同 §3.1（`api` 组 + `EnsureSsoAuthenticated`；API Key 不适用；未登录 401 JSON）。
- **只读开关**：`config('services.bilibili.setting_read_only')` 为真时 `abort(403)`（`SubscriptionController.php:47-49`）。
- Body（无 FormRequest/validate，控制器直接 `$request->type`、`$request->url`）：
  - `type`：string，**无校验/非必填**；期望值 `up`、`seasons`、`series`、`favorite`；其他任意值（含缺失/null）进入 `else` 的 UP 主分支（`SubscriptionService.php:157-170`）。
  - `url`：string，**无校验/非必填**；期望 B 站 URL 或纯数字（`favorite` 类型支持纯数字 media_id）；`https://b23.tv` 短链会先 `Http::get($url)` 取 `effectiveUri` 重定向（`SubscriptionService.php:73-83`）；缺失/null 时 `preg_match` 可能报错/抛异常。
  - 前端实际发送：`resources/js/api/subscription.ts:37-53` `fetch('/api/subscription',{method:'POST',body:JSON.stringify(data)})`，**未设置 `Content-Type`**（浏览器默认 `text/plain;charset=UTF-8`）；`Subscription.vue:230-235` 发送 `{type,url}`，`type` 选项为 `up/series/seasons/favorite`。
- 无 Query 参数；无 CSRF；无分页。

#### 3) 响应 JSON 精确结构与真实示例
成功固定返回（HTTP 200）：

```json
{ "message": "Subscription added successfully" }
```

- 仅 `message` string；**不返回新订阅 `id`、不返回订阅对象、不返回 `code`/`data`**（`SubscriptionController.php:50-51`）。前端 `createNewSubscription` 虽声明 `Promise<Subscription>`，实际忽略返回值并调用 `refreshSubscriptionList()` 重新拉列表（`Subscription.vue:236-250`）。
- 失败：
  - `setting_read_only=true`：HTTP 403（Laravel `abort(403)`，JSON 错误体由框架生成，通常 `{message:"Forbidden"}` 或调试堆栈）。
  - 非法 URL/无法获取收藏夹信息等：`SubscriptionService` 抛 `\Exception`，控制器未捕获 → Laravel 默认 HTTP 500 JSON（`APP_DEBUG` 决定是否含堆栈/消息）；`createNewSubscription` 检查 `!response.ok` 后读取 `error.message` 抛错，`Subscription.vue` catch 后 `alert(createSubscriptionFailed)`，但随后仍会刷新列表并关闭弹窗（`:236-250`）。

#### 4) 数据库与文件读取逻辑
- 数据库：主库 `database.sqlite`；`subscriptions` 表；不涉及 `comments.sqlite` / `comments-db-split.json`。
- 分支逻辑（`SubscriptionService::addSubscription`，`app/Services/SubscriptionService.php:79-171`）：
  - `type === 'favorite'`：从 URL 提取 `fid=(\d+)`、`/ml(\d+)` 或纯数字 `media_id`；无则抛 `\Exception('invalid favorite url or id')`；调用 `BilibiliService::getFavoriteFolderInfo($mediaId)`，空则抛 `\Exception('无法获取收藏夹信息，请确认ID正确且公开')`；`Subscription::where('media_id',$mediaId)->firstOrNew()`；写入 `type='favorite'`、`media_id`、`mid=$info['mid']`、`name=$info['title']`、`cover=$info['cover'] ?? ''`、`url=$url`；`isset($subscription->upper_id)` 因 schema 无 `upper_id` 恒 false；`save()`；派发 `UpdateSubscriptionJob($subscription,true)`。
  - `type === 'seasons'`：URL 必须匹配 `#/(\d+)/lists/(\d+)#`，否则抛 `\Exception('invalid seasons url')`；`Subscription::where('mid',$mid)->where('list_id',$seasonId)->firstOrNew()`；写 `type='seasons'`、`mid`、`list_id`、`url`；`save()`；派发 `UpdateSubscriptionJob($subscription,true)`。
  - `type === 'series'`：同 seasons，正则失败抛 `\Exception('invalid series url')`；写 `type='series'`、`mid`、`list_id`、`url`；派发 `UpdateSubscriptionJob($subscription,true)`。
  - 其他（含 `up`）：URL 必须匹配 `#/(\d+)/upload#` 或 `#https://space.bilibili.com/(\d+)#`，否则抛 `\Exception('invalid up url')`；`Subscription::where('mid',$mid)->where('type','up')->firstOrNew()`；写 `type='up'`、`mid`、`url`；`save()`；派发 `UpdateSubscriptionJob($subscription,true)`。
- 异步任务：`UpdateSubscriptionJob`（`app/Jobs/UpdateSubscriptionJob.php:12-40`）队列 `default`、`tries=3`、`timeout=600`、`backoff=[60,120]`；job 调 `SubscriptionService::updateSubscription($subscription,true)` 拉取远端数据、写 `subscription_videos`/`videos`、更新 `name/cover/description/total/last_check_at`，触发 `SubscriptionUpdated`；`SubscriptionImageDownload` 监听器在封面变化时派发 `DownloadCoverImageJob`（type=`subscription`，队列 `default`，`tries=3`，`backoff=[60,300,600]`），下载成功后写 `covers`/`coverables` 并触发 `RebuildVideosCacheJob`（延迟 2s、`fast` 队列、清 `fav_videos:*`/`sub_videos:*`）。
- 文件读取：本接口本身不读文件；异步 job 会访问 B 站 API 与 `storage/app/public/images` 下载封面；不涉及 `danmaku_files`/`mobile_download_path`；响应为 JSON，无 Content-Type/Range 特殊头。

#### 5) 边界与异常行为
- 成功响应不包含新订阅 ID，调用方需重新 `GET /api/subscription` 获取；新订阅在 job 完成前 `name/cover/description/total` 可能为空/默认值（`subscriptions` 表默认 `name=''`、`cover=''`、`description=''`、`total='0'`、`status=1`）。
- `type` 缺失/未知：进入 UP 分支，若 `url` 不匹配 UP 正则则抛 `invalid up url`（500）；`url` 缺失/null 可能触发 PHP 类型错误/异常（500）。
- 重复订阅：`favorite` 按 `media_id` 复用；`seasons`/`series` 按 `(mid,list_id)` 复用；`up` 按 `(mid,type='up')` 复用；重复调用会更新已有记录并再次派发 job。
- 只读开关：HTTP 403；鉴权失败：HTTP 401 JSON；无 422 校验错误（没有 validate）。


### 3.7 `GET /api/subscription/{subscription}`

#### 1) Method 与完整路径
`GET /api/subscription/{subscription}`（`routes/api.php:39` 的 `show`；路由参数 `{subscription}` 为订阅 ID；控制器 `show(int $id)`，`SubscriptionController.php:80-99`）。

#### 2) 鉴权要求与 Query/Body 参数
- 鉴权同 §3.1（`api` 组 + `EnsureSsoAuthenticated`；API Key 不适用；未登录 401 JSON）。
- Path 参数：`subscription`（int，必填，无校验；非数字/不存在→404）。
- Query/Body：无。
- 无 `setting_read_only` 检查；无分页；无 CSRF。

#### 3) 响应 JSON 精确结构与真实示例
返回 **Subscription 模型对象**（`Subscription::find($id)` + `load(['videos'=>...])`，`SubscriptionController.php:82-98`）；HTTP 实测示例：

```json
{
  "id": 1,
  "type": "up",
  "mid": "123",
  "list_id": null,
  "name": "UP",
  "url": "https://space.bilibili.com/123",
  "cover": "/storage/images/u.webp",
  "description": "desc",
  "total": "2",
  "status": 1,
  "last_check_at": "2025-01-03 12:34",
  "created_at": "2024-12-31T16:00:00.000000Z",
  "updated_at": "2025-01-01T16:00:00.000000Z",
  "cache_image": "",
  "media_id": null,
  "sort_order": 0,
  "cover_info": {
    "id": 2,
    "type": "subscription",
    "url": "https://remote/u.jpg",
    "filename": "u.webp",
    "path": "images/u.webp",
    "mime_type": "image/webp",
    "size": 10,
    "width": 1,
    "height": 1,
    "created_at": "2024-12-31T16:00:00.000000Z",
    "image_url": "/storage/images/u.webp",
    "pivot": {
      "coverable_type": "App\\Models\\Subscription",
      "coverable_id": 1,
      "cover_id": 2,
      "created_at": "2024-12-31T16:00:00.000000Z",
      "updated_at": "2024-12-31T16:00:00.000000Z"
    }
  },
  "cover_image": [ /* 同 cover_info 的 Cover 对象数组，无封面时为 [] */ ],
  "videos": [
    {
      "id": 2,
      "title": "Video2",
      "cover": "https://remote/v2.jpg",
      "pubtime": 1735747200,
      "frozen": 0,
      "page": 1,
      "video_downloaded_num": 0,
      "audio_downloaded_num": 0,
      "bvid": "BV2",
      "duration": 200,
      "invalid": 1,
      "view": 10,
      "cover_info": null,
      "pivot": { "subscription_id": 1, "video_id": 2 },
      "cover_image": []
    },
    {
      "id": 1,
      "title": "Video1",
      "cover": "/storage/images/v.webp",
      "pubtime": 1735660800,
      "frozen": 0,
      "page": 1,
      "video_downloaded_num": 1,
      "audio_downloaded_num": 0,
      "bvid": "BV1",
      "duration": 100,
      "invalid": 0,
      "view": 50,
      "cover_info": { /* Cover 对象含 pivot */ },
      "pivot": { "subscription_id": 1, "video_id": 1 },
      "cover_image": [ /* Cover 对象数组 */ ]
    }
  ]
}
```

逐字段：
- 顶层字段与 §3.5 的 Subscription 字段完全一致（`id,type,mid,list_id,name,url,cover,description,total,status,last_check_at,created_at,updated_at,cache_image,media_id,sort_order,cover_info,cover_image`），但**没有 `dominant_color`**，额外有 `videos` 数组。
- `cover`：有本地封面时为本地 URL（`/storage/...` 或 `{base}/storage/...`），无封面时为原始远程 URL；`cover_info` Cover 对象（含 `pivot`）或 `null`；`cover_image` Cover 对象数组或 `[]`（HTTP）。
- `videos[]` 字段：`id,title,cover,pubtime,frozen,page,video_downloaded_num,audio_downloaded_num,bvid,duration,invalid,view,cover_info,pivot,cover_image`（无 `fav_time`、无 `created_at`/`updated_at`/`tags`/`upper_id` 等）；`pivot` 为 `{subscription_id,video_id}`；`cover_info`/`cover_image` 同 §2.3；`pubtime` int Unix 秒；`frozen`/`invalid` 为 `0/1` 数值；`cover` 有本地封面时为本地 URL。
- `videos` 按 `videos.pubtime DESC` 排序（`SubscriptionController.php:88-96`）；`Video` 的 `SoftDeletes` 全局 scope 自动排除软删除视频。

#### 4) 数据库与文件读取逻辑
- 数据库：主库 `database.sqlite`；`subscriptions` 主表 + `subscription_videos` pivot + `videos` + `covers`/`coverables`（HTTP 全局 scope 预加载 `coverImage`）；不涉及 `comments.sqlite` / `comments-db-split.json`。
- 查询：`Subscription::find($id)`；`load(['videos' => fn($q) => $q->select(['videos.id','videos.title','videos.cover','videos.pubtime','videos.frozen','videos.page','videos.video_downloaded_num','videos.audio_downloaded_num','videos.bvid','videos.duration','videos.invalid','videos.view'])->orderBy('videos.pubtime','desc')])`（`SubscriptionController.php:88-96`）。
- 无软删除过滤（subscriptions 无 `deleted_at`）；内嵌 `videos` 由 `Video` SoftDeletes 排除软删除；无聚合统计；无 Redis 缓存；无文件读取（封面 URL 仅字符串）；无异步动作。

#### 5) 边界与异常行为
- 订阅不存在：HTTP **404** JSON `{ "message": "Subscription not found" }`（`SubscriptionController.php:83-85`）。
- 订阅存在但无视频：`videos: []`。
- 鉴权失败：HTTP 401 JSON；`setting_read_only` 不影响本接口；无 422 校验。


### 3.8 `PUT|PATCH /api/subscription/{subscription}`

#### 1) Method 与完整路径
`PUT /api/subscription/{subscription}` 与 `PATCH /api/subscription/{subscription}`（`routes/api.php:39` 的 `update`；路由参数 `{subscription}` 为订阅 ID；`SubscriptionController@update`，`SubscriptionController.php:54-65`）。

#### 2) 鉴权要求与 Query/Body 参数
- 鉴权同 §3.1（`api` 组 + `EnsureSsoAuthenticated`；API Key 不适用；未登录 401 JSON）。
- **只读开关**：`setting_read_only` 为真时 `abort(403)`（`SubscriptionController.php:56-58`）。
- Path 参数：`subscription`（int，必填，无校验；不存在→404）。
- Body：`$request->all()` 直接传入 `SubscriptionService::changeSubscription`（`fill($data); save();`，`SubscriptionService.php:190-195`）；**无 validate、无必填/类型/枚举校验**。可被 `fill` 接受的字段（`Subscription::$fillable`，`app/Models/Subscription.php:15`）：
  - `type`（string）、`mid`（string）、`season_id`（**schema 无此列，传入会尝试写库导致 SQL 错误**）、`media_id`（string|null）、`name`（string）、`description`（string）、`cover`（string）、`url`（string）、`total`（string）、`status`（int 0/1）、`last_check_at`（datetime 字符串/可解析日期）。
  - **不可被 fill 的字段（静默忽略）**：`id`、`list_id`、`sort_order`、`cache_image`、`created_at`、`updated_at`（不在 `$fillable`）。
- 前端实际调用：`resources/js/api/subscription.ts:23-29` `fetch('/api/subscription/{id}',{method:'PUT',body:JSON.stringify(data)})`，**未设置 `Content-Type`**；`Subscription.vue:276-290` 仅发送 `{status: newStatus}`（0/1）切换启用/禁用。前端不检查 `res.ok`，`fetch` 对 404/403 仍 resolve，`.json()` 返回错误体后 `toggleStatus` 仍会更新本地状态（仅网络异常进入 catch）。

#### 3) 响应 JSON 精确结构与真实示例
成功返回更新后的 **Subscription 模型对象**（`response()->json($subscription)`，`SubscriptionController.php:64`）；无 `videos` 关系（未加载），无 `dominant_color`。HTTP 实测形态：

```json
{
  "id": 1,
  "type": "up",
  "mid": "123",
  "list_id": null,
  "name": "UP",
  "url": "https://space.bilibili.com/123",
  "cover": "/storage/images/u.webp",
  "description": "desc",
  "total": "2",
  "status": 0,
  "last_check_at": "2025-01-03 12:34",
  "created_at": "2024-12-31T16:00:00.000000Z",
  "updated_at": "2025-01-01T16:00:00.000000Z",
  "cache_image": "",
  "media_id": null,
  "sort_order": 0,
  "cover_info": {
    "id": 2,
    "type": "subscription",
    "url": "https://remote/u.jpg",
    "filename": "u.webp",
    "path": "images/u.webp",
    "mime_type": "image/webp",
    "size": 10,
    "width": 1,
    "height": 1,
    "created_at": "2024-12-31T16:00:00.000000Z",
    "image_url": "/storage/images/u.webp",
    "pivot": {
      "coverable_type": "App\\Models\\Subscription",
      "coverable_id": 1,
      "cover_id": 2,
      "created_at": "2024-12-31T16:00:00.000000Z",
      "updated_at": "2024-12-31T16:00:00.000000Z"
    }
  },
  "cover_image": [ /* 同 cover_info 的 Cover 对象数组，无封面时为 [] */ ]
}
```

- 字段与 §3.5 的 Subscription 字段完全一致（无 `dominant_color`、无 `videos`）；`status` 为 int `0/1`；`total` 为 string；`last_check_at` 为 `"YYYY-MM-DD HH:MM"` 或 `null`；`cover` 有本地封面时为本地 URL，否则原始远程 URL；`cover_info`/`cover_image` 同 §2.1。
- 失败：
  - 不存在：HTTP **404** `{ "message": "Subscription not found" }`（`SubscriptionController.php:59-62`）。
  - `setting_read_only=true`：HTTP 403（`abort(403)`）。
  - 传入 `season_id` 等 schema 不存在字段：`save()` 生成 SQL 含 `season_id` 列，SQLite 报 `no such column: season_id` → 未捕获 500（`Subscription.php:15`、`schema_database.sql`）。
  - 传入非法 `last_check_at` 等类型：Eloquent cast 可能抛异常 → 500；无 422 校验错误。

#### 4) 数据库与文件读取逻辑
- 数据库：主库 `database.sqlite`；`subscriptions` 表 + `covers`/`coverables`（HTTP 全局 scope 预加载 `coverImage`）；不涉及 `comments.sqlite` / `comments-db-split.json`。
- 逻辑：`Subscription::find($id)` → `fill($request->all())`（仅 `$fillable` 生效）→ `save()`；`updated_at` 由 Eloquent 自动更新；`cover` 字段若被更新为新的远程 URL，本接口**不会**派发封面下载任务（`changeSubscription` 不触发 `SubscriptionUpdated`，`SubscriptionService.php:190-195`）；`status` 切换仅写库，不触发订阅更新 job。
- 无软删除过滤；无 Redis 缓存清理（`sub_videos:{id}` 缓存可能继续返回旧视频列表直到 600s TTL）；无文件读取；无异步动作。

#### 5) 边界与异常行为
- 空 body/`{}`：`fill([])` 无变化，`save()` 仍可能更新 `updated_at`（若模型 dirty 为空则 Eloquent 可能不执行 UPDATE；响应返回当前模型）。
- 传入 `list_id`/`sort_order`/`cache_image`：被 `$fillable` 忽略，响应中保持原值。
- 传入 `type` 等任意字符串：无枚举校验，直接写库；可能导致后续 `SubscriptionService` 分支行为异常。
- 鉴权失败：HTTP 401 JSON；`setting_read_only` 403；不存在 404；无 422。


### 3.9 `DELETE /api/subscription/{subscription}`

#### 1) Method 与完整路径
`DELETE /api/subscription/{subscription}`（`routes/api.php:39` 的 `destroy`；路由参数 `{subscription}` 为订阅 ID；`SubscriptionController@destroy`，`SubscriptionController.php:67-78`）。

#### 2) 鉴权要求与 Query/Body 参数
- 鉴权同 §3.1（`api` 组 + `EnsureSsoAuthenticated`；API Key 不适用；未登录 401 JSON）。
- **只读开关**：`setting_read_only` 为真时 `abort(403)`（`SubscriptionController.php:69-71`）。
- Path 参数：`subscription`（int，必填，无校验；不存在→404）。
- Query/Body：无（前端 `removeSubscription` 仅 `fetch('/api/subscription/{id}',{method:'DELETE'})`，`resources/js/api/subscription.ts:31-35`）。
- 无 CSRF；无分页。

#### 3) 响应 JSON 精确结构与真实示例
成功固定返回（HTTP 200）：

```json
{ "message": "Subscription deleted successfully" }
```

- 仅 `message` string；无 `code`/`data`/`deleted_ids`。
- 失败：
  - 不存在：HTTP **404** `{ "message": "Subscription not found" }`（`SubscriptionController.php:72-75`）。
  - `setting_read_only=true`：HTTP 403（`abort(403)`）。
  - 删除过程中异常（如文件/DB 错误）：未捕获，Laravel 默认 500 JSON。
- 前端 `removeSubscription` 不检查 `res.ok`，`Subscription.vue:253-273` 在 `await` 后直接从本地列表移除该项；即使后端返回 404/403（fetch 仍 resolve）也会移除本地项；仅网络异常进入 catch 并 alert。

#### 4) 数据库与文件读取逻辑
- 数据库：主库 `database.sqlite`；涉及 `subscriptions`、`subscription_videos`、`videos`、`favorite_list_videos`、`video_parts`、`audio_parts`、`danmaku`、`danmaku_files`、`comments`（主库旧表或评论库？`VideoService::purgeVideoData` 使用 `Comment` 模型，若 `comments-db-split.json` 存在则 `Comment` 通过 `UsesCommentsDatabase` 路由到 `comments.sqlite`；本模块删除订阅时可能间接清理评论库中对应视频评论）、`coverables`、`covers`（不删除 Cover 本体）；不直接读取 `comments-db-split.json`，但 `Comment` 模型连接受其影响（`app/Traits/UsesCommentsDatabase.php`、`app/Services/VideoManager/VideoService.php:318-351`）。
- 删除逻辑（`SubscriptionService::deleteSubscription`，`app/Services/SubscriptionService.php:22-67`）：
  1. `$subscription->load(['videos.favorite','videos.subscriptions'])`；
  2. 遍历订阅下视频：若 `favorite->count() > 0` 跳过；若 `subscriptions->count() > 1` 跳过；否则加入 `$removeIds`；
  3. `$removeIds` 非空时调用 `VideoService::deleteVideos($removeIds)`（默认 `permanent=true`、`requeue=false`）：对每个视频 `removeVideoFilesAndResetState`（删除视频/音频文件并清空 `video_download_path`/`audio_download_path` 等）、`purgeVideoData`（删除 `danmaku` 行、`danmaku_files` 行及弹幕文件、`Comment` 行、`video_parts`、`audio_parts`、`favorite_list_videos`、`subscription_videos`、`coverables` 中 `coverable_type=App\Models\Video` 的关联；不删除 `covers` 本体）、`forceDelete()` 视频并触发 `VideoUpdated` 事件（`VideoService.php:241-351`）；
  4. `SubscriptionVideo::where('subscription_id',$subscription->id)->delete()`；
  5. `$subscription->coverImage()->detach()`（删除该订阅在 `coverables` 的绑定，不删除 `covers` 行/文件）；
  6. `$subscription->delete()`。
- 异步/事件：`deleteVideos` 触发 `VideoUpdated` → `UpdateVideosCache` 监听器（队列 `fast`，20 秒锁）重建 `video_list:v2`；`SendVideoFreezeMessage` 等监听器也可能响应 `VideoUpdated`；本删除流程**不派发** `RebuildVideosCacheJob`，因此 `fav_videos:*`/`sub_videos:*` Redis 缓存可能保留旧数据直到 600 秒 TTL（`app/Listeners/UpdateVideosCache.php`、`app/Jobs/RebuildVideosCacheJob.php`）。
- 文件：`removeVideoFilesAndResetState` 删除 `storage/app/public/videos` 下对应视频/音频文件（`DownloadVideoService::deleteVideoPartFile`、`Storage::disk('public')->delete`）；`purgeVideoData` 调 `DanmakuFileStore::deleteMany($cids)` 删除 `storage/app/public/danmaku/{cid}.json.gz` 及 `danmaku_files` 行；不涉及 `mobile_download_path` 单独字段（随 `VideoPart` 删除/文件删除逻辑处理）；响应为 JSON，无 Content-Type/Range 特殊头。

#### 5) 边界与异常行为
- 订阅不存在：HTTP 404 `{message:"Subscription not found"}`。
- 订阅存在但无视频：仅删除 `subscription_videos`、`coverables` 绑定和 `subscriptions` 行，返回成功。
- 视频被收藏夹或其他订阅引用：保留视频本体与文件，仅删除当前订阅的 `subscription_videos` 行；若视频无任何引用则永久删除（含评论/弹幕/分P/文件）。
- 只读开关：HTTP 403；鉴权失败：HTTP 401 JSON；无 422 校验。
- 缓存：删除后 `GET /api/fav/{negative}/videos` 可能因 `sub_videos:{id}` 缓存未清而在 600 秒内仍返回旧列表；`GET /api/fav` 无缓存立即反映删除。


---

## 4. 前端调用与字段读取核对（`resources/js/`）

### 4.1 API 封装文件

| 文件/函数 | 请求 | 请求头/参数 | 返回值/错误处理 |
| --- | --- | --- | --- |
| `resources/js/api/fav.ts:70-73` `getFavList()` | `fetch('/api/fav')` | 无 headers；同源 Cookie 自动携带 | `response.json()`，不检查 `res.ok`；返回 `Favorite[]`（TS 类型） |
| `resources/js/api/fav.ts:75-78` `getFavDetail(id)` | `fetch('/api/fav/{id}')` | 无 headers | `response.json()`，不检查 `res.ok`；返回 `Favorite` |
| `resources/js/api/fav.ts:81-83` `reorderFavs(ids)` | `axios.post('/api/fav/reorder',{ids})` | axios 自动 `Content-Type: application/json`；body `{ids:number[]}` | 返回 axios Promise；调用方 `Home.vue:108-113` `await` 并 catch console；不检查 `code` |
| `resources/js/api/fav.ts:108-111` `getFavVideos(id)` | `fetch('/api/fav/{id}/videos')` | 无 headers | `response.json()`，不检查 `res.ok`；返回 `FavVideo[]` |
| `resources/js/api/subscription.ts:18-21` `getSubscriptionList()` | `fetch('/api/subscription')` | 无 headers | `response.json()`，不检查 `res.ok`；返回 `Subscription[]` |
| `resources/js/api/subscription.ts:23-29` `updateSubscription(id,data)` | `fetch('/api/subscription/{id}',{method:'PUT',body:JSON.stringify(data)})` | **未设置 Content-Type**；body 为 JSON 字符串；无 headers | `response.json()`，不检查 `res.ok`；返回 `Subscription`（实际可能为错误体） |
| `resources/js/api/subscription.ts:31-35` `removeSubscription(id)` | `fetch('/api/subscription/{id}',{method:'DELETE'})` | 无 body/headers | 不读取响应、不检查 `res.ok`；返回 `void` |
| `resources/js/api/subscription.ts:37-53` `createNewSubscription(data)` | `fetch('/api/subscription',{method:'POST',body:JSON.stringify(data)})` | **未设置 Content-Type**；body JSON 字符串 | 检查 `!response.ok` → `await response.json()` → `throw new Error(error.message)`；成功 `response.json()`；外层 catch 再 throw |
| `resources/js/api/subscription.ts:55-58` `getSubscriptionDetail(id)` | `fetch('/api/subscription/{id}')` | 无 headers | `response.json()`，不检查 `res.ok`；返回 `Subscription` |
| `resources/js/api/upper.ts:1-8` | 仅 TS 类型 `Upper {mid,name,face,cover_info}` | 无请求 | 无 |
| `resources/js/api/cover.ts:1-6` | 仅 TS 类型 `Cover {url,width,height,image_url}` | 无请求 | 无 |

> TS 类型与实际响应差异（前端实际读取以模板/脚本为准）：
> - `Favorite` 类型声明 `image,url` 字段，但 `GET /api/fav` 实际不返回这两个键（`resources/js/api/fav.ts:6-18` vs `FavoriteService.php:32-45`）；`Favorite.cover_info` 类型为 `Cover|null`，统一列表实际恒 `null`。
> - `FavVideo` 类型声明 `cover_info?: Cover|null`，但 `GET /api/fav/{id}/videos` 实际不返回 `cover_info`（只返回 `cover_image_url`）；`FavVideo` 未声明 `upper_id`/`upper_name`/`danmaku_count`，但页面实际读取（`FavlistView.vue`/`VideoView.vue`）。
> - `Subscription` 类型声明 `last_check_at: number`、`total: number`，实际 `last_check_at` 为 `"YYYY-MM-DD HH:MM"` 字符串或 `null`、`total` 为 string；`Subscription` 未声明 `cover_image`/`dominant_color`/`list_id`/`media_id`/`sort_order`/`cache_image`，但实际响应包含。
> - `Cover` 类型仅声明 `url,width,height,image_url`，实际 Cover 对象还包含 `id,type,filename,path,mime_type,size,created_at,pivot`。
> - `Upper` 类型仅声明 `mid,name,face,cover_info`，实际还包含 `id,created_at,updated_at,cover_image`。


### 4.2 页面实际读取字段与行为

| 页面/组件 | 调用 | 实际读取字段/行为（源） |
| --- | --- | --- |
| `Home.vue` | `getFavList()`；拖拽后 `reorderFavs(newOrderIds)` | 读取 `item.id`（`>0` 跳 `/fav/{id}`，`<0` 跳 `/subscription/{abs(id)}`）、`item.title`、`item.cover`（`startsWith('http')` 直接用，否则 `image(item.cover)` → 非 `/` 开头拼 `/storage/images/{path}` 再 `withBase`）、`item.ctime`/`item.mtime`（Unix 秒，`formatTimestamp`）、`item.media_count`；拖拽排序发送当前列表全部 `id`（含正负）；`reorderFavs` 失败仅 `console.error`（`Home.vue:23-45,72-113`） |
| `FavlistView.vue` | `getFavDetail(id)`、`getFavVideos(id)` | `favorite.title` 用于面包屑；视频卡片读取 `item.id`、`item.title`、`item.cover_image_url ?? item.cover ?? '/assets/images/notfound.webp'`、`item.invalid`（默认隐藏 `invalid===1`，开关 `showInvalid` 可显示）、`item.video_downloaded_num`/`item.audio_downloaded_num`（下载过滤/灰度）、`item.view`、`item.danmaku_count`、`item.duration`、`item.pubtime`、`item.fav_time`（客户端排序 `view/danmaku/duration/pubtime/favtime`，均按数值降序）；`displayCount=50` 前端切片懒加载；`getFavDetail`/`getFavVideos` 无 catch，`.finally` 关闭 loading（`FavlistView.vue:70,143,168-220,415-416`） |
| `Subscription.vue` | `getSubscriptionList()`、`createNewSubscription({type,url})`、`removeSubscription(id)`、`updateSubscription(id,{status})` | 读取 `subscription.id`、`type`（`up`/`favorite`/`series`/`seasons`）、`name`、`description`、`cover_info?.image_url`（无则 `/assets/images/notfound.webp`）、`status`（1 启用/0 禁用）、`mid`、`last_check_at`（直接展示字符串）、`dominant_color`（`getDominantColor` 提亮，无值回退 `#f3f4f6`）；创建表单 `type` 选项 `up/series/seasons/favorite`，`url` 必填；创建后无论成功失败都 `refreshSubscriptionList()` 并关闭弹窗；删除后本地移除；状态切换仅发送 `{status:newStatus}` 并本地更新（`Subscription.vue:50-140,215-330`） |
| `SubscriptionVideo.vue` | `getSubscriptionDetail(Number(id))` | 读取 `subscription.name` 用于面包屑；`subscription.videos` 数组；视频卡片读取 `item.id`、`item.title`、`item.cover_info?.image_url || (item.cover ? (item.cover.startsWith('http') ? item.cover : image(item.cover)) : fallback)`、`item.view`、`item.duration`、`item.frozen`（`==1` 显示图标）、`item.page`（`>1` 显示分P角标）、`item.pubtime`、`item.video_downloaded_num`（下载过滤）；`displayCount=50` 前端切片懒加载（`SubscriptionVideo.vue:20-45,62-120`） |
| `VideoView.vue` | `getFavVideos(favId)`（播放清单）；`getVideoInfo` 的 `upper`/`favorite`/`cover_info` | 播放清单：`getFavVideos(favId)` 结果过滤 `v?.invalid !== 1`，读取 `item.id`、`item.title`、`item.cover_image_url || item.cover`、`item.upper_name`、`item.view`、`item.duration`、`item.danmaku_count`、`item.page` 等；收藏夹上下文用路由 `favId`，其他入口回退 `videoInfo.favorite?.[0]?.id`；`upper` 区域读取 `videoInfo.upper.cover_info?.image_url`、`videoInfo.upper.mid`、`videoInfo.upper.name`；下载封面使用 `videoInfo.cover_info?.image_url`（`VideoView.vue:54-62,216-240,431-436,486,641-660`） |
| `VideoManagement.vue` | `getFavList()` | 收藏夹筛选下拉读取 `fav.id`、`fav.title`、`fav.media_count`（`VideoManagement.vue:40-45,267,446`） |
| `SettingsView.vue` | `getFavList()` | `fav_exclude` 可选集合映射 `{id: item.id, name: item.title}`（`SettingsView.vue:1193-1198`）；保存时 `fav_exclude` 作为 `{enabled,selected}` 提交（`SettingsView.vue:1113-1121`） |
| `LogView.vue` | `GET /api/system/maintenance/metadata`（非本模块路由） | 读取 `json.data.favs`（`[{id,name}]`，来自 `FavoriteList::all()` 的 `title`）与 `json.data.subs`（`[{id,name}]`，来自 `Subscription::all()` 的 `name`）用于同步目标下拉（`LogView.vue:352-365`、`SystemController.php:139-183`） |

### 4.3 前端隐式约定/兼容性要点

- 所有请求走同源相对路径；`resources/js/lib/url.ts` 的 `installBasePath()` 对 fetch/axios 自动补 `BASE`（`window.__MYBILI_BASE__`），根部署 `BASE=''` 时零改动；`apiUrl` 对绝对 URL 去 origin 后补前缀（`resources/js/lib/url.ts:26-83`）。
- 无全局错误拦截器/无 401 自动跳转；`getFavList`/`getFavDetail`/`getFavVideos`/`getSubscriptionList`/`getSubscriptionDetail` 不检查 `res.ok`；`createNewSubscription` 检查 `res.ok` 并读取 `error.message`；`updateSubscription`/`removeSubscription` 不检查 `res.ok`（HTTP 404/403 时 fetch 仍 resolve，页面可能按成功处理）。
- `Subscription.vue` 创建/更新请求未设置 `Content-Type: application/json`；`FavController@reorder` 使用 axios 自动 JSON；`FavController@videos` 的 `cover_image_url` 由前端 `Image.vue` 的 `withBase()` 处理（`Image.vue:40`），`Home.vue` 的 `image()` 对非 `/` 开头路径拼 `/storage/images/`（`resources/js/lib/helper.ts:9-14`）。
- 前端不读取 `cover_image` 键（仅使用 `cover_info`/`cover`/`cover_image_url`）；Go 若省略 `cover_image` 不会破坏现有前端，但若要求逐字段对齐 PHP 响应则需保留（见 §2.1）。
- 前端不读取 `FavoriteList`/`Subscription` 的 `cover_image`、`pivot`、`cover_info.pivot` 等字段；这些是 PHP 序列化附带字段，前端忽略。


---

## 5. 边界、异常、异步与缓存汇总（Go 实现核对清单）

### 5.1 接口级异常/空结果/只读开关

| 接口 | 空结果 | 404 | 403（只读） | 422 | 其他异常 |
| --- | --- | --- | --- | --- | --- |
| `GET /api/fav` | `[]`（HTTP 200） | 无 | 不检查 | 无 | DB 异常 500 |
| `GET /api/fav/{fav}` | 不存在返回 `[]`（HTTP 200，**不是 404**） | 无 | 不检查 | 无 | DB 异常 500 |
| `POST /api/fav/reorder` | `ids` 缺失/非数组仍 `{code:0,message:"success"}` | 无 | 不检查 | 无 | DB 异常事务回滚 500 |
| `GET /api/fav/{id}/videos` | `id=0`/不存在/无视频返回 `[]`（HTTP 200） | 无 | 不检查 | 无 | Redis 异常 500；缓存最多 600s 陈旧 |
| `GET /api/subscription` | `[]`（HTTP 200） | 无 | 不检查 | 无 | DB/颜色提取异常 500 |
| `POST /api/subscription` | 成功 `{message}`（无 id） | 无 | 403 | 无（无 validate） | 非法 URL/外部 API 失败 500；异步 job |
| `GET /api/subscription/{subscription}` | `videos: []`（订阅存在） | 404 `{message:"Subscription not found"}` | 不检查 | 无 | DB 异常 500 |
| `PUT/PATCH /api/subscription/{subscription}` | 空 body 返回当前模型 | 404 `{message:"Subscription not found"}` | 403 | 无（无 validate） | 传 `season_id` 等 schema 不存在列 → SQL 500 |
| `DELETE /api/subscription/{subscription}` | 成功 `{message}` | 404 `{message:"Subscription not found"}` | 403 | 无 | 删除文件/DB 异常 500；异步事件 |

- 鉴权失败统一：HTTP 401 JSON `{message:"Unauthenticated.",sso_redirect:"...",login_redirect:"..."}`（`EnsureSsoAuthenticated.php:73-79`）；API Key 对本模块无效（仅 `api/cookie*`）。
- 本模块**没有 422 校验错误**（所有接口均无 `$request->validate`）；错误体为 Laravel 默认异常 JSON 或控制器显式 `{message}`/`{code,message}`。
- 本模块**不读写 `settings` 表**，因此不存在 settings JSON 编解码；仅 `BILIBILI_SETTING_READ_ONLY` 环境开关控制 subscription 写接口 403（`config/services.php:51`、`SubscriptionController.php:47,56,69`）。

### 5.2 异步任务/事件/缓存清单

| 触发 | 动作 | 队列/参数 | 影响（源） |
| --- | --- | --- | --- |
| `POST /api/subscription` | `UpdateSubscriptionJob($subscription,true)` | `default`，`tries=3`，`timeout=600`，`backoff=[60,120]` | 拉取远端订阅/视频、写 `subscription_videos`/`videos`、更新订阅字段、触发 `SubscriptionUpdated`（`app/Jobs/UpdateSubscriptionJob.php:12-40`、`SubscriptionService.php:197-240`） |
| `SubscriptionUpdated` | `SubscriptionImageDownload` | 监听器同步执行，内部派发 `DownloadCoverImageJob` | 封面变化且未 coverable 时下载封面（type=`subscription`）（`app/Listeners/SubscriptionImageDownload.php:21-45`） |
| `FavoriteUpdated` | `FavoriteImageDownload` | 监听器同步执行，内部派发 `DownloadCoverImageJob` | 封面变化时下载封面（type=`favorite`）（`app/Listeners/FavoriteImageDownload.php:17-39`） |
| `VideoUpdated` | `VideoImageDownload` / `UpdateVideosCache` / `SendVideoFreezeMessage` 等 | `UpdateVideosCache` 队列 `fast`，20 秒锁 | 下载视频封面（type=`video`）；重建全局 `video_list:v2`（不清理 `fav_videos:*`/`sub_videos:*`）（`app/Listeners/VideoImageDownload.php`、`UpdateVideosCache.php`） |
| `UpperTryUpdated` | `UpperUpdate` → `UpperService::saveUpperInfo` | 监听器同步；内部派发 `DownloadCoverImageJob` | 写 `upper` 表并下载头像（type=`avatar`）（`app/Listeners/UpperUpdate.php`、`app/Services/UpperService.php:21-38`） |
| `DownloadCoverImageJob` 成功 | `CoverService::downloadCover` + `RebuildVideosCacheJob` | `default`，`tries=3`，`backoff=[60,300,600]`；Rebuild 延迟 2s、`fast` 队列、10s 防抖锁 | 写 `covers`/`coverables`、触发 `CoverImageStored`；清理 `fav_videos:*`/`sub_videos:*`（`app/Jobs/DownloadCoverImageJob.php:45-70`、`app/Jobs/RebuildVideosCacheJob.php:14-45`） |
| `DELETE /api/subscription/{id}` | `VideoService::deleteVideos` + `VideoUpdated` | 同步删除；`UpdateVideosCache` 队列 `fast` | 永久删除无引用视频及其文件/弹幕/评论/分P/pivot/封面关联；不派发 `RebuildVideosCacheJob`，`sub_videos:{id}` 缓存可能 600s 陈旧（`SubscriptionService.php:22-67`、`VideoService.php:241-351`） |
| `GET /api/fav/{id}/videos` | Redis 缓存 | 键 `fav_videos:v2:{favId}` / `sub_videos:{subId}`，TTL 600s | 命中直接返回；`RebuildVideosCacheJob` 清理；`UpdateVideosCache` 不清理（`VideoService.php:369-399`） |


### 5.3 Go 实现必须保持/需确认的细节

1. **`cover_info` 与 `cover_image` 双份输出**：PHP HTTP 响应同时返回 `cover_info`（对象/null）与 `cover_image`（数组/[]），且 Cover 对象内含 `pivot`；前端只读 `cover_info`/`cover`，不读 `cover_image`。**Go 决策（已确认）：保留双键（同时输出 `cover_info` 与 `cover_image`）**；Emby 生成遇到 `cover_info=null` 时安全跳过封面硬链接。
2. **`cover` 字段在不同接口取值不同**：`GET /api/fav`、`GET /api/subscription`、`GET /api/subscription/{id}`、`PUT/PATCH /api/subscription/{id}` 的顶层 `cover` 是本地 URL（有封面时）；`GET /api/fav/{fav}` 顶层 `cover` 是原始远程 URL；`GET /api/fav/{id}/videos` 的 `cover` 是原始远程 URL、`cover_image_url` 是本地 URL；内嵌 `videos[].cover` 是本地 URL（有封面时）。
3. **`FavoriteService` 详情 `description`/`fid`/`mid`/`season_id`**：`description` 收藏夹恒 `""`；`fid`/`mid` 收藏夹详情恒 `null`；`season_id` 订阅详情恒 `null`；Go 不应从 schema 外字段读取或报错。
4. **`Subscription.total` 为 string、`last_check_at` 为 `"YYYY-MM-DD HH:MM"` 字符串**：前端 `Subscription` TS 类型虽写 number，但实际按字符串展示/使用；Go 需保持字符串格式（或确认前端可接受 number 后调整）。
5. **`Subscription` 更新接口的 `$fillable` 限制**：`list_id`/`sort_order`/`cache_image` 不可通过 PUT/PATCH 修改；`season_id` 是历史遗留 fillable 但 schema 无列，Go 应拒绝/忽略而非写库报错；`status` 0/1 切换是前端唯一实际用法。
6. **`POST /api/subscription` 无校验/无 ID 返回**：Go 若增加校验会改变现有错误码（PHP 为 500 而非 422）；若返回新 ID 属于扩展字段（前端忽略，但需确认契约）。
7. **`FavController@reorder` 无校验/无只读检查**：`ids` 非数组静默成功；`sort_order` 从 0 开始；正数收藏夹、负数订阅；Go 需保持相同容错（或明确收紧并通知前端）。
8. **`GET /api/fav/{fav}` 不存在返回 `[]` HTTP 200**：不是 404；前端 `FavlistView` 直接赋值 `favorite.value = result`，若改 404 会破坏页面。
9. **`GET /api/fav/{id}/videos` 缓存与 `danmaku_count`**：`danmaku_count` 只聚合 `danmaku_files.count`（不含 `danmaku` 遗留行），与 `GET /api/videos/{id}` 的 `danmaku_count`（`DanmakuService` 合并遗留行）口径不同；Go 需按接口分别实现。
10. **`Upper` 内嵌与 `upper_name`**：`GET /api/videos/{id}` 的 `upper` 对象含 `cover_info`/`cover_image`，`face` 有本地封面时为本地 URL；`GET /api/fav/{id}/videos` 只返回 `upper_id`/`upper_name`（`upper.name`），不返回 `upper` 对象；`upper.mid` 唯一，`videos.upper_id` 指向 `upper.mid`。
11. **`covers`/`coverables` 多态类型**：`coverable_type` 为完整类名 `App\Models\FavoriteList`/`App\Models\Subscription`/`App\Models\Video`/`App\Models\Upper`；`covers.path` 相对 `storage/app/public`；`image_url` 由 `Storage::url` 生成（根部署 `/storage/...`，子路径 `{base}/storage/...`）；`covers` 本体不随订阅/视频删除而删除（仅删 `coverables` 绑定）。
12. **`favorite_list_videos`/`subscription_videos` pivot 字段**：内嵌 `videos[].pivot` 只有外键两列（无时间戳）；`coverables` 的 `pivot` 含时间戳；`FavoriteListVideo`/`SubscriptionVideo` 无独立 API，但 `CleanupOrphanData`/`VideoService::purgeVideoData` 会清理孤儿/关联行。
13. **`comments-db-split.json` 与本模块无关**：本模块所有表在 `database.sqlite`；仅 `DELETE /api/subscription/{id}` 间接调用 `Comment` 模型清理视频评论时，`Comment` 连接会受标记文件影响（`comments.sqlite` 存在则删评论库，否则删主库旧表）。
14. **`settings` 与本模块无关**：无 settings JSON 编解码；仅 `BILIBILI_SETTING_READ_ONLY` 控制订阅写接口 403。

