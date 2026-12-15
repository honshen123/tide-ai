<?php
declare(strict_types=1);

/**
 * PHP 内置服务器路由入口 (本地开发用: php -S 127.0.0.1:8000 -t public public/router.php)
 * 同时支持 /storage/* 静态媒体文件直接访问与 /api/* ThinkPHP 路由
 */
$uri = urldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');

if (str_starts_with($uri, '/storage/')) {
    $relative = ltrim(substr($uri, strlen('/storage/')), '/');
    // 防止目录穿越
    if (str_contains($relative, '..')) {
        http_response_code(403);
        echo 'Forbidden';
        return true;
    }
    $file = dirname(__DIR__) . '/storage/uploads/' . $relative;
    if (is_file($file)) {
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $mimeMap = [
            'png'  => 'image/png',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'gif'  => 'image/gif',
            'svg'  => 'image/svg+xml',
            'mp4'  => 'video/mp4',
            'zip'  => 'application/zip',
            'json' => 'application/json',
        ];
        header('Content-Type: ' . ($mimeMap[$ext] ?? 'application/octet-stream'));
        header('Access-Control-Allow-Origin: *');
        header('Cache-Control: public, max-age=86400');
        readfile($file);
        return true;
    }
    http_response_code(404);
    echo 'File not found';
    return true;
}

if ($uri !== '/' && is_file(__DIR__ . $uri)) {
    return false;
}

require __DIR__ . '/index.php';
return true;
