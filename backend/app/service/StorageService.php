<?php
declare(strict_types=1);

namespace app\service;

use app\common\BizException;
use app\common\EnvLoader;
use app\common\IdGenerator;
use GuzzleHttp\Client;
use think\facade\Db;
use Throwable;

class StorageService
{
    private const ALLOWED_MIMES = [
        'image/png'  => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
    ];

    private const MAX_FILE_BYTES = 31457280; // 30MB

    public function getLocalRoot(): string
    {
        $root = EnvLoader::get('STORAGE_LOCAL_ROOT', dirname(__DIR__, 2) . '/storage/uploads');
        $root = rtrim(str_replace('\\', '/', $root), '/');
        if (!is_dir($root)) {
            mkdir($root, 0775, true);
        }
        return $root;
    }

    public function getPublicBaseUrl(): string
    {
        return rtrim((string)EnvLoader::get('STORAGE_PUBLIC_BASE_URL', 'http://127.0.0.1:8000/storage'), '/');
    }

    /**
     * 安全上传图片：严格校验 MIME 魔数、文件大小(<=30MB)、租户空间配额，并生成缩略图与压缩预览图
     */
    public function uploadImage(
        int $tenantId,
        int $userId,
        string $tmpPath,
        string $originalName,
        string $category = 'upload',
        ?int $folderId = null,
        ?string $linkedTaskNo = null
    ): array {
        if (!is_file($tmpPath)) {
            throw new BizException('上传文件不存在', 42220, 422);
        }
        $fileSize = (int)filesize($tmpPath);
        if ($fileSize <= 0) {
            throw new BizException('上传文件为空', 42221, 422);
        }

        $maxMb = (int)(Db::name('system_config')->where('config_key', 'max_upload_mb')->value('config_value') ?: 30);
        $maxBytes = min(self::MAX_FILE_BYTES, $maxMb * 1024 * 1024);
        if ($fileSize > $maxBytes) {
            throw new BizException("单张图片大小不能超过 {$maxMb}MB", 41300, 413);
        }

        // 真实内容 MIME 检测（防伪造扩展名）
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $realMime = $finfo ? (string)finfo_file($finfo, $tmpPath) : '';
        if ($finfo) {
            finfo_close($finfo);
        }
        if (!isset(self::ALLOWED_MIMES[$realMime])) {
            throw new BizException('仅支持 PNG、JPG、JPEG、WEBP 格式的真实图片文件', 42222, 422);
        }

        $imgInfo = @getimagesize($tmpPath);
        if ($imgInfo === false) {
            throw new BizException('图片内容损坏或无法解析', 42223, 422);
        }
        $width = (int)$imgInfo[0];
        $height = (int)$imgInfo[1];

        // 检查租户存储配额
        $tenant = Db::name('sys_tenant')->where('id', $tenantId)->find();
        if ($tenant && ((int)$tenant['storage_used_bytes'] + $fileSize) > (int)$tenant['storage_quota_bytes']) {
            throw new BizException('租户资产库存储空间不足，请清理素材或升级套餐', 40320, 403);
        }

        $ext = self::ALLOWED_MIMES[$realMime];
        $sha256 = hash_file('sha256', $tmpPath) ?: '';
        $fileNo = IdGenerator::generate('AST');
        $datePrefix = date('Y/m/d');
        $baseDir = "tenant_{$tenantId}/{$datePrefix}";
        $origKey = "{$baseDir}/{$fileNo}.{$ext}";
        $previewKey = "{$baseDir}/{$fileNo}_preview.jpg";
        $thumbKey = "{$baseDir}/{$fileNo}_thumb.jpg";

        $driver = EnvLoader::get('STORAGE_DRIVER', 'local');
        $localRoot = $this->getLocalRoot();
        $absOrig = "{$localRoot}/{$origKey}";
        $absPreview = "{$localRoot}/{$previewKey}";
        $absThumb = "{$localRoot}/{$thumbKey}";

        if (!is_dir(dirname($absOrig))) {
            mkdir(dirname($absOrig), 0775, true);
        }

        if (!@copy($tmpPath, $absOrig)) {
            throw new BizException('保存文件失败', 50020, 500);
        }

        // 生成压缩预览图(最大边1280)和缩略图(最大边360)
        $hasPreview = $this->createResizedJpeg($absOrig, $realMime, $absPreview, 1280, 84);
        $hasThumb = $this->createResizedJpeg($absOrig, $realMime, $absThumb, 360, 80);

        $publicBase = $this->getPublicBaseUrl();
        $fileUrl = "{$publicBase}/{$origKey}";
        $previewUrl = $hasPreview ? "{$publicBase}/{$previewKey}" : $fileUrl;
        $thumbUrl = $hasThumb ? "{$publicBase}/{$thumbKey}" : $fileUrl;

        // 若配置了 S3 / MinIO 则同步上传到对象存储
        if ($driver === 's3') {
            $s3Url = $this->uploadToS3($origKey, file_get_contents($absOrig), $realMime);
            if ($s3Url !== '') {
                $fileUrl = $s3Url;
                if ($hasPreview) {
                    $previewUrl = $this->uploadToS3($previewKey, file_get_contents($absPreview), 'image/jpeg') ?: $fileUrl;
                }
                if ($hasThumb) {
                    $thumbUrl = $this->uploadToS3($thumbKey, file_get_contents($absThumb), 'image/jpeg') ?: $fileUrl;
                }
            }
        }

        $safeName = preg_replace('/[^\p{L}\p{N}\._\-\s]/u', '_', basename($originalName)) ?: "{$fileNo}.{$ext}";
        $validCategories = ['product', 'scene', 'character', 'generated', 'detail_page', 'sku', 'video', 'upload'];
        if (!in_array($category, $validCategories, true)) {
            $category = 'upload';
        }

        $id = (int)Db::name('asset_file')->insertGetId([
            'file_no'        => $fileNo,
            'tenant_id'      => $tenantId,
            'user_id'        => $userId,
            'folder_id'      => $folderId,
            'category'       => $category,
            'original_name'  => mb_substr($safeName, 0, 255),
            'storage_driver' => $driver,
            'storage_key'    => $origKey,
            'preview_key'    => $hasPreview ? $previewKey : null,
            'thumbnail_key'  => $hasThumb ? $thumbKey : null,
            'file_url'       => $fileUrl,
            'preview_url'    => $previewUrl,
            'thumbnail_url'  => $thumbUrl,
            'mime_type'      => $realMime,
            'extension'      => $ext,
            'file_size'      => $fileSize,
            'width'          => $width,
            'height'         => $height,
            'sha256_hash'    => $sha256,
            'linked_task_no' => $linkedTaskNo,
            'status'         => 1,
            'created_at'     => date('Y-m-d H:i:s'),
            'updated_at'     => date('Y-m-d H:i:s'),
        ]);

        Db::name('sys_tenant')->where('id', $tenantId)->inc('storage_used_bytes', $fileSize)->update();

        return Db::name('asset_file')->where('id', $id)->find();
    }

