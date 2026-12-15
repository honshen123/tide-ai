<?php
declare(strict_types=1);

namespace app\service;

use app\common\BizException;
use think\facade\Db;

class DownloadTokenService
{
    /**
     * P1-012: 签发短时、限定使用次数、绑定 tenant_id 与 resource_id 的下载/SSE 凭证
     */
    public function issue(
        int $tenantId,
        int $userId,
        string $resourceType,
        string $resourceId,
        int $ttlSeconds = 60,
        int $maxUses = 1
    ): array {
        $plain = 'dt_' . bin2hex(random_bytes(24));
        $hash = hash('sha256', $plain);
        $expiresAt = date('Y-m-d H:i:s', time() + max(10, min(600, $ttlSeconds)));

        $id = (int)Db::name('asset_download_token')->insertGetId([
            'token_hash'    => $hash,
            'tenant_id'     => $tenantId,
            'user_id'       => $userId,
            'resource_type' => $resourceType,
            'resource_id'   => $resourceId,
            'max_uses'      => max(1, min(10, $maxUses)),
            'used_count'    => 0,
            'expires_at'    => $expiresAt,
            'created_at'    => date('Y-m-d H:i:s'),
        ]);

        return [
            'token_id'   => $id,
            'token'      => $plain,
            'expires_at' => $expiresAt,
            'max_uses'   => $maxUses,
        ];
    }

    /**
     * 原子消费凭证（校验未过期、未撤销、未超次、资源类型与ID精确匹配）
     */
    public function consume(string $plainToken, string $expectedResourceType, string $expectedResourceId): array
    {
        $plain = trim($plainToken);
        if ($plain === '') {
            throw new BizException('缺少短时下载授权凭证', 40180, 401);
        }
        $hash = hash('sha256', $plain);

        return Db::transaction(function () use ($hash, $expectedResourceType, $expectedResourceId) {
            $row = Db::name('asset_download_token')->where('token_hash', $hash)->lock(true)->find();
            if (!$row) {
                throw new BizException('下载凭证无效', 40181, 401);
            }
            if ($row['revoked_at'] !== null) {
                throw new BizException('下载凭证已被撤销', 40182, 401);
            }
            if (strtotime((string)$row['expires_at']) < time()) {
                throw new BizException('下载凭证已过期，请重新申请', 40183, 401);
            }
            if ((int)$row['used_count'] >= (int)$row['max_uses']) {
                throw new BizException('一次性下载凭证已使用完毕，禁止重复使用', 40184, 401);
            }
            if ($row['resource_type'] !== $expectedResourceType || $row['resource_id'] !== $expectedResourceId) {
                throw new BizException('下载凭证与目标资源不匹配（越权拦截）', 40380, 403);
            }

            Db::name('asset_download_token')->where('id', $row['id'])->update([
                'used_count' => (int)$row['used_count'] + 1,
            ]);

            return [
                'token_id'      => (int)$row['id'],
                'tenant_id'     => (int)$row['tenant_id'],
                'user_id'       => (int)$row['user_id'],
                'resource_type' => $row['resource_type'],
                'resource_id'   => $row['resource_id'],
            ];
        });
    }

    public function revoke(int $tokenId, int $tenantId): void
    {
        Db::name('asset_download_token')
            ->where('id', $tokenId)
            ->where('tenant_id', $tenantId)
            ->update(['revoked_at' => date('Y-m-d H:i:s')]);
    }
}
