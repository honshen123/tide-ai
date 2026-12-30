<?php
declare(strict_types=1);

namespace app\controller\api;

use app\common\ApiResponse;
use app\common\BizException;
use app\service\DownloadTokenService;
use app\service\StorageService;
use think\facade\Db;
use think\Request;
use think\Response;
use ZipArchive;

class AssetController
{
    public function upload(Request $request): Response
    {
        $file = $request->file('file');
        if (!$file) {
            throw new BizException('请选择要上传的图片文件 (字段名 file)', 42220, 422);
        }
        $category = (string)$request->post('category', 'upload');
        $folderId = $request->post('folder_id') ? (int)$request->post('folder_id') : null;

        if ($folderId !== null) {
            $folder = Db::name('asset_folder')
                ->where('id', $folderId)
                ->where('tenant_id', (int)$request->tenantId)
                ->whereNull('deleted_at')
                ->find();
            if (!$folder) {
                throw new BizException('目标文件夹不存在', 40420, 404);
            }
        }

        $storage = new StorageService();
        $asset = $storage->uploadImage(
            (int)$request->tenantId,
            (int)$request->userId,
            $file->getPathname(),
            $file->getOriginalName(),
            $category,
            $folderId
        );

        return ApiResponse::success($asset, '上传成功', 201);
    }

    public function index(Request $request): Response
    {
        $tenantId = (int)$request->tenantId;
        $userId = (int)$request->userId;
        $page = max(1, (int)$request->get('page', 1));
        $pageSize = max(1, min(100, (int)$request->get('page_size', 24)));

        $trashed = in_array(strtolower((string)$request->get('trashed', '')), ['1', 'true', 'yes'], true);
        $query = Db::name('asset_file')
            ->alias('f')
            ->where('f.tenant_id', $tenantId);
        if ($trashed) {
            $query->whereNotNull('f.deleted_at');
        } else {
            $query->whereNull('f.deleted_at');
        }

        if ($category = trim((string)$request->get('category', ''))) {
            $query->where('f.category', $category);
        }
        if ($request->get('folder_id') !== null && $request->get('folder_id') !== '') {
            $query->where('f.folder_id', (int)$request->get('folder_id'));
        }
        if ($keyword = trim((string)$request->get('keyword', ''))) {
            $query->whereLike('f.original_name', "%{$keyword}%");
        }
        if ($request->get('favorite') === '1' || $request->get('favorite') === 'true') {
            $query->join('asset_favorite fav', "fav.asset_file_id = f.id AND fav.user_id = {$userId}");
        }
        if ($tagId = (int)$request->get('tag_id', 0)) {
            $query->join('asset_file_tag aft', "aft.asset_file_id = f.id AND aft.asset_tag_id = {$tagId}");
        }

        $total = (int)(clone $query)->count();
        $items = $query->field('f.*')->order('f.id', 'desc')->page($page, $pageSize)->select()->toArray();

        // 附加收藏状态与标签
        $fileIds = array_column($items, 'id');
        $favMap = [];
        $tagMap = [];
        if (!empty($fileIds)) {
            $favIds = Db::name('asset_favorite')->where('user_id', $userId)->whereIn('asset_file_id', $fileIds)->column('asset_file_id');
            foreach ($favIds as $fid) {
                $favMap[(int)$fid] = true;
            }
            $tagRows = Db::name('asset_file_tag')
                ->alias('aft')
                ->join('asset_tag t', 't.id = aft.asset_tag_id')
                ->whereIn('aft.asset_file_id', $fileIds)
                ->field('aft.asset_file_id, t.id, t.name, t.color')
                ->select()
                ->toArray();
            foreach ($tagRows as $tr) {
                $tagMap[(int)$tr['asset_file_id']][] = [
                    'id'    => (int)$tr['id'],
                    'name'  => $tr['name'],
                    'color' => $tr['color'],
                ];
            }
        }

        foreach ($items as &$item) {
            $id = (int)$item['id'];
            $item['is_favorite'] = isset($favMap[$id]);
            $item['tags'] = $tagMap[$id] ?? [];
        }
        unset($item);

        $tenant = Db::name('sys_tenant')->where('id', $tenantId)->field('storage_used_bytes,storage_quota_bytes')->find();
        $actualUsedBytes = (int)Db::name('asset_file')
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->sum('file_size');
        if ($tenant && (int)$tenant['storage_used_bytes'] !== $actualUsedBytes) {
            $actualUsedBytes = (int)Db::transaction(function () use ($tenantId) {
                $lockedTenant = Db::name('sys_tenant')->where('id', $tenantId)->lock(true)->find();
                $recomputed = (int)Db::name('asset_file')
                    ->where('tenant_id', $tenantId)
                    ->whereNull('deleted_at')
                    ->sum('file_size');
                if ($lockedTenant && (int)$lockedTenant['storage_used_bytes'] !== $recomputed) {
                    Db::name('sys_tenant')->where('id', $tenantId)->update([
                        'storage_used_bytes' => $recomputed,
                        'updated_at'         => date('Y-m-d H:i:s'),
                    ]);
                }
                return $recomputed;
            });
        }

        return ApiResponse::paginated($items, $total, $page, $pageSize, [
            'storage' => [
                'used_bytes'  => $actualUsedBytes,
                'quota_bytes' => (int)($tenant['storage_quota_bytes'] ?? 5368709120),
            ],
        ]);
    }

