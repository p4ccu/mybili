# 01 B 站客户端、WBI 签名、风控与媒体流规则

> 审计基线：`app/Services/Bilibili/`、`app/Services/BilibiliService.php`、`app/Services/BilibiliSuspendService.php`、`app/Services/VideoManager/Actions/`、`app/Helper/Helper.php`、`config/services.php`、`config/danmaku.php`、`download-video.sh`。所有行号均为当前仓库只读审计所见；未改动任何 PHP/JS/配置代码。
>
> 关键事实：**本项目没有自建 B 站 `playurl` DASH/MP4 解析器，也没有显式清晰度/编码排序逻辑**。视频与音频文件实际由 `yt-dlp_linux` 的 `-f "bestvideo+bestaudio/best"` / `-f "bestaudio/best"` 选择并下载（`DownloadVideoPartFileAction.php:115-135`、`DownloadAudioPartFileAction.php:60-90`、`download-video.sh:9-22`）。本文第 4 节按真实实现记录，并说明 Go 侧可移植点。

---

## 1. 鉴权、Cookie 与请求头规范

### 1.1 Cookie 来源、JSON 解码与 Netscape 解析

| 项目 | 真实规则 | 源码 |
| --- | --- | --- |
| 配置键 | `settings.name = 'cookies_content'`（`SettingKey::COOKIES_CONTENT`） | `app/Enums/SettingKey.php:26` |
| 读取方式 | `SettingsService::get(SettingKey::COOKIES_CONTENT)`；内部 `Setting::where('name',$name)->first()`，返回模型 `value` 属性 | `app/Services/SettingsService.php:20-25` |
| JSON 解码 | `Setting` 的 `$casts['value']='json'`，Laravel 读取时把 DB 中 JSON 文本解为 PHP 值（字符串/数组/标量）；写入时再 `json_encode`。因此 `cookies_content` 的正常存储形态是 **JSON 字符串**（DB 中带双引号并转义换行），`get()` 返回解码后的 Netscape 文本 | `app/Models/Setting.php:12-14`、`app/Services/SettingsService.php:15-18` |
| 空值策略 | `parse_netscape_cookie_content($content)` 若 `empty($content)`：`config('services.bilibili.ignore_cookies')` 为真返回空 `CookieJar`，否则抛 `InvalidArgumentException('Cookie 内容不能为空')` | `app/Helper/Helper.php:69-76`、`config/services.php:49` |
| 行解析 | `explode("\n", $content)`；逐行 `trim`；跳过空行、以 `#` 开头、tab 数 `< 6`；再 `explode("\t")`，`count($parts) < 7` 跳过；取 `[$domain,$flag,$path,$secure,$expiry,$name,$value]`；构造 `SetCookie(Domain,Path,Name,Value,Expires,Secure=($secure==='TRUE'))`；返回 `new CookieJar(false, $cookies)`（不启用严格模式） | `app/Helper/Helper.php:78-104` |
| 旧文件解析 | 同文件另保留 `parse_netscape_cookie_file($filename)`（`file()` 逐行、`#` 或 tab<6 跳过、7 列 explode、`CookieJar(false,...)`），当前 B 站客户端调用的是 `parse_netscape_cookie_content` | `app/Helper/Helper.php:39-67` |
| 上传入口 | `POST /api/cookie/upload` 只接受 `text/plain` 文件，写入 `settings.cookies_content`，随后校验并可能在有效时派发 `UpdateFavListJob` | `app/Http/Controllers/CookieController.php:21-49` |

**Cookie 关键项**：收藏夹列表接口直接从 CookieJar 读取 `DedeUserID`：

```php
$dedeUserID = $cookies->getCookieByName('DedeUserID');
if (! $dedeUserID) { throw new \Exception("DedeUserID 不存在"); }
$mid = $dedeUserID->getValue();
```

（`app/Services/Bilibili/FavClient.php:25-32`）

> Go 注意：解码 `settings.value` 时必须是「JSON 值二次解析」；`cookies_content` 不是直接写裸 Netscape 文本的普通列。若 Go 写该设置，必须写入 JSON 字符串（`json.Marshal(text)`），否则 Laravel 侧 `Setting` 的 `json` cast 读取会得到 `null`。

### 1.2 Web 客户端 `getClient()`

源：`app/Services/Bilibili/BilibiliClient.php:49-94`。

- 从 `settings.cookies_content` 经 `parse_netscape_cookie_content` 构造 `CookieJar`。
- 基于 Guzzle `HandlerStack::create()`，压入响应中间件 `check_cookie_expired`（见 1.4）。
- Guzzle 参数：
  - `cookies`: 上述 CookieJar
  - `timeout`: `30.0` 秒
  - `connect_timeout`: `10.0` 秒
  - 默认请求头：
    - `User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/58.0.3029.110 Safari/537.3`
    - `Referer: https://www.bilibili.com/`
- 常量（`BilibiliClient.php:24-28`，`BilibiliService.php:31-35` 同值）：
  - `API_HOST = https://api.bilibili.com`
  - `APP_API_HOST = https://app.biliapi.com`
  - `WEB_HOST = https://www.bilibili.com`
  - `APP_KEY = 1d8b6e7d45233436`
  - `APP_SECRET = 560c52ccd288fed045859ed18bffd973`

各方法覆盖请求头的情况：
- 弹幕请求显式重复设置同一 UA 与 Referer（`DanmakuClient.php:62-68`）。
- 视频标签请求 `Referer = https://www.bilibili.com/video/{bvid}`（`VideoClient.php:274-282`）。
- Cookie 有效性检查改为 `new Client()`，单独设置 UA `Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0.0.0 Safari/537.36`、Referer `https://space.bilibili.com/`（`VideoClient.php:231-241`）。

### 1.3 APP 客户端 `getAppClient()` 与 APP 签名

源：`app/Services/Bilibili/BilibiliClient.php:97-141`。

| 项目 | 规则 |
| --- | --- |
| 超时 | `timeout=30.0`、`connect_timeout=10.0` |
| 请求头 | `User-Agent: bili-universal/77100100 CFNetwork/1404.0.5 Darwin/22.3.0`；`Buvid: XY` + `bin2hex(random_bytes(16))`；`Display-ID: MAC-` + `strtoupper(bin2hex(random_bytes(6)))`；`Device-ID: bin2hex(random_bytes(20))`；`Channel: AppStore`；`App-Key: iphone`；`Env: prod` |
| Cookie | `getAppClient()` 未配置 CookieJar（与 Web 客户端不同） |
| 签名 | `appSign(array $params, string $appkey, string $appsec)`：1) `$params['appkey']=$appkey`；2) `ksort($params)`；3) `http_build_query($params)`；4) `$sign=md5($query.$appsec)`；5) `$params['sign']=$sign`；返回参数数组（调用方再 `http_build_query`） |
| 使用点 | `SubscriptionClient::getUpVideos()`：`appSign($params, self::APP_KEY, self::APP_SECRET)`，请求 `https://app.biliapi.com/x/v2/space/archive/cursor` |

