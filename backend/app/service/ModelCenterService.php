<?php
declare(strict_types=1);

namespace app\service;

use app\common\BizException;
use app\common\Crypto;
use app\common\EnvLoader;
use app\common\SecurityConfig;
use app\common\ServiceAuth;
use think\facade\Db;
use Throwable;

class ModelCenterService
{
    /**
     * 获取前端可选模型列表（不含任何密钥信息，标明配置状态与是否沙箱适配器）
     */
    public function listAvailableModels(?string $modelType = null): array
    {
        $query = Db::name('ai_model')
            ->alias('m')
            ->join('ai_provider p', 'p.id = m.provider_id')
            ->where('m.status', 1)
            ->where('p.status', 1)
            ->field('m.*, p.code as provider_code, p.name as provider_name, p.api_base_url, p.api_key_encrypted, p.api_key_masked, p.is_sandbox as provider_is_sandbox')
            ->order('m.sort_order', 'asc')
            ->order('m.id', 'asc');

        if ($modelType !== null && $modelType !== '') {
            $query->where('m.model_type', $modelType);
        }

        $rows = $query->select()->toArray();
        $prices = Db::name('ai_model_price')->where('status', 1)->select()->toArray();
        $priceByModel = [];
        foreach ($prices as $pr) {
            $priceByModel[(int)$pr['model_id']][] = [
                'task_type'        => $pr['task_type'],
                'resolution'       => $pr['resolution'],
                'credits_per_unit' => (int)$pr['credits_per_unit'],
                'cost' => (float)$pr['provider_unit_cost'],
            ];
        }

        $result = [];
        foreach ($rows as $row) {
            $sandbox = (int)$row['is_sandbox'] === 1 || (int)$row['provider_is_sandbox'] === 1;
            if (SecurityConfig::isProduction() && $sandbox) { continue; }
            $commercialPrices = [];
            foreach ($priceByModel[(int)$row['id']] ?? [] as $price) {
                try {
                    $price['credits_per_unit'] = CommercialPricing::quote($row, $price['cost'], $price['credits_per_unit'])['unit_credits'];
                    unset($price['cost']);
                    $commercialPrices[] = $price;
                } catch (BizException) {
                    // No selectable commercial price until costs are approved.
                }
            }
            $configured = $this->isProviderConfigured($row['provider_code'], $row['api_key_encrypted'], (int)$row['provider_is_sandbox'] === 1);
            if (SecurityConfig::isProduction() && !CommercialPricing::policy()['cost_approved']) { $configured = false; }
            $result[] = [
                'id'                  => (int)$row['id'],
                'provider_id'         => (int)$row['provider_id'],
                'provider_code'       => $row['provider_code'],
                'provider_name'       => $row['provider_name'],
                'model_code'          => $row['model_code'],
                'provider_model_name' => $row['provider_model_name'],
                'display_name'        => $row['display_name'],
                'model_type'          => $row['model_type'],
                'description'         => $row['description'],
                'capabilities'        => json_decode((string)($row['capabilities'] ?? '{}'), true) ?: [],
                'is_default'          => (int)$row['is_default'] === 1,
                'is_sandbox'          => (int)$row['is_sandbox'] === 1 || (int)$row['provider_is_sandbox'] === 1,
                'is_configured'       => $configured,
                'config_hint'         => $configured ? '已就绪' : '未配置 API Key，请管理员在【模型管理】中配置后启用真实生成',
                'max_concurrency'     => (int)$row['max_concurrency'],
                'timeout_seconds'     => (int)$row['timeout_seconds'],
                'prices'              => $commercialPrices,
            ];
        }
        return $result;
    }

