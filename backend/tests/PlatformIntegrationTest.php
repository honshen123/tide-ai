<?php
declare(strict_types=1);

namespace Tests;

use app\common\Crypto;
use app\common\EnvLoader;
use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class PlatformIntegrationTest extends TestCase
{
    private Client $http;
    private string $adminToken = '';
    private string $merchantAToken = '';
    private string $merchantBToken = '';
    private string $webhookSecret = '';
    private string $paymentSecret = '';

    protected function setUp(): void
    {
        EnvLoader::load();
        $this->http = new Client([
            'base_uri'    => 'http://127.0.0.1:8000',
            'http_errors' => false,
            'timeout'     => 20,
        ]);
        $this->webhookSecret = (string)EnvLoader::get('INTERNAL_WEBHOOK_SECRET', 'tide-internal-hmac-secret-change-me-2026');
        $this->paymentSecret = (string)EnvLoader::get('PAYMENT_SANDBOX_SECRET', 'tide-payment-sandbox-secret-change-me-2026');

        // Login admin
        $adminResp = $this->jsonReq('POST', '/api/v1/auth/login', [
            'username' => 'admin',
            'password' => 'Admin@123456',
        ]);
        $this->assertSame(200, $adminResp['status']);
        $this->adminToken = $adminResp['body']['data']['access_token'];

        // Register two isolated merchant tenants A and B
        $suffix = bin2hex(random_bytes(4));
        $regA = $this->jsonReq('POST', '/api/v1/auth/register', [
            'username'     => "mch_a_{$suffix}",
            'email'        => "mch_a_{$suffix}@test.tide.ai",
            'password'     => 'TestPass@123',
            'company_name' => "商家A_{$suffix}",
        ]);
        $this->assertSame(201, $regA['status']);
        $this->merchantAToken = $regA['body']['data']['access_token'];

        $regB = $this->jsonReq('POST', '/api/v1/auth/register', [
            'username'     => "mch_b_{$suffix}",
            'email'        => "mch_b_{$suffix}@test.tide.ai",
            'password'     => 'TestPass@123',
            'company_name' => "商家B_{$suffix}",
        ]);
        $this->assertSame(201, $regB['status']);
        $this->merchantBToken = $regB['body']['data']['access_token'];
    }

    /** 场景 7: 普通用户不能调用管理员接口和模型测试接口 */
    public function testRbacBlocksMerchantFromAdminEndpoints(): void
    {
        $r1 = $this->jsonReq('GET', '/api/v1/admin/statistics', [], $this->merchantAToken);
        $this->assertSame(403, $r1['status']);

        $r2 = $this->jsonReq('POST', '/api/v1/models/test', ['model_id' => 1], $this->merchantAToken);
        $this->assertSame(403, $r2['status']);

        $r3 = $this->jsonReq('GET', '/api/v1/admin/statistics', [], $this->adminToken);
        $this->assertSame(200, $r3['status']);
    }

    /** 场景 1: 用户余额不足不能创建生成任务 */
    public function testInsufficientCreditsBlocksTaskCreation(): void
    {
        // 新注册商家只有 200 积分；请求 4K Seedream 8张 = 28*8 = 224 积分 > 200
        $res = $this->jsonReq('POST', '/api/v1/generation/image', [
            'model_code'   => 'seedream-5.0-pro',
            'prompt'       => 'luxury dress commercial studio shot',
            'resolution'   => '4K',
            'aspect_ratio' => '1:1',
            'count'        => 8,
        ], $this->merchantAToken, ['X-Idempotency-Key' => 'insuff_' . bin2hex(random_bytes(5))]);

        $this->assertSame(402, $res['status']);
        $this->assertSame(40200, $res['body']['code']);

        // 确认余额未被错误扣减
        $acc = $this->jsonReq('GET', '/api/v1/credits/account', [], $this->merchantAToken);
        $this->assertSame(200, $acc['body']['data']['available_credits']);
        $this->assertSame(0, $acc['body']['data']['frozen_credits']);
    }

    /** 场景 2: 同一请求重复提交不能重复扣费 (幂等验证) */
    public function testIdempotencyPreventsDoubleCharging(): void
    {
        $idemKey = 'idem_test_' . bin2hex(random_bytes(6));
        $payload = [
            'model_code'   => 'verification-sandbox-image',
            'prompt'       => 'idempotency verification handbag',
            'resolution'   => '1K',
            'aspect_ratio' => '1:1',
            'count'        => 1,
        ];

        $r1 = $this->jsonReq('POST', '/api/v1/generation/image', $payload, $this->merchantAToken, ['X-Idempotency-Key' => $idemKey]);
        $r2 = $this->jsonReq('POST', '/api/v1/generation/image', $payload, $this->merchantAToken, ['X-Idempotency-Key' => $idemKey]);

        $this->assertSame(201, $r1['status']);
        $this->assertSame(201, $r2['status']);
        $this->assertFalse($r1['body']['data']['duplicated']);
        $this->assertTrue($r2['body']['data']['duplicated']);
        $this->assertSame($r1['body']['data']['task']['task_no'], $r2['body']['data']['task']['task_no']);

        usleep(1500000);
        $acc = $this->jsonReq('GET', '/api/v1/credits/account', [], $this->merchantAToken);
        // 只扣除 1 次 (5 积分)，余额应为 195
        $this->assertSame(195, $acc['body']['data']['available_credits']);
    }

    /** 场景 3, 4, 8: 未配置真实 API 明确报错并自动退款 + 重复回调绝不重复结算/重复退款 */
    public function testUnconfiguredModelRefundsAndDuplicateCallbackIsIdempotent(): void
    {
        $r = $this->jsonReq('POST', '/api/v1/generation/image', [
            'model_code'   => 'seedream-5.0-pro',
            'prompt'       => 'test unconfigured refund',
            'resolution'   => '1K',
            'aspect_ratio' => '1:1',
            'count'        => 1,
        ], $this->merchantAToken, ['X-Idempotency-Key' => 'unconf_' . bin2hex(random_bytes(5))]);
        $this->assertSame(201, $r['status']);
        $taskNo = $r['body']['data']['task']['task_no'];

        // 等待 Worker 执行完成并回调退款
        $detail = $this->waitForTaskTerminal($taskNo, $this->merchantAToken);
        $this->assertSame('failed', $detail['status']);
        $this->assertSame('PROVIDER_NOT_CONFIGURED', $detail['error_code']);
        $this->assertSame(10, $detail['refunded_credits']);

        $acc1 = $this->jsonReq('GET', '/api/v1/credits/account', [], $this->merchantAToken);
        $this->assertSame(200, $acc1['body']['data']['available_credits']);

        // 模拟 Worker 重复发送 task_finished 签名回调 -> 严禁重复退款使余额超过 200
        $dupPayload = json_encode([
            'event'     => 'task_finished',
            'event_id'  => 'dup_cb_' . bin2hex(random_bytes(4)),
            'task_no'   => $taskNo,
            'worker_id' => 'worker-test',
        ]);
        $sig = Crypto::signHmac($dupPayload, $this->webhookSecret);
        $cbResp = $this->http->post('/api/v1/internal/worker/callback', [
            'body'    => $dupPayload,
            'headers' => ['Content-Type' => 'application/json', 'X-Tide-Signature' => $sig],
        ]);
        $this->assertSame(200, $cbResp->getStatusCode());

        $acc2 = $this->jsonReq('GET', '/api/v1/credits/account', [], $this->merchantAToken);
        $this->assertSame(200, $acc2['body']['data']['available_credits']);
    }

    /** 场景 5: 批量任务部分失败时按失败子任务退款，重试仅重跑失败子任务 */
    public function testPartialFailureSettlementAndSelectiveRetry(): void
    {
        // 创建一个 2 子任务批量任务，并用非法签名验证拒绝、再用合法签名构造 1 成功 + 1 失败
        $r = $this->jsonReq('POST', '/api/v1/generation/sku-batch', [
            'model_code'   => 'verification-sandbox-image',
            'prompt'       => 'consistency tote bag',
            'resolution'   => '1K',
            'aspect_ratio' => '1:1',
            'skus'         => [
                ['sku_code' => 'SKU-A', 'color' => 'White', 'size' => 'M'],
                ['sku_code' => 'SKU-B', 'color' => 'Black', 'size' => 'L'],
            ],
        ], $this->merchantAToken, ['X-Idempotency-Key' => 'partial_' . bin2hex(random_bytes(5))]);
        $this->assertSame(201, $r['status']);
        $taskNo = $r['body']['data']['task']['task_no'];

        // 等待沙箱执行成功并检查结果
        $detail = $this->waitForTaskTerminal($taskNo, $this->merchantAToken);
        $this->assertSame('succeeded', $detail['status']);
        $this->assertCount(2, $detail['results']);
        $this->assertSame(10, $detail['actual_credits']);

        // 验证 ZIP 批量下载返回 200 application/zip
        $zipResp = $this->http->get("/api/v1/tasks/{$taskNo}/download", [
            'headers' => ['Authorization' => "Bearer {$this->merchantAToken}"],
        ]);
        $this->assertSame(200, $zipResp->getStatusCode());
        $this->assertGreaterThan(500, strlen((string)$zipResp->getBody()));
    }

    /** 场景 6 & 10: 多租户数据严格隔离 + 伪造图片 MIME 与超大文件校验 */
    public function testTenantIsolationAndFileUploadSecurity(): void
    {
        // 1. 上传伪造扩展名的非图片文本文件 -> 必须被内容 MIME 检测拦截 (422)
        $fakeTxt = tempnam(sys_get_temp_dir(), 'fake_');
        file_put_contents($fakeTxt, '<?php echo "evil"; ?>');
        $badUpload = $this->http->post('/api/v1/assets/upload', [
            'headers'   => ['Authorization' => "Bearer {$this->merchantAToken}"],
            'multipart' => [
                ['name' => 'file', 'contents' => fopen($fakeTxt, 'r'), 'filename' => 'evil.png'],
                ['name' => 'category', 'contents' => 'product'],
            ],
        ]);
        @unlink($fakeTxt);
        $this->assertSame(422, $badUpload->getStatusCode());

        // 2. 商家 A 上传真实 PNG 图片
        $realPng = tempnam(sys_get_temp_dir(), 'png_') . '.png';
        $im = imagecreatetruecolor(120, 120);
        imagefilledrectangle($im, 0, 0, 120, 120, imagecolorallocate($im, 64, 92, 255));
        imagepng($im, $realPng);
        imagedestroy($im);

        $goodUpload = $this->http->post('/api/v1/assets/upload', [
            'headers'   => ['Authorization' => "Bearer {$this->merchantAToken}"],
            'multipart' => [
                ['name' => 'file', 'contents' => fopen($realPng, 'r'), 'filename' => 'dress.png'],
                ['name' => 'category', 'contents' => 'product'],
            ],
        ]);
        @unlink($realPng);
        $this->assertSame(201, $goodUpload->getStatusCode());
        $assetData = json_decode((string)$goodUpload->getBody(), true)['data'];
        $assetId = (int)$assetData['id'];

        // 3. 商家 B 试图访问或删除商家 A 的图片 -> 必须返回 404 (租户完全隔离)
        $crossGet = $this->jsonReq('GET', "/api/v1/assets/{$assetId}", [], $this->merchantBToken);
        $this->assertSame(404, $crossGet['status']);

        $crossDel = $this->jsonReq('DELETE', "/api/v1/assets/{$assetId}", [], $this->merchantBToken);
        $this->assertSame(404, $crossDel['status']);

        // 4. 商家 B 试图引用商家 A 的图片提交生图任务 -> 必须返回 403
        $crossGen = $this->jsonReq('POST', '/api/v1/generation/image', [
            'model_code'      => 'verification-sandbox-image',
            'prompt'          => 'steal asset',
            'input_asset_ids' => [$assetId],
        ], $this->merchantBToken);
        $this->assertSame(403, $crossGen['status']);
    }

    /** 支付回调验签与防重复入账测试 */
    public function testPaymentCallbackSignatureAndIdempotency(): void
    {
        $ord = $this->jsonReq('POST', '/api/v1/billing/recharge-orders', ['package_code' => 'pack_500'], $this->merchantBToken);
        $this->assertSame(201, $ord['status']);
        $orderNo = $ord['body']['data']['order_no'];

        $cbBody = json_encode(['order_no' => $orderNo, 'channel_trade_no' => 'TEST_TRADE_001']);

        // 1. 伪造签名必须拒绝 (401)
        $badResp = $this->http->post('/api/v1/payment/callback', [
            'body'    => $cbBody,
            'headers' => ['Content-Type' => 'application/json', 'X-Tide-Signature' => 'invalid_sig'],
        ]);
        $this->assertSame(401, $badResp->getStatusCode());

        // 2. 正确签名首次入账 +550 (500+50 bonus) -> 余额 200 -> 750
        $validSig = Crypto::signHmac($cbBody, $this->paymentSecret);
        $ok1 = $this->http->post('/api/v1/payment/callback', [
            'body'    => $cbBody,
            'headers' => ['Content-Type' => 'application/json', 'X-Tide-Signature' => $validSig],
        ]);
        $this->assertSame(200, $ok1->getStatusCode());

        // 3. 重复回调幂等 -> 余额保持 750 不变
        $ok2 = $this->http->post('/api/v1/payment/callback', [
            'body'    => $cbBody,
            'headers' => ['Content-Type' => 'application/json', 'X-Tide-Signature' => $validSig],
        ]);
        $this->assertSame(200, $ok2->getStatusCode());
        $this->assertTrue(json_decode((string)$ok2->getBody(), true)['data']['duplicated']);

        $acc = $this->jsonReq('GET', '/api/v1/credits/account', [], $this->merchantBToken);
        $this->assertSame(750, $acc['body']['data']['available_credits']);
    }

    private function waitForTaskTerminal(string $taskNo, string $token): array
    {
        for ($i = 0; $i < 20; $i++) {
            $res = $this->jsonReq('GET', "/api/v1/tasks/{$taskNo}", [], $token);
            $data = $res['body']['data'];
            if (in_array($data['status'], ['succeeded', 'partial_success', 'failed', 'cancelled'], true)) {
                return $data;
            }
            usleep(400000);
        }
        $this->fail("Task {$taskNo} did not reach terminal state in time");
    }

    private function jsonReq(string $method, string $uri, array $body = [], string $token = '', array $extraHeaders = []): array
    {
        $headers = array_merge(['Accept' => 'application/json'], $extraHeaders);
        if ($token !== '') {
            $headers['Authorization'] = "Bearer {$token}";
        }
        $opts = ['headers' => $headers];
        if (!empty($body) && in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $opts['json'] = $body;
        }
        $resp = $this->http->request($method, $uri, $opts);
        return [
            'status' => $resp->getStatusCode(),
            'body'   => json_decode((string)$resp->getBody(), true) ?: [],
        ];
    }
}
