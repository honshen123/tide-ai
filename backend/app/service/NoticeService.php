<?php
declare(strict_types=1);

namespace app\service;

use think\facade\Db;
use Throwable;

/**
 * 按登录用户与所属租户严格隔离的消息通知服务。
 * - 个人通知：(tenant_id = $tenantId AND user_id = $userId)
 * - 租户全员通知：(tenant_id = $tenantId AND user_id IS NULL)
 * - 全平台公告：(tenant_id IS NULL AND user_id IS NULL)
 * 个人已读状态结合 system_notice_read 表独立维护，互不串扰。
 */
class NoticeService
{
    public static function sendToUser(
        int $tenantId,
        int $userId,
        string $title,
        string $content,
        string $type = 'system'
    ): void {
        if ($tenantId <= 0 || $userId <= 0 || trim($title) === '') {
            return;
        }
        try {
            Db::name('system_notice')->insert([
                'tenant_id'   => $tenantId,
                'user_id'     => $userId,
                'title'       => mb_substr(trim($title), 0, 128),
                'content'     => trim($content),
                'notice_type' => in_array($type, ['system', 'task', 'billing', 'security'], true) ? $type : 'system',
                'is_read'     => 0,
                'created_at'  => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable) {
            // 通知写入失败不应阻塞主业务事务
        }
    }

    public static function sendToTenantOwner(
        int $tenantId,
        string $title,
        string $content,
        string $type = 'system'
    ): void {
        if ($tenantId <= 0) {
            return;
        }
        try {
            $ownerId = (int)Db::name('sys_tenant_user')
                ->where('tenant_id', $tenantId)
                ->where('is_owner', 1)
                ->value('user_id');
            if ($ownerId <= 0) {
                $ownerId = (int)Db::name('sys_user')
                    ->where('tenant_id', $tenantId)
                    ->whereNull('deleted_at')
                    ->order('id', 'asc')
                    ->value('id');
            }
            if ($ownerId > 0) {
                self::sendToUser($tenantId, $ownerId, $title, $content, $type);
            }
        } catch (Throwable) {
        }
    }

    public function listForUser(int $tenantId, int $userId, int $limit = 30): array
    {
        $limit = max(1, min(100, $limit));
        $rows = Db::name('system_notice')
            ->alias('n')
            ->leftJoin('system_notice_read r', "r.notice_id = n.id AND r.user_id = {$userId}")
            ->where(function ($q) use ($tenantId, $userId) {
                $q->where(function ($q1) use ($tenantId, $userId) {
                    $q1->where('n.tenant_id', $tenantId)->where('n.user_id', $userId);
                })->whereOr(function ($q2) use ($tenantId) {
                    $q2->where('n.tenant_id', $tenantId)->whereNull('n.user_id');
                })->whereOr(function ($q3) {
                    $q3->whereNull('n.tenant_id')->whereNull('n.user_id');
                });
            })
            ->field('n.id, n.tenant_id, n.user_id, n.title, n.content, n.notice_type, n.is_read, n.created_at, r.id as read_record_id')
            ->order('n.id', 'desc')
            ->limit($limit)
            ->select()
            ->toArray();

        foreach ($rows as &$row) {
            $isPersonal = $row['user_id'] !== null && (int)$row['user_id'] === $userId;
            $hasReadRec = !empty($row['read_record_id']);
            $row['is_read'] = ($hasReadRec || ($isPersonal && (int)$row['is_read'] === 1)) ? 1 : 0;
            unset($row['read_record_id']);
        }
        unset($row);

        return $rows;
    }

    public function countUnread(int $tenantId, int $userId): int
    {
        $sql = "SELECT COUNT(*) AS cnt
                FROM system_notice n
                LEFT JOIN system_notice_read r ON r.notice_id = n.id AND r.user_id = ?
                WHERE (
                    (n.tenant_id = ? AND n.user_id = ?)
                    OR (n.tenant_id = ? AND n.user_id IS NULL)
                    OR (n.tenant_id IS NULL AND n.user_id IS NULL)
                )
                AND r.id IS NULL
                AND NOT (n.user_id = ? AND n.is_read = 1)";
        $res = Db::query($sql, [$userId, $tenantId, $userId, $tenantId, $userId]);
        return (int)($res[0]['cnt'] ?? 0);
    }

    public function markRead(int $tenantId, int $userId, int $noticeId): bool
    {
        $notice = Db::name('system_notice')
            ->where('id', $noticeId)
            ->where(function ($q) use ($tenantId, $userId) {
                $q->where(function ($q1) use ($tenantId, $userId) {
                    $q1->where('tenant_id', $tenantId)->where('user_id', $userId);
                })->whereOr(function ($q2) use ($tenantId) {
                    $q2->where('tenant_id', $tenantId)->whereNull('user_id');
                })->whereOr(function ($q3) {
                    $q3->whereNull('tenant_id')->whereNull('user_id');
                });
            })
            ->find();

        if (!$notice) {
            return false;
        }

        $now = date('Y-m-d H:i:s');
        Db::execute(
            'INSERT IGNORE INTO system_notice_read (notice_id, user_id, read_at) VALUES (?, ?, ?)',
            [$noticeId, $userId, $now]
        );

        // 仅个人专属通知同步更新主表 is_read，租户/全平台广播绝不污染其他用户状态
        if ($notice['user_id'] !== null && (int)$notice['user_id'] === $userId) {
            Db::name('system_notice')->where('id', $noticeId)->where('user_id', $userId)->update(['is_read' => 1]);
        }
        return true;
    }

    public function markAllRead(int $tenantId, int $userId): int
    {
        $now = date('Y-m-d H:i:s');
        // 1. 标记当前用户的个人通知为已读
        Db::name('system_notice')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('is_read', 0)
            ->update(['is_read' => 1]);

        // 2. 为当前用户所有可见但尚无已读记录的通知写入独立已读表
        $affected = Db::execute(
            "INSERT IGNORE INTO system_notice_read (notice_id, user_id, read_at)
             SELECT n.id, ?, ?
             FROM system_notice n
             LEFT JOIN system_notice_read r ON r.notice_id = n.id AND r.user_id = ?
             WHERE r.id IS NULL
               AND (
                   (n.tenant_id = ? AND n.user_id = ?)
                   OR (n.tenant_id = ? AND n.user_id IS NULL)
                   OR (n.tenant_id IS NULL AND n.user_id IS NULL)
               )",
            [$userId, $now, $userId, $tenantId, $userId, $tenantId]
        );
        return (int)$affected;
    }
}