    /**
     * 服务端内部获取模型完整调用凭证（仅用于后端派发给 Python AI 服务，绝不返回前端）
     */
    public function resolveModelRuntimeConfig(int $modelId): array
    {
        $row = Db::name('ai_model')
            ->alias('m')
            ->join('ai_provider p', 'p.id = m.provider_id')
            ->where('m.id', $modelId)
            ->where('m.status', 1)
            ->field('m.*, p.code as provider_code, p.adapter_class, p.api_base_url, p.api_key_encrypted, p.auth_type, p.extra_headers, p.is_sandbox as provider_is_sandbox, p.timeout_seconds as provider_timeout')
            ->find();

        if (!$row) {
            throw new BizException('所选模型不存在或已停用', 40401, 404);
        }
        if (SecurityConfig::isProduction() && ((int)$row['is_sandbox'] === 1 || (int)$row['provider_is_sandbox'] === 1)) {
            throw new BizException('生产环境禁止测试模型', 40344, 403);
        }

        $apiKey = Crypto::decrypt($row['api_key_encrypted'] ?? null);
        // 回退读取环境变量（便于 Docker .env 部署）
        if ($apiKey === '') {
            $apiKey = match ($row['provider_code']) {
                'seedream'          => (string)EnvLoader::get('SEEDREAM_API_KEY', ''),
                'openai_compatible' => (string)EnvLoader::get('OPENAI_COMPAT_API_KEY', ''),
                'video_generic'     => (string)EnvLoader::get('VIDEO_API_KEY', ''),
                default             => '',
            };
        }

        $apiBase = (string)($row['api_base_url'] ?? '');
        if ($apiBase === '') {
            $apiBase = match ($row['provider_code']) {
                'seedream'          => (string)EnvLoader::get('SEEDREAM_API_BASE', 'https://ark.cn-beijing.volces.com/api/v3'),
                'openai_compatible' => (string)EnvLoader::get('OPENAI_COMPAT_API_BASE', 'https://api.openai.com/v1'),
                'video_generic'     => (string)EnvLoader::get('VIDEO_API_BASE', ''),
                default             => '',
            };
        }

        return [
            'model_id'            => (int)$row['id'],
            'model_code'          => $row['model_code'],
            'provider_model_name' => $row['provider_model_name'],
            'display_name'        => $row['display_name'],
            'model_type'          => $row['model_type'],
            'provider_code'       => $row['provider_code'],
            'adapter_class'       => $row['adapter_class'],
            'api_base_url'        => $apiBase,
            'api_key'             => $apiKey,
            'auth_type'           => $row['auth_type'],
            'extra_headers'       => json_decode((string)($row['extra_headers'] ?? '{}'), true) ?: [],
            'is_sandbox'          => (int)$row['is_sandbox'] === 1 || (int)$row['provider_is_sandbox'] === 1,
            'timeout_seconds'     => (int)($row['timeout_seconds'] ?: $row['provider_timeout'] ?: 120),
            'max_concurrency'     => (int)$row['max_concurrency'],
        ];
    }

    /**
     * 管理员更新服务商配置（加密存储 API Key，返回脱敏字段）
     */
    public function updateProvider(int $providerId, array $data): array
    {
        $provider = Db::name('ai_provider')->where('id', $providerId)->find();
        if (!$provider) {
            throw new BizException('服务商不存在', 40403, 404);
        }

        if (array_key_exists('api_base_url', $data)) {
            SecurityConfig::validateProviderUrl((string)$data['api_base_url'], (int)$provider['is_sandbox'] === 1);
        }

        $update = ['updated_at' => date('Y-m-d H:i:s')];
        foreach (['name', 'api_base_url', 'auth_type', 'timeout_seconds', 'max_concurrency', 'weight', 'status'] as $field) {
            if (array_key_exists($field, $data)) {
                $update[$field] = $data[$field];
            }
        }
        if (array_key_exists('extra_headers', $data)) {
            $update['extra_headers'] = is_string($data['extra_headers']) ? $data['extra_headers'] : json_encode($data['extra_headers']);
        }
        if (isset($data['api_key']) && trim((string)$data['api_key']) !== '' && !str_contains((string)$data['api_key'], '****')) {
            $plain = trim((string)$data['api_key']);
            $update['api_key_encrypted'] = Crypto::encrypt($plain);
            $update['api_key_masked'] = Crypto::maskSecret($plain);
        }

        Db::name('ai_provider')->where('id', $providerId)->update($update);
        $fresh = Db::name('ai_provider')->where('id', $providerId)->find();
        unset($fresh['api_key_encrypted']);
        return $fresh;
    }

