<?php
declare(strict_types=1);

namespace app\middleware;

use app\common\BizException;
use Closure;
use think\Request;
use think\Response;

class RbacMiddleware
{
    /**
     * P1-010: 严格细粒度 RBAC 权限校验，彻底禁止“任意 admin:* 即可访问全部后台”
     */
    public function handle(Request $request, Closure $next, string $permission = ''): Response
    {
        $user = $request->authUser ?? null;
        if (!$user) {
            throw new BizException('未认证访问', 40100, 401);
        }

        // 超级管理员拥有平台全部权限
        if ((int)($user['is_super_admin'] ?? 0) === 1) {
            return $next($request);
        }

        if ($permission === '') {
            throw new BizException('路由未声明所需权限码，默认拒绝访问', 40301, 403);
        }

        $userPerms = $request->permissions ?? [];
        if (!in_array($permission, $userPerms, true)) {
            throw new BizException("无权执行此操作，缺少权限码: {$permission}", 40300, 403);
        }

        return $next($request);
    }
}
