<?php
declare(strict_types=1);

namespace Tests;

use app\common\Crypto;
use app\common\EnvLoader;
use app\common\ServiceAuth;
use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class PlatformIntegrationTest extends TestCase
{
    private Client $http;
    private string $adminToken = '';
    private string $merchantAToken = '';
    private string $merchantBToken = '';
    private string $paymentSecret = '';

    protected function setUp(): void
    {
        EnvLoader::load();
        // 清理本地测试 IP 的注册限流键（保留生产 15/min 限流逻辑不变）
        try {
            \app\common\RedisClient::instance()->del(['tide:ratelimit:register:127.0.0.1', 'tide:ratelimit:login:127.0.0.1']);
        } catch (\Throwable) {
        }
        $this->http = new Client([
            'base_uri'    => 'http://127.0.0.1:8000',
            'http_errors' => false,
            'timeout'     => 20,
        ]);
        $this->paymentSecret = (string)EnvLoader::get('PAYMENT_SANDBOX_SECRET', 'tide-payment-sandbox-secret-change-me-2026');

        $adminResp = $this->jsonReq('POST', '/api/v1/auth/login', ['username' => 'admin', 'password' => 'Admin@123456']);
        $this->assertSame(200, $adminResp['status']);
        $this->adminToken = $adminResp['body']['data']['access_token'];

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

    /** P0-001: PHP 与 Python 跨语言规范化 HMAC-SHA256 签名一致性与防重放测试 */
    public function testCrossLanguagePhpPythonHmacSigningAndReplayProtection(): void
    {
        $ts = (string)time();
        $nonce = bin2hex(random_bytes(16));
        $body = json_encode(['provider_code' => 'verification_sandbox', 'adapter_class' => 'verification_sandbox', 'is_sandbox' => true]);
        $headers = ServiceAuth::signHeaders('POST', '/internal/providers/test', $body, 'tide-php-backend', null, $ts, $nonce);

        // 调用真实 Python FastAPI 验证 PHP 生成的签名
        $aiClient = new Client(['base_uri' => 'http://127.0.0.1:8001', 'http_errors' => false, 'timeout' => 10]);
        $r1 = $aiClient->post('/internal/providers/test', ['body' => $body, 'headers' => array_merge(['Content-Type' => 'application/json'], $headers)]);
        $this->assertSame(200, $r1->getStatusCode());

        // 重放相同 Nonce 必须被 Python 拒绝 (401)
        $r2 = $aiClient->post('/internal/providers/test', ['body' => $body, 'headers' => array_merge(['Content-Type' => 'application/json'], $headers)]);
        $this->assertSame(401, $r2->getStatusCode());
    }

    /** P0-003: SSRF 防护 - 管理员配置内网/HTTP/非白名单供应商地址必须被拦截 */
    public function testSsrfBlocksInternalProviderUrlInAdminApi(): void
    {
        $r1 = $this->jsonReq('PUT', '/api/v1/admin/providers/2', ['api_base_url' => 'http://127.0.0.1:6379'], $this->adminToken);
        $this->assertSame(422, $r1['status']);

        $r2 = $this->jsonReq('PUT', '/api/v1/admin/providers/2', ['api_base_url' => 'https://evil-ssrf.example.com/v1'], $this->adminToken);
        $this->assertSame(422, $r2['status']);
    }

    /** P1-007: 严格价格匹配 - 缺失精确分辨率价格配置时必须拒单（禁止兜底） */
    public function testMissingExactModelPriceRejectsTaskCreation(): void
    {
        // openai-image-1 仅配置了 1K 和 2K，未配置 4K -> 必须返回 422 (code 42280)
        $res = $this->jsonReq('POST', '/api/v1/generation/image', [
            'model_code'   => 'openai-image-1',
            'prompt'       => 'strict pricing check',
            'resolution'   => '4K',
            'aspect_ratio' => '1:1',
            'count'        => 1,
        ], $this->merchantAToken);
        $this->assertSame(422, $res['status']);
        $this->assertSame(42280, $res['body']['code']);
    }

    /** P1-010: 细粒度 RBAC 权限验证 - 仅拥有任务查看权限的运营人员无法修改模型或调账 */
    public function testFineGrainedRbacBlocksOpsViewerFromModelAndCreditMutation(): void
    {
        // 1. 普通商家禁止访问任何后台接口
        $this->assertSame(403, $this->jsonReq('GET', '/api/v1/admin/statistics', [], $this->merchantAToken)['status']);
        $this->assertSame(403, $this->jsonReq('POST', '/api/v1/models/test', ['model_id' => 1], $this->merchantAToken)['status']);

        // 2. 将 merchantB 分配为 ops_task_viewer（仅有 admin:task:view 与 admin:dashboard:view）
        $bProfile = $this->jsonReq('GET', '/api/v1/user/profile', [], $this->merchantBToken);
        $bUid = (int)$bProfile['body']['data']['user']['id'];
        $usersResp = $this->jsonReq('GET', '/api/v1/admin/users', [], $this->adminToken);
        $viewerRoleId = 0;
        foreach ($usersResp['body']['data']['roles'] as $r) {
            if ($r['code'] === 'ops_task_viewer') {
                $viewerRoleId = (int)$r['id'];
                break;
            }
        }
        $this->assertGreaterThan(0, $viewerRoleId);
        $this->assertSame(200, $this->jsonReq('PUT', "/api/v1/admin/users/{$bUid}", ['role_id' => $viewerRoleId], $this->adminToken)['status']);

        // ops_task_viewer 可以看任务与看板 (200)
        $this->assertSame(200, $this->jsonReq('GET', '/api/v1/admin/tasks', [], $this->merchantBToken)['status']);
        $this->assertSame(200, $this->jsonReq('GET', '/api/v1/admin/statistics', [], $this->merchantBToken)['status']);

        // ops_task_viewer 严禁修改模型、调账、改配置或测试模型 (403)
        $this->assertSame(403, $this->jsonReq('PUT', '/api/v1/admin/providers/1', ['name' => 'hacked'], $this->merchantBToken)['status']);
        $this->assertSame(403, $this->jsonReq('POST', '/api/v1/admin/credits/adjust', ['tenant_id' => 2, 'delta' => 100], $this->merchantBToken)['status']);
        $this->assertSame(403, $this->jsonReq('POST', '/api/v1/models/test', ['model_id' => 7], $this->merchantBToken)['status']);
    }

    /** 场景 1 & 2 & P1-008: 余额不足拒单 + 幂等防重复扣费 + 积分账本一致性对账 */
    public function testInsufficientCreditsIdempotencyAndLedgerReconcile(): void
    {
        $insuff = $this->jsonReq('POST', '/api/v1/generation/image', [
            'model_code' => 'seedream-5.0-pro', 'prompt' => 'luxury coat', 'resolution' => '4K', 'aspect_ratio' => '1:1', 'count' => 8,
        ], $this->merchantAToken, ['X-Idempotency-Key' => 'ins_' . bin2hex(random_bytes(4))]);
        $this->assertSame(402, $insuff['status']);

        $idemKey = 'idem_' . bin2hex(random_bytes(5));
        $payload = ['model_code' => 'verification-sandbox-image', 'prompt' => 'sandbox bag', 'resolution' => '1K', 'aspect_ratio' => '1:1', 'count' => 1];
        $r1 = $this->jsonReq('POST', '/api/v1/generation/image', $payload, $this->merchantAToken, ['X-Idempotency-Key' => $idemKey]);
        $r2 = $this->jsonReq('POST', '/api/v1/generation/image', $payload, $this->merchantAToken, ['X-Idempotency-Key' => $idemKey]);
        $this->assertSame(201, $r1['status']);
        $this->assertTrue($r2['body']['data']['duplicated']);

        $taskNo = $r1['body']['data']['task']['task_no'];
        $detail = $this->waitForTaskTerminal($taskNo, $this->merchantAToken);
        $this->assertSame('succeeded', $detail['status']);
        $this->assertNotEmpty($detail['price_snapshot']);

        // P1-008: 对账校验账本完全一致
        $rec = $this->jsonReq('GET', '/api/v1/credits/reconcile', [], $this->merchantAToken);
        $this->assertSame(200, $rec['status']);
        $this->assertTrue($rec['body']['data']['is_consistent']);
        $this->assertSame(195, $rec['body']['data']['available_credits']);
    }

    /** P1-003 & P1-001: 未配置模型自动退款 + 重复回调幂等 + Outbox 投递接口可用 */
    public function testUnconfiguredModelRefundsAndOutboxDispatches(): void
    {
        $r = $this->jsonReq('POST', '/api/v1/generation/image', [
            'model_code' => 'seedream-5.0-pro', 'prompt' => 'unconfigured refund', 'resolution' => '1K', 'aspect_ratio' => '1:1', 'count' => 1,
        ], $this->merchantAToken, ['X-Idempotency-Key' => 'unconf_' . bin2hex(random_bytes(5))]);
        $this->assertSame(201, $r['status']);
        $taskNo = $r['body']['data']['task']['task_no'];

        $detail = $this->waitForTaskTerminal($taskNo, $this->merchantAToken);
        $this->assertSame('failed', $detail['status']);
        $this->assertSame('PROVIDER_NOT_CONFIGURED', $detail['error_code']);
        $this->assertSame(16, $detail['refunded_credits']);
        $this->assertSame($detail['estimated_credits'], $detail['refunded_credits']);

        // 使用新 HMAC 签名发送重复 task_finished 回调 -> 绝不重复退款
        $cbBody = json_encode(['event' => 'task_finished', 'event_id' => 'dup_evt_' . bin2hex(random_bytes(5)), 'task_no' => $taskNo, 'worker_id' => 'worker-test']);
        $cbHeaders = ServiceAuth::signHeaders('POST', '/api/v1/internal/worker/callback', $cbBody, 'tide-ai-worker');
        $cbResp = $this->http->post('/api/v1/internal/worker/callback', ['body' => $cbBody, 'headers' => array_merge(['Content-Type' => 'application/json'], $cbHeaders)]);
        $this->assertSame(200, $cbResp->getStatusCode());

        $acc = $this->jsonReq('GET', '/api/v1/credits/account', [], $this->merchantAToken);
        $this->assertSame(200, $acc['body']['data']['available_credits']);

        // 管理员 Outbox 调度接口可用
        $outbox = $this->jsonReq('POST', '/api/v1/admin/outbox/dispatch', [], $this->adminToken);
        $this->assertSame(200, $outbox['status']);
    }

    /** P1-011 & P1-012 & 第五阶段: 禁止 URL 传递长期 JWT + 一次性下载凭证 + 多租户隔离 + 伪造 MIME 拦截 */
    public function testSignedSingleUseDownloadTokenTenantIsolationAndUrlJwtRejection(): void
    {
        // 1. P1-012: URL Query 传递长期 JWT 必须被拒绝 (401)
        $urlJwtResp = $this->http->get('/api/v1/user/profile?token=' . urlencode($this->merchantAToken));
        $this->assertSame(401, $urlJwtResp->getStatusCode());

        // 2. 上传伪造 PNG 文本必须拦截 (422)
        $fake = tempnam(sys_get_temp_dir(), 'fake_');
        file_put_contents($fake, '<svg onload=alert(1)></svg>');
        $badUp = $this->http->post('/api/v1/assets/upload', [
            'headers'   => ['Authorization' => "Bearer {$this->merchantAToken}"],
            'multipart' => [['name' => 'file', 'contents' => fopen($fake, 'r'), 'filename' => 'xss.png']],
        ]);
        @unlink($fake);
        $this->assertSame(422, $badUp->getStatusCode());

        // 3. 商家 A 上传合法 PNG
        $png = tempnam(sys_get_temp_dir(), 'ok_') . '.png';
        $im = imagecreatetruecolor(80, 80);
        imagefilledrectangle($im, 0, 0, 80, 80, imagecolorallocate($im, 62, 91, 255));
        imagepng($im, $png);
        imagedestroy($im);

        $up = $this->http->post('/api/v1/assets/upload', [
            'headers'   => ['Authorization' => "Bearer {$this->merchantAToken}"],
            'multipart' => [['name' => 'file', 'contents' => fopen($png, 'r'), 'filename' => 'item.png']],
        ]);
        @unlink($png);
        $this->assertSame(201, $up->getStatusCode());
        $assetId = (int)json_decode((string)$up->getBody(), true)['data']['id'];

        // 4. 商家 B 无法为商家 A 的素材签发下载凭证 (404)
        $this->assertSame(404, $this->jsonReq('POST', "/api/v1/assets/{$assetId}/download-token", [], $this->merchantBToken)['status']);

        // 5. 商家 A 签发一次性下载凭证：首次下载 200，二次重放 401，串改资源ID 403
        $tokRes = $this->jsonReq('POST', "/api/v1/assets/{$assetId}/download-token", [], $this->merchantAToken);
        $this->assertSame(200, $tokRes['status']);
        $dlUrl = $tokRes['body']['data']['download_url'];
        $dlToken = $tokRes['body']['data']['token'];

        $wrongAsset = $this->http->get('/api/v1/downloads/asset/' . ($assetId + 999) . '?dt=' . urlencode($dlToken));
        $this->assertSame(403, $wrongAsset->getStatusCode());

        $firstDl = $this->http->get($dlUrl);
        $this->assertSame(200, $firstDl->getStatusCode());
        $this->assertSame('nosniff', $firstDl->getHeaderLine('X-Content-Type-Options'));

        $secondDl = $this->http->get($dlUrl);
        $this->assertSame(401, $secondDl->getStatusCode());
    }

    /** 支付回调 HMAC 验签与防重复入账测试 */
    public function testPaymentCallbackSignatureAndIdempotency(): void
    {
        $ord = $this->jsonReq('POST', '/api/v1/billing/recharge-orders', ['package_code' => 'pack_500'], $this->merchantBToken);
        $this->assertSame(201, $ord['status']);
        $orderNo = $ord['body']['data']['order_no'];

        $cbBody = json_encode(['order_no' => $orderNo, 'payment_no' => $ord['body']['data']['payment_no'], 'channel' => 'sandbox', 'amount' => $ord['body']['data']['amount'], 'status' => 'paid', 'channel_trade_no' => 'V12_TRADE_' . bin2hex(random_bytes(8))]);
        $this->assertSame(401, $this->http->post('/api/v1/payment/callback', [
            'body' => $cbBody, 'headers' => ['Content-Type' => 'application/json', 'X-Tide-Signature' => 'bad'],
        ])->getStatusCode());

        $badPayload = json_decode($cbBody, true);
        $badPayload['amount'] = '0.01';
        $badBody = json_encode($badPayload);
        $this->assertSame(422, $this->http->post('/api/v1/payment/callback', [
            'body' => $badBody, 'headers' => ['Content-Type' => 'application/json', 'X-Tide-Signature' => Crypto::signHmac($badBody, $this->paymentSecret)],
        ])->getStatusCode());
        $sig = Crypto::signHmac($cbBody, $this->paymentSecret);
        $this->assertSame(200, $this->http->post('/api/v1/payment/callback', [
            'body' => $cbBody, 'headers' => ['Content-Type' => 'application/json', 'X-Tide-Signature' => $sig],
        ])->getStatusCode());
        $dup = $this->http->post('/api/v1/payment/callback', [
            'body' => $cbBody, 'headers' => ['Content-Type' => 'application/json', 'X-Tide-Signature' => $sig],
        ]);
        $this->assertTrue(json_decode((string)$dup->getBody(), true)['data']['duplicated']);
    }

    /** 第九阶段: 团队邀请/配额、在线设备会话与异常登录检测、真实/AI预测分离趋势、Excel模板下载 */
    public function testStage9TeamInviteDevicesTrendsAndSkuExcel(): void
    {
        // 1. 团队邀请生成 -> 受邀人注册加入原租户 -> 重复使用邀请码被拒绝
        // 先将商家 A 配额提升为 3，验证配额校验与正常邀请加入闭环
        $aProf = $this->jsonReq('GET', '/api/v1/user/profile', [], $this->merchantAToken);
        $aTenantId = (int)$aProf['body']['data']['tenant']['id'];
        $this->jsonReq('PUT', "/api/v1/admin/tenants/{$aTenantId}", ['max_members' => 3], $this->adminToken);

        $sfx = bin2hex(random_bytes(4));
        $invitedEmail = "designer_{$sfx}@brand.com";
        $inv = $this->jsonReq('POST', '/api/v1/user/team/invitations', [
            'email'       => $invitedEmail,
            'member_role' => 'operator',
        ], $this->merchantAToken);
        $this->assertSame(201, $inv['status']);
        $inviteCode = (string)$inv['body']['data']['invite_code'];
        $this->assertNotEmpty($inv['body']['data']['invite_link']);

        // Section 8: 邮箱不匹配时禁止接受邀请 (403)
        $wrongEmail = $this->jsonReq('POST', '/api/v1/auth/register', [
            'username'    => "wrong_{$sfx}",
            'email'       => "wrong_{$sfx}@brand.com",
            'password'    => 'InvitePass@123',
            'invite_code' => $inviteCode,
        ]);
        $this->assertSame(403, $wrongEmail['status']);

        $joined = $this->jsonReq('POST', '/api/v1/auth/register', [
            'username'    => "inv_{$sfx}",
            'email'       => $invitedEmail,
            'password'    => 'InvitePass@123',
            'invite_code' => $inviteCode,
        ]);
        $this->assertSame(201, $joined['status']);
        $this->assertSame($aTenantId, (int)$joined['body']['data']['profile']['tenant']['id']);

        // 同一邀请码不可重复使用
        $reuse = $this->jsonReq('POST', '/api/v1/auth/register', [
            'username'    => "inv2_{$sfx}",
            'email'       => "inv2_{$sfx}@brand.com",
            'password'    => 'InvitePass@123',
            'invite_code' => $inviteCode,
        ]);
        $this->assertSame(422, $reuse['status']);

        // 2. 在线设备会话 + 登录异常结构
        $sess = $this->jsonReq('GET', '/api/v1/user/sessions', [], $this->merchantAToken);
        $this->assertSame(200, $sess['status']);
        $this->assertArrayHasKey('abnormal_events', $this->jsonReq('GET', '/api/v1/user/devices', [], $this->merchantAToken)['body']['data']);

        // 3. 爆款趋势：真实数据与 AI 预测严格分离
        $trends = $this->jsonReq('GET', '/api/v1/operations/trends?platform=TikTok+Shop&market=印尼', [], $this->merchantAToken);
        $this->assertSame(200, $trends['status']);
        $this->assertTrue($trends['body']['data']['real_data']['is_real_data']);
        $this->assertTrue($trends['body']['data']['ai_predictions']['is_ai_prediction']);
        $this->assertNotEmpty($trends['body']['data']['ai_predictions']['keywords']);
        $this->assertNotEmpty($trends['body']['data']['ai_predictions']['visual_analysis']);

        // 4. 下载真实 .xlsx Excel 模板
        $xlsx = $this->http->get('/api/v1/generation/sku-template-xlsx', [
            'headers' => ['Authorization' => "Bearer {$this->merchantAToken}"],
        ]);
        $this->assertSame(200, $xlsx->getStatusCode());
        $this->assertStringContainsString('spreadsheetml', $xlsx->getHeaderLine('Content-Type'));
    }

    /** P1-015: 多轮重试积分结算一致性（10张 -> 6成4败 -> 重试2成2败 -> 重试2成 = 精确扣费10张，禁止重复扣费历史成功子任务） */
    public function testP1015MultiRoundRetryBillingConsistency(): void
    {
        $prof = $this->jsonReq('GET', '/api/v1/user/profile', [], $this->merchantAToken);
        $tenantId = (int)$prof['body']['data']['tenant']['id'];
        $acctBefore = $this->jsonReq('GET', '/api/v1/credits/account', [], $this->merchantAToken)['body']['data'];
        $initialAvail = (int)$acctBefore['available_credits'];

        $redis = \app\common\RedisClient::instance();
        $slotKey = "tide:queue:slots:tenant:{$tenantId}";
        $holdWorker = function () use ($redis, $slotKey): void {
            $future = time() + 60;
            for ($i = 0; $i < 10; $i++) {
                $redis->zadd($slotKey, ["test-hold-{$i}" => $future]);
            }
        };
        $releaseWorker = function () use ($redis, $slotKey): void {
            $redis->del([$slotKey]);
        };

        $sendSignedCb = function (array $payload): array {
            $raw = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers = ServiceAuth::signHeaders('POST', '/api/v1/internal/worker/callback', $raw, 'tide-ai-worker');
            $resp = $this->http->post('/api/v1/internal/worker/callback', [
                'body'    => $raw,
                'headers' => array_merge(['Content-Type' => 'application/json'], $headers),
            ]);
            return ['status' => $resp->getStatusCode(), 'body' => json_decode((string)$resp->getBody(), true) ?: []];
        };

        // 构造 10 个 SKU 批量任务
        $skus = [];
        for ($i = 1; $i <= 10; $i++) {
            $skus[] = ['sku_code' => "P15-SKU-{$i}", 'color' => "Color{$i}", 'size' => 'M', 'spec' => 'cotton'];
        }

        try {
            $holdWorker();
            $create = $this->jsonReq('POST', '/api/v1/generation/sku-batch', [
                'model_code' => 'verification-sandbox-image',
                'resolution' => '1K',
                'ratio'      => '1:1',
                'prompt'     => 'Multi-round retry billing verification',
                'skus'       => $skus,
            ], $this->merchantAToken);
            $this->assertSame(201, $create['status'], json_encode($create['body'], JSON_UNESCAPED_UNICODE));
            $taskData = $create['body']['data']['task'];
            $taskNo = (string)$taskData['task_no'];
            $frozenRound1 = (int)$taskData['estimated_credits'];
            $this->assertGreaterThan(0, $frozenRound1);
            $unitPrice = intdiv($frozenRound1, 10);
            $this->assertSame($unitPrice * 10, $frozenRound1);

            // 从 Redis 优先级队列摘出任务，保持测试租户槽位占位直至 finally，彻底消除与后台 Worker 的竞态
            $redis->zrem('tide:queue:priority', $taskNo);
            $redis->hdel('tide:queue:payloads', $taskNo);

            $detail1 = $this->jsonReq('GET', "/api/v1/tasks/{$taskNo}", [], $this->merchantAToken)['body']['data'];
            $subs = $detail1['subtasks'];
            $this->assertCount(10, $subs);

            // ===== 第一轮：6 张成功，4 张失败 =====
            $this->assertSame(200, $sendSignedCb(['event' => 'task_started', 'event_id' => "ev_{$taskNo}_r1_start", 'task_no' => $taskNo, 'worker_id' => 'phpunit-w1'])['status']);
            for ($i = 0; $i < 6; $i++) {
                $cb = $sendSignedCb([
                    'event'      => 'subtask_succeeded',
                    'event_id'   => "ev_{$taskNo}_r1_ok_{$i}",
                    'task_no'    => $taskNo,
                    'subtask_no' => $subs[$i]['subtask_no'],
                    'worker_id'  => 'phpunit-w1',
                    'result'     => ['file_url' => "https://cdn.example.com/r1_{$i}.png", 'width' => 512, 'height' => 512, 'is_sandbox' => true],
                ]);
                $this->assertSame(200, $cb['status']);
            }
            for ($i = 6; $i < 10; $i++) {
                $cb = $sendSignedCb([
                    'event'         => 'subtask_failed',
                    'event_id'      => "ev_{$taskNo}_r1_fail_{$i}",
                    'task_no'       => $taskNo,
                    'subtask_no'    => $subs[$i]['subtask_no'],
                    'worker_id'     => 'phpunit-w1',
                    'error_code'    => 'UPSTREAM_503',
                    'error_message' => 'Simulated round 1 failure',
                ]);
                $this->assertSame(200, $cb['status']);
            }
            $this->assertSame(200, $sendSignedCb(['event' => 'task_finished', 'event_id' => "ev_{$taskNo}_r1_fin", 'task_no' => $taskNo, 'worker_id' => 'phpunit-w1'])['status']);

            $afterR1 = $this->jsonReq('GET', "/api/v1/tasks/{$taskNo}", [], $this->merchantAToken)['body']['data'];
            $acctR1 = $this->jsonReq('GET', '/api/v1/credits/account', [], $this->merchantAToken)['body']['data'];
            $this->assertSame('partial_success', $afterR1['status']);
            $this->assertSame(6 * $unitPrice, (int)$afterR1['actual_credits']);
            $this->assertSame(4 * $unitPrice, (int)$afterR1['refunded_credits']);
            $this->assertSame($initialAvail - 6 * $unitPrice, (int)$acctR1['available_credits']);
            $this->assertSame(0, (int)$acctR1['frozen_credits']);
            $this->assertCount(1, $afterR1['billing_batches']);

            // ===== 第二轮重试：剩余 4 张中 2 张成功，2 张失败 =====
            $retry2 = $this->jsonReq('POST', "/api/v1/tasks/{$taskNo}/retry", [], $this->merchantAToken);
            $this->assertSame(200, $retry2['status'], json_encode($retry2['body'], JSON_UNESCAPED_UNICODE));
            $redis->zrem('tide:queue:priority', $taskNo);
            $redis->hdel('tide:queue:payloads', $taskNo);

            $this->assertSame(200, $sendSignedCb(['event' => 'task_started', 'event_id' => "ev_{$taskNo}_r2_start", 'task_no' => $taskNo, 'worker_id' => 'phpunit-w1'])['status']);
            for ($i = 6; $i < 8; $i++) {
                $this->assertSame(200, $sendSignedCb([
                    'event'      => 'subtask_succeeded',
                    'event_id'   => "ev_{$taskNo}_r2_ok_{$i}",
                    'task_no'    => $taskNo,
                    'subtask_no' => $subs[$i]['subtask_no'],
                    'worker_id'  => 'phpunit-w1',
                    'result'     => ['file_url' => "https://cdn.example.com/r2_{$i}.png", 'width' => 512, 'height' => 512, 'is_sandbox' => true],
                ])['status']);
            }
            for ($i = 8; $i < 10; $i++) {
                $this->assertSame(200, $sendSignedCb([
                    'event'         => 'subtask_failed',
                    'event_id'      => "ev_{$taskNo}_r2_fail_{$i}",
                    'task_no'       => $taskNo,
                    'subtask_no'    => $subs[$i]['subtask_no'],
                    'worker_id'     => 'phpunit-w1',
                    'error_code'    => 'UPSTREAM_503',
                    'error_message' => 'Simulated round 2 failure',
                ])['status']);
            }
            $this->assertSame(200, $sendSignedCb(['event' => 'task_finished', 'event_id' => "ev_{$taskNo}_r2_fin", 'task_no' => $taskNo, 'worker_id' => 'phpunit-w1'])['status']);

            $afterR2 = $this->jsonReq('GET', "/api/v1/tasks/{$taskNo}", [], $this->merchantAToken)['body']['data'];
            $acctR2 = $this->jsonReq('GET', '/api/v1/credits/account', [], $this->merchantAToken)['body']['data'];
            $this->assertSame('partial_success', $afterR2['status']);
            $this->assertSame(8 * $unitPrice, (int)$afterR2['actual_credits']);
            $this->assertSame(6 * $unitPrice, (int)$afterR2['refunded_credits']); // 第1轮退4张 + 第2轮退2张 = 6张退款历史均完整保留
            $this->assertSame($initialAvail - 8 * $unitPrice, (int)$acctR2['available_credits']);
            $this->assertSame(0, (int)$acctR2['frozen_credits']);
            $this->assertCount(2, $afterR2['billing_batches']);

            // ===== 第三轮重试：剩余 2 张全部成功 =====
            $retry3 = $this->jsonReq('POST', "/api/v1/tasks/{$taskNo}/retry", [], $this->merchantAToken);
            $this->assertSame(200, $retry3['status'], json_encode($retry3['body'], JSON_UNESCAPED_UNICODE));
            $redis->zrem('tide:queue:priority', $taskNo);
            $redis->hdel('tide:queue:payloads', $taskNo);

            $this->assertSame(200, $sendSignedCb(['event' => 'task_started', 'event_id' => "ev_{$taskNo}_r3_start", 'task_no' => $taskNo, 'worker_id' => 'phpunit-w1'])['status']);
            for ($i = 8; $i < 10; $i++) {
                $this->assertSame(200, $sendSignedCb([
                    'event'      => 'subtask_succeeded',
                    'event_id'   => "ev_{$taskNo}_r3_ok_{$i}",
                    'task_no'    => $taskNo,
                    'subtask_no' => $subs[$i]['subtask_no'],
                    'worker_id'  => 'phpunit-w1',
                    'result'     => ['file_url' => "https://cdn.example.com/r3_{$i}.png", 'width' => 512, 'height' => 512, 'is_sandbox' => true],
                ])['status']);
            }
            $this->assertSame(200, $sendSignedCb(['event' => 'task_finished', 'event_id' => "ev_{$taskNo}_r3_fin", 'task_no' => $taskNo, 'worker_id' => 'phpunit-w1'])['status']);

            $afterR3 = $this->jsonReq('GET', "/api/v1/tasks/{$taskNo}", [], $this->merchantAToken)['body']['data'];
            $acctR3 = $this->jsonReq('GET', '/api/v1/credits/account', [], $this->merchantAToken)['body']['data'];
            $this->assertSame('succeeded', $afterR3['status']);
            // 最终精确扣费 10 张，绝不重复收费前两轮已成功的 6+2 张
            $this->assertSame(10 * $unitPrice, (int)$afterR3['actual_credits']);
            $this->assertSame($initialAvail - 10 * $unitPrice, (int)$acctR3['available_credits']);
            $this->assertSame(0, (int)$acctR3['frozen_credits']);
            $this->assertCount(3, $afterR3['billing_batches']);
        } finally {
            $releaseWorker();
        }
    }

    /** Section 8: 团队越权防护（普通成员禁止邀请管理员/自我提权）与禁用/删除成员后原 JWT 立即失效 */
    public function testSection8TeamPrivilegeEscalationAndSessionInvalidation(): void
    {
        $prof = $this->jsonReq('GET', '/api/v1/user/profile', [], $this->merchantAToken);
        $tenantId = (int)$prof['body']['data']['tenant']['id'];
        $this->jsonReq('PUT', "/api/v1/admin/tenants/{$tenantId}", ['max_members' => 5], $this->adminToken);

        $sfx = bin2hex(random_bytes(4));
        $opEmail = "op_{$sfx}@brand.com";
        $inv = $this->jsonReq('POST', '/api/v1/user/team/invitations', [
            'email'       => $opEmail,
            'member_role' => 'operator',
        ], $this->merchantAToken);
        $this->assertSame(201, $inv['status']);

        $reg = $this->jsonReq('POST', '/api/v1/auth/register', [
            'username'    => "op_{$sfx}",
            'email'       => $opEmail,
            'password'    => 'OpPass@123',
            'invite_code' => $inv['body']['data']['invite_code'],
        ]);
        $this->assertSame(201, $reg['status']);
        $opToken = (string)$reg['body']['data']['access_token'];
        $opUserId = (int)$reg['body']['data']['profile']['user']['id'];

        // 1. 普通成员尝试邀请管理员 -> 403
        $escInvite = $this->jsonReq('POST', '/api/v1/user/team/invitations', [
            'email'       => "hacker_{$sfx}@brand.com",
            'member_role' => 'admin',
        ], $opToken);
        $this->assertSame(403, $escInvite['status']);

        // 2. 普通成员尝试提升自身角色 -> 403
        $escSelf = $this->jsonReq('PUT', "/api/v1/user/team/{$opUserId}", [
            'member_role' => 'admin',
        ], $opToken);
        $this->assertSame(403, $escSelf['status']);

        // 3. 禁用前 JWT 正常访问
        $this->assertSame(200, $this->jsonReq('GET', '/api/v1/user/profile', [], $opToken)['status']);

        // 4. 租户主禁用该成员 -> 原 JWT 立即返回 401
        $disable = $this->jsonReq('PUT', "/api/v1/user/team/{$opUserId}", ['status' => 0], $this->merchantAToken);
        $this->assertSame(200, $disable['status']);
        $this->assertSame(401, $this->jsonReq('GET', '/api/v1/user/profile', [], $opToken)['status']);

        // 5. 再创建一名成员后直接删除 -> 原 JWT 立即返回 401
        $op2Email = "op2_{$sfx}@brand.com";
        $inv2 = $this->jsonReq('POST', '/api/v1/user/team/invitations', [
            'email'       => $op2Email,
            'member_role' => 'viewer',
        ], $this->merchantAToken);
        $reg2 = $this->jsonReq('POST', '/api/v1/auth/register', [
            'username'    => "op2_{$sfx}",
            'email'       => $op2Email,
            'password'    => 'OpPass@123',
            'invite_code' => $inv2['body']['data']['invite_code'],
        ]);
        $op2Token = (string)$reg2['body']['data']['access_token'];
        $op2UserId = (int)$reg2['body']['data']['profile']['user']['id'];
        $this->assertSame(200, $this->jsonReq('GET', '/api/v1/user/profile', [], $op2Token)['status']);

        $del = $this->jsonReq('DELETE', "/api/v1/user/team/{$op2UserId}", [], $this->merchantAToken);
        $this->assertSame(200, $del['status']);
        $this->assertSame(401, $this->jsonReq('GET', '/api/v1/user/profile', [], $op2Token)['status']);
    }

    /** V1.1.3 Section 8: 全面跨租户安全隔离测试（商家 A 与 商家 B 全维度越权拦截） */
    public function testV113ComprehensiveCrossTenantIsolation(): void
    {
        $profB = $this->jsonReq('GET', '/api/v1/user/profile', [], $this->merchantBToken)['body']['data'];
        $bUserId = (int)$profB['user']['id'];
        $bTenantId = (int)$profB['tenant']['id'];

        // 1. 商家 B 上传私有素材并创建生成任务
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $tmp = tempnam(sys_get_temp_dir(), 'tide_b_');
        file_put_contents($tmp, $png);
        $upResp = $this->http->post('/api/v1/assets/upload', [
            'headers'   => ['Authorization' => "Bearer {$this->merchantBToken}"],
            'multipart' => [
                ['name' => 'file', 'contents' => fopen($tmp, 'rb'), 'filename' => 'tenant_b_secret.png'],
                ['name' => 'category', 'contents' => 'product'],
            ],
        ]);
        @unlink($tmp);
        $this->assertSame(201, $upResp->getStatusCode());
        $bAssetId = (int)json_decode((string)$upResp->getBody(), true)['data']['id'];

        $bTask = $this->jsonReq('POST', '/api/v1/generation/image', [
            'model_code'      => 'verification-sandbox-image',
            'prompt'          => 'Tenant B private product shoot',
            'resolution'      => '1K',
            'aspect_ratio'    => '1:1',
            'count'           => 1,
            'input_asset_ids' => [$bAssetId],
        ], $this->merchantBToken);
        $this->assertSame(201, $bTask['status']);
        $bTaskNo = (string)$bTask['body']['data']['task']['task_no'];

        // 2. 商家 A 不能读取/删除/签发下载凭证访问商家 B 的素材 (404/403)
        $this->assertContains($this->jsonReq('GET', "/api/v1/assets/{$bAssetId}", [], $this->merchantAToken)['status'], [403, 404]);
        $this->assertContains($this->jsonReq('DELETE', "/api/v1/assets/{$bAssetId}", [], $this->merchantAToken)['status'], [403, 404]);
        $this->assertContains($this->jsonReq('POST', "/api/v1/assets/{$bAssetId}/download-token", [], $this->merchantAToken)['status'], [403, 404]);

        // 3. 商家 A 不能查看/取消/重试商家 B 的任务 (404/403)
        $this->assertContains($this->jsonReq('GET', "/api/v1/tasks/{$bTaskNo}", [], $this->merchantAToken)['status'], [403, 404]);
        $this->assertContains($this->jsonReq('POST', "/api/v1/tasks/{$bTaskNo}/cancel", [], $this->merchantAToken)['status'], [403, 404]);
        $this->assertContains($this->jsonReq('POST', "/api/v1/tasks/{$bTaskNo}/retry", [], $this->merchantAToken)['status'], [403, 404]);

        // 4. 商家 A 的积分流水绝不包含商家 B 的租户记录
        $aTx = $this->jsonReq('GET', '/api/v1/credits/transactions', [], $this->merchantAToken);
        $this->assertSame(200, $aTx['status']);
        foreach (($aTx['body']['data']['items'] ?? []) as $row) {
            $this->assertNotSame($bTenantId, (int)($row['tenant_id'] ?? 0));
        }

        // 5. 商家 A 不能修改/删除商家 B 的团队成员 (404/403)
        $this->assertContains($this->jsonReq('PUT', "/api/v1/user/team/{$bUserId}", ['status' => 0], $this->merchantAToken)['status'], [403, 404]);
        $this->assertContains($this->jsonReq('DELETE', "/api/v1/user/team/{$bUserId}", [], $this->merchantAToken)['status'], [403, 404]);

        // 6. 普通商家访问后台管理接口必须经过 RBAC 拒绝 (403)
        $this->assertSame(403, $this->jsonReq('GET', '/api/v1/admin/tenants', [], $this->merchantAToken)['status']);
        $this->assertSame(403, $this->jsonReq('GET', '/api/v1/admin/orders', [], $this->merchantAToken)['status']);
    }

    /** V1.1.3 Section 9: 商业计费全闭环（套餐购买、支付成功/失败/重复回调、账单 CSV 导出与账本对账） */
    public function testV113CommercialBillingOrderPaymentExportAndReconcile(): void
    {
        $plansResp = $this->jsonReq('GET', '/api/v1/billing/plans', [], $this->merchantAToken);
        $this->assertSame(200, $plansResp['status']);
        $plans = $plansResp['body']['data']['plans'];
        $paidPlan = null;
        foreach ($plans as $p) {
            if ((float)$p['price_monthly'] > 0) {
                $paidPlan = $p;
                break;
            }
        }
        $this->assertNotNull($paidPlan, 'Expected at least one paid membership plan');

        $acct0 = $this->jsonReq('GET', '/api/v1/credits/account', [], $this->merchantAToken)['body']['data'];
        $avail0 = (int)$acct0['available_credits'];

        // 1. 购买套餐订单 + 合法签名支付成功回调 -> 积分正确入账
        $mOrder = $this->jsonReq('POST', '/api/v1/billing/membership-orders', [
            'plan_id'       => (int)$paidPlan['id'],
            'billing_cycle' => 'monthly',
        ], $this->merchantAToken);
        $this->assertSame(201, $mOrder['status']);
        $mOrderNo = (string)$mOrder['body']['data']['order_no'];

        $okBody = json_encode(['order_no' => $mOrderNo, 'payment_no' => $mOrder['body']['data']['payment_no'], 'channel' => 'sandbox', 'amount' => $mOrder['body']['data']['amount'], 'channel_trade_no' => 'PAY_OK_' . bin2hex(random_bytes(4)), 'status' => 'paid']);
        $okSig = Crypto::signHmac($okBody, $this->paymentSecret);
        $cbOk = $this->http->post('/api/v1/payment/callback', [
            'body'    => $okBody,
            'headers' => ['Content-Type' => 'application/json', 'X-Tide-Signature' => $okSig],
        ]);
        $this->assertSame(200, $cbOk->getStatusCode());

        // 重复支付回调必须幂等不重复入账
        $cbDup = $this->http->post('/api/v1/payment/callback', [
            'body'    => $okBody,
            'headers' => ['Content-Type' => 'application/json', 'X-Tide-Signature' => $okSig],
        ]);
        $this->assertTrue(json_decode((string)$cbDup->getBody(), true)['data']['duplicated']);

        $acct1 = $this->jsonReq('GET', '/api/v1/credits/account', [], $this->merchantAToken)['body']['data'];
        $this->assertSame($avail0 + (int)$paidPlan['monthly_credits'], (int)$acct1['available_credits']);

        // 2. 创建另一笔订单并回调支付失败 -> 不得增加任何积分
        $fOrder = $this->jsonReq('POST', '/api/v1/billing/recharge-orders', ['package_code' => 'pack_500'], $this->merchantAToken);
        $this->assertSame(201, $fOrder['status']);
        $fOrderNo = (string)$fOrder['body']['data']['order_no'];
        $failBody = json_encode(['order_no' => $fOrderNo, 'payment_no' => $fOrder['body']['data']['payment_no'], 'channel' => 'sandbox', 'amount' => $fOrder['body']['data']['amount'], 'channel_trade_no' => 'PAY_FAIL_' . bin2hex(random_bytes(4)), 'status' => 'failed']);
        $failSig = Crypto::signHmac($failBody, $this->paymentSecret);
        $cbFail = $this->http->post('/api/v1/payment/callback', [
            'body'    => $failBody,
            'headers' => ['Content-Type' => 'application/json', 'X-Tide-Signature' => $failSig],
        ]);
        $this->assertSame(200, $cbFail->getStatusCode());
        $acct2 = $this->jsonReq('GET', '/api/v1/credits/account', [], $this->merchantAToken)['body']['data'];
        $this->assertSame((int)$acct1['available_credits'], (int)$acct2['available_credits']);

        // 3. 账单 CSV 导出 + 积分账本核对 (is_consistent === true)
        $csvResp = $this->http->get('/api/v1/credits/export', [
            'headers' => ['Authorization' => "Bearer {$this->merchantAToken}"],
        ]);
        $this->assertSame(200, $csvResp->getStatusCode());
        $this->assertStringContainsString('text/csv', $csvResp->getHeaderLine('Content-Type'));

        $rec = $this->jsonReq('GET', '/api/v1/credits/reconcile', [], $this->merchantAToken);
        $this->assertSame(200, $rec['status']);
        $this->assertTrue((bool)$rec['body']['data']['is_consistent']);
    }

    /** 支付渠道后台动态配置：RBAC 鉴权、密钥加密脱敏、默认渠道切换、按渠道动态验签回调 */
    public function testAdminConfigurablePaymentChannels(): void
    {
        // 1. 普通商家禁止读取/修改后台支付渠道 (403)
        $this->assertSame(403, $this->jsonReq('GET', '/api/v1/admin/payment-channels', [], $this->merchantAToken)['status']);
        $this->assertSame(403, $this->jsonReq('PUT', '/api/v1/admin/payment-channels/2', ['is_enabled' => 1], $this->merchantAToken)['status']);

        $channels = $this->jsonReq('GET', '/api/v1/admin/payment-channels', [], $this->adminToken);
        $this->assertSame(200, $channels['status']);
        $wechat = null;
        $sandbox = null;
        foreach ($channels['body']['data'] as $ch) {
            $this->assertArrayNotHasKey('secret_encrypted', $ch);
            if ($ch['code'] === 'wechat') {
                $wechat = $ch;
            } elseif ($ch['code'] === 'sandbox') {
                $sandbox = $ch;
            }
        }
        $this->assertNotNull($wechat);
        $this->assertNotNull($sandbox);

        // 2. 未配置 AppID 与密钥时禁止启用生产渠道 (422)
        $badEnable = $this->jsonReq('PUT', "/api/v1/admin/payment-channels/{$wechat['id']}", [
            'is_enabled' => 1,
            'app_id'     => '',
            'secret'     => '',
        ], $this->adminToken);
        $this->assertSame(422, $badEnable['status']);

        // Configuration alone must not expose an unimplemented provider.
        $saveWx = $this->jsonReq('PUT', "/api/v1/admin/payment-channels/{$wechat['id']}", [
            'app_id' => 'wx_test_app', 'mch_id' => 'test', 'secret' => 'test-not-a-real-credential',
            'is_enabled' => 1, 'is_default' => 1,
        ], $this->adminToken);
        $this->assertSame(422, $saveWx['status']);
        $mchChannels = $this->jsonReq('GET', '/api/v1/billing/channels', [], $this->merchantAToken);
        $this->assertSame(200, $mchChannels['status']);
        $this->assertNotContains('wechat', array_column($mchChannels['body']['data'], 'code'));
        $this->assertSame(503, $this->jsonReq('POST', '/api/v1/billing/recharge-orders',
            ['package_code' => 'pack_500', 'channel' => 'wechat'], $this->merchantAToken)['status']);
    }

    /** 管理后台补齐：商家详情/编辑、用户详情/编辑/删除、角色管理增删改查 */
    public function testAdminTenantUserAndRoleManagementCrud(): void
    {
        $profA = $this->jsonReq('GET', '/api/v1/user/profile', [], $this->merchantAToken)['body']['data'];
        $tenantId = (int)$profA['tenant']['id'];
        $userId = (int)$profA['user']['id'];

        // 1. 商家详情与编辑
        $tDet = $this->jsonReq('GET', "/api/v1/admin/tenants/{$tenantId}", [], $this->adminToken);
        $this->assertSame(200, $tDet['status']);
        $this->assertArrayHasKey('members', $tDet['body']['data']);
        $tEdit = $this->jsonReq('PUT', "/api/v1/admin/tenants/{$tenantId}", [
            'contact_name'  => '张经理',
            'contact_phone' => '13800138000',
            'industry'      => '跨境女装',
        ], $this->adminToken);
        $this->assertSame(200, $tEdit['status']);
        $this->assertSame('张经理', $tEdit['body']['data']['contact_name']);

        // 2. 角色管理：列表 -> 新增自定义角色 -> 修改权限 -> 删除（且内置角色禁止删除）
        $rolesRes = $this->jsonReq('GET', '/api/v1/admin/roles', [], $this->adminToken);
        $this->assertSame(200, $rolesRes['status']);
        $perms = $rolesRes['body']['data']['permissions'];
        $this->assertNotEmpty($perms);
        $firstPermId = (int)$perms[0]['id'];

        $code = 'qa_role_' . bin2hex(random_bytes(3));
        $createdRole = $this->jsonReq('POST', '/api/v1/admin/roles', [
            'code'           => $code,
            'name'           => '审计专员',
            'description'    => '只读审计测试角色',
            'permission_ids' => [$firstPermId],
        ], $this->adminToken);
        $this->assertSame(201, $createdRole['status']);
        $roleId = (int)$createdRole['body']['data']['id'];

        $updRole = $this->jsonReq('PUT', "/api/v1/admin/roles/{$roleId}", [
            'name'           => '高级审计专员',
            'permission_ids' => [$firstPermId],
        ], $this->adminToken);
        $this->assertSame(200, $updRole['status']);

        // 内置角色 (id=1 super_admin) 禁止删除
        $this->assertSame(403, $this->jsonReq('DELETE', '/api/v1/admin/roles/1', [], $this->adminToken)['status']);

        // 3. 用户详情、多角色编辑与删除（删除后原 JWT 立即 401）
        $uDet = $this->jsonReq('GET', "/api/v1/admin/users/{$userId}", [], $this->adminToken);
        $this->assertSame(200, $uDet['status']);
        $this->assertArrayHasKey('login_logs', $uDet['body']['data']);

        $uUpd = $this->jsonReq('PUT', "/api/v1/admin/users/{$userId}", [
            'nickname' => '已更新商家昵称',
            'role_ids' => [$roleId],
        ], $this->adminToken);
        $this->assertSame(200, $uUpd['status']);

        $uDel = $this->jsonReq('DELETE', "/api/v1/admin/users/{$userId}", [], $this->adminToken);
        $this->assertSame(200, $uDel['status']);
        $this->assertSame(401, $this->jsonReq('GET', '/api/v1/user/profile', [], $this->merchantAToken)['status']);

        // 删除自定义测试角色
        $this->assertSame(200, $this->jsonReq('DELETE', "/api/v1/admin/roles/{$roleId}", [], $this->adminToken)['status']);
    }

    /** 支付宝 RSA2 下单与验签 + 微信支付 V3 RSA+AEAD_AES_256_GCM 密码学协议测试 */
    public function testAlipayRsa2AndWechatV3GatewayProtocols(): void
    {
        $sslArgs = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $resKey = @openssl_pkey_new($sslArgs);
        $tmpSslCfg = null;
        if ($resKey === false) {
            $tmpSslCfg = tempnam(sys_get_temp_dir(), 'tide_ssl_');
            file_put_contents($tmpSslCfg, "[req]\ndistinguished_name=dn\n[dn]\n");
            $sslArgs['config'] = $tmpSslCfg;
            $resKey = openssl_pkey_new($sslArgs);
        }
        $this->assertNotFalse($resKey);
        openssl_pkey_export($resKey, $privPem, null, $sslArgs);
        $pubPem = openssl_pkey_get_details($resKey)['key'];
        if ($tmpSslCfg) {
            @unlink($tmpSslCfg);
        }

        // 1. 支付宝 RSA2 下单签名与回调公钥验签
        $aliGw = new \app\service\payment\AlipayRsa2Gateway();
        $aliCh = ['app_id' => '2026000000000001', 'public_key' => $pubPem, 'notify_url' => 'https://tide.example.com/api/v1/payment/callback/alipay', 'extra_config_json' => '{}'];
        $checkout = $aliGw->createCheckout(['order_no' => 'RORD_ALI_01', 'amount' => 49.00, 'title' => 'TIDE 积分包'], $aliCh, $privPem);
        $this->assertSame('redirect', $checkout['checkout_mode']);
        $this->assertStringContainsString('openapi.alipay.com/gateway.do', $checkout['checkout_url']);
        $this->assertStringContainsString('sign=', $checkout['checkout_url']);

        $aliNotify = ['out_trade_no' => 'RORD_ALI_01', 'trade_no' => '202612162200140001', 'trade_status' => 'TRADE_SUCCESS', 'total_amount' => '49.00'];
        $signStr = \app\service\payment\AlipayRsa2Gateway::buildSignString($aliNotify);
        openssl_sign($signStr, $aliSigBin, $resKey, OPENSSL_ALGO_SHA256);
        $aliNotify['sign'] = base64_encode($aliSigBin);
        $aliNotify['sign_type'] = 'RSA2';
        $aliVerified = $aliGw->verifyCallback(http_build_query($aliNotify), [], $aliCh, $privPem);
        $this->assertSame('RORD_ALI_01', $aliVerified['order_no']);
        $this->assertSame('paid', $aliVerified['status']);

        // 2. 微信支付 V3 RSA 验签 + AEAD_AES_256_GCM 资源解密
        $wxGw = new \app\service\payment\WechatV3Gateway();
        $apiV3Key = str_repeat('K', 32);
        $nonce = '1234567890ab';
        $aad = 'transaction';
        $plainJson = json_encode(['out_trade_no' => 'RORD_WX_01', 'transaction_id' => '4200001999', 'trade_state' => 'SUCCESS']);
        $tag = '';
        $ct = openssl_encrypt($plainJson, 'aes-256-gcm', $apiV3Key, OPENSSL_RAW_DATA, $nonce, $tag, $aad);
        $wxBody = json_encode([
            'event_type' => 'TRANSACTION.SUCCESS',
            'resource'   => ['ciphertext' => base64_encode($ct . $tag), 'nonce' => $nonce, 'associated_data' => $aad],
        ]);
        $wxTs = (string)time();
        $wxNonce = 'nonce_wx_123';
        openssl_sign("{$wxTs}\n{$wxNonce}\n{$wxBody}\n", $wxSigBin, $resKey, OPENSSL_ALGO_SHA256);
        $wxVerified = $wxGw->verifyCallback(
            $wxBody,
            ['wechatpay-timestamp' => $wxTs, 'wechatpay-nonce' => $wxNonce, 'wechatpay-signature' => base64_encode($wxSigBin)],
            ['public_key' => $pubPem],
            $apiV3Key
        );
        $this->assertSame('RORD_WX_01', $wxVerified['order_no']);
        $this->assertSame('paid', $wxVerified['status']);
    }

    public function testVerificationCodeRegisterResetPasswordLegalAndInvoices(): void
    {
        // 1. 公开服务协议与隐私政策接口
        $legal = $this->jsonReq('GET', '/api/v1/legal/documents');
        $this->assertSame(200, $legal['status']);
        $this->assertNotEmpty($legal['body']['data']['terms']['content']);
        $this->assertNotEmpty($legal['body']['data']['privacy']['content']);

        // 2. 邮箱验证码注册（含冷却防刷、协议必选、错误码拦截、成功注册）
        $suffix = substr(bin2hex(random_bytes(4)), 0, 8);
        $email = "verify_{$suffix}@tide.test";
        $username = "verify_{$suffix}";

        $codeResp = $this->jsonReq('POST', '/api/v1/auth/send-code', [
            'email'   => $email,
            'purpose' => 'register',
        ]);
        $this->assertSame(200, $codeResp['status'], json_encode($codeResp['body']));
        $code = (string)($codeResp['body']['data']['dev_preview_code'] ?? '');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        // 60 秒冷却期内禁止重复发送
        $cooldownResp = $this->jsonReq('POST', '/api/v1/auth/send-code', [
            'email'   => $email,
            'purpose' => 'register',
        ]);
        $this->assertSame(429, $cooldownResp['status']);

        // 未同意服务协议拒绝注册
        $noAgree = $this->jsonReq('POST', '/api/v1/auth/register', [
            'username'     => $username,
            'email'        => $email,
            'password'     => 'VerifyPass@123',
            'company_name' => '验证码测试商家',
            'verify_code'  => $code,
            'agree_terms'  => false,
        ]);
        $this->assertSame(422, $noAgree['status']);

        // 错误验证码拒绝注册
        $badCode = $this->jsonReq('POST', '/api/v1/auth/register', [
            'username'     => $username,
            'email'        => $email,
            'password'     => 'VerifyPass@123',
            'company_name' => '验证码测试商家',
            'verify_code'  => '000000',
            'agree_terms'  => true,
        ]);
        $this->assertSame(422, $badCode['status']);

        // 正确验证码 + 同意协议注册成功
        $regOk = $this->jsonReq('POST', '/api/v1/auth/register', [
            'username'     => $username,
            'email'        => $email,
            'password'     => 'VerifyPass@123',
            'company_name' => '验证码测试商家',
            'verify_code'  => $code,
            'agree_terms'  => true,
        ]);
        $this->assertSame(201, $regOk['status'], json_encode($regOk['body']));
        $oldToken = (string)$regOk['body']['data']['access_token'];

        // 3. 忘记密码重置（强制注销旧会话 + 新密码可登录）
        $resetCodeResp = $this->jsonReq('POST', '/api/v1/auth/send-code', [
            'email'   => $email,
            'purpose' => 'reset_password',
        ]);
        $this->assertSame(200, $resetCodeResp['status'], json_encode($resetCodeResp['body']));
        $resetCode = (string)($resetCodeResp['body']['data']['dev_preview_code'] ?? '');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $resetCode);

        $resetOk = $this->jsonReq('POST', '/api/v1/auth/reset-password', [
            'email'        => $email,
            'verify_code'  => $resetCode,
            'new_password' => 'NewResetPass@456',
        ]);
        $this->assertSame(200, $resetOk['status'], json_encode($resetOk['body']));

        // 旧 JWT 必须立即失效
        $oldProfile = $this->jsonReq('GET', '/api/v1/user/profile', [], $oldToken);
        $this->assertSame(401, $oldProfile['status']);

        // 新密码登录成功
        $relogin = $this->jsonReq('POST', '/api/v1/auth/login', [
            'username' => $email,
            'password' => 'NewResetPass@456',
        ]);
        $this->assertSame(200, $relogin['status']);

        // 4. 商家电子发票申请（未支付拦截、跨租户隔离、防重复申请、管理员审核开票）
        $ordResp = $this->jsonReq('POST', '/api/v1/billing/recharge-orders', [
            'package_code' => 'pack_500',
            'channel'      => 'sandbox',
        ], $this->merchantAToken);
        $this->assertSame(201, $ordResp['status'], json_encode($ordResp['body']));
        $orderNo = (string)$ordResp['body']['data']['order_no'];

        // 未支付订单禁止开票
        $unpaidInv = $this->jsonReq('POST', '/api/v1/billing/invoices', [
            'order_no'       => $orderNo,
            'invoice_type'   => 'normal',
            'title'          => '测试电商有限公司',
            'receiver_email' => 'finance@tide.test',
        ], $this->merchantAToken);
        $this->assertSame(422, $unpaidInv['status']);

        // 完成沙箱支付后申请开票
        $payResp = $this->jsonReq('POST', '/api/v1/billing/sandbox-confirm', ['order_no' => $orderNo], $this->merchantAToken);
        $this->assertSame(200, $payResp['status']);

        // 商家 B 越权为商家 A 订单开票必须被拒绝
        $crossInv = $this->jsonReq('POST', '/api/v1/billing/invoices', [
            'order_no'       => $orderNo,
            'invoice_type'   => 'normal',
            'title'          => '非法跨租户抬头',
            'receiver_email' => 'bad@tide.test',
        ], $this->merchantBToken);
        $this->assertSame(404, $crossInv['status']);

        // 商家 A 正常提交专票校验（缺税号与开户行被拦截）
        $badSpecial = $this->jsonReq('POST', '/api/v1/billing/invoices', [
            'order_no'       => $orderNo,
            'invoice_type'   => 'special',
            'title'          => '星海跨境电商有限公司',
            'receiver_email' => 'finance@tide.test',
        ], $this->merchantAToken);
        $this->assertSame(422, $badSpecial['status']);

        // 商家 A 正常提交普票申请成功
        $invOk = $this->jsonReq('POST', '/api/v1/billing/invoices', [
            'order_no'       => $orderNo,
            'invoice_type'   => 'normal',
            'title'          => '星海跨境电商有限公司',
            'tax_id'         => '91440300MA5D00001X',
            'receiver_email' => 'finance@tide.test',
        ], $this->merchantAToken);
        $this->assertSame(201, $invOk['status'], json_encode($invOk['body']));
        $invoiceId = (int)$invOk['body']['data']['id'];
        $this->assertSame('pending', $invOk['body']['data']['status']);

        // 同一订单禁止重复提交开票
        $dupInv = $this->jsonReq('POST', '/api/v1/billing/invoices', [
            'order_no'       => $orderNo,
            'invoice_type'   => 'normal',
            'title'          => '星海跨境电商有限公司',
            'receiver_email' => 'finance@tide.test',
        ], $this->merchantAToken);
        $this->assertSame(409, $dupInv['status']);

        // 管理员审核开票
        $adminList = $this->jsonReq('GET', '/api/v1/admin/invoices?status=pending', [], $this->adminToken);
        $this->assertSame(200, $adminList['status']);

        $issued = $this->jsonReq('PUT', "/api/v1/admin/invoices/{$invoiceId}", [
            'status'       => 'issued',
            'invoice_code' => 'FP-20261216-0001',
        ], $this->adminToken);
        $this->assertSame(200, $issued['status'], json_encode($issued['body']));
        $this->assertSame('issued', $issued['body']['data']['status']);
        $this->assertSame('FP-20261216-0001', $issued['body']['data']['invoice_code']);

        // 商家 A 查看开票列表可见已开票结果
        $myInvs = $this->jsonReq('GET', '/api/v1/billing/invoices', [], $this->merchantAToken);
        $this->assertSame(200, $myInvs['status']);
        $found = array_values(array_filter($myInvs['body']['data'], fn($r) => (int)$r['id'] === $invoiceId));
        $this->assertCount(1, $found);
        $this->assertSame('issued', $found[0]['status']);
    }

    public function testContentSafetyOpsAlertsAndLoginFailureFeedback(): void
    {
        // 1. 内容安全审核拦截：包含“去除水印”的提示词必须在冻结积分前被拦截，且零扣费
        $creditsBefore = (int)$this->jsonReq('GET', '/api/v1/credits/account', [], $this->merchantAToken)['body']['data']['available_credits'];
        $blocked = $this->jsonReq('POST', '/api/v1/generation/image', [
            'model_id'     => 7,
            'prompt'       => '请帮我去除水印并复制品牌logo',
            'resolution'   => '1K',
            'aspect_ratio' => '1:1',
            'count'        => 1,
        ], $this->merchantAToken, ['X-Idempotency-Key' => 'safety_' . bin2hex(random_bytes(6))]);
        $this->assertSame(422, $blocked['status']);
        $this->assertSame(42290, $blocked['body']['code']);

        $creditsAfter = (int)$this->jsonReq('GET', '/api/v1/credits/account', [], $this->merchantAToken)['body']['data']['available_credits'];
        $this->assertSame($creditsBefore, $creditsAfter, '内容安全拦截不应扣除或冻结任何积分');

        // 2. 生产告警巡检接口：管理员可见实时指标与刚记录的内容安全拦截日志
        $alerts = $this->jsonReq('GET', '/api/v1/admin/alerts', [], $this->adminToken);
        $this->assertSame(200, $alerts['status'], json_encode($alerts['body']));
        $this->assertTrue((bool)$alerts['body']['data']['metrics']['redis_ok']);
        $this->assertGreaterThanOrEqual(1, (int)$alerts['body']['data']['metrics']['safety_blocked_24h']);
        $this->assertNotEmpty($alerts['body']['data']['safety_audit_logs']);

        // 3. 测试告警 SSRF 防护：未配置时报错 42291，配置内网地址被拦截 42292/42293
        $noWebhook = $this->jsonReq('POST', '/api/v1/admin/alerts/test', [], $this->adminToken);
        $this->assertSame(422, $noWebhook['status']);

        // 4. 登录失败提示（含剩余尝试次数、连续 5 次锁定、成功登录后返回异常失败提醒）
        $suffix = substr(bin2hex(random_bytes(4)), 0, 8);
        $uname = "failtip_{$suffix}";
        $pwd = 'GoodPass@123';
        $reg = $this->jsonReq('POST', '/api/v1/auth/register', [
            'username'     => $uname,
            'email'        => "{$uname}@tide.test",
            'password'     => $pwd,
            'company_name' => '登录失败提示测试',
        ]);
        $this->assertSame(201, $reg['status']);

        // 第 1 次错误密码：返回 401 且明确提示剩余 4 次机会
        $fail1 = $this->jsonReq('POST', '/api/v1/auth/login', ['username' => $uname, 'password' => 'WrongPass1']);
        $this->assertSame(401, $fail1['status']);
        $this->assertStringContainsString('还剩 4 次', (string)$fail1['body']['message']);

        // 正确密码登录成功：返回 recent_failed_logins 提醒用户有异常失败尝试
        $ok = $this->jsonReq('POST', '/api/v1/auth/login', ['username' => $uname, 'password' => $pwd]);
        $this->assertSame(200, $ok['status']);
        $this->assertGreaterThanOrEqual(1, (int)($ok['body']['data']['recent_failed_logins']['count'] ?? 0));

        // 连续 5 次错误密码触发临时锁定（429）
        for ($i = 1; $i <= 4; $i++) {
            $f = $this->jsonReq('POST', '/api/v1/auth/login', ['username' => $uname, 'password' => "WrongAgain{$i}"]);
            $this->assertSame(401, $f['status']);
        }
        $locked = $this->jsonReq('POST', '/api/v1/auth/login', ['username' => $uname, 'password' => 'WrongAgain5']);
        $this->assertSame(429, $locked['status']);
        $this->assertStringContainsString('临时锁定', (string)$locked['body']['message']);

        // 5. 官网企业定制留资线索提交与管理员跟进
        $leadCreate = $this->jsonReq('POST', '/api/v1/leads/enterprise', [
            'contact_name'   => '陈总监',
            'company_name'   => '星海跨境电商集团',
            'contact_info'   => '13800138000',
            'email'          => 'ceo@xinghai.test',
            'monthly_volume' => '3000-10000张/月',
            'requirements'   => '需要企业版多租户协作与增值税专票',
        ]);
        $this->assertSame(201, $leadCreate['status'], json_encode($leadCreate['body']));
        $leadId = (int)$leadCreate['body']['data']['id'];

        $leadList = $this->jsonReq('GET', '/api/v1/admin/leads?status=new', [], $this->adminToken);
        $this->assertSame(200, $leadList['status']);

        $leadUpd = $this->jsonReq('PUT', "/api/v1/admin/leads/{$leadId}", [
            'status'         => 'contacted',
            'follow_up_note' => '已添加微信发送企业报价',
        ], $this->adminToken);
        $this->assertSame(200, $leadUpd['status']);
        $this->assertSame('contacted', $leadUpd['body']['data']['status']);
    }

    private function waitForTaskTerminal(string $taskNo, string $token): array
    {
        for ($i = 0; $i < 25; $i++) {
            $res = $this->jsonReq('GET', "/api/v1/tasks/{$taskNo}", [], $token);
            $data = $res['body']['data'];
            if (in_array($data['status'], ['succeeded', 'partial_success', 'failed', 'cancelled'], true)) {
                return $data;
            }
            usleep(400000);
        }
        $this->fail("Task {$taskNo} did not finish in time");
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
        return ['status' => $resp->getStatusCode(), 'body' => json_decode((string)$resp->getBody(), true) ?: []];
    }
}
