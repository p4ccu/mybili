# 02 同步、过滤、物理路径与转码/图片规范

> 审计基线：`app/Services/VideoManager/`、`app/Services/SubscriptionService.php`、`app/Services/DownloadFilterService.php`、`app/Services/DownloadVideoService.php`、`app/Services/HumanReadableNameService.php`、`app/Services/CoverService.php`、`app/Services/DownloadImageService.php`、`app/Services/CommentImageService.php`、`app/Jobs/`、`app/Console/Commands/`、`app/Listeners/`、`app/Models/`、`config/{app,services,filesystems}.php`、`routes/console.php`、`entrypoint.sh`。行号为当前仓库只读审计所见。
>
> **两个必须记住的差异**：
> 1. 源码中**没有 NFO 生成**，也没有 Emby 软链接；`HumanReadableNameService` 只创建硬链接（`link()` / 失败回退 `ln`）。「Emby/Plex 友好目录」是通过硬链接目录树实现的。
> 2. `human_readable_name_enabled` **不改变**原始下载文件名/存储路径；它只控制 `routes/console.php` 的 `human_readable_names` 定时任务是否执行 `app:make-human-readable-names`。基础下载路径始终是 `videos/{video_id}...mp4`。

---

## 1. 同步、过滤与生命周期状态机

### 1.1 收藏夹同步

#### 1.1.1 收藏夹元数据（`favorite_lists`）

| 步骤 | 规则 | 源码 |
| --- | --- | --- |
| 触发 | `app:sync-media --fav-list` → `UpdateFavListJob`；或 `POST /api/cookie/upload` 校验有效后 `dispatch(new UpdateFavListJob())` | `SyncMedia.php:45-48,86-90`、`CookieController.php:21-49` |
| Job | `default` 队列；`$tries=3`、`$timeout=600`；执行 `UpdateFavoritesAction::execute()` | `UpdateFavListJob.php:12-35` |
| 拉取 | `BilibiliService::pullFav()` → `GET /x/v3/fav/folder/created/list`（Cookie `DedeUserID`，`ps=20` 翻页 `has_more`） | `FavClient.php:25-68` |
| 入库 | 每项 `FavoriteList::firstOrNew(['id'=>$item['id']])`，`fill($item)`（字段 `title,cover,ctime,mtime,media_count,id`）→ `save()`；触发 `FavoriteUpdated(oldAttributes, new)` | `UpdateFavoritesAction.php:20-35` |
| 封面副作用 | `FavoriteImageDownload` 监听：`oldCover != newCover && newCover != '' && !isCoverable()` → `DownloadCoverImageJob(newCover,'favorite',$fav)` | `FavoriteImageDownload.php:17-37` |
| 生命周期 | 不删除远端已不存在的收藏夹；仅更新/新增 | `UpdateFavoritesAction.php` |
| 定时闸门 | `routes/console.php` 的 `update_fav` 先检查 `settings.favorite_sync_enabled == 'on'`，再 `app:sync-media --fav-list`；`withoutOverlapping()` | `routes/console.php:32-39` |

#### 1.1.2 收藏夹视频同步（`favorite_list_videos` + `videos`）

**触发与分页派发**：
- `app:sync-media --fav-videos [--fav=<id>] [--fav-page=<n>]`：
  - 取 `FavoriteService::getFavorites()`（`sort_order asc, id desc`）；可按 `--fav` 过滤；
  - `pageSize = config('services.bilibili.fav_videos_page_size', 40)`（默认 40）；
  - `maxPage = ceil(media_count / pageSize)`；
  - 指定 `--fav-page` 只派发该页；否则派发 `1..maxPage` 每页一个 `UpdateFavVideosJob($fav, $page)`（无延迟、无去重，同一页并发重复派发不阻止）。
  - 源码：`SyncMedia.php:92-110,191-202`；`config/services.php:40`。

**`UpdateFavVideosJob`**：`default` 队列，`$tries=3`、`$timeout=600`、`$backoff=[60,120]`；执行 `UpdateFavoriteVideosAction::execute($fav,$page)`（`UpdateFavVideosJob.php:12-35`）。

**`UpdateFavoriteVideosAction::execute()` 核心流程**（`UpdateFavoriteVideosAction.php:29-277`）：

1. `currentPage = $page ?: 1`；调用 `BilibiliService::pullFavVideoList((int)$favId, $page)`。
2. `count($videos) === 0`：
   - 若 `currentPage === 1 && intval($fav['media_count']) === 0`：取本地 `favorite_list_videos` 的 `video_id`，若非空则 `favoriteList->videos()->detach($localVideoIds)`（**只解绑 pivot，不删 video 行/文件**）；
   - 然后 `return`（空页不触发后续大扫除）。
3. 一次性预取本地视频（`Video::withTrashed()->whereIn('id', remoteIds)->get()->keyBy('id')`）。
4. 逐条远端视频映射（`array_map`，`UpdateFavoriteVideosAction.php:62-122`）：
   - `videoInvalid = videoIsInvalid($item)`：`attr > 0` 或 `title == '已失效视频'`（`VideoDataTrait.php:6-9`）；
   - **跳过**：本地存在且 `trashed()`；本地存在且 `invalid && remoteInvalid`；本地已下载（`video_downloaded_num>0 || audio_downloaded_num>0`）且 `remoteInvalid`；
   - `frozen = local exists && remoteInvalid && (video_downloaded_num>0 || audio_downloaded_num>0)`；
   - 若 `frozen`：`$item = array_merge($exist->toArray(), Arr::except($item, ['attr','title','cover','intro']))`（保留本地旧标题/封面/简介，其他字段用远端覆盖）；否则原样使用远端；
   - `upper_id = newValue['upper']['mid'] ?? ($exist['upper_id'] ?? null)`；`newValue['upper']` 存在则触发 `UpperTryUpdated`（同步监听会写 `upper` 并派发头像下载）；
   - 输出白名单字段：`id, link, title, intro, cover, bvid, pubtime(date('Y-m-d H:i:s', remote pubtime)), duration, view, attr, invalid, frozen, page, fav_time(date(...)), upper_id, type`。
5. 暂存 Redis：`saveFavoriteVideo($favId,$videos)` → key `favorite_video_saving:{favId}`，按 `id` 合并覆盖（`UpdateFavoriteVideosAction.php:279-313`）。
6. **新关联**：`addVideoIds = remoteIds - localPivotIds`；对新增项 `favoriteList->videos()->attach([$videoId => ['created_at'=>$fav_time,'updated_at'=>$fav_time]])`（时间来自远端 `fav_time` 字符串）。
7. 写 `videos`（`UpdateFavoriteVideosAction.php:158-213`）：
   - `Video::query()->whereIn('id', ids)->get()->keyBy('id')`（不含软删）；找不到则 `new Video(['id'=>$item['id']])`；
   - 逐字段对比 `oldVideoData[$field] != $value` 判断变化；`fill($item)->save()`；仅变化时触发 `VideoUpdated(old,new)`；
   - 仅 `wasRecentlyCreated && invalid == 0` 时 `dispatch(new DownloadCommentsJob($video))`（存量视频评论更新交给定时任务/命令）。
8. **全量大扫除（仅当所有页都成功）**（`UpdateFavoriteVideosAction.php:215-276`）：
   - Redis Set `fav_synced_pages:{favId}`：`sadd(currentPage)`，`expire(86400)`；
   - `expectedPages = ceil(intval(fav['media_count']) / 40)`（**这里硬编码 40**，不读配置）；
   - 仅当 `scard(fav_synced_pages) >= expectedPages`：
     - 读 `favorite_video_saving:{favId}` 得到本次全量远端 ID 集合；
     - `deleteVideoIds = localPivotIds - remoteCacheVideoIds`；若 `savedVideos` 非空则 `favoriteList->videos()->detach($deleteVideoIds)`；
     - 删除 `fav_synced_pages:{favId}` 与 `favorite_video_saving:{favId}`；
   - 否则日志“并发任务未全部完成或为增量同步，跳过大扫除”，**绝不删除 pivot**。
9. 边界：
   - 若分页中途一页失败（Job 重试/异常），`fav_synced_pages` 的页数不足 `expectedPages`，不会触发大扫除；
   - 远端 `pullFavVideoList` 遇 412/429 的 `continue` 无退避风险见 `01_bilibili_client.md` §3.2；
   - `favorite_list_videos` 只保存关联与 `created_at/updated_at`；没有软删除标记，解绑即硬删 pivot 行；
   - `UpdateFavoriteVideosAction` 对已软删除视频直接跳过，不会恢复；`SubscriptionService` 的收藏夹订阅路径相反会恢复（见 §1.2.3）。

### 1.2 订阅同步（`subscriptions` / `subscription_videos` / `upper`）

#### 1.2.1 订阅类型与创建

