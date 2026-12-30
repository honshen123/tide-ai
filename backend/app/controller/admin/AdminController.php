<?php
declare(strict_types=1);

namespace app\controller\admin;

use app\common\ApiResponse;
use app\common\BizException;
use app\common\IdGenerator;
use app\common\RedisClient;
use app\service\CreditService;
use app\service\ModelCenterService;
use app\service\TaskQueueService;
use think\facade\Db;
use think\Request;
use think\Response;
use Throwable;

class AdminController
{
    public function statistics(): Response
    {
        $today = date('Y-m-d');
        $todayStart = $today . ' 00:00:00';

        $totalTenants = (int)Db::name('sys_tenant')->whereNull('deleted_at')->count();
        $totalUsers = (int)Db::name('sys_user')->whereNull('deleted_at')->count();
        $activeUsers = (int)Db::name('sys_user')->where('last_login_at', '>=', date('Y-m-d H:i:s', strtotime('-7 days')))->count();

        $todayTasks = (int)Db::name('ai_generation_task')->where('created_at', '>=', $todayStart)->count();
        $todaySuccessTasks = (int)Db::name('ai_generation_task')
            ->where('created_at', '>=', $todayStart)
            ->whereIn('status', ['succeeded', 'partial_success'])
            ->count();
        $todayImages = (int)Db::name('ai_generation_result')
            ->where('created_at', '>=', $todayStart)
            ->where('result_type', 'image')
            ->count();
        $todayVideos = (int)Db::name('ai_generation_result')
            ->where('created_at', '>=', $todayStart)
            ->where('result_type', 'video')
            ->count();

        $allTasks = (int)Db::name('ai_generation_task')->count();
        $allSuccess = (int)Db::name('ai_generation_task')->whereIn('status', ['succeeded', 'partial_success'])->count();
        $successRate = $allTasks > 0 ? round(($allSuccess / $allTasks) * 100, 2) : 100.0;

        $aiCallCount = (int)Db::name('ai_model_call_log')->count();
        $aiTotalCost = (float)Db::name('ai_model_call_log')->sum('estimated_cost');
        $creditsConsumed = (int)Db::name('credit_account')->sum('total_consumed');
        $paymentRevenueQuery = Db::name('payment_transaction')->where('status', 'succeeded');
        if (\app\common\SecurityConfig::isProduction()) { $paymentRevenueQuery->where('channel', '<>', 'sandbox'); }
        $rechargeRevenue = (float)$paymentRevenueQuery->sum('amount');
        $grossProfit = round($rechargeRevenue - $aiTotalCost, 2);
        $storageUsedBytes = (int)Db::name('sys_tenant')->sum('storage_used_bytes');

        // 7日趋势
        $trend = Db::name('statistics_daily')
            ->where('stat_date', '>=', date('Y-m-d', strtotime('-6 days')))
            ->order('stat_date', 'asc')
            ->select()
            ->toArray();

        $modelCosts = Db::name('statistics_model_cost')
            ->field('model_code, SUM(call_count) as calls, SUM(success_count) as successes, SUM(total_cost) as total_cost, AVG(avg_latency_ms) as avg_latency')
            ->group('model_code')
            ->select()
            ->toArray();

        return ApiResponse::success([
            'summary' => [
                'total_tenants'       => $totalTenants,
                'total_users'         => $totalUsers,
                'active_users_7d'     => $activeUsers,
                'today_tasks'         => $todayTasks,
                'today_success_tasks' => $todaySuccessTasks,
                'today_images'        => $todayImages,
                'today_videos'        => $todayVideos,
                'success_rate'        => $successRate,
                'ai_call_count'       => $aiCallCount,
                'ai_total_cost'       => round($aiTotalCost, 4),
                'credits_consumed'    => $creditsConsumed,
                'recharge_revenue'    => round($rechargeRevenue, 2),
                'gross_profit'        => $grossProfit,
                'gross_profit_is_estimated' => true,
                'cost_accounting_note' => '已收款减预估模型成本；不代表实际会计利润，未含其他运营成本',
                'storage_used_bytes'  => $storageUsedBytes,
            ],
            'daily_trend' => $trend,
            'model_costs' => $modelCosts,
        ]);
    }