### 1.4 响应中间件：Cookie 过期检测

源：`app/Services/Bilibili/BilibiliClient.php:53-82`。

- 每个 Web 响应读取 body 并 `json_decode(..., true)`。
- 若 `isset($data['code']) && intval($data['code']) === -101`：
  - `Log::error("[Cookie] Cookie 已过期" . ($data['message'] ?? ''))`
  - `CookieControlService::checkAndNotifyCookieExpired()`
- `CookieControlService`（`app/Services/CookieControlService.php:19-35`）：
  - Redis key `cookie:expired:notification:sent` 已存在则跳过；
  - 否则 `dispatch(new SendCookieExpiredMessageJob())`，然后 `Redis::setex(key, 86400, 1)`（24 小时防重复）；
  - Cookie 上传有效后控制器调用 `clearCookieExpiredNotification()` 清除标记（`CookieController.php`）。
- 读取 body 后用 `Utils::streamFor($bodyContent)` 重建响应返回给业务层；解析异常时记录日志并尽量 `rewind()`。

### 1.5 WBI 签名（`WbiSigner`）

源：`app/Services/Bilibili/WbiSigner.php:25-92`；`BilibiliClient.php:114-117,143-146`。

#### 1.5.1 获取 `img_key` / `sub_key`

```text
GET https://api.bilibili.com/x/web-interface/nav
携带 cookies
返回 JSON: data.wbi_img.img_url, data.wbi_img.sub_url
imgKey = substr(img_url, strrpos(img_url, '/') + 1, -4)
subKey = substr(sub_url, strrpos(sub_url, '/') + 1, -4)
```

- **缓存时长：当前代码没有任何缓存**。`getWbiKeys()` 注释明确写“尝试从缓存获取（可选优化），这里先保持实时获取以确保准确性”（`WbiSigner.php:30`），每次都实时请求 `/x/web-interface/nav`。
- 失败：缺 `data.wbi_img` 记 `Log::warning('无法获取 WBI keys')` 返回 `null`；异常记 `Log::error("获取 WBI keys 失败: ...")` 返回 `null`。
- 调用侧缓存行为：
  - `CommentClient::getVideoComments()` 每次任务调用获取一次 keys，然后用于该视频全部分页（`CommentClient.php:41-47`）；
  - `DanmakuClient::getDanmaku()` 每次拉取一个 cid 的弹幕时单独请求 nav（`DanmakuClient.php:30-43`）；
  - `VideoClient::getVideoPartFromWbiApi()` 每次获取分 P 时获取 keys（`VideoClient.php:52-57`）。
  - 结果：没有跨任务/跨视频的 WBI key 复用；Go 重构可共享缓存，但**必须保持签名算法一致**。

#### 1.5.2 混淆表与签名算法（精确）

`WbiSigner::encWbi($params, $imgKey, $subKey)`（`WbiSigner.php:56-92`）：

```php
$mixinKeyEncTab = [
    46, 47, 18, 2, 53, 8, 23, 32, 15, 50, 10, 31, 58, 3, 45, 35, 27, 43, 5, 49,
    33, 9, 42, 19, 29, 28, 14, 39, 12, 38, 41, 13, 37, 48, 7, 16, 24, 55, 40,
    61, 26, 17, 0, 1, 60, 51, 30, 4, 22, 25, 54, 21, 56, 59, 6, 63, 57, 62, 11,
    36, 20, 34, 44, 52,
];

$orig = $imgKey . $subKey;
$mixinKey = '';
foreach ($mixinKeyEncTab as $n) {
    if (isset($orig[$n])) {
        $mixinKey .= $orig[$n];
    }
}
$mixinKey = substr($mixinKey, 0, 32);

// 过滤参数值中的 ! ' ( ) * 五个字符
$filteredParams = [];
foreach ($params as $key => $value) {
    $filteredParams[$key] = preg_replace("/[!'()*]/", '', (string) $value);
}

ksort($filteredParams);
$query = http_build_query($filteredParams);
$wbiSign = md5($query . $mixinKey);

return $query . '&w_rid=' . $wbiSign;
```

精确注意点：
1. 过滤正则逐字符删除 `! ' ( ) *`（ASCII `!`, `'`, `(`, `)`, `*`），**不是**整段剔除。
2. 使用 PHP `http_build_query()` 默认编码（`PHP_QUERY_RFC1738`，空格为 `+`，特殊字符百分号编码）；Go 需使用等价 query 编码（`url.Values.Encode()` 使用 `+` 表示空格，通常等价，但 Go 对 `~` 等字符的转义策略与 PHP 可能不同，需按字节对齐测试）。
3. `ksort` 为普通字符串键升序（区分大小写、按字节/字典序）；只对传入 `$params` 排序，`w_rid` 是最后拼到 query 后面，不参与排序和 MD5 输入。
4. 调用方负责把 `wts => time()` 放进参数；`encWbi()` 自己不添加时间戳。
5. `imgKey/subKey` 来自 URL 去目录与最后 4 个字符（通常是 `.png` 扩展名）。

---

## 2. B 站上游 API 清单（本项目全部调用点）

> 表中「业务错误码」为当前代码显式处理的码；未列出的关系统一按各客户端 catch/抛异常规则处理。

### 2.1 收藏夹（`FavClient`）

| # | API | 入参与签名 | 关键返回字段 | 错误/边界处理 | 源码 |
| --- | --- | --- | --- | --- | --- |
| 1 | `GET https://api.bilibili.com/x/v3/fav/folder/created/list` | `pn`（从 1 递增）、`ps=20`、`up_mid`（取 Cookie `DedeUserID`）；无 WBI | `code`, `data.has_more`, `data.list[]`，每项取 `title,cover,ctime,mtime,media_count,id` | 缺 `DedeUserID` 抛异常；`code!=0` 不处理（跳过当页）；`data==null` 记 `[Cookie] 访问收藏夹列表 API 时 Cookie 无效` 返回 `[]` | `FavClient.php:25-68` |
| 2 | `GET https://api.bilibili.com/x/v3/fav/resource/list` | `media_id={favId}`、`pn`、`ps={services.bilibili.fav_videos_page_size}`（默认 40）、`keyword=`、`order=mtime`、`type=0`、`tid=0`、`platform=web`；无 WBI | `data.medias[]` 原样收集；`data.has_more` | 指定 `$page` 时只取一页并 `break`；异常消息含 `429` 或 `412` → 日志、`bilibiliSuspendService->setSuspend()`、**`continue`**（不递增 `pn`，见 §3.2 风险） | `FavClient.php:71-114`、`config/services.php:40` |
| 3 | `GET https://api.bilibili.com/x/v3/fav/folder/resources` | `media_id={favId}`、`pn={page}`、`ps={fav_videos_page_size}`、`build=85900200`、`c_locale=en`、`device=phone`、`disable_rcmd=0`、`mobi_app=iphone`、`platform=ios`、`s_locale=en`；无 WBI | `code==0` 时 `data.list` 转数组返回，否则 `[]` | 不判断 `code` 细节；异常直接抛出（无 catch） | `FavClient.php:117-129` |
| 4 | `GET https://api.bilibili.com/x/v3/fav/folder/info` | `media_id={mediaId}`；无 WBI | 成功返回 `data`（`title, cover, upper` 等）；`code != 0` 返回 `null` | catch 异常记日志返回 `null` | `FavClient.php:135-154` |