| `type` | 输入 URL / 解析 | 写库字段 | 派发 |
| --- | --- | --- | --- |
| `favorite` | 先若匹配 `https://b23.tv` 用 `Http::get($url)->effectiveUri()` 展开；再依次匹配 `/fid=(\d+)/`、`/ml(\d+)/`、纯数字；否则抛 `Exception('invalid favorite url or id')`；调 `getFavoriteFolderInfo($mediaId)`，空抛 `无法获取收藏夹信息，请确认ID正确且公开` | `Subscription::where('media_id',$mediaId)->firstOrNew()`；`type=favorite`, `media_id`, `mid=$info['mid']`, `name=$info['title']`, `cover=$info['cover'] ?? ''`, `url`；若 `isset($subscription->upper_id)` 且 info 有 `upper.mid` 则设 `upper_id` | `UpdateSubscriptionJob($subscription, true)` |
| `seasons` | 正则 `#/(\d+)/lists/(\d+)#` → `mid=matches[1]`, `listId=matches[2]`；失败抛 `invalid seasons url` | `Subscription::where('mid',$mid)->where('list_id',$listId)->firstOrNew()`；`type=seasons`, `mid`, `list_id`, `url` | 同上 |
| `series` | 正则同 seasons；失败抛 `invalid series url` | 同上，`type=series` | 同上 |
| 其他（按 `up` 处理） | 正则 `#/(\d+)/upload#` 或 `#https://space.bilibili.com/(\d+)#`；失败抛 `invalid up url` | `Subscription::where('mid',$mid)->where('type','up')->firstOrNew()`；`type=up`, `mid`, `url` | 同上 |

源：`SubscriptionService.php:73-171`、`app/Http/Controllers/SubscriptionController.php:45-52`。
注意：`Subscription::$fillable` 含 `season_id` 但真实 schema 无此列（历史遗留）；`list_id` 未列入 `$fillable`，但服务用直接属性赋值绕过 `fill()`。`updateSubscription` 返回后控制器只返回 `{message}`。

#### 1.2.2 更新调度与锁

- `SubscriptionService::updateSubscriptions($pullAll=false)`：查 `status = STATUS_ACTIVE(1)` 的所有订阅，逐个 `UpdateSubscriptionJob::dispatch($subscription,$pullAll)`（无额外去重；`SubscriptionService.php:197-204`）。
- `UpdateSubscriptionJob`：`default` 队列，`$tries=3`、`$timeout=600`、`$backoff=[60,120]`（`UpdateSubscriptionJob.php:12-34`）。
- `SubscriptionService::updateSubscription($subscription,$pullAll=false)` 按类型**先抢 Redis 锁**再执行，`finally` 释放（`SubscriptionService.php:206-255`）：
  - seasons/series：`lockSubscription($mid,$list_id)` → key `subscription:lock:{$mid}:{$listId}`；
  - favorite：`lockSubscription('favorite',$media_id)` → key `subscription:lock:favorite:{$media_id}`；
  - up：`lockSubscription($mid)` → key `subscription:lock:{$mid}:`（`$listId` 拼成空后仍有末尾 `:`）；
  - 实现：`redis()->setnx(key,1)`，成功 `expire(key,1200)`（**20 分钟**）；抢不到直接 return（跳过本次）；`unlock` 是 `redis()->del(key)`。
- 定时闸门：`routes/console.php:122-126` 的 `update_subscription` 直接 `app:sync-media --subscriptions`，`withoutOverlapping()`；`favorite_sync_enabled` 只在 favor 相关定时任务判断，订阅更新任务本身不检查该开关。
- `app:sync-media --subscriptions [--subscription=<id>] [--pull-all]`：指定 ID 只派发单个，否则 `updateSubscriptions($pullAll)`（`SyncMedia.php:112-130`）。

#### 1.2.3 三类订阅更新实现

**A. `updateSeasonsAndSeries($type,$mid,$listId,$pullAll=false)`**（`SubscriptionService.php:257-339`）：
- 先 `Subscription::where('mid',$mid)->where('list_id',$listId)->firstOrNew()` 并保存 `type/mid/list_id`。
- `series`：先 `getSeriesMeta($listId)` → `meta` 写 `total/name/description/cover` 并保存。
- 循环 `page=1..`：
  - `seasons` 调 `getSeasonsList($mid,$listId,$page)`；`series` 调 `getSeriesList($mid,$listId,$page)`；
  - 仅当返回 `dataList['archives']` 是数组才处理；`archives` 为空则 break；
  - `loaded += count(archives)`；
  - `seasons` 且 `dataList['meta']` 存在 → 更新 `total/name/description/cover`；
  - `series` 且 `page==1` → `cover = archives[0]['pic'] ?? ''`；
  - 每个 archive：`SubscriptionVideo::where('subscription_id',$sub->id)->where('video_id',$archive['aid'])->firstOrNew()`，填 `bvid/subscription_id/video_id` 保存；
  - `Video::withTrashed()->where('id',$archive['aid'])->first()`：若不存在或 `needsMoreDownloadTask()`（`trashed` false 且 `audio_downloaded_num + video_downloaded_num < page`）→ `PullVideoInfoJob::dispatch($archive['bvid'])`；
  - break 条件：`loaded >= $subscription->total`；`!$pullAll`（只第一页）；否则 `page++`；
- 更新 `last_check_at = now()`，保存；`SubscriptionUpdated(old,new)` 事件。

**B. `updateUpVideos($mid,$pullAll=false)`**（`SubscriptionService.php:341-439`）：
- `Subscription::where('mid',$mid)->where('type','up')->firstOrNew()`，保存 `type/mid`；
- `getUperCard($mid)` → `name = card.name ?? ''`、`cover = card.face ?? ''`、`description = card.sign ?? ''`；
- 分页循环：`offsetAid=null`，`loaded=0`；内层重试代码（`SubscriptionService.php:359-373`）在每次 `while(1)` 迭代开头 `$retry=0`，catch 后 `$retry++`，因此 `$retry > 3` 永远不成立（**真实代码存在持续失败死循环风险**）。**Go 决策（已确认修复）：有限重试（默认最多 3 次）+ 退避（1s→2s→4s，上限 60s + jitter），耗尽后记录错误并结束本次 UP 主更新**；`getUpVideos($mid,$offsetAid)` 返回 `{has_next,list,last_aid}`；
- 每条 item：`aid=$item['param']`；`SubscriptionVideo` upsert；`Video::withTrashed()->where('id',$aid)->first()`（无则 new `Video`）；`fill([id,upper_id,bvid,title,cover,duration,view,page=intval(videos),pubtime=date(ctime),link])` 保存；若 `trashed()` 则 `restore()`；触发 `VideoUpdated(old,new)`；若旧视频为空则 `PullVideoInfoJob::dispatch($item['bvid'])`；
- `loaded += count(list)`；`!$pullAll` 只跑第一页即 break；`list` 空或 `!has_next` 也 break；否则 `offsetAid = last_aid`；
- 总数：`pullAll` 用 `$loaded`，否则 `SubscriptionVideo::where('subscription_id',$sub->id)->count()`；`last_check_at=now()`；`SubscriptionUpdated`。

**C. `updateFavoriteVideos(Subscription $subscription, $pullAll=false)`**（`SubscriptionService.php:444-538`）：
- 循环 `page=1`；`pullFavVideoList((int)$subscription->media_id,$page)`；空数组 break；
- 每条 item：`$video = Video::query()->where('id',$aid)->firstOrNew()`（**这里不带 `withTrashed()`**；如果视频已软删，query 会当不存在，后续 save 可能撞主键/生成新行，属现有隐患）；`fill([id,upper_id=upper.mid??0,bvid,title,cover,duration,view,pubtime=date(ctime??time),link,intro=item.intro??''])`；保存；`if ($video->trashed()) $video->restore()`（该分支在上一行查询下实际难触发）；触发 `VideoUpdated([], $video->getAttributes())`；
- `SubscriptionVideo::firstOrCreate(['subscription_id','video_id'], ['bvid'=>$item['bvid']])`；
- **每条都** `PullVideoInfoJob::dispatch($item['bvid'])`（与 UP/合集只在缺失或未下完时派发不同）；
- `loaded += count(videos)`；`!$pullAll` 只第一页；若 `count(videos) < 20` break（**硬编码 20**，不读 `fav_videos_page_size`）；否则 `page++`；每页间 `usleep(1000000)`（1 秒）；
- 仅 `$pullAll` 更新 `total=$loaded`；`last_check_at=now()`；`SubscriptionUpdated`。

**D. 订阅封面与 UP 头像**：
- `SubscriptionUpdated` → `SubscriptionImageDownload`：`oldCover != newCover && newCover != '' && !isCoverable($newCover,$resource)` → `DownloadCoverImageJob($newCover,'subscription',$subscription)`（来源 `SubscriptionImageDownload.php:21-43`）。注意 `ScanCoverImage` 对 `up` 用 `'avatar'`、非 up 用 `'video'`，两处 `type` 不一致。
- `UpperTryUpdated` → `UpperUpdate` 同步监听：有 `upper['mid']` 时调用 `UpperService::saveUpperInfo($mid, $name ?? '', $face ?? '')`（`UpperUpdate.php:24-35`）。
- `UpperService::saveUpperInfo`（`UpperService.php:17-36`）：
  - `Upper::firstOrNew(['mid'=>$mid])`；
  - 若 `$name` 含 `注销`：已有 name 含 `注销` 则 return；否则 `name = "$name (注销)"` 保存并 return（不更新 face、不下载头像）；
  - 否则写 `name/face` 保存，并 `coverService->downloadCoverImageJob($face,'avatar',$upper)`。
- `Video::upper()`：`belongsTo(Upper::class,'upper_id','mid')`；`videos.upper_id` 指 `upper.mid`。

#### 1.2.5 删除订阅

