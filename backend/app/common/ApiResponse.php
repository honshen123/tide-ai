<?php
declare(strict_types=1);

namespace app\common;

use think\Response;

class ApiResponse
{
    public static function success(mixed $data = null, string $message = 'ok', int $httpStatus = 200): Response
    {
        return json([
            'code'       => 0,
            'message'    => $message,
            'data'       => $data,
            'request_id' => self::requestId(),
            'timestamp'  => time(),
        ], $httpStatus);
    }

    public static function paginated(array $items, int $total, int $page, int $pageSize, array $extra = []): Response
    {
        return self::success(array_merge([
            'items'     => $items,
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ], $extra));
    }

    public static function error(string $message, int $code = 40000, int $httpStatus = 400, mixed $data = null): Response
    {
        return json([
            'code'       => $code,
            'message'    => $message,
            'data'       => $data,
            'request_id' => self::requestId(),
            'timestamp'  => time(),
        ], $httpStatus);
    }

    private static function requestId(): string
    {
        static $rid = null;
        if ($rid === null) {
            $rid = 'req_' . bin2hex(random_bytes(8));
        }
        return $rid;
    }
}
