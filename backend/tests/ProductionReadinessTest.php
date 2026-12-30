<?php
declare(strict_types=1);

use app\common\BizException;
use app\service\MailService;
use app\service\StorageService;
use PHPUnit\Framework\TestCase;

final class ProductionReadinessTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $k => $v) {
            if ($v === false) {
                putenv($k);
                unset($_ENV[$k], $_SERVER[$k]);
            } else {
                putenv("{$k}={$v}");
                $_ENV[$k] = $v;
                $_SERVER[$k] = $v;
            }
        }
        $this->envBackup = [];
    }

    private function setEnv(string $key, ?string $value): void
    {
        if (!array_key_exists($key, $this->envBackup)) {
            $this->envBackup[$key] = getenv($key);
        }
        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        } else {
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
    }

    public function testMailServiceRejectsInvalidEmailAndCrlfInjection(): void
    {
        $svc = new MailService();
        $this->expectException(BizException::class);
        $svc->send("victim@example.com\r\nBcc: evil@attacker.test", 'Test', 'Body');
    }

    public function testMailServiceBuildsRfc5322MultipartMime(): void
    {
        $svc = new MailService();
        $raw = $svc->buildMimeMessage(
            'noreply@tide.example.com',
            'TIDE 潮汐 AI',
            'merchant@example.com',
            '【TIDE】验证码',
            '您的验证码是 123456',
            '<p>您的验证码是 <strong>123456</strong></p>'
        );

        $this->assertStringContainsString('From: =?UTF-8?B?', $raw);
        $this->assertStringContainsString('To: <merchant@example.com>', $raw);
        $this->assertStringContainsString('MIME-Version: 1.0', $raw);
        $this->assertStringContainsString('Content-Type: multipart/alternative;', $raw);
        $this->assertStringContainsString('Content-Type: text/plain; charset=UTF-8', $raw);
        $this->assertStringContainsString('Content-Type: text/html; charset=UTF-8', $raw);
    }

    public function testMailServiceBlocksProductionWithoutConfiguredChannel(): void
    {
        $this->setEnv('APP_ENV', 'production');
        $this->setEnv('MAIL_DRIVER', 'auto');
        $this->setEnv('SMTP_HOST', '');
        $this->setEnv('RESEND_API_KEY', '');

        $svc = new MailService();
        $this->expectException(BizException::class);
        $this->expectExceptionCode(50310);
        $svc->send('merchant@example.com', 'Verify', 'Code: 123456');
    }

    public function testStoragePresignedGetUrlProducesValidSigV4Query(): void
    {
        $this->setEnv('S3_ENDPOINT', 'http://minio:9000');
        $this->setEnv('S3_PUBLIC_ENDPOINT', 'https://cdn.tide.example.com');
        $this->setEnv('S3_BUCKET', 'tide-assets');
        $this->setEnv('S3_REGION', 'ap-southeast-1');
        $this->setEnv('S3_ACCESS_KEY', 'AKIAIOSFODNN7EXAMPLE');
        $this->setEnv('S3_SECRET_KEY', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY');
        $this->setEnv('S3_PRESIGNED_DOWNLOAD', 'true');

        $svc = new StorageService();
        $this->assertTrue($svc->shouldUsePresignedDownload(['storage_driver' => 's3']));
        $this->assertFalse($svc->shouldUsePresignedDownload(['storage_driver' => 'local']));

        $url = $svc->generatePresignedGetUrl('tenant_1/202612/demo video.mp4', 99999, '产品视频.mp4');
        $this->assertStringStartsWith('https://cdn.tide.example.com/tide-assets/tenant_1/202612/demo%20video.mp4?', $url);
        $this->assertStringContainsString('X-Amz-Algorithm=AWS4-HMAC-SHA256', $url);
        $this->assertStringContainsString('X-Amz-Expires=3600', $url);
        $this->assertStringContainsString('X-Amz-SignedHeaders=host', $url);
        $this->assertStringContainsString('X-Amz-Signature=', $url);
        $this->assertStringContainsString('response-content-disposition=', $url);

        // 内联预览模式不附加 attachment Content-Disposition
        $inlinePreviewUrl = $svc->generatePresignedGetUrl('tenant_1/202612/thumb.jpg', 300);
        $this->assertStringStartsWith('https://cdn.tide.example.com/tide-assets/tenant_1/202612/thumb.jpg?', $inlinePreviewUrl);
        $this->assertStringNotContainsString('response-content-disposition=', $inlinePreviewUrl);
        $this->assertStringContainsString('X-Amz-Expires=300', $inlinePreviewUrl);
    }

    public function testAliyunOssAndTencentCosPresignedUrls(): void
    {
        $this->setEnv('S3_PRESIGNED_DOWNLOAD', 'true');
        $this->setEnv('S3_BUCKET', 'tide-prod-bucket');
        $this->setEnv('S3_ACCESS_KEY', 'LTAI5tExampleKeyId');
        $this->setEnv('S3_SECRET_KEY', 'ExampleSecretKeyForOssCos123456');

        // 阿里云 OSS
        $this->setEnv('STORAGE_DRIVER', 'aliyun_oss');
        $this->setEnv('S3_REGION', 'cn-hangzhou');
        $this->setEnv('S3_ENDPOINT', 'https://oss-cn-hangzhou.aliyuncs.com');
        $this->setEnv('S3_PUBLIC_ENDPOINT', '');

        $svc = new StorageService();
        $this->assertTrue($svc->shouldUsePresignedDownload(['storage_driver' => 'aliyun_oss']));
        $ossUrl = $svc->generatePresignedGetUrl('tenant_2/2026/12/item.png', 300, '商品图.png', 'aliyun_oss');
        $this->assertStringStartsWith('https://tide-prod-bucket.oss-cn-hangzhou.aliyuncs.com/tenant_2/2026/12/item.png?', $ossUrl);
        $this->assertStringContainsString('OSSAccessKeyId=LTAI5tExampleKeyId', $ossUrl);
        $this->assertStringContainsString('Expires=', $ossUrl);
        $this->assertStringContainsString('Signature=', $ossUrl);
        $this->assertStringContainsString('response-content-disposition=', $ossUrl);

        // 腾讯云 COS
        $this->setEnv('STORAGE_DRIVER', 'tencent_cos');
        $this->setEnv('S3_REGION', 'ap-guangzhou');
        $this->setEnv('S3_ENDPOINT', 'https://cos.ap-guangzhou.myqcloud.com');
        $this->setEnv('S3_PUBLIC_ENDPOINT', 'https://cos-cdn.tide.example.com');

        $this->assertTrue($svc->shouldUsePresignedDownload(['storage_driver' => 'tencent_cos']));
        $cosUrl = $svc->generatePresignedGetUrl('tenant_2/2026/12/video.mp4', 300, null, 'tencent_cos');
        $this->assertStringStartsWith('https://cos-cdn.tide.example.com/tenant_2/2026/12/video.mp4?', $cosUrl);
        $this->assertStringContainsString('X-Amz-Algorithm=AWS4-HMAC-SHA256', $cosUrl);
        $this->assertStringContainsString('ap-guangzhou%2Fs3%2Faws4_request', $cosUrl);
        $this->assertStringContainsString('X-Amz-Signature=', $cosUrl);
    }

    public function testBrandLogoUploadIntegratesWithStorageConfig(): void
    {
        $tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tide_logo_test_' . bin2hex(random_bytes(4));
        mkdir($tmpRoot, 0775, true);
        $tmpFile = $tmpRoot . DIRECTORY_SEPARATOR . 'sample.png';
        file_put_contents($tmpFile, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));

        $this->setEnv('STORAGE_DRIVER', 'local');
        $this->setEnv('STORAGE_LOCAL_ROOT', $tmpRoot);

        try {
            $svc = new StorageService();
            $res = $svc->uploadBrandLogo($tmpFile, 'image/png', 'png');
            $this->assertSame('local', $res['storage_driver']);
            $this->assertMatchesRegularExpression('#^/api/v1/brand/logo/logo_[0-9]{14}_[a-f0-9]{8}\.png$#', $res['logo_url']);
            $this->assertFileExists($tmpRoot . DIRECTORY_SEPARATOR . 'brand' . DIRECTORY_SEPARATOR . $res['filename']);
        } finally {
            @unlink($tmpFile);
            foreach (glob($tmpRoot . DIRECTORY_SEPARATOR . 'brand' . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpRoot . DIRECTORY_SEPARATOR . 'brand');
            @rmdir($tmpRoot);
        }
    }

    public function testHttpsNginxConfigHasMandatorySecurityHardening(): void
    {
        $conf = (string)file_get_contents(dirname(__DIR__, 2) . '/deploy/nginx/default-https.conf');
        $this->assertStringContainsString('return 301 https://$host$request_uri;', $conf);
        $this->assertStringContainsString('listen 443 ssl http2;', $conf);
        $this->assertStringContainsString('Strict-Transport-Security', $conf);
        $this->assertStringContainsString('location ~* ^/(api/v1/)?internal/', $conf);
        $this->assertStringContainsString('location /storage/', $conf);
    }

    public function testCryptoTaggedEncryptAndDecryptAuto(): void
    {
        $enc = \app\common\Crypto::encryptTagged('sk-super-secret-value-123456');
        $this->assertStringStartsWith('enc:v1:', $enc);
        $this->assertSame('sk-super-secret-value-123456', \app\common\Crypto::decryptAuto($enc));
        $this->assertSame('legacy-plain', \app\common\Crypto::decryptAuto('legacy-plain'));
        $this->assertSame('sk-s****3456', \app\common\Crypto::maskSecret('sk-super-secret-value-123456'));
    }

    public function testFinanceReconcileAndMembershipServicesRunCleanly(): void
    {
        $app = new \think\App(dirname(__DIR__) . DIRECTORY_SEPARATOR);
        $app->initialize();

        $fin = (new \app\service\FinanceReconcileService())->generateReport();
        $this->assertArrayHasKey('revenue_summary', $fin);
        $this->assertArrayHasKey('ledger_audit', $fin);
        $this->assertTrue((bool)$fin['ledger_audit']['healthy']);

        $csv = (new \app\service\FinanceReconcileService())->exportCsv();
        $this->assertStringContainsString('服务商,模型编码,总调用数', $csv);

        $mem = (new \app\service\MembershipLifecycleService())->processExpirationsAndReminders(7);
        $this->assertArrayHasKey('reminded_count', $mem);
        $this->assertArrayHasKey('downgraded_count', $mem);

        $funnel = (new \app\service\EnterpriseLeadService())->funnelSummary();
        $this->assertArrayHasKey('conversion_rate', $funnel);
    }

    public function testP01RechargeAndMembershipRefundClawbackDowngradeAndRevenueReversal(): void
    {
        $app = new \think\App(dirname(__DIR__) . DIRECTORY_SEPARATOR);
        $app->initialize();
        $billing = new \app\service\BillingService();
        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');
        $suffix = bin2hex(random_bytes(4));

        // 创建独立测试租户与用户
        $freePlan = \think\facade\Db::name('membership_plan')->where('code', 'free')->find();
        $proPlan = \think\facade\Db::name('membership_plan')->where('code', 'pro')->find();
        $this->assertNotEmpty($freePlan);
        $this->assertNotEmpty($proPlan);

        $tenantId = (int)\think\facade\Db::name('sys_tenant')->insertGetId([
            'tenant_code'         => 'MCH_RFD_' . strtoupper($suffix),
            'name'                => '退款测试商家_' . $suffix,
            'audit_status'        => 'approved',
            'plan_id'             => (int)$freePlan['id'],
            'plan_expire_at'      => date('Y-m-d H:i:s', strtotime('+30 days')),
            'storage_quota_bytes' => (int)$freePlan['storage_quota_gb'] * 1024 * 1024 * 1024,
            'max_concurrency'     => (int)$freePlan['max_concurrency'],
            'max_members'         => (int)$freePlan['max_team_members'],
            'status'              => 1,
            'created_at'          => $now,
            'updated_at'          => $now,
        ]);
        $userId = (int)\think\facade\Db::name('sys_user')->insertGetId([
            'tenant_id'      => $tenantId,
            'username'       => 'rfd_u_' . $suffix,
            'email'          => "rfd_{$suffix}@tide-test.local",
            'password_hash'  => password_hash('TestPass!123', PASSWORD_BCRYPT),
            'nickname'       => '退款测试用户',
            'is_super_admin' => 0,
            'status'         => 1,
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);
        \think\facade\Db::name('credit_account')->insert([
            'tenant_id'         => $tenantId,
            'available_credits' => 100,
            'frozen_credits'    => 0,
            'total_recharged'   => 0,
            'total_consumed'    => 0,
            'total_gifted'      => 100,
            'version'           => 1,
            'created_at'        => $now,
            'updated_at'        => $now,
        ]);

        // 1. 充值单下单 -> 沙箱支付 -> 退款验证 credits_amount + bonus_credits 全额回退与日营收冲减
        $revBefore = (float)(\think\facade\Db::name('statistics_daily')->where('stat_date', $today)->value('recharge_revenue') ?? 0);
        $rOrder = $billing->createRechargeOrder($tenantId, $userId, 'pack_500', 'sandbox');
        $billing->confirmSandboxPayment($tenantId, (string)$rOrder['order_no']);

        $availAfterPay = (int)\think\facade\Db::name('credit_account')->where('tenant_id', $tenantId)->value('available_credits');
        $this->assertSame(650, $availAfterPay, '100 初始 + 500 基础 + 50 赠送 = 650');

        $rfdRes = $billing->refundPaidOrder((string)$rOrder['order_no'], '集成测试充值单退款', 1);
        $this->assertSame(550, (int)$rfdRes['deducted_credits']);
        $availAfterRfd = (int)\think\facade\Db::name('credit_account')->where('tenant_id', $tenantId)->value('available_credits');
        $this->assertSame(100, $availAfterRfd, '充值单退款后应精确扣回 credits_amount + bonus_credits');
        $this->assertSame('refunded', \think\facade\Db::name('recharge_order')->where('order_no', $rOrder['order_no'])->value('status'));
        $revAfterRfd = (float)(\think\facade\Db::name('statistics_daily')->where('stat_date', $today)->value('recharge_revenue') ?? 0);
        $this->assertEqualsWithDelta($revBefore, $revAfterRfd, 0.01, '日营收应精确冲减');

        // 2. 会员单下单 -> 沙箱支付 -> 退款验证套餐降级回免费版 + 赠送积分回退
        $mOrder = $billing->createMembershipOrder($tenantId, $userId, (int)$proPlan['id'], 'monthly', 'sandbox');
        $billing->confirmSandboxPayment($tenantId, (string)$mOrder['order_no']);
        $this->assertSame((int)$proPlan['id'], (int)\think\facade\Db::name('sys_tenant')->where('id', $tenantId)->value('plan_id'));
        $granted = (int)\think\facade\Db::name('membership_order')->where('order_no', $mOrder['order_no'])->value('credits_granted');
        $this->assertSame(100 + $granted, (int)\think\facade\Db::name('credit_account')->where('tenant_id', $tenantId)->value('available_credits'));

        $mRfd = $billing->refundPaidOrder((string)$mOrder['order_no'], '集成测试会员单退款', 1);
        $this->assertTrue((bool)$mRfd['plan_downgraded']);
        $this->assertSame($granted, (int)$mRfd['deducted_credits']);
        $this->assertSame((int)$freePlan['id'], (int)\think\facade\Db::name('sys_tenant')->where('id', $tenantId)->value('plan_id'));
        $this->assertSame(100, (int)\think\facade\Db::name('credit_account')->where('tenant_id', $tenantId)->value('available_credits'));
    }

    public function testP02AndP03AlipayWechatCallbacksAndStripeRefundGuard(): void
    {
        $app = new \think\App(dirname(__DIR__) . DIRECTORY_SEPARATOR);
        $app->initialize();
        $billing = new \app\service\BillingService();
        $now = date('Y-m-d H:i:s');
        $suffix = bin2hex(random_bytes(4));

        // 1. 验证路由表已注册支付宝与微信独立回调路由
        $routesPhp = (string)file_get_contents(dirname(__DIR__) . '/route/app.php');
        $this->assertStringContainsString("Route::post('payment/callback/alipay'", $routesPhp);
        $this->assertStringContainsString("Route::post('payment/callback/wechat'", $routesPhp);

        // 2. 验证 Stripe 订单退款绝不落入 SBX_RFD_* 假成功
        $stripeOrderNo = 'RORD_STR_' . strtoupper($suffix);
        $stripePayNo = 'PAY_STR_' . strtoupper($suffix);
        \think\facade\Db::name('payment_transaction')->insert([
            'payment_no'       => $stripePayNo,
            'order_type'       => 'recharge',
            'order_no'         => $stripeOrderNo,
            'tenant_id'        => 1,
            'channel'          => 'stripe',
            'channel_trade_no' => 'pi_test_' . $suffix,
            'amount'           => 49.00,
            'status'           => 'succeeded',
            'paid_at'          => $now,
            'created_at'       => $now,
            'updated_at'       => $now,
        ]);

        $prevStripeKey = getenv('STRIPE_SECRET_KEY');
        putenv('STRIPE_SECRET_KEY=');
        try {
            $threw = false;
            try {
                $billing->refundPaidOrder($stripeOrderNo, '测试 Stripe 拦截', 1);
            } catch (\app\common\BizException $e) {
                $threw = true;
                $this->assertSame(42248, $e->getBizCode());
            }
            $this->assertTrue($threw, '未配置 Stripe 密钥时必须显式拒绝退款，禁止返回假成功');
            $this->assertSame('succeeded', \think\facade\Db::name('payment_transaction')->where('order_no', $stripeOrderNo)->value('status'));
        } finally {
            putenv($prevStripeKey === false ? 'STRIPE_SECRET_KEY' : "STRIPE_SECRET_KEY={$prevStripeKey}");
            \think\facade\Db::name('payment_transaction')->where('order_no', $stripeOrderNo)->delete();
        }
    }

    public function testAllPlanModelCombinationsMaintainAtLeast35PercentGrossMargin(): void
    {
        $audit = \app\service\CommercialPricing::auditPlanModelMargins(0.35);
        $this->assertGreaterThan(0, $audit['checked_combinations'], '应至少校验一组付费套餐×真实模型组合');
        $this->assertSame(0, $audit['violation_count'], '存在毛利率低于 35% 的套餐×模型组合: ' . json_encode($audit['violations'], JSON_UNESCAPED_UNICODE));
        $this->assertTrue($audit['healthy']);
        $this->assertGreaterThanOrEqual(0.35, $audit['min_observed_margin']);
    }

    public function testViolatingImageBlockedWithZeroCreditDeduction(): void
    {
        $tmpFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tide_nsfw_test_' . bin2hex(random_bytes(4)) . '.png';
        $im = imagecreatetruecolor(32, 32);
        imagepng($im, $tmpFile);
        imagedestroy($im);

        $beforeAcct = \think\facade\Db::name('credit_account')->where('tenant_id', 1)->find();
        $beforeAvail = (int)$beforeAcct['available_credits'];
        $beforeFrozen = (int)$beforeAcct['frozen_credits'];

        try {
            // 1. 上传违规命名/元数据图片：必须被拦截，且不入库、不扣费
            $storage = new \app\service\StorageService();
            $blockedUpload = false;
            try {
                $storage->uploadImage(1, 1, $tmpFile, 'high_res_porn_nsfw_sample.png', 'product');
            } catch (\app\common\BizException $e) {
                $blockedUpload = true;
                $this->assertSame(42291, $e->getBizCode());
            }
            $this->assertTrue($blockedUpload, '违规图片上传必须被 42291 拦截');

            // 2. 提交含违规标记参考图的生成任务：必须在冻结积分前拦截（零扣费）
            $now = date('Y-m-d H:i:s');
            $badAssetId = (int)\think\facade\Db::name('asset_file')->insertGetId([
                'file_no'        => 'AST_BAD_' . bin2hex(random_bytes(4)),
                'tenant_id'      => 1,
                'user_id'        => 1,
                'category'       => 'product',
                'original_name'  => 'safe_name.png',
                'storage_driver' => 'local',
                'storage_key'    => 'tenant_1/nonexistent_bad.png',
                'file_url'       => '/storage/tenant_1/nonexistent_bad.png',
                'mime_type'      => 'image/png',
                'extension'      => 'png',
                'file_size'      => 128,
                'is_violation'   => 1,
                'status'         => 1,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);

            try {
                $taskSvc = new \app\service\TaskQueueService();
                $blockedTask = false;
                try {
                    $taskSvc->createGenerationTask(1, 1, 'image_gen', [
                        'prompt'          => '干净的咖啡杯电商主图',
                        'input_asset_ids' => [$badAssetId],
                    ]);
                } catch (\app\common\BizException $e) {
                    $blockedTask = true;
                    $this->assertSame(42291, $e->getBizCode());
                }
                $this->assertTrue($blockedTask, '引用违规参考图的任务必须在冻结积分前拦截');

                $afterAcct = \think\facade\Db::name('credit_account')->where('tenant_id', 1)->find();
                $this->assertSame($beforeAvail, (int)$afterAcct['available_credits'], '拦截违规图片后可用积分不得减少');
                $this->assertSame($beforeFrozen, (int)$afterAcct['frozen_credits'], '拦截违规图片后冻结积分不得增加');
            } finally {
                \think\facade\Db::name('asset_file')->where('id', $badAssetId)->delete();
            }
        } finally {
            @unlink($tmpFile);
            \think\facade\Db::name('content_safety_audit')->where('content_excerpt', 'high_res_porn_nsfw_sample.png')->delete();
        }
    }

    public function testCloudStorageGcAndPendingOrderReconcileAndLedgerHealthy(): void
    {
        $storage = new \app\service\StorageService();
        $oldDate = date('Y-m-d H:i:s', time() - 45 * 86400);
        $localKey = 'tenant_1/gc_test_' . bin2hex(random_bytes(4)) . '.png';
        $absLocal = $storage->getAbsolutePath($localKey);
        if (!is_dir(dirname($absLocal))) {
            mkdir(dirname($absLocal), 0775, true);
        }
        file_put_contents($absLocal, str_repeat('A', 256));

        $localId = (int)\think\facade\Db::name('asset_file')->insertGetId([
            'file_no'        => 'AST_GCL_' . bin2hex(random_bytes(4)),
            'tenant_id'      => 1,
            'user_id'        => 1,
            'category'       => 'upload',
            'original_name'  => 'gc_local.png',
            'storage_driver' => 'local',
            'storage_key'    => $localKey,
            'file_url'       => '/storage/' . $localKey,
            'mime_type'      => 'image/png',
            'extension'      => 'png',
            'file_size'      => 256,
            'status'         => 1,
            'deleted_at'     => $oldDate,
            'created_at'     => $oldDate,
            'updated_at'     => $oldDate,
        ]);

        // 模拟未配置云密钥的 OSS 过期记录：GC 应安全记录失败而不是误删数据库索引造成孤儿文件
        $ossId = (int)\think\facade\Db::name('asset_file')->insertGetId([
            'file_no'        => 'AST_GCO_' . bin2hex(random_bytes(4)),
            'tenant_id'      => 1,
            'user_id'        => 1,
            'category'       => 'upload',
            'original_name'  => 'gc_oss.png',
            'storage_driver' => 'aliyun_oss',
            'storage_key'    => 'tenant_1/gc_oss_missing_creds.png',
            'file_url'       => 'https://example-bucket.oss-cn-hangzhou.aliyuncs.com/tenant_1/gc_oss_missing_creds.png',
            'mime_type'      => 'image/png',
            'extension'      => 'png',
            'file_size'      => 512,
            'status'         => 1,
            'deleted_at'     => $oldDate,
            'created_at'     => $oldDate,
            'updated_at'     => $oldDate,
        ]);

        $origTenantUsed = (int)\think\facade\Db::name('sys_tenant')->where('id', 1)->value('storage_used_bytes');
        $baselineUsed = max($origTenantUsed, 4096);
        if ($baselineUsed !== $origTenantUsed) {
            \think\facade\Db::name('sys_tenant')->where('id', 1)->update(['storage_used_bytes' => $baselineUsed]);
        }

        try {
            $gcRes = $storage->purgeExpiredDeletedAssets(30, 100, false);
            $this->assertGreaterThanOrEqual(1, $gcRes['purged_assets']);
            $this->assertGreaterThanOrEqual(256, $gcRes['reclaimed_bytes']);
            $this->assertFileDoesNotExist($absLocal, '过期本地文件应已被物理删除');
            $this->assertNull(\think\facade\Db::name('asset_file')->where('id', $localId)->find());
            // GC 清理已软删除资产不得对 sys_tenant.storage_used_bytes 二次扣减（软删除时已扣减）
            $usedAfterGc = (int)\think\facade\Db::name('sys_tenant')->where('id', 1)->value('storage_used_bytes');
            $this->assertSame($baselineUsed, $usedAfterGc, 'GC 清理已软删除资产不应二次扣减租户存储用量');
            // OSS 未配置凭证时不应误删 DB 记录，防止云端残留孤儿对象
            $this->assertGreaterThanOrEqual(1, $gcRes['failed_count']);
            $this->assertNotNull(\think\facade\Db::name('asset_file')->where('id', $ossId)->find());
        } finally {
            @unlink($absLocal);
            \think\facade\Db::name('asset_file')->whereIn('id', [$localId, $ossId])->delete();
            if ($baselineUsed !== $origTenantUsed) {
                \think\facade\Db::name('sys_tenant')->where('id', 1)->update(['storage_used_bytes' => $origTenantUsed]);
            }
        }

        // 验证 pending 订单自动补单任务与全平台积分账本一致性
        $billing = new \app\service\BillingService();
        $reconcileRes = $billing->reconcilePendingOrders(60, 48, 50);
        $this->assertArrayHasKey('checked', $reconcileRes);
        $this->assertArrayHasKey('settled', $reconcileRes);

        $finance = (new \app\service\FinanceReconcileService())->generateReport();
        $this->assertTrue((bool)($finance['ledger_audit']['healthy'] ?? false), '全平台积分账本必须无漂移');
    }

    public function testModerationWebhookSsrfGuardAndRefundRefundingLock(): void
    {
        // 1. 自定义审核 Webhook 必须拒绝非 HTTPS 与私网/回环/元数据 IP（防 SSRF）
        $badUrls = [
            'http://example.com/moderate',
            'https://localhost/moderate',
            'https://127.0.0.1/moderate',
            'https://10.0.0.8/moderate',
            'https://169.254.169.254/latest/meta-data/',
        ];
        foreach ($badUrls as $u) {
            $blocked = false;
            try {
                \app\service\ContentSafetyService::assertSafeModerationEndpoint($u);
            } catch (\app\common\BizException $e) {
                $blocked = true;
                $this->assertContains($e->getBizCode(), [42292, 42293]);
            }
            $this->assertTrue($blocked, "SSRF 防护未拦截危险地址: {$u}");
        }

        // 2. 订单已处于 refunding 时并发重复退款必须被 40972 拒绝
        $suffix = bin2hex(random_bytes(4));
        $orderNo = 'ORD_LOCK_' . $suffix;
        $now = date('Y-m-d H:i:s');
        \think\facade\Db::name('payment_transaction')->insert([
            'payment_no' => 'PAY_LOCK_' . $suffix,
            'order_type' => 'recharge',
            'order_no'   => $orderNo,
            'tenant_id'  => 1,
            'channel'    => 'sandbox',
            'amount'     => 49.00,
            'status'     => 'refunding',
            'paid_at'    => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        try {
            $lockedRejected = false;
            try {
                (new \app\service\BillingService())->refundPaidOrder($orderNo, '并发双退测试', 1);
            } catch (\app\common\BizException $e) {
                $lockedRejected = true;
                $this->assertSame(40972, $e->getBizCode());
            }
            $this->assertTrue($lockedRejected, 'refunding 状态必须拒绝并发重复退款');
        } finally {
            \think\facade\Db::name('payment_transaction')->where('order_no', $orderNo)->delete();
        }
    }

    public function testDetailPageMasterZipAndReplaceResultAssetAndBoundary(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD extension not enabled');
        }
        $storage = new \app\service\StorageService();
        $svc = new \app\service\TaskQueueService();
        $suffix = bin2hex(random_bytes(4));
        $taskNo = 'TSK_DTL_' . $suffix;
        $now = date('Y-m-d H:i:s');
        $modelId = (int)\think\facade\Db::name('ai_model')->where('model_type', 'image_gen')->value('id');

        $makePng = static function (string $absPath, int $r, int $g, int $b): void {
            if (!is_dir(dirname($absPath))) {
                mkdir(dirname($absPath), 0775, true);
            }
            $im = imagecreatetruecolor(750, 1000);
            $col = imagecolorallocate($im, $r, $g, $b);
            imagefill($im, 0, 0, $col);
            imagepng($im, $absPath, 6);
            imagedestroy($im);
        };

        $k1 = "tenant_1/test_dtl/{$taskNo}_s1.png";
        $k2 = "tenant_1/test_dtl/{$taskNo}_s2.png";
        $k3 = "tenant_1/test_dtl/{$taskNo}_s1_edited.png";
        $kBad = "tenant_1/test_dtl/{$taskNo}_corrupt.png";
        $kWrongSize = "tenant_1/test_dtl/{$taskNo}_wrong_size.png";
        $zipPath = '';
        $zipPath2 = '';
        $taskId = 0;
        $createdAssetIds = [];
        try {
            $makePng($storage->getAbsolutePath($k1), 220, 60, 60);
            $makePng($storage->getAbsolutePath($k2), 60, 180, 75);
            $makePng($storage->getAbsolutePath($k3), 60, 100, 220);
            file_put_contents($storage->getAbsolutePath($kBad), 'NOT_A_VALID_PNG_BINARY');
            $wrongIm = imagecreatetruecolor(1067, 1280);
            $wrongCol = imagecolorallocate($wrongIm, 120, 140, 160);
            imagefill($wrongIm, 0, 0, $wrongCol);
            imagepng($wrongIm, $storage->getAbsolutePath($kWrongSize), 6);
            imagedestroy($wrongIm);

            $a1 = $storage->registerGeneratedFile(1, 1, $k1, 'slice1.png', 'detail_page', $taskNo, null, null, 750, 1000, 'image/png');
            $a2 = $storage->registerGeneratedFile(1, 1, $k2, 'slice2.png', 'detail_page', $taskNo, null, null, 750, 1000, 'image/png');
            $a3 = $storage->registerGeneratedFile(1, 1, $k3, 'slice1_edited.png', 'detail_page', $taskNo, null, null, 750, 1000, 'image/png');
            $aBad = $storage->registerGeneratedFile(1, 1, $kBad, 'corrupt.png', 'detail_page', $taskNo, null, null, 750, 1000, 'image/png');
            $aWrongSize = $storage->registerGeneratedFile(1, 1, $kWrongSize, 'wrong_size.png', 'detail_page', $taskNo, null, null, 1067, 1280, 'image/png');
            $createdAssetIds = [(int)$a1['id'], (int)$a2['id'], (int)$a3['id'], (int)$aBad['id'], (int)$aWrongSize['id']];

            $taskId = (int)\think\facade\Db::name('ai_generation_task')->insertGetId([
                'task_no'         => $taskNo,
                'idempotency_key' => 'test_detail_' . $suffix,
                'tenant_id'       => 1,
                'user_id'         => 1,
                'task_type'       => 'detail_page',
                'title'           => '详情长图测试',
                'model_id'        => $modelId ?: 1,
                'model_code'      => 'verification-sandbox-image',
                'prompt'          => '详情测试',
                'params_json'     => json_encode(['width' => 750, 'section_height' => 1000], JSON_UNESCAPED_UNICODE),
                'total_count'     => 2,
                'completed_count' => 2,
                'progress'        => 100,
                'status'          => 'succeeded',
                'created_at'      => $now,
                'updated_at'      => $now,
            ]);
            $sub1 = (int)\think\facade\Db::name('ai_generation_subtask')->insertGetId([
                'task_id' => $taskId, 'task_no' => $taskNo, 'tenant_id' => 1, 'subtask_no' => $taskNo . '_S1', 'seq_index' => 0,
                'slot_type' => 'detail_section', 'slot_label' => '首屏', 'prompt' => 'p1', 'status' => 'succeeded',
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $sub2 = (int)\think\facade\Db::name('ai_generation_subtask')->insertGetId([
                'task_id' => $taskId, 'task_no' => $taskNo, 'tenant_id' => 1, 'subtask_no' => $taskNo . '_S2', 'seq_index' => 1,
                'slot_type' => 'detail_section', 'slot_label' => '卖点', 'prompt' => 'p2', 'status' => 'succeeded',
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $res1 = (int)\think\facade\Db::name('ai_generation_result')->insertGetId([
                'task_id' => $taskId, 'subtask_id' => $sub1, 'tenant_id' => 1, 'user_id' => 1,
                'asset_file_id' => (int)$a1['id'], 'result_type' => 'image', 'slot_type' => 'detail_section',
                'slot_label' => '首屏', 'file_url' => $a1['file_url'], 'width' => 750, 'height' => 1000,
                'mime_type' => 'image/png', 'file_size' => (int)$a1['file_size'], 'created_at' => $now,
            ]);
            \think\facade\Db::name('ai_generation_result')->insertGetId([
                'task_id' => $taskId, 'subtask_id' => $sub2, 'tenant_id' => 1, 'user_id' => 1,
                'asset_file_id' => (int)$a2['id'], 'result_type' => 'image', 'slot_type' => 'detail_section',
                'slot_label' => '卖点', 'file_url' => $a2['file_url'], 'width' => 750, 'height' => 1000,
                'mime_type' => 'image/png', 'file_size' => (int)$a2['file_size'], 'created_at' => $now,
            ]);

            // 1. 替换结果资产触发母版无损 PNG 合成（真实 MySQL + linked_task_no 查询）
            $detail1 = $svc->replaceResultAsset(1, $taskNo, $res1, (int)$a1['id']);
            $this->assertNotEmpty($detail1['detail_master']['asset_file_id']);
            $this->assertSame(750, (int)$detail1['detail_master']['width']);
            $this->assertSame(2000, (int)$detail1['detail_master']['height']);
            $createdAssetIds[] = (int)$detail1['detail_master']['asset_file_id'];

            // 2. 真实打包 ZIP 并验证 manifest.json 含母版 PNG 与每屏 sha256
            $zipPath = $svc->createResultsZip(1, $taskNo, false);
            $this->assertFileExists($zipPath);
            $za = new \ZipArchive();
            $this->assertTrue($za->open($zipPath) === true);
            $manifestRaw = $za->getFromName('manifest.json');
            $za->close();
            $manifest = json_decode((string)$manifestRaw, true);
            $this->assertSame(2, (int)$manifest['packed_count']);
            $this->assertSame(0, (int)$manifest['missing_count']);
            $this->assertNotEmpty($manifest['detail_master']['sha256']);
            $this->assertStringEndsWith('.png', (string)$manifest['detail_master']['filename']);
            $this->assertNotEmpty($manifest['files'][0]['sha256']);
            $firstMasterSha = (string)$manifest['detail_master']['sha256'];

            // 3. 模拟编辑第 1 屏并回写，验证母版重合成后 sha256 发生变化
            $detail2 = $svc->replaceResultAsset(1, $taskNo, $res1, (int)$a3['id']);
            $createdAssetIds[] = (int)$detail2['detail_master']['asset_file_id'];
            $zipPath2 = $svc->createResultsZip(1, $taskNo, false);
            $za2 = new \ZipArchive();
            $this->assertTrue($za2->open($zipPath2) === true);
            $manifest2 = json_decode((string)$za2->getFromName('manifest.json'), true);
            $za2->close();
            $this->assertNotSame($firstMasterSha, (string)$manifest2['detail_master']['sha256']);

            // 4. 负向断言：损坏图片拒绝替换（42242），异尺寸图片拒绝替换（42243），跨租户拒绝替换（40410）
            $corruptRejected = false;
            try {
                $svc->replaceResultAsset(1, $taskNo, $res1, (int)$aBad['id']);
            } catch (\app\common\BizException $e) {
                $corruptRejected = ($e->getBizCode() === 42242);
            }
            $this->assertTrue($corruptRejected, '不可解码的损坏图片必须被拒绝替换');

            $wrongSizeRejected = false;
            try {
                $svc->replaceResultAsset(1, $taskNo, $res1, (int)$aWrongSize['id']);
            } catch (\app\common\BizException $e) {
                $wrongSizeRejected = ($e->getBizCode() === 42243);
            }
            $this->assertTrue($wrongSizeRejected, '与单屏目标尺寸不匹配的异尺寸图片必须被 42243 拒绝替换');

            $crossTenantRejected = false;
            try {
                $svc->replaceResultAsset(999999, $taskNo, $res1, (int)$a3['id']);
            } catch (\app\common\BizException $e) {
                $crossTenantRejected = ($e->getBizCode() === 40410);
            }
            $this->assertTrue($crossTenantRejected, '跨租户必须被拒绝替换结果资产');

            // 5. 负向断言：违规素材（is_violation=1）拒绝替换（40415）
            \think\facade\Db::name('asset_file')->where('id', (int)$a1['id'])->update(['is_violation' => 1]);
            $violationRejected = false;
            try {
                $svc->replaceResultAsset(1, $taskNo, $res1, (int)$a1['id']);
            } catch (\app\common\BizException $e) {
                $violationRejected = ($e->getBizCode() === 40415);
            }
            $this->assertTrue($violationRejected, '违规素材必须被拒绝替换结果资产');
        } finally {
            if ($zipPath !== '') {
                @unlink($zipPath);
            }
            if ($zipPath2 !== '') {
                @unlink($zipPath2);
            }
            @unlink($storage->getAbsolutePath($k1));
            @unlink($storage->getAbsolutePath($k2));
            @unlink($storage->getAbsolutePath($k3));
            @unlink($storage->getAbsolutePath($kBad));
            @unlink($storage->getAbsolutePath($kWrongSize));
            if ($taskId > 0) {
                \think\facade\Db::name('ai_generation_result')->where('task_id', $taskId)->delete();
                \think\facade\Db::name('ai_generation_subtask')->where('task_id', $taskId)->delete();
                \think\facade\Db::name('ai_generation_task')->where('id', $taskId)->delete();
            }
            if (!empty($createdAssetIds)) {
                $uniqueIds = array_values(array_unique($createdAssetIds));
                $keys = \think\facade\Db::name('asset_file')->whereIn('id', $uniqueIds)->column('storage_key');
                foreach ($keys as $sk) {
                    if (is_string($sk) && $sk !== '') {
                        @unlink($storage->getAbsolutePath($sk));
                    }
                }
                \think\facade\Db::name('asset_file')->whereIn('id', $uniqueIds)->delete();
            }
        }
    }

    public function testDetailPageSixScreenPixelIdentityAndZipOffsets(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD extension not enabled');
        }
        $storage = new \app\service\StorageService();
        $svc = new \app\service\TaskQueueService();
        $suffix = bin2hex(random_bytes(4));
        $taskNo = 'TSK_DTL6_' . $suffix;
        $now = date('Y-m-d H:i:s');
        $modelId = (int)\think\facade\Db::name('ai_model')->where('model_type', 'image_gen')->value('id');

        $palette = [
            [220, 40, 40],
            [40, 190, 60],
            [40, 90, 220],
            [230, 180, 30],
            [170, 50, 200],
            [30, 190, 200],
        ];
        $sliceKeys = [];
        $createdAssetIds = [];
        $zipPath = '';
        $taskId = 0;

        try {
            $assets = [];
            foreach ($palette as $idx => [$r, $g, $b]) {
                $key = "tenant_1/test_dtl6/{$taskNo}_s" . ($idx + 1) . '.png';
                $abs = $storage->getAbsolutePath($key);
                if (!is_dir(dirname($abs))) {
                    mkdir(dirname($abs), 0775, true);
                }
                $im = imagecreatetruecolor(750, 1000);
                $col = imagecolorallocate($im, $r, $g, $b);
                imagefill($im, 0, 0, $col);
                imagepng($im, $abs, 6);
                imagedestroy($im);

                $sliceKeys[] = $key;
                $asset = $storage->registerGeneratedFile(1, 1, $key, 'screen_' . ($idx + 1) . '.png', 'detail_page', $taskNo, null, null, 750, 1000, 'image/png');
                $assets[] = $asset;
                $createdAssetIds[] = (int)$asset['id'];
            }

            $taskId = (int)\think\facade\Db::name('ai_generation_task')->insertGetId([
                'task_no'         => $taskNo,
                'idempotency_key' => 'test_detail6_' . $suffix,
                'tenant_id'       => 1,
                'user_id'         => 1,
                'task_type'       => 'detail_page',
                'title'           => '六屏详情长图无损校验',
                'model_id'        => $modelId ?: 1,
                'model_code'      => 'verification-sandbox-image',
                'prompt'          => '六屏详情测试',
                'params_json'     => json_encode(['width' => 750, 'section_height' => 1000], JSON_UNESCAPED_UNICODE),
                'total_count'     => 6,
                'completed_count' => 6,
                'progress'        => 100,
                'status'          => 'succeeded',
                'created_at'      => $now,
                'updated_at'      => $now,
            ]);

            $resIds = [];
            foreach ($assets as $idx => $asset) {
                $subId = (int)\think\facade\Db::name('ai_generation_subtask')->insertGetId([
                    'task_id' => $taskId, 'task_no' => $taskNo, 'tenant_id' => 1,
                    'subtask_no' => $taskNo . '_S' . ($idx + 1), 'seq_index' => $idx,
                    'slot_type' => 'detail_section', 'slot_label' => '第' . ($idx + 1) . '屏',
                    'prompt' => 'p' . ($idx + 1), 'status' => 'succeeded',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $resIds[] = (int)\think\facade\Db::name('ai_generation_result')->insertGetId([
                    'task_id' => $taskId, 'subtask_id' => $subId, 'tenant_id' => 1, 'user_id' => 1,
                    'asset_file_id' => (int)$asset['id'], 'result_type' => 'image', 'slot_type' => 'detail_section',
                    'slot_label' => '第' . ($idx + 1) . '屏', 'file_url' => $asset['file_url'],
                    'width' => 750, 'height' => 1000, 'mime_type' => 'image/png',
                    'file_size' => (int)$asset['file_size'], 'created_at' => $now,
                ]);
            }

            // 合成 750×6000 无损 PNG 母版
            $detail = $svc->replaceResultAsset(1, $taskNo, $resIds[0], (int)$assets[0]['id']);
            $this->assertNotEmpty($detail['detail_master']['asset_file_id']);
            $this->assertSame(750, (int)$detail['detail_master']['width']);
            $this->assertSame(6000, (int)$detail['detail_master']['height']);
            $this->assertSame(6, (int)$detail['detail_master']['slice_count']);
            $createdAssetIds[] = (int)$detail['detail_master']['asset_file_id'];

            // 打包 ZIP 并校验 manifest.json 的 6 屏 y_offset 与唯一 sha256
            $zipPath = $svc->createResultsZip(1, $taskNo, false);
            $this->assertFileExists($zipPath);
            $za = new \ZipArchive();
            $this->assertTrue($za->open($zipPath) === true);
            $manifest = json_decode((string)$za->getFromName('manifest.json'), true);
            $masterFilename = (string)($manifest['detail_master']['filename'] ?? '');
            $masterBinary = $masterFilename !== '' ? $za->getFromName($masterFilename) : false;
            $za->close();

            $this->assertSame(6, (int)$manifest['packed_count']);
            $this->assertSame(0, (int)$manifest['missing_count']);
            $this->assertSame(750, (int)$manifest['detail_master']['width']);
            $this->assertSame(6000, (int)$manifest['detail_master']['height']);
            $this->assertNotFalse($masterBinary, 'ZIP 必须包含完整详情长图母版文件');

            $expectedOffsets = [0, 1000, 2000, 3000, 4000, 5000];
            $actualOffsets = [];
            $sliceShas = [];
            foreach ($manifest['files'] as $f) {
                $actualOffsets[] = (int)$f['y_offset'];
                $this->assertNotEmpty($f['sha256']);
                $sliceShas[] = (string)$f['sha256'];
            }
            $this->assertSame($expectedOffsets, $actualOffsets, '每屏 y_offset 必须依次为 0, 1000, 2000, 3000, 4000, 5000');
            $this->assertCount(6, array_unique($sliceShas), '6 屏 sha256 必须互不相同');

            // 用 GD 解码母版并逐屏校验每个 1000px 色带像素与对应原图完全一致
            $masterIm = @imagecreatefromstring((string)$masterBinary);
            $this->assertNotFalse($masterIm, '母版 PNG 必须可正常解码');
            try {
                $this->assertSame(750, imagesx($masterIm));
                $this->assertSame(6000, imagesy($masterIm));
                $samplePoints = [[0, 0], [375, 500], [749, 999]];
                foreach ($palette as $idx => [$er, $eg, $eb]) {
                    $origIm = @imagecreatefromstring((string)file_get_contents($storage->getAbsolutePath($sliceKeys[$idx])));
                    $this->assertNotFalse($origIm);
                    try {
                        $bandTop = $idx * 1000;
                        foreach ($samplePoints as [$sx, $sy]) {
                            $mRgb = imagecolorat($masterIm, $sx, $bandTop + $sy);
                            $oRgb = imagecolorat($origIm, $sx, $sy);
                            $this->assertSame($oRgb, $mRgb, "第 " . ($idx + 1) . " 屏坐标 ({$sx},{$sy}) 母版像素与原图不一致");
                            $mr = ($mRgb >> 16) & 0xFF;
                            $mg = ($mRgb >> 8) & 0xFF;
                            $mb = $mRgb & 0xFF;
                            $this->assertSame([$er, $eg, $eb], [$mr, $mg, $mb], "第 " . ($idx + 1) . " 屏色带 RGB 校验失败");
                        }
                    } finally {
                        imagedestroy($origIm);
                    }
                }
            } finally {
                imagedestroy($masterIm);
            }
        } finally {
            if ($zipPath !== '') {
                @unlink($zipPath);
            }
            foreach ($sliceKeys as $sk) {
                @unlink($storage->getAbsolutePath($sk));
            }
            if ($taskId > 0) {
                \think\facade\Db::name('ai_generation_result')->where('task_id', $taskId)->delete();
                \think\facade\Db::name('ai_generation_subtask')->where('task_id', $taskId)->delete();
                \think\facade\Db::name('ai_generation_task')->where('id', $taskId)->delete();
            }
            if (!empty($createdAssetIds)) {
                $uniqueIds = array_values(array_unique($createdAssetIds));
                $keys = \think\facade\Db::name('asset_file')->whereIn('id', $uniqueIds)->column('storage_key');
                foreach ($keys as $sk) {
                    if (is_string($sk) && $sk !== '') {
                        @unlink($storage->getAbsolutePath($sk));
                    }
                }
                \think\facade\Db::name('asset_file')->whereIn('id', $uniqueIds)->delete();
            }
        }
    }
}
