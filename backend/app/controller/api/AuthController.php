<?php
declare(strict_types=1);

namespace app\controller\api;

use app\common\ApiResponse;
use app\common\BizException;
use app\service\AuthService;
use think\facade\Db;
use think\Request;
use think\Response;

class AuthController
{
    public function register(Request $request): Response
    {
        $service = new AuthService();
        $data = $service->register(
            $request->post(),
            $request->ip() ?: '127.0.0.1',
            (string)$request->header('user-agent', '')
        );
        return ApiResponse::success($data, '注册成功', 201);
    }

    public function sendCode(Request $request): Response
    {
        $service = new AuthService();
        $data = $service->sendVerificationCode(
            (string)$request->post('email', ''),
            (string)$request->post('purpose', 'register'),
            $request->ip() ?: '127.0.0.1'
        );
        return ApiResponse::success($data, '验证码已发送');
    }

    public function resetPassword(Request $request): Response
    {
        $service = new AuthService();
        $data = $service->resetPassword(
            (string)$request->post('email', ''),
            (string)$request->post('verify_code', ''),
            (string)$request->post('new_password', ''),
            $request->ip() ?: '127.0.0.1'
        );
        return ApiResponse::success($data, '密码已重置，请使用新密码登录');
    }

    public function legalDocuments(): Response
    {
        return ApiResponse::success((new AuthService())->legalDocuments());
    }

    /**
     * 公开站点基础品牌配置（仅白名单字段：平台名称、标语、品牌 Logo、注册开关）
     */
    public function siteConfig(): Response
    {
        $rows = Db::name('system_config')
            ->whereIn('config_key', ['site_name', 'site_slogan', 'site_logo', 'allow_register'])
            ->select()
            ->toArray();
        $map = [];
        foreach ($rows as $r) {
            $map[(string)$r['config_key']] = (string)($r['config_value'] ?? '');
        }
        $allowRaw = strtolower(trim($map['allow_register'] ?? 'true'));
        return ApiResponse::success([
            'site_name'      => trim($map['site_name'] ?? '') ?: 'TIDE 潮汐 AI 电商内容工作台',
            'site_slogan'    => trim($map['site_slogan'] ?? '') ?: '开启你的 AI 带货模式',
            'site_logo'      => trim($map['site_logo'] ?? '') ?: '/logo-tide.svg',
            'allow_register' => in_array($allowRaw, ['1', 'true', 'yes'], true),
        ]);
    }

    public function submitEnterpriseLead(Request $request): Response
    {
        $lead = (new \app\service\EnterpriseLeadService())->submitLead(
            $request->post(),
            $request->ip() ?: '127.0.0.1'
        );
        return ApiResponse::success($lead, '预约信息已提交，专属解决方案顾问将在 1 个工作日内联系您', 201);
    }

    public function login(Request $request): Response
    {
        $service = new AuthService();
        $account = (string)($request->post('username') ?: $request->post('account') ?: $request->post('email') ?: '');
        $password = (string)$request->post('password', '');
        $data = $service->login($account, $password, $request->ip() ?: '127.0.0.1', (string)$request->header('user-agent', ''));
        return ApiResponse::success($data, '登录成功');
    }

    public function logout(Request $request): Response
    {
        (new AuthService())->logout((string)($request->jwtJti ?? ''), (int)($request->jwtExp ?? time()));
        return ApiResponse::success(['logged_out' => true], '已安全退出');
    }

    public function profile(Request $request): Response
    {
        $data = (new AuthService())->buildProfile((int)$request->userId);
        return ApiResponse::success($data);
    }