`SubscriptionService::deleteSubscription(Subscription $subscription)`（`SubscriptionService.php:22-67`）：
1. `$subscription->load(['videos.favorite','videos.subscriptions'])`；
2. 遍历关联视频：
   - 若 `$video->favorite->count() > 0` → 跳过（被收藏夹引用）；
   - 若 `$video->subscriptions->count() > 1` → 跳过（除当前外还有其他订阅）；
   - 否则 `$removeIds[] = $video->id`；
3. 若 `$removeIds` 非空 → `VideoService::deleteVideos($removeIds)`（默认 `permanent=true,requeue=false` → **硬删除**见 §1.4）；
4. 删除 `subscription_videos` 中该订阅的全部行；
5. `$subscription->coverImage()->detach()`（删 `coverables` 关联，不删 `covers` 本体）；
6. `$subscription->delete()`（Subscription 无 SoftDeletes，物理删行）。

### 1.3 失效标记、生命周期与硬删除

#### 1.3.1 失效/冻结标记写入点

| 场景 | 规则 | 源码 |
| --- | --- | --- |
| 收藏夹视频同步 | `videoInvalid = attr>0 || title=='已失效视频'`；`frozen = exist && videoInvalid && (video_downloaded_num>0 || audio_downloaded_num>0)`；写入 `videos.invalid/frozen`；冻结时保留旧 title/cover/intro | `UpdateFavoriteVideosAction.php:62-121` |
| 收藏夹失效修复 | 缓存 `fav_folder_videos_{favId}_page_{page}` TTL 3600；只处理 `is_invalid` 且标题不是“已失效视频”、封面不含污染 hash `be27fd62c99036dce67efface486fb0a88ffed06` 的项；本地存在则 `invalid=true`、更新 title/cover、封面变化重新下载 | `FixFavoriteInvalidVideoAction.php:11-68` |
| `PullVideoInfoAction` | `state != 0` → `invalid=true`；`frozen=false`（注意这里始终写 false）；API 返回 `-404/-403/62002/62004/62012` 时 `markVideoAsInvalidByBvid()`：若未 invalid，设 `invalid=true`、`frozen = (video_downloaded_num==0 && audio_downloaded_num==0) ? false : true` | `PullVideoInfoAction.php:52-109` |
| `app:fix-freeze-status` | 对 `frozen=1 && invalid=1` 且下载数为 0 的视频重算 `video_downloaded_num`（`video_parts.video_downloaded_at not null`）/`audio_downloaded_num`（`audio_parts.audio_downloaded_at not null`），`frozen = 任一 >0`；最后派发 `RebuildVideosCacheJob` 延迟 2s `fast` | `FixFreezeStatus.php:35-56` |
| 下载入队闸门 | `CheckVideoPartFileToDownloadAction` 在 `tryDownload && 文件不存在` 时：`$video->invalid || video_has_invalid(...)` 直接跳过（防止失效视频无限入队） | `CheckVideoPartFileToDownloadAction.php:90-97` |

#### 1.3.2 `Video` 软删除与永久删除

`Video` 使用 `SoftDeletes`（`app/Models/Video.php:7-12`）；`deleted_at` 由 Eloquent 管理；其他模型无软删除。

`VideoService::deleteVideos(array $ids, array $options=[])`（`VideoService.php:241-286`）：
- 默认 `permanent=true`、`requeue=false`；查询 `Video::query()->whereIn('id',$ids)->get()`（默认不含软删）。
- 对每个视频先 `removeVideoFilesAndResetState($video)`：
  - 每个分 P：`DownloadVideoService::deleteVideoPartFile($part)` 删除 `videos/{video_id}.mp4` / `videos/{video_id}.part{page}.mp4` / `videos/{video_id}.part{cid}.mp4` 及各自 `.hash`（**不删除 `_mobile.mp4`**）；然后 `video_download_path=null`、`video_downloaded_at=null`、save；
  - 音频：把 `audio_download_path` 去 `/storage/` 前缀后 `Storage::disk('public')->delete()`；`audio_download_path=null`、`audio_downloaded_at=null`、save；
- 若 `permanent=true`：
  - `purgeVideoData($video)`（`VideoService.php:318-351`）：
    - 取该视频所有 `video_parts.cid`；
    - `DanmakuFileStore::deleteMany($cids)`（删 `danmaku/{cid}.json.gz`、`danmaku_files` 行、该 cid 的 `danmaku` 行）；
    - `Danmaku::where('video_id',...)`、按 cid 再删；`DanmakuFile::where('video_id',...)`；
    - `Comment::where('video_id',...)->delete()`（模型路由：拆分激活时删 `comments.sqlite`，否则主库）；
    - 删除 `video_parts`、`audio_parts`（按 video_id）；
    - 删除 `favorite_list_videos`、`subscription_videos`（pivot）；
    - 删除 `coverables`（`coverable_id=video.id` 且 `coverable_type='App\Models\Video'`；**不删除 `covers` 本体**，可能被共享）；
  - `$video->forceDelete()` 物理删除 `videos` 行；成功加入 `deletedIds` 并触发 `VideoUpdated(old,[])`。
- 若 `permanent=false`：
  - `video_downloaded_num=0`、`video_downloaded_at=null`、save；
  - 若 `requeue=true`：若 `trashed()` 则 `restore()`；随后 `enqueueVideoDownloadTasks($video)`（音频稿件且有 audioPart → `enqueueAudio`；否则每个 part `enqueueVideo`）；
  - **不写 `deleted_at`**（即 `permanent=false` 不是软删除）；加入 `deletedIds`；触发 `VideoUpdated(old,[])`。
- `Delete` 控制器默认 `permanent=true`（`VideoController.php:76-79`）。
- `cleanup-orphan-data --force`：软删视频逐个 `purgeVideoData` + `forceDelete`；再删真实孤儿评论/分P/音频/pivot/遗留弹幕/danmaku_files 行（默认只报告）。（`CleanupOrphanData.php:33-95`；拆分激活时评论孤儿查询跨连接问题见 `03_comments_danmaku.md`）
- `DownloadVideoPartFileAction` 下载完成后若视频已软删：`DownloadVideoJob::handle()` 检查 `videoPart->video->trashed()` → `markFailedByVideoPart('video deleted')` 并 return（`DownloadVideoJob.php:30-35`）。

#### 1.3.3 订阅与收藏夹关联删除区别

- 收藏夹同步发现远端移除：只 `detach` `favorite_list_videos`，保留 `videos`、文件、评论、弹幕；
- 订阅删除：未引用视频走 `VideoService::deleteVideos` 默认硬删（连文件/评论/弹幕/分P/pivot/coverables）；
- 订阅更新不会清理已不在远端列表中的 `subscription_videos`（只增不删）；`updateSeasonsAndSeries`/`updateUpVideos`/`updateFavoriteVideos` 均没有 diff/detach 逻辑。

### 1.4 六类过滤规则、多 P 与可读文件名开关

#### 1.4.1 JSON Schema（基于 `SettingsController.php:19-90,141-174` 与 `DownloadFilterService.php`）

所有 `settings.value` 都是 JSON 编码值；以下为解码后的对象结构。默认值来自 `GET /api/settings` 预设。

| 键 | 解码后默认 JSON | 校验规则（保存时） | 消费位置 |
| --- | --- | --- | --- |
| `name_exclude` | `{"contains":"","regex":"","type":"off"}` | `required\|array`；`contains` `required_if:name_exclude.type,contains\|nullable\|string`；`regex` `required_if:name_exclude.type,regex\|nullable\|string`；`type` `required\|string\|in:off,contains,regex` | `DownloadVideoPartFileAction`（执行下载前）；`CheckAudioPartFileToDownloadAction`；`CheckVideoPartFileToDownloadAction` 未用；`UpdateNoPartsValidVideo` 未用 |
| `size_exclude` | `{"custom_size":0,"type":"off"}` | `custom_size` `required_if:size_exclude.type,custom\|integer`；`type` `in:off,1GB,2GB,custom` | **当前仓库无调用点**（仅定义） |
| `duration_video_exclude` | `{"custom_duration":0,"type":"off"}` | `custom_duration` `required_if:duration_video_exclude.type,custom\|integer`；`type` `in:off,30min,60min,120min,custom` | `CheckVideoPartFileToDownloadAction`（视频总时长）；`CheckAudioPartFileToDownloadAction`（视频总时长） |
| `duration_video_part_exclude` | `{"custom_duration":0,"type":"off"}` | `custom_duration` `required_if:duration_video_part_exclude.type,custom\|integer`；`type` `in:off,30min,60min,120min,custom` | `CheckVideoPartFileToDownloadAction`（单分 P 时长） |
| `fav_time_exclude` | `{"custom_date":"","type":"off"}` | `custom_date` `required_if:fav_time_exclude.type,custom\|nullable\|date_format:Y-m-d`；`type` `in:off,1m,3m,6m,custom` | `CheckVideoPartFileToDownloadAction`；`CheckAudioPartFileToDownloadAction`；`DownloadDanmakuAction` |
| `fav_exclude` | `{"enabled":false,"selected":[]}` | `enabled` `required\|boolean`；`selected` `required_if:fav_exclude.enabled,true\|array` | `CheckVideoPartFileToDownloadAction`；`CheckAudioPartFileToDownloadAction`；`DownloadDanmakuAction`；`UpdateNoPartsValidVideo` |

