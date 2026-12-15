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
            if (strlen($newPwd) < 8) {
                throw new BizException('新密码长度不能少于 8 位', 42216, 422);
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
        $items = Db::name('system_notice')
            ->where(function ($q) use ($tenantId, $userId) {
                $q->where('user_id', $userId)
                  ->whereOr(function ($q2) use ($tenantId) {
                      $q2->where('tenant_id', $tenantId)->whereNull('user_id');
                  })
                  ->whereOr(function ($q3) {
                      $q3->whereNull('tenant_id')->whereNull('user_id');
                  });
            })
            ->order('id', 'desc')
            ->limit(30)
            ->select()
            ->toArray();
        return ApiResponse::success($items);
    }

    public function markNoticeRead(Request $request, int $id): Response
    {
        Db::name('system_notice')
            ->where('id', $id)
            ->where(function ($q) use ($request) {
                $q->where('user_id', (int)$request->userId)->whereOr('tenant_id', (int)$request->tenantId);
            })
            ->update(['is_read' => 1]);
        return ApiResponse::success(['read' => true]);
    }

    public function loginDevices(Request $request): Response
    {
        $logs = Db::name('sys_login_log')
            ->where('tenant_id', (int)$request->tenantId)
            ->order('id', 'desc')
            ->limit(30)
            ->select()
            ->toArray();
        return ApiResponse::success($logs);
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
        return ApiResponse::success($items);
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
        $tenantId = (int)$request->tenantId;
        $tenant = Db::name('sys_tenant')->where('id', $tenantId)->find();
        $currentCount = (int)Db::name('sys_tenant_user')->where('tenant_id', $tenantId)->where('status', 1)->count();
        $maxMembers = (int)($tenant['max_members'] ?? 5);
        if ($currentCount >= $maxMembers) {
            throw new BizException("当前套餐最多支持 {$maxMembers} 名团队成员，请升级套餐", 40325, 403);
        }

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
        $tenantId = (int)$request->tenantId;
        $rel = Db::name('sys_tenant_user')->where('tenant_id', $tenantId)->where('user_id', $id)->find();
        if (!$rel || (int)$rel['is_owner'] === 1) {
            throw new BizException('成员不存在或不可修改主账号', 40326, 403);
        }
        if ($request->has('member_role')) {
            Db::name('sys_tenant_user')->where('id', $rel['id'])->update(['member_role' => (string)$request->param('member_role'), 'updated_at' => date('Y-m-d H:i:s')]);
        }
        if ($request->has('status')) {
            Db::name('sys_user')->where('id', $id)->where('tenant_id', $tenantId)->update(['status' => (int)$request->param('status'), 'updated_at' => date('Y-m-d H:i:s')]);
        }
        if ($request->has('nickname')) {
            Db::name('sys_user')->where('id', $id)->where('tenant_id', $tenantId)->update(['nickname' => (string)$request->param('nickname'), 'updated_at' => date('Y-m-d H:i:s')]);
        }
        return ApiResponse::success(['updated' => true], '成员信息已更新');
    }

    public function deleteTeamMember(Request $request, int $id): Response
    {
        $tenantId = (int)$request->tenantId;
        $rel = Db::name('sys_tenant_user')->where('tenant_id', $tenantId)->where('user_id', $id)->find();
        if (!$rel || (int)$rel['is_owner'] === 1) {
            throw new BizException('成员不存在或不可删除主账号', 40327, 403);
        }
        Db::name('sys_tenant_user')->where('id', $rel['id'])->delete();
        Db::name('sys_user')->where('id', $id)->where('tenant_id', $tenantId)->update(['status' => 0, 'deleted_at' => date('Y-m-d H:i:s')]);
        return ApiResponse::success(['deleted' => true], '成员已移除');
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
