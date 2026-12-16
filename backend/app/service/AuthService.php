<?php
declare(strict_types=1);

namespace app\service;

use app\common\BizException;
use app\common\EnvLoader;
use app\common\IdGenerator;
use app\common\RedisClient;
use Firebase\JWT\JWT;
use think\facade\Db;
use Throwable;

class AuthService
{
    public function register(array $input, string $ip, string $userAgent): array
    {
        $username = trim((string)($input['username'] ?? ''));
        $email = strtolower(trim((string)($input['email'] ?? '')));
        $password = (string)($input['password'] ?? '');
        $companyName = trim((string)($input['company_name'] ?? ($input['tenant_name'] ?? '')));
        $nickname = trim((string)($input['nickname'] ?? $username));

        if ($username === '' || strlen($username) < 3 || strlen($username) > 32 || !preg_match('/^[a-zA-Z0-9_\-]+$/', $username)) {
            throw new BizException('用户名需为 3-32 位字母、数字、下划线或横线', 42210, 422);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new BizException('请输入有效的邮箱地址', 42211, 422);
        }
        if (strlen($password) < 8) {
            throw new BizException('密码长度不能少于 8 位', 42212, 422);
        }
        if ($companyName === '') {
            $companyName = $username . ' 商家工作空间';
        }

        // 检查系统是否允许注册
        $allowReg = Db::name('system_config')->where('config_key', 'allow_register')->value('config_value');
        if ($allowReg === 'false' || $allowReg === '0') {
            throw new BizException('当前系统已关闭自主注册，请联系管理员开通', 40310, 403);
        }

        if (Db::name('sys_user')->where('username', $username)->find()) {
            throw new BizException('该用户名已被注册', 40901, 409);
        }
        if (Db::name('sys_user')->where('email', $email)->find()) {
            throw new BizException('该邮箱已被注册', 40902, 409);
        }

        $inviteCode = trim((string)($input['invite_code'] ?? ''));

        $creditService = new CreditService();

        // 若携带团队邀请码，则加入邀请方所属租户（校验有效期与成员配额），并标记邀请已接受
        if ($inviteCode !== '') {
            $created = Db::transaction(function () use ($username, $email, $password, $nickname, $inviteCode) {
                $inv = Db::name('sys_team_invitation')->where('invite_code', $inviteCode)->lock(true)->find();
                if (!$inv || $inv['status'] !== 'pending' || strtotime((string)$inv['expires_at']) < time()) {
                    throw new BizException('团队邀请码无效、已撤销或已过期', 42217, 422);
                }
                if (!empty($inv['email']) && strtolower((string)$inv['email']) !== $email) {
                    throw new BizException('邀请码仅限受邀指定邮箱使用，禁止冒用或跨账号领取', 40314, 403);
                }
                $tenantId = (int)$inv['tenant_id'];
                $tenant = Db::name('sys_tenant')->where('id', $tenantId)->whereNull('deleted_at')->find();
                if (!$tenant || (int)$tenant['status'] !== 1) {
                    throw new BizException('邀请方商家空间已停用', 40313, 403);
                }
                $currentMembers = (int)Db::name('sys_tenant_user')->where('tenant_id', $tenantId)->where('status', 1)->count();
                if ($currentMembers >= (int)($tenant['max_members'] ?? 5)) {
                    throw new BizException('邀请方商家团队成员数量已达配额上限', 40325, 403);
                }
                $now = date('Y-m-d H:i:s');
                $userId = (int)Db::name('sys_user')->insertGetId([
                    'tenant_id'      => $tenantId,
                    'username'       => $username,
                    'email'          => $email,
                    'password_hash'  => password_hash($password, PASSWORD_BCRYPT),
                    'nickname'       => $nickname,
                    'is_super_admin' => 0,
                    'status'         => 1,
                    'created_at'     => $now,
                    'updated_at'     => $now,
                ]);
                Db::name('sys_tenant_user')->insert([
                    'tenant_id'   => $tenantId,
                    'user_id'     => $userId,
                    'is_owner'    => 0,
                    'member_role' => (string)$inv['member_role'],
                    'status'      => 1,
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ]);
                $memberRoleId = (int)Db::name('sys_role')->where('code', 'merchant_member')->value('id');
                if ($memberRoleId > 0) {
                    Db::name('sys_user_role')->insert(['user_id' => $userId, 'role_id' => $memberRoleId, 'created_at' => $now]);
                }
                Db::name('sys_team_invitation')->where('id', $inv['id'])->update(['status' => 'accepted']);
                return ['user_id' => $userId, 'tenant_id' => $tenantId];
            });
            return $this->issueLoginPayload($created['user_id'], $ip, $userAgent);
        }

        $created = Db::transaction(function () use ($username, $email, $password, $companyName, $nickname, $creditService) {
            $freePlan = Db::name('membership_plan')->where('code', 'free')->find();
            $planId = $freePlan ? (int)$freePlan['id'] : 1;
            $storageQuota = ($freePlan ? (int)$freePlan['storage_quota_gb'] : 5) * 1024 * 1024 * 1024;
            $maxConcurrency = $freePlan ? (int)$freePlan['max_concurrency'] : 2;
            $maxMembers = $freePlan ? (int)$freePlan['max_team_members'] : 1;

            $tenantCode = 'MCH_' . strtoupper(bin2hex(random_bytes(4)));
            $tenantId = (int)Db::name('sys_tenant')->insertGetId([
                'tenant_code'         => $tenantCode,
                'name'                => $companyName,
                'contact_name'        => $nickname,
                'contact_email'       => $email,
                'audit_status'        => \app\common\SecurityConfig::isProduction() ? 'pending' : 'approved',
                'plan_id'             => $planId,
                'plan_expire_at'      => date('Y-m-d H:i:s', strtotime('+30 days')),
                'storage_quota_bytes' => $storageQuota,
                'storage_used_bytes'  => 0,
                'max_concurrency'     => $maxConcurrency,
                'max_members'         => $maxMembers,
                'status'              => 1,
                'created_at'          => date('Y-m-d H:i:s'),
                'updated_at'          => date('Y-m-d H:i:s'),
            ]);

            $userId = (int)Db::name('sys_user')->insertGetId([
                'tenant_id'      => $tenantId,
                'username'       => $username,
                'email'          => $email,
                'password_hash'  => password_hash($password, PASSWORD_BCRYPT),
                'nickname'       => $nickname,
                'is_super_admin' => 0,
                'status'         => 1,
                'created_at'     => date('Y-m-d H:i:s'),
                'updated_at'     => date('Y-m-d H:i:s'),
            ]);

            Db::name('sys_tenant_user')->insert([
                'tenant_id'   => $tenantId,
                'user_id'     => $userId,
                'is_owner'    => 1,
                'member_role' => 'owner',
                'status'      => 1,
                'created_at'  => date('Y-m-d H:i:s'),
                'updated_at'  => date('Y-m-d H:i:s'),
            ]);

            $merchantRole = Db::name('sys_role')->where('code', 'merchant_owner')->find();
            if ($merchantRole) {
                Db::name('sys_user_role')->insert([
                    'user_id'    => $userId,
                    'role_id'    => (int)$merchantRole['id'],
                    'created_at' => date('Y-m-d H:i:s'),
                ]);
            }

            // 创建积分账户并按规则发放新用户注册赠送积分
            $giftRule = Db::name('credit_rule')->where('rule_code', 'register_gift')->where('status', 1)->find();
            $giftCredits = \app\common\SecurityConfig::isProduction() ? 0 : ($giftRule ? (int)$giftRule['credits_amount'] : 0);

            Db::name('credit_account')->insert([
                'tenant_id'         => $tenantId,
                'available_credits' => 0,
                'frozen_credits'    => 0,
                'total_recharged'   => 0,
                'total_consumed'    => 0,
                'total_gifted'      => 0,
                'version'           => 1,
                'created_at'        => date('Y-m-d H:i:s'),
                'updated_at'        => date('Y-m-d H:i:s'),
            ]);

            if ($giftCredits > 0) {
                $creditService->grantCredits(
                    $tenantId,
                    $userId,
                    'register_gift',
                    $giftCredits,
                    'register',
                    $tenantCode,
                    '新注册商家体验积分赠送',
                    "register_gift:{$tenantId}"
                );
            }

            // 欢迎通知
            Db::name('system_notice')->insert([
                'tenant_id'   => $tenantId,
                'user_id'     => $userId,
                'title'       => '欢迎加入 TIDE 潮汐 AI 电商内容工作台',
                'content'     => "您的商家空间已开通，系统已赠送 {$giftCredits} 体验积分，立即开启 AI 商品图与套图创作吧！",
                'notice_type' => 'system',
                'is_read'     => 0,
                'created_at'  => date('Y-m-d H:i:s'),
            ]);

            // 更新当日新增商家统计
            $today = date('Y-m-d');
            Db::execute(
                "INSERT INTO statistics_daily (stat_date, new_tenants) VALUES (?, 1) ON DUPLICATE KEY UPDATE new_tenants = new_tenants + 1",
                [$today]
            );

            return ['user_id' => $userId, 'tenant_id' => $tenantId];
        });

        return $this->issueLoginPayload($created['user_id'], $ip, $userAgent);
    }