    /**
     * 管理员测试模型服务商连通性（代理至 Python AI 服务）
     */
    public function testModelConnection(int $modelId, int $tenantId, int $userId): array
    {
        $runtime = $this->resolveModelRuntimeConfig($modelId);
        // P0-003: 发送到 Python 前二次验证 SSRF 与白名单
        if (!$runtime['is_sandbox'] && $runtime['api_base_url'] !== '') {
            SecurityConfig::validateProviderUrl($runtime['api_base_url'], false);
        }
        $start = microtime(true);

        try {
            $body = ServiceAuth::postToAiService('/internal/providers/test', [
                'provider_code'       => $runtime['provider_code'],
                'adapter_class'       => $runtime['adapter_class'],
                'api_base_url'        => $runtime['api_base_url'],
                'api_key'             => $runtime['api_key'],
                'provider_model_name' => $runtime['provider_model_name'],
                'model_type'          => $runtime['model_type'],
                'is_sandbox'          => $runtime['is_sandbox'],
                'allowed_domains'     => SecurityConfig::allowedProviderDomains(),
            ], 25.0);
            $latency = (int)round((microtime(true) - $start) * 1000);
            $ok = (bool)($body['ok'] ?? false);

            Db::name('ai_provider')->where('code', $runtime['provider_code'])->update([
                'last_test_at'      => date('Y-m-d H:i:s'),
                'last_test_status'  => $ok ? 'ok' : 'failed',
                'last_test_message' => mb_substr((string)($body['message'] ?? ''), 0, 500),
            ]);

            Db::name('ai_model_call_log')->insert([
                'tenant_id'        => $tenantId,
                'user_id'          => $userId,
                'provider_code'    => $runtime['provider_code'],
                'model_code'       => $runtime['model_code'],
                'call_type'        => 'test',
                'request_payload'  => json_encode(['model_id' => $modelId]),
                'response_summary' => json_encode($body, JSON_UNESCAPED_UNICODE),
                'http_status'      => 200,
                'latency_ms'       => $latency,
                'estimated_cost'   => 0,
                'is_success'       => $ok ? 1 : 0,
                'error_code'       => $ok ? null : ($body['error_code'] ?? 'TEST_FAILED'),
                'error_message'    => $ok ? null : ($body['message'] ?? '连接测试失败'),
                'created_at'       => date('Y-m-d H:i:s'),
            ]);

            return array_merge($body, ['latency_ms' => $latency]);
        } catch (Throwable $e) {
            return [
                'ok'         => false,
                'error_code' => 'AI_SERVICE_UNREACHABLE',
                'message'    => 'AI 服务连接失败: ' . $e->getMessage(),
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
            ];
        }
    }

    private function isProviderConfigured(string $providerCode, ?string $encryptedKey, bool $isSandbox): bool
    {
        if ($isSandbox) {
            return true;
        }
        if ($encryptedKey !== null && $encryptedKey !== '' && Crypto::decrypt($encryptedKey) !== '') {
            return true;
        }
        return match ($providerCode) {
            'seedream'          => (string)EnvLoader::get('SEEDREAM_API_KEY', '') !== '',
            'openai_compatible' => (string)EnvLoader::get('OPENAI_COMPAT_API_KEY', '') !== '',
            'video_generic'     => (string)EnvLoader::get('VIDEO_API_KEY', '') !== '',
            default             => false,
        };
    }
}
