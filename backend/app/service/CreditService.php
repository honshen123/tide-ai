<?php
declare(strict_types=1);

namespace app\service;

use app\common\BizException;
use app\common\IdGenerator;
use think\facade\Db;

class CreditService
{
    /**
     * 服务端动态计算任务预计积分，严禁信任前端传入的积分金额
     */
    public function estimate(int $modelId, string $taskType, string $resolution, int $quantity): array
    {
        $quantity = max(1, min(100, $quantity));
        $model = Db::name('ai_model')->where('id', $modelId)->where('status', 1)->find();
        if (!$model) {
            throw new BizException('所选AI模型不存在或已停用', 40401, 404);
        }

        // 优先匹配精确 (model_id, task_type, resolution) -> (model_id, 'default', resolution) -> fallback
        $price = Db::name('ai_model_price')
            ->where('model_id', $modelId)
            ->where('task_type', $taskType)
            ->where('resolution', $resolution)
            ->where('status', 1)
            ->find();

        if (!$price) {
            $price = Db::name('ai_model_price')
                ->where('model_id', $modelId)
                ->where('task_type', 'default')
                ->where('resolution', $resolution)
                ->where('status', 1)
                ->find();
        }
        if (!$price) {
            $price = Db::name('ai_model_price')
                ->where('model_id', $modelId)
                ->where('status', 1)
                ->order('credits_per_unit', 'asc')
                ->find();
        }

        $unitCredits = $price ? (int)$price['credits_per_unit'] : 10;
        $providerUnitCost = $price ? (float)$price['provider_unit_cost'] : 0.15;

        // 特殊任务系数（详情长图/套图仍按实际产出张数计费，此处保证准确透明）
        $totalCredits = $unitCredits * $quantity;

        return [
            'model_id'           => (int)$model['id'],
            'model_code'         => $model['model_code'],
            'model_name'         => $model['display_name'],
            'task_type'          => $taskType,
            'resolution'         => $resolution,
            'quantity'           => $quantity,
            'unit_credits'       => $unitCredits,
            'total_credits'      => $totalCredits,
            'provider_unit_cost' => $providerUnitCost,
        ];
    }

    public function getAccount(int $tenantId): array
    {
        $account = Db::name('credit_account')->where('tenant_id', $tenantId)->find();
        if (!$account) {
            Db::name('credit_account')->insert([
                'tenant_id'         => $tenantId,
                'available_credits' => 0,
                'frozen_credits'    => 0,
                'total_recharged'   => 0,
                'total_consumed'    => 0,
                'total_gifted'      => 0,
                'version'           => 1,
                'created_at'        => date('Y-m-d H:i:s'),
                'updated_at'        => date('Y-m-d H:i:s'),
            ]);
            $account = Db::name('credit_account')->where('tenant_id', $tenantId)->find();
        }
        return [
            'tenant_id'         => (int)$account['tenant_id'],
            'available_credits' => (int)$account['available_credits'],
            'frozen_credits'    => (int)$account['frozen_credits'],
            'total_recharged'   => (int)$account['total_recharged'],
            'total_consumed'    => (int)$account['total_consumed'],
            'total_gifted'      => (int)$account['total_gifted'],
        ];
    }

    /**
     * 在当前事务中冻结积分（支持幂等与并发安全行锁 FOR UPDATE）
     */
    public function freezeForTask(
        int $tenantId,
        int $userId,
        string $taskNo,
        int $amount,
        string $idempotencyKey
    ): array {
        if ($amount <= 0) {
            return ['freeze_no' => '', 'frozen_amount' => 0];
        }

        // 幂等检查：相同任务若已冻结则直接返回
        $existingFreeze = Db::name('credit_freeze')->where('task_no', $taskNo)->find();
        if ($existingFreeze) {
            return $existingFreeze;
        }

        $account = Db::name('credit_account')->where('tenant_id', $tenantId)->lock(true)->find();
        if (!$account) {
            throw new BizException('积分账户不存在', 40201, 402);
        }

        $availBefore = (int)$account['available_credits'];
        $frozenBefore = (int)$account['frozen_credits'];

        if ($availBefore < $amount) {
            throw new BizException(
                "积分余额不足：当前可用 {$availBefore} 积分，本次任务需要 {$amount} 积分",
                40200,
                402,
                ['available_credits' => $availBefore, 'required_credits' => $amount]
            );
        }

        $availAfter = $availBefore - $amount;
        $frozenAfter = $frozenBefore + $amount;

        Db::name('credit_account')->where('id', $account['id'])->update([
            'available_credits' => $availAfter,
            'frozen_credits'    => $frozenAfter,
            'version'           => (int)$account['version'] + 1,
            'updated_at'        => date('Y-m-d H:i:s'),
        ]);

        $freezeNo = IdGenerator::generate('FRZ');
        Db::name('credit_freeze')->insert([
            'freeze_no'       => $freezeNo,
            'tenant_id'       => $tenantId,
            'user_id'         => $userId,
            'task_no'         => $taskNo,
            'frozen_amount'   => $amount,
            'settled_amount'  => 0,
            'released_amount' => 0,
            'status'          => 'frozen',
            'created_at'      => date('Y-m-d H:i:s'),
        ]);

        $this->recordTransaction(
            $tenantId,
            $userId,
            'freeze',
            -$amount,
            $availBefore,
            $availAfter,
            $frozenBefore,
            $frozenAfter,
            'task',
            $taskNo,
            "任务 {$taskNo} 冻结预估积分",
            "freeze:{$idempotencyKey}"
        );

        return ['freeze_no' => $freezeNo, 'frozen_amount' => $amount];
    }