### 2.2 订阅 / UP 主 / 合集 / 系列（`SubscriptionClient`）

| # | API | 入参与签名 | 关键返回字段 | 错误/边界处理 | 源码 |
| --- | --- | --- | --- | --- | --- |
| 5 | `GET https://api.bilibili.com/x/polymer/web-space/seasons_archives_list` | `mid`、`season_id`、`sort_reverse=false`、`page_size=30`、`page_num={page}`；未使用 `$this->getWbiKeys()`/WBI（方法参数是 `mid, seasonId, page`） | `data` 数组（季节合集页数据）；失败时抛 `Exception("get seasons list failed")` | 返回非数组/无 data 记 error 并抛；catch 检查异常消息含 `429`/`412` → `setSuspend()`，然后**重抛** | `SubscriptionClient.php:25-46` |
| 6 | `GET https://api.bilibili.com/x/series/series` | `series_id={seriesId}`；无 WBI | `data` 数组；失败抛 `Exception("get series meta failed")` | 同上：429/412 → `setSuspend()` 并重抛 | `SubscriptionClient.php:49-69` |
| 7 | `GET https://api.bilibili.com/x/series/archives` | `mid`、`series_id`、`only_normal=true`、`sort=desc`、`ps=30`、`pn={page}`；无 WBI | `data` 数组；失败抛 `Exception("get series list failed")` | 同上：429/412 → `setSuspend()` 并重抛 | `SubscriptionClient.php:72-94` |
| 8 | `GET https://app.biliapi.com/x/v2/space/archive/cursor` | APP 签名：基础 `vmid=mid`、`order=pubdate`、`ps=20`、`ts=time()`；可选 `aid=offsetAid`；再 `appkey=APP_KEY`、`ksort`、`md5(query+APP_SECRET)` 得 `sign`；使用 `getAppClient()`（无 Cookie、随机设备头） | `code`, `data.has_next`, `data.item[]`；`lastAid = intval(end(item)['param'])`（无 item 则为 null）；返回 `{has_next,list,last_aid}` | `code !== 0` 抛 `Exception("[UP主管理] 获取UP主视频失败: ".$message)`；异常含 429/412 → `setSuspend()` 并重抛 | `SubscriptionClient.php:96-145`、`BilibiliClient.php:97-141` |

> 其他订阅解析（收藏夹合集、`b23.tv` 短链展开）在 `SubscriptionService.php` 中完成，不直接属于 `Bilibili\*Client`；详见 `02_sync_and_storage.md`。

### 2.3 视频、UP 主卡片、音频、标签、Cookie（`VideoClient`）

| # | API | 入参与签名 | 关键返回字段 | 错误/边界处理 | 源码 |
| --- | --- | --- | --- | --- | --- |
| 9 | `GET https://api.bilibili.com/x/web-interface/nav` | 携带 cookies（WBI / Cookie 检测） | `data.wbi_img.img_url/sub_url`；`data.isLogin` | WBI 失败返回 `null`；`checkCookieExpired` 判断 `data.isLogin === true` 才 true，否则 false | `WbiSigner.php:28-53`、`VideoClient.php:231-255` |
| 10 | `GET https://api.bilibili.com/x/web-interface/wbi/view` | WBI 参数：`wts=time()` + `bvid`（以 bv 开头，不区分大小写）或 `aid`（否则 `str_ireplace('av','',strtolower($strId))`）；`encWbi()` 生成 query | `code`, `data.pages[]`；返回 `pages`，每项再映射 `cid,page,from,part,duration,vid,weblink,dimension,first_frame` | `code !== 0` 抛带 code 的异常；获取 keys 失败抛异常；`getVideoParts()` 先 WBI，失败后 fallback `getVideoInfo($strId)` 取 `pages`，再失败抛异常 | `VideoClient.php:47-92,109-150` |
| 11 | `GET https://api.bilibili.com/x/web-interface/view` | `?bvid={strId}` 或 `?aid={strId}`；无 WBI | `code`, `data`（`aid,title,desc,pic,bvid,pubdate,state,owner,stat,pages,duration,festival_jump_url` 等），直接返回 `data` | `code !== 0`：`62002`（稿件不可见）/`62004`（审核中）/`62012`（仅 UP 主可见）→ 抛 `ApiGetVideoStatusException(message,code)`；其它抛普通 `Exception("[视频管理] 获取视频信息失败...", code)`。异常含 429/412 → `setSuspend()` 后重抛 | `VideoClient.php:153-180`、`BilibiliClient.php:30-36` |
| 12 | `GET https://api.bilibili.com/x/web-interface/card` | `mid={mid}`；无 WBI | `data.card`（含 `mid,name,face` 等）；无 card 返回 `[]` | `code !== 0` 抛 `Exception("[UP主管理] 获取UP主卡片失败...", code)` | `VideoClient.php:183-196` |
| 13 | `GET https://www.bilibili.com/audio/music-service-c/web/song/info` | `sid={sid}`；无 WBI；使用 Web Host | `code`, `data`（含 `duration` 等） | `code !== 0` 抛 `Exception("[音频管理] 获取音频信息失败...", code)`；异常含 429/412 → `setSuspend()` 后重抛 | `VideoClient.php:209-228` |
| 14 | `GET https://api.bilibili.com/x/web-interface/view/detail/tag` | query `bvid`；带 cookies；额外 `Referer: https://www.bilibili.com/video/{bvid}`；无 WBI | `code===0` 时返回 `data`（数组，若为 null/非数组转 `[]`）；否则 `[]` | 不做重试/不调用 `setSuspend()`；非 0 记 warning，异常记 error，返回 `[]` | `VideoClient.php:264-298` |
| 15 | `GET https://api.bilibili.com/x/web-interface/nav`（Cookie 检测） | 新 `Client()`，无 CookieJar 配置（cookies 作为请求选项传入），UA Chrome 128、Referer `https://space.bilibili.com/` | `data.isLogin` | `true` 返回 true；否则记 error、返回 false；异常记 error 并重抛 | `VideoClient.php:231-255` |
| 16 | `GET https://www.bilibili.com/video/{bvid}` | **已弃用但保留** `getVideoPartFromWebpage()`，用正则 `/\"pages\":\s*(\[.*?\])/` 抓 HTML 内 `pages` JSON | — | 当前 `getVideoParts()` 注释掉网页分支，实际走 WBI；保留代码供追溯 | `VideoClient.php:25-44,109-121` |

