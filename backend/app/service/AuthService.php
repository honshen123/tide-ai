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
        if (array_key_exists('agree_terms', $input) && !$input['agree_terms']) {
            throw new BizException('请先阅读并同意《用户服务协议》和《隐私政策》', 42218, 422);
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

        $verifyCode = trim((string)($input['verify_code'] ?? ''));
        $requireVerifyCfg = (string)(Db::name('system_config')->where('config_key', 'require_register_verification')->value('config_value') ?? '0');
        $mustVerify = \app\common\SecurityConfig::isProduction()
            || in_array(strtolower($requireVerifyCfg), ['1', 'true', 'yes'], true)
            || $verifyCode !== '';
        if ($mustVerify) {
            $this->verifyAndConsumeCode($email, 'register', $verifyCode);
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

            // 创建积分账户并按启用中的 register_gift 规则发放体验积分（运营可在后台积分规则中灵活调整或关闭）
            $giftRule = Db::name('credit_rule')->where('rule_code', 'register_gift')->where('status', 1)->find();
            $giftCredits = $giftRule ? max(0, (int)$giftRule['credits_amount']) : 0;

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
                'content'     => $giftCredits > 0
                    ? "您的商家空间已开通，系统已赠送 {$giftCredits} 体验积分，立即开启 AI 商品图与套图创作吧！"
                    : '您的商家空间已开通，立即开启 AI 商品图与套图创作吧！',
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

        $lockKey = 'tide:login_fail:' . hash('sha256', strtolower($account));
        $maxAttempts = 5;
        $lockWindow = 900; // 15 分钟
        try {
            $redis = RedisClient::instance();
            $currentFails = (int)$redis->get($lockKey);
            if ($currentFails >= $maxAttempts) {
                $ttl = max(60, (int)$redis->ttl($lockKey));
                $mins = (int)ceil($ttl / 60);
                throw new BizException("账号因连续登录失败已临时锁定，请约 {$mins} 分钟后再试，或点击「忘记密码」重置", 42915, 429);
            }
        } catch (BizException $e) {
            throw $e;
        } catch (Throwable) {
            $redis = null;
        }

        $user = Db::name('sys_user')
            ->where(function ($q) use ($account) {
                $q->where('username', $account)->whereOr('email', strtolower($account));
            })
            ->whereNull('deleted_at')
            ->find();

        if (!$user || !password_verify($password, (string)$user['password_hash'])) {
            $this->logLogin($user['tenant_id'] ?? null, $user['id'] ?? null, $account, $ip, $userAgent, 'failed', '账号或密码错误');
            $fails = 1;
            if (isset($redis) && $redis !== null) {
                try {
                    $fails = (int)$redis->incr($lockKey);
                    if ($fails === 1) {
                        $redis->expire($lockKey, $lockWindow);
                    }
                } catch (Throwable) {
                }
            }
            $remaining = max(0, $maxAttempts - $fails);
            if ($remaining === 0) {
                throw new BizException('账号或密码连续错误 5 次，已临时锁定 15 分钟，请稍后再试或点击「忘记密码」重置', 42915, 429);
            }
            throw new BizException("账号或密码错误（还剩 {$remaining} 次尝试机会，连续失败 {$maxAttempts} 次将临时锁定 15 分钟）", 40110, 401);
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

        // 登录成功：清除失败计数，并汇总上次登录后的异常登录失败记录用于前端提醒
        if (isset($redis) && $redis !== null) {
            try {
                $redis->del([$lockKey]);
            } catch (Throwable) {
            }
        }
        $since = !empty($user['last_login_at']) ? (string)$user['last_login_at'] : date('Y-m-d H:i:s', time() - 86400);
        $recentFails = Db::name('sys_login_log')
            ->where('user_id', (int)$user['id'])
            ->where('login_status', 'failed')
            ->where('created_at', '>=', $since)
            ->order('id', 'desc')
            ->limit(10)
            ->select()
            ->toArray();

        Db::name('sys_user')->where('id', $user['id'])->update([
            'last_login_at' => date('Y-m-d H:i:s'),
            'last_login_ip' => $ip,
        ]);

        $this->logLogin((int)$user['tenant_id'], (int)$user['id'], (string)$user['username'], $ip, $userAgent, 'success', '登录成功');
        $payload = $this->issueLoginPayload((int)$user['id'], $ip, $userAgent);
        if (!empty($recentFails)) {
            $payload['recent_failed_logins'] = [
                'count'     => count($recentFails),
                'latest_ip' => (string)($recentFails[0]['ip'] ?? ''),
                'latest_at' => (string)($recentFails[0]['created_at'] ?? ''),
            ];
        }
        return $payload;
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
        $activePlanId = $tenant && !empty($tenant['plan_id']) && strtotime((string)($tenant['plan_expire_at'] ?? '')) > time()
            ? (int)$tenant['plan_id']
            : 0;
        $plan = $activePlanId > 0
            ? Db::name('membership_plan')->where('id', $activePlanId)->where('status', 1)->find()
            : Db::name('membership_plan')->where('code', 'free')->where('status', 1)->find();
        if (!$plan) {
            $plan = Db::name('membership_plan')->where('code', 'free')->where('status', 1)->find();
        }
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

        $unreadNotices = (new NoticeService())->countUnread((int)$user['tenant_id'], (int)$user['id']);
        $checkinRule = Db::name('credit_rule')->where('rule_code', 'daily_checkin')->where('status', 1)->find();
        $checkinCredits = $checkinRule ? (int)$checkinRule['credits_amount'] : 0;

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
            'checkin_enabled' => !\app\common\SecurityConfig::isProduction() && $checkinCredits > 0,
            'checkin_credits' => $checkinCredits,
        ];
    }

    public function sendVerificationCode(string $email, string $purpose, string $ip): array
    {
        $email = strtolower(trim($email));
        $purpose = trim($purpose);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new BizException('请输入有效的邮箱地址', 42211, 422);
        }
        if (!in_array($purpose, ['register', 'reset_password'], true)) {
            throw new BizException('不支持的验证码用途', 42219, 422);
        }

        $existing = Db::name('sys_user')->where('email', $email)->find();
        if ($purpose === 'register' && $existing) {
            throw new BizException('该邮箱已被注册，请直接登录或找回密码', 40902, 409);
        }
        if ($purpose === 'reset_password' && !$existing) {
            throw new BizException('该邮箱尚未注册账号', 40405, 404);
        }

        // 60 秒发送冷却限制（基于邮箱 + 用途）
        $recent = Db::name('auth_verification_code')
            ->where('target', $email)
            ->where('purpose', $purpose)
            ->where('created_at', '>=', date('Y-m-d H:i:s', time() - 60))
            ->order('id', 'desc')
            ->find();
        if ($recent) {
            throw new BizException('验证码发送过于频繁，请 60 秒后再试', 42910, 429);
        }

        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $secret = EnvLoader::get('JWT_SECRET', 'tide-ai-verify-secret');
        $codeHash = hash_hmac('sha256', "{$email}|{$purpose}|{$code}", $secret);
        $ttlSeconds = 600;
        $now = date('Y-m-d H:i:s');
        $expiresAt = date('Y-m-d H:i:s', time() + $ttlSeconds);

        // 通过生产级 MailService（认证 SMTP / Resend API）投递验证码邮件
        $subject = $purpose === 'register' ? '【TIDE 潮汐 AI】商家注册验证码' : '【TIDE 潮汐 AI】密码重置验证码';
        $textBody = "您好，您的验证码为：{$code}，10 分钟内有效，请勿泄露给他人。\n如非本人操作，请忽略此邮件。";
        $htmlBody = "<div style=\"font-family:sans-serif;padding:20px;color:#1A1D24\">"
            . "<h3 style=\"margin:0 0 12px\">TIDE 潮汐 AI 安全验证</h3>"
            . "<p>您的验证码为：<strong style=\"font-size:22px;letter-spacing:4px;color:#3E5BFF\">{$code}</strong></p>"
            . "<p style=\"color:#6D7485;font-size:12px\">验证码 10 分钟内有效，请勿泄露给他人。如非本人操作请忽略。</p>"
            . "</div>";
        $mailResult = (new MailService())->send($email, $subject, $textBody, $htmlBody);
        $deliveryChannel = (string)($mailResult['channel'] ?? 'dev_console');

        Db::name('auth_verification_code')->insert([
            'target'     => $email,
            'purpose'    => $purpose,
            'code_hash'  => $codeHash,
            'attempts'   => 0,
            'ip'         => $ip,
            'expires_at' => $expiresAt,
            'created_at' => $now,
        ]);

        $resp = [
            'email'            => $email,
            'purpose'          => $purpose,
            'expires_in'       => $ttlSeconds,
            'cooldown_seconds' => 60,
            'delivery_channel' => $deliveryChannel,
        ];
        if (!\app\common\SecurityConfig::isProduction() && $deliveryChannel === 'dev_console') {
            $resp['dev_preview_code'] = $code;
        }
        return $resp;
    }

    public function verifyAndConsumeCode(string $email, string $purpose, string $code): void
    {
        $email = strtolower(trim($email));
        $code = trim($code);
        if (!preg_match('/^\d{6}$/', $code)) {
            throw new BizException('请输入 6 位数字验证码', 42220, 422);
        }

        $record = Db::name('auth_verification_code')
            ->where('target', $email)
            ->where('purpose', $purpose)
            ->whereNull('used_at')
            ->order('id', 'desc')
            ->find();

        if (!$record) {
            throw new BizException('验证码不存在或已失效，请重新获取', 42221, 422);
        }
        if (strtotime((string)$record['expires_at']) < time()) {
            throw new BizException('验证码已过期，请重新获取', 42222, 422);
        }
        if ((int)$record['attempts'] >= 5) {
            throw new BizException('验证码错误次数过多，请重新获取', 42223, 422);
        }

        $secret = EnvLoader::get('JWT_SECRET', 'tide-ai-verify-secret');
        $expected = hash_hmac('sha256', "{$email}|{$purpose}|{$code}", $secret);
        if (!hash_equals((string)$record['code_hash'], $expected)) {
            Db::name('auth_verification_code')->where('id', $record['id'])->inc('attempts')->update();
            throw new BizException('验证码不正确', 42224, 422);
        }

        $affected = Db::name('auth_verification_code')
            ->where('id', $record['id'])
            ->whereNull('used_at')
            ->update(['used_at' => date('Y-m-d H:i:s')]);
        if ($affected === 0) {
            throw new BizException('验证码已被使用，请重新获取', 42225, 422);
        }
    }

    public function resetPassword(string $email, string $code, string $newPassword, string $ip): array
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new BizException('请输入有效的邮箱地址', 42211, 422);
        }
        $minLen = \app\common\SecurityConfig::isProduction() ? 12 : 8;
        if (strlen($newPassword) < $minLen) {
            throw new BizException("新密码长度不能少于 {$minLen} 位", 42216, 422);
        }

        $user = Db::name('sys_user')->where('email', $email)->find();
        if (!$user) {
            throw new BizException('该邮箱尚未注册账号', 40405, 404);
        }
        if ((int)$user['status'] !== 1) {
            throw new BizException('账号已被禁用，请联系平台管理员', 40302, 403);
        }

        $this->verifyAndConsumeCode($email, 'reset_password', $code);

        $now = date('Y-m-d H:i:s');
        Db::name('sys_user')->where('id', $user['id'])->update([
            'password_hash'        => password_hash($newPassword, PASSWORD_BCRYPT),
            'must_change_password' => 0,
            'updated_at'           => $now,
        ]);

        // 密码重置后强制注销该账号所有历史在线会话
        $this->revokeAllUserSessions((int)$user['id']);

        Db::name('sys_operation_log')->insert([
            'tenant_id'       => (int)$user['tenant_id'],
            'user_id'         => (int)$user['id'],
            'module'          => 'auth',
            'action'          => 'reset_password',
            'http_method'     => 'POST',
            'path'            => '/api/v1/auth/reset-password',
            'ip'              => $ip,
            'request_summary' => json_encode(['email' => $email], JSON_UNESCAPED_UNICODE),
            'response_code'   => 200,
            'duration_ms'     => 0,
            'created_at'      => $now,
        ]);

        return ['reset' => true, 'email' => $email];
    }

    public function legalDocuments(): array
    {
        return [
            'version'    => '2026.12',
            'updated_at' => '2026-12-16',
            'terms'      => [
                'title'   => 'TIDE 潮汐 AI 电商内容工作台用户服务协议',
                'content' => "1. 服务说明：TIDE 潮汐 AI 为电商商家提供基于人工智能的商品视觉素材生成、套图制作、详情长图、SKU 批量图及素材管理等 SaaS 技术服务。\n"
                    . "2. 账号与安全：商家应使用真实有效邮箱注册并妥善保管账号密码，因账号泄露或团队成员越权操作造成的损失由商家自行承担。\n"
                    . "3. 积分与计费：平台采用积分预冻结、任务完成后按实际成功结果结算的计费规则；生成失败的子任务对应积分自动退回可用余额。套餐与充值积分一经消耗不支持无理由现金退款，已支付订单可在【套餐与积分】中申请电子发票。\n"
                    . "4. 内容合规与版权：商家承诺上传的商品原图及参考素材拥有合法著作权或商业授权，不得上传违法违规、侵权或未经授权的第三方品牌标识；AI 生成内容仅供合法电商经营使用，商家应在使用前人工核验商品参数与广告合规性。\n"
                    . "5. 服务保障：平台将持续优化模型路由与队列稳定性，因上游 AI 供应商限流或不可抗力导致的任务失败，平台将按规则全额退还对应积分。",
            ],
            'privacy'    => [
                'title'   => 'TIDE 潮汐 AI 隐私保护政策',
                'content' => "1. 信息收集：为提供注册登录、安全风控、开票与账单服务，我们会收集您的用户名、邮箱、企业/店铺名称、登录 IP 与设备会话信息。\n"
                    . "2. 商业素材隔离：平台严格实行多租户数据隔离机制，商家上传的原始商品素材默认私有存储，仅限所属租户成员通过鉴权短时凭证访问，不会向其他商家公开或共享。\n"
                    . "3. 密码与密钥安全：用户密码采用 Bcrypt 单向加盐存储，验证码仅存储加密摘要，第三方模型与支付密钥在服务端加密管理。\n"
                    . "4. 会话与注销：您可随时在【设备管理】查看在线终端并强制下线异常设备，或联系平台管理员导出/删除您的租户数据。",
            ],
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