    /**
     * 任务结束/取消后结算实际积分并退还多余冻结积分（完全幂等，防止重复结算或重复退款）
     */
    public function settleTask(
        string $taskNo,
        int $actualCredits,
        string $reason,
        string $idempotencyKey
    ): array {
        return Db::transaction(function () use ($taskNo, $actualCredits, $reason, $idempotencyKey) {
            $freeze = Db::name('credit_freeze')->where('task_no', $taskNo)->lock(true)->find();
            if (!$freeze) {
                return ['actual_credits' => 0, 'refunded_credits' => 0, 'already_settled' => true];
            }

            if ($freeze['status'] !== 'frozen') {
                // 幂等保护：已结算过的任务不允许重复扣款或重复退款
                return [
                    'actual_credits'   => (int)$freeze['settled_amount'],
                    'refunded_credits' => (int)$freeze['released_amount'],
                    'already_settled'  => true,
                ];
            }

            $tenantId = (int)$freeze['tenant_id'];
            $userId = (int)$freeze['user_id'];
            $frozenAmount = (int)$freeze['frozen_amount'];
            $actual = max(0, min($frozenAmount, $actualCredits));
            $refund = $frozenAmount - $actual;

            $account = Db::name('credit_account')->where('tenant_id', $tenantId)->lock(true)->find();
            $availBefore = (int)$account['available_credits'];
            $frozenBefore = (int)$account['frozen_credits'];

            $newFrozen = max(0, $frozenBefore - $frozenAmount);
            $newAvail = $availBefore + $refund;
            $newConsumed = (int)$account['total_consumed'] + $actual;

            Db::name('credit_account')->where('id', $account['id'])->update([
                'available_credits' => $newAvail,
                'frozen_credits'    => $newFrozen,
                'total_consumed'    => $newConsumed,
                'version'           => (int)$account['version'] + 1,
                'updated_at'        => date('Y-m-d H:i:s'),
            ]);

            $status = $actual === $frozenAmount ? 'settled' : ($actual === 0 ? 'released' : 'partial_settled');
            Db::name('credit_freeze')->where('id', $freeze['id'])->update([
                'settled_amount'  => $actual,
                'released_amount' => $refund,
                'status'          => $status,
                'settled_at'      => date('Y-m-d H:i:s'),
            ]);

            if ($actual > 0) {
                $this->recordTransaction(
                    $tenantId,
                    $userId,
                    'consume',
                    -$actual,
                    $availBefore,
                    $availBefore,
                    $frozenBefore,
                    $frozenBefore - $actual,
                    'task',
                    $taskNo,
                    "任务 {$taskNo} 结算消费 {$actual} 积分",
                    "consume:{$taskNo}:{$idempotencyKey}"
                );
            }

            if ($refund > 0) {
                $this->recordTransaction(
                    $tenantId,
                    $userId,
                    'refund',
                    $refund,
                    $availBefore,
                    $newAvail,
                    $frozenBefore - $actual,
                    $newFrozen,
                    'task',
                    $taskNo,
                    $reason ?: "任务 {$taskNo} 退还未使用/失败冻结积分 {$refund}",
                    "refund:{$taskNo}:{$idempotencyKey}"
                );

                $refundIdem = "refund_rec:{$taskNo}";
                if (!Db::name('credit_refund')->where('idempotency_key', $refundIdem)->find()) {
                    Db::name('credit_refund')->insert([
                        'refund_no'       => IdGenerator::generate('RFD'),
                        'idempotency_key' => $refundIdem,
                        'tenant_id'       => $tenantId,
                        'user_id'         => $userId,
                        'task_no'         => $taskNo,
                        'refund_amount'   => $refund,
                        'reason'          => $reason ?: '任务失败或取消自动退还冻结积分',
                        'status'          => 'completed',
                        'created_at'      => date('Y-m-d H:i:s'),
                    ]);
                }
            }

            return [
                'actual_credits'   => $actual,
                'refunded_credits' => $refund,
                'already_settled'  => false,
            ];
        });
    }