### 2.4 评论与楼中楼（`CommentClient`）

| # | API | 入参与签名 | 关键返回字段 | 错误/边界处理 | 源码 |
| --- | --- | --- | --- | --- | --- |
| 17 | `GET https://api.bilibili.com/x/v2/reply/wbi/main` | WBI 签名 query：`oid`（aid）、`type=1`、`mode=3`（热度排序）、`ps=20`、`next`、`wts=time()`；请求显式带 cookies | `code`, `data.top.upper`, `data.replies[]`, `data.cursor.{is_end,next}`；每条 `rpid,mid,member.uname/avatar,content.message/like/root/parent/ctime,pictures,emote` | `code != 0`：日志 warning；若 `code in [-412,412]` → `setSuspend()` 并抛 `Exception("[视频评论] 触发风险控制 (412)")`（该异常随后被外层 catch 捕获并 break）；其他 code `break`；无 `data` 或 `replies` 非数组 `break`；外层异常统一 `Log::error` 并 `break`（不重抛） | `CommentClient.php:30-156` |
| 18 | `GET https://api.bilibili.com/x/v2/reply/reply` | 无 WBI：`oid={oid}&type=1&root={rootId}&ps=20&pn={page}` | `data.replies[]`, `data.page.count` | 空 replies `break`；`page*20 >= total` `break`；最多 `maxPages=3` 页；任何异常静默 `break` | `CommentClient.php:160-201` |

评论分页与抓取规则（精确）：
- 主评论最多 `maxPages = 20` 页；`minCount` 默认 20，调用方 `DownloadCommentsAction` 可传自定义值或自适应值（见 `03_comments_danmaku.md`）；当 `fetchedRootCount >= $minCount` 停止翻页。
- 第一页后每次翻页前 `usleep(rand(1500000, 3500000))`（1.5–3.5 秒）；第一页不睡（`CommentClient.php:49-55`）。
- 子评论每页前 `usleep(rand(1000000, 2000000))`（1–2 秒）；最多 3 页；`rcount > 0` 才抓取；顶层置顶 `data.top.upper` 仅 `$next===0` 处理并标 `is_top=true`；主评论和子评论均按 `rpid` 覆盖去重。
- `formatCommentData()` 输出：`rpid, oid, mid, uname, avatar, content, like, root, parent, ctime(date('Y-m-d H:i:s', ...)), pictures[](img_src), emotes{key: webp_url>gif_url>url}, is_top`（`CommentClient.php:206-245`）。

### 2.5 弹幕（`DanmakuClient`）

| # | API | 入参与签名 | 关键返回字段 | 错误/边界处理 | 源码 |
| --- | --- | --- | --- | --- | --- |
| 19 | `GET https://api.bilibili.com/x/v2/dm/wbi/web/seg.so` | WBI 参数：`type=1`、`oid={cid}`、`segment_index={i}`、`web_location=1315873`、`wts=time()`；`encWbi`；请求显式 cookies + 默认 UA/Referer | 二进制 protobuf（`DmSegMobileReply`），解析出弹幕列表 | 先请求 `/x/web-interface/nav`；缺 `data.wbi_img` 抛 `Exception('无法获取 WBI keys')`；无 catch，异常向上抛给 Job（可重试）；`segmentCount=ceil(duration/360)`；每段一次请求，无休眠/重试 | `DanmakuClient.php:25-89` |

### 2.6 媒体下载（yt-dlp，不是 playurl API）

| 场景 | 入口 / 命令 | 入参 / 行为 | 错误处理 | 源码 |
| --- | --- | --- | --- | --- |
| 下载视频分 P | `DownloadVideoPartFileAction::execDownloadVideo()` | 页面 URL：`config('services.bilibili.id_type') == 'bv'` 时 `https://www.bilibili.com/video/{bvid}/`，否则 `https://www.bilibili.com/video/av{id}/`；若 `getVideoFestivalJumpUrl($video->id)` 非空则覆盖 URL。执行：`yt-dlp_linux -f "bestvideo+bestaudio/best" --playlist-items {page} --cookies={storage/app/cookie.txt} -o {savePath} {url}`（`ignore_cookies=true` 时去掉 `--cookies`） | 退出码非 0：若输出包含字符串 `412` → `Log::error` 并 `setSuspend()`；随后由 action 抛 `Exception("下载异常:\n...")` | `DownloadVideoPartFileAction.php:33-135`、`DownloadVideoService.php:26-106` |
| 下载音频 | `DownloadAudioPartFileAction::execDownloadAudio()` | URL：`https://www.bilibili.com/audio/au{sid}`；执行：`yt-dlp_linux -f "bestaudio/best" --playlist-items 1 --cookies=... -o {savePath} {url}`（`ignore_cookies=true` 时去掉 `--cookies`） | 输出含 `412` → `setSuspend()`；非 0 抛 `Exception("音频下载异常:\n...")` | `DownloadAudioPartFileAction.php:60-90` |
| 旧脚本 | `download-video.sh` | 有第 3 参时 `--playlist-items "$3"`，否则 `--no-playlist`；均 `-f "bestvideo+bestaudio/best" --cookies=./storage/app/cookie.txt` | 无显式 412 处理 | `download-video.sh:1-23` |

### 2.7 非 API 的 B 站页面/短链（订阅解析使用）

- `SubscriptionService::addSubscription()` 对 `https://b23.tv` 短链调用 `getRedirectURL()` 展开（`SubscriptionService.php:79-82`）；HTTP 客户端/重试细节在 02 文档中展开。
- 收藏夹/UP/合集/系列 URL 的解析 regex 在 `SubscriptionService.php`，不经过 `Bilibili\*Client`。

---

## 3. 风控、退避、冷却与日志规则

### 3.1 全局熔断器 `BilibiliSuspendService`

源：`app/Services/BilibiliSuspendService.php:14-101`。