其他相关开关：
- `multi_partition_download_enabled`：字符串 `'on'|'off'`，默认 `'on'`；`DownloadFilterService::isMultiPEnabled()` 严格 `=== 'on'`（`DownloadFilterService.php:97-102`）；仅在 `DownloadVideoPartFileAction` 中判断 `!enabled && page > 1` 跳过（`DownloadVideoPartFileAction.php:46-50`）。
- `human_readable_name_enabled`：字符串 `'on'|'off'`，默认 `'on'`；仅在 `routes/console.php:109-116` 的 `human_readable_names` 定时任务中判断，`== 'on'` 才执行 `app:make-human-readable-names`；不参与基础下载路径，也不在服务内部判断。

#### 1.4.2 各判定函数精确逻辑

**`shouldExcludeByName(string $name)`**（`DownloadFilterService.php:20-43`）：
- 读 `name_exclude`；若为 `null` → 抛 `Exception('name_exclude is not set')`；若 `type === 'off'` → false；
- 若 `contains` 为真值且 `strpos($name, contains) !== false` → true；
- 若 `regex` 为真值：`preg_match('/'.$regex.'/', $name)`（直接拼 `/.../`，**不转义斜杠/不校验合法性**）；异常捕获记 `Regex error` 并返回 false；
- 否则 false。注意：`type` 只用于判断 `off`；若 `type=contains` 但 `regex` 字段也非空，仍会尝试 regex（按代码顺序）。

**`shouldExcludeBySize(int $size)`**（`DownloadFilterService.php:45-62`）：
- `type==='off'` false；`'1GB'`: `$size > 1073741824`；`'2GB'`: `> 2147483648`；`'custom'`: `> custom_size * 1024*1024*1024`（**custom_size 按 GB 解释**，与前端提示 MB 不一致）；否则 false。（当前无调用点）

**`shouldExcludeByFav(int $favId)` / `shouldExcludeByVideo(Video $video)`**（`DownloadFilterService.php:64-95`）：
- `fav_exclude` 为空或 `enabled === false` → `shouldExcludeByFav` false；否则 `in_array($favId, selected)`；
- `shouldExcludeByVideo`：`loadMissing('favorite','subscriptions')`；若两者都为空 → false（无关联视频不排除）；若存在任一未排除的收藏夹（`!shouldExcludeByFav($fav->id)`）或任一未排除的订阅（`!shouldExcludeByFav(-$sub->id)`）→ false；**只有至少有一个关联且全部被排除时才 true**。订阅使用负 ID（`-subscription.id`）匹配 `selected`。

**`shouldExcludeByDuration(int $duration)`**（`DownloadFilterService.php:104-124`）：
- 读 `duration_video_exclude`；为空 false；`type==='off'` false；`'30min'`: `> 1800`；`'60min'`: `> 3600`；`'custom'`: `> custom_duration * 60`；**`'120min'` 没有分支，落到最后 false（静默不生效）**。

**`shouldExcludeByDurationPart(int $duration)`**（`DownloadFilterService.php:126-146`）：
- 同 `shouldExcludeByDuration`，读 `duration_video_part_exclude`；`30min`/`60min`/`custom`；`120min` 同样无分支返回 false。

**`shouldExcludeByFavTime(Video $video)`**（`DownloadFilterService.php:148-180`）：
- 读 `fav_time_exclude`；为空或 `type ?? 'off' === 'off'` → false；
- `$favTime = $video->fav_time`（Unix 秒）；若空则用 `$video->pubtime`；两者都空 → false；
- cutoff：
  - `1m` → `Carbon::now()->subMonthNoOverflow()->startOfDay()`
  - `3m` → `Carbon::now()->subMonthsNoOverflow(3)->startOfDay()`
  - `6m` → `Carbon::now()->subMonthsNoOverflow(6)->startOfDay()`
  - `custom` → `custom_date` 非空时 `Carbon::createFromFormat('Y-m-d', custom_date)->startOfDay()`，否则 null
  - 其他 → null（false）
- 返回 `Carbon::createFromTimestamp((int)$favTime)->lt($cutoff)`（严格小于 cutoff 才排除）。时区跟随 `app.timezone` 默认 `Asia/Shanghai`。

#### 1.4.3 判定顺序（按调用链）

1. **`CheckVideoPartFileToDownloadAction::execute($part,$tryDownload)`**（`CheckVideoPartFileToDownloadAction.php:26-127`，由 `app:sync-media --download` 等调用）：
   - 查 `Video::find`（软删排除），不存在 → 返回；
   - `shouldExcludeByFavTime($video)` → 排除返回；
   - `shouldExcludeByVideo($video)`（`fav_exclude`）→ 排除返回；
   - 计算当前分 P 序号（若全部 page 为纯数字则用 `page`，否则按 `cid` 在按 `video_id` 排序后的索引 +1）；
   - 判断本地文件是否已存在（`video_download_path` 去 `/storage/` 后看文件；否则旧路径 `videos/{video_id}.mp4` / `.part{currentIndex}.mp4`）；
   - 不存在且 `$tryDownload=false` → 返回；
   - 不存在且 `tryDownload=true`：
     - `$video->invalid || video_has_invalid($video->toArray())` → 跳过；
     - `video_download_enabled == 'on'`：
       - `shouldExcludeByDuration(video.duration)` → 跳过；
       - `shouldExcludeByDurationPart(part.duration)` → 跳过；
       - `enqueueVideo(part)`（`download_queue`，见 04）；
     - 否则日志“设置-视频下载功能未开启”；
   - 存在 → 回填 `video_downloaded_at/filectime`、`video_download_path=get_relative_path`；最后更新 `video.video_downloaded_num`。
   - **此链路不调用 `shouldExcludeByName` / `shouldExcludeBySize`**。
2. **`DownloadVideoPartFileAction::execute($part)`**（`DownloadVideoPartFileAction.php:33-113`，下载 Job 执行时）：
   - `video_has_invalid($video->toArray())` → 跳过；
   - `shouldExcludeByName($video->title)` → 跳过；
   - `!isMultiPEnabled() && $part->page > 1` → 跳过；
   - 构造 URL；若已有有效文件则回填返回；
   - 否则 `getVideoFestivalJumpUrl`（可能覆盖 URL）→ yt-dlp 下载 → 写入路径/hash/下载数 → 派发转码/评论/标签 Job → `VideoPartDownloaded` 事件。
   - `size_exclude` 仍未调用。
3. **`CheckAudioPartFileToDownloadAction`**（`CheckAudioPartFileToDownloadAction.php:24-79`）：
   - `shouldExcludeByVideo` → `shouldExcludeByName` → `shouldExcludeByFavTime` → `shouldExcludeByDuration` → 文件存在检查 → `video_download_enabled == 'on'` → `enqueueAudio`；不检查 duration_part/multiP/size。
4. **`DownloadDanmakuAction`**（`DownloadDanmakuAction.php:55-68`）：`shouldExcludeByFavTime` → `shouldExcludeByVideo`；不检查 name/size/duration。
5. **`UpdateNoPartsValidVideo`**（`UpdateNoPartsValidVideo.php:41-70`）：仅 `shouldExcludeByFavForMultiFav`（收藏夹全部被 `fav_exclude` 排除才跳过）；默认 24h Redis 缓存 `update-no-parts-valid-video:{video_id}`；`--force` 只跳过缓存，仍会走 fav 排除判断。

#### 1.4.4 Go 重构修复决策（已确认）

> 以上为 PHP 现状审计；Go 重构按用户确认的“修复”决策执行以下差异（不得再声称与 PHP 行为完全一致，需在 Go 变更说明中列明）：

1. **`120min` 分支补齐**：`duration_video_exclude` 与 `duration_video_part_exclude` 的 `type='120min'` 均按 `duration > 7200` 秒排除；其余 `off/30min/60min/custom` 语义保持不变。
2. **`size_exclude.custom_size` 单位修复**：按前端提示语义改为 **MB** 乘数（`size > custom_size * 1024 * 1024`），不再按 GB；并将 `size_exclude` 接入下载过滤链（当前源码只有判定函数、无调用点）。Go 在下载前/文件信息可得时执行；若拿不到大小则记录日志并按未命中处理（不得静默误排除）。
3. **`name_exclude` 提前到入队前**：`CheckVideoPartFileToDownloadAction`（Go 对应下载检查/入队流程）在 `video_download_enabled` 判断前检查 `shouldExcludeByName(video.title)`，命中则不写入 `download_queue`；`DownloadVideoPartFileAction` 执行期检查继续保留作为兜底。
4. **其余过滤保持**：`fav_exclude`/`fav_time_exclude` 仍在入队前检查；`multi_partition_download_enabled` 仍只在执行期对 `page > 1` 生效；`human_readable_name_enabled` 仍只控制定时 Emby 任务。`DownloadFilterService` 其他 match/正则/Schema 不变。
5. 源码现状保留说明：`DownloadFilterService.php:45-62` 仍按 GB、`104-146` 无 `120min`、`CheckVideoPartFileToDownloadAction.php` 不调用 name/size——这是 PHP 事实；Go 按上述决策修复。

---

## 2. 4.25 TB 媒体与 13.28 GB 图片物理路径规范

### 2.1 存储根与目录（与 `/app/storage/app/public` 对齐）

生产容器路径来自 `entrypoint.sh` 与配置：
- `storage_path('app/public')` = `/app/storage/app/public`（`docker-compose.yml` 通常将宿主 `./data` 挂到 `/data` 或 `/app/storage/app/public`，路径以容器内为准）。
- 预创建目录（`entrypoint.sh:4-38`）：
  - `/app/storage/app/public/videos`
  - `/app/storage/app/public/medias`
  - `/app/storage/app/public/images`
  - `/app/storage/app/public/emotes`
  - `/app/storage/app/public/comments`
  - `/app/storage/app/public/danmaku`
