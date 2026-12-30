<?php
declare(strict_types=1);

namespace app\service;

use app\common\BizException;
use app\common\IdGenerator;
use think\facade\Db;

class CreditService
{
    /**
     * P1-007: 严格精确价格匹配（模型ID + 任务类型 + 分辨率 必须全部精确命中，禁止回退其他分辨率或 10 积分兜底）
     */
    public function estimate(
        int $modelId,
        string $taskType,
        string $resolution,
        int $quantity,
        int $durationSeconds = 5
    ): array {
        if ($quantity < 1 || $quantity > 100) { throw new BizException('生成数量必须为 1-100', 42282, 422); }
        $model = Db::name('ai_model')->where('id', $modelId)->where('status', 1)->find();
        if (!$model) {
            throw new BizException('所选AI模型不存在或已停用', 40401, 404);
        }

        // 严格精确匹配 (model_id, task_type, resolution)
        $price = Db::name('ai_model_price')
            ->where('model_id', $modelId)
            ->where('task_type', $taskType)
            ->where('resolution', $resolution)
            ->where('status', 1)
            ->find();

        if (!$price) {
            throw new BizException(
                "缺少模型精确价格配置 (model={$model['model_code']}, task_type={$taskType}, resolution={$resolution})，系统已拒绝创建任务",
                42280,
                422
            );
        }

        $unitCredits = (int)$price['credits_per_unit'];
        if ($unitCredits <= 0) {
            throw new BizException('模型单价配置无效（必须大于 0）', 42281, 422);
        }

        $providerUnitCost = (float)$price['provider_unit_cost'];
        $commercial = CommercialPricing::quote($model, $providerUnitCost, $unitCredits);
        $unitCredits = $commercial['unit_credits'];
        $billingUnits = $quantity;
        if ($taskType === 'video_gen') {
            // 视频按每 5 秒为 1 计费单位向上取整
            $durationFactor = max(1, (int)ceil(max(1, $durationSeconds) / 5));
            $billingUnits = $quantity * $durationFactor;
        }

        $totalCredits = $unitCredits * $billingUnits;
        $estimatedModelCost = round($providerUnitCost * $billingUnits, 4);
        $priceVersion = 'pv_' . $price['id'] . '_' . substr(hash('sha256', json_encode([$price['updated_at'], $unitCredits, $commercial['policy']])), 0, 16);

        return [
            'model_id'             => (int)$model['id'],
            'model_code'           => $model['model_code'],
            'model_name'           => $model['display_name'],
            'task_type'            => $taskType,
            'resolution'           => $resolution,
            'quantity'             => $quantity,
            'billing_units'        => $billingUnits,
            'unit_credits'         => $unitCredits,
            'subtask_credits'      => intdiv($totalCredits, $quantity),
            'commercial_policy'    => $commercial['policy'],
            'total_credits'        => $totalCredits,
            'provider_unit_cost'   => $providerUnitCost,
            'estimated_model_cost' => $estimatedModelCost,
            'cost_is_estimated'    => true,
            'price_version'        => $priceVersion,
            'price_snapshot'       => [
                'price_id'           => (int)$price['id'],
                'price_version'      => $priceVersion,
                'model_code'         => $model['model_code'],
                'task_type'          => $taskType,
                'resolution'         => $resolution,
                'unit_credits'       => $unitCredits,
                'billing_units'      => $billingUnits,
                'total_credits'      => $totalCredits,
                'provider_unit_cost' => $providerUnitCost,
                'platform_fee_rate'  => (float)$price['platform_fee_rate'],
                'commercial_policy'  => $commercial['policy'],
                'captured_at'        => date('Y-m-d H:i:s'),
            ],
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
     * P1-015: 按独立 billing_batch_id 冻结积分（保留历史所有轮次的冻结与退款记录，绝不覆盖）
     */
    public function freezeForBatch(
        int $tenantId,
        int $userId,
        string $taskNo,
        string $billingBatchId,
        int $amount,
        string $idempotencyKey
    ): array {
        if ($amount <= 0) {
            return ['freeze_no' => '', 'billing_batch_id' => $billingBatchId, 'frozen_amount' => 0];
        }

        $existingFreeze = Db::name('credit_freeze')->where('billing_batch_id', $billingBatchId)->find();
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
            'freeze_no'        => $freezeNo,
            'billing_batch_id' => $billingBatchId,
            'tenant_id'        => $tenantId,
            'user_id'          => $userId,
            'task_no'          => $taskNo,
            'frozen_amount'    => $amount,
            'settled_amount'   => 0,
            'released_amount'  => 0,
            'status'           => 'frozen',
            'created_at'       => date('Y-m-d H:i:s'),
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
            "任务 {$taskNo} 批次 {$billingBatchId} 冻结预估积分",
            "freeze:{$billingBatchId}:{$idempotencyKey}"
        );

        return ['freeze_no' => $freezeNo, 'billing_batch_id' => $billingBatchId, 'frozen_amount' => $amount];
    }

    public function freezeForTask(
        int $tenantId,
        int $userId,
        string $taskNo,
        int $amount,
        string $idempotencyKey
    ): array {
        return $this->freezeForBatch($tenantId, $userId, $taskNo, 'BAT_' . $taskNo, $amount, $idempotencyKey);
    }

    /**
     * P1-015: 按独立 billing_batch_id 幂等结算（每轮重试独立扣费与独立退款，历史轮次永不覆盖）
     */
    public function settleBatch(
        string $billingBatchId,
        int $actualCredits,
        string $reason,
        string $idempotencyKey
    ): array {
        return Db::transaction(function () use ($billingBatchId, $actualCredits, $reason, $idempotencyKey) {
            $freeze = Db::name('credit_freeze')->where('billing_batch_id', $billingBatchId)->lock(true)->find();
            if (!$freeze) {
                return ['actual_credits' => 0, 'refunded_credits' => 0, 'already_settled' => true];
            }

            if ($freeze['status'] !== 'frozen') {
                return [
                    'actual_credits'   => (int)$freeze['settled_amount'],
                    'refunded_credits' => (int)$freeze['released_amount'],
                    'already_settled'  => true,
                ];
            }

            $taskNo = (string)$freeze['task_no'];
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
                    "任务 {$taskNo} 批次 {$billingBatchId} 结算消费 {$actual} 积分",
                    "consume:{$billingBatchId}:{$idempotencyKey}"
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
                    $reason ?: "任务 {$taskNo} 批次 {$billingBatchId} 退还冻结积分 {$refund}",
                    "refund:{$billingBatchId}:{$idempotencyKey}"
                );

                $refundIdem = "refund_rec:{$billingBatchId}";
                if (!Db::name('credit_refund')->where('idempotency_key', $refundIdem)->find()) {
                    Db::name('credit_refund')->insert([
                        'refund_no'        => IdGenerator::generate('RFD'),
                        'idempotency_key'  => $refundIdem,
                        'tenant_id'        => $tenantId,
                        'user_id'          => $userId,
                        'task_no'          => $taskNo,
                        'billing_batch_id' => $billingBatchId,
                        'refund_amount'    => $refund,
                        'reason'           => $reason ?: '任务失败或取消自动退还冻结积分',
                        'status'           => 'completed',
                        'created_at'       => date('Y-m-d H:i:s'),
                    ]);
                }
            }

            return [
                'billing_batch_id' => $billingBatchId,
                'actual_credits'   => $actual,
                'refunded_credits' => $refund,
                'already_settled'  => false,
            ];
        });
    }

    public function settleTask(
        string $taskNo,
        int $actualCredits,
        string $reason,
        string $idempotencyKey
    ): array {
        $latestBatch = Db::name('credit_freeze')->where('task_no', $taskNo)->order('id', 'desc')->value('billing_batch_id');
        if (!$latestBatch) {
            return ['actual_credits' => 0, 'refunded_credits' => 0, 'already_settled' => true];
        }
        return $this->settleBatch((string)$latestBatch, $actualCredits, $reason, $idempotencyKey);
    }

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
                "[操作员UID:{$adminUserId}] " . ($remark ?: '管理员积分调整'),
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

    /**
     * P1-008: 积分账本一致性对账校验
     */
    public function reconcileAccount(int $tenantId): array
    {
        $acc = $this->getAccount($tenantId);
        $activeFrozenSum = (int)Db::name('credit_freeze')
            ->where('tenant_id', $tenantId)
            ->where('status', 'frozen')
            ->sum('frozen_amount');
        $lastTx = Db::name('credit_transaction')
            ->where('tenant_id', $tenantId)
            ->order('id', 'desc')
            ->find();

        $balanceMatchesLastTx = $lastTx ? ((int)$lastTx['balance_after'] === $acc['available_credits']) : true;
        $frozenMatchesActive = ($activeFrozenSum === $acc['frozen_credits']);

        return [
            'tenant_id'               => $tenantId,
            'available_credits'       => $acc['available_credits'],
            'frozen_credits'          => $acc['frozen_credits'],
            'active_freeze_sum'       => $activeFrozenSum,
            'last_tx_balance_after'   => $lastTx ? (int)$lastTx['balance_after'] : $acc['available_credits'],
            'is_consistent'           => $balanceMatchesLastTx && $frozenMatchesActive,
            'balance_matches_last_tx' => $balanceMatchesLastTx,
            'frozen_matches_active'   => $frozenMatchesActive,
            'checked_at'              => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * P1-008: 账单流水 CSV 导出
     */
    public function exportTransactionsCsv(int $tenantId): string
    {
        $rows = Db::name('credit_transaction')
            ->where('tenant_id', $tenantId)
            ->order('id', 'desc')
            ->limit(2000)
            ->select()
            ->toArray();
        $lines = ["\xEF\xBB\xBF流水号,类型,变动积分,变动前可用,变动后可用,变动后冻结,关联单号,备注,时间"];
        foreach ($rows as $r) {
            $remark = str_replace(['"', "\r", "\n"], ['""', ' ', ' '], (string)$r['remark']);
            $lines[] = sprintf(
                '%s,%s,%d,%d,%d,%d,%s,"%s",%s',
                $r['tx_no'],
                $r['tx_type'],
                (int)$r['amount'],
                (int)$r['balance_before'],
                (int)$r['balance_after'],
                (int)$r['frozen_after'],
                (string)$r['ref_no'],
                $remark,
                $r['created_at']
            );
        }
        return implode("\n", $lines);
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