| 项目 | 精确行为 |
| --- | --- |
| Redis key | `bilibili:suspend`（`SUSPEND_KEY_PREFIX`） |
| 默认冷却 | 2 小时（`DEFAULT_SUSPEND_HOURS = 2`）；`setSuspend($hours=2)` 可覆盖 |
| 值的语义 | 写入 `now()->addHours($hours)->timestamp`（结束时间戳，Unix 秒），TTL `$hours * 3600` 秒 |
| 暂停动作 | 通过 Horizon `CommandQueue` 向匹配 `*:supervisor-bilibili-rate-limit` 的 supervisor 推 `Pause` 指令；找不到记录 warning 并跳过 |
| 恢复动作 | `setSuspend()` 同时派发 `BilibiliSuspendResumeJob` 到 `default` 队列并 `delay(now()->addHours($hours))`；Job 执行时 `continueRateLimitSupervisor()` 推 `ContinueWorking` |
| 读取判断 | `getSuspendEndTime(): ?int` 读 Redis key，存在转 int，否则 null |
| 调度消费 | `ProcessDownloadQueue` 启动时读 `getSuspendEndTime()`；`!== null && > time()` 时打印 `Bilibili suspended, skip processing. Resume at: ...` 并直接返回，不派发下载任务 |
| 日志 | 暂停/恢复均 `Log::info('BilibiliSuspendService: pushed ...')`；找不到 supervisor 为 warning |

> 该服务只覆盖 Horizon 的**限流 supervisor** 和下载队列调度；它不会中断已经进入 Guzzle/yt-dlp 的单个请求，也不会阻止非队列命令（例如 `GET /api/cookie/status`、手动命令里的 API 调用）继续请求。Go 侧需决定是否把熔断器提升为所有 B 站出站 HTTP 的统一门禁。

### 3.2 各客户端触发 `setSuspend()` 的精确位置

| 位置 | 触发条件 | 之后行为 | 风险说明 |
| --- | --- | --- | --- |
| `CommentClient.php:78-85` | API JSON `code` 为 `-412` 或 `412` | `setSuspend()`；抛 `Exception("[视频评论] 触发风险控制 (412)")` | 外层 `catch`（148-151）立即 catch 并 break；本视频返回已收集评论；**未向上抛出**，Job 不会重试；已设置的 2h 熔断仍生效 |
| `FavClient.php:101-110` | 捕获异常消息中含 `429` 或 `412` | `setSuspend()`；日志 `[...] 检测到频率限制, 等待60秒后重试`；**`continue`** | 实际没有 `sleep(60)`，也没有递增 `$pn`；若同一页持续失败会形成忙循环/重试风暴；Go 不应原样复制 |
| `SubscriptionClient.php:38-45`（seasons） | 任何异常消息含 `429`/`412` | `setSuspend()` 后 `throw $e` | 无退避，依赖上游队列重试 |
| `SubscriptionClient.php:61-68`（series meta） | 同上 | 同上 | — |
| `SubscriptionClient.php:85-92`（series list） | 同上 | 同上 | — |
| `SubscriptionClient.php:137-144`（UP 视频） | 同上 | 同上 | — |
| `VideoClient.php:172-179`（getVideoInfo） | 同上 | `setSuspend()` 后重抛 | — |
| `VideoClient.php:220-227`（getAudioInfo） | 同上 | `setSuspend()` 后重抛 | — |
| `DownloadVideoPartFileAction.php:127-132` | yt-dlp 退出码非 0 且输出含 `412` | `setSuspend()`，然后 action 抛下载异常 | 字符串匹配可能误判输出中的其他含 412 内容 |
| `DownloadAudioPartFileAction.php:81-86` | yt-dlp 退出码非 0 且输出含 `412` | `setSuspend()`，然后抛异常 | 同上 |

其他 412/429 相关事实：
- `VideoClient::getVideoInfo()` 中的 429/412 检测发生在 `catch (\Exception $e)`，通过 `strpos($e->getMessage(), ...)`；Guzzle 的 HTTP 4xx 异常消息通常包含状态码与 URL，因此可触发。
- `getVideoTags()` **没有** 412/429 检测、没有 `setSuspend()`、没有休眠，也没有重试；仅记录日志并返回 `[]`（`VideoClient.php:264-298`）。这是全量标签任务最易触发风控/无退避的点之一。
- `WbiSigner::getWbiKeys()` 内部捕获异常返回 null，不触发 `setSuspend()`；当 nav 返回 412/429 时，上层 comment/danmaku/video parts 只会拿到 null 或抛普通异常，熔断器可能不会被设置（除非调用处另有 catch 检测，实际没有）。
- Cookie 过期（code -101）走 `CookieControlService` 通知链路，与 412 熔断链路独立；通知 job 执行时不阻塞网络请求。

### 3.3 退避/休眠/跳过汇总（精确到秒）

| 场景 | 休眠/退避 | 跳过条件 | 日志前缀/内容 | 源码 |
| --- | --- | --- | --- | --- |
| 评论主分页 | 第 2 页起 `usleep(rand(1500000,3500000))` | `data.replies` 非数组、无 data、`fetchedRootCount >= minCount`、`cursor.is_end` 真/无 next、达到 20 页、任意异常 | `[视频评论]`、`[视频管理]` | `CommentClient.php:49-153` |
| 评论子分页 | 每页前 `usleep(rand(1000000,2000000))` | 空 replies、`page*20>=total`、`page>3`、任意异常静默 break | 无单独日志 | `CommentClient.php:171-198` |
| 评论 Job 入口 | `DownloadCommentsAction::execute()` 开头 `sleep($sleep)`；默认 `sleep=3`，`DownloadCommentsJob` 构造默认 3，可传入 | `download_comments_enabled !== 'on'` Job 跳过；稿件状态异常/`-404`/`-403` 跳过；空评论跳过 | `[视频评论]` | `DownloadCommentsAction.php:20-26,36-71`、`DownloadCommentsJob.php:42-53` |
| 评论 Job 重试 | `$tries=3`、`$backoff=[60,300,600]`、`$timeout=1800` | 不可重试的稿件状态错误直接 return；可重试异常抛出 | Laravel 队列默认日志 | `DownloadCommentsJob.php:20-28` |
| 弹幕 Job 重试 | `$tries=3`、`$backoff=[60,300,600]` | `ApiGetVideoStatusException` / `InvalidArgumentException` 不重试；其他可重试异常抛出；`DownloadDanmakuAction` 使用 Redis 锁 `danmaku_downloading:{cid}` TTL 8h，锁冲突跳过 | `Download danmaku ...` | `DownloadDanmakuJob.php:20-44`、`DownloadDanmakuAction.php:47-137` |
| 视频/音频下载 Job | 无自动重试（`$tries=1`，`$timeout=3600`）；失败写 `download_queue`，由 `ProcessDownloadQueue` 重新调度，`retry_count < 3` 回 pending | 视频软删除、稿件状态异常（`ApiGetVideoStatusException`）、过滤规则排除、多 P 未开启且 page>1、文件已存在、并发槽位满、全局 suspend 中 | `exclude...`、`video manuscript status abnormal` 等 | `DownloadVideoJob.php:19-59`、`DownloadAudioJob.php:17-37`、`DownloadQueueService.php:186-244` |
| 下载队列并发 | `download_concurrency` 默认 10；`limit_download_video_job` 默认 2（仅旧版 `RateLimitConfig` 读取，活跃下载路径未直接消费，见 `config/services.php:43-47`、`app/Services/Legacy/RateLimitConfig.php:27-40`） | `slots <= 0` 跳过；suspend 中跳过 | `Dispatched ... / All ... busy` | `ProcessDownloadQueue.php:27-99` |
| 弹幕分段 | 无延时；段数 `ceil(duration/360)`，顺序请求 | 无 | — | `DanmakuClient.php:45-72` |
| 收藏夹分页 | 无延时；按 `has_more` 递增 | 指定 page 时只取一页；`data.medias` 非数组跳过该页 | `[收藏夹管理] 获取收藏夹视频列表` | `FavClient.php:71-114` |
| 视频标签 | 无延时、无重试；全量任务由 `app:download-tags` 驱动 | 视频 `invalid` 时 Job 直接 return | warning/error | `DownloadVideoTagsJob.php:27-49`、`VideoClient.php:264-298` |
| Cookie 过期通知 | Redis 标记 24h 防重复 | 已有标记跳过 | `Cookie expired notification already sent` | `CookieControlService.php:19-48` |

