# 密码登录（非 SSO 的简单访问密码）

默认**关闭**；通过 docker-compose environment 开启。未配置时行为与旧版完全一致
（兼容旧版本向上自动升级：无数据库迁移、不触碰已有数据、零行为变化）。

## 1. 开启方式

在 `docker-compose.yml` 的 `environment:` 中加入：

```yaml
environment:
    PASSWORD_LOGIN_ENABLED: "true"
```

重建容器后，访问任意页面将跳转到 `/auth/login` 登录页。

## 2. 环境变量

| 变量 | 默认值 | 说明 |
| --- | --- | --- |
| `PASSWORD_LOGIN_ENABLED` | `false` | 总开关。`true/1/yes` 视为开启 |
| `PASSWORD_LOGIN_FILE` | 主库同目录 `password-login.txt` | 密码文件路径（务必放在持久化卷内） |
| `PASSWORD_LOGIN_TTL_HOURS` | `24` | 登录有效期（小时），票据过期后重新登录 |
| `PASSWORD_LOGIN_BASE_PATH` | 空 | 子路径部署前缀（如 `/mybili`，nginx 剥前缀时必填） |

## 3. 初始密码

首次访问登录页时自动生成强密码（32 字节随机），保存在密码文件中，
容器升级/重建不丢失（默认位于数据库同目录，即 compose 的持久化卷内）。

查看 / 设置 / 轮换密码：

```bash
docker exec -it mybili php artisan app:password-login            # 查看（不存在时自动生成）
docker exec -it mybili php artisan app:password-login --set='新密码'   # 指定密码（至少 8 位）
docker exec -it mybili php artisan app:password-login --rotate    # 轮换为新的随机强密码
```

## 4. 在设置页修改密码

开启后（且已登录），设置页出现 **安全** 分组，可修改登录密码；
功能未开启时该分组整体隐藏，修改接口返回 404，不暴露任何入口。

- 修改需输入正确的当前密码（防越权）；
- 新密码至少 8 位；
- **修改后所有已登录设备立即失效**，需重新登录。

## 5. 子路径部署（nginx 剥前缀）

若通过 `https://域名/mybili/` 之类的子路径访问（nginx 反代剥前缀），
需显式指定前缀，否则登录表单与跳转会 404：

```yaml
environment:
    PASSWORD_LOGIN_ENABLED: "true"
    PASSWORD_LOGIN_BASE_PATH: "/mybili"
```

根路径直连（`http://ip:5151/`）无需配置，保持留空即可。

## 6. 安全说明（公网环境）

- **防爆破**：登录与修改密码均按 IP 限流（每分钟 5 次），失败计数、成功即清；
- **密码存储**：仅保存在服务器本地文件（权限 0600、不在 Web 根下、不入数据库），
  校验为 SHA-256 定长比较（抗时序侧信道）；
- **登录票据**：HMAC 签名 cookie（`sso_ticket`），httpOnly + SameSite=Lax，
  https 自动置 secure 标志；伪造需先泄露 `APP_KEY`；
- **票据绑定密码指纹**：改密/轮换后旧票据立即失效，无需等待票据过期；
- **兼容 SSO**：若同时开启 `SSO_ENABLED`，门禁跳转保持 SSO 行为优先，
  密码登录可作为备用通道（`/auth/login` 始终可用）。

## 7. 性能与可靠性

- 门禁每请求仅一次 HMAC 校验（内存计算，零磁盘 IO）；仅"密码票据 + 功能开启"
  时多一次小文件读取（<0.1ms），对视频/弹幕/评论大库场景无磁盘压力；
- 密码写入采用"临时文件 + rename"原子替换，并发读写下不会读到半个密码；
- 无数据库迁移、无表结构变化，升级即用；关闭开关即恢复旧版裸奔行为。