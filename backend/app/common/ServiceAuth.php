<?php
declare(strict_types=1);

namespace app\common;

use GuzzleHttp\Client;
use think\facade\Log;
use think\Request;
use Throwable;

class ServiceAuth
{
    public const TIMESTAMP_WINDOW_SECONDS = 300;
    public const RATE_LIMIT_PER_MIN = 600;

    public static function activeSecret(): string
    {
        $secret = trim((string)EnvLoader::get('INTERNAL_SERVICE_SECRET', ''));
        if ($secret === '') {
            $secret = trim((string)EnvLoader::get('INTERNAL_WEBHOOK_SECRET', ''));
        }
        return $secret;
    }

    public static function canonicalString(
        string $method,
        string $path,
        string $timestamp,
        string $nonce,
        string $rawBody
    ): string {
        $bodyHash = hash('sha256', $rawBody);
        return strtoupper($method) . "\n" . $path . "\n" . $timestamp . "\n" . $nonce . "\n" . $bodyHash;
    }

    public static function signHeaders(
        string $method,
        string $path,
        string $rawBody,
        string $serviceId = 'tide-php-backend',
        ?string $secret = null,
        ?string $timestamp = null,
        ?string $nonce = null
    ): array {
        $key = $secret !== null ? trim($secret) : self::activeSecret();
        if ($key === '') {
            throw new BizException('内部服务认证密钥 INTERNAL_SERVICE_SECRET 未配置', 50091, 500);
        }
        $ts = $timestamp ?? (string)time();
        $nc = $nonce ?? bin2hex(random_bytes(16));
        $canonical = self::canonicalString($method, $path, $ts, $nc, $rawBody);
        $sig = hash_hmac('sha256', $canonical, $key);

        return [
            'X-Service-Id'        => $serviceId,
            'X-Service-Timestamp' => $ts,
            'X-Service-Nonce'     => $nc,
            'X-Service-Signature' => $sig,
        ];
    }

    /**
     * 校验来自 Python Worker/AI 服务的内部 HMAC-SHA256 签名、时间窗口、Redis Nonce 防重放与频率限制
     */
    public static function verifyIncomingRequest(Request $request, string $rawBody): string
    {
        $serviceId = trim((string)$request->header('x-service-id', ''));
        $tsStr = trim((string)$request->header('x-service-timestamp', ''));
        $nonce = trim((string)$request->header('x-service-nonce', ''));
        $signature = trim((string)$request->header('x-service-signature', ''));
        $ip = $request->ip() ?: 'unknown';
        $path = parse_url($request->url(), PHP_URL_PATH) ?: ('/' . ltrim($request->pathinfo(), '/'));

        if ($serviceId === '' || $tsStr === '' || $nonce === '' || $signature === '') {
            Log::warning("INTERNAL_AUTH_MISSING ip={$ip} path={$path}");
            throw new BizException('缺少内部服务认证签名头', 40190, 401);
        }

        $allowed = array_filter(array_map('trim', explode(',', (string)EnvLoader::get('INTERNAL_ALLOWED_SERVICES', 'tide-php-backend,tide-ai-worker'))));
        if (!in_array($serviceId, $allowed, true)) {
            Log::warning("INTERNAL_AUTH_UNKNOWN_SERVICE ip={$ip} path={$path} service={$serviceId}");
            throw new BizException('未授权的内部服务身份', 40390, 403);
        }

        if (strlen($nonce) < 16 || strlen($nonce) > 128) {
            Log::warning("INTERNAL_AUTH_BAD_NONCE ip={$ip} path={$path}");
            throw new BizException('无效的 Nonce 格式', 40191, 401);
        }

        if (!ctype_digit($tsStr)) {
            throw new BizException('无效的时间戳格式', 40192, 401);
        }
        $ts = (int)$tsStr;
        if (abs(time() - $ts) > self::TIMESTAMP_WINDOW_SECONDS) {
            Log::warning("INTERNAL_AUTH_EXPIRED ip={$ip} path={$path} ts={$ts}");
            throw new BizException('请求时间戳超出允许窗口', 40193, 401);
        }

        $canonical = self::canonicalString($request->method(), $path, $tsStr, $nonce, $rawBody);
        $candidates = array_filter([
            self::activeSecret(),
            trim((string)EnvLoader::get('INTERNAL_SERVICE_SECRET_PREVIOUS', '')),
        ]);

        $matched = false;
        foreach ($candidates as $key) {
            $expected = hash_hmac('sha256', $canonical, $key);
            if (hash_equals($expected, strtolower($signature))) {
                $matched = true;
                break;
            }
        }
        if (!$matched) {
            Log::warning("INTERNAL_AUTH_BAD_SIG ip={$ip} path={$path} service={$serviceId}");
            throw new BizException('内部服务 HMAC 签名验证失败', 40194, 401);
        }

        // Redis Nonce 防重放 + 内部频率限制
        try {
            $redis = RedisClient::instance();
            $nonceKey = "tide:sec:nonce:php:{$serviceId}:{$nonce}";
            $setResult = $redis->set($nonceKey, '1', 'EX', self::TIMESTAMP_WINDOW_SECONDS + 60, 'NX');
            if (!$setResult) {
                Log::warning("INTERNAL_AUTH_REPLAY ip={$ip} path={$path} service={$serviceId}");
                throw new BizException('检测到重放攻击：Nonce 已被使用', 40195, 401);
            }
            $rlKey = "tide:sec:rl:php_internal:{$serviceId}";
            $cnt = (int)$redis->incr($rlKey);
            if ($cnt === 1) {
                $redis->expire($rlKey, 60);
            }
            if ($cnt > self::RATE_LIMIT_PER_MIN) {
                throw new BizException('内部回调请求频率超限', 42990, 429);
            }
        } catch (BizException $e) {
            throw $e;
        } catch (Throwable $e) {
            if (SecurityConfig::isProduction()) {
                throw new BizException('安全防重放存储不可用', 50390, 503);
            }
        }

        return $serviceId;
    }

    /**
     * 向 Python AI 服务发起带完整 HMAC-SHA256 签名的 POST 请求
     */
    public static function postToAiService(string $path, array $payload, float $timeout = 45.0): array
    {
        $aiBase = rtrim((string)EnvLoader::get('AI_SERVICE_URL', 'http://127.0.0.1:8001'), '/');
        $cleanPath = '/' . ltrim($path, '/');
        $rawBody = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($rawBody === false) {
            throw new BizException('请求序列化失败', 50092, 500);
        }
        $headers = array_merge(
            ['Content-Type' => 'application/json'],
            self::signHeaders('POST', $cleanPath, $rawBody, 'tide-php-backend')
        );

        $client = new Client(['timeout' => $timeout, 'http_errors' => false]);
        $resp = $client->post($aiBase . $cleanPath, [
            'body'    => $rawBody,
            'headers' => $headers,
        ]);

        $status = $resp->getStatusCode();
        $data = json_decode((string)$resp->getBody(), true) ?: [];
        if ($status >= 400) {
            $detail = (string)($data['detail'] ?? $data['message'] ?? "AI 服务返回 HTTP {$status}");
            throw new BizException($detail, 50200 + ($status % 100), $status >= 500 ? 502 : $status);
        }
        return $data;
    }
}