### 3.4 日志记录规范（B 站相关）

- 使用 Laravel `Log` facade（默认 `storage/logs/laravel.log`），消息前缀主要包括：
  - `[视频管理]`、`[视频评论]`、`[视频分片]`、`[视频标签]`、`[弹幕存储]`、`[收藏夹管理]`、`[合集管理]`、`[系列管理]`、`[UP主管理]`、`[音频管理]`、`[Cookie]`、`[图片优化]`。
- 上下文数组包含 `oid`, `cid`, `bvid`, `video_id`, `title`, `part`, `url`, `code`, `count`, `error` 等；不写完整 Cookie 内容。
- `BilibiliClient` 的响应中间件只对 `-101` 写 `Log::error("[Cookie] Cookie 已过期".$message)`；`checkCookieExpired()` 失败也会写 `[Cookie] Cookie 过期`。
- `DownloadVideoTagsJob` 不写成功日志；只在 Service 侧 warning/error。

---

## 4. 弹幕与媒体流解析细节

### 4.1 弹幕 Protobuf 分包拉取与落盘

**拉取（`DanmakuClient::getDanmaku`）**：
1. 读取 Cookie、构造 Guzzle Client、获取 WBI keys（`getWbiKeys()` 实时请求 nav）。
2. `$segmentCount = ceil($duration / 360);`（`$duration` 来自 `VideoPart.duration` 秒；`DanmakuClient.php:45`）。
3. `for ($i = 1; $i <= $segmentCount; $i++)`：
   - 参数：`type=1`, `oid=$cid`, `segment_index=$i`, `web_location=1315873`, `wts=time()`；
   - `encWbi()` 生成带 `w_rid` 的 query；
   - `GET https://api.bilibili.com/x/v2/dm/wbi/web/seg.so?{query}`，带 cookies、覆盖 UA/Referer；
   - 读取原始二进制，`parseDanmakuProtobuf($content)`；
   - `array_merge` 合并各段。
4. 返回每条只保留字段：`content`、`mode`、`color`、`progress`、`id`（`Arr::only`；`id` 为 protobuf 数字字段 1，PHP int 可能溢出为浮点，实际 JSON 序列化注意）。

**手写 protobuf 解析（非库解析）**：`parseDanmakuProtobuf()` / `parseSingleDanmaku()`（`DanmakuClient.php:95-300`）。
- 外层消息：循环读取 varint 字段头 `$byte = ord($binary[$pos]); $fieldNumber = $byte >> 3; $wireType = $byte & 0x07;`
  - `fieldNumber === 1`：读取 varint 长度 `$msgLen`（7 位一组、`shift += 7`，直到高位 0），边界校验 `$pos + $msgLen > $length` 则 break；截取子串解析单条弹幕，`$pos += $msgLen`；单条返回空数组时 PHP 空数组仍为 truthy（`if ($danmaku)`），可能加入空记录。
  - 其他 field：按 wire type 跳过：`0` varint（循环读至高字节 0）、`1` 固定 64-bit (`$pos += 8`)、`2` length-delimited（读 varint 长度后 `$pos += $len`）、`5` 固定 32-bit (`$pos += 4`)；越界则 break 外层。
- 单条弹幕字段：
  - 变长整数（field 1 id, 2 progress, 3 mode, 4 fontsize, 5 color, 8 ctime, 9 weight, 11 attr）：7-bit varint 累积；
  - length-delimited（field 6 midHash, 7 content, 10 idStr, 12 action）：读 varint 长度后 `substr` 原始字节；`content` 不在此处做 UTF-8 清洗（下游 `DanmakuFileStore` 做）；
  - 其他字段按 wire type 跳过；边界越界直接 break。
- 输出字段与 `DanmakuFileStore::dedupe()` 兼容：`id, progress(int), mode(int 默认1), color(int 默认16777215), content`。`progress` 单位是毫秒（B 站 protobuf 原值）；播放器转换逻辑见 `03_comments_danmaku.md`。

**落盘**：不是写在 `DanmakuClient`，而是 `DownloadDanmakuAction::saveDanmaku()` → `DanmakuFileStore::save($cid, $items, $videoId)`：
- 文件路径：默认 `storage/app/public/danmaku/{cid}.json.gz`，可由 `DANMAKU_PATH` 覆盖（`config/danmaku.php:19`）；`DanmakuFileStore::filePath()` = `basePath() . DIRECTORY_SEPARATOR . cid . '.json.gz'`（`DanmakuFileStore.php:40-43`）。
- 写入格式：过滤空 `content`；与已有文件 + 旧 `danmaku` 表行合并、按 `id`（无 id 按 `md5(content|progress|mode)`）去重；`json_encode` flags `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE`；`gzencode($json, 6)` 压缩；临时文件 + `rename()` 原子写；成功后更新 `danmaku_files`（`cid,video_id,count,path,updated_at`），再删除该 cid 的旧 `danmaku` 表行（自迁移）。
- 读取：`DanmakuFileStore::read()` 检查 gzip magic `\x1f\x8b`，`gzdecode`；损坏返回 [] 并写 error；`merged()` = 文件 + `legacyRows()` 按 id 去重；详见 `03_comments_danmaku.md`。
- 锁：`DownloadDanmakuAction` 使用 Redis `setnx('danmaku_downloading:'.$cid, 1)`，TTL 8h；`finally` 删除。

