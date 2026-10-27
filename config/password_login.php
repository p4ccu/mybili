<?php

/**
 * 密码登录（非 SSO）配置 —— 简单的访问密码门禁。
 *
 * 全部由 docker-compose environment 驱动、默认关闭（向后兼容，零行为变化）：
 *   PASSWORD_LOGIN_ENABLED=true
 *   PASSWORD_LOGIN_FILE=/data/password-login.txt   ← 可选，密码文件（默认主库同目录）
 *   PASSWORD_LOGIN_TTL_HOURS=24                    ← 可选，登录有效期（小时）
 *   PASSWORD_LOGIN_BASE_PATH=/mybili               ← 可选，子路径部署前缀（nginx 剥前缀）
 *
 * 密码保存在本地持久化目录（默认与主库同目录，即 compose 持久化卷内），
 * 容器升级/重建不丢、不入数据库（大库场景零表写入）。首次启用自动生成
 * 强密码，可在设置页修改，或 `php artisan app:password-login` 查看/设置/轮换。
 */
return [
    // 开关：默认关闭。filter_var 兼容 compose 中 true/1/yes 等写法
    'enabled' => filter_var(env('PASSWORD_LOGIN_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    // 密码文件路径（空 = 默认主库同目录 password-login.txt，位于持久化卷内）
    'password_file' => (string) env('PASSWORD_LOGIN_FILE', ''),

    // 登录有效期（小时）：票据为 HMAC 签名 cookie，过期后重新登录
    'ttl_hours' => max(1, (int) env('PASSWORD_LOGIN_TTL_HOURS', 24)),

    // 子路径前缀（如 '/mybili'，根部署为空）：登录表单与跳转地址都要带此前缀，
    // 否则 nginx 剥前缀部署下 Location 丢失前缀导致 404
    'base_path' => rtrim((string) env('PASSWORD_LOGIN_BASE_PATH', ''), '/'),
];