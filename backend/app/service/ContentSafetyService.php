<?php
declare(strict_types=1);

namespace app\service;

use app\common\BizException;
use app\common\Crypto;
use app\common\EnvLoader;
use app\common\SecurityConfig;
use GuzzleHttp\Client;
use think\facade\Db;
use Throwable;

class ContentSafetyService
{
    /**
     * 内置合规底线规则（违法违规、去除第三方水印、高仿侵权等）
     */
    private const BUILTIN_RULES = [
        'remove_watermark'  => '/(去除.{0,4}水印|去水印|擦除.{0,4}水印|抹除.{0,4}logo|remove\s+watermark)/iu',
        'counterfeit_brand' => '/(高仿.{0,6}(奢侈品|名牌|大牌)|假冒.{0,4}品牌|1比1复刻.{0,4}(LV|Gucci|Chanel|Nike|Adidas))/iu',
        'illegal_adult'     => '/(色情|裸体|黄暴|成人色情|porn|nsfw|nude)/iu',
        'illegal_violence'  => '/(暴力血腥|恐怖袭击|违禁枪支|制作炸药|毒品交易)/iu',
    ];

    /**
     * 第三方图片审核命中即拦截的风险标签集合（鉴黄 / 涉暴恐 / 商标侵权 / 违禁品）
     */
    private const BLOCKED_IMAGE_LABELS = [
        'porn', 'nsfw', 'erotic', 'sexual', 'nude', 'adult', 'sexy_high',
        'terrorism', 'violence', 'bloody', 'weapon', 'drugs', 'gambling',
        'copyright', 'infringement', 'trademark', 'counterfeit', 'piracy', 'logo_infringement',
        'illegal', 'contraband', 'block', 'reject',
    ];

    /**
     * 校验提示词与标题内容安全，违规直接拦截（不扣减任何积分）并写入审计表
     */
    public function assertSafeContent(int $tenantId, int $userId, string $scene, string $text, string $ip = ''): void
    {
        $enabled = (string)(Db::name('system_config')->where('config_key', 'content_safety_enabled')->value('config_value') ?? '1');
        if (in_array(strtolower($enabled), ['0', 'false', 'off'], true)) {
            return;
        }

        $text = trim($text);
        if ($text === '') {
            return;
        }

        $matchedRule = '';
        foreach (self::BUILTIN_RULES as $ruleName => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                $matchedRule = "builtin:{$ruleName}";
                break;
            }
        }

        if ($matchedRule === '') {
            $rawKeywords = (string)(Db::name('system_config')->where('config_key', 'content_safety_keywords')->value('config_value') ?? '');
            $keywords = array_filter(array_map('trim', preg_split('/[,，\n]+/u', $rawKeywords) ?: []));
            $lowerText = mb_strtolower($text, 'UTF-8');
            foreach ($keywords as $kw) {
                if ($kw !== '' && mb_stripos($lowerText, mb_strtolower($kw, 'UTF-8')) !== false) {
                    $matchedRule = "keyword:{$kw}";
                    break;
                }
            }
        }