### 4.2 视频、音频与 `audio_parts` 处理

**视频分 P 元数据**：
- `VideoClient::getVideoParts($strId)`：
  - 以 `bv` 开头 → `getVideoPartFromWbiApi($strId)`；否则 `getVideoPartFromWbiApi('av'.$strId)`。
  - WBI 失败：捕获异常后调用 `getVideoPartFromApi($strId)` → `getVideoInfo($strId)` 取 `pages`；再次失败抛 `Exception("[视频分片] 获取视频分片信息失败...")`。
  - 统一映射字段：`cid, page, from, part, duration, vid, weblink, dimension, first_frame`（缺省值 0/''/null）。
- `VideoClient::getVideoInfo()` 返回的 `data` 由 `PullVideoInfoAction::mapVideoInfoToVideoData()` 写入 `videos`（详见 02 文档）；`aid` 等作为主键。

**视频下载与清晰度/编码**：
- 不使用 B 站 `playurl` API；`yt-dlp` 自动探测可用的 DASH/MP4 流，选择器固定为 `bestvideo+bestaudio/best`：
  - 优先选择最佳视频流 + 最佳音频流（DASH，由 yt-dlp 合并）；
  - 若无法同时获得分离流，则回退到 `best` 单文件；
  - **代码没有显式 `height`/`format_id`/`vcodec`/`acodec` 偏好**，没有 `--merge-output-format` 指定；输出容器由 yt-dlp 默认 + `-o` 扩展名 `.mp4` 决定；
  - 顺序语义由 yt-dlp 内置默认排序决定，不是项目自定义规则。Go 若脱离 yt-dlp 自研，需要另行确认产品所需的清晰度/编码优先级；若保持现有行为，最稳妥是继续调用同一 `yt-dlp_linux` 参数。
- 音频下载使用 `bestaudio/best` 选择器（优先最佳纯音频流，回退最佳单文件）。
- 下载 URL 使用 `id_type`（`BILIBILI_ID_TYPE`，默认 `bv`），BV 为 `https://www.bilibili.com/video/{bvid}/`，AV 为 `https://www.bilibili.com/video/av{id}/`；若 `getVideoFestivalJumpUrl()` 返回 `festival_jump_url` 则覆盖为活动跳转 URL。
- 下载落点：`DownloadVideoService::buildVideoPartFilePath($videoPart)` = `storage/app/public/videos/{video_id}.part{cid}.mp4`；若 `cid == 1` 则退化为 `{video_id}.mp4`。`getVideoPartValidFilePath()` 先找 `{video_id}.mp4` / `{video_id}.part{page}.mp4`，再找 `{video_id}.part{cid}.mp4`，要求 `.mp4` 与 `.mp4.hash` 同时存在。
- 下载成功后写 `video_parts.video_download_path = get_relative_path($savePath)`（相对 `storage/app/public`，如 `videos/123.part456.mp4`）、`video_downloaded_at = Carbon::createFromTimestamp(filectime($savePath))`，写 `.hash` 文件（sha256）；更新 `videos.video_downloaded_at` 与 `videos.video_downloaded_num`（= 有 `video_download_path` 的 parts 数）。
- 下载后挂载任务：
  - `TranscodeVideoJob($videoPart)` → `transcode` 队列（移动端转码）；
  - `DownloadCommentsJob($video)` → 默认 `comments` 队列（但队列名视调用上下文，见 03/04）；
  - `DownloadVideoTagsJob($video)` → `default` 队列；
  - `event(new VideoPartDownloaded($videoPart))`。

**`audio_parts` 处理**：
- 音频稿件的 `videos.type = 12`（前端/业务判断），`audio_parts` 表由 `UpdateAudioPartAction::execute(Video $video)` 维护：
  - `sid = (int) $video->id`；调用 `BilibiliService::getAudioInfo($sid)`（`GET www.bilibili.com/audio/music-service-c/web/song/info?sid=`）；
  - `AudioPart::updateOrCreate(['video_id'=>$video->id], ['sid'=>$sid,'duration'=>$audioInfo['duration'] ?? 0])`；失败只记 error 并 return，不创建。
- 下载由 `DownloadAudioJob` → `DownloadAudioPartFileAction`：
  - 保存路径 `storage/app/public/videos/au{sid}.mp3`（`buildAudioFilePath`）；已存在则回填；
  - yt-dlp `-f "bestaudio/best" --playlist-items 1 -o {savePath} https://www.bilibili.com/audio/au{sid}`；
  - 成功后 `audio_download_path = get_relative_path($savePath)`（如 `videos/au12345.mp3`）、`audio_downloaded_at = filectime`；`videos.audio_downloaded_num = 1`；`Cache::increment('stat_videos_size', filesize)`。
- `DownloadAudioPartFileAction` 与 `DownloadVideoPartFileAction` 均检查 `config('services.bilibili.ignore_cookies')` 决定是否写 `storage/app/cookie.txt` 并传 `--cookies`；写文件前不清理旧 cookie 文件（内容覆盖写）。
- 队列入队条件由 `DownloadQueueService::enqueueAudio()` 用 `unique_key = audio:{video_id}` 去重；`ProcessDownloadQueue` 按 `AudioPart::where('video_id',...)` 派发。

### 4.3 已知与需求描述不一致/易误判点

1. **没有 B 站 `playurl` 直连**：不要在 Go 文档/实现里假设 PHP 存在 `dash.video[]` / `accept_quality` 逻辑；当前真实路径是 yt-dlp。
2. `DanmakuClient` 的 protobuf 手写解析器不做签名校验、不做 protobuf 库字段校验，且 `parseSingleDanmaku()` 返回 `[]` 时仍可能被加入（`if ($danmaku)` 对空数组为真）；Go 重构若用标准 protobuf 库，需注意不要改变输出字段与去重行为。
3. `DownloadVideoPartFileAction` 中 `$video->id` 用于 festival URL（`getVideoFestivalJumpUrl($video->id)`），而 `getVideoInfo()` 的 ID 类型参数可能是 BV 或 AV；`getVideoInfo` 对非 `bv` 开头的字符串直接拼 `aid=`，所以传入数字 ID 可以工作；注意 `getVideoFestivalJumpUrl` 调用会触发一次额外的 B 站 API 请求（在每次下载前）。
4. `FavClient::pullFavVideoList()` 的 412/429 重试是**无延时忙循环**，Go 侧必须修正为带退避/最大次数/尊重全局熔断，否则会放大 412 雪崩。

