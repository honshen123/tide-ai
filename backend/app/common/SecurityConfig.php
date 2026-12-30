<?php
declare(strict_types=1);

namespace app\common;

use think\facade\Db;
use Throwable;

class SecurityConfig
{
    private const WEAK_MARKERS = ['change-me', 'change_me', 'default', 'example', 'secret-key'];

    public static function isProduction(): bool
    {
        return strtolower((string)EnvLoader::get('APP_ENV', 'development')) === 'production';
    }

    /**
     * P0-005: 生产环境启动强制密钥校验（缺失或包含弱默认占位符时立即拒绝）
     */
    public static function assertProductionSecrets(): void
    {
        if (!self::isProduction()) {
            return;
        }
        $required = [
            'APP_KEY'                 => (string)EnvLoader::get('APP_KEY', ''),
            'JWT_SECRET'              => (string)EnvLoader::get('JWT_SECRET', ''),
            'INTERNAL_SERVICE_SECRET' => ServiceAuth::activeSecret(),
            'DB_PASSWORD' => (string)EnvLoader::get('DB_PASSWORD', ''),
            'REDIS_PASSWORD' => (string)EnvLoader::get('REDIS_PASSWORD', ''),
        ];
        if (EnvLoader::get('DB_USERNAME', 'root') === 'root') {
            throw new BizException('Production requires a dedicated DB application user', 50097, 500);
        }
        foreach ($required as $name => $val) {
            if (strlen(trim($val)) < 32) {
                throw new BizException("生产安全错误：环境变量 {$name} 未配置或长度不足 32 位", 50095, 500);
            }
            $lower = strtolower($val);
            foreach (self::WEAK_MARKERS as $marker) {
                if (str_contains($lower, $marker)) {
                    throw new BizException("生产安全错误：环境变量 {$name} 不可使用默认占位符", 50096, 500);
                }
            }
        }
    }

    /**
     * P0-003: 服务端模型供应商域名白名单与 HTTPS/私网地址校验
     */
    public static function validateProviderUrl(string $url, bool $isSandbox = false): void
    {
        if ($isSandbox && $url === 'local://sandbox') {
            return;
        }
        $trimmed = trim($url);
        if ($trimmed === '') {
            return;
        }
        $parts = parse_url($trimmed);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower(rtrim((string)($parts['host'] ?? ''), '.'));

        if ($scheme !== 'https') {
            throw new BizException("安全策略拦截：模型服务商地址必须使用 HTTPS 协议，禁止 {$scheme}://", 42270, 422);
        }
        if (!empty($parts['user']) || !empty($parts['pass'])) {
            throw new BizException('安全策略拦截：URL 不允许内嵌凭据', 42271, 422);
        }
        if ($host === '' || in_array($host, ['localhost', 'localhost.localdomain', 'metadata.google.internal'], true)) {
            throw new BizException("安全策略拦截：禁止使用本地或云元数据地址 ({$host})", 42272, 422);
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            throw new BizException('安全策略拦截：禁止直接使用 IP 地址作为模型供应商端点', 42273, 422);
        }

        $whitelist = self::allowedProviderDomains();
        if (!empty($whitelist)) {
            $ok = false;
            foreach ($whitelist as $domain) {
                if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                throw new BizException("安全策略拦截：域名 {$host} 不在平台允许的模型服务商白名单内", 42274, 422);
            }
        }

        // DNS 解析检查：拦截任何解析到私网/回环/链路本地 IP 的域名
        $ips = @gethostbynamel($host);
        if (is_array($ips)) {
            foreach ($ips as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    throw new BizException("安全策略拦截：域名 {$host} 解析到受禁私网或保留地址 ({$ip})", 42275, 422);
                }
            }
        }
    }

    public static function allowedProviderDomains(): array
    {
        $raw = '';
        try {
            $raw = (string)(Db::name('system_config')->where('config_key', 'ai_provider_allowed_domains')->value('config_value') ?: '');
        } catch (Throwable) {
        }
        if ($raw === '') {
            $raw = (string)EnvLoader::get(
                'AI_PROVIDER_ALLOWED_DOMAINS',
                'ark.cn-beijing.volces.com,ark.ap-southeast.bytepluses.com,api.openai.com,dashscope.aliyuncs.com,api.deepseek.com,api.klingai.com,api.runwayml.com'
            );
        }
        return array_values(array_filter(array_map(fn($d) => strtolower(trim($d)), explode(',', $raw))));
    }
}