    public function tenants(Request $request): Response
    {
        $page = max(1, (int)$request->get('page', 1));
        $pageSize = max(1, min(100, (int)$request->get('page_size', 20)));
        $query = Db::name('sys_tenant')
            ->alias('t')
            ->leftJoin('membership_plan p', 'p.id = t.plan_id')
            ->leftJoin('credit_account c', 'c.tenant_id = t.id')
            ->whereNull('t.deleted_at');

        if ($kw = trim((string)$request->get('keyword', ''))) {
            $query->where(function ($q) use ($kw) {
                $q->whereLike('t.name', "%{$kw}%")->whereOrLike('t.tenant_code', "%{$kw}%");
            });
        }
        $total = (int)(clone $query)->count();
        $items = $query->field('t.*, p.name as plan_name, c.available_credits, c.frozen_credits, c.total_consumed')
            ->order('t.id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();
        return ApiResponse::paginated($items, $total, $page, $pageSize);
    }

    public function createTenant(Request $request): Response
    {
        $name = trim((string)$request->param('name', ''));
        $username = trim((string)$request->param('username', ''));
        $email = strtolower(trim((string)$request->param('email', '')));
        $password = (string)$request->param('password', '');
        $nickname = trim((string)$request->param('nickname', '')) ?: $username;
        $contactName = trim((string)$request->param('contact_name', '')) ?: $nickname;
        $contactPhone = trim((string)$request->param('contact_phone', ''));
        $industry = trim((string)$request->param('industry', ''));
        $planId = (int)$request->param('plan_id', 0);
        $planExpireAt = trim((string)$request->param('plan_expire_at', ''));
        $initialCredits = max(0, (int)$request->param('initial_credits', 0));
        $status = (int)$request->param('status', 1) === 1 ? 1 : 0;
        $auditStatus = trim((string)$request->param('audit_status', 'approved')) ?: 'approved';
        if (!in_array($auditStatus, ['pending', 'approved', 'rejected'], true)) {
            $auditStatus = 'approved';
        }
        $sendWelcomeEmail = (bool)$request->param('send_welcome_email', false);

        if ($name === '' || mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            throw new BizException('商家名称长度需在 2 至 100 个字符之间', 42263, 422);
        }
        if ($username === '' || strlen($username) < 3 || strlen($username) > 50 || !preg_match('/^[a-zA-Z0-9_.-]+$/', $username)) {
            throw new BizException('主管理员账号需为 3~50 位字母、数字或下划线组合', 42264, 422);
        }
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new BizException('请输入有效的主管理员邮箱', 42261, 422);
        }
        if (strlen($password) < 8) {
            throw new BizException('初始密码长度不能少于 8 位', 42262, 422);
        }

        if (Db::name('sys_user')->where('username', $username)->find()) {
            throw new BizException('该登录账号已被占用', 40901, 409);
        }
        if (Db::name('sys_user')->where('email', $email)->find()) {
            throw new BizException('该邮箱已被注册', 40902, 409);
        }

        $plan = $planId > 0
            ? Db::name('membership_plan')->where('id', $planId)->find()
            : Db::name('membership_plan')->where('code', 'free')->find();
        if (!$plan) {
            $plan = Db::name('membership_plan')->order('id', 'asc')->find();
        }
        $resolvedPlanId = $plan ? (int)$plan['id'] : 1;
        $defaultStorageBytes = ($plan ? (int)$plan['storage_quota_gb'] : 5) * 1024 * 1024 * 1024;
        $defaultConcurrency = $plan ? (int)$plan['max_concurrency'] : 2;
        $defaultMaxMembers = $plan ? (int)$plan['max_team_members'] : 1;

        $maxConcurrency = $request->has('max_concurrency') && (int)$request->param('max_concurrency') > 0
            ? (int)$request->param('max_concurrency')
            : $defaultConcurrency;
        $maxMembers = $request->has('max_members') && (int)$request->param('max_members') > 0
            ? (int)$request->param('max_members')
            : $defaultMaxMembers;
        $storageQuotaBytes = $request->has('storage_quota_gb') && (int)$request->param('storage_quota_gb') > 0
            ? (int)$request->param('storage_quota_gb') * 1024 * 1024 * 1024
            : $defaultStorageBytes;

        if ($planExpireAt === '') {
            $planExpireAt = date('Y-m-d H:i:s', strtotime('+30 days'));
        } elseif (strlen($planExpireAt) === 10) {
            $planExpireAt .= ' 23:59:59';
        }

        $operatorId = (int)($request->userId ?? 0);
        $creditService = new CreditService();

        $created = Db::transaction(function () use (
            $name, $username, $email, $password, $nickname, $contactName, $contactPhone, $industry,
            $resolvedPlanId, $planExpireAt, $storageQuotaBytes, $maxConcurrency, $maxMembers,
            $status, $auditStatus, $initialCredits, $operatorId, $creditService
        ) {
            $now = date('Y-m-d H:i:s');
            $tenantCode = 'MCH_' . strtoupper(bin2hex(random_bytes(4)));

            $tenantId = (int)Db::name('sys_tenant')->insertGetId([
                'tenant_code'         => $tenantCode,
                'name'                => $name,
                'contact_name'        => $contactName,
                'contact_phone'       => $contactPhone !== '' ? $contactPhone : null,
                'contact_email'       => $email,
                'industry'            => $industry !== '' ? $industry : null,
                'audit_status'        => $auditStatus,
                'plan_id'             => $resolvedPlanId,
                'plan_expire_at'      => $planExpireAt,
                'storage_quota_bytes' => $storageQuotaBytes,
                'storage_used_bytes'  => 0,
                'max_concurrency'     => $maxConcurrency,
                'max_members'         => $maxMembers,
                'status'              => $status,
                'created_at'          => $now,
                'updated_at'          => $now,
            ]);

            $userId = (int)Db::name('sys_user')->insertGetId([
                'tenant_id'      => $tenantId,
                'username'       => $username,
                'email'          => $email,
                'phone'          => $contactPhone !== '' ? $contactPhone : null,
                'password_hash'  => password_hash($password, PASSWORD_BCRYPT),
                'nickname'       => $nickname,
                'is_super_admin' => 0,
                'status'         => $status,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);

            Db::name('sys_tenant_user')->insert([
                'tenant_id'   => $tenantId,
                'user_id'     => $userId,
                'is_owner'    => 1,
                'member_role' => 'owner',
                'status'      => $status,
                'created_at'  => $now,
                'updated_at'  => $now,
            ]);

            $merchantRole = Db::name('sys_role')->where('code', 'merchant_owner')->find();
            if ($merchantRole) {
                Db::name('sys_user_role')->insert([
                    'user_id'    => $userId,
                    'role_id'    => (int)$merchantRole['id'],
                    'created_at' => $now,
                ]);
            }

            Db::name('credit_account')->insert([
                'tenant_id'         => $tenantId,
                'available_credits' => 0,
                'frozen_credits'    => 0,
                'total_recharged'   => 0,
                'total_consumed'    => 0,
                'total_gifted'      => 0,
                'version'           => 1,
                'created_at'        => $now,
                'updated_at'        => $now,
            ]);

            if ($initialCredits > 0) {
                $creditService->grantCredits(
                    $tenantId,
                    $operatorId > 0 ? $operatorId : $userId,
                    'admin_adjust',
                    $initialCredits,
                    'admin_create_tenant',
                    $tenantCode,
                    '平台管理员开户赠送初始积分',
                    "admin_create_tenant:{$tenantId}"
                );
            }

            Db::name('system_notice')->insert([
                'tenant_id'   => $tenantId,
                'user_id'     => $userId,
                'title'       => '商家空间已开通',
                'content'     => $initialCredits > 0
                    ? "您的商家空间已由平台开通，已发放 {$initialCredits} 初始积分，欢迎登录开始创作。"
                    : '您的商家空间已由平台开通，欢迎登录开始创作。',
                'notice_type' => 'system',
                'is_read'     => 0,
                'created_at'  => $now,
            ]);

            $today = date('Y-m-d');
            Db::execute(
                'INSERT INTO statistics_daily (stat_date, new_tenants) VALUES (?, 1) ON DUPLICATE KEY UPDATE new_tenants = new_tenants + 1',
                [$today]
            );

            return [
                'tenant_id'   => $tenantId,
                'tenant_code' => $tenantCode,
                'owner_id'    => $userId,
            ];
        });

        $emailSent = false;
        if ($sendWelcomeEmail) {
            try {
                $mail = new \app\service\MailService();
                $siteName = (string)(Db::name('system_config')->where('config_key', 'site_name')->value('config_value') ?: 'TIDE 潮汐');
                $subject = "【{$siteName}】您的商家空间已开通";
                $html = "<p>您好，{$contactName}：</p>"
                    . "<p>您的商家空间「<strong>" . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . "</strong>」已开通。</p>"
                    . "<p>登录账号：<code>" . htmlspecialchars($username, ENT_QUOTES, 'UTF-8') . "</code><br/>"
                    . "登录邮箱：<code>" . htmlspecialchars($email, ENT_QUOTES, 'UTF-8') . "</code><br/>"
                    . "初始密码：<code>" . htmlspecialchars($password, ENT_QUOTES, 'UTF-8') . "</code></p>"
                    . "<p>为保障账号安全，请登录后及时修改密码。</p>";
                $res = $mail->send($email, $subject, $html);
                $emailSent = !empty($res['sent']);
            } catch (Throwable $e) {
                $emailSent = false;
            }
        }

        $tenantRow = Db::name('sys_tenant')->where('id', $created['tenant_id'])->find();
        return ApiResponse::success([
            'tenant'     => $tenantRow,
            'owner'      => [
                'id'       => $created['owner_id'],
                'username' => $username,
                'email'    => $email,
                'nickname' => $nickname,
            ],
            'email_sent' => $emailSent,
        ], '商家开户成功', 201);
    }

    public function tenantDetail(int $id): Response
    {
        $tenant = Db::name('sys_tenant')
            ->alias('t')
            ->leftJoin('membership_plan p', 'p.id = t.plan_id')
            ->leftJoin('credit_account c', 'c.tenant_id = t.id')
            ->where('t.id', $id)
            ->whereNull('t.deleted_at')
            ->field('t.*, p.name as plan_name, c.available_credits, c.frozen_credits, c.total_recharged, c.total_consumed, c.total_gifted')
            ->find();
        if (!$tenant) {
            throw new BizException('商家不存在', 40460, 404);
        }
        $memberCount = (int)Db::name('sys_tenant_user')->where('tenant_id', $id)->count();
        $taskCount = (int)Db::name('ai_generation_task')->where('tenant_id', $id)->whereNull('deleted_at')->count();
        $assetCount = (int)Db::name('asset_file')->where('tenant_id', $id)->whereNull('deleted_at')->count();
        $members = Db::name('sys_tenant_user')
            ->alias('tu')
            ->join('sys_user u', 'u.id = tu.user_id')
            ->where('tu.tenant_id', $id)
            ->whereNull('u.deleted_at')
            ->field('u.id, u.username, u.nickname, u.email, tu.member_role, tu.is_owner, u.status, u.last_login_at')
            ->limit(20)
            ->select()
            ->toArray();

        $tenant['member_count'] = $memberCount;
        $tenant['task_count'] = $taskCount;
        $tenant['asset_count'] = $assetCount;
        $tenant['members'] = $members;
        return ApiResponse::success($tenant);
    }

    public function updateTenant(Request $request, int $id): Response
    {
        $tenant = Db::name('sys_tenant')->where('id', $id)->find();
        if (!$tenant) {
            throw new BizException('商家不存在', 40460, 404);
        }
        $update = ['updated_at' => date('Y-m-d H:i:s')];
        foreach (['name', 'contact_name', 'contact_phone', 'contact_email', 'industry', 'audit_status', 'status', 'plan_id', 'max_concurrency', 'max_members', 'storage_quota_bytes', 'plan_expire_at'] as $field) {
            if ($request->has($field)) {
                $val = $request->param($field);
                if ($field === 'plan_expire_at' && is_string($val)) {
                    $val = trim($val);
                    if ($val === '') {
                        $val = null;
                    } elseif (strlen($val) === 10) {
                        $val .= ' 23:59:59';
                    }
                }
                $update[$field] = $val;
            }
        }
        Db::name('sys_tenant')->where('id', $id)->update($update);
        return ApiResponse::success(Db::name('sys_tenant')->where('id', $id)->find(), '商家信息已更新');
    }

    public function users(Request $request): Response
    {
        $page = max(1, (int)$request->get('page', 1));
        $pageSize = max(1, min(100, (int)$request->get('page_size', 20)));
        $query = Db::name('sys_user')
            ->alias('u')
            ->leftJoin('sys_tenant t', 't.id = u.tenant_id')
            ->whereNull('u.deleted_at');
        if ($kw = trim((string)$request->get('keyword', ''))) {
            $query->where(function ($q) use ($kw) {
                $q->whereLike('u.username', "%{$kw}%")->whereOrLike('u.email', "%{$kw}%")->whereOrLike('u.nickname', "%{$kw}%");
            });
        }
        $total = (int)(clone $query)->count();
        $items = $query->field('u.id,u.tenant_id,u.username,u.email,u.phone,u.nickname,u.is_super_admin,u.last_login_at,u.last_login_ip,u.status,u.created_at,t.name as tenant_name')
            ->order('u.id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        $userIds = array_column($items, 'id');
        $roleMap = [];
        if (!empty($userIds)) {
            $urRows = Db::name('sys_user_role')
                ->alias('ur')
                ->join('sys_role r', 'r.id = ur.role_id')
                ->whereIn('ur.user_id', $userIds)
                ->field('ur.user_id, r.id as role_id, r.code, r.name')
                ->select()
                ->toArray();
            foreach ($urRows as $ur) {
                $uid = (int)$ur['user_id'];
                $roleMap[$uid]['ids'][] = (int)$ur['role_id'];
                $roleMap[$uid]['names'][] = (string)$ur['name'];
            }
        }
        foreach ($items as &$it) {
            $uid = (int)$it['id'];
            $it['role_ids'] = $roleMap[$uid]['ids'] ?? [];
            $it['role_names'] = $roleMap[$uid]['names'] ?? [];
        }
        unset($it);

        $roles = Db::name('sys_role')->where('status', 1)->order('id', 'asc')->select()->toArray();
        return ApiResponse::paginated($items, $total, $page, $pageSize, ['roles' => $roles]);
    }

    public function createUser(Request $request): Response
    {
        $username = trim((string)$request->param('username', ''));
        $email = strtolower(trim((string)$request->param('email', '')));
        $password = (string)$request->param('password', '');
        $nickname = trim((string)$request->param('nickname', '')) ?: $username;
        $phone = trim((string)$request->param('phone', ''));
        $accountType = trim((string)$request->param('account_type', 'platform_admin'));
        if (!in_array($accountType, ['platform_admin', 'merchant_member'], true)) {
            $accountType = 'platform_admin';
        }
        $status = (int)$request->param('status', 1) === 1 ? 1 : 0;
        $memberRole = trim((string)$request->param('member_role', 'member'));
        if (!in_array($memberRole, ['admin', 'operator', 'member'], true)) {
            $memberRole = 'member';
        }

        if ($username === '' || strlen($username) < 3 || strlen($username) > 50 || !preg_match('/^[a-zA-Z0-9_.-]+$/', $username)) {
            throw new BizException('登录账号需为 3~50 位字母、数字或下划线组合', 42264, 422);
        }
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new BizException('邮箱格式不正确', 42261, 422);
        }
        if (strlen($password) < 8) {
            throw new BizException('初始密码长度不能少于 8 位', 42262, 422);
        }
        if (Db::name('sys_user')->where('username', $username)->find()) {
            throw new BizException('该登录账号已被占用', 40901, 409);
        }
        if (Db::name('sys_user')->where('email', $email)->find()) {
            throw new BizException('该邮箱已被注册', 40902, 409);
        }

        $tenantId = (int)$request->param('tenant_id', 0);
        if ($accountType === 'merchant_member') {
            if ($tenantId <= 0) {
                throw new BizException('创建商家子账号时必须指定归属商家', 42265, 422);
            }
        } else {
            if ($tenantId <= 0) {
                $tenantId = (int)($request->tenantId ?? 1);
            }
        }
        $tenant = Db::name('sys_tenant')->where('id', $tenantId)->whereNull('deleted_at')->find();
        if (!$tenant) {
            throw new BizException('指定的归属商家不存在', 40460, 404);
        }

        $roleIds = [];
        if ($request->has('role_ids') && is_array($request->param('role_ids'))) {
            $roleIds = array_values(array_unique(array_filter(array_map('intval', $request->param('role_ids')))));
        } elseif ($request->has('role_id') && (int)$request->param('role_id') > 0) {
            $roleIds = [(int)$request->param('role_id')];
        }

        if ($accountType === 'merchant_member' && empty($roleIds)) {
            $defaultMerchantRoleId = (int)Db::name('sys_role')->where('code', 'merchant_member')->value('id');
            if ($defaultMerchantRoleId > 0) {
                $roleIds = [$defaultMerchantRoleId];
            }
        }

        if (!empty($roleIds)) {
            $isSuper = (int)($request->authUser['is_super_admin'] ?? 0) === 1;
            $targetRoles = Db::name('sys_role')->whereIn('id', $roleIds)->select()->toArray();
            if (count($targetRoles) !== count($roleIds)) {
                throw new BizException('部分目标角色不存在', 40462, 404);
            }
            foreach ($targetRoles as $tr) {
                if (!$isSuper && $tr['code'] === 'super_admin') {
                    throw new BizException('仅平台超级管理员可分配超级管理员角色', 40360, 403);
                }
            }
        }

        $userId = Db::transaction(function () use (
            $tenantId, $username, $email, $phone, $password, $nickname,
            $status, $accountType, $memberRole, $roleIds
        ) {
            $now = date('Y-m-d H:i:s');
            $uid = (int)Db::name('sys_user')->insertGetId([
                'tenant_id'      => $tenantId,
                'username'       => $username,
                'email'          => $email,
                'phone'          => $phone !== '' ? $phone : null,
                'password_hash'  => password_hash($password, PASSWORD_BCRYPT),
                'nickname'       => $nickname,
                'is_super_admin' => 0,
                'status'         => $status,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);

            Db::name('sys_tenant_user')->insert([
                'tenant_id'   => $tenantId,
                'user_id'     => $uid,
                'is_owner'    => 0,
                'member_role' => $accountType === 'merchant_member' ? $memberRole : 'admin',
                'status'      => $status,
                'created_at'  => $now,
                'updated_at'  => $now,
            ]);

            foreach ($roleIds as $rid) {
                Db::name('sys_user_role')->insert([
                    'user_id'    => $uid,
                    'role_id'    => $rid,
                    'created_at' => $now,
                ]);
            }

            return $uid;
        });

        $createdUser = Db::name('sys_user')
            ->where('id', $userId)
            ->field('id,tenant_id,username,email,phone,nickname,is_super_admin,status,created_at')
            ->find();

        \app\service\NoticeService::sendToUser(
            $tenantId,
            $userId,
            '账号已开通',
            "您的登录账号「{$username}」已由平台管理员创建，欢迎登录使用。",
            'system'
        );

        return ApiResponse::success([
            'user'     => $createdUser,
            'role_ids' => $roleIds,
        ], '用户创建成功', 201);
    }

    public function userDetail(int $id): Response
    {
        $user = Db::name('sys_user')
            ->alias('u')
            ->leftJoin('sys_tenant t', 't.id = u.tenant_id')
            ->where('u.id', $id)
            ->whereNull('u.deleted_at')
            ->field('u.id,u.tenant_id,u.username,u.email,u.phone,u.nickname,u.is_super_admin,u.last_login_at,u.last_login_ip,u.status,u.created_at,u.updated_at,t.name as tenant_name,t.tenant_code')
            ->find();
        if (!$user) {
            throw new BizException('用户不存在', 40461, 404);
        }
        $roles = Db::name('sys_user_role')
            ->alias('ur')
            ->join('sys_role r', 'r.id = ur.role_id')
            ->where('ur.user_id', $id)
            ->field('r.id, r.code, r.name')
            ->select()
            ->toArray();
        $activeSessions = (int)Db::name('sys_user_session')
            ->where('user_id', $id)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', date('Y-m-d H:i:s'))
            ->count();
        $loginLogs = Db::name('sys_login_log')
            ->where('user_id', $id)
            ->order('id', 'desc')
            ->limit(10)
            ->select()
            ->toArray();
        $user['roles'] = $roles;
        $user['role_ids'] = array_map('intval', array_column($roles, 'id'));
        $user['active_sessions'] = $activeSessions;
        $user['login_logs'] = $loginLogs;
        return ApiResponse::success($user);
    }

    public function updateUser(Request $request, int $id): Response
    {
        $user = Db::name('sys_user')->where('id', $id)->whereNull('deleted_at')->find();
        if (!$user) {
            throw new BizException('用户不存在', 40461, 404);
        }
        $update = ['updated_at' => date('Y-m-d H:i:s')];
        if ($request->has('status')) {
            if ((int)$user['is_super_admin'] === 1 && (int)$request->param('status') === 0) {
                throw new BizException('不允许禁用平台超级管理员', 40361, 403);
            }
            $update['status'] = (int)$request->param('status');
        }
        foreach (['nickname', 'email', 'phone'] as $f) {
            if ($request->has($f)) {
                $val = trim((string)$request->param($f));
                if ($f === 'email' && $val !== '' && !filter_var($val, FILTER_VALIDATE_EMAIL)) {
                    throw new BizException('邮箱格式不正确', 42261, 422);
                }
                $update[$f] = $val;
            }
        }
        if ($request->has('password') && trim((string)$request->param('password')) !== '') {
            $newPwd = trim((string)$request->param('password'));
            if (strlen($newPwd) < 8) {
                throw new BizException('重置密码长度不能少于 8 位', 42262, 422);
            }
            $update['password_hash'] = password_hash($newPwd, PASSWORD_BCRYPT);
        }
        Db::name('sys_user')->where('id', $id)->update($update);

        if (isset($update['status']) && (int)$update['status'] === 0) {
            (new \app\service\AuthService())->revokeAllUserSessions($id);
        }

        // 支持多角色 role_ids 或单角色 role_id
        $roleIds = null;
        if ($request->has('role_ids') && is_array($request->param('role_ids'))) {
            $roleIds = array_values(array_unique(array_filter(array_map('intval', $request->param('role_ids')))));
        } elseif ($request->has('role_id')) {
            $roleIds = [(int)$request->param('role_id')];
        }
        if ($roleIds !== null) {
            $isSuper = (int)($request->authUser['is_super_admin'] ?? 0) === 1;
            $targetRoles = empty($roleIds) ? [] : Db::name('sys_role')->whereIn('id', $roleIds)->select()->toArray();
            if (count($targetRoles) !== count($roleIds)) {
                throw new BizException('部分目标角色不存在', 40462, 404);
            }
            foreach ($targetRoles as $tr) {
                if (!$isSuper && ($id === (int)$request->userId || $tr['code'] === 'super_admin')) {
                    throw new BizException('禁止越权提权或修改自身角色权限', 40360, 403);
                }
            }
            Db::name('sys_user_role')->where('user_id', $id)->delete();
            $now = date('Y-m-d H:i:s');
            foreach ($roleIds as $rid) {
                Db::name('sys_user_role')->insert(['user_id' => $id, 'role_id' => $rid, 'created_at' => $now]);
            }
        }
        return ApiResponse::success(['updated' => true], '用户信息已更新');
    }

    public function deleteUser(Request $request, int $id): Response
    {
        $user = Db::name('sys_user')->where('id', $id)->whereNull('deleted_at')->find();
        if (!$user) {
            throw new BizException('用户不存在', 40461, 404);
        }
        if ((int)$user['is_super_admin'] === 1 || $id === (int)$request->userId) {
            throw new BizException('禁止删除平台超级管理员或当前登录账号', 40362, 403);
        }
        $now = date('Y-m-d H:i:s');
        Db::transaction(function () use ($id, $now) {
            Db::name('sys_user')->where('id', $id)->update(['status' => 0, 'deleted_at' => $now, 'updated_at' => $now]);
            Db::name('sys_tenant_user')->where('user_id', $id)->update(['status' => 0, 'updated_at' => $now]);
            Db::name('sys_user_role')->where('user_id', $id)->delete();
        });
        (new \app\service\AuthService())->revokeAllUserSessions($id);
        return ApiResponse::success(['deleted' => true], '用户已删除并立即吊销所有登录会话');
    }

    public function roles(): Response
    {
        $roles = Db::name('sys_role')->order('id', 'asc')->select()->toArray();
        $rpRows = Db::name('sys_role_permission')
            ->alias('rp')
            ->join('sys_permission p', 'p.id = rp.permission_id')
            ->field('rp.role_id, p.id as perm_id, p.code, p.name')
            ->select()
            ->toArray();
        $permMap = [];
        foreach ($rpRows as $rp) {
            $rid = (int)$rp['role_id'];
            $permMap[$rid]['ids'][] = (int)$rp['perm_id'];
            $permMap[$rid]['codes'][] = (string)$rp['code'];
        }
        $userCountRows = Db::name('sys_user_role')
            ->field('role_id, COUNT(*) as cnt')
            ->group('role_id')
            ->select()
            ->toArray();
        $userCounts = [];
        foreach ($userCountRows as $uc) {
            $userCounts[(int)$uc['role_id']] = (int)$uc['cnt'];
        }

        foreach ($roles as &$r) {
            $rid = (int)$r['id'];
            $r['permission_ids'] = $permMap[$rid]['ids'] ?? [];
            $r['permission_codes'] = $permMap[$rid]['codes'] ?? [];
            $r['user_count'] = (int)($userCounts[$rid] ?? 0);
        }
        unset($r);

        $permissions = Db::name('sys_permission')->order('module', 'asc')->order('id', 'asc')->select()->toArray();
        return ApiResponse::success([
            'roles'       => $roles,
            'permissions' => $permissions,
        ]);
    }

    public function createRole(Request $request): Response
    {
        $code = strtolower(trim((string)$request->post('code', '')));
        $name = trim((string)$request->post('name', ''));
        $description = trim((string)$request->post('description', ''));
        $permissionIds = array_values(array_unique(array_filter(array_map('intval', (array)$request->post('permission_ids', [])))));

        if ($code === '' || !preg_match('/^[a-z0-9_]{2,48}$/', $code)) {
            throw new BizException('角色编码须为 2-48 位小写字母、数字或下划线', 42263, 422);
        }
        if ($name === '') {
            throw new BizException('请填写角色名称', 42264, 422);
        }
        if (Db::name('sys_role')->where('code', $code)->find()) {
            throw new BizException('角色编码已存在', 40963, 409);
        }

        $now = date('Y-m-d H:i:s');
        $roleId = Db::transaction(function () use ($code, $name, $description, $permissionIds, $now) {
            $rid = (int)Db::name('sys_role')->insertGetId([
                'tenant_id'   => null,
                'code'        => $code,
                'name'        => $name,
                'description' => $description,
                'is_system'   => 0,
                'status'      => 1,
                'created_at'  => $now,
                'updated_at'  => $now,
            ]);
            foreach ($permissionIds as $pid) {
                Db::name('sys_role_permission')->insert(['role_id' => $rid, 'permission_id' => $pid, 'created_at' => $now]);
            }
            return $rid;
        });

        $created = Db::name('sys_role')->where('id', $roleId)->find();
        $created['permission_ids'] = $permissionIds;
        return ApiResponse::success($created, '角色已创建', 201);
    }

    public function updateRole(Request $request, int $id): Response
    {
        $role = Db::name('sys_role')->where('id', $id)->find();
        if (!$role) {
            throw new BizException('角色不存在', 40462, 404);
        }
        if ($role['code'] === 'super_admin' && $request->has('status') && (int)$request->param('status') === 0) {
            throw new BizException('禁止禁用超级管理员内置角色', 40363, 403);
        }

        $now = date('Y-m-d H:i:s');
        $update = ['updated_at' => $now];
        if ($request->has('name') && trim((string)$request->param('name')) !== '') {
            $update['name'] = trim((string)$request->param('name'));
        }
        if ($request->has('description')) {
            $update['description'] = trim((string)$request->param('description'));
        }
        if ($request->has('status')) {
            $update['status'] = (int)$request->param('status') === 1 ? 1 : 0;
        }

        Db::transaction(function () use ($id, $update, $request, $now) {
            Db::name('sys_role')->where('id', $id)->update($update);
            if ($request->has('permission_ids') && is_array($request->param('permission_ids'))) {
                $permIds = array_values(array_unique(array_filter(array_map('intval', $request->param('permission_ids')))));
                Db::name('sys_role_permission')->where('role_id', $id)->delete();
                foreach ($permIds as $pid) {
                    Db::name('sys_role_permission')->insert(['role_id' => $id, 'permission_id' => $pid, 'created_at' => $now]);
                }
            }
        });
        return ApiResponse::success(Db::name('sys_role')->where('id', $id)->find(), '角色权限已更新');
    }

    public function deleteRole(int $id): Response
    {
        $role = Db::name('sys_role')->where('id', $id)->find();
        if (!$role) {
            throw new BizException('角色不存在', 40462, 404);
        }
        if ((int)$role['is_system'] === 1) {
            throw new BizException('内置系统角色不允许删除', 40364, 403);
        }
        Db::transaction(function () use ($id) {
            Db::name('sys_user_role')->where('role_id', $id)->delete();
            Db::name('sys_role_permission')->where('role_id', $id)->delete();
            Db::name('sys_role')->where('id', $id)->delete();
        });
        return ApiResponse::success(['deleted' => true], '角色已删除');
    }

    public function models(): Response
    {
        $providers = Db::name('ai_provider')->order('id', 'asc')->select()->toArray();
        foreach ($providers as &$p) {
            $p['has_api_key'] = !empty($p['api_key_encrypted']);
            unset($p['api_key_encrypted']);
            $p['extra_headers'] = json_decode((string)($p['extra_headers'] ?? '{}'), true) ?: [];
        }
        unset($p);

        $models = Db::name('ai_model')
            ->alias('m')
            ->join('ai_provider p', 'p.id = m.provider_id')
            ->field('m.*, p.name as provider_name, p.code as provider_code')
            ->order('m.sort_order', 'asc')
            ->select()
            ->toArray();

        $prices = Db::name('ai_model_price')->select()->toArray();
        $priceMap = [];
        foreach ($prices as $pr) {
            $priceMap[(int)$pr['model_id']][] = $pr;
        }
        foreach ($models as &$m) {
            $m['capabilities'] = json_decode((string)($m['capabilities'] ?? '{}'), true) ?: [];
            $m['prices'] = $priceMap[(int)$m['id']] ?? [];
        }
        unset($m);

        $callLogs = Db::name('ai_model_call_log')->order('id', 'desc')->limit(50)->select()->toArray();

        return ApiResponse::success([
            'providers' => $providers,
            'models'    => $models,
            'call_logs' => $callLogs,
        ]);
    }

    public function updateProvider(Request $request, int $id): Response
    {
        $updated = (new ModelCenterService())->updateProvider($id, $request->post());
        return ApiResponse::success($updated, '模型服务商配置已保存（API Key 已加密存储）');
    }

    public function saveModel(Request $request): Response
    {
        $id = (int)$request->post('id', 0);
        $data = [
            'provider_id'         => (int)$request->post('provider_id', 1),
            'model_code'          => trim((string)$request->post('model_code', '')),
            'provider_model_name' => trim((string)$request->post('provider_model_name', '')),
            'display_name'        => trim((string)$request->post('display_name', '')),
            'model_type'          => trim((string)$request->post('model_type', 'image_gen')),
            'description'         => (string)$request->post('description', ''),
            'is_default'          => (int)$request->post('is_default', 0),
            'max_concurrency'     => (int)$request->post('max_concurrency', 10),
            'timeout_seconds'     => (int)$request->post('timeout_seconds', 120),
            'weight'              => (int)$request->post('weight', 100),
            'status'              => (int)$request->post('status', 1),
            'updated_at'          => date('Y-m-d H:i:s'),
        ];
        if ($request->has('capabilities')) {
            $caps = $request->post('capabilities');
            $data['capabilities'] = is_string($caps) ? $caps : json_encode($caps, JSON_UNESCAPED_UNICODE);
        }

        if ($id > 0) {
            Db::name('ai_model')->where('id', $id)->update($data);
        } else {
            if ($data['model_code'] === '' || $data['display_name'] === '') {
                throw new BizException('模型编码和显示名称不能为空', 42265, 422);
            }
            $data['created_at'] = date('Y-m-d H:i:s');
            $id = (int)Db::name('ai_model')->insertGetId($data);
        }

        if ($request->has('prices') && is_array($request->post('prices'))) {
            foreach ($request->post('prices') as $pr) {
                $res = (string)($pr['resolution'] ?? '1K');
                $tt = (string)($pr['task_type'] ?? 'default');
                $credits = max(1, (int)($pr['credits_per_unit'] ?? 10));
                $cost = (float)($pr['provider_unit_cost'] ?? 0);
                Db::execute(
                    "INSERT INTO ai_model_price (model_id, task_type, resolution, credits_per_unit, provider_unit_cost, status)
                     VALUES (?, ?, ?, ?, ?, 1)
                     ON DUPLICATE KEY UPDATE credits_per_unit = VALUES(credits_per_unit), provider_unit_cost = VALUES(provider_unit_cost)",
                    [$id, $tt, $res, $credits, $cost]
                );
            }
        }

        return ApiResponse::success(Db::name('ai_model')->where('id', $id)->find(), '模型保存成功');
    }

    public function tasks(Request $request): Response
    {
        $page = max(1, (int)$request->get('page', 1));
        $pageSize = max(1, min(100, (int)$request->get('page_size', 20)));
        $query = Db::name('ai_generation_task')
            ->alias('t')
            ->leftJoin('sys_tenant tn', 'tn.id = t.tenant_id')
            ->leftJoin('sys_user u', 'u.id = t.user_id')
            ->whereNull('t.deleted_at');

        if ($status = trim((string)$request->get('status', ''))) {
            $query->where('t.status', $status);
        }
        if ($type = trim((string)$request->get('task_type', ''))) {
            $query->where('t.task_type', $type);
        }
        if ($kw = trim((string)$request->get('keyword', ''))) {
            $query->where(function ($q) use ($kw) {
                $q->whereLike('t.task_no', "%{$kw}%")->whereOrLike('tn.name', "%{$kw}%");
            });
        }

        $total = (int)(clone $query)->count();
        $items = $query->field('t.*, tn.name as tenant_name, u.username')
            ->order('t.id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        // 队列与 Worker 实时监控
        $queueLen = 0;
        $dlqLen = 0;
        try {
            $prefix = RedisClient::prefix();
            $redis = RedisClient::instance();
            $queueLen = (int)$redis->zcard("{$prefix}priority");
            $dlqLen = (int)$redis->llen("{$prefix}dead_letter");
        } catch (Throwable) {
        }
        $workers = Db::name('task_worker')->order('last_heartbeat_at', 'desc')->select()->toArray();

        return ApiResponse::paginated($items, $total, $page, $pageSize, [
            'queue_monitor' => [
                'pending_in_redis' => $queueLen,
                'dead_letter_size' => $dlqLen,
                'workers'          => $workers,
            ],
        ]);
    }

    public function retryTask(Request $request, string $taskNo): Response
    {
        $detail = (new TaskQueueService())->retryTask((int)$request->tenantId, (int)$request->userId, $taskNo, true);
        return ApiResponse::success($detail, '管理员已重新派发任务');
    }

    public function cancelTask(Request $request, string $taskNo): Response
    {
        $detail = (new TaskQueueService())->cancelTask((int)$request->tenantId, $taskNo, true, (int)$request->userId);
        return ApiResponse::success($detail, '管理员已取消任务');
    }

    public function outboxList(): Response
    {
        $items = Db::name('task_outbox')->order('id', 'desc')->limit(100)->select()->toArray();
        return ApiResponse::success($items);
    }

    public function dispatchOutbox(): Response
    {
        return ApiResponse::success((new TaskQueueService())->processPendingOutbox(50));
    }

    public function recoverOutbox(int $id): Response
    {
        return ApiResponse::success((new TaskQueueService())->recoverOutboxEvent($id));
    }

    public function credits(Request $request): Response
    {
        $accounts = Db::name('credit_account')
            ->alias('c')
            ->join('sys_tenant t', 't.id = c.tenant_id')
            ->field('c.*, t.name as tenant_name, t.tenant_code')
            ->order('c.tenant_id', 'asc')
            ->select()
            ->toArray();
        $transactions = Db::name('credit_transaction')
            ->alias('tx')
            ->leftJoin('sys_tenant t', 't.id = tx.tenant_id')
            ->field('tx.*, t.name as tenant_name')
            ->order('tx.id', 'desc')
            ->limit(100)
            ->select()
            ->toArray();
        $refunds = Db::name('credit_refund')->order('id', 'desc')->limit(50)->select()->toArray();
        $rules = Db::name('credit_rule')->order('id', 'asc')->select()->toArray();

        return ApiResponse::success([
            'accounts'     => $accounts,
            'transactions' => $transactions,
            'refunds'      => $refunds,
            'rules'        => $rules,
        ]);
    }

    public function adjustCredits(Request $request): Response
    {
        $tenantId = (int)$request->post('tenant_id', 0);
        $delta = (int)$request->post('delta', 0);
        $remark = trim((string)$request->post('remark', '管理员人工调账'));
        $res = (new CreditService())->adminAdjust($tenantId, (int)$request->userId, $delta, $remark);
        if ($delta !== 0) {
            $sign = $delta > 0 ? "+{$delta}" : (string)$delta;
            \app\service\NoticeService::sendToTenantOwner(
                $tenantId,
                $delta > 0 ? '积分到账通知' : '积分扣减通知',
                "平台管理员已为您的账户调整积分 {$sign}（原因：{$remark}）。",
                'billing'
            );
        }
        return ApiResponse::success($res, '积分调整成功（已写入不可篡改流水）');
    }

    public function updateCreditRule(Request $request, int $id): Response
    {
        $update = ['updated_at' => date('Y-m-d H:i:s')];
        if ($request->has('credits_amount')) {
            $update['credits_amount'] = (int)$request->param('credits_amount');
        }
        if ($request->has('status')) {
            $update['status'] = (int)$request->param('status');
        }
        if ($request->has('description')) {
            $update['description'] = (string)$request->param('description');
        }
        Db::name('credit_rule')->where('id', $id)->update($update);
        return ApiResponse::success(Db::name('credit_rule')->where('id', $id)->find(), '积分规则已更新');
    }

    public function plans(): Response
    {
        $plans = Db::name('membership_plan')->order('sort_order', 'asc')->select()->toArray();
        return ApiResponse::success($plans);
    }

    public function savePlan(Request $request): Response
    {
        $id = (int)$request->post('id', 0);
        $name = trim((string)$request->post('name', ''));
        if ($name === '' || mb_strlen($name) > 64) {
            throw new BizException('套餐名称不能为空且不超过 64 字', 42280, 422);
        }

        $allowedModelsRaw = $request->post('allowed_models_json', null);
        if (is_string($allowedModelsRaw)) {
            $decoded = json_decode($allowedModelsRaw, true);
            $allowedModels = is_array($decoded)
                ? array_values(array_filter(array_map('trim', $decoded), static fn($v) => $v !== ''))
                : array_values(array_filter(array_map('trim', explode(',', $allowedModelsRaw)), static fn($v) => $v !== ''));
        } elseif (is_array($allowedModelsRaw)) {
            $allowedModels = array_values(array_filter(array_map(static fn($v) => trim((string)$v), $allowedModelsRaw), static fn($v) => $v !== ''));
        } else {
            $allowedModels = [];
        }

        $featuresRaw = $request->post('features_json', null);
        if (is_string($featuresRaw)) {
            $decoded = json_decode($featuresRaw, true);
            $features = is_array($decoded)
                ? array_values(array_filter(array_map(static fn($v) => trim((string)$v), $decoded), static fn($v) => $v !== ''))
                : array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $featuresRaw) ?: []), static fn($v) => $v !== ''));
        } elseif (is_array($featuresRaw)) {
            $features = array_values(array_filter(array_map(static fn($v) => trim((string)$v), $featuresRaw), static fn($v) => $v !== ''));
        } else {
            $features = [];
        }

