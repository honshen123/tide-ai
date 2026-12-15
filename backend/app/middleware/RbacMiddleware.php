<?php
declare(strict_types=1);

namespace app\middleware;

use app\common\BizException;
use Closure;
use think\Request;
use think\Response;

class RbacMiddleware
{
    public function handle(Request $request, Closure $next, string $permission = ''): Response
    {
        $user = $request->authUser ?? null;
        if (!$user) {
            throw new BizException('未认证访问', 40100, 401);
        }

        if ((int)($user['is_super_admin'] ?? 0) === 1) {
            return $next($request);
        }

        $userPerms = $request->permissions ?? [];
        if ($permission === 'admin') {
            $hasAnyAdmin = false;
            foreach ($userPerms as $perm) {
                if (str_starts_with($perm, 'admin:')) {
                    $hasAnyAdmin = true;
                    break;
                }
            }
            if (!$hasAnyAdmin) {
                throw new BizException('无管理员权限，禁止访问后台接口', 40300, 403);
            }
            return $next($request);
        }

        if ($permission !== '' && !in_array($permission, $userPerms, true)) {
            throw new BizException("缺少操作权限: {$permission}", 40300, 403);
        }

        return $next($request);
    }
}
