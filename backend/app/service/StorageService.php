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

        // 图片内容安全审核（鉴黄 / 违禁 / 侵权），违规直接拦截，不落盘、不占配额、不扣费
        (new ContentSafetyService())->assertSafeImage(
            $tenantId,
            $userId,
            'upload:' . $category,
            $tmpPath,
            $originalName
        );

        // 快速预检租户存储配额（最终落库前将在事务内加行锁二次硬校验防并发超额）
        $tenant = Db::name('sys_tenant')->where('id', $tenantId)->find();
        if ($tenant && (int)$tenant['storage_quota_bytes'] > 0 && ((int)$tenant['storage_used_bytes'] + $fileSize) > (int)$tenant['storage_quota_bytes']) {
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

        $storageCfg = $this->resolveStorageConfig();
        $driver = $storageCfg['driver'];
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

        // 若配置了云对象存储（S3 / MinIO / 阿里云 OSS / 腾讯云 COS），则同步上传到对象存储
        $uploadedCloudKeys = [];
        if ($this->isCloudDriver($driver)) {
            $cloudUrl = $this->uploadToCloud($origKey, (string)file_get_contents($absOrig), $realMime, $storageCfg);
            if ($cloudUrl !== '') {
                $fileUrl = $cloudUrl;
                $uploadedCloudKeys[] = $origKey;
                if ($hasPreview) {
                    $pCloudUrl = $this->uploadToCloud($previewKey, (string)file_get_contents($absPreview), 'image/jpeg', $storageCfg);
                    if ($pCloudUrl !== '') {
                        $previewUrl = $pCloudUrl;
                        $uploadedCloudKeys[] = $previewKey;
                    } else {
                        $previewUrl = $fileUrl;
                    }
                }
                if ($hasThumb) {
                    $tCloudUrl = $this->uploadToCloud($thumbKey, (string)file_get_contents($absThumb), 'image/jpeg', $storageCfg);
                    if ($tCloudUrl !== '') {
                        $thumbUrl = $tCloudUrl;
                        $uploadedCloudKeys[] = $thumbKey;
                    } else {
                        $thumbUrl = $fileUrl;
                    }
                }
            }
        }

        $safeName = preg_replace('/[^\p{L}\p{N}\._\-\s]/u', '_', basename($originalName)) ?: "{$fileNo}.{$ext}";
        $validCategories = ['product', 'scene', 'character', 'generated', 'detail_page', 'sku', 'video', 'upload'];
        if (!in_array($category, $validCategories, true)) {
            $category = 'upload';
        }

        try {
            $id = (int)Db::transaction(function () use (
                $tenantId,
                $userId,
                $folderId,
                $category,
                $fileNo,
                $safeName,
                $driver,
                $origKey,
                $hasPreview,
                $previewKey,
                $hasThumb,
                $thumbKey,
                $fileUrl,
                $previewUrl,
                $thumbUrl,
                $realMime,
                $ext,
                $fileSize,
                $width,
                $height,
                $sha256,
                $linkedTaskNo
            ) {
                $lockedTenant = Db::name('sys_tenant')->where('id', $tenantId)->lock(true)->find();
                if (
                    $lockedTenant
                    && (int)$lockedTenant['storage_quota_bytes'] > 0
                    && ((int)$lockedTenant['storage_used_bytes'] + $fileSize) > (int)$lockedTenant['storage_quota_bytes']
                ) {
                    throw new BizException('租户资产库存储空间不足，请清理素材或升级套餐', 40320, 403);
                }

                $now = date('Y-m-d H:i:s');
                $assetId = (int)Db::name('asset_file')->insertGetId([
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
                    'created_at'     => $now,
                    'updated_at'     => $now,
                ]);

                Db::name('sys_tenant')->where('id', $tenantId)->inc('storage_used_bytes', $fileSize)->update();
                return $assetId;
            });
        } catch (Throwable $e) {
            @unlink($absOrig);
            if ($hasPreview) {
                @unlink($absPreview);
            }
            if ($hasThumb) {
                @unlink($absThumb);
            }
            foreach ($uploadedCloudKeys as $cloudKey) {
                try {
                    $this->deleteObject($cloudKey, $driver);
                } catch (Throwable) {
                }
            }
            throw $e;
        }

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
        $cleanOrigKey = ltrim($storageKey, '/');
        $cleanPreviewKey = $previewKey ? ltrim($previewKey, '/') : null;
        $cleanThumbKey = $thumbKey ? ltrim($thumbKey, '/') : null;

        $fileUrl = "{$publicBase}/{$cleanOrigKey}";
        $previewUrl = $cleanPreviewKey ? "{$publicBase}/{$cleanPreviewKey}" : $fileUrl;
        $thumbUrl = $cleanThumbKey ? "{$publicBase}/{$cleanThumbKey}" : $fileUrl;
        $fileNo = IdGenerator::generate('GEN');

        // 商业闭环：AI 生成的图片与视频同步上传至已配置的云对象存储（S3/MinIO、阿里云 OSS、腾讯云 COS）
        $storageCfg = $this->resolveStorageConfig();
        $actualDriver = 'local';
        if ($this->isCloudDriver($storageCfg['driver']) && is_file($absPath)) {
            $body = file_get_contents($absPath);
            if ($body !== false) {
                $cloudUrl = $this->uploadToCloud($cleanOrigKey, $body, $mimeType, $storageCfg);
                if ($cloudUrl !== '') {
                    $actualDriver = $storageCfg['driver'];
                    $fileUrl = $cloudUrl;
                    if ($cleanPreviewKey && is_file("{$localRoot}/{$cleanPreviewKey}")) {
                        $pBody = file_get_contents("{$localRoot}/{$cleanPreviewKey}");
                        if ($pBody !== false) {
                            $previewUrl = $this->uploadToCloud($cleanPreviewKey, $pBody, 'image/jpeg', $storageCfg) ?: $fileUrl;
                        }
                    } else {
                        $previewUrl = $fileUrl;
                    }
                    if ($cleanThumbKey && is_file("{$localRoot}/{$cleanThumbKey}")) {
                        $tBody = file_get_contents("{$localRoot}/{$cleanThumbKey}");
                        if ($tBody !== false) {
                            $thumbUrl = $this->uploadToCloud($cleanThumbKey, $tBody, 'image/jpeg', $storageCfg) ?: $fileUrl;
                        }
                    } else {
                        $thumbUrl = $fileUrl;
                    }
                }
            }
        }

        $id = (int)Db::name('asset_file')->insertGetId([
            'file_no'        => $fileNo,
            'tenant_id'      => $tenantId,
            'user_id'        => $userId,
            'category'       => $category,
            'original_name'  => mb_substr($originalName, 0, 255),
            'storage_driver' => $actualDriver,
            'storage_key'    => $cleanOrigKey,
            'preview_key'    => $cleanPreviewKey,
            'thumbnail_key'  => $cleanThumbKey,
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

    public function isCloudDriver(string $driver): bool
    {
        return in_array(strtolower($driver), ['s3', 'aliyun_oss', 'tencent_cos'], true);
    }

    /**
     * 上传品牌 Logo（自动打通系统设置中的对象存储配置：本地 / S3-MinIO / 阿里云 OSS / 腾讯云 COS）
     *
     * @return array{logo_url:string,filename:string,storage_driver:string,storage_key:string}
     */
    public function uploadBrandLogo(string $tmpPath, string $mime, string $ext): array
    {
        $brandDir = $this->getLocalRoot() . DIRECTORY_SEPARATOR . 'brand';
        if (!is_dir($brandDir)) {
            mkdir($brandDir, 0775, true);
        }

        $filename = sprintf('logo_%s_%s.%s', date('YmdHis'), bin2hex(random_bytes(4)), $ext);
        $destPath = $brandDir . DIRECTORY_SEPARATOR . $filename;
        if (!@copy($tmpPath, $destPath)) {
            throw new BizException('保存 Logo 文件失败', 50021, 500);
        }

        $storageKey = 'brand/' . $filename;
        $logoUrl = '/api/v1/brand/logo/' . $filename;
        $usedDriver = 'local';

        $cfg = $this->resolveStorageConfig();
        if ($this->isCloudDriver($cfg['driver'])) {
            $body = file_get_contents($destPath);
            if ($body !== false) {
                $cloudUrl = $this->uploadToCloud($storageKey, $body, $mime, $cfg);
                if ($cloudUrl !== '') {
                    $logoUrl = $cloudUrl;
                    $usedDriver = $cfg['driver'];
                }
            }
        }

        return [
            'logo_url'       => $logoUrl,
            'filename'       => $filename,
            'storage_driver' => $usedDriver,
            'storage_key'    => $storageKey,
        ];
    }

    /**
     * 上传模版样片封面图：优先同步至已配置的云对象存储，未配置或失败时回退到本地公开路由
     */
    public function uploadTemplateCover(string $tmpPath, string $mime, string $ext): array
    {
        $tplDir = $this->getLocalRoot() . DIRECTORY_SEPARATOR . 'templates';
        if (!is_dir($tplDir)) {
            mkdir($tplDir, 0775, true);
        }

        $filename = sprintf('tpl_%s_%s.%s', date('YmdHis'), bin2hex(random_bytes(4)), $ext);
        $destPath = $tplDir . DIRECTORY_SEPARATOR . $filename;
        if (!@copy($tmpPath, $destPath)) {
            throw new BizException('保存模版封面图失败', 50023, 500);
        }

        $storageKey = 'templates/' . $filename;
        $coverUrl = '/api/v1/public/template-cover/' . $filename;
        $usedDriver = 'local';

        $cfg = $this->resolveStorageConfig();
        if ($this->isCloudDriver($cfg['driver'])) {
            $body = file_get_contents($destPath);
            if ($body !== false) {
                $cloudUrl = $this->uploadToCloud($storageKey, $body, $mime, $cfg);
                if ($cloudUrl !== '') {
                    $coverUrl = $cloudUrl;
                    $usedDriver = $cfg['driver'];
                }
            }
        }

        return [
            'cover_url'      => $coverUrl,
            'filename'       => $filename,
            'storage_driver' => $usedDriver,
            'storage_key'    => $storageKey,
        ];
    }

    /**
     * 解析指定渠道（或当前生效渠道）的对象存储独立配置（system_config 优先于 .env）
     */
    public function resolveStorageConfig(?string $driverOverride = null): array
    {
        $dbMap = [];
        try {
            $rows = Db::name('system_config')
                ->where('config_group', 'storage')
                ->select()
                ->toArray();
            foreach ($rows as $row) {
                $val = trim((string)($row['config_value'] ?? ''));
                if ($val !== '') {
                    $dbMap[(string)$row['config_key']] = $val;
                }
            }
        } catch (Throwable) {
            // 单元测试或数据库未就绪时回退环境变量
        }

        $pickRaw = static function (array $dbKeys, array $envKeys, string $default = '') use ($dbMap): string {
            foreach ($dbKeys as $dk) {
                if (isset($dbMap[$dk]) && $dbMap[$dk] !== '') {
                    return $dbMap[$dk];
                }
            }
            foreach ($envKeys as $ek) {
                $val = trim((string)EnvLoader::get($ek, ''));
                if ($val !== '') {
                    return $val;
                }
            }
            return $default;
        };

        $driver = strtolower(trim((string)$driverOverride));
        if (!in_array($driver, ['local', 's3', 'aliyun_oss', 'tencent_cos'], true)) {
            $driver = strtolower($pickRaw(['storage_driver'], ['STORAGE_DRIVER'], 'local'));
            if (!in_array($driver, ['local', 's3', 'aliyun_oss', 'tencent_cos'], true)) {
                $driver = 'local';
            }
        }

        $presignedRaw = strtolower($pickRaw(['storage_presigned_download'], ['S3_PRESIGNED_DOWNLOAD'], 'false'));

        $prefix = match ($driver) {
            'aliyun_oss'  => 'aliyun_oss',
            'tencent_cos' => 'tencent_cos',
            default       => 's3',
        };
        $envPrefix = strtoupper($prefix);
        $defaultRegion = match ($driver) {
            'aliyun_oss'  => 'cn-hangzhou',
            'tencent_cos' => 'ap-guangzhou',
            default       => 'us-east-1',
        };

        $endpoint = rtrim($pickRaw(["{$prefix}_endpoint"], ["{$envPrefix}_ENDPOINT", 'S3_ENDPOINT'], ''), '/');
        $publicEndpoint = rtrim($pickRaw(["{$prefix}_public_endpoint"], ["{$envPrefix}_PUBLIC_ENDPOINT", 'S3_PUBLIC_ENDPOINT'], ''), '/');

        return [
            'driver'             => $driver,
            'presigned_download' => in_array($presignedRaw, ['1', 'true', 'yes', 'on'], true),
            'endpoint'           => $endpoint,
            'public_endpoint'    => $publicEndpoint,
            'region'             => $pickRaw(["{$prefix}_region"], ["{$envPrefix}_REGION", 'S3_REGION'], $defaultRegion),
            'bucket'             => $pickRaw(["{$prefix}_bucket"], ["{$envPrefix}_BUCKET", 'S3_BUCKET'], $driver === 's3' ? 'tide-assets' : ''),
            'access_key'         => $pickRaw(["{$prefix}_access_key"], ["{$envPrefix}_ACCESS_KEY", 'S3_ACCESS_KEY'], ''),
            'secret_key'         => \app\common\Crypto::decryptAuto($pickRaw(["{$prefix}_secret_key"], ["{$envPrefix}_SECRET_KEY", 'S3_SECRET_KEY'], '')),
        ];
    }

    /**
     * 统一云对象存储 PUT 上传路由（支持 S3/MinIO、阿里云 OSS、腾讯云 COS）
     */
    private function uploadToCloud(string $key, string $body, string $contentType, array $cfg): string
    {
        return match ($cfg['driver']) {
            'aliyun_oss'  => $this->uploadToAliyunOss($key, $body, $contentType, $cfg),
            'tencent_cos' => $this->uploadToTencentCos($key, $body, $contentType, $cfg),
            's3'          => $this->uploadToS3($key, $body, $contentType, $cfg),
            default       => '',
        };
    }

    /**
     * 阿里云 OSS 原生 HMAC-SHA1 PUT 上传适配器
     */
    private function uploadToAliyunOss(string $key, string $body, string $contentType, array $cfg): string
    {
        $bucket = $cfg['bucket'];
        $accessKey = $cfg['access_key'];
        $secretKey = $cfg['secret_key'];
        if ($bucket === '' || $accessKey === '' || $secretKey === '') {
            return '';
        }

        $cleanKey = ltrim(str_replace('\\', '/', $key), '/');
        $endpointUrl = $this->resolveAliyunHostUrl($cfg, false);
        $publicBase = $this->resolveAliyunHostUrl($cfg, true);
        if ($endpointUrl === '') {
            return '';
        }

        try {
            $gmtDate = gmdate('D, d M Y H:i:s') . ' GMT';
            $canonicalResource = "/{$bucket}/{$cleanKey}";
            $stringToSign = "PUT\n\n{$contentType}\n{$gmtDate}\n{$canonicalResource}";
            $signature = base64_encode(hash_hmac('sha1', $stringToSign, $secretKey, true));

            $client = new Client(['timeout' => 15]);
            $client->put("{$endpointUrl}/{$cleanKey}", [
                'body'    => $body,
                'headers' => [
                    'Date'          => $gmtDate,
                    'Content-Type'  => $contentType,
                    'Authorization' => "OSS {$accessKey}:{$signature}",
                ],
            ]);
            return "{$publicBase}/{$cleanKey}";
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * 腾讯云 COS（Virtual-Host SigV4）PUT 上传适配器
     */
    private function uploadToTencentCos(string $key, string $body, string $contentType, array $cfg): string
    {
        $bucket = $cfg['bucket'];
        $region = $cfg['region'] ?: 'ap-guangzhou';
        $accessKey = $cfg['access_key'];
        $secretKey = $cfg['secret_key'];
        if ($bucket === '' || $accessKey === '' || $secretKey === '') {
            return '';
        }

        $endpointUrl = $this->resolveTencentHostUrl($cfg, false);
        $publicBase = $this->resolveTencentHostUrl($cfg, true);
        $parsed = parse_url($endpointUrl);
        if (!$parsed || empty($parsed['host'])) {
            return '';
        }

        try {
            $cleanKey = ltrim(str_replace('\\', '/', $key), '/');
            $host = $parsed['host'] . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
            $canonicalUri = '/' . implode('/', array_map('rawurlencode', explode('/', $cleanKey)));
            $amzDate = gmdate('Ymd\THis\Z');
            $dateStamp = gmdate('Ymd');
            $payloadHash = hash('sha256', $body);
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
            $client->put("{$endpointUrl}{$canonicalUri}", [
                'body'    => $body,
                'headers' => [
                    'Host'                 => $host,
                    'Content-Type'         => $contentType,
                    'x-amz-date'           => $amzDate,
                    'x-amz-content-sha256' => $payloadHash,
                    'Authorization'        => $authHeader,
                ],
            ]);
            return "{$publicBase}{$canonicalUri}";
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * 轻量级 AWS SigV4 MinIO/S3 PUT 上传适配器
     */
    private function uploadToS3(string $key, string $body, string $contentType, ?array $cfg = null): string
    {
        $cfg = $cfg ?? $this->resolveStorageConfig();
        $endpoint = $cfg['endpoint'];
        $publicEndpoint = $cfg['public_endpoint'] ?: $endpoint;
        $bucket = $cfg['bucket'];
        $region = $cfg['region'];
        $accessKey = $cfg['access_key'];
        $secretKey = $cfg['secret_key'];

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
     * 判断当前资产是否应走云对象存储预签名直链下载/预览（分流 PHP-FPM 带宽）
     */
    public function shouldUsePresignedDownload(array $asset): bool
    {
        $cfg = $this->resolveStorageConfig();
        if (!$cfg['presigned_download']) {
            return false;
        }
        $assetDriver = strtolower((string)($asset['storage_driver'] ?? 'local'));
        return $this->isCloudDriver($assetDriver);
    }

    /**
     * 生成短时预签名 GET URL（自动适配 S3/MinIO、阿里云 OSS、腾讯云 COS 与自定义 CDN 域名）
     */
    public function generatePresignedGetUrl(
        string $key,
        int $ttlSeconds = 300,
        ?string $downloadFilename = null,
        ?string $driverOverride = null
    ): string {
        $cfg = $this->resolveStorageConfig($driverOverride);
        $driver = strtolower($driverOverride ?: $cfg['driver']);
        if ($driver === 'local') {
            $driver = 's3';
            $cfg = $this->resolveStorageConfig('s3');
        }
        $ttl = max(30, min(3600, $ttlSeconds));

        if ($driver === 'aliyun_oss') {
            return $this->generateAliyunOssPresignedUrl($key, $ttl, $downloadFilename, $cfg);
        }
        if ($driver === 'tencent_cos') {
            return $this->generateTencentCosPresignedUrl($key, $ttl, $downloadFilename, $cfg);
        }
        return $this->generateS3PresignedUrl($key, $ttl, $downloadFilename, $cfg);
    }

    private function resolveAliyunHostUrl(array $cfg, bool $preferPublic): string
    {
        if ($preferPublic && $cfg['public_endpoint'] !== '') {
            return rtrim($cfg['public_endpoint'], '/');
        }
        $bucket = $cfg['bucket'];
        if ($cfg['endpoint'] !== '') {
            $parsed = parse_url($cfg['endpoint']);
            if ($parsed && !empty($parsed['scheme']) && !empty($parsed['host'])) {
                $host = $parsed['host'];
                if ($bucket !== '' && !str_starts_with($host, $bucket . '.')) {
                    $host = "{$bucket}.{$host}";
                }
                return $parsed['scheme'] . '://' . $host . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
            }
        }
        $region = $cfg['region'] ?: 'cn-hangzhou';
        $regionHost = str_starts_with($region, 'oss-') ? $region : "oss-{$region}";
        return "https://{$bucket}.{$regionHost}.aliyuncs.com";
    }

    private function resolveTencentHostUrl(array $cfg, bool $preferPublic): string
    {
        if ($preferPublic && $cfg['public_endpoint'] !== '') {
            return rtrim($cfg['public_endpoint'], '/');
        }
        $bucket = $cfg['bucket'];
        if ($cfg['endpoint'] !== '') {
            $parsed = parse_url($cfg['endpoint']);
            if ($parsed && !empty($parsed['scheme']) && !empty($parsed['host'])) {
                $host = $parsed['host'];
                if ($bucket !== '' && !str_starts_with($host, $bucket . '.')) {
                    $host = "{$bucket}.{$host}";
                }
                return $parsed['scheme'] . '://' . $host . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
            }
        }
        $region = $cfg['region'] ?: 'ap-guangzhou';
        return "https://{$bucket}.cos.{$region}.myqcloud.com";
    }

    private function generateAliyunOssPresignedUrl(string $key, int $ttl, ?string $downloadFilename, array $cfg): string
    {
        $bucket = $cfg['bucket'];
        $accessKey = $cfg['access_key'];
        $secretKey = $cfg['secret_key'];
        if ($bucket === '' || $accessKey === '' || $secretKey === '') {
            return '';
        }

        $baseUrl = $this->resolveAliyunHostUrl($cfg, true);
        $cleanKey = ltrim(str_replace('\\', '/', $key), '/');
        $encodedPath = implode('/', array_map('rawurlencode', explode('/', $cleanKey)));
        $expires = time() + $ttl;

        $canonicalResource = "/{$bucket}/{$cleanKey}";
        $extraQuery = '';
        if ($downloadFilename !== null && trim($downloadFilename) !== '') {
            $safeName = preg_replace('/["\r\n\\\\]/', '_', trim($downloadFilename)) ?? 'download';
            $disp = 'attachment; filename="' . $safeName . '"';
            $canonicalResource .= "?response-content-disposition={$disp}";
            $extraQuery = '&response-content-disposition=' . rawurlencode($disp);
        }

        $stringToSign = "GET\n\n\n{$expires}\n{$canonicalResource}";
        $signature = base64_encode(hash_hmac('sha1', $stringToSign, $secretKey, true));

        return "{$baseUrl}/{$encodedPath}?OSSAccessKeyId=" . rawurlencode($accessKey)
            . "&Expires={$expires}&Signature=" . rawurlencode($signature) . $extraQuery;
    }

    private function generateTencentCosPresignedUrl(string $key, int $ttl, ?string $downloadFilename, array $cfg): string
    {
        $bucket = $cfg['bucket'];
        $region = $cfg['region'] ?: 'ap-guangzhou';
        $accessKey = $cfg['access_key'];
        $secretKey = $cfg['secret_key'];
        if ($bucket === '' || $accessKey === '' || $secretKey === '') {
            return '';
        }

        $baseUrl = $this->resolveTencentHostUrl($cfg, true);
        $parsed = parse_url($baseUrl);
        if (!$parsed || empty($parsed['host'])) {
            return '';
        }
        $host = $parsed['host'] . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
        $cleanKey = ltrim(str_replace('\\', '/', $key), '/');
        $canonicalUri = '/' . implode('/', array_map('rawurlencode', explode('/', $cleanKey)));

        return $this->signSigV4PresignedGet($baseUrl, $host, $canonicalUri, $region, $accessKey, $secretKey, $ttl, $downloadFilename);
    }

    private function generateS3PresignedUrl(string $key, int $ttl, ?string $downloadFilename, array $cfg): string
    {
        $endpoint = $cfg['public_endpoint'] ?: $cfg['endpoint'];
        $bucket = $cfg['bucket'];
        $region = $cfg['region'] ?: 'us-east-1';
        $accessKey = $cfg['access_key'];
        $secretKey = $cfg['secret_key'];
        if ($endpoint === '' || $bucket === '' || $accessKey === '' || $secretKey === '') {
            return '';
        }

        $parsed = parse_url($endpoint);
        if (!$parsed || empty($parsed['scheme']) || empty($parsed['host'])) {
            return '';
        }
        $host = $parsed['host'] . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
        $cleanKey = ltrim(str_replace('\\', '/', $key), '/');
        $canonicalUri = '/' . rawurlencode($bucket) . '/' . implode('/', array_map('rawurlencode', explode('/', $cleanKey)));

        return $this->signSigV4PresignedGet($endpoint, $host, $canonicalUri, $region, $accessKey, $secretKey, $ttl, $downloadFilename);
    }

    private function signSigV4PresignedGet(
        string $baseUrl,
        string $host,
        string $canonicalUri,
        string $region,
        string $accessKey,
        string $secretKey,
        int $ttl,
        ?string $downloadFilename
    ): string {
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

        return "{$baseUrl}{$canonicalUri}?{$canonicalQueryString}&X-Amz-Signature={$signature}";
    }

    /**
     * 删除指定对象存储中的单个对象（支持 local / s3 / aliyun_oss / tencent_cos）
     * 返回 true 表示对象已成功删除或本就不存在（404 视为幂等成功）
     */
    public function deleteObject(string $key, ?string $driverOverride = null): bool
    {
        $cleanKey = ltrim(str_replace('\\', '/', $key), '/');
        if ($cleanKey === '') {
            return true;
        }

        $localAbs = $this->getAbsolutePath($cleanKey);
        if (is_file($localAbs)) {
            @unlink($localAbs);
        }

        $driver = strtolower(trim((string)($driverOverride ?: '')));
        if ($driver === '' || $driver === 'local') {
            return true;
        }
        if (!$this->isCloudDriver($driver)) {
            return true;
        }

        $cfg = $this->resolveStorageConfig($driver);
        return match ($driver) {
            'aliyun_oss'  => $this->deleteFromAliyunOss($cleanKey, $cfg),
            'tencent_cos' => $this->deleteFromTencentCos($cleanKey, $cfg),
            's3'          => $this->deleteFromS3($cleanKey, $cfg),
            default       => true,
        };
    }

    /**
     * 清理软删除超过指定天数的过期资产文件（本地磁盘 + 阿里云 OSS + 腾讯云 COS + S3/MinIO 全覆盖）
     */
    public function purgeExpiredDeletedAssets(int $retentionDays = 30, int $batchLimit = 500, bool $dryRun = false): array
    {
        $days = max(1, $retentionDays);
        $limit = max(1, min(2000, $batchLimit));
        $cutoff = date('Y-m-d H:i:s', time() - $days * 86400);

        $rows = Db::name('asset_file')
            ->whereNotNull('deleted_at')
            ->where('deleted_at', '<', $cutoff)
            ->order('id', 'asc')
            ->limit($limit)
            ->select()
            ->toArray();

        $purged = 0;
        $deletedLocal = 0;
        $deletedCloud = 0;
        $failedAssets = [];
        $reclaimedBytes = 0;

        foreach ($rows as $row) {
            $driver = strtolower((string)($row['storage_driver'] ?? 'local'));
            $isCloud = $this->isCloudDriver($driver);
            $keys = array_values(array_unique(array_filter([
                (string)($row['storage_key'] ?? ''),
                (string)($row['preview_key'] ?? ''),
                (string)($row['thumbnail_key'] ?? ''),
            ])));

            if ($dryRun) {
                $purged++;
                $reclaimedBytes += (int)($row['file_size'] ?? 0);
                continue;
            }

            $allRemoved = true;
            foreach ($keys as $k) {
                $abs = $this->getAbsolutePath($k);
                if (is_file($abs)) {
                    if (@unlink($abs)) {
                        $deletedLocal++;
                    }
                }
                if ($isCloud) {
                    if ($this->deleteObject($k, $driver)) {
                        $deletedCloud++;
                    } else {
                        $allRemoved = false;
                    }
                }
            }

            if (!$allRemoved) {
                $failedAssets[] = [
                    'id'             => (int)$row['id'],
                    'file_no'        => (string)($row['file_no'] ?? ''),
                    'storage_driver' => $driver,
                    'storage_key'    => (string)($row['storage_key'] ?? ''),
                ];
                continue;
            }

            $fileSize = max(0, (int)($row['file_size'] ?? 0));
            Db::name('asset_file')->where('id', (int)$row['id'])->delete();
            $purged++;
            $reclaimedBytes += $fileSize;
        }

        return [
            'cutoff'                => $cutoff,
            'dry_run'               => $dryRun,
            'scanned_assets'        => count($rows),
            'purged_assets'         => $purged,
            'deleted_local_files'   => $deletedLocal,
            'deleted_cloud_objects' => $deletedCloud,
            'failed_count'          => count($failedAssets),
            'failed_assets'         => $failedAssets,
            'reclaimed_bytes'       => $reclaimedBytes,
        ];
    }

    private function deleteFromAliyunOss(string $cleanKey, array $cfg): bool
    {
        $bucket = $cfg['bucket'];
        $accessKey = $cfg['access_key'];
        $secretKey = $cfg['secret_key'];
        if ($bucket === '' || $accessKey === '' || $secretKey === '') {
            return false;
        }
        $endpointUrl = $this->resolveAliyunHostUrl($cfg, false);
        if ($endpointUrl === '') {
            return false;
        }
        try {
            $gmtDate = gmdate('D, d M Y H:i:s') . ' GMT';
            $canonicalResource = "/{$bucket}/{$cleanKey}";
            $stringToSign = "DELETE\n\n\n{$gmtDate}\n{$canonicalResource}";
            $signature = base64_encode(hash_hmac('sha1', $stringToSign, $secretKey, true));

            $client = new Client(['timeout' => 15, 'http_errors' => false]);
            $resp = $client->delete("{$endpointUrl}/{$cleanKey}", [
                'headers' => [
                    'Date'          => $gmtDate,
                    'Authorization' => "OSS {$accessKey}:{$signature}",
                ],
            ]);
            return in_array($resp->getStatusCode(), [200, 204, 404], true);
        } catch (Throwable) {
            return false;
        }
    }

    private function deleteFromTencentCos(string $cleanKey, array $cfg): bool
    {
        $bucket = $cfg['bucket'];
        $region = $cfg['region'] ?: 'ap-guangzhou';
        $accessKey = $cfg['access_key'];
        $secretKey = $cfg['secret_key'];
        if ($bucket === '' || $accessKey === '' || $secretKey === '') {
            return false;
        }
        $endpointUrl = $this->resolveTencentHostUrl($cfg, false);
        $parsed = parse_url($endpointUrl);
        if (!$parsed || empty($parsed['host'])) {
            return false;
        }
        try {
            $host = $parsed['host'] . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
            $canonicalUri = '/' . implode('/', array_map('rawurlencode', explode('/', $cleanKey)));
            return $this->sendSigV4Delete($endpointUrl, $host, $canonicalUri, $region, $accessKey, $secretKey);
        } catch (Throwable) {
            return false;
        }
    }

    private function deleteFromS3(string $cleanKey, array $cfg): bool
    {
        $endpoint = $cfg['endpoint'];
        $bucket = $cfg['bucket'];
        $region = $cfg['region'] ?: 'us-east-1';
        $accessKey = $cfg['access_key'];
        $secretKey = $cfg['secret_key'];
        if ($endpoint === '' || $bucket === '' || $accessKey === '' || $secretKey === '') {
            return false;
        }
        $parsed = parse_url($endpoint);
        if (!$parsed || empty($parsed['host'])) {
            return false;
        }
        try {
            $host = $parsed['host'] . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
            $canonicalUri = '/' . rawurlencode($bucket) . '/' . implode('/', array_map('rawurlencode', explode('/', $cleanKey)));
            return $this->sendSigV4Delete($endpoint, $host, $canonicalUri, $region, $accessKey, $secretKey);
        } catch (Throwable) {
            return false;
        }
    }

    private function sendSigV4Delete(
        string $endpointUrl,
        string $host,
        string $canonicalUri,
        string $region,
        string $accessKey,
        string $secretKey
    ): bool {
        $amzDate = gmdate('Ymd\THis\Z');
        $dateStamp = gmdate('Ymd');
        $payloadHash = hash('sha256', '');
        $canonicalHeaders = "host:{$host}\nx-amz-content-sha256:{$payloadHash}\nx-amz-date:{$amzDate}\n";
        $signedHeaders = 'host;x-amz-content-sha256;x-amz-date';
        $canonicalRequest = "DELETE\n{$canonicalUri}\n\n{$canonicalHeaders}\n{$signedHeaders}\n{$payloadHash}";
        $credentialScope = "{$dateStamp}/{$region}/s3/aws4_request";
        $stringToSign = "AWS4-HMAC-SHA256\n{$amzDate}\n{$credentialScope}\n" . hash('sha256', $canonicalRequest);

        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $secretKey, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);
        $authHeader = "AWS4-HMAC-SHA256 Credential={$accessKey}/{$credentialScope}, SignedHeaders={$signedHeaders}, Signature={$signature}";

        $client = new Client(['timeout' => 15, 'http_errors' => false]);
        $resp = $client->delete("{$endpointUrl}{$canonicalUri}", [
            'headers' => [
                'Host'                 => $host,
                'x-amz-date'           => $amzDate,
                'x-amz-content-sha256' => $payloadHash,
                'Authorization'        => $authHeader,
            ],
        ]);
        return in_array($resp->getStatusCode(), [200, 204, 404], true);
    }
}