        $now = date('Y-m-d H:i:s');
        $data = [
            'name'                => $name,
            'description'         => mb_substr(trim((string)$request->post('description', '')), 0, 255),
            'price_monthly'       => max(0, round((float)$request->post('price_monthly', 0), 2)),
            'price_yearly'        => max(0, round((float)$request->post('price_yearly', 0), 2)),
            'duration_days'       => max(1, (int)$request->post('duration_days', 30)),
            'monthly_credits'     => max(0, (int)$request->post('monthly_credits', 0)),
            'image_quota'         => max(0, (int)$request->post('image_quota', 100)),
            'video_quota'         => max(0, (int)$request->post('video_quota', 0)),
            'max_concurrency'     => max(1, (int)$request->post('max_concurrency', 3)),
            'max_upload_mb'       => max(1, (int)$request->post('max_upload_mb', 30)),
            'storage_quota_gb'    => max(1, (int)$request->post('storage_quota_gb', 10)),
            'max_team_members'    => max(1, (int)$request->post('max_team_members', 5)),
            'allowed_models_json' => json_encode($allowedModels, JSON_UNESCAPED_UNICODE),
            'features_json'       => json_encode($features, JSON_UNESCAPED_UNICODE),
            'sort_order'          => (int)$request->post('sort_order', 0),
            'status'              => (int)$request->post('status', 1) === 1 ? 1 : 0,
            'updated_at'          => $now,
        ];

