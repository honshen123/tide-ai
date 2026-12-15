<?php
declare(strict_types=1);

namespace app\middleware;

use Closure;
use think\facade\Db;
use think\Request;
use think\Response;
use Throwable;

class OperationLogMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $start = microtime(true);
        $response = $next($request);
        $method = strtoupper($request->method());

        if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            try {
                $payload = $request->post();
                // 脱敏敏感字段
                foreach (['password', 'password_hash', 'api_key', 'secret', 'token'] as $sensitive) {
                    if (isset($payload[$sensitive])) {
                        $payload[$sensitive] = '******';
                    }
                }
                $path = '/' . ltrim($request->pathinfo(), '/');
                $parts = explode('/', trim($path, '/'));
                $module = $parts[2] ?? ($parts[0] ?? 'api');
                Db::name('sys_operation_log')->insert([
                    'tenant_id'       => $request->tenantId ?? null,
                    'user_id'         => $request->userId ?? null,
                    'module'          => substr($module, 0, 64),
                    'action'          => substr($method . ' ' . $path, 0, 64),
                    'http_method'     => $method,
                    'path'            => substr($path, 0, 255),
                    'ip'              => $request->ip() ?: '127.0.0.1',
                    'request_summary' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                    'response_code'   => $response->getCode(),
                    'duration_ms'     => (int)round((microtime(true) - $start) * 1000),
                    'created_at'      => date('Y-m-d H:i:s'),
                ]);
            } catch (Throwable) {
                // 审计写失败不影响主请求
            }
        }
        return $response;
    }
}
