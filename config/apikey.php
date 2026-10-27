<?php

/**
 * 接口 API Key 配置（自动化调用方凭证，如 Cookie 同步扩展）。
 *
 * 背景：密码登录/SSO 开启后站点有门禁，浏览器扩展等自动化调用方无法走
 * 交互式登录，Cookie 上传接口（/api/cookie/*）需凭 API Key 访问。
 *
 * 密钥保存在本地持久化目录（默认与主库同目录，即 compose 持久化卷内），
 * 首次查看/使用时自动生成，可在设置页或 `php artisan app:api-key` 管理。
 *
 * 可选环境变量：
 *   API_KEY_FILE=/data/api-key.txt   ← 密钥文件路径（默认主库同目录）
 */
return [
    // 密钥文件路径（空 = 默认主库同目录 api-key.txt）
    'file' => (string) env('API_KEY_FILE', ''),

    // 自定义密钥最短长度（自动生成为 43 位强随机）
    'min_length' => 16,
];