    /**
     * 将 Worker 已写入共享目录的生成结果登记到资产库
     */
    public function registerGeneratedFile(
        int $tenantId,
        int $userId,
        string $storageKey,
        string $originalName,
        string $category,
        string $taskNo,
        ?string $previewKey = null,
        ?string $thumbKey = null,
        int $width = 0,
        int $height = 0,
        string $mimeType = 'image/png'
    ): array {
        $localRoot = $this->getLocalRoot();
        $absPath = "{$localRoot}/" . ltrim($storageKey, '/');
        $fileSize = is_file($absPath) ? (int)filesize($absPath) : 0;
        $sha256 = is_file($absPath) ? (hash_file('sha256', $absPath) ?: '') : '';
        $ext = strtolower(pathinfo($storageKey, PATHINFO_EXTENSION)) ?: 'png';

        if (($width === 0 || $height === 0) && is_file($absPath) && str_starts_with($mimeType, 'image/')) {
            $info = @getimagesize($absPath);
            if ($info !== false) {
                $width = (int)$info[0];
                $height = (int)$info[1];
            }
        }

        // 若未预先生成缩略图则由 GD 补齐
        if (is_file($absPath) && str_starts_with($mimeType, 'image/')) {
            if ($previewKey === null) {
                $pKey = preg_replace('/\.[^.]+$/', '_preview.jpg', $storageKey);
                if ($this->createResizedJpeg($absPath, $mimeType, "{$localRoot}/{$pKey}", 1280, 84)) {
                    $previewKey = $pKey;
                }
            }
            if ($thumbKey === null) {
                $tKey = preg_replace('/\.[^.]+$/', '_thumb.jpg', $storageKey);
                if ($this->createResizedJpeg($absPath, $mimeType, "{$localRoot}/{$tKey}", 360, 80)) {
                    $thumbKey = $tKey;
                }
            }
        }

        $publicBase = $this->getPublicBaseUrl();
        $fileUrl = "{$publicBase}/" . ltrim($storageKey, '/');
        $previewUrl = $previewKey ? "{$publicBase}/" . ltrim($previewKey, '/') : $fileUrl;
        $thumbUrl = $thumbKey ? "{$publicBase}/" . ltrim($thumbKey, '/') : $fileUrl;
        $fileNo = IdGenerator::generate('GEN');

        $id = (int)Db::name('asset_file')->insertGetId([
            'file_no'        => $fileNo,
            'tenant_id'      => $tenantId,
            'user_id'        => $userId,
            'category'       => $category,
            'original_name'  => mb_substr($originalName, 0, 255),
            'storage_driver' => EnvLoader::get('STORAGE_DRIVER', 'local'),
            'storage_key'    => ltrim($storageKey, '/'),
            'preview_key'    => $previewKey ? ltrim($previewKey, '/') : null,
            'thumbnail_key'  => $thumbKey ? ltrim($thumbKey, '/') : null,
            'file_url'       => $fileUrl,
            'preview_url'    => $previewUrl,
            'thumbnail_url'  => $thumbUrl,
            'mime_type'      => $mimeType,
            'extension'      => $ext,
            'file_size'      => $fileSize,
            'width'          => $width ?: null,
            'height'         => $height ?: null,
            'sha256_hash'    => $sha256,
            'linked_task_no' => $taskNo,
            'status'         => 1,
            'created_at'     => date('Y-m-d H:i:s'),
            'updated_at'     => date('Y-m-d H:i:s'),
        ]);

        if ($fileSize > 0) {
            Db::name('sys_tenant')->where('id', $tenantId)->inc('storage_used_bytes', $fileSize)->update();
        }

        return Db::name('asset_file')->where('id', $id)->find();
    }