        if ($matchedRule !== '') {
            Db::name('content_safety_audit')->insert([
                'tenant_id'       => $tenantId,
                'user_id'         => $userId,
                'scene'           => mb_substr($scene, 0, 32),
                'content_excerpt' => mb_substr($text, 0, 500),
                'matched_rule'    => mb_substr($matchedRule, 0, 128),
                'action'          => 'blocked',
                'ip'              => mb_substr($ip, 0, 64),
                'created_at'      => date('Y-m-d H:i:s'),
            ]);

            throw new BizException(
                '内容安全审核未通过：检测到违规词、侵权仿冒或去除第三方水印指令，已拦截本次生成（未扣除任何积分）。',
                42290,
                422
            );
        }
    }

    /**
     * 图片鉴黄、违禁与版权侵权审核（支持本地预检 + 阿里云内容安全 / 腾讯云 IMS / 自定义 Webhook 第三方审核）
     * 违规直接写入审计表并抛出 42291，确保零扣费、不入库。
     */
    public function assertSafeImage(
        int $tenantId,
        int $userId,
        string $scene,
        string $filePath,
        string $originalName = '',
        string $ip = ''
    ): array {
        $cfg = $this->resolveImageModerationConfig();
        if (!$cfg['enabled']) {
            return ['passed' => true, 'provider' => 'disabled', 'labels' => []];
        }
        if (!is_file($filePath)) {
            return ['passed' => true, 'provider' => 'skipped_missing', 'labels' => []];
        }

        // 1. 本地零延迟预检：文件名与图片内嵌文本元数据（EXIF / XMP / PNG tEXt / JPEG COM）
        $localReason = $this->detectLocalImageViolation($filePath, $originalName);
        if ($localReason !== '') {
            $this->recordAuditAndBlock(
                $tenantId,
                $userId,
                "img:{$scene}",
                $originalName !== '' ? $originalName : basename($filePath),
                $localReason,
                $ip,
                '图片内容安全审核未通过：检测到疑似涉黄、违禁或侵权素材，已拦截处理（未扣除任何积分）。'
            );
        }

        // 2. 第三方图片审核（aliyun_green / tencent_ims / custom_webhook）
        $provider = $cfg['provider'];
        if ($provider === 'local' || $provider === '') {
            if (SecurityConfig::isProduction()) {
                error_log('[TIDE-SECURITY-WARN] 生产环境图片审核仍为 local 模式，建议立即接入 aliyun_green / tencent_ims / custom_webhook');
                return ['passed' => true, 'provider' => 'local:production_warning', 'labels' => [], 'warning' => '未接入第三方图片审核'];
            }
            return ['passed' => true, 'provider' => 'local', 'labels' => []];
        }

        try {
            $res = match ($provider) {
                'aliyun_green'   => $this->callAliyunGreenImageModeration($filePath, $cfg),
                'tencent_ims'    => $this->callTencentImsImageModeration($filePath, $cfg),
                'custom_webhook' => $this->callCustomWebhookImageModeration($filePath, $originalName, $scene, $cfg),
                default          => ['passed' => true, 'provider' => 'local', 'labels' => [], 'reason' => ''],
            };
        } catch (BizException $e) {
            throw $e;
        } catch (Throwable $e) {
            if ($cfg['fail_closed']) {
                $this->recordAuditAndBlock(
                    $tenantId,
                    $userId,
                    "img:{$scene}",
                    $originalName !== '' ? $originalName : basename($filePath),
                    "provider_error:{$provider}:" . mb_substr($e->getMessage(), 0, 80),
                    $ip,
                    '第三方图片内容安全审核服务暂不可用，出于合规保护已暂停放行（未扣除任何积分）。'
                );
            }
            return ['passed' => true, 'provider' => "{$provider}:degraded", 'labels' => []];
        }

        if (empty($res['passed'])) {
            $labels = implode(',', (array)($res['labels'] ?? []));
            $rule = "image:{$provider}:" . ($labels !== '' ? $labels : ((string)($res['reason'] ?? 'blocked')));
            $this->recordAuditAndBlock(
                $tenantId,
                $userId,
                "img:{$scene}",
                $originalName !== '' ? $originalName : basename($filePath),
                $rule,
                $ip,
                '图片内容安全审核未通过：第三方鉴黄/侵权审核命中风险标签，已拦截处理（未扣除任何积分）。'
            );
        }

        return $res;
    }

    public function resolveImageModerationConfig(): array
    {
        $map = [];
        try {
            $rows = Db::name('system_config')->where('config_group', 'safety')->select()->toArray();
            foreach ($rows as $row) {
                $map[(string)$row['config_key']] = trim((string)($row['config_value'] ?? ''));
            }
        } catch (Throwable) {
        }

        $pick = static function (string $dbKey, string $envKey, string $default = '') use ($map): string {
            if (isset($map[$dbKey]) && $map[$dbKey] !== '') {
                return $map[$dbKey];
            }
            $envVal = trim((string)EnvLoader::get($envKey, ''));
            return $envVal !== '' ? $envVal : $default;
        };

        $enabledRaw = strtolower($pick('image_moderation_enabled', 'IMAGE_MODERATION_ENABLED', '1'));
        $failClosedRaw = strtolower($pick('image_moderation_fail_closed', 'IMAGE_MODERATION_FAIL_CLOSED', '1'));

        return [
            'enabled'     => !in_array($enabledRaw, ['0', 'false', 'off'], true),
            'provider'    => strtolower($pick('image_moderation_provider', 'IMAGE_MODERATION_PROVIDER', 'local')),
            'endpoint'    => rtrim($pick('image_moderation_endpoint', 'IMAGE_MODERATION_ENDPOINT', ''), '/'),
            'access_key'  => $pick('image_moderation_access_key', 'IMAGE_MODERATION_ACCESS_KEY', ''),
            'secret_key'  => Crypto::decryptAuto($pick('image_moderation_secret_key', 'IMAGE_MODERATION_SECRET_KEY', '')),
            'fail_closed' => !in_array($failClosedRaw, ['0', 'false', 'off'], true),
        ];
    }

    private function detectLocalImageViolation(string $filePath, string $originalName): string
    {
        // 先校验原始文件名（纯 UTF-8，不受二进制字节影响）
        $cleanName = trim(mb_scrub($originalName, 'UTF-8'));

        // 读取文件头尾文本块（EXIF / XMP / PNG tEXt / JPEG COM），提取合法可打印文本，避免二进制字节导致 /u 正则报错
        $size = (int)@filesize($filePath);
        $head = $size > 0 ? (string)@file_get_contents($filePath, false, null, 0, min(65536, $size)) : '';
        $tail = $size > 65536 ? (string)@file_get_contents($filePath, false, null, max(0, $size - 16384), 16384) : '';
        $scrubbed = mb_scrub($head . "\n" . $tail, 'UTF-8');
        $metaText = preg_replace('/[^\x20-\x7E\x{4E00}-\x{9FFF}\r\n\t]+/u', ' ', $scrubbed) ?? '';
        $combined = trim($cleanName . "\n" . $metaText);

        foreach (self::BUILTIN_RULES as $ruleName => $pattern) {
            if ($cleanName !== '' && preg_match($pattern, $cleanName) === 1) {
                return "image_local:{$ruleName}";
            }
            if ($combined !== '' && preg_match($pattern, $combined) === 1) {
                return "image_local:{$ruleName}";
            }
        }
        // 显式侵权/盗图/未授权版权水印元数据标记检测
        if ($combined !== '' && preg_match('/(nsfw_violation|porn_explicit|copyright_infringement|counterfeit_replica|unlicensed_trademark)/iu', $combined) === 1) {
            return 'image_local:explicit_violation_marker';
        }
        return '';
    }

    /**
     * 阿里云内容安全增强版 2.0（ImageModeration）POP HMAC-SHA1 签名调用
     */
    private function callAliyunGreenImageModeration(string $filePath, array $cfg): array
    {
        if ($cfg['access_key'] === '' || $cfg['secret_key'] === '') {
            throw new \RuntimeException('Aliyun Green credentials missing');
        }
        $endpoint = $cfg['endpoint'] !== '' ? $cfg['endpoint'] : 'https://green-cip.cn-shanghai.aliyuncs.com';
        self::assertSafeModerationEndpoint($endpoint);
        $imgB64 = base64_encode((string)file_get_contents($filePath));
        $serviceParams = json_encode([
            'imageBase64' => $imgB64,
            'dataId'      => bin2hex(random_bytes(8)),
        ], JSON_UNESCAPED_UNICODE);

        $params = [
            'Action'            => 'ImageModeration',
            'Format'            => 'JSON',
            'Version'           => '2022-03-02',
            'AccessKeyId'       => $cfg['access_key'],
            'SignatureMethod'   => 'HMAC-SHA1',
            'Timestamp'         => gmdate('Y-m-d\TH:i:s\Z'),
            'SignatureVersion'  => '1.0',
            'SignatureNonce'    => bin2hex(random_bytes(12)),
            'Service'           => 'baselineCheck',
            'ServiceParameters' => $serviceParams,
        ];
        ksort($params);
        $canonicalQuery = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $stringToSign = 'POST&%2F&' . rawurlencode($canonicalQuery);
        $params['Signature'] = base64_encode(hash_hmac('sha1', $stringToSign, $cfg['secret_key'] . '&', true));

        $client = new Client(['timeout' => 12, 'http_errors' => false, 'allow_redirects' => false]);
        $resp = $client->post($endpoint . '/', ['form_params' => $params]);
        if ($resp->getStatusCode() >= 500) {
            throw new \RuntimeException('Aliyun Green HTTP ' . $resp->getStatusCode());
        }
        $json = json_decode((string)$resp->getBody(), true) ?: [];
        $results = (array)($json['Data']['Result'] ?? []);
        $hitLabels = [];
        foreach ($results as $item) {
            $label = strtolower((string)($item['Label'] ?? ''));
            $confidence = (float)($item['Confidence'] ?? 0);
            if ($label !== '' && $label !== 'nonlabel' && $confidence >= 60.0) {
                $hitLabels[] = $label;
            }
        }
        return [
            'passed'   => empty($hitLabels),
            'provider' => 'aliyun_green',
            'labels'   => $hitLabels,
            'reason'   => implode(',', $hitLabels),
        ];
    }

    /**
     * 腾讯云图片内容安全（IMS ImageModeration）TC3-HMAC-SHA256 签名调用
     */
    private function callTencentImsImageModeration(string $filePath, array $cfg): array
    {
        if ($cfg['access_key'] === '' || $cfg['secret_key'] === '') {
            throw new \RuntimeException('Tencent IMS credentials missing');
        }
        $endpoint = $cfg['endpoint'] !== '' ? $cfg['endpoint'] : 'https://ims.tencentcloudapi.com';
        self::assertSafeModerationEndpoint($endpoint);
        $host = (string)(parse_url($endpoint, PHP_URL_HOST) ?: 'ims.tencentcloudapi.com');
        $payload = json_encode([
            'FileContent' => base64_encode((string)file_get_contents($filePath)),
            'BizType'     => 'tide_ecommerce',
        ], JSON_UNESCAPED_UNICODE);

        $timestamp = time();
        $date = gmdate('Y-m-d', $timestamp);
        $canonicalHeaders = "content-type:application/json; charset=utf-8\nhost:{$host}\n";
        $signedHeaders = 'content-type;host';
        $canonicalRequest = "POST\n/\n\n{$canonicalHeaders}\n{$signedHeaders}\n" . hash('sha256', $payload);
        $credentialScope = "{$date}/ims/tc3_request";
        $stringToSign = "TC3-HMAC-SHA256\n{$timestamp}\n{$credentialScope}\n" . hash('sha256', $canonicalRequest);

        $kDate = hash_hmac('sha256', $date, 'TC3' . $cfg['secret_key'], true);
        $kService = hash_hmac('sha256', 'ims', $kDate, true);
        $kSigning = hash_hmac('sha256', 'tc3_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);
        $auth = "TC3-HMAC-SHA256 Credential={$cfg['access_key']}/{$credentialScope}, SignedHeaders={$signedHeaders}, Signature={$signature}";

        $client = new Client(['timeout' => 12, 'http_errors' => false, 'allow_redirects' => false]);
        $resp = $client->post($endpoint . '/', [
            'headers' => [
                'Authorization'  => $auth,
                'Content-Type'   => 'application/json; charset=utf-8',
                'Host'           => $host,
                'X-TC-Action'    => 'ImageModeration',
                'X-TC-Version'   => '2020-12-29',
                'X-TC-Timestamp' => (string)$timestamp,
                'X-TC-Region'    => 'ap-guangzhou',
            ],
            'body' => $payload,
        ]);
        if ($resp->getStatusCode() >= 500) {
            throw new \RuntimeException('Tencent IMS HTTP ' . $resp->getStatusCode());
        }
        $json = json_decode((string)$resp->getBody(), true) ?: [];
        $r = (array)($json['Response'] ?? []);
        $suggestion = strtolower((string)($r['Suggestion'] ?? 'pass'));
        $label = strtolower((string)($r['Label'] ?? 'normal'));
        $blocked = in_array($suggestion, ['block', 'review'], true) || in_array($label, self::BLOCKED_IMAGE_LABELS, true);

        return [
            'passed'   => !$blocked,
            'provider' => 'tencent_ims',
            'labels'   => $blocked ? [$label !== 'normal' ? $label : $suggestion] : [],
            'reason'   => (string)($r['SubLabel'] ?? $label),
        ];
    }

    /**
     * 校验第三方自定义图片审核地址，严格防范 SSRF（强制 HTTPS、禁用内网/回环/元数据 IP）
     */
    public static function assertSafeModerationEndpoint(string $url): void
    {
        $parts = parse_url(trim($url));
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            throw new BizException('第三方图片审核接口地址格式无效', 42292, 422);
        }
        $scheme = strtolower((string)$parts['scheme']);
        if ($scheme !== 'https') {
            throw new BizException('第三方图片审核接口必须使用 HTTPS 协议', 42292, 422);
        }
        $host = strtolower(trim((string)$parts['host'], '[]'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw new BizException('第三方图片审核接口禁止指向本地或内网地址', 42293, 422);
        }

        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } else {
            $v4 = @gethostbynamel($host);
            if (is_array($v4)) {
                $ips = array_merge($ips, $v4);
            }
            if (function_exists('dns_get_record')) {
                $aaaa = @dns_get_record($host, DNS_AAAA);
                if (is_array($aaaa)) {
                    foreach ($aaaa as $rec) {
                        if (!empty($rec['ipv6'])) {
                            $ips[] = (string)$rec['ipv6'];
                        }
                    }
                }
            }
        }
        if (empty($ips)) {
            throw new BizException('第三方图片审核接口域名无法解析', 42293, 422);
        }
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new BizException('第三方图片审核接口解析到私有或保留网段，已拒绝访问', 42293, 422);
            }
        }
    }

    /**
     * 通用第三方图片审核 Webhook 协议（鉴黄 / 涉暴 / 商标版权侵权）
     */
    private function callCustomWebhookImageModeration(string $filePath, string $originalName, string $scene, array $cfg): array
    {
        if ($cfg['endpoint'] === '') {
            throw new \RuntimeException('Custom image moderation endpoint missing');
        }
        self::assertSafeModerationEndpoint($cfg['endpoint']);
        $headers = ['Content-Type' => 'application/json'];
        if ($cfg['secret_key'] !== '') {
            $headers['Authorization'] = 'Bearer ' . $cfg['secret_key'];
        }
        $client = new Client(['timeout' => 10, 'http_errors' => false, 'allow_redirects' => false]);
        $resp = $client->post($cfg['endpoint'], [
            'headers' => $headers,
            'json'    => [
                'scene'         => $scene,
                'filename'      => $originalName,
                'sha256'        => hash_file('sha256', $filePath) ?: '',
                'image_base64'  => base64_encode((string)file_get_contents($filePath)),
            ],
        ]);
        if ($resp->getStatusCode() >= 500) {
            throw new \RuntimeException('Custom moderation HTTP ' . $resp->getStatusCode());
        }
        $json = json_decode((string)$resp->getBody(), true) ?: [];
        $decision = strtolower((string)($json['decision'] ?? $json['suggestion'] ?? 'pass'));
        $labels = array_values(array_filter(array_map('strtolower', (array)($json['labels'] ?? []))));
        $hitRisk = array_values(array_intersect($labels, self::BLOCKED_IMAGE_LABELS));
        $blocked = ($json['passed'] ?? true) === false
            || in_array($decision, ['block', 'reject', 'deny', 'violation'], true)
            || !empty($hitRisk);

        return [
            'passed'   => !$blocked,
            'provider' => 'custom_webhook',
            'labels'   => !empty($hitRisk) ? $hitRisk : ($blocked ? [$decision] : []),
            'reason'   => (string)($json['reason'] ?? $decision),
        ];
    }

    private function recordAuditAndBlock(
        int $tenantId,
        int $userId,
        string $scene,
        string $excerpt,
        string $matchedRule,
        string $ip,
        string $userMessage
    ): never {
        Db::name('content_safety_audit')->insert([
            'tenant_id'       => $tenantId,
            'user_id'         => $userId,
            'scene'           => mb_substr($scene, 0, 32),
            'content_excerpt' => mb_substr($excerpt, 0, 500),
            'matched_rule'    => mb_substr($matchedRule, 0, 128),
            'action'          => 'blocked',
            'ip'              => mb_substr($ip, 0, 64),
            'created_at'      => date('Y-m-d H:i:s'),
        ]);

        throw new BizException($userMessage, 42291, 422);
    }

    public function listAuditLogs(int $limit = 100): array
    {
        return Db::name('content_safety_audit')->alias('a')
            ->leftJoin('sys_tenant t', 't.id = a.tenant_id')
            ->leftJoin('sys_user u', 'u.id = a.user_id')
            ->field('a.*, t.name as tenant_name, u.username')
            ->order('a.id', 'desc')
            ->limit(max(1, min(200, $limit)))
            ->select()
            ->toArray();
    }
}