    public function updateProfile(Request $request): Response
    {
        $userId = (int)$request->userId;
        $update = ['updated_at' => date('Y-m-d H:i:s')];
        if ($request->post('nickname') !== null) {
            $nick = trim((string)$request->post('nickname'));
            if ($nick === '' || mb_strlen($nick) > 64) {
                throw new BizException('昵称长度需在 1-64 字符之间', 42214, 422);
            }
            $update['nickname'] = $nick;
        }
        if ($request->post('phone') !== null) {
            $update['phone'] = mb_substr(trim((string)$request->post('phone')), 0, 32);
        }
        if ($request->post('avatar') !== null) {
            $update['avatar'] = mb_substr(trim((string)$request->post('avatar')), 0, 512);
        }
        if ($request->post('new_password')) {
            $oldPwd = (string)$request->post('old_password', '');
            $newPwd = (string)$request->post('new_password', '');
            $user = Db::name('sys_user')->where('id', $userId)->find();
            if (!$user || !password_verify($oldPwd, (string)$user['password_hash'])) {
                throw new BizException('原密码验证失败', 42215, 422);
            }
            if (strlen($newPwd) < (\app\common\SecurityConfig::isProduction() ? 12 : 8) || $newPwd === $oldPwd) {
                throw new BizException('新密码长度不符合要求或与原密码相同', 42216, 422);
            }
            $update['password_hash'] = password_hash($newPwd, PASSWORD_BCRYPT);
            $update['must_change_password'] = 0;
        }
        Db::name('sys_user')->where('id', $userId)->update($update);
        return ApiResponse::success((new AuthService())->buildProfile($userId), '个人资料已更新');
    }

    public function checkin(Request $request): Response
    {
        $data = (new AuthService())->dailyCheckin((int)$request->tenantId, (int)$request->userId);
        return ApiResponse::success($data, '签到成功');
    }

    public function notices(Request $request): Response
    {
        $tenantId = (int)$request->tenantId;
        $userId = (int)$request->userId;
        $items = (new \app\service\NoticeService())->listForUser($tenantId, $userId, 30);
        return ApiResponse::success($items);
    }

    public function markNoticeRead(Request $request, int $id): Response
    {
        $ok = (new \app\service\NoticeService())->markRead((int)$request->tenantId, (int)$request->userId, $id);
        return ApiResponse::success(['read' => $ok]);
    }

    public function markAllNoticesRead(Request $request): Response
    {
        $count = (new \app\service\NoticeService())->markAllRead((int)$request->tenantId, (int)$request->userId);
        return ApiResponse::success(['marked' => $count], '已全部标记为已读');
    }

    public function loginDevices(Request $request): Response
    {
        $tenantId = (int)$request->tenantId;
        $logs = Db::name('sys_login_log')
            ->where('tenant_id', $tenantId)
            ->order('id', 'desc')
            ->limit(50)
            ->select()
            ->toArray();

        // 登录异常检测：失败尝试 + 非常用 IP 登录提醒
        $abnormal = [];
        $ipCounts = [];
        foreach ($logs as $l) {
            $ipCounts[$l['ip']] = ($ipCounts[$l['ip']] ?? 0) + 1;
        }
        foreach ($logs as $l) {
            if ($l['login_status'] === 'failed') {
                $abnormal[] = [
                    'type'       => 'login_failed',
                    'severity'   => 'high',
                    'username'   => $l['username'],
                    'ip'         => $l['ip'],
                    'device'     => $l['device_info'],
                    'reason'     => '密码校验失败或异常登录尝试: ' . $l['message'],
                    'created_at' => $l['created_at'],
                ];
            } elseif (($ipCounts[$l['ip']] ?? 0) === 1 && count($ipCounts) > 1) {
                $abnormal[] = [
                    'type'       => 'new_ip',
                    'severity'   => 'medium',
                    'username'   => $l['username'],
                    'ip'         => $l['ip'],
                    'device'     => $l['device_info'],
                    'reason'     => '检测到非常用新 IP 登录终端',
                    'created_at' => $l['created_at'],
                ];
            }
        }
        return ApiResponse::success(['logs' => $logs, 'abnormal_events' => array_slice($abnormal, 0, 20)]);
    }