    public function show(Request $request, int $id): Response
    {
        $asset = Db::name('asset_file')
            ->where('id', $id)
            ->where('tenant_id', (int)$request->tenantId)
            ->whereNull('deleted_at')
            ->find();
        if (!$asset) {
            throw new BizException('素材不存在或无权访问', 40421, 404);
        }
        $asset['tags'] = Db::name('asset_file_tag')
            ->alias('aft')
            ->join('asset_tag t', 't.id = aft.asset_tag_id')
            ->where('aft.asset_file_id', $id)
            ->field('t.id, t.name, t.color')
            ->select()
            ->toArray();
        $asset['is_favorite'] = (bool)Db::name('asset_favorite')
            ->where('user_id', (int)$request->userId)
            ->where('asset_file_id', $id)
            ->find();
        return ApiResponse::success($asset);
    }

    public function update(Request $request, int $id): Response
    {
        $tenantId = (int)$request->tenantId;
        $asset = Db::name('asset_file')->where('id', $id)->where('tenant_id', $tenantId)->whereNull('deleted_at')->find();
        if (!$asset) {
            throw new BizException('素材不存在或无权访问', 40421, 404);
        }

        $update = ['updated_at' => date('Y-m-d H:i:s')];
        if ($request->put('original_name') !== null || $request->post('original_name') !== null) {
            $name = trim((string)($request->put('original_name') ?? $request->post('original_name')));
            if ($name !== '') {
                $update['original_name'] = mb_substr($name, 0, 255);
            }
        }
        if ($request->put('category') !== null || $request->post('category') !== null) {
            $update['category'] = (string)($request->put('category') ?? $request->post('category'));
        }
        if ($request->has('folder_id')) {
            $fid = $request->param('folder_id');
            $update['folder_id'] = ($fid === '' || $fid === null || (int)$fid === 0) ? null : (int)$fid;
        }
        Db::name('asset_file')->where('id', $id)->update($update);

        if ($request->has('tag_ids')) {
            $tagIds = array_values(array_unique(array_filter(array_map('intval', (array)$request->param('tag_ids')))));
            Db::name('asset_file_tag')->where('asset_file_id', $id)->delete();
            if (!empty($tagIds)) {
                $validTagIds = Db::name('asset_tag')->where('tenant_id', $tenantId)->whereIn('id', $tagIds)->column('id');
                foreach ($validTagIds as $tid) {
                    Db::name('asset_file_tag')->insert(['asset_file_id' => $id, 'asset_tag_id' => (int)$tid, 'created_at' => date('Y-m-d H:i:s')]);
                }
            }
        }

        return $this->show($request, $id);
    }

    public function delete(Request $request, int $id): Response
    {
        return $this->doDelete((int)$request->tenantId, [$id]);
    }

