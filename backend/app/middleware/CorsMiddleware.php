<?php
declare(strict_types=1);

namespace app\middleware;

use Closure;
use think\Request;
use think\Response;

class CorsMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if (strtoupper($request->method()) === 'OPTIONS') {
            return Response::create('', 'html', 204)->header($this->corsHeaders($request));
        }
        $response = $next($request);
        return $response->header($this->corsHeaders($request));
    }

    private function corsHeaders(Request $request): array
    {
        $origin = $request->header('origin') ?: '*';
        return [
            'Access-Control-Allow-Origin'      => $origin,
            'Access-Control-Allow-Methods'     => 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
            'Access-Control-Allow-Headers'     => 'Authorization, Content-Type, X-Requested-With, X-Idempotency-Key, X-Tenant-Id',
            'Access-Control-Allow-Credentials' => 'true',
            'Access-Control-Max-Age'           => '86400',
        ];
    }
}