    public function login(string $account, string $password, string $ip, string $userAgent): array
    {
        $account = trim($account);
        if ($account === '' || $password === '') {
            throw new BizException('请输入账号和密码', 42213, 422);
        }

        $user = Db::name('sys_user')
            ->where(function ($q) use ($account) {
                $q->where('username', $account)->whereOr('email', strtolower($account));
            })
            ->whereNull('deleted_at')
            ->find();

        if (!$user || !password_verify($password, (string)$user['password_hash'])) {
            $this->logLogin($user['tenant_id'] ?? null, $user['id'] ?? null, $account, $ip, $userAgent, 'failed', '账号或密码错误');
            throw new BizException('账号或密码错误', 40110, 401);
        }

        if ((int)$user['status'] !== 1) {
            $this->logLogin((int)$user['tenant_id'], (int)$user['id'], $account, $ip, $userAgent, 'failed', '账号已禁用');
            throw new BizException('您的账号已被禁用，请联系管理员', 40311, 403);
        }

        $tenant = Db::name('sys_tenant')->where('id', (int)$user['tenant_id'])->whereNull('deleted_at')->find();
        if (!$tenant || (int)$tenant['status'] !== 1) {
            $this->logLogin((int)$user['tenant_id'], (int)$user['id'], $account, $ip, $userAgent, 'failed', '租户已禁用');
            throw new BizException('所属商家空间已被停用', 40312, 403);
        }

        Db::name('sys_user')->where('id', $user['id'])->update([
            'last_login_at' => date('Y-m-d H:i:s'),
            'last_login_ip' => $ip,
        ]);

        $this->logLogin((int)$user['tenant_id'], (int)$user['id'], (string)$user['username'], $ip, $userAgent, 'success', '登录成功');
        return $this->issueLoginPayload((int)$user['id'], $ip, $userAgent);
    }