---

## 5. Go 重构改造映射（针对 412 雪崩与重试风暴）

### 5.1 需要识别的风险点

| # | 现状 | 风险 | Go 侧建议改造点 |
| --- | --- | --- | --- |
| R1 | `WbiSigner::getWbiKeys()` 每次调用实时请求 `/x/web-interface/nav`；评论/弹幕/分 P 每个任务各自请求 | 高频任务产生大量 nav 请求，易触发限流；单任务多处重复 | 单例 WBI key 缓存（例如 30–60 分钟 TTL，响应失败/`-101`/412 时主动失效）；并发合并（singleflight） |
| R2 | `FavClient.php:105-109` 412/429 `continue` 无 sleep、无 pn 递增、无重试上限 | 忙循环重试风暴；CPU/请求量爆炸；可能永久卡死 | 全局令牌桶（按请求类型分层）+ 指数退避（例如 1s→2s→4s…上限 60s）+ 最大重试次数；遇到 412 立即触发共享熔断，停止该任务并返回明确错误 |
| R3 | `CommentClient` 主分页 1.5–3.5s、子分页 1–2s 使用 `usleep`/阻塞 worker；每个子评论页串行 | 任务耗时随评论/子评论线性增长，占满 worker；采集高峰互相叠加 | 将节流放到全局 `RateLimiter`（Token Bucket，等待不占 worker 执行许可）；子评论可单独配置更严配额；用 context 支持取消；不得在 worker 内 `sleep` 大块时间（或至少改为可控的调度器延迟） |
| R4 | 412 检测分散在多个 `catch`，靠异常消息 `strpos('412')` / JSON `code` | HTTP 412 与业务 code 412 识别不一致；`getVideoTags`/`getWbiKeys` 不触发熔断；各客户端重复实现 | 共享 `BilibiliHTTPClient` 统一解析 HTTP 状态码与 JSON `code`；集中定义 `IsRiskControl()`（HTTP 412/429、业务 `-412`/`412` 等按现状扩展）；统一触发 `CircuitBreaker.Trip(2h)` |
| R5 | `setSuspend()` 依赖 Horizon `Pause` 和 Redis 临时 key，只有队列调度读取；直接 API/命令不受阻 | 熔断期间其他路径仍可能继续请求上游 | Go 用进程内/持久化 `CircuitBreaker` + `bili_suspend_until`（SQLite/atomic）门禁所有 `BilibiliClient` 出站请求；HTTP 客户端中间件统一拦截（可通过配置允许 status 检查接口例外） |
| R6 | 标签抓取无任何退避/熔断；全量标签任务批量并发 | 标签接口高频触发 412，牵连全局 Cookie/账号 | 为标签任务设置低速率配额与独立重试策略；共享熔断；失败的单视频可延迟重试而非瞬时重放 |
| R7 | 视频下载 `yt-dlp` 通过 `exec()` 串行、失败仅字符串匹配 412；无单个命令级限速参数 | 多 worker 同时下载可能压垮上游；yt-dlp 内部重试与外部队列重试叠加 | 下载 worker 受全局 B 站请求令牌桶约束（下载任务与 API 共享/独立配额需产品确认）；yt-dlp 增加受控 `--concurrent-fragments`（当前未设，保持默认需记录）；解析退出码/日志中的 412 后统一触发熔断并释放槽位回 pending |
| R8 | `DownloadCommentsJob`/`DownloadDanmakuJob` 重试 `[60,300,600]`，视频下载 Job `tries=1`；各任务重试策略分散 | 412 时多个任务同时重试，形成 thundering herd | Go `go_jobs` 表统一记录 `next_run_at`、`attempt`、`max_attempts` 与指数退避；熔断期间不消费 B 站类任务（保持 sleep）；对 412 设置冷却并批量延迟所有依赖任务 |
| R9 | `BilibiliSuspendService` 仅存结束时间，不记录触发原因/账号/最后错误 | 排障困难；多账号（若未来支持）无法隔离 | 持久化 `bili_circuit_state`（until/reason/last_error/last_triggered_at/trigger_source）；日志结构化；提供运维解除/查询 |
| R10 | `getVideoInfo()` 等用 `strpos($e->getMessage(), '412')` | 任何异常文本含 412（如 URL 含 412）可能误触发 2h 熔断 | 用显式状态码/响应结构判定；非 HTTP 412 的文本匹配降级为日志告警，不直接熔断 |

### 5.2 推荐的 Go 实现骨架（与现状兼容）

```text
BiliClient
 ├─ CookieStore: 读 settings(cookies_content)（JSON 解码后的 Netscape 文本）→ 线程安全 CookieJar
 ├─ WbiKeyCache: TTL 30–60min + singleflight + 失败/412/-101 失效
 ├─ GlobalTokenBucket: 针对 “nav / 普通 API / 评论主分页 / 评论子分页 / 弹幕分包 / 标签 / 下载” 分桶（容量与速率按现网经验配置）
 ├─ SharedCircuitBreaker: 持久化 until、reason；检查 HTTP 412/429 + 业务 code -412/412；trigger 时取消所有等待者
 ├─ HTTP Middleware: 超时 30s/connect 10s；默认 UA/Referer；-101 cookie 过期通知（24h 去重）；统一错误分类
 ├─ RetryPolicy: 最多 3 次，指数退避 + 20% jitter；412 不重试而是熔断；429 按 Retry-After/退避；404/62002/62004/62012 不重试（标记 invalid）
 └─ Worker: 仅执行业务；等待令牌通过调度器/异步队列，避免 `time.Sleep` 占满 worker
```

### 5.3 必须保持不变的外部契约

- WBI 参数过滤和 mixin 索引表、`w_rid` 计算必须与 `WbiSigner.php:59-91` 完全一致。
- 请求 UA/Referer、`/x/web-interface/nav` 的 key 提取方式、`cookies_content` 的 JSON 双编码规则必须一致。
- 错误码语义：
  - `-101`：Cookie 过期通知（不是业务失败）；
  - `-404/-403`：视频无效/权限不足（评论/下载跳过）；
  - `62002/62004/62012`：稿件状态异常（`ApiGetVideoStatusException`，不重试下载/评论）；
  - `-412/412`：风控，触发全局 suspend；
  - 429/412 HTTP 异常：触发 suspend；
  - `-400` 请求错误、`-403` 权限不足（常量已定义，当前非所有客户端单独分支，按现有 catch 行为保留）。
- `BilibiliSuspendService` 的语义对外表现为“风控结束后恢复”，Go 若替换实现，`ProcessDownloadQueue` 不再存在，但必须在任务调度器入口保持同样的 `getSuspendEndTime() > now` 跳过逻辑，避免风控期间自动派发下载任务。