    public function batchDelete(Request $request): Response
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)$request->post('ids', [])))));
        if (empty($ids)) {
            throw new BizException('请选择要删除的素材', 42225, 422);
        }
        return $this->doDelete((int)$request->tenantId, $ids);
    }

    public function batchDownload(Request $request): Response
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($request->post('ids') ?: explode(',', (string)$request->get('ids', '')))))));
        if (empty($ids)) {
            throw new BizException('请选择要下载的素材', 42226, 422);
        }
        $assets = Db::name('asset_file')
            ->where('tenant_id', (int)$request->tenantId)
            ->whereIn('id', $ids)
            ->whereNull('deleted_at')
            ->select()
            ->toArray();
        if (empty($assets)) {
            throw new BizException('未找到可下载的素材', 40422, 404);
        }

        $storage = new StorageService();
        $zipDir = dirname(__DIR__, 2) . '/runtime/zips';
        if (!is_dir($zipDir)) {
            mkdir($zipDir, 0775, true);
        }
        $zipPath = $zipDir . '/assets_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new BizException('创建素材压缩包失败', 50026, 500);
        }

        $packed = [];
        $missing = [];
        $usedNames = [];
        $foundIds = [];
        foreach ($assets as $idx => $a) {
            $aid = (int)$a['id'];
            $foundIds[$aid] = true;
            $abs = $storage->getAbsolutePath((string)$a['storage_key']);
            $origName = (string)($a['original_name'] ?: ('asset_' . ($idx + 1) . '.' . ($a['extension'] ?: 'png')));
            $safeBase = preg_replace('/[^\p{L}\p{N}\._\-]/u', '_', basename($origName)) ?: ('asset_' . ($idx + 1));
            $entryName = sprintf('%02d_%s', $idx + 1, $safeBase);
            if (isset($usedNames[$entryName])) {
                $ext = pathinfo($entryName, PATHINFO_EXTENSION);
                $stem = pathinfo($entryName, PATHINFO_FILENAME);
                $entryName = $stem . '_' . ($idx + 1) . ($ext !== '' ? '.' . $ext : '');
            }
            $usedNames[$entryName] = true;

            if (is_file($abs) && $zip->addFile($abs, $entryName)) {
                $packed[] = [
                    'id'            => $aid,
                    'file_no'       => (string)($a['file_no'] ?? ''),
                    'entry_name'    => $entryName,
                    'original_name' => $origName,
                    'mime_type'     => (string)($a['mime_type'] ?? ''),
                    'file_size'     => (int)($a['file_size'] ?? 0),
                ];
            } else {
                $missing[] = [
                    'id'            => $aid,
                    'original_name' => $origName,
                    'reason'        => is_file($abs) ? 'zip_add_failed' : 'storage_file_missing',
                ];
            }
        }
        // R06: 将未查询到的请求 ID 也记入 missing（使用统一脱敏原因，不泄露跨租户资产存在性）
        foreach ($ids as $reqId) {
            if (!isset($foundIds[(int)$reqId])) {
                $missing[] = [
                    'id'     => (int)$reqId,
                    'reason' => 'not_found_or_unavailable',
                ];
            }
        }

        if (empty($packed)) {
            $zip->close();
            @unlink($zipPath);
            throw new BizException('所选素材的源存储文件均不可用，无法打包下载', 40423, 404);
        }

        $manifestOk = $zip->addFromString('manifest.json', (string)json_encode([
            'exported_at'   => date('c'),
            'requested_ids' => $ids,
            'packed_count'  => count($packed),
            'missing_count' => count($missing),
            'files'         => $packed,
            'missing'       => $missing,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        if (!$manifestOk) {
            $zip->close();
            @unlink($zipPath);
            throw new BizException('压缩包清单写入失败，请稍后重试', 50026, 500);
        }
        if (!$zip->close()) {
            @unlink($zipPath);
            throw new BizException('压缩包生成失败，请稍后重试', 50027, 500);
        }

        return download($zipPath, 'tide_assets.zip')->header([
            'X-Tide-Packed-Count'  => (string)count($packed),
            'X-Tide-Missing-Count' => (string)count($missing),
        ]);
    }

    public function toggleFavorite(Request $request, int $id): Response
    {
        $tenantId = (int)$request->tenantId;
        $userId = (int)$request->userId;
        $asset = Db::name('asset_file')->where('id', $id)->where('tenant_id', $tenantId)->whereNull('deleted_at')->find();
        if (!$asset) {
            throw new BizException('素材不存在或无权访问', 40421, 404);
        }
        $existing = Db::name('asset_favorite')->where('user_id', $userId)->where('asset_file_id', $id)->find();
        if ($existing) {
            Db::name('asset_favorite')->where('id', $existing['id'])->delete();
            return ApiResponse::success(['is_favorite' => false], '已取消收藏');
        }
        Db::name('asset_favorite')->insert([
            'tenant_id'     => $tenantId,
            'user_id'       => $userId,
            'asset_file_id' => $id,
            'created_at'    => date('Y-m-d H:i:s'),
        ]);
        return ApiResponse::success(['is_favorite' => true], '已加入收藏');
    }

    public function folders(Request $request): Response
    {
        $folders = Db::name('asset_folder')
            ->where('tenant_id', (int)$request->tenantId)
            ->whereNull('deleted_at')
            ->order('sort_order', 'asc')
            ->order('id', 'asc')
            ->select()
            ->toArray();
        return ApiResponse::success($folders);
    }

    public function createFolder(Request $request): Response
    {
        $name = trim((string)$request->post('name', ''));
        if ($name === '' || mb_strlen($name) > 128) {
            throw new BizException('文件夹名称需在 1-128 字符之间', 42227, 422);
        }
        $id = (int)Db::name('asset_folder')->insertGetId([
            'tenant_id'  => (int)$request->tenantId,
            'user_id'    => (int)$request->userId,
            'parent_id'  => $request->post('parent_id') ? (int)$request->post('parent_id') : null,
            'name'       => $name,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        return ApiResponse::success(Db::name('asset_folder')->where('id', $id)->find(), '文件夹已创建', 201);
    }

    public function deleteFolder(Request $request, int $id): Response
    {
        $tenantId = (int)$request->tenantId;
        Db::name('asset_file')->where('tenant_id', $tenantId)->where('folder_id', $id)->update(['folder_id' => null]);
        Db::name('asset_folder')->where('tenant_id', $tenantId)->where('id', $id)->update(['deleted_at' => date('Y-m-d H:i:s')]);
        return ApiResponse::success(['deleted' => true]);
    }

    public function tags(Request $request): Response
    {
        $tags = Db::name('asset_tag')->where('tenant_id', (int)$request->tenantId)->order('id', 'asc')->select()->toArray();
        return ApiResponse::success($tags);
    }

    public function createTag(Request $request): Response
    {
        $name = trim((string)$request->post('name', ''));
        if ($name === '' || mb_strlen($name) > 64) {
            throw new BizException('标签名称需在 1-64 字符之间', 42228, 422);
        }
        $tenantId = (int)$request->tenantId;
        $exists = Db::name('asset_tag')->where('tenant_id', $tenantId)->where('name', $name)->find();
        if ($exists) {
            return ApiResponse::success($exists);
        }
        $id = (int)Db::name('asset_tag')->insertGetId([
            'tenant_id'  => $tenantId,
            'name'       => $name,
            'color'      => (string)$request->post('color', '#405CFF'),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        return ApiResponse::success(Db::name('asset_tag')->where('id', $id)->find(), '标签已创建', 201);
    }

    /**
     * P1-012 & 第五阶段: 为私有素材签发短时一次性下载凭证
     */
    public function createDownloadToken(Request $request, int $id): Response
    {
        $tenantId = (int)$request->tenantId;
        $asset = Db::name('asset_file')->where('id', $id)->where('tenant_id', $tenantId)->whereNull('deleted_at')->find();
        if (!$asset) {
            throw new BizException('素材不存在或无权访问', 40421, 404);
        }
        $issued = (new DownloadTokenService())->issue($tenantId, (int)$request->userId, 'asset', (string)$id, 60, 1);
        return ApiResponse::success([
            'token_id'     => $issued['token_id'],
            'token'        => $issued['token'],
            'expires_at'   => $issued['expires_at'],
            'download_url' => "/api/v1/downloads/asset/{$id}?dt={$issued['token']}",
        ]);
    }

    /**
     * P1-012 & 第五阶段: 消费一次性凭证流式返回私有素材（禁止暴露路径与免鉴权访问，附加 nosniff 防 SVG XSS）
     */
    public function serveSignedAsset(Request $request, int $id): Response
    {
        $dt = (string)$request->get('dt', '');
        $claim = (new DownloadTokenService())->consume($dt, 'asset', (string)$id);
        $asset = Db::name('asset_file')
            ->where('id', $id)
            ->where('tenant_id', $claim['tenant_id'])
            ->whereNull('deleted_at')
            ->find();
        if (!$asset) {
            throw new BizException('素材不存在或已删除', 40421, 404);
        }
        $storage = new StorageService();
        if ($storage->shouldUsePresignedDownload($asset)) {
            $presignedUrl = $storage->generatePresignedGetUrl(
                (string)$asset['storage_key'],
                300,
                (string)$asset['original_name'],
                (string)($asset['storage_driver'] ?? '')
            );
            if ($presignedUrl !== '') {
                return Response::create('', 'html', 302)->header([
                    'Location'               => $presignedUrl,
                    'Cache-Control'          => 'private, no-store',
                    'Referrer-Policy'        => 'no-referrer',
                    'X-Content-Type-Options' => 'nosniff',
                ]);
            }
        }
        $abs = $storage->getAbsolutePath((string)$asset['storage_key']);
        if (!is_file($abs)) {
            throw new BizException('存储文件不存在', 40423, 404);
        }
        return download($abs, (string)$asset['original_name'])
            ->header(['X-Content-Type-Options' => 'nosniff']);
    }

    /** Authenticated image/video preview for the workspace; never expose the private storage path. */
    public function preview(Request $request, int $id): Response
    {
        $tenantId = (int)$request->tenantId;
        $asset = Db::name('asset_file')->where('id', $id)->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')->where('status', 1)->where('is_violation', 0)->find();
        $allowedMimes = ['image/png', 'image/jpeg', 'image/webp', 'video/mp4', 'video/webm'];
        if (!$asset || !in_array($asset['mime_type'], $allowedMimes, true)) {
            throw new BizException('素材不存在或无法预览', 40421, 404);
        }
        $isVideo = in_array($asset['mime_type'], ['video/mp4', 'video/webm'], true);
        if ($isVideo) {
            $keys = [$asset['storage_key']];
        } else {
            $variant = (string)$request->get('variant', 'thumbnail');
            $keys = match ($variant) {
                'thumbnail' => [$asset['thumbnail_key'], $asset['preview_key'], $asset['storage_key']],
                'preview' => [$asset['preview_key'], $asset['storage_key']],
                'original' => [$asset['storage_key']],
                default => throw new BizException('不支持的预览规格', 42297, 422),
            };
        }
        $storage = new StorageService();
        if ($storage->shouldUsePresignedDownload($asset)) {
            $tenantPrefix = 'tenant_' . $tenantId . '/';
            foreach ($keys as $key) {
                $cleanKey = ltrim((string)$key, '/');
                if ($cleanKey === '' || !str_starts_with($cleanKey, $tenantPrefix)) {
                    continue;
                }
                $presignedUrl = $storage->generatePresignedGetUrl(
                    $cleanKey,
                    300,
                    null,
                    (string)($asset['storage_driver'] ?? '')
                );
                if ($presignedUrl === '') {
                    continue;
                }
                $accept = strtolower((string)$request->header('accept', ''));
                if ($request->get('mode') === 'json' || str_contains($accept, 'application/json')) {
                    return ApiResponse::success([
                        'url'        => $presignedUrl,
                        'expires_in' => 300,
                        'direct'     => true,
                    ]);
                }
                return Response::create('', 'html', 302)->header([
                    'Location'               => $presignedUrl,
                    'Cache-Control'          => 'private, max-age=60',
                    'Referrer-Policy'        => 'no-referrer',
                    'X-Content-Type-Options' => 'nosniff',
                ]);
            }
        }

        $root = realpath($storage->getLocalRoot());
        $tenantRoot = $root ? $root . DIRECTORY_SEPARATOR . 'tenant_' . $tenantId : false;
        $maxPreviewBytes = $isVideo ? 150 * 1024 * 1024 : 30 * 1024 * 1024;
        $expectedMimes = $isVideo ? ['video/mp4', 'video/webm'] : ['image/png', 'image/jpeg', 'image/webp'];
        foreach ($keys as $key) {
            if (!$key || !$tenantRoot || !str_starts_with((string)$key, 'tenant_' . $tenantId . '/')) continue;
            $path = realpath($storage->getAbsolutePath((string)$key));
            if (!$path || !str_starts_with($path, $tenantRoot . DIRECTORY_SEPARATOR) || !is_file($path) || filesize($path) > $maxPreviewBytes) continue;
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
            if (!in_array($mime, $expectedMimes, true)) continue;
            if ($isVideo) {
                return download($path, (string)$asset['original_name'])
                    ->force(false)
                    ->mimeType($mime)
                    ->header([
                        'Cache-Control'          => 'private, no-store',
                        'X-Content-Type-Options' => 'nosniff',
                    ]);
            }
            $data = file_get_contents($path);
            if ($data === false) continue;
            return Response::create($data, 'html', 200)->header([
                'Content-Type' => $mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            ]);
        }
        throw new BizException('预览文件不存在', 40423, 404);
    }

    public function restore(Request $request, int $id): Response
    {
        $tenantId = (int)$request->tenantId;
        Db::transaction(function () use ($tenantId, $id) {
            $tenant = Db::name('sys_tenant')->where('id', $tenantId)->lock(true)->find();
            $asset = Db::name('asset_file')->where('id', $id)->where('tenant_id', $tenantId)->whereNotNull('deleted_at')->lock(true)->find();
            if (!$asset) {
                throw new BizException('回收站中未找到该素材', 40424, 404);
            }
            $fileSize = max(0, (int)$asset['file_size']);
            $quotaBytes = (int)($tenant['storage_quota_bytes'] ?? 0);
            $usedBytes = (int)($tenant['storage_used_bytes'] ?? 0);
            if ($tenant && $quotaBytes > 0 && ($usedBytes + $fileSize) > $quotaBytes) {
                throw new BizException('存储空间不足，无法恢复该素材，请清理空间或升级套餐', 40320, 403);
            }
            Db::name('asset_file')->where('id', $id)->update(['deleted_at' => null, 'updated_at' => date('Y-m-d H:i:s')]);
            if ($fileSize > 0) {
                Db::name('sys_tenant')->where('id', $tenantId)->inc('storage_used_bytes', $fileSize)->update();
            }
        });
        return ApiResponse::success(['restored' => true], '素材已从回收站恢复');
    }

    public function setVisibility(Request $request, int $id): Response
    {
        $tenantId = (int)$request->tenantId;
        $asset = Db::name('asset_file')->where('id', $id)->where('tenant_id', $tenantId)->whereNull('deleted_at')->find();
        if (!$asset) {
            throw new BizException('素材不存在或无权操作', 40421, 404);
        }
        $isPublic = (int)$request->post('is_public', 0) === 1 ? 1 : 0;
        Db::name('asset_file')->where('id', $id)->update(['is_public' => $isPublic, 'updated_at' => date('Y-m-d H:i:s')]);
        return ApiResponse::success(['id' => $id, 'is_public' => $isPublic], $isPublic ? '已设为公开素材' : '已设为私有素材');
    }

    private function doDelete(int $tenantId, array $ids): Response
    {
        $assets = Db::name('asset_file')->where('tenant_id', $tenantId)->whereIn('id', $ids)->whereNull('deleted_at')->select()->toArray();
        if (empty($assets)) {
            throw new BizException('未找到可删除的素材', 40421, 404);
        }
        // 第五阶段: 删除前检查是否存在正在运行中的任务引用
        $activeTasks = Db::name('ai_generation_task')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['queued', 'processing', 'cancel_requested'])
            ->column('input_assets_json');
        foreach ($activeTasks as $jsonStr) {
            $list = json_decode((string)$jsonStr, true) ?: [];
            foreach ($list as $ref) {
                if (in_array((int)($ref['id'] ?? 0), $ids, true)) {
                    throw new BizException('素材正被执行中的生成任务引用，请待任务完成后再删除', 40925, 409);
                }
            }
        }
        $freedBytes = 0;
        $foundIds = [];
        foreach ($assets as $a) {
            $freedBytes += (int)$a['file_size'];
            $foundIds[] = (int)$a['id'];
        }
        Db::name('asset_file')->whereIn('id', $foundIds)->update(['deleted_at' => date('Y-m-d H:i:s')]);
        if ($freedBytes > 0) {
            Db::execute(
                'UPDATE sys_tenant SET storage_used_bytes = GREATEST(0, CAST(storage_used_bytes AS SIGNED) - ?) WHERE id = ?',
                [$freedBytes, $tenantId]
            );
        }
        return ApiResponse::success(['deleted_count' => count($foundIds), 'freed_bytes' => $freedBytes], '删除成功');
    }
}