    public function logout(string $jti, int $exp): void
    {
        if ($jti === '') {
            return;
        }
        $ttl = max(60, $exp - time());
        Db::name('sys_user_session')->where('jti', $jti)->update(['revoked_at' => date('Y-m-d H:i:s')]);
        try {
            RedisClient::instance()->setex("tide:jwt:blacklist:{$jti}", $ttl, '1');
        } catch (Throwable) {
        }
    }

    public function revokeAllUserSessions(int $userId): void
    {
        $now = date('Y-m-d H:i:s');
        $sessions = Db::name('sys_user_session')
            ->where('user_id', $userId)
            ->whereNull('revoked_at')
            ->select()
            ->toArray();
        if (empty($sessions)) {
            return;
        }
        Db::name('sys_user_session')
            ->where('user_id', $userId)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => $now]);
        foreach ($sessions as $s) {
            $jti = (string)($s['jti'] ?? '');
            if ($jti === '') {
                continue;
            }
            $exp = !empty($s['expires_at']) ? strtotime((string)$s['expires_at']) : (time() + 3600);
            $ttl = max(60, (int)$exp - time());
            try {
                RedisClient::instance()->setex("tide:jwt:blacklist:{$jti}", $ttl, '1');
            } catch (Throwable) {
            }
        }
    }

    public function dailyCheckin(int $tenantId, int $userId): array
    {
        if (\app\common\SecurityConfig::isProduction()) { throw new BizException('生产环境暂不开放签到赠送，待风控验收', 40346, 403); }
        $today = date('Y-m-d');
        $user = Db::name('sys_user')->where('id', $userId)->find();
        if (!$user) {
            throw new BizException('用户不存在', 40400, 404);
        }
        if ($user['last_checkin_date'] === $today) {
            throw new BizException('今日已签到，明天再来领取积分吧', 40910, 409);
        }

        $rule = Db::name('credit_rule')->where('rule_code', 'daily_checkin')->where('status', 1)->find();
        $amount = $rule ? (int)$rule['credits_amount'] : 0;
        if ($amount <= 0) { throw new BizException('签到奖励已关闭', 40346, 403); }

        $creditService = new CreditService();
        $res = $creditService->grantCredits(
            $tenantId,
            $userId,
            'checkin',
            $amount,
            'checkin',
            $today,
            "每日签到奖励 ({$today})",
            "checkin:{$userId}:{$today}"
        );

        Db::name('sys_user')->where('id', $userId)->update(['last_checkin_date' => $today]);

        return [
            'checked_in'    => true,
            'credits_added' => $amount,
            'balance_after' => $res['balance_after'],
            'date'          => $today,
        ];
    }

    public function buildProfile(int $userId): array
    {
        $user = Db::name('sys_user')->where('id', $userId)->whereNull('deleted_at')->find();
        if (!$user) {
            throw new BizException('用户不存在', 40400, 404);
        }
        unset($user['password_hash']);

        $tenant = Db::name('sys_tenant')->where('id', (int)$user['tenant_id'])->find();
        $plan = $tenant && $tenant['plan_id']
            ? Db::name('membership_plan')->where('id', (int)$tenant['plan_id'])->find()
            : null;
        $credits = (new CreditService())->getAccount((int)$user['tenant_id']);

        $roles = Db::name('sys_role')
            ->alias('r')
            ->join('sys_user_role ur', 'ur.role_id = r.id')
            ->where('ur.user_id', $userId)
            ->column('r.code');

        $permissions = Db::name('sys_permission')
            ->alias('p')
            ->join('sys_role_permission rp', 'rp.permission_id = p.id')
            ->join('sys_user_role ur', 'ur.role_id = rp.role_id')
            ->where('ur.user_id', $userId)
            ->column('p.code');

        $unreadNotices = (int)Db::name('system_notice')
            ->where(function ($q) use ($user) {
                $q->where('user_id', (int)$user['id'])
                  ->whereOr(function ($q2) use ($user) {
                      $q2->where('tenant_id', (int)$user['tenant_id'])->whereNull('user_id');
                  })
                  ->whereOr(function ($q3) {
                      $q3->whereNull('tenant_id')->whereNull('user_id');
                  });
            })
            ->where('is_read', 0)
            ->count();

        return [
            'user'           => $user,
            'tenant'         => $tenant,
            'plan'           => $plan,
            'credits'        => $credits,
            'roles'          => array_values(array_unique($roles)),
            'permissions'    => array_values(array_unique($permissions)),
            'unread_notices' => $unreadNotices,
            'checked_in_today' => ($user['last_checkin_date'] ?? '') === date('Y-m-d'),
            'password_change_required' => \app\common\SecurityConfig::isProduction() && (int)($user['must_change_password'] ?? 0) === 1,
            'checkin_enabled' => !\app\common\SecurityConfig::isProduction(),
        ];
    }

    private function issueLoginPayload(int $userId, string $ip, string $userAgent): array
    {
        $profile = $this->buildProfile($userId);
        $secret = EnvLoader::get('JWT_SECRET', 'tide-ai-jwt-secret-change-me-in-production-2026');
        $ttl = (int)EnvLoader::get('JWT_TTL', '86400');
        $now = time();
        $jti = bin2hex(random_bytes(16));

        $token = JWT::encode([
            'iss'       => 'tide-ai-platform',
            'sub'       => $userId,
            'tenant_id' => (int)$profile['user']['tenant_id'],
            'jti'       => $jti,
            'iat'       => $now,
            'exp'       => $now + $ttl,
        ], $secret, 'HS256');

        // 记录在线设备会话，支持设备管理与强制下线
        $device = 'Web Browser';
        if (stripos($userAgent, 'Windows') !== false) {
            $device = 'Windows PC';
        } elseif (stripos($userAgent, 'Macintosh') !== false) {
            $device = 'macOS';
        } elseif (stripos($userAgent, 'Mobile') !== false) {
            $device = 'Mobile Browser';
        }
        Db::name('sys_user_session')->insert([
            'jti'            => $jti,
            'tenant_id'      => (int)$profile['user']['tenant_id'],
            'user_id'        => $userId,
            'ip'             => $ip,
            'device_info'    => $device,
            'user_agent'     => mb_substr($userAgent, 0, 512),
            'expires_at'     => date('Y-m-d H:i:s', $now + $ttl),
            'last_active_at' => date('Y-m-d H:i:s'),
            'created_at'     => date('Y-m-d H:i:s'),
        ]);

        return [
            'access_token'         => $token,
            'token_type'           => 'Bearer',
            'expires_in'           => $ttl,
            'must_change_password' => (int)($profile['user']['must_change_password'] ?? 0) === 1,
            'profile'              => $profile,
        ];
    }

    private function logLogin(?int $tenantId, ?int $userId, string $username, string $ip, string $ua, string $status, string $msg): void
    {
        $device = 'Web Browser';
        if (stripos($ua, 'Windows') !== false) {
            $device = 'Windows PC';
        } elseif (stripos($ua, 'Macintosh') !== false) {
            $device = 'macOS';
        } elseif (stripos($ua, 'Mobile') !== false) {
            $device = 'Mobile Browser';
        }
        Db::name('sys_login_log')->insert([
            'tenant_id'    => $tenantId,
            'user_id'      => $userId,
            'username'     => mb_substr($username, 0, 64),
            'ip'           => $ip,
            'user_agent'   => mb_substr($ua, 0, 512),
            'device_info'  => $device,
            'login_status' => $status,
            'message'      => $msg,
            'created_at'   => date('Y-m-d H:i:s'),
        ]);
    }
}