    public function getAbsolutePath(string $storageKey): string
    {
        return $this->getLocalRoot() . '/' . ltrim($storageKey, '/');
    }

    private function createResizedJpeg(string $srcPath, string $mime, string $destPath, int $maxEdge, int $quality): bool
    {
        if (!function_exists('imagecreatetruecolor')) {
            return false;
        }
        try {
            $src = match ($mime) {
                'image/png'  => @imagecreatefrompng($srcPath),
                'image/jpeg' => @imagecreatefromjpeg($srcPath),
                'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($srcPath) : false,
                default      => false,
            };
            if (!$src) {
                return false;
            }
            $w = imagesx($src);
            $h = imagesy($src);
            if ($w <= 0 || $h <= 0) {
                imagedestroy($src);
                return false;
            }
            $scale = min(1.0, $maxEdge / max($w, $h));
            $nw = max(1, (int)round($w * $scale));
            $nh = max(1, (int)round($h * $scale));

            $dst = imagecreatetruecolor($nw, $nh);
            $white = imagecolorallocate($dst, 255, 255, 255);
            imagefilledrectangle($dst, 0, 0, $nw, $nh, $white);
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
            $ok = imagejpeg($dst, $destPath, $quality);
            imagedestroy($src);
            imagedestroy($dst);
            return (bool)$ok;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * 轻量级 AWS SigV4 MinIO/S3 PUT 上传适配器
     */
    private function uploadToS3(string $key, string $body, string $contentType): string
    {
        $endpoint = rtrim((string)EnvLoader::get('S3_ENDPOINT', ''), '/');
        $publicEndpoint = rtrim((string)EnvLoader::get('S3_PUBLIC_ENDPOINT', $endpoint), '/');
        $bucket = (string)EnvLoader::get('S3_BUCKET', 'tide-assets');
        $region = (string)EnvLoader::get('S3_REGION', 'us-east-1');
        $accessKey = (string)EnvLoader::get('S3_ACCESS_KEY', '');
        $secretKey = (string)EnvLoader::get('S3_SECRET_KEY', '');

        if ($endpoint === '' || $accessKey === '' || $secretKey === '') {
            return '';
        }

        try {
            $amzDate = gmdate('Ymd\THis\Z');
            $dateStamp = gmdate('Ymd');
            $payloadHash = hash('sha256', $body);
            $parsed = parse_url($endpoint);
            $host = ($parsed['host'] ?? 'minio') . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
            $canonicalUri = '/' . $bucket . '/' . ltrim($key, '/');
            $canonicalHeaders = "host:{$host}\nx-amz-content-sha256:{$payloadHash}\nx-amz-date:{$amzDate}\n";
            $signedHeaders = 'host;x-amz-content-sha256;x-amz-date';
            $canonicalRequest = "PUT\n{$canonicalUri}\n\n{$canonicalHeaders}\n{$signedHeaders}\n{$payloadHash}";
            $credentialScope = "{$dateStamp}/{$region}/s3/aws4_request";
            $stringToSign = "AWS4-HMAC-SHA256\n{$amzDate}\n{$credentialScope}\n" . hash('sha256', $canonicalRequest);

            $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $secretKey, true);
            $kRegion = hash_hmac('sha256', $region, $kDate, true);
            $kService = hash_hmac('sha256', 's3', $kRegion, true);
            $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
            $signature = hash_hmac('sha256', $stringToSign, $kSigning);
            $authHeader = "AWS4-HMAC-SHA256 Credential={$accessKey}/{$credentialScope}, SignedHeaders={$signedHeaders}, Signature={$signature}";

            $client = new Client(['timeout' => 15]);
            $client->put("{$endpoint}{$canonicalUri}", [
                'body'    => $body,
                'headers' => [
                    'Host'                 => $host,
                    'Content-Type'         => $contentType,
                    'x-amz-date'           => $amzDate,
                    'x-amz-content-sha256' => $payloadHash,
                    'Authorization'        => $authHeader,
                ],
            ]);
            return "{$publicEndpoint}{$canonicalUri}";
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * 判断当前资产是否应走 S3/OSS/R2 预签名直链下载（分流 PHP-FPM 带宽）
     */
    public function shouldUsePresignedDownload(array $asset): bool
    {
        $enabled = strtolower(trim((string)EnvLoader::get('S3_PRESIGNED_DOWNLOAD', 'false')));
        if (!in_array($enabled, ['1', 'true', 'yes', 'on'], true)) {
            return false;
        }
        $assetDriver = strtolower((string)($asset['storage_driver'] ?? 'local'));
        return $assetDriver === 's3';
    }

    /**
     * 生成标准 AWS SigV4 Query-String 预签名 GET 下载 URL（兼容 MinIO / S3 / OSS / COS / R2）
     */
    public function generatePresignedGetUrl(string $key, int $ttlSeconds = 300, ?string $downloadFilename = null): string
    {
        $endpoint = rtrim((string)EnvLoader::get('S3_PUBLIC_ENDPOINT', EnvLoader::get('S3_ENDPOINT', '')), '/');
        $bucket = trim((string)EnvLoader::get('S3_BUCKET', 'tide-assets'));
        $region = trim((string)EnvLoader::get('S3_REGION', 'us-east-1'));
        $accessKey = trim((string)EnvLoader::get('S3_ACCESS_KEY', ''));
        $secretKey = trim((string)EnvLoader::get('S3_SECRET_KEY', ''));

        if ($endpoint === '' || $bucket === '' || $accessKey === '' || $secretKey === '') {
            return '';
        }

        $ttl = max(30, min(3600, $ttlSeconds));
        $parsed = parse_url($endpoint);
        if (!$parsed || empty($parsed['scheme']) || empty($parsed['host'])) {
            return '';
        }

        $host = $parsed['host'] . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
        $cleanKey = ltrim(str_replace('\\', '/', $key), '/');
        $encodedSegments = array_map('rawurlencode', explode('/', $cleanKey));
        $canonicalUri = '/' . rawurlencode($bucket) . '/' . implode('/', $encodedSegments);

        $amzDate = gmdate('Ymd\THis\Z');
        $dateStamp = gmdate('Ymd');
        $credentialScope = "{$dateStamp}/{$region}/s3/aws4_request";

        $queryParams = [
            'X-Amz-Algorithm'     => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential'    => "{$accessKey}/{$credentialScope}",
            'X-Amz-Date'          => $amzDate,
            'X-Amz-Expires'       => (string)$ttl,
            'X-Amz-SignedHeaders' => 'host',
        ];
        if ($downloadFilename !== null && trim($downloadFilename) !== '') {
            $safeName = preg_replace('/["\r\n\\\\]/', '_', trim($downloadFilename)) ?? 'download';
            $queryParams['response-content-disposition'] = 'attachment; filename="' . $safeName . '"';
        }
        ksort($queryParams);

        $canonicalQueryParts = [];
        foreach ($queryParams as $k => $v) {
            $canonicalQueryParts[] = rawurlencode($k) . '=' . rawurlencode($v);
        }
        $canonicalQueryString = implode('&', $canonicalQueryParts);

        $canonicalHeaders = "host:{$host}\n";
        $canonicalRequest = "GET\n{$canonicalUri}\n{$canonicalQueryString}\n{$canonicalHeaders}\nhost\nUNSIGNED-PAYLOAD";
        $stringToSign = "AWS4-HMAC-SHA256\n{$amzDate}\n{$credentialScope}\n" . hash('sha256', $canonicalRequest);

        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $secretKey, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        return "{$endpoint}{$canonicalUri}?{$canonicalQueryString}&X-Amz-Signature={$signature}";
    }
}
