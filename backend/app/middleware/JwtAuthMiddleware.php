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
        // P1-012: 严禁通过 URL Query 传递长期 JWT，仅允许 Authorization: Bearer 头
        $authHeader = (string)$request->header('authorization', '');
        $token = '';
        if (preg_match('/^Bearer\s+(.+)$/i', $authHeader, $matches)) {
            $token = trim($matches[1]);
        }

        if ($token === '') {
            throw new BizException('未登录或认证令牌缺失（禁止通过 URL 传递 JWT）', 40100, 401);
        }

        $decoded = $this->decodeWithRotation($token);

        $jti = (string)($decoded->jti ?? '');
        try {
            if ($jti !== '' && RedisClient::instance()->get("tide:jwt:blacklist:{$jti}")) {
                throw new BizException('令牌已注销，请重新登录', 40102, 401);
            }
        } catch (BizException $e) {
            throw $e;
        } catch (Throwable) {
        }

        // 检查在线设备会话是否已被强制下线，并更新最近活跃时间
        if ($jti !== '') {
            $sess = Db::name('sys_user_session')->where('jti', $jti)->find();
            if ($sess && $sess['revoked_at'] !== null) {
                throw new BizException('当前设备会话已被强制下线，请重新登录', 40104, 401);
            }
            if ($sess && (time() - strtotime((string)$sess['last_active_at'])) >= 60) {
                Db::name('sys_user_session')->where('id', $sess['id'])->update(['last_active_at' => date('Y-m-d H:i:s')]);
            }
        }

        $userId = (int)($decoded->sub ?? 0);
        $user = Db::name('sys_user')->where('id', $userId)->whereNull('deleted_at')->find();
        if (!$user || (int)$user['status'] !== 1) {
            throw new BizException('账号不存在或已被禁用', 40103, 401);
        }

        if (\app\common\SecurityConfig::isProduction() && (int)($user['must_change_password'] ?? 0) === 1) {
            $path = trim($request->pathinfo(), '/');
            if (!in_array($path, ['api/v1/user/profile', 'api/v1/auth/logout'], true)) {
                throw new BizException('首次登录须先修改密码', 40347, 403);
            }
        }
        $tenantId = (int)$user['tenant_id'];
        $tenant = Db::name('sys_tenant')->where('id', $tenantId)->whereNull('deleted_at')->find();
        if (!$tenant || (int)$tenant['status'] !== 1) {
            throw new BizException('所属商家租户已被禁用', 40301, 403);
        }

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
        $request->jwtJti = $jti;
        $request->jwtExp = (int)($decoded->exp ?? time());

        return $next($request);
    }

    private function decodeWithRotation(string $token): object
    {
        $secrets = array_filter([
            trim((string)EnvLoader::get('JWT_SECRET', '')),
            trim((string)EnvLoader::get('JWT_SECRET_PREVIOUS', '')),
        ]);
        foreach ($secrets as $sec) {
            try {
                return JWT::decode($token, new Key($sec, 'HS256'));
            } catch (Throwable) {
                continue;
            }
        }
        throw new BizException('登录已失效，请重新登录', 40101, 401);
    }
}