- 另有运行时目录：`/app/storage/app/public/avatars`（`CommentImageService` 写入时创建，entrypoint 未预创建）、`/app/storage/app/cookie.txt`（下载时写入 Netscape Cookie，非 public）。
- URL 映射：`filesystems.disks.public` 根为 `storage/app/public`，`url = env('APP_URL').'/storage'`（`config/filesystems.php:39-45`）；子路径部署时 `ApplyBasePathMiddleware` 会把 `local`/`public` 盘 URL 覆盖为 `"{base}/storage"`（见 `api_contract.md` §1.1）。DB 中 `*_download_path`/`cover.path`/`danmaku_files.path` 均存**相对 `storage/app/public`** 的路径（无前导 `/`，无反斜杠），显示层用 `Storage::url()`（`/storage/...` 或 `{base}/storage/...`）。
- `get_relative_path($absolutePath)`（`Helper.php:107-120`）：若以 `storage_path('app/public')` 开头 → `Str::after($absolutePath, storage_path('app/public/'))`；若以 `public_path()` 开头 → `Str::after($absolutePath, public_path())`；否则原样返回。
- `Storage::disk('public')->path($relative)` 把相对路径还原为 `storage/app/public/{relative}`。

### 2.2 视频、移动端副本、哈希与音频

目录：`storage/app/public/videos`（`DownloadVideoService::$downloadFolder='videos'`，`DownloadVideoService.php:15`）。

| 文件类型 | 命名公式（绝对路径） | 存库相对路径 | 说明 |
| --- | --- | --- | --- |
| 新版下载路径（按 cid） | `videos/{video_id}.part{cid}.mp4` | `videos/{video_id}.part{cid}.mp4` | `buildVideoPartFilePath($part)` = `getDownloadPath($video_id,$cid)`；当 `cid===1` 退化为 `videos/{video_id}.mp4` |
| 旧版/按 page 路径 | `videos/{video_id}.mp4`（page=1）或 `videos/{video_id}.part{page}.mp4` | 同上 | `getOldDownloadPath($id,$part)`；`CheckVideoPartFileToDownloadAction` 用 currentIndex |
| 哈希 | `{savePath}.hash` | 不入库（同目录侧车） | 内容为 `sha256` 原图/视频文件（`hash_file('sha256')`）文本；下载完成写；有效文件判定要求 mp4 与 `.hash` 同时存在（`getVideoPartValidFilePath`） |
| 移动端转码 | 源文件 `preg_replace('/\.(\w+)$/', '_mobile.mp4', $sourcePath)` | `video_parts.mobile_download_path` = `get_relative_path(target)` | 如 `videos/123.part12345_mobile.mp4`；`SyncMobileVideos` 直接写 `$mobilePath`（已是相对路径）；`VideoPart::getMobileUrlAttribute()` 只有文件存在时才返回 URL |
| 音频 | `videos/au{sid}.mp3`（`DownloadAudioPartFileAction::buildAudioFilePath`） | `video_parts` 无；`audio_parts.audio_download_path = videos/au{sid}.mp3` | `sid = (int)$video->id`；下载 `bestaudio/best`；`audio_downloaded_at` = filectime；`audio_downloaded_num=1` |
| 临时 cookie 文件 | `/app/storage/app/cookie.txt` | 不入库 | `DownloadVideoPartFileAction`/`DownloadAudioPartFileAction` 在 `ignore_cookies=false` 时写入 `settings.cookies_content` 原文；多个下载并发写同一文件存在竞争（现有行为） |

**查找顺序（`getVideoPartValidFilePath`）**：
1. `videos/{video_id}.mp4` + `.hash`（part=1 规则；即 `getDownloadPath(id, page)`，若 page=1 返回 `{id}.mp4`）；
2. `videos/{video_id}.part{page}.mp4` + `.hash`（若 page!=1）；
3. `videos/{video_id}.part{cid}.mp4` + `.hash`。
任一命中返回绝对路径，否则 null。注意 `getDownloadPath($id,$part)` 参数名是 part，但第二处传入 `$videoPart->page`，第三处传入 `$videoPart->cid`。

**具体演算（`bvid=BV1xx`，`video_id=123`，`cid=12345`，`page=1`）**：
- 磁盘绝对路径（容器）：`/app/storage/app/public/videos/123.part12345.mp4`
- DB `video_parts.video_download_path`：`videos/123.part12345.mp4`（相对 `storage/app/public`）
- 哈希文件：`/app/storage/app/public/videos/123.part12345.mp4.hash`
- 旧 page=1 命中路径（若存在）：`/app/storage/app/public/videos/123.mp4` + `123.mp4.hash`
- 移动端转码目标：`/app/storage/app/public/videos/123.part12345_mobile.mp4`；DB `mobile_download_path='videos/123.part12345_mobile.mp4'`
- 若该视频是音频（`type=12`, `sid=123`）：`/app/storage/app/public/videos/au123.mp3`；`audio_parts.audio_download_path='videos/au123.mp3'`

### 2.3 封面、封面多态与图片（`images/`）

**基础图片下载（`DownloadImageService`）**：
- 下载 URL 内容用 cURL：`CURLOPT_FOLLOWLOCATION=true`、`MAXREDIRS=5`、`TIMEOUT=30`、`CONNECTTIMEOUT=10`、`SSL_VERIFYPEER=false`、`SSL_VERIFYHOST=false`、UA `Mozilla/5.0 (compatible; ImageDownloader/1.0)`、`Accept: image/*,*/*;q=0.8`、`Accept-Language: zh-CN,zh;q=0.9,en;q=0.8`；要求 HTTP 200；失败抛异常（`DownloadImageService.php:9-99`）。
- 已有 `.hash` 文件且 `sha256` 与当前文件一致 → 跳过重复下载；否则写入 `{savePath}` 和 `{savePath}.hash`（文件 sha256 文本），并 `Cache::increment('stat_images_size', filesize)`。
- `getImagesDirIfNotExistCreate()` = `storage/app/public/images`（不存在 `mkdir($dir, 0644)`）；`getImageLocalPath($url)` = `{imagesDir}/{convertToFilename($url)}`。
- `convertToFilename($url)`（`DownloadImageService.php:101-115`）：
  - `explode('/',$url)` 取最后一段；为空则 `base64_encode($url).'.jpg'`；
  - `preg_replace('/[^a-zA-Z90-9](?!(jpg|png|gif|svg|webp))/', '', $filename)`（精确正则；移除不被图片扩展名负向前瞻保护的字符）。
  - 实际例子：`https://i0.hdslb.com/bfs/archive/abc.jpg` → `abc.jpg`。

**封面（`CoverService::downloadCover($url,$type,$model)`，`CoverService.php:30-100`）**：
1. `originalFilename = convertToFilename($url)`；`baseFilename = pathinfo(originalFilename, PATHINFO_FILENAME)`；
2. 查重：`Cover::whereIn('filename', [$originalFilename, $baseFilename.'.webp'])->first()`（**不查 avif**）；命中则跳过下载/转换直接复用该 `Cover`；
3. 未命中：
   - `localPath = getImageLocalPath($url)` → `storage/app/public/images/{originalFilename}`；
   - 不存在则 `downloadImage($url,$localPath)`；
   - `finalPath = optimizeImage($localPath)`（quality 默认 80；jpeg/png 非 APNG 会生成同目录 `{base}.webp`；gif/webp/APNG 返回原路径）；
   - `finalFilename = basename(finalPath)`；`getImageInfo($finalPath)`：`getimagesize` → `width/height/mime_type`（默认 `image/jpeg`），`size=filesize`；
   - `Cover::firstOrCreate(['filename'=>$finalFilename], ['url'=>$url,'type'=>$type,'path'=>get_relative_path($finalPath),'mime_type'=>...,'size'=>...,'width'=>...,'height'=>...])`；唯一约束冲突 `23000` 时重查 `Cover::where('filename',$finalFilename)->firstOrFail()`；
4. `Coverables::updateOrCreate(['coverable_id'=>$model->id,'coverable_type'=>get_class($model)], ['cover_id'=>$cover->id])`；
5. `event(new CoverImageStored($cover))`。

**`covers` 字段与路径公式**：
- `covers.filename` 唯一；`covers.path` = 相对 `storage/app/public` 的最终路径：
  - jpeg/png 成功转换：`images/{originalBase}.webp`；原图仍保留在 `images/{originalFilename}`。
  - gif/webp/APNG：`images/{originalFilename}`（不转换）。