    /**
     * 增加积分（注册赠送、签到、充值、套餐赠送、活动赠送）
     */
    public function grantCredits(
        int $tenantId,
        ?int $userId,
        string $txType,
        int $amount,
        string $refType,
        string $refNo,
        string $remark,
        string $idempotencyKey
    ): array {
        if ($amount <= 0) {
            throw new BizException('增加积分必须大于 0', 42201, 422);
        }

        return Db::transaction(function () use ($tenantId, $userId, $txType, $amount, $refType, $refNo, $remark, $idempotencyKey) {
            $existing = Db::name('credit_transaction')->where('idempotency_key', $idempotencyKey)->find();
            if ($existing) {
                return ['duplicated' => true, 'balance_after' => (int)$existing['balance_after']];
            }

            $account = Db::name('credit_account')->where('tenant_id', $tenantId)->lock(true)->find();
            if (!$account) {
                Db::name('credit_account')->insert([
                    'tenant_id'         => $tenantId,
                    'available_credits' => 0,
                    'frozen_credits'    => 0,
                    'total_recharged'   => 0,
                    'total_consumed'    => 0,
                    'total_gifted'      => 0,
                    'version'           => 1,
                    'created_at'        => date('Y-m-d H:i:s'),
                    'updated_at'        => date('Y-m-d H:i:s'),
                ]);
                $account = Db::name('credit_account')->where('tenant_id', $tenantId)->lock(true)->find();
            }

            $before = (int)$account['available_credits'];
            $after = $before + $amount;
            $frozen = (int)$account['frozen_credits'];

            $update = [
                'available_credits' => $after,
                'version'           => (int)$account['version'] + 1,
                'updated_at'        => date('Y-m-d H:i:s'),
            ];
            if ($txType === 'recharge') {
                $update['total_recharged'] = (int)$account['total_recharged'] + $amount;
            } else {
                $update['total_gifted'] = (int)$account['total_gifted'] + $amount;
            }

            Db::name('credit_account')->where('id', $account['id'])->update($update);
            $this->recordTransaction($tenantId, $userId, $txType, $amount, $before, $after, $frozen, $frozen, $refType, $refNo, $remark, $idempotencyKey);

            return ['duplicated' => false, 'balance_after' => $after];
        });
    }

    /**
     * 管理员人工调账（支持增减，严禁负余额，不可篡改历史流水，仅追加新流水）
     */
    public function adminAdjust(int $tenantId, int $adminUserId, int $delta, string $remark): array
    {
        if ($delta === 0) {
            throw new BizException('调整积分不能为 0', 42202, 422);
        }
        return Db::transaction(function () use ($tenantId, $adminUserId, $delta, $remark) {
            $account = Db::name('credit_account')->where('tenant_id', $tenantId)->lock(true)->find();
            if (!$account) {
                throw new BizException('目标租户积分账户不存在', 40402, 404);
            }
            $before = (int)$account['available_credits'];
            $after = $before + $delta;
            if ($after < 0) {
                throw new BizException("调账后余额不能为负数（当前可用 {$before}）", 42203, 422);
            }
            $frozen = (int)$account['frozen_credits'];
            $update = [
                'available_credits' => $after,
                'version'           => (int)$account['version'] + 1,
                'updated_at'        => date('Y-m-d H:i:s'),
            ];
            if ($delta > 0) {
                $update['total_gifted'] = (int)$account['total_gifted'] + $delta;
            }
            Db::name('credit_account')->where('id', $account['id'])->update($update);

            $refNo = IdGenerator::generate('ADJ');
            $this->recordTransaction(
                $tenantId,
                $adminUserId,
                'admin_adjust',
                $delta,
                $before,
                $after,
                $frozen,
                $frozen,
                'admin',
                $refNo,
                $remark ?: '管理员积分调整',
                "admin_adj:{$refNo}"
            );
            return [
                'tenant_id'         => $tenantId,
                'balance_before'    => $before,
                'balance_after'     => $after,
                'delta'             => $delta,
                'adjustment_ref_no' => $refNo,
            ];
        });
    }

    private function recordTransaction(
        int $tenantId,
        ?int $userId,
        string $txType,
        int $amount,
        int $balanceBefore,
        int $balanceAfter,
        int $frozenBefore,
        int $frozenAfter,
        string $refType,
        string $refNo,
        string $remark,
        string $idempotencyKey
    ): void {
        if (Db::name('credit_transaction')->where('idempotency_key', $idempotencyKey)->find()) {
            return;
        }
        Db::name('credit_transaction')->insert([
            'tx_no'           => IdGenerator::generate('TX'),
            'idempotency_key' => $idempotencyKey,
            'tenant_id'       => $tenantId,
            'user_id'         => $userId,
            'tx_type'         => $txType,
            'amount'          => $amount,
            'balance_before'  => $balanceBefore,
            'balance_after'   => $balanceAfter,
            'frozen_before'   => $frozenBefore,
            'frozen_after'    => $frozenAfter,
            'ref_type'        => $refType,
            'ref_no'          => $refNo,
            'remark'          => mb_substr($remark, 0, 255),
            'created_at'      => date('Y-m-d H:i:s'),
        ]);
    }
}