        if ($id > 0) {
            $exists = Db::name('membership_plan')->where('id', $id)->find();
            if (!$exists) {
                throw new BizException('套餐不存在', 40480, 404);
            }
            Db::name('membership_plan')->where('id', $id)->update($data);
        } else {
            $code = strtolower(trim((string)$request->post('code', '')));
            if ($code === '') {
                $code = 'plan_' . time();
            }
            if (!preg_match('/^[a-z0-9_-]{2,32}$/', $code)) {
                throw new BizException('套餐编码需为 2-32 位小写字母、数字、下划线或短横线', 42281, 422);
            }
            if (Db::name('membership_plan')->where('code', $code)->find()) {
                throw new BizException("套餐编码 {$code} 已存在", 40980, 409);
            }
            $data['code'] = $code;
            $data['created_at'] = $now;
            $id = (int)Db::name('membership_plan')->insertGetId($data);
        }

        Db::name('sys_operation_log')->insert([
            'tenant_id'       => (int)$request->tenantId,
            'user_id'         => (int)$request->userId,
            'module'          => 'admin_plan',
            'action'          => 'save_plan',
            'http_method'     => 'POST',
            'path'            => '/api/v1/admin/plans',
            'ip'              => $request->ip(),
            'request_summary' => json_encode(['plan_id' => $id, 'name' => $name, 'price_monthly' => $data['price_monthly'], 'price_yearly' => $data['price_yearly']], JSON_UNESCAPED_UNICODE),
            'response_code'   => 200,
            'duration_ms'     => 0,
            'created_at'      => $now,
        ]);