- `covers.url` = 原始远端 URL；`type` = 调用方传入；`image_url` append = `Storage::url(path)`（`Cover.php:50-53`）。
- `coverables`：唯一 `(coverable_id, coverable_type)`；`coverable_type = get_class($model)` → `App\Models\Video` / `App\Models\FavoriteList` / `App\Models\Subscription` / `App\Models\Upper`；多态关联可共享同一个 `Cover`（按 filename 查重）；更新对象封面时 `coverables` 改指向新 cover，旧 `covers` 行不自动删除。
- `LocalImagePrioritizerTrait::toArray`：当 `coverImage` 已加载且非空时，把模型上的 `cover/face/avatar/pic` 字段替换为 `Storage::url(localCover.path)`，并 `unset($array['coverImage'])`。
- 封面下载 Job：`DownloadCoverImageJob`（`default` 队列，`$tries=3`，`$backoff=[60,300,600]`）：空 URL return；`downloadCover()`；成功后 `Redis::setnx('video_list:rebuild_scheduled',1)`，失败则 return；成功 `expire(10)`，再 `RebuildVideosCacheJob::dispatch()->delay(2s)->onQueue('fast')`（`DownloadCoverImageJob.php:39-70`）。`RebuildVideosCacheJob` 更新 `video_list:v2` 并用 `SCAN` 删除 `fav_videos:*`/`sub_videos:*`，`finally` 删除 debounce key（`RebuildVideosCacheJob.php:23-48`）。
- 触发封面下载的监听器：
  - `FavoriteImageDownload`：收藏夹封面变化 → `type='favorite'`；
  - `SubscriptionImageDownload`：订阅封面变化 → `type='subscription'`；
  - `VideoImageDownload`：视频封面变化且 `newVideo['invalid']` 为假 → `type='video'`；
  - `UpperService::saveUpperInfo`：非注销 UP → `type='avatar'`；
  - `ScanCoverImage`：`--target=favorite|subscription|video|upper`，分别 type `favorite`/`avatar`（up）/`video`（非 up）/`video`/`avatar`。
  - 所有监听器先 `isCoverable($url,$model)`（只查 `coverables` 是否已有该对象关联，**不比较 URL**），有则跳过。

### 2.4 评论附图、头像、表情包（`comments/`、`avatars/`、`emotes/`）

源：`app/Services/CommentImageService.php`、`app/Services/Comment/EmoteResolver.php`、`app/Traits/ImageOptimizerTrait.php`。

**`downloadAndSave($url,$folder)`**（`CommentImageService.php:100-166`）：
1. B 站表情/garb 图 `.png` → 尝试 `.webp`：若 URL 含 `.hdslb.com/bfs/emote/` 或 `.hdslb.com/bfs/garb/` 且以 `.png` 结尾，`targetUrl = substr($url,0,-4).'.webp'`；若 webp 下载失败回退原 URL；
2. `Http::withHeaders(['Referer'=>'https://www.bilibili.com/','User-Agent'=>'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36'])->get($targetUrl)`；失败记 warning 返回 null；成功 `content = body()`；
3. 真实扩展名：默认 `jpg`；Content-Type 含 `image/webp`→`webp`，含 `image/gif`→`gif`，含 `image/png`→`png`（已移除 avif 探测）；
4. 原图文件名 `rawFilename = md5($url).'.'.$extension`；路径 `{folder}/{rawFilename}` → `Storage::disk('public')->put($path,$content)`（即 `storage/app/public/{folder}/...`）；`Cache::increment('stat_images_size', strlen($content))`；
5. `optimizeImage(Storage::disk('public')->path($path))`；返回 `{webp: basename(optimizedFullPath), raw: rawFilename}`。jpeg/png 非 APNG 会生成同目录 `{md5}.webp`；gif/webp/APNG 返回原文件（webp 值等于 rawFilename）。

**三类业务映射**：

| 类型 | 目录 | 存库 / 输出值 | 说明 |
| --- | --- | --- | --- |
| 评论配图 `processPictures(array $urls)` | `comments/` | 每条成功返回 `{webp:'/storage/comments/{webpFile}', raw:'/storage/comments/{rawFile}'}`，失败项被丢弃（不保留远链） | `comments.pictures` JSON 数组；原图与 `.webp` 同目录并存 |
| 评论用户头像 `processAvatar($url)` | `avatars/` | 返回单一字符串 `'/storage/avatars/{webpFile}'`；失败返回原 URL | 新版写入 `comment_users.avatar`；`comments.avatar` 对 `mid>0` 置空（权威在 `comment_users`），`mid=0` 异常行保留兜底原值 |
| 表情包 `processEmotes(array $text=>$url)` | `emotes/` | 返回映射 `{text: {webp:'/storage/emotes/{webpFile}', raw:'/storage/emotes/{rawFile}'}}`；失败保留原 URL 字符串 | `Emote::firstOrCreate(['url_hash'=>md5($url)], ['filename'=>$paths['webp'],'text'=>$text])`；`emotes.filename` 存 **basename**（成功通常 `{md5}.webp`；动图可能 `{md5}.gif`）；命中缓存时 `processEmotes` 仍按 `base.webp` 构造 webp 路径（`EmoteResolver::toDualPaths` 已修正非 webp 情况，注意旧逻辑差异） |

**去重/压缩规则（与写入相连）**：
- `Emote` 以 `url_hash=md5(url)` 唯一；`text` 索引；DB 拆分激活时落 `comments.sqlite.emotes`。
- `DownloadCommentsAction` 中若当前评论所有 `emotes` 值的 `webp` 都存在（`is_array($v) && isset($v['webp'])`），则压缩为 `array_values(array_keys($emotes))` 存入 `comments.emotes`（如 `["[doge]"]`）；否则保留完整映射（`{text:{webp,raw}}`）以便展示；`Comment::toArray` + `EmoteResolver` 读取时把 key 列表展开为 `{text:{webp,raw}}`（详见 03）。
- `CommentImageService::processEmotes` 若已有 `Emote` 记录：`$base = pathinfo($cached->filename, PATHINFO_FILENAME)`；返回 `webp='/storage/emotes/{base}.webp'`、`raw='/storage/emotes/{cached->filename}'`；若动图 filename 为 `.gif`，会指向不存在的 `{base}.webp`（旧缓存分支缺陷，读取侧 `EmoteResolver` 已处理）。新下载走 `downloadAndSave`，`filename` 存实际优化后 basename。

**封面 vs 评论图片目录注意**：
- 封面（视频/收藏夹/订阅/UP）统一在 `images/`，由 `CoverService` 的 `getImageLocalPath` 决定；评论图/头像/表情包分别落 `comments/`、`avatars/`、`emotes/`。
- `OptimizeImagesJob` 的 cover 分支默认把封面路径更新为 `images/{basename}`；若原 `cover.path` 在其它目录，会迁到 `images/`（`OptimizeImagesJob.php:113-144`）。评论分支对已有 `/storage/...` 字符串升级为双路径对象，不移动文件。
- `CalculateSystemStats` 的 `stat_images_size` 仅统计 `images` 目录（见 04），`emotes`/`comments`/`avatars` 目录大小不会计入该缓存；`DownloadImageService`/`CommentImageService` 会增量累加 `stat_images_size`，但当 `app:calculate-system-stats` 以 `images` 目录 `du -sb` 全量覆盖后不再包含这些目录（现有统计口径问题）。

**具体例子**：
- 评论图 URL `https://i0.hdslb.com/bfs/new_dyn/abc.png`：
  - 原图 `/app/storage/app/public/comments/{md5(url)}.png`
  - WebP `/app/storage/app/public/comments/{md5(url)}.webp`
  - `comments.pictures` 项 `{"webp":"/storage/comments/{md5}.webp","raw":"/storage/comments/{md5}.png"}`
- 头像 URL `https://i0.hdslb.com/bfs/face/abc.jpg`：
  - 原图 `/app/storage/app/public/avatars/{md5(url)}.jpg`
  - WebP `/app/storage/app/public/avatars/{md5(url)}.webp`
  - `comment_users.avatar = "/storage/avatars/{md5}.webp"`
- 表情包 text `[doge]` URL `https://i0.hdslb.com/bfs/emote/xxx.png`：先尝试 `xxx.webp`；落到 `emotes/{md5}.webp`（若 webp 成功，raw 也 md5.webp；若回退 png，则 md5.png + md5.webp）；`emotes.filename='{md5}.webp'`；`comments.emotes` 全本地化后存 `["[doge]"]`。

### 2.5 弹幕文件（`danmaku/`）

- 默认根目录 `storage/app/public/danmaku`（`config/danmaku.php:19`；可用 `DANMAKU_PATH` 覆盖，建议绝对路径）；文件 `{cid}.json.gz`（`DanmakuFileStore::filePath()`）。
- `danmaku_files.path` 存相对 `storage/app/public` 的 `danmaku/{cid}.json.gz`（若 `DANMAKU_PATH` 不在 public 下，则 `relativePath()` 返回绝对路径原样，见 `DanmakuFileStore.php:280-288`）。
- 具体：`cid=12345` → `/app/storage/app/public/danmaku/12345.json.gz`；`danmaku_files.path='danmaku/12345.json.gz'`。
- 详细读写/压缩/去重见 `03_comments_danmaku.md`。

### 2.6 Emby 可读目录（硬链接，无 NFO）

源：`app/Services/HumanReadableNameService.php:9-307`、`app/Console/Commands/MakeHumanReadableNames.php`、`config/app.php:130-131`、`routes/console.php:104-116`、`app/Http/Controllers/SystemController.php:231-232`。

**配置与触发**：
- `HUMAN_READABLE_DIR`（默认 `storage/app/public/medias`；`config/app.php:131`）。
- 命令 `app:make-human-readable-names`；运维工具箱 `make-readable` 同步调用；定时任务 `human_readable_names`（`ScheduleConfigService` 默认 daily 06:00，受 `human_readable_name_enabled == 'on'` 与 `scheduled_tasks` 闸门双重控制；`withoutOverlapping()`）。
- **`human_readable_name_enabled='off'` 时仅定时任务不跑**；命令行/运维按钮仍可手动执行（命令本身不检查该设置）。

