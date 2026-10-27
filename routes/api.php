<?php

use App\Http\Controllers\CookieController;
use App\Http\Controllers\DownloadQueueController;
use App\Http\Controllers\FavController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\SystemController;
use App\Http\Controllers\VideoController;
use Illuminate\Support\Facades\Route;

Route::apiResource('/fav', FavController::class)->only(['show', 'index']);
Route::post('/fav/reorder', [FavController::class, 'reorder']);
Route::get('/fav/{id}/videos', [FavController::class, 'videos']);
Route::get('/videos/{id}', [VideoController::class, 'show']);
Route::get('/videos', [VideoController::class, 'index']);
Route::delete('/videos/{id}', [VideoController::class, 'destroy']);
Route::post('/videos/{id}/danmaku/refresh', [VideoController::class, 'refreshDanmaku']);
Route::get('/danmaku', [VideoController::class, 'danmaku']);
Route::get('/progress', [VideoController::class, 'progress']);
Route::get('/cookie/exist', [CookieController::class, 'checkFileExist']);
Route::get('/cookie/status', [CookieController::class, 'checkCookieValid']);
Route::post('/cookie/upload', [CookieController::class, 'uploadCookieFile']);
Route::get('/settings', [SettingsController::class, 'getSettings']);
Route::post('/settings', [SettingsController::class, 'saveSettings']);
// 安全设置状态（设置页据此显示"安全"分组与卡片：密码登录/SSO/接口 API Key）
Route::get('/settings/security/status', [SettingsController::class, 'securityStatus']);
// 密码登录（非 SSO）：修改密码（需当前密码；未开启 404，不在设置页暴露）
Route::post('/settings/password-login', [SettingsController::class, 'changePasswordLogin']);
// 接口 API Key（Cookie 等自动化接口凭证）：查看 / 轮换（密码登录或 SSO 开启时可用）
Route::get('/settings/api-key', [SettingsController::class, 'getApiKey']);
Route::post('/settings/api-key/rotate', [SettingsController::class, 'rotateApiKey']);
Route::post('/settings/test-telegram', [SettingsController::class, 'testTelegramConnection']);
// 定时任务注册表元数据（任务名/中文说明/默认频率/当前配置），供定时任务配置页使用
Route::get('/system/scheduled-tasks', [SettingsController::class, 'scheduledTasks']);
// 邮件推送测试发送（第22项）
Route::post('/settings/test-mail', [SettingsController::class, 'testMailConnection']);

Route::apiResource('/subscription', SubscriptionController::class)->only(['index', 'store', 'update', 'destroy', 'show']);

// 显示系统校准信息
Route::get('/system/info', [SystemController::class, 'getSystemInfo']);
// 系统日志接口
Route::get('/system/logs', [SystemController::class, 'logs']);
// 系统日志清空接口
Route::post('/system/logs/clear', [SystemController::class, 'clearLogs']);
// 系统运维：队列积压查询
Route::get('/system/queue-stats', [SystemController::class, 'queueStats']);
// 执行系统维护命令
Route::post('/system/maintenance/run-command', [SystemController::class, 'runMaintenanceCommand']);
// 获取运维工具箱元数据（动态下拉框数据）
Route::get('/system/maintenance/metadata', [SystemController::class, 'getMaintenanceMetadata']);

// 获取视频评论
Route::get('/videos/{id}/comments', [VideoController::class, 'comments']);
// 获取指定主评论下的追加子评论
Route::get('/comments/{rootId}/replies', [VideoController::class, 'replies']);
// 获取视频标签的路由
Route::get('/videos/{id}/tags', [VideoController::class, 'tags']);

// 手动更新路由
Route::post('/videos/{id}/update-danmaku', [VideoController::class, 'updateDanmaku']);
Route::post('/videos/{id}/update-comments', [VideoController::class, 'updateComments']);
Route::post('/videos/{id}/update-stats', [VideoController::class, 'updateStats']);
Route::get('/system/media-usage', [SystemController::class, 'getMediaUsage']);

// 下载队列管理
Route::get('/download-queue', [DownloadQueueController::class, 'index']);
Route::get('/download-queue/stat', [DownloadQueueController::class, 'stat']);
Route::post('/download-queue/{id}/cancel', [DownloadQueueController::class, 'cancel']);
Route::post('/download-queue/{id}/retry', [DownloadQueueController::class, 'retry']);
Route::post('/download-queue/{id}/priority', [DownloadQueueController::class, 'priority']);