    public function sessions(Request $request): Response
    {
        $items = Db::name('sys_user_session')
            ->where('tenant_id', (int)$request->tenantId)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', date('Y-m-d H:i:s'))
            ->order('id', 'desc')
            ->limit(50)
            ->select()
            ->toArray();
        $curJti = (string)($request->jwtJti ?? '');
        foreach ($items as &$it) {
            $it['is_current'] = ($curJti !== '' && $it['jti'] === $curJti);
        }
        unset($it);
        return ApiResponse::success($items);
    }

    public function revokeOtherSessions(Request $request): Response
    {
        $curJti = (string)($request->jwtJti ?? '');
        $others = Db::name('sys_user_session')
            ->where('tenant_id', (int)$request->tenantId)
            ->where('user_id', (int)$request->userId)
            ->whereNull('revoked_at')
            ->where('jti', '<>', $curJti)
            ->select()
            ->toArray();
        $auth = new AuthService();
        foreach ($others as $s) {
            $auth->logout((string)$s['jti'], strtotime((string)$s['expires_at']));
        }
        $cnt = count($others);
        return ApiResponse::success(['revoked_count' => $cnt], "已强制下线 {$cnt} 台其他设备");
    }

    public function invitations(Request $request): Response
    {
        $items = Db::name('sys_team_invitation')
            ->where('tenant_id', (int)$request->tenantId)
            ->order('id', 'desc')
            ->limit(30)
            ->select()
            ->toArray();
        return ApiResponse::success($items);
    }

    private function assertTeamManager(Request $request): array
    {
        $rel = Db::name('sys_tenant_user')
            ->where('tenant_id', (int)$request->tenantId)
            ->where('user_id', (int)$request->userId)
            ->find();
        $isSuper = (int)($request->authUser['is_super_admin'] ?? 0) === 1;
        if (!$isSuper && (!$rel || ((int)$rel['is_owner'] !== 1 && $rel['member_role'] !== 'admin'))) {
            throw new BizException('无权限：仅租户主账号或团队管理员可执行成员管理与邀请操作', 40328, 403);
        }
        return $rel ?: ['is_owner' => 1, 'member_role' => 'owner'];
    }

    private function revokeAllUserSessions(int $tenantId, int $userId): void
    {
        $sessions = Db::name('sys_user_session')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->whereNull('revoked_at')
            ->select()
            ->toArray();
        $auth = new AuthService();
        foreach ($sessions as $s) {
            $auth->logout((string)$s['jti'], strtotime((string)$s['expires_at']));
        }
    }