**执行流程**：
1. `prepareDirectories()`：
   - `$humanReadableDir` 不存在 → 抛 `Exception('Human readable directory not found, path:'.$this->humanReadableDir)`；
   - `scandir` 根目录，对所有子目录递归 `deleteDirectory()`（删除其中所有文件与子目录）；**根目录下的普通文件不处理**；根目录本身保留。即每次全量重建 Emby 目录树（先清空所有一级子目录）。
2. `processVideos()`：`Video::query()->get()`（SoftDeletes 过滤软删）；跳过 `video_downloaded_num == 0`。
3. `processVideo(Video $video)`：
   - `$parts = VideoPart::where('video_id',$video->id)->get()`；
   - `$videoType = count($parts) == 1 ? 'movies' : 'tvs'`；
   - `$sanitizedName = sanitizeFileName($video['title'])`；
   - `$favoriteNames = $video->favorite()->pluck('title')->toArray()`；`$subscriptionNames = $video->subscriptions()->pluck('name')->toArray()`；`array_unique(array_merge(...))`；
   - 对每个名称（收藏夹/订阅）：
     - `sanitizedFavoriteName = sanitizeFileName($name)`；
     - `movies`：`processMovie($video,$parts->first(),$sanitizedName,$sanitizedFavoriteName)`；
     - `tvs`：`processTvSeries(...)`。
4. `processMovie()`：
   - `$videoPath = downloadVideoService->getVideoPartValidFilePath($part)`；若 `!is_file($videoPath)` 直接 return（`null` 也会被 `is_file` 视为 false）；
   - `createVideoLink($videoPath,$fav,$sanitizedName,$sanitizedName.'.mp4')`；
   - `createCoverLink($video,$fav,$sanitizedName,$sanitizedName.'.jpg')`。
5. `processTvSeries()`：
   - 遍历每个 part；`getVideoPartValidFilePath`；文件不存在 continue；
   - `$episodeName = trim(formatEpisodeName($part->part ?? '', $part->page))` = `part` 字符串 + `' S00E'` + `str_pad($page,2,'0',STR_PAD_LEFT)`（若 `part` 为空则结果为 `' S00E01'` 经 trim → `'S00E01'`? 实际 `formatEpisodeName('',1)` 返回 `' S00E01'`，trim 后 `'S00E01'`）；
   - `createVideoLink($videoPath,$fav,$sanitizedName,$episodeName.'.mp4')`；
   - `createCoverLink($video,$fav,$sanitizedName,$episodeName.'.jpg')`；
   - 每个 part 都建同名 `.jpg` 封面硬链接；若 `successCount >= 1` 最后再建 `$sanitizedName.'.jpg'` 作为剧集总封面。
6. `buildTargetPath($fav,$series,$fileName)`：`{humanReadableDir}/{sanitizedFav}/{seriesName}/{fileName}`；自动 `mkdir(dirname,0777,true)`。
7. `createVideoLink`：
   - 原画：若目标存在先 `unlink`；`createLink($sourcePath,$targetPath)`（`link()` 硬链接；失败/异常回退 `exec("ln {escaped source} {escaped target}")`；不检查输出、不抛异常，错误只记 `Log::error('createLink error...')`）；
   - 移动端：`$mobileSourcePath = str_replace('.mp4','_mobile.mp4',$sourcePath)`；仅在 `is_file($mobileSourcePath)` 时，`$mobileFileName = str_replace('.mp4',' - Mobile.mp4',$fileName)`，目标 `{fav}/{series}/{MobileFileName}`，存在先删，再 `createLink`；记录 `Created mobile link`。
8. `createCoverLink`：
   - `$coverPath = storage_path('app/public/'.$video->cover_info->path)`；若 `!is_file($coverPath)` return；
   - 目标存在先删；`createLink($coverPath,$targetPath)`。
   - 注意：`cover_info` 若为 null，会在 PHP 侧产生访问 null 属性错误（未做判空）；无封面模型时可能报错。
9. `sanitizeFileName($name)`（精确）：
   - 非法字符数组：`['/', '\\', ':', '*', '?', '"', '<', '>', '|', "\0", '#', '%', '&', '{', '}', '`', '$', '!', '@', '+', '=']`，全部替换为空格；
   - `preg_replace('/[\x00-\x1F\x7F]/','',$name)` 移除控制字符；
   - `preg_replace('/\s+/',' ',$name)` 合并空白；`trim`；
   - `if (strlen($name) > 80) { $name = mb_substr($name, 0, 80); }`（按字节数判断 >80，再按字符截 80）；
   - 空则 `'untitled'`。
10. `formatEpisodeName($seriesName,int $episode)`：`$seriesName . ' S00E' . str_pad($episode, 2, '0', STR_PAD_LEFT)`。
11. **没有 NFO 文件生成**：全局源码没有 `.nfo` 写入/模板；Emby 只依赖目录名、文件名、`.jpg` 封面与 `- Mobile` 后缀区分版本。
12. **没有符号链接**：注释提到“硬链接或符号链接”，实际 `createLink` 只调用 `link()`/`ln`（无 `-s`）；跨文件系统 `link()` 失败时 `ln` 也会失败，目录树为空（不会自动复制）。

**Emby 目录示例（`bvid=BV1xx`, `video_id=123`, `cid=12345`, `page=1`）**：
- 假设视频标题 `测试视频`，所属收藏夹标题 `我的收藏`，仅 1 个分 P → `movies`：
  - `/app/storage/app/public/medias/我的收藏/测试视频/测试视频.mp4`（硬链接到 `videos/123.part12345.mp4`）
  - `/app/storage/app/public/medias/我的收藏/测试视频/测试视频.jpg`（硬链接到 `images/{cover}.webp` 或原图）
  - 若移动端副本存在：`/app/storage/app/public/medias/我的收藏/测试视频/测试视频 - Mobile.mp4`（硬链接到 `videos/123.part12345_mobile.mp4`）
- 若为 2 个分 P（如 part 分别为 `第一集`/`第二集`，page 1/2）→ `tvs`：
  - `.../我的收藏/测试视频/第一集 S00E01.mp4`、`第一集 S00E01.jpg`
  - `.../我的收藏/测试视频/第二集 S00E02.mp4`、`第二集 S00E02.jpg`
  - `.../我的收藏/测试视频/测试视频.jpg`（总封面）
  - 移动端：`第一集 S00E01 - Mobile.mp4` 等。
- 若同一视频同时属于多个收藏夹/订阅，会为每个名称各生成一棵目录树（硬链接共享物理数据块）；同一收藏夹内重名标题会互相覆盖（先删后建）。

---

## 3. FFmpeg 混流、Intel QSV 与图片 WebP 规范

### 3.1 转码配置（`transcode_video_enabled` / `transcode_config`）

默认值（`SettingsController.php:25,74-78`）：
```json
{
  "hwaccel": "auto",
  "quality": 26,
  "preset": "veryfast"
}
```
保存校验（`SettingsController.php:197-201`）：
- `transcode_video_enabled`: `required|string|in:on,off`，默认 `'off'`；
- `transcode_config.hwaccel`: `nullable|string|in:auto,cpu,cuda,qsv`；
- `transcode_config.quality`: `nullable|integer|min:0|max:51`；
- `transcode_config.preset`: `nullable|string|in:ultrafast,veryfast,faster,fast,medium,slow,p1,p2,p3,p4,p5,p6,p7`。

**开关读取**：
- `TranscodeVideoJob::handle()`：`settings.transcode_video_enabled ?? 'off'`，严格 `!== 'on'` → 日志并 return；`TranscodeAllVideos::handle()` 同样先检查该开关。
- `DownloadVideoPartFileAction` 在下载成功后无条件 `dispatch(new TranscodeVideoJob($videoPart))`；Job 内部再按开关决定是否跳过（所以关闭时任务仍入队但立即跳过）。

**模式（`mode`）**：
- `TranscodeAllVideos` 签名 `--hwaccel=cpu`（默认值就是 `cpu`），代码 `$mode = strtolower($this->option('hwaccel') ?: 'auto');`；由于默认值非空，实际上**默认调用永远走 `cpu`**，不会读取 `transcode_config.hwaccel`；只有显式 `--hwaccel=auto` 时才读取配置：
  - 读 `transcode_config.hwaccel`（默认 `auto`）；
  - 若为 `auto` → `detectMode()`：`file_exists('/dev/nvidia0')` → `nvenc`；`is_dir('/dev/dri')` → `qsv`；否则 `cpu`；
  - 否则使用配置值（`cpu/qsv/nvenc`；若配置 `cuda`，后续合法性校验 `in: cpu,qsv,nvenc` 会报错返回）。
- `DownloadVideoPartFileAction` 新建 `TranscodeVideoJob($videoPart)`，第二参数默认 `'cpu'`；因此下载后自动转码默认永远是 CPU。
- 测试/约定：`TranscodeConfigTest` 验证 `buildCommand` 用 `transcode_config.quality/preset`，默认 `libx264 -crf 26 -preset veryfast`。

### 3.2 FFmpeg 命令精确模板

`TranscodeVideoJob::buildCommand($source,$target)`（`TranscodeVideoJob.php:97-162`）：
- 公共片段：
  - `-c:a aac -b:a 128k`
  - `-movflags +faststart`
