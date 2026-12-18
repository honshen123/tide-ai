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
}