    public function createInvitation(Request $request): Response
    {
        $actor = $this->assertTeamManager($request);
        $tenantId = (int)$request->tenantId;
        $email = strtolower(trim((string)$request->post('email', '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new BizException('请输入有效的被邀请人邮箱', 42219, 422);
        }
        $role = in_array((string)$request->post('member_role', 'member'), ['admin', 'operator', 'member'], true)
            ? (string)$request->post('member_role', 'member')
            : 'member';
        if ($role === 'admin' && (int)($actor['is_owner'] ?? 0) !== 1 && (int)($request->authUser['is_super_admin'] ?? 0) !== 1) {
            throw new BizException('仅租户主账号可邀请团队管理员角色', 40329, 403);
        }

        $code = 'INV_' . strtoupper(bin2hex(random_bytes(8)));
        $expiresAt = date('Y-m-d H:i:s', strtotime('+7 days'));
        $inviterUserId = (int)$request->userId;

        $id = Db::transaction(function () use ($tenantId, $inviterUserId, $email, $role, $code, $expiresAt) {
            $now = date('Y-m-d H:i:s');
            $tenant = Db::name('sys_tenant')->where('id', $tenantId)->lock(true)->find();
            $currentCount = (int)Db::name('sys_tenant_user')->where('tenant_id', $tenantId)->where('status', 1)->count();
            $pendingInvites = (int)Db::name('sys_team_invitation')
                ->where('tenant_id', $tenantId)
                ->where('status', 'pending')
                ->where('expires_at', '>', $now)
                ->count();
            $maxMembers = (int)($tenant['max_members'] ?? 5);
            if (($currentCount + $pendingInvites) >= $maxMembers) {
                throw new BizException("当前团队成员及待接受邀请已达配额上限 ({$maxMembers} 人)，无法继续邀请", 40325, 403);
            }
            return (int)Db::name('sys_team_invitation')->insertGetId([
                'tenant_id'       => $tenantId,
                'inviter_user_id' => $inviterUserId,
                'email'           => $email,
                'member_role'     => $role,
                'invite_code'     => $code,
                'status'          => 'pending',
                'expires_at'      => $expiresAt,
                'created_at'      => $now,
            ]);
        });

        $row = Db::name('sys_team_invitation')->where('id', $id)->find();
        $row['invite_link'] = rtrim((string)\app\common\EnvLoader::get('FRONTEND_URL', 'http://localhost:5173'), '/') . "/login?invite={$code}";
        return ApiResponse::success($row, '团队邀请链接已生成', 201);
    }

    public function revokeInvitation(Request $request, int $id): Response
    {
        Db::name('sys_team_invitation')
            ->where('id', $id)
            ->where('tenant_id', (int)$request->tenantId)
            ->update(['status' => 'revoked']);
        return ApiResponse::success(['revoked' => true], '邀请已撤销');
    }

    public function revokeSession(Request $request, string $jti): Response
    {
        $sess = Db::name('sys_user_session')
            ->where('jti', $jti)
            ->where('tenant_id', (int)$request->tenantId)
            ->find();
        if (!$sess) {
            throw new BizException('会话不存在或无权操作', 40415, 404);
        }
        (new AuthService())->logout($jti, strtotime((string)$sess['expires_at']));
        return ApiResponse::success(['revoked' => true], '已强制下线该设备');
    }

    public function teamMembers(Request $request): Response
    {
        $members = Db::name('sys_tenant_user')
            ->alias('tu')
            ->join('sys_user u', 'u.id = tu.user_id')
            ->where('tu.tenant_id', (int)$request->tenantId)
            ->whereNull('u.deleted_at')
            ->field('u.id, u.username, u.email, u.nickname, u.status, u.last_login_at, u.last_login_ip, tu.is_owner, tu.member_role, tu.created_at')
            ->select()
            ->toArray();
        return ApiResponse::success($members);
    }

    public function createTeamMember(Request $request): Response
    {
        $this->assertTeamManager($request);
        $tenantId = (int)$request->tenantId;

        $username = trim((string)$request->post('username', ''));
        $email = strtolower(trim((string)$request->post('email', '')));
        $password = (string)$request->post('password', '');
        $nickname = trim((string)$request->post('nickname', $username));
        $memberRole = in_array((string)$request->post('member_role', 'member'), ['admin', 'operator', 'member'], true)
            ? (string)$request->post('member_role', 'member')
            : 'member';

        if (strlen($username) < 3 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
            throw new BizException('请填写合法的用户名(>=3位)、邮箱和初始密码(>=8位)', 42218, 422);
        }
        if (Db::name('sys_user')->where('username', $username)->whereOr('email', $email)->find()) {
            throw new BizException('用户名或邮箱已存在', 40903, 409);
        }

        $uid = Db::transaction(function () use ($tenantId, $username, $email, $password, $nickname, $memberRole) {
            $tenant = Db::name('sys_tenant')->where('id', $tenantId)->lock(true)->find();
            $currentCount = (int)Db::name('sys_tenant_user')->where('tenant_id', $tenantId)->where('status', 1)->count();
            $maxMembers = (int)($tenant['max_members'] ?? 5);
            if ($currentCount >= $maxMembers) {
                throw new BizException("当前套餐最多支持 {$maxMembers} 名团队成员，请升级套餐", 40325, 403);
            }

            $now = date('Y-m-d H:i:s');
            $userId = (int)Db::name('sys_user')->insertGetId([
                'tenant_id'            => $tenantId,
                'username'             => $username,
                'email'                => $email,
                'password_hash'        => password_hash($password, PASSWORD_BCRYPT),
                'nickname'             => $nickname,
                'is_super_admin'       => 0,
                'must_change_password' => 1,
                'status'               => 1,
                'created_at'           => $now,
                'updated_at'           => $now,
            ]);
            Db::name('sys_tenant_user')->insert([
                'tenant_id'   => $tenantId,
                'user_id'     => $userId,
                'is_owner'    => 0,
                'member_role' => $memberRole,
                'status'      => 1,
                'created_at'  => $now,
                'updated_at'  => $now,
            ]);
            $roleId = (int)Db::name('sys_role')->where('code', 'merchant_member')->value('id');
            if ($roleId > 0) {
                Db::name('sys_user_role')->insert(['user_id' => $userId, 'role_id' => $roleId, 'created_at' => $now]);
            }
            return $userId;
        });

        return ApiResponse::success(['user_id' => $uid], '团队成员已创建', 201);
    }

    public function updateTeamMember(Request $request, int $id): Response
    {
        $this->assertTeamManager($request);
        $tenantId = (int)$request->tenantId;
        if ($id === (int)$request->userId) {
            throw new BizException('禁止修改自身团队角色或状态', 40331, 403);
        }
        $rel = Db::name('sys_tenant_user')->where('tenant_id', $tenantId)->where('user_id', $id)->find();
        if (!$rel || (int)$rel['is_owner'] === 1) {
            throw new BizException('成员不存在或不可修改主账号', 40326, 403);
        }
        if ($request->has('member_role')) {
            Db::name('sys_tenant_user')->where('id', $rel['id'])->update(['member_role' => (string)$request->param('member_role'), 'updated_at' => date('Y-m-d H:i:s')]);
        }
        if ($request->has('status')) {
            $newStatus = (int)$request->param('status');
            Db::name('sys_user')->where('id', $id)->where('tenant_id', $tenantId)->update(['status' => $newStatus, 'updated_at' => date('Y-m-d H:i:s')]);
            if ($newStatus === 0) {
                $this->revokeAllUserSessions($tenantId, $id);
            }
        }
        if ($request->has('nickname')) {
            Db::name('sys_user')->where('id', $id)->where('tenant_id', $tenantId)->update(['nickname' => (string)$request->param('nickname'), 'updated_at' => date('Y-m-d H:i:s')]);
        }
        return ApiResponse::success(['updated' => true], '成员信息已更新');
    }

    public function deleteTeamMember(Request $request, int $id): Response
    {
        $this->assertTeamManager($request);
        $tenantId = (int)$request->tenantId;
        $rel = Db::name('sys_tenant_user')->where('tenant_id', $tenantId)->where('user_id', $id)->find();
        if (!$rel || (int)$rel['is_owner'] === 1) {
            throw new BizException('成员不存在或不可删除主账号', 40327, 403);
        }
        $this->revokeAllUserSessions($tenantId, $id);
        Db::name('sys_tenant_user')->where('id', $rel['id'])->delete();
        Db::name('sys_user')->where('id', $id)->where('tenant_id', $tenantId)->update(['status' => 0, 'deleted_at' => date('Y-m-d H:i:s')]);
        return ApiResponse::success(['deleted' => true], '成员已移除且原会话已立即失效');
    }

    public function dicts(): Response
    {
        $rows = Db::name('system_dict')->where('status', 1)->order('sort_order', 'asc')->select()->toArray();
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row['dict_type']][] = [
                'code'  => $row['dict_code'],
                'label' => $row['dict_label'],
                'extra' => json_decode((string)($row['extra_json'] ?? '{}'), true) ?: [],
            ];
        }
        return ApiResponse::success($grouped);
    }
}
