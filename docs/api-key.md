# 接口 API Key（Cookie 自动化接口凭证）

## 背景

密码登录（`PASSWORD_LOGIN_ENABLED`）或 SSO（`SSO_ENABLED`）开启后站点有访问门禁，
[mybili-cookie](https://github.com/ellermister/mybili-cookie) 等浏览器扩展/脚本
无法走交互式登录。此时 **Cookie 文件上传接口需携带 API Key** 调用：

| 接口 | 说明 |
| --- | --- |
| `POST /api/cookie/upload` | 上传 Netscape 格式 Cookie 文件（自动同步入口） |
| `GET /api/cookie/exist` | 查询 Cookie 是否已存在 |
| `GET /api/cookie/status` | 校验当前 Cookie 登录态 |

已登录的浏览器会话不受影响（Cookie 页面正常上传）；自动化调用方请携带 API Key。
密码登录/SSO **均未开启**（默认）时接口完全开放、无需 Key，行为与旧版一致。

## 调用方式

任选其一（推荐请求头）：

```bash
# 1) X-API-Key 请求头（推荐）
curl -H "X-API-Key: <密钥>" -F "file=@cookies.txt" https://host/api/cookie/upload

# 2) Authorization: Bearer
curl -H "Authorization: Bearer <密钥>" -F "file=@cookies.txt" https://host/api/cookie/upload

# 3) apikey 查询参数（兼容无法自定义请求头的简单工具；注意会进访问日志）
curl -F "file=@cookies.txt" "https://host/api/cookie/upload?apikey=<密钥>"
```

## 获取与管理

密钥保存在本地持久化目录（默认主库同目录 `api-key.txt`，即 compose 持久化卷内，
权限 0600、容器升级不丢），首次查看时自动生成（32 字节强随机，256 位熵）。

**设置页**：设置 → 安全 → 接口 API Key（密码登录或 SSO 任一开启时显示，
可显示/复制/重新生成；全部未开启时整组隐藏）。

**命令行**：

```bash
docker exec -it mybili php artisan app:api-key                 # 查看（不存在时自动生成）
docker exec -it mybili php artisan app:api-key --set='自定义'   # 指定密钥（至少 16 位）
docker exec -it mybili php artisan app:api-key --rotate        # 轮换（旧密钥立即失效）
```

> ⚠️ 重新生成/轮换后旧密钥立即失效，所有调用方（如浏览器扩展）需同步更新。

## 环境变量

| 变量 | 默认值 | 说明 |
| --- | --- | --- |
| `API_KEY_FILE` | 主库同目录 `api-key.txt` | 密钥文件路径（务必放在持久化卷内） |

## 安全说明（公网环境）

- **最小权限**：API Key 仅对 `/api/cookie/*` 三个接口有效，不能当登录会话使用，
  其余管理 API（改设置/删视频/运维命令等）仍须登录；
- **定长比较**：校验为 SHA-256 + `hash_equals`，抗时序侧信道；
- **暴力枚举不可行**：自动生成密钥为 256 位随机；自定义密钥强制至少 16 位；
- **不入数据库、不在 Web 根**：密钥仅存本地 0600 文件；
- 建议通过 HTTPS 反代暴露服务；使用 `?apikey=` 方式时密钥可能进入访问日志，
  非必要请用请求头方式。