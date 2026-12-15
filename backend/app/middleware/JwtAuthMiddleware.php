<?php
declare(strict_types=1);

namespace app\middleware;

use app\common\BizException;
use app\common\EnvLoader;
use app\common\RedisClient;
use Closure;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use think\facade\Db;
use think\Request;
use think\Response;
use Throwable;

class JwtAuthMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $authHeader = (string)$request->header('authorization', '');
        $token = '';
        if (preg_match('/^Bearer\s+(.+)$/i', $authHeader, $matches)) {
            $token = trim($matches[1]);
        } elseif ($request->param('token')) {
            $token = trim((string)$request->param('token'));
        }

        if ($token === '') {
            throw new BizException('未登录或认证令牌缺失', 40100, 401);
        }

        $secret = EnvLoader::get('JWT_SECRET', 'tide-ai-jwt-secret-change-me-in-production-2026');
        try {
            $decoded = JWT::decode($token, new Key($secret, 'HS256'));
        } catch (Throwable) {
            throw new BizException('登录已失效，请重新登录', 40101, 401);
        }

        // 检查退出黑名单
        try {
            $jti = $decoded->jti ?? '';
            if ($jti !== '' && RedisClient::instance()->get("tide:jwt:blacklist:{$jti}")) {
                throw new BizException('令牌已注销，请重新登录', 40102, 401);
            }
        } catch (BizException $e) {
            throw $e;
        } catch (Throwable) {
            // Redis不可用时不阻断已验签的JWT
        }

        $userId = (int)($decoded->sub ?? 0);
        $user = Db::name('sys_user')->where('id', $userId)->whereNull('deleted_at')->find();
        if (!$user || (int)$user['status'] !== 1) {
            throw new BizException('账号不存在或已被禁用', 40103, 401);
        }

        $tenantId = (int)$user['tenant_id'];
        $tenant = Db::name('sys_tenant')->where('id', $tenantId)->whereNull('deleted_at')->find();
        if (!$tenant || (int)$tenant['status'] !== 1) {
            throw new BizException('所属商家租户已被禁用', 40301, 403);
        }

        // 查询用户RBAC权限
        $permissions = Db::name('sys_permission')
            ->alias('p')
            ->join('sys_role_permission rp', 'rp.permission_id = p.id')
            ->join('sys_user_role ur', 'ur.role_id = rp.role_id')
            ->where('ur.user_id', $userId)
            ->column('p.code');

        $roles = Db::name('sys_role')
            ->alias('r')
            ->join('sys_user_role ur', 'ur.role_id = r.id')
            ->where('ur.user_id', $userId)
            ->column('r.code');

        unset($user['password_hash']);
        $request->authUser = $user;
        $request->authTenant = $tenant;
        $request->userId = $userId;
        $request->tenantId = $tenantId;
        $request->permissions = array_values(array_unique($permissions));
        $request->roles = array_values(array_unique($roles));
        $request->jwtJti = $decoded->jti ?? '';
        $request->jwtExp = (int)($decoded->exp ?? time());

        return $next($request);
    }
}
