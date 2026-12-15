<?php
declare(strict_types=1);

use app\middleware\JwtAuthMiddleware;
use app\middleware\OperationLogMiddleware;
use app\middleware\RateLimitMiddleware;
use app\middleware\RbacMiddleware;
use think\facade\Route;

Route::get('/', function () {
    return json([
        'name'    => 'TIDE 潮汐 AI 电商内容工作台 API',
        'version' => '1.0.0',
        'docs'    => '/api/v1/openapi.json',
        'health'  => '/api/v1/health',
    ]);
});

Route::group('api/v1', function () {
    // 公共/系统探针与回调（无须登录）
    Route::get('health', 'api.InternalController/health');
    Route::get('openapi.json', 'api.InternalController/openapi');
    Route::get('dicts', 'api.AuthController/dicts');
    Route::get('billing/plans', 'api.BillingController/plans');
    Route::post('payment/callback', 'api.BillingController/paymentCallback');
    Route::post('internal/worker/callback', 'api.InternalController/workerCallback');
    Route::post('internal/worker/heartbeat', 'api.InternalController/workerHeartbeat');

    // 认证接口（含登录防暴力限流）
    Route::post('auth/register', 'api.AuthController/register')
        ->middleware(RateLimitMiddleware::class, ['register', 15, 60]);
    Route::post('auth/login', 'api.AuthController/login')
        ->middleware(RateLimitMiddleware::class, ['login', 20, 60]);

    // 需登录接口组（强制 JWT + 租户隔离 + 操作审计）
    Route::group('', function () {
        // 用户与账号
        Route::post('auth/logout', 'api.AuthController/logout');
        Route::get('user/profile', 'api.AuthController/profile');
        Route::put('user/profile', 'api.AuthController/updateProfile');
        Route::post('user/checkin', 'api.AuthController/checkin');
        Route::get('user/notices', 'api.AuthController/notices');
        Route::post('user/notices/:id/read', 'api.AuthController/markNoticeRead');
        Route::get('user/devices', 'api.AuthController/loginDevices');
        Route::get('user/team', 'api.AuthController/teamMembers');

        // 创作工作台
        Route::post('generation/image', 'api.GenerationController/image');
        Route::post('generation/product-set', 'api.GenerationController/productSet');
        Route::post('generation/detail-page', 'api.GenerationController/detailPage');
        Route::post('generation/sku-batch', 'api.GenerationController/skuBatch');
        Route::post('generation/replicate', 'api.GenerationController/replicate');
        Route::post('generation/video', 'api.GenerationController/video');
        Route::post('generation/assist', 'api.GenerationController/assist');
        Route::get('generation/templates', 'api.GenerationController/templates');
        Route::get('generation/history', 'api.GenerationController/history');
        Route::get('generation/:id', 'api.GenerationController/show');
        Route::post('generation/:id/retry', 'api.GenerationController/retry');
        Route::post('generation/:id/cancel', 'api.GenerationController/cancel');

        // AI Agent 与技能中心
        Route::get('agent/skills', 'api.AgentController/skills');
        Route::get('agent/conversations', 'api.AgentController/conversations');
        Route::get('agent/conversations/:no', 'api.AgentController/conversationDetail');
        Route::delete('agent/conversations/:no', 'api.AgentController/deleteConversation');
        Route::post('agent/chat', 'api.AgentController/chat');

        // 资产库
        Route::post('assets/upload', 'api.AssetController/upload');
        Route::post('assets/batch-delete', 'api.AssetController/batchDelete');
        Route::post('assets/batch-download', 'api.AssetController/batchDownload');
        Route::get('assets/batch-download', 'api.AssetController/batchDownload');
        Route::get('assets/folders', 'api.AssetController/folders');
        Route::post('assets/folders', 'api.AssetController/createFolder');
        Route::delete('assets/folders/:id', 'api.AssetController/deleteFolder');
        Route::get('assets/tags', 'api.AssetController/tags');
        Route::post('assets/tags', 'api.AssetController/createTag');
        Route::get('assets', 'api.AssetController/index');
        Route::get('assets/:id', 'api.AssetController/show');
        Route::put('assets/:id', 'api.AssetController/update');
        Route::delete('assets/:id', 'api.AssetController/delete');
        Route::post('assets/:id/favorite', 'api.AssetController/toggleFavorite');

        // 任务中心
        Route::get('tasks/stream', 'api.TaskController/stream');
        Route::post('tasks/batch-retry', 'api.TaskController/batchRetry');
        Route::post('tasks/batch-delete', 'api.TaskController/batchDelete');
        Route::get('tasks', 'api.TaskController/index');
        Route::get('tasks/:id/results', 'api.TaskController/results');
        Route::get('tasks/:id/download', 'api.TaskController/downloadZip');
        Route::post('tasks/:id/retry', 'api.TaskController/retry');
        Route::post('tasks/:id/cancel', 'api.TaskController/cancel');
        Route::get('tasks/:id', 'api.TaskController/show');

        // 积分系统
        Route::get('credits/account', 'api.CreditController/account');
        Route::get('credits/transactions', 'api.CreditController/transactions');
        Route::get('credits/estimate', 'api.CreditController/estimate');
        Route::post('credits/estimate', 'api.CreditController/estimate');
        Route::get('credits/rules', 'api.CreditController/rules');

        // 套餐与充值订单
        Route::post('billing/membership-orders', 'api.BillingController/createMembershipOrder');
        Route::post('billing/recharge-orders', 'api.BillingController/createRechargeOrder');
        Route::get('billing/orders', 'api.BillingController/orders');
        Route::post('billing/sandbox-confirm', 'api.BillingController/confirmSandbox');

        // AI 模型列表（只读，不含密钥）
        Route::get('models', 'api.ModelController/index');
        Route::get('models/available', 'api.ModelController/available');

        // 仅管理员可调用的模型连通性测试
        Route::post('models/test', 'api.ModelController/test')
            ->middleware(RbacMiddleware::class, 'admin:models');

        // SaaS 运营管理后台（强制 RBAC admin 权限校验）
        Route::group('admin', function () {
            Route::get('statistics', 'admin.AdminController/statistics');
            Route::get('tenants', 'admin.AdminController/tenants');
            Route::put('tenants/:id', 'admin.AdminController/updateTenant');
            Route::get('users', 'admin.AdminController/users');
            Route::put('users/:id', 'admin.AdminController/updateUser');
            Route::get('models', 'admin.AdminController/models');
            Route::put('providers/:id', 'admin.AdminController/updateProvider');
            Route::post('models', 'admin.AdminController/saveModel');
            Route::get('tasks', 'admin.AdminController/tasks');
            Route::post('tasks/:taskNo/retry', 'admin.AdminController/retryTask');
            Route::post('tasks/:taskNo/cancel', 'admin.AdminController/cancelTask');
            Route::get('credits', 'admin.AdminController/credits');
            Route::post('credits/adjust', 'admin.AdminController/adjustCredits');
            Route::put('credits/rules/:id', 'admin.AdminController/updateCreditRule');
            Route::get('plans', 'admin.AdminController/plans');
            Route::post('plans', 'admin.AdminController/savePlan');
            Route::get('orders', 'admin.AdminController/orders');
            Route::post('orders/:orderNo/refund', 'admin.AdminController/refundOrder');
            Route::get('assets', 'admin.AdminController/assets');
            Route::post('assets/:id/violation', 'admin.AdminController/markAssetViolation');
            Route::get('settings', 'admin.AdminController/settings');
            Route::put('settings', 'admin.AdminController/saveSettings');
        })->middleware(RbacMiddleware::class, 'admin');
    })->middleware([JwtAuthMiddleware::class, OperationLogMiddleware::class]);
});