- `cfg = (array) SettingsService::get(transcode_config)`；`quality = (int)($cfg['quality'] ?? 26)`；`preset = (string)($cfg['preset'] ?? 'veryfast')`；
- 三个分支（所有 `%s` 均 `escapeshellarg()`）：

| mode | 额外规则 | 完整命令模板 |
| --- | --- | --- |
| `nvenc` | `$nvencPreset = preg_match('/^p[1-7]$/', $preset) ? $preset : 'p4'` | `ffmpeg -y -hwaccel cuda -i {source} -c:v h264_nvenc -preset {nvencPreset} -cq {quality} -c:a aac -b:a 128k -movflags +faststart {target}` |
| `qsv` | `$x264Presets=['ultrafast','veryfast','faster','fast','medium','slow']; $qsvPreset=in_array($preset,$x264Presets,true)?$preset:'veryfast'` | `ffmpeg -y -hwaccel qsv -i {source} -c:v h264_qsv -global_quality {quality} -preset {qsvPreset} -c:a aac -b:a 128k -movflags +faststart {target}` |
| `cpu`/default | 同上 `x264Presets`；`$cpuPreset=in_array($preset,$x264Presets,true)?$preset:'veryfast'` | `ffmpeg -y -i {source} -c:v libx264 -crf {quality} -preset {cpuPreset} -c:a aac -b:a 128k -movflags +faststart {target}` |

注意：
- QSV 命令同时带 `-hwaccel qsv`（解码）与 `-c:v h264_qsv`（编码），使用 `-global_quality` 而非 `-crf`；**没有 `-init_hw_device`/`-hwaccel_output_format` 等额外参数**；要求容器映射 `/dev/dri`（`TranscodeAllVideos.php:60-62` 提示）。
- NVENC 不是完整参数集，只精确上述模板。
- `preset` 对 QSV/CPU 只接受 6 个 x264 预设字符串（`ultrafast,veryfast,faster,fast,medium,slow`），其余（含 `p1..p7`）回落 `veryfast`；NVENC 仅接受 `p1..p7`，其余回落 `p4`。
- `target` 由 `preg_replace('/\.(\w+)$/', '_mobile.mp4', $sourcePath)` 生成（源文件扩展名替换）；源 `video_download_path` 不存在时直接 warning return；`mobile_download_path` 已存在且文件存在时 return（不重复转码）。

**执行与锁**：
- `TranscodeVideoJob`：`transcode` 队列；`$timeout=3600`；构造函数 `mode='cpu'`；
- Redis 锁 `locking:transcode:{cid}`：`redis()->set($lockKey,1,['NX','EX'=>3600])`；抢不到 return；`finally` `del`；
- `exec($command.' 2>&1',$output,$resultCode)`；`$resultCode !== 0` → `Log::error('[视频转码] 视频转码失败',['output'=>$output])` 并 return（**不抛异常、不重试**）；成功写 `mobile_download_path = get_relative_path($targetPath)` 并 `save()`；无临时文件清理逻辑；`ffmpeg -y` 覆盖目标，失败可能留下半成品 `_mobile.mp4`（源码未 unlink）。
- 没有 `--force` 时 `TranscodeAllVideos` 只选 `mobile_download_path IS NULL` 的已下载分 P；`--force` 不加此条件（但 Job 内部若 `mobile_download_path` 文件存在仍会 return，需先删记录/文件才能真重转）。
- `SyncMobileVideos`：扫描 `video_download_path NOT NULL && mobile_download_path NULL`；用同一 `preg_replace('/\.(\w+)$/', '_mobile.mp4', $sourcePath)` 推算；文件存在则 `$part->mobile_download_path = $mobilePath; saveQuietly()`；不做转码。
- `ScanVideoFile` → `ScanCheckVideoLocalFileJob($partId,$download)` → `CheckVideoPartFileToDownloadAction::execute($part,$download)`。

### 3.3 图片 WebP 参数（`ImageOptimizerTrait::optimizeImage`）

源：`app/Traits/ImageOptimizerTrait.php:17-81`。
- 入口：`optimizeImage(string $sourcePath, int $quality = 80): string`；
- 若文件不存在 / `getimagesize` 失败 → 返回原路径；
- MIME 为 `image/gif` 或 `image/webp` → 直接返回原路径（动图/高效格式跳过）；
- MIME 为 `image/png` 且文件前 1024 字节包含 `acTL`（APNG 动画特征）→ 返回原路径；
- 只处理 `image/jpeg`/`image/jpg`（`imagecreatefromjpeg`）与 `image/png`（`imagecreatefrompng`；`imagepalettetotruecolor` + `imagealphablending(true)` + `imagesavealpha(true)`）；
- 若 `function_exists('imagewebp')`：目标 `{dirname}/{filename}.webp`；`imagewebp($image,$webpPath,$quality)`（默认 80，未做无损优化；`quality` 参数只在调用处默认 80，`CoverService` 无覆盖）；
- 成功后 `clearstatcache(true,$webpPath)`；`filesize($webpPath) > 0` 才返回 `$webpPath`；若 0 字节/失败则 `@unlink($webpPath)` 返回原图；
- 异常捕获 `Log::error("[图片优化] 图片优化失败: ...")` 返回原图；不使用 AVIF（注释提到 avif，代码已移除）。
- 所有封面/评论图/表情包均复用此 trait；`CommentImageService::downloadAndSave` 已先选 B 站 `.webp` 时返回 webp 原路径，`optimizeImage` 对 `image/webp` 直接跳过（不会二次转码）。

### 3.4 临时文件、去重与幂等

- 视频下载：有效文件需 `.mp4` + `.hash`；`getVideoPartValidFilePath` 多处兼容旧路径；下载前先查文件，存在则只回填数据库不重新下载。
- 图片下载：`.hash` 校验 sha256 一致则跳过；封面 `Cover` 按 filename 去重（原文件名或 `{base}.webp`），且 `Coverables` 按 `(coverable_id,coverable_type)` 幂等；`Emote` 按 `url_hash=md5(url)` 唯一。
- 转码：Redis 锁防并发；已存在 `mobile_download_path` 且文件存在则跳过；无临时文件清理；`ffmpeg -y` 覆盖。
- Emby：每次全量重建目录树（删除所有一级子目录），硬链接目标存在先删；无 NFO；视频标题/收藏夹名经 `sanitizeFileName` 处理，最多 80 字符，空为 `untitled`。

---

## 4. Go 重构存储兼容要点

1. **路径零变更**：`videos/{video_id}.part{cid}.mp4`、`videos/{id}.mp4`（cid=1 或旧 page=1）、`videos/{id}.part{page}.mp4`、`videos/au{sid}.mp3`、`videos/{...}_mobile.mp4`、`images/{filename}`、`comments/{md5}.{ext}`、`avatars/{md5}.{ext}`、`emotes/{md5}.{ext}`、`danmaku/{cid}.json.gz`、`medias/{fav}/{title}/...` 必须与原路径一致；DB 存相对路径（`videos/...` 等），不是 `/storage/...` 绝对 URL（`audio_download_path` 也存相对路径；`CommentImageService` 写入的是 `/storage/...` 形式的评论图/头像/表情字段，这是字段值差异，需按字段原样保留）。
2. **4.25TB/13.28GB 兼容**：`getVideoPartValidFilePath` 的 page/cid 双路径探测、`videos` 中旧 `.mp4` 无 `.hash` 文件是否视为有效（当前要求 `.hash` 同时存在）必须照搬；不要批量重命名已有文件。
3. **转码默认 CPU 是现网事实**：`DownloadVideoPartFileAction` 默认 `TranscodeVideoJob` mode=cpu；`TranscodeAllVideos` 默认 `--hwaccel=cpu`；**Go 决策（已确认保持原样）**：不擅自改为读取 `transcode_config.hwaccel`，仅显式 `--hwaccel=auto` 才读配置/探测；若未来要改必须列为行为变更。
4. **QSV 探测仅 `is_dir('/dev/dri')` + `h264_qsv`**：没有校验 ffmpeg 是否支持 QSV；失败只 log return，不重试不报错。Go 实现应保留命令模板与失败不重试语义（或加显式告警上线确认）。
5. **过滤规则 Go 修复（已确认）**：`size_exclude` 接入过滤链且 `custom_size` 按 MB；`duration_video_exclude`/`duration_video_part_exclude` 补齐 `120min > 7200s`；`name_exclude` 提前到入队前检查（保留执行期兜底）；`fav_exclude`/`fav_time_exclude` 在入队阶段检查；具体见 §1.4.4。
6. **Emby 无 NFO/无软链接**：Go 必须生成同样的硬链接树；NFO 如需新增属于新功能，不得误认为兼容要求。`cover_info` 为空可能让 PHP 原实现报错，Go 应安全跳过（建议行为变更记录）。
7. **`CalculateSystemStats` 统计口径**：`stat_images_size` 只扫 `images` 目录（不含 `comments`/`avatars`/`emotes`），而下载路径按文件增量累加到 `stat_images_size`；Go 需决定保留现状还是修正并记录。`stat_videos_size` 只扫 `videos` 目录（`du -sb` 不含 `medias` 硬链接树，硬链接同 inode 本就不应重复计）。
8. **`DanmakuFileStore` 路径**：若 `DANMAKU_PATH` 不在 `storage/app/public` 下，`danmaku_files.path` 保存绝对路径（`relativePath` 原样返回）；Go 读取时需同时兼容相对与绝对 path。
