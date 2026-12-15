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