        return ApiResponse::success(Db::name('membership_plan')->where('id', $id)->find(), '套餐配置已保存');
    }

    public function rechargePackages(): Response
    {
        $rows = Db::name('recharge_package')->order('sort_order', 'asc')->order('id', 'asc')->select()->toArray();
        return ApiResponse::success($rows);
    }

    public function saveRechargePackage(Request $request): Response
    {
        $id = (int)$request->post('id', 0);
        $name = trim((string)$request->post('name', ''));
        if ($name === '' || mb_strlen($name) > 64) {
            throw new BizException('充值包名称不能为空且不超过 64 字', 42282, 422);
        }

        $amount = round((float)$request->post('amount', 0), 2);
        $credits = (int)$request->post('credits', 0);
        $bonus = max(0, (int)$request->post('bonus', 0));
        if ($amount <= 0 || $credits <= 0) {
            throw new BizException('售价与基础积分必须大于 0', 42283, 422);
        }

        $now = date('Y-m-d H:i:s');
        $data = [
            'name'        => $name,
            'description' => mb_substr(trim((string)$request->post('description', '')), 0, 255),
            'amount'      => $amount,
            'credits'     => $credits,
            'bonus'       => $bonus,
            'sort_order'  => (int)$request->post('sort_order', 0),
            'status'      => (int)$request->post('status', 1) === 1 ? 1 : 0,
            'updated_at'  => $now,
        ];

        if ($id > 0) {
            if (!Db::name('recharge_package')->where('id', $id)->find()) {
                throw new BizException('充值包不存在', 40482, 404);
            }
            Db::name('recharge_package')->where('id', $id)->update($data);
        } else {
            $code = strtolower(trim((string)$request->post('code', '')));
            if ($code === '') {
                $code = 'pack_' . time();
            }
            if (!preg_match('/^[a-z0-9_-]{2,32}$/', $code)) {
                throw new BizException('充值包编码需为 2-32 位小写字母、数字、下划线或短横线', 42284, 422);
            }
            if (Db::name('recharge_package')->where('code', $code)->find()) {
                throw new BizException("充值包编码 {$code} 已存在", 40982, 409);
            }
            $data['code'] = $code;
            $data['created_at'] = $now;
            $id = (int)Db::name('recharge_package')->insertGetId($data);
        }

        Db::name('sys_operation_log')->insert([
            'tenant_id'       => (int)$request->tenantId,
            'user_id'         => (int)$request->userId,
            'module'          => 'admin_recharge_package',
            'action'          => 'save_recharge_package',
            'http_method'     => 'POST',
            'path'            => '/api/v1/admin/recharge-packages',
            'ip'              => $request->ip(),
            'request_summary' => json_encode(['id' => $id, 'name' => $name, 'amount' => $amount, 'credits' => $credits, 'bonus' => $bonus], JSON_UNESCAPED_UNICODE),
            'response_code'   => 200,
            'duration_ms'     => 0,
            'created_at'      => $now,
        ]);

        return ApiResponse::success(Db::name('recharge_package')->where('id', $id)->find(), '积分充值包已保存');
    }

    public function orders(): Response
    {
        $payments = Db::name('payment_transaction')
            ->alias('p')
            ->leftJoin('sys_tenant t', 't.id = p.tenant_id')
            ->field('p.*, t.name as tenant_name')
            ->order('p.id', 'desc')
            ->limit(100)
            ->select()
            ->toArray();
        $refunds = Db::name('payment_refund')->order('id', 'desc')->limit(50)->select()->toArray();
        return ApiResponse::success(['payments' => $payments, 'refunds' => $refunds]);
    }

    public function refundOrder(Request $request, string $orderNo): Response
    {
        $reason = trim((string)$request->post('reason', '管理员审核原路退款'));
        $res = (new \app\service\BillingService())->refundPaidOrder($orderNo, $reason, (int)$request->userId);
        return ApiResponse::success($res + ['refunded' => true], '订单退款已完成');
    }

    public function assets(Request $request): Response
    {
        $page = max(1, (int)$request->get('page', 1));
        $pageSize = max(1, min(100, (int)$request->get('page_size', 24)));
        $query = Db::name('asset_file')
            ->alias('f')
            ->leftJoin('sys_tenant t', 't.id = f.tenant_id')
            ->whereNull('f.deleted_at');
        $total = (int)(clone $query)->count();
        $items = $query->field('f.*, t.name as tenant_name')->order('f.id', 'desc')->page($page, $pageSize)->select()->toArray();
        return ApiResponse::paginated($items, $total, $page, $pageSize);
    }

    public function markAssetViolation(Request $request, int $id): Response
    {
        $isViolation = (int)$request->post('is_violation', 1);
        $reason = trim((string)$request->post('violation_reason', '平台合规审核标记违规'));
        Db::name('asset_file')->where('id', $id)->update([
            'is_violation'     => $isViolation,
            'violation_reason' => $isViolation ? $reason : null,
            'status'           => $isViolation ? 0 : 1,
            'updated_at'       => date('Y-m-d H:i:s'),
        ]);
        return ApiResponse::success(['updated' => true], $isViolation ? '已标记违规并下架素材' : '已解除违规标记');
    }

    public function settings(): Response
    {
        $configs = Db::name('system_config')->order('config_group', 'asc')->order('id', 'asc')->select()->toArray();
        foreach ($configs as &$row) {
            if ($this->isSecretConfigRow($row)) {
                $plain = \app\common\Crypto::decryptAuto((string)($row['config_value'] ?? ''));
                $row['has_secret'] = $plain !== '';
                $row['secret_masked'] = \app\common\Crypto::maskSecret($plain);
                $row['config_value'] = '';
            }
        }
        unset($row);
        $opLogs = Db::name('sys_operation_log')
            ->alias('l')
            ->leftJoin('sys_user u', 'u.id = l.user_id')
            ->field('l.*, u.username as operator_username, u.nickname as operator_nickname')
            ->order('l.id', 'desc')
            ->limit(80)
            ->select()
            ->toArray();
        $modelPrices = Db::name('ai_model_price')
            ->alias('p')
            ->join('ai_model m', 'm.id = p.model_id')
            ->where('m.status', 1)
            ->where('p.status', 1)
            ->field('p.id, p.model_id, m.model_code, m.display_name, m.model_type, m.is_sandbox, p.task_type, p.resolution, p.credits_per_unit, p.provider_unit_cost, p.updated_at')
            ->order('m.is_sandbox', 'asc')
            ->order('m.sort_order', 'asc')
            ->order('p.task_type', 'asc')
            ->order('p.resolution', 'asc')
            ->select()
            ->toArray();
        $creditRules = Db::name('credit_rule')
            ->whereIn('rule_code', ['register_gift', 'daily_checkin'])
            ->field('id, rule_code, name, description, credits_amount, status')
            ->order('id', 'asc')
            ->select()
            ->toArray();
        return ApiResponse::success([
            'configs'        => $configs,
            'model_prices'   => $modelPrices,
            'credit_rules'   => $creditRules,
            'operation_logs' => $opLogs,
        ]);
    }

    public function saveSettings(Request $request): Response
    {
        $items = (array)$request->post('configs', []);
        $priceItems = (array)$request->post('model_prices', []);
        $creditRuleItems = (array)$request->post('credit_rules', []);
        $existingRows = Db::name('system_config')->column('value_type', 'config_key');
        foreach ($items as $item) {
            $key = trim((string)($item['config_key'] ?? ''));
            if ($key === '' || !array_key_exists($key, $existingRows)) {
                continue;
            }
            $val = (string)($item['config_value'] ?? '');
            $isSecret = $this->isSecretConfigRow(['config_key' => $key, 'value_type' => $existingRows[$key]]);
            if ($isSecret) {
                $trimmed = trim($val);
                if ($trimmed === '' || str_contains($trimmed, '****')) {
                    // 留空或脱敏占位符时保持数据库既有加密密钥不变
                    continue;
                }
                $val = \app\common\Crypto::encryptTagged($trimmed);
            }
            Db::name('system_config')->where('config_key', $key)->update([
                'config_value' => $val,
                'updated_at'   => date('Y-m-d H:i:s'),
            ]);
        }

        if (!empty($priceItems)) {
            $now = date('Y-m-d H:i:s');
            foreach ($priceItems as $pr) {
                $priceId = (int)($pr['id'] ?? 0);
                $credits = (int)($pr['credits_per_unit'] ?? 0);
                if ($priceId <= 0) {
                    continue;
                }
                if ($credits <= 0) {
                    throw new BizException('AI 图片/视频单次扣除积分必须为大于 0 的整数', 42281, 422);
                }
                $upd = [
                    'credits_per_unit' => $credits,
                    'updated_at'       => $now,
                ];
                if (array_key_exists('provider_unit_cost', $pr) && $pr['provider_unit_cost'] !== '' && $pr['provider_unit_cost'] !== null) {
                    $upd['provider_unit_cost'] = max(0.0, round((float)$pr['provider_unit_cost'], 4));
                }
                Db::name('ai_model_price')->where('id', $priceId)->update($upd);
            }
        }

        if (!empty($creditRuleItems)) {
            $now = date('Y-m-d H:i:s');
            foreach ($creditRuleItems as $cr) {
                $code = trim((string)($cr['rule_code'] ?? ''));
                if (!in_array($code, ['register_gift', 'daily_checkin'], true)) {
                    continue;
                }
                $amount = max(0, min(100000, (int)($cr['credits_amount'] ?? 0)));
                $status = ((int)($cr['status'] ?? 0) === 1) ? 1 : 0;
                Db::name('credit_rule')->where('rule_code', $code)->update([
                    'credits_amount' => $amount,
                    'status'         => $status,
                    'updated_at'     => $now,
                ]);
            }
        }

        return ApiResponse::success(['saved' => true], '系统配置已保存');
    }

    private function isSecretConfigRow(array $row): bool
    {
        if (strtolower((string)($row['value_type'] ?? '')) === 'secret') {
            return true;
        }
        $key = strtolower((string)($row['config_key'] ?? ''));
        return str_ends_with($key, '_secret')
            || str_ends_with($key, '_secret_key')
            || str_ends_with($key, '_password')
            || str_ends_with($key, '_api_key');
    }

    public function uploadLogo(Request $request): Response
    {
        $file = $request->file('file');
        if (!$file) {
            throw new BizException('请选择要上传的品牌 Logo 图片', 42240, 422);
        }
        $tmpPath = $file->getPathname();
        $fileSize = (int)$file->getSize();
        if ($fileSize <= 0 || $fileSize > 5 * 1024 * 1024) {
            throw new BizException('Logo 图片大小不能超过 5MB', 42241, 422);
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string)$finfo->file($tmpPath);
        $extMap = [
            'image/png'  => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
        ];
        if (!isset($extMap[$mime])) {
            throw new BizException('仅支持 PNG、JPG、WEBP 格式的 Logo 图片', 42242, 422);
        }

        $storage = new \app\service\StorageService();
        $saved = $storage->uploadBrandLogo($tmpPath, $mime, $extMap[$mime]);

        Db::name('system_config')->where('config_key', 'site_logo')->update([
            'config_value' => $saved['logo_url'],
            'updated_at'   => date('Y-m-d H:i:s'),
        ]);

        return ApiResponse::success([
            'logo_url'       => $saved['logo_url'],
            'filename'       => $saved['filename'],
            'storage_driver' => $saved['storage_driver'],
        ], '品牌 Logo 已上传并更新');
    }

    public function serveBrandLogo(string $filename): Response
    {
        if (!preg_match('/^logo_[0-9]{14}_[a-f0-9]{8}\.(png|jpg|jpeg|webp)$/', $filename)) {
            throw new BizException('Logo 文件名无效', 40425, 404);
        }
        $storage = new \app\service\StorageService();
        $brandRoot = realpath($storage->getLocalRoot() . DIRECTORY_SEPARATOR . 'brand');
        $target = $brandRoot ? realpath($brandRoot . DIRECTORY_SEPARATOR . $filename) : false;
        if (!$brandRoot || !$target || !str_starts_with($target, $brandRoot . DIRECTORY_SEPARATOR) || !is_file($target)) {
            throw new BizException('Logo 文件不存在', 40426, 404);
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($target);
        if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            throw new BizException('非法图片文件', 40326, 403);
        }
        $data = file_get_contents($target);
        if ($data === false) {
            throw new BizException('读取 Logo 失败', 50022, 500);
        }
        return Response::create($data, 'html', 200)->header([
            'Content-Type'           => $mime,
            'Cache-Control'          => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function templates(Request $request): Response
    {
        $category = trim((string)$request->get('category', ''));
        $keyword = trim((string)$request->get('keyword', ''));
        $query = Db::name('ai_prompt_template')->whereNull('tenant_id');
        if ($category !== '') {
            $query->where('category', $category);
        }
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('title', "%{$keyword}%")
                  ->whereOrLike('style_tag', "%{$keyword}%")
                  ->whereOrLike('platform_tag', "%{$keyword}%");
            });
        }
        $items = $query->order('is_featured', 'desc')->order('usage_count', 'desc')->order('id', 'desc')->select()->toArray();
        foreach ($items as &$item) {
            $item['default_params'] = json_decode((string)($item['default_params'] ?? '{}'), true) ?: [];
        }
        unset($item);
        return ApiResponse::success($items);
    }

    public function saveTemplate(Request $request): Response
    {
        $id = (int)$request->post('id', 0);
        $category = trim((string)$request->post('category', 'image_gen'));
        if (!in_array($category, ['image_gen', 'video', 'product_set', 'detail_page', 'sku_batch', 'replicate'], true)) {
            $category = 'image_gen';
        }
        $title = trim((string)$request->post('title', ''));
        $prompt = trim((string)$request->post('prompt_content', ''));
        if ($title === '' || mb_strlen($title) > 100) {
            throw new BizException('模版名称必填且不能超过 100 字', 42270, 422);
        }
        if ($prompt === '') {
            throw new BizException('提示词或脚本内容不能为空', 42271, 422);
        }
        $defaultParams = $request->post('default_params', []);
        $now = date('Y-m-d H:i:s');
        $data = [
            'category'       => $category,
            'title'          => $title,
            'description'    => trim((string)$request->post('description', '')) ?: null,
            'prompt_content' => $prompt,
            'style_tag'      => trim((string)$request->post('style_tag', '')) ?: null,
            'platform_tag'   => trim((string)$request->post('platform_tag', '')) ?: null,
            'cover_url'      => trim((string)$request->post('cover_url', '')) ?: null,
            'default_params' => is_string($defaultParams) ? $defaultParams : json_encode($defaultParams ?: [], JSON_UNESCAPED_UNICODE),
            'is_featured'    => (int)$request->post('is_featured', 1) === 1 ? 1 : 0,
            'status'         => (int)$request->post('status', 1) === 1 ? 1 : 0,
            'updated_at'     => $now,
        ];

        if ($id > 0) {
            $exists = Db::name('ai_prompt_template')->where('id', $id)->whereNull('tenant_id')->find();
            if (!$exists) {
                throw new BizException('官方模版不存在', 40470, 404);
            }
            Db::name('ai_prompt_template')->where('id', $id)->update($data);
        } else {
            $data['tenant_id'] = null;
            $data['usage_count'] = 0;
            $data['created_at'] = $now;
            $id = (int)Db::name('ai_prompt_template')->insertGetId($data);
        }

        $saved = Db::name('ai_prompt_template')->where('id', $id)->find();
        if ($saved) {
            $saved['default_params'] = json_decode((string)($saved['default_params'] ?? '{}'), true) ?: [];
        }
        return ApiResponse::success($saved, '官方模版已保存');
    }

    public function deleteTemplate(int $id): Response
    {
        $deleted = Db::name('ai_prompt_template')->where('id', $id)->whereNull('tenant_id')->delete();
        if (!$deleted) {
            throw new BizException('官方模版不存在', 40470, 404);
        }
        try {
            Db::name('ai_prompt_template_favorite')->where('template_id', $id)->delete();
        } catch (Throwable) {
        }
        return ApiResponse::success(['deleted' => true], '官方模版已删除');
    }

    public function uploadTemplateCover(Request $request): Response
    {
        $file = $request->file('file');
        if (!$file) {
            throw new BizException('请选择要上传的模版封面图', 42240, 422);
        }
        $tmpPath = $file->getPathname();
        $fileSize = (int)$file->getSize();
        if ($fileSize <= 0 || $fileSize > 5 * 1024 * 1024) {
            throw new BizException('封面图大小不能超过 5MB', 42241, 422);
        }
        $mime = (string)(new \finfo(FILEINFO_MIME_TYPE))->file($tmpPath);
        $extMap = [
            'image/png'  => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
        ];
        if (!isset($extMap[$mime])) {
            throw new BizException('仅支持 PNG、JPG、WEBP 格式的封面图', 42242, 422);
        }
        $saved = (new \app\service\StorageService())->uploadTemplateCover($tmpPath, $mime, $extMap[$mime]);
        return ApiResponse::success($saved, '模版封面图上传成功');
    }

    public function serveTemplateCover(string $filename): Response
    {
        if (!preg_match('/^tpl_[0-9]{14}_[a-f0-9]{8}\.(png|jpg|jpeg|webp)$/', $filename)) {
            throw new BizException('封面图文件名无效', 40425, 404);
        }
        $storage = new \app\service\StorageService();
        $tplRoot = realpath($storage->getLocalRoot() . DIRECTORY_SEPARATOR . 'templates');
        $target = $tplRoot ? realpath($tplRoot . DIRECTORY_SEPARATOR . $filename) : false;
        if (!$tplRoot || !$target || !str_starts_with($target, $tplRoot . DIRECTORY_SEPARATOR) || !is_file($target)) {
            throw new BizException('封面图不存在', 40426, 404);
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($target);
        if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            throw new BizException('非法图片文件', 40326, 403);
        }
        $data = file_get_contents($target);
        if ($data === false) {
            throw new BizException('读取封面图失败', 50022, 500);
        }
        return Response::create($data, 'html', 200)->header([
            'Content-Type'           => $mime,
            'Cache-Control'          => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function paymentChannels(): Response
    {
        return ApiResponse::success((new \app\service\BillingService())->listAdminChannels());
    }

    public function syncOrder(string $orderNo): Response
    {
        $res = (new \app\service\BillingService())->syncOrderStatus($orderNo);
        return ApiResponse::success($res, (string)($res['message'] ?? '查单完成'));
    }

    public function updatePaymentChannel(Request $request, int $id): Response
    {
        $res = (new \app\service\BillingService())->updateAdminChannel($id, $request->post());
        return ApiResponse::success($res, '支付渠道配置已更新');
    }

    public function invoices(Request $request): Response
    {
        $status = $request->get('status') ? (string)$request->get('status') : null;
        return ApiResponse::success((new \app\service\InvoiceService())->adminListInvoices($status));
    }

    public function reviewInvoice(Request $request, int $id): Response
    {
        $res = (new \app\service\InvoiceService())->adminReviewInvoice((int)$request->userId, $id, $request->post());
        return ApiResponse::success($res, '开票申请处理完成');
    }

    public function alerts(): Response
    {
        return ApiResponse::success((new \app\service\OpsAlertService())->inspectHealthAndAlerts());
    }

    public function testAlert(Request $request): Response
    {
        return ApiResponse::success((new \app\service\OpsAlertService())->sendTestAlert((int)$request->userId), '测试告警已发送');
    }

    public function leads(Request $request): Response
    {
        $status = $request->get('status') ? (string)$request->get('status') : null;
        return ApiResponse::success((new \app\service\EnterpriseLeadService())->adminList($status));
    }

    public function updateLead(Request $request, int $id): Response
    {
        $res = (new \app\service\EnterpriseLeadService())->adminUpdate((int)$request->userId, $id, $request->post());
        return ApiResponse::success($res, '线索跟进状态已更新');
    }

    public function leadsSummary(): Response
    {
        return ApiResponse::success((new \app\service\EnterpriseLeadService())->funnelSummary());
    }

    public function processMembershipExpirations(): Response
    {
        $res = (new \app\service\MembershipLifecycleService())->processExpirationsAndReminders(7);
        return ApiResponse::success($res, '会员到期提醒与降级巡检已执行');
    }

    public function financeReconcile(Request $request): Response
    {
        $start = $request->get('start_date') ? (string)$request->get('start_date') : null;
        $end = $request->get('end_date') ? (string)$request->get('end_date') : null;
        return ApiResponse::success((new \app\service\FinanceReconcileService())->generateReport($start, $end));
    }

    public function marginAudit(Request $request): Response
    {
        $minRate = max(0.0, min(0.95, (float)$request->get('min_margin', 0.35)));
        return ApiResponse::success(\app\service\CommercialPricing::auditPlanModelMargins($minRate));
    }

    public function reconcilePendingOrders(): Response
    {
        $billing = new \app\service\BillingService();
        $pending = $billing->reconcilePendingOrders(60, 48, 100);
        $staleRefunds = $billing->reconcileRefundingOrders(5, 100);
        $ledger = (new \app\service\FinanceReconcileService())->generateReport()['ledger_audit'] ?? [];
        return ApiResponse::success([
            'pending_orders' => $pending,
            'stale_refunds'  => $staleRefunds,
            'ledger_audit'   => $ledger,
        ], '已完成订单补单、待核对退款与积分账本巡检');
    }

    public function storageGc(Request $request): Response
    {
        $retentionDays = max(1, min(365, (int)$request->post('retention_days', 30)));
        $dryRun = (bool)$request->post('dry_run', true);
        $res = (new \app\service\StorageService())->purgeExpiredDeletedAssets($retentionDays, 500, $dryRun);
        $msg = $dryRun
            ? "演练完成：扫描到 {$res['scanned_assets']} 个过期文件，预计释放 " . round(((int)$res['reclaimed_bytes']) / 1024, 1) . ' KB'
            : "清理完成：已清理 {$res['purged_assets']} 个过期文件，失败 {$res['failed_count']} 个";
        return ApiResponse::success($res, $msg);
    }

    public function exportFinanceReconcile(Request $request): Response
    {
        $start = $request->get('start_date') ? (string)$request->get('start_date') : null;
        $end = $request->get('end_date') ? (string)$request->get('end_date') : null;
        $csv = (new \app\service\FinanceReconcileService())->exportCsv($start, $end);
        $filename = 'tide_finance_reconcile_' . date('Ymd_His') . '.csv';
        return Response::create($csv, 'html', 200)->header([
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control'       => 'private, no-store',
        ]);
    }
}
