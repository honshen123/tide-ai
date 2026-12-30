<?php
declare(strict_types=1);

namespace app\service;

use think\facade\Db;
use Throwable;

/**
 * 会员权益全生命周期管理服务：
 * - 7 天到期前自动发送站内信 + 邮件续费提醒（幂等防重复）
 * - 付费套餐到期后自动原子降级至免费体验版配额，并记录审计日志与续费引导通知
 */
class MembershipLifecycleService
{
    public function processExpirationsAndReminders(int $remindDays = 7): array
    {
        $nowTs = time();
        $now = date('Y-m-d H:i:s', $nowTs);
        $remindDeadline = date('Y-m-d H:i:s', $nowTs + max(1, $remindDays) * 86400);

        $freePlan = Db::name('membership_plan')
            ->where('code', 'free')
            ->order('id', 'asc')
            ->find();
        if (!$freePlan) {
            $freePlan = Db::name('membership_plan')->order('price_monthly', 'asc')->order('id', 'asc')->find();
        }
        $freePlanId = (int)($freePlan['id'] ?? 1);

        $remindedCount = 0;
        $downgradedCount = 0;
        $details = [];

        // 1. 即将到期（<= 7 天）的付费租户提醒
        $expiringTenants = Db::name('sys_tenant')
            ->whereNull('deleted_at')
            ->where('status', 1)
            ->where('plan_id', '<>', $freePlanId)
            ->whereNotNull('plan_expire_at')
            ->where('plan_expire_at', '>', $now)
            ->where('plan_expire_at', '<=', $remindDeadline)
            ->select()
            ->toArray();

        foreach ($expiringTenants as $t) {
            $tenantId = (int)$t['id'];
            $expireDate = substr((string)$t['plan_expire_at'], 0, 10);
            $noticeTitle = "会员套餐即将到期提醒（{$expireDate}）";

            $alreadyReminded = Db::name('system_notice')
                ->where('tenant_id', $tenantId)
                ->where('title', $noticeTitle)
                ->find();
            if ($alreadyReminded) {
                continue;
            }

            $owner = $this->findTenantOwner($tenantId);
            Db::name('system_notice')->insert([
                'tenant_id'  => $tenantId,
                'user_id'    => $owner ? (int)$owner['id'] : null,
                'title'      => $noticeTitle,
                'content'    => "您的企业套餐将于 {$t['plan_expire_at']} 到期，到期后并发数、团队席位与存储配额将自动回落至免费版，请及时前往【套餐与积分】续费（同套餐续费自动顺延剩余时长）。",
                'level'      => 'warning',
                'is_read'    => 0,
                'created_at' => $now,
            ]);

            $email = $this->resolveTenantEmail($t, $owner);
            if ($email !== '') {
                try {
                    (new MailService())->send(
                        $email,
                        "【TIDE 潮汐 AI】{$noticeTitle}",
                        "您好，您的企业空间「{$t['name']}」当前套餐将于 {$t['plan_expire_at']} 到期，同套餐续费将自动在原到期日基础上顺延，请及时续期以免影响任务并发与团队协作。"
                    );
                } catch (Throwable) {
                }
            }

            $remindedCount++;
            $details[] = ['tenant_id' => $tenantId, 'action' => 'reminded', 'expire_at' => $t['plan_expire_at']];
        }

        // 2. 已过期的付费租户自动降级至免费版
        $expiredTenants = Db::name('sys_tenant')
            ->whereNull('deleted_at')
            ->where('plan_id', '<>', $freePlanId)
            ->whereNotNull('plan_expire_at')
            ->where('plan_expire_at', '<=', $now)
            ->select()
            ->toArray();

        foreach ($expiredTenants as $t) {
            $tenantId = (int)$t['id'];
            $oldPlanId = (int)$t['plan_id'];
            $owner = $this->findTenantOwner($tenantId);

            Db::transaction(function () use ($tenantId, $oldPlanId, $freePlan, $freePlanId, $t, $owner, $now) {
                $locked = Db::name('sys_tenant')->where('id', $tenantId)->lock(true)->find();
                if (!$locked || (int)$locked['plan_id'] === $freePlanId || empty($locked['plan_expire_at']) || $locked['plan_expire_at'] > $now) {
                    return;
                }

                Db::name('sys_tenant')->where('id', $tenantId)->update([
                    'plan_id'             => $freePlanId,
                    'plan_expire_at'      => null,
                    'max_concurrency'     => (int)($freePlan['max_concurrency'] ?? 2),
                    'max_members'         => (int)($freePlan['max_team_members'] ?? 1),
                    'storage_quota_bytes' => (int)($freePlan['storage_quota_gb'] ?? 5) * 1024 * 1024 * 1024,
                    'updated_at'          => $now,
                ]);

                Db::name('system_notice')->insert([
                    'tenant_id'  => $tenantId,
                    'user_id'    => $owner ? (int)$owner['id'] : null,
                    'title'      => '会员套餐已到期并切换至免费版',
                    'content'    => "您的企业套餐已于 {$t['plan_expire_at']} 到期，系统已保留您的全部历史素材与剩余积分，并将并发数与席位配额调整为免费版；随时在【套餐与积分】续费即可立即恢复全部专业权益。",
                    'level'      => 'warning',
                    'is_read'    => 0,
                    'created_at' => $now,
                ]);

                Db::name('sys_operation_log')->insert([
                    'tenant_id'       => $tenantId,
                    'user_id'         => 0,
                    'module'          => 'membership_lifecycle',
                    'action'          => 'auto_downgrade_expired',
                    'http_method'     => 'CRON',
                    'path'            => '/cron/membership/process-expirations',
                    'ip'              => '127.0.0.1',
                    'request_summary' => json_encode([
                        'from_plan_id' => $oldPlanId,
                        'to_plan_id'   => $freePlanId,
                        'expired_at'   => $t['plan_expire_at'],
                    ], JSON_UNESCAPED_UNICODE),
                    'response_code'   => 200,
                    'duration_ms'     => 0,
                    'created_at'      => $now,
                ]);
            });

            $email = $this->resolveTenantEmail($t, $owner);
            if ($email !== '') {
                try {
                    (new MailService())->send(
                        $email,
                        '【TIDE 潮汐 AI】会员套餐已到期通知',
                        "您好，您的企业空间「{$t['name']}」会员套餐已于 {$t['plan_expire_at']} 到期，系统已切换至免费版并完整保留您的素材与可用积分。随时登录工作台续费即可立即恢复高并发与团队席位权益。"
                    );
                } catch (Throwable) {
                }
            }

            $downgradedCount++;
            $details[] = ['tenant_id' => $tenantId, 'action' => 'downgraded_to_free', 'from_plan_id' => $oldPlanId];
        }

        return [
            'checked_at'       => $now,
            'reminded_count'   => $remindedCount,
            'downgraded_count' => $downgradedCount,
            'details'          => $details,
        ];
    }

    private function findTenantOwner(int $tenantId): ?array
    {
        $owner = Db::name('sys_tenant_user')
            ->alias('tu')
            ->join('sys_user u', 'u.id = tu.user_id')
            ->where('tu.tenant_id', $tenantId)
            ->order('tu.is_owner', 'desc')
            ->order('u.id', 'asc')
            ->field('u.id,u.email,u.nickname')
            ->find();
        return $owner ?: null;
    }

    private function resolveTenantEmail(array $tenant, ?array $owner): string
    {
        $candidate = trim((string)($tenant['contact_email'] ?? ''));
        if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
            return $candidate;
        }
        $ownerEmail = trim((string)($owner['email'] ?? ''));
        return filter_var($ownerEmail, FILTER_VALIDATE_EMAIL) ? $ownerEmail : '';
    }
}
