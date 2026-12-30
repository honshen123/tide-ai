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
        'version' => '1.3.1',
        'docs'    => '/api/v1/openapi.json',
        'health'  => '/api/v1/health',
    ]);
});

Route::group('api/v1', function () {
    // 公共探针、支付回调与内部 HMAC 验签回调
    Route::get('health', 'api.InternalController/health');
    Route::get('openapi.json', 'api.InternalController/openapi');
    Route::get('dicts', 'api.AuthController/dicts');
    Route::get('public/site-config', 'api.AuthController/siteConfig');
    Route::get('brand/logo/:filename', 'admin.AdminController/serveBrandLogo');
    Route::get('public/template-cover/:filename', 'admin.AdminController/serveTemplateCover');
    Route::get('legal/documents', 'api.AuthController/legalDocuments');
    Route::post('leads/enterprise', 'api.AuthController/submitEnterpriseLead')
        ->middleware(RateLimitMiddleware::class, ['enterprise_lead', 10, 300]);
    Route::get('billing/plans', 'api.BillingController/plans');
    Route::post('payment/callback', 'api.BillingController/paymentCallback');
    Route::post('payment/callback/alipay', 'api.BillingController/alipayCallback');
    Route::post('payment/callback/wechat', 'api.BillingController/wechatCallback');
    Route::post('payment/stripe/webhook', 'api.BillingController/stripeCallback');
    Route::post('internal/worker/callback', 'api.InternalController/workerCallback');
    Route::post('internal/worker/heartbeat', 'api.InternalController/workerHeartbeat');

    // P1-012: 短时一次性签名凭证下载与 SSE 流（不接受长期 JWT Query）
    Route::get('downloads/asset/:id', 'api.AssetController/serveSignedAsset');
    Route::get('downloads/task/:id', 'api.TaskController/serveSignedZip');
    Route::get('tasks/stream', 'api.TaskController/stream');

    // 认证接口（防暴力限流）
    Route::post('auth/send-code', 'api.AuthController/sendCode')
        ->middleware(RateLimitMiddleware::class, ['send_code', 8, 60]);
    Route::post('auth/reset-password', 'api.AuthController/resetPassword')
        ->middleware(RateLimitMiddleware::class, ['reset_password', 8, 300]);
    Route::post('auth/register', 'api.AuthController/register')
        ->middleware(RateLimitMiddleware::class, ['register', 15, 60]);
    Route::post('auth/login', 'api.AuthController/login')
        ->middleware(RateLimitMiddleware::class, ['login', 20, 60]);

    // 需 Bearer JWT 登录接口组
    Route::group('', function () {
        // 用户、设备会话与团队管理
        Route::post('auth/logout', 'api.AuthController/logout');
        Route::get('user/profile', 'api.AuthController/profile');
        Route::put('user/profile', 'api.AuthController/updateProfile');
        Route::post('user/checkin', 'api.AuthController/checkin');
        Route::get('user/notices', 'api.AuthController/notices');
        Route::post('user/notices/read-all', 'api.AuthController/markAllNoticesRead');
        Route::post('user/notices/:id/read', 'api.AuthController/markNoticeRead');
        Route::get('user/devices', 'api.AuthController/loginDevices');
        Route::get('user/sessions', 'api.AuthController/sessions');
        Route::post('user/sessions/revoke-others', 'api.AuthController/revokeOtherSessions');
        Route::delete('user/sessions/:jti', 'api.AuthController/revokeSession');
        Route::get('user/team/invitations', 'api.AuthController/invitations');
        Route::post('user/team/invitations', 'api.AuthController/createInvitation');
        Route::delete('user/team/invitations/:id', 'api.AuthController/revokeInvitation');
        Route::get('user/team', 'api.AuthController/teamMembers');
        Route::post('user/team', 'api.AuthController/createTeamMember');
        Route::put('user/team/:id', 'api.AuthController/updateTeamMember');
        Route::delete('user/team/:id', 'api.AuthController/deleteTeamMember');
        Route::get('operations/trends', 'api.OperationsController/trends');

        // AI 创作工作台
        Route::post('generation/image', 'api.GenerationController/image');
        Route::post('generation/product-set', 'api.GenerationController/productSet');
        Route::post('generation/detail-page', 'api.GenerationController/detailPage');
        Route::post('generation/sku-batch', 'api.GenerationController/skuBatch');
        Route::get('generation/sku-template-xlsx', 'api.GenerationController/skuTemplateXlsx');
        Route::post('generation/sku-parse-excel', 'api.GenerationController/skuParseExcel');
        Route::post('generation/sku-export-errors', 'api.GenerationController/skuExportErrors');
        Route::post('generation/replicate', 'api.GenerationController/replicate');
        Route::post('generation/video', 'api.GenerationController/video');
        Route::post('generation/assist', 'api.GenerationController/assist');
        Route::get('generation/templates', 'api.GenerationController/templates');
        Route::post('generation/templates', 'api.GenerationController/createTemplate');
        Route::put('generation/templates/:id', 'api.GenerationController/updateTemplate');
        Route::delete('generation/templates/:id', 'api.GenerationController/deleteTemplate');
        Route::post('generation/templates/:id/favorite', 'api.GenerationController/toggleTemplateFavorite');
        Route::post('generation/templates/:id/use', 'api.GenerationController/recordTemplateUse');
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

        // 素材资产库（私有默认 + 签发一次性下载凭证 + 回收站恢复）
        Route::post('assets/upload', 'api.AssetController/upload');
        Route::post('assets/batch-delete', 'api.AssetController/batchDelete');
        Route::post('assets/batch-download', 'api.AssetController/batchDownload');
        Route::get('assets/folders', 'api.AssetController/folders');
        Route::post('assets/folders', 'api.AssetController/createFolder');
        Route::delete('assets/folders/:id', 'api.AssetController/deleteFolder');
        Route::get('assets/tags', 'api.AssetController/tags');
        Route::post('assets/tags', 'api.AssetController/createTag');
        Route::get('assets', 'api.AssetController/index');
        Route::get('assets/:id/preview', 'api.AssetController/preview');
        Route::get('assets/:id', 'api.AssetController/show');
        Route::put('assets/:id', 'api.AssetController/update');
        Route::delete('assets/:id', 'api.AssetController/delete');
        Route::post('assets/:id/favorite', 'api.AssetController/toggleFavorite');
        Route::post('assets/:id/download-token', 'api.AssetController/createDownloadToken');
        Route::post('assets/:id/restore', 'api.AssetController/restore');
        Route::put('assets/:id/visibility', 'api.AssetController/setVisibility');

        // 任务中心（签发短时 ZIP 下载与 SSE 流凭证）
        Route::post('tasks/stream-token', 'api.TaskController/createStreamToken');
        Route::post('tasks/batch-retry', 'api.TaskController/batchRetry');
        Route::post('tasks/batch-delete', 'api.TaskController/batchDelete');
        Route::get('tasks', 'api.TaskController/index');
        Route::get('tasks/:id/results', 'api.TaskController/results');
        Route::get('tasks/:id/download', 'api.TaskController/downloadZip');
        Route::post('tasks/:id/download-token', 'api.TaskController/createDownloadToken');
        Route::post('tasks/:id/subtasks/:subId/regenerate', 'api.TaskController/regenerateSubtask');
        Route::post('tasks/:id/results/:resultId/replace-asset', 'api.TaskController/replaceResultAsset');
        Route::post('tasks/:id/retry', 'api.TaskController/retry');
        Route::post('tasks/:id/cancel', 'api.TaskController/cancel');
        Route::get('tasks/:id', 'api.TaskController/show');

        // 积分与对账账本
        Route::get('credits/account', 'api.CreditController/account');
        Route::get('credits/transactions', 'api.CreditController/transactions');
        Route::get('credits/estimate', 'api.CreditController/estimate');
        Route::post('credits/estimate', 'api.CreditController/estimate');
        Route::get('credits/rules', 'api.CreditController/rules');
        Route::get('credits/reconcile', 'api.CreditController/reconcile');
        Route::get('credits/export', 'api.CreditController/exportCsv');

        // 套餐与充值订单（支持后台动态配置的支付渠道）
        Route::get('billing/channels', 'api.BillingController/channels');
        Route::post('billing/membership-orders', 'api.BillingController/createMembershipOrder')->middleware(RateLimitMiddleware::class, ['membership-order', 30, 60])->middleware(RbacMiddleware::class, 'workspace:billing');
        Route::post('billing/recharge-orders', 'api.BillingController/createRechargeOrder')->middleware(RateLimitMiddleware::class, ['recharge-order', 30, 60])->middleware(RbacMiddleware::class, 'workspace:billing');
        Route::get('billing/orders', 'api.BillingController/orders');
        Route::get('billing/invoices', 'api.BillingController/invoices');
        Route::post('billing/invoices', 'api.BillingController/createInvoice')->middleware(RbacMiddleware::class, 'workspace:billing');
        Route::post('billing/sandbox-confirm', 'api.BillingController/confirmSandbox');

        // AI 模型只读列表与管理员测试（精确权限 admin:model:manage）
        Route::get('models', 'api.ModelController/index');
        Route::get('models/available', 'api.ModelController/available');
        Route::post('models/test', 'api.ModelController/test')
            ->middleware(RbacMiddleware::class, 'admin:model:manage');

        // P1-010: SaaS 运营管理后台（每条路由精确绑定独立 RBAC 权限码）
        Route::group('admin', function () {
            Route::get('statistics', 'admin.AdminController/statistics')
                ->middleware(RbacMiddleware::class, 'admin:dashboard:view');

            Route::get('tenants', 'admin.AdminController/tenants')
                ->middleware(RbacMiddleware::class, 'admin:tenant:view');
            Route::post('tenants', 'admin.AdminController/createTenant')
                ->middleware(RbacMiddleware::class, 'admin:tenant:create');
            Route::get('tenants/:id', 'admin.AdminController/tenantDetail')
                ->middleware(RbacMiddleware::class, 'admin:tenant:view');
            Route::put('tenants/:id', 'admin.AdminController/updateTenant')
                ->middleware(RbacMiddleware::class, 'admin:tenant:edit');
            Route::get('leads', 'admin.AdminController/leads')
                ->middleware(RbacMiddleware::class, 'admin:tenant:view');
            Route::get('leads/summary', 'admin.AdminController/leadsSummary')
                ->middleware(RbacMiddleware::class, 'admin:tenant:view');
            Route::put('leads/:id', 'admin.AdminController/updateLead')
                ->middleware(RbacMiddleware::class, 'admin:tenant:edit');
            Route::post('membership/process-expirations', 'admin.AdminController/processMembershipExpirations')
                ->middleware(RbacMiddleware::class, 'admin:tenant:edit');
            Route::get('finance/reconcile', 'admin.AdminController/financeReconcile')
                ->middleware(RbacMiddleware::class, 'admin:credit:view');
            Route::get('finance/margin-audit', 'admin.AdminController/marginAudit')
                ->middleware(RbacMiddleware::class, 'admin:order:view');
            Route::get('finance/reconcile/export', 'admin.AdminController/exportFinanceReconcile')
                ->middleware(RbacMiddleware::class, 'admin:credit:view');
            Route::post('storage/gc', 'admin.AdminController/storageGc')
                ->middleware(RbacMiddleware::class, 'admin:system:view');

            Route::get('users', 'admin.AdminController/users')
                ->middleware(RbacMiddleware::class, 'admin:user:view');
            Route::post('users', 'admin.AdminController/createUser')
                ->middleware(RbacMiddleware::class, 'admin:user:create');
            Route::get('users/:id', 'admin.AdminController/userDetail')
                ->middleware(RbacMiddleware::class, 'admin:user:view');
            Route::put('users/:id', 'admin.AdminController/updateUser')
                ->middleware(RbacMiddleware::class, 'admin:user:edit');
            Route::delete('users/:id', 'admin.AdminController/deleteUser')
                ->middleware(RbacMiddleware::class, 'admin:user:disable');

            Route::get('roles', 'admin.AdminController/roles')
                ->middleware(RbacMiddleware::class, 'admin:user:view');
            Route::post('roles', 'admin.AdminController/createRole')
                ->middleware(RbacMiddleware::class, 'admin:user:edit');
            Route::put('roles/:id', 'admin.AdminController/updateRole')
                ->middleware(RbacMiddleware::class, 'admin:user:edit');
            Route::delete('roles/:id', 'admin.AdminController/deleteRole')
                ->middleware(RbacMiddleware::class, 'admin:user:edit');

            Route::get('models', 'admin.AdminController/models')
                ->middleware(RbacMiddleware::class, 'admin:model:view');
            Route::put('providers/:id', 'admin.AdminController/updateProvider')
                ->middleware(RbacMiddleware::class, 'admin:model:manage');
            Route::post('models', 'admin.AdminController/saveModel')
                ->middleware(RbacMiddleware::class, 'admin:model:manage');

            Route::get('tasks', 'admin.AdminController/tasks')
                ->middleware(RbacMiddleware::class, 'admin:task:view');
            Route::post('tasks/:taskNo/retry', 'admin.AdminController/retryTask')
                ->middleware(RbacMiddleware::class, 'admin:task:retry');
            Route::post('tasks/:taskNo/cancel', 'admin.AdminController/cancelTask')
                ->middleware(RbacMiddleware::class, 'admin:task:cancel');
            Route::get('outbox', 'admin.AdminController/outboxList')
                ->middleware(RbacMiddleware::class, 'admin:task:view');
            Route::post('outbox/dispatch', 'admin.AdminController/dispatchOutbox')
                ->middleware(RbacMiddleware::class, 'admin:task:retry');
            Route::post('outbox/:id/recover', 'admin.AdminController/recoverOutbox')
                ->middleware(RbacMiddleware::class, 'admin:task:retry');

            Route::get('credits', 'admin.AdminController/credits')
                ->middleware(RbacMiddleware::class, 'admin:credit:view');
            Route::post('credits/adjust', 'admin.AdminController/adjustCredits')
                ->middleware(RbacMiddleware::class, 'admin:credit:adjust');
            Route::put('credits/rules/:id', 'admin.AdminController/updateCreditRule')
                ->middleware(RbacMiddleware::class, 'admin:credit:adjust');

            Route::get('plans', 'admin.AdminController/plans')
                ->middleware(RbacMiddleware::class, 'admin:order:view');
            Route::post('plans', 'admin.AdminController/savePlan')
                ->middleware(RbacMiddleware::class, 'admin:order:refund');
            Route::get('recharge-packages', 'admin.AdminController/rechargePackages')
                ->middleware(RbacMiddleware::class, 'admin:order:view');
            Route::post('recharge-packages', 'admin.AdminController/saveRechargePackage')
                ->middleware(RbacMiddleware::class, 'admin:order:refund');
            Route::get('orders', 'admin.AdminController/orders')
                ->middleware(RbacMiddleware::class, 'admin:order:view');
            Route::post('orders/reconcile-pending', 'admin.AdminController/reconcilePendingOrders')
                ->middleware(RbacMiddleware::class, 'admin:order:view');
            Route::post('orders/:orderNo/sync', 'admin.AdminController/syncOrder')
                ->middleware(RbacMiddleware::class, 'admin:order:view');
            Route::post('orders/:orderNo/refund', 'admin.AdminController/refundOrder')
                ->middleware(RbacMiddleware::class, 'admin:order:refund');
            Route::get('invoices', 'admin.AdminController/invoices')
                ->middleware(RbacMiddleware::class, 'admin:order:view');
            Route::put('invoices/:id', 'admin.AdminController/reviewInvoice')
                ->middleware(RbacMiddleware::class, 'admin:order:refund');

            Route::get('assets', 'admin.AdminController/assets')
                ->middleware(RbacMiddleware::class, 'admin:system:view');
            Route::post('assets/:id/violation', 'admin.AdminController/markAssetViolation')
                ->middleware(RbacMiddleware::class, 'admin:system:edit');

            Route::get('settings', 'admin.AdminController/settings')
                ->middleware(RbacMiddleware::class, 'admin:system:view');
            Route::put('settings', 'admin.AdminController/saveSettings')
                ->middleware(RbacMiddleware::class, 'admin:system:edit');
            Route::post('settings/logo', 'admin.AdminController/uploadLogo')
                ->middleware(RbacMiddleware::class, 'admin:system:edit');
            Route::get('alerts', 'admin.AdminController/alerts')
                ->middleware(RbacMiddleware::class, 'admin:system:view');
            Route::post('alerts/test', 'admin.AdminController/testAlert')
                ->middleware(RbacMiddleware::class, 'admin:system:edit');
            Route::get('payment-channels', 'admin.AdminController/paymentChannels')
                ->middleware(RbacMiddleware::class, 'admin:order:view');
            Route::put('payment-channels/:id', 'admin.AdminController/updatePaymentChannel')
                ->middleware(RbacMiddleware::class, 'admin:system:edit');

            Route::get('templates', 'admin.AdminController/templates')
                ->middleware(RbacMiddleware::class, 'admin:template:view');
            Route::post('templates', 'admin.AdminController/saveTemplate')
                ->middleware(RbacMiddleware::class, 'admin:template:edit');
            Route::delete('templates/:id', 'admin.AdminController/deleteTemplate')
                ->middleware(RbacMiddleware::class, 'admin:template:edit');
            Route::post('templates/cover', 'admin.AdminController/uploadTemplateCover')
                ->middleware(RbacMiddleware::class, 'admin:template:edit');
        });
    })->middleware([JwtAuthMiddleware::class, OperationLogMiddleware::class]);
});
