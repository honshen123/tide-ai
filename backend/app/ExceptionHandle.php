<?php
declare(strict_types=1);

namespace app;

use app\common\ApiResponse;
use app\common\BizException;
use think\exception\Handle;
use think\exception\HttpException;
use think\exception\ValidateException;
use think\Response;
use Throwable;

class ExceptionHandle extends Handle
{
    public function render($request, Throwable $e): Response
    {
        if ($e instanceof BizException) {
            return ApiResponse::error($e->getMessage(), $e->getBizCode(), $e->getHttpStatus(), $e->getData());
        }
        if ($e instanceof ValidateException) {
            return ApiResponse::error($e->getMessage(), 42200, 422);
        }
        if ($e instanceof HttpException) {
            return ApiResponse::error($e->getMessage() ?: '请求路由不存在或方法不支持', $e->getStatusCode() * 100, $e->getStatusCode());
        }
        $debug = \app\common\EnvLoader::get('APP_DEBUG', 'false') === 'true';
        $msg = $debug ? ($e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()) : '服务器内部异常，请稍后重试';
        return ApiResponse::error($msg, 50000, 500);
    }
}
