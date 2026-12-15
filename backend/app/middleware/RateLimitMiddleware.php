<?php
declare(strict_types=1);

namespace app\middleware;

use app\common\BizException;
use app\common\RedisClient;
use Closure;
use think\Request;
use think\Response;
use Throwable;

class RateLimitMiddleware
{
    public function handle(Request $request, Closure $next, array|string $params = 'api'): Response
    {
        if (is_array($params)) {
            $scope = (string)($params[0] ?? 'api');
            $limit = (int)($params[1] ?? 120);
            $windowSec = (int)($params[2] ?? 60);
        } else {
            $scope = $params;
            $limit = 120;
            $windowSec = 60;
        }
        $ip = $request->ip() ?: '127.0.0.1';
        $key = "tide:ratelimit:{$scope}:{$ip}";
        try {
            $redis = RedisClient::instance();
            $current = (int)$redis->incr($key);
            if ($current === 1) {
                $redis->expire($key, $windowSec);
            }
            if ($current > $limit) {
                throw new BizException('请求过于频繁，请稍后再试', 42900, 429);
            }
        } catch (BizException $e) {
            throw $e;
        } catch (Throwable) {
            // Redis降级时不阻断正常业务
        }
        return $next($request);
    }
}
