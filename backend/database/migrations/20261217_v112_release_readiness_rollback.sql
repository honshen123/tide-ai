-- ============================================================================
-- TIDE 潮汐 AI V1.1.2 回滚脚本（严格遵循生产非破坏性原则）
-- 策略说明（P1-021）：
--   - 所有涉及积分批次/账本的业务字段（billing_batch_id, billed_in_batch_id,
--     current_billing_batch_id 等）均属于不可逆业务数据字段，严禁 DROP COLUMN；
--     若发生业务问题一律采用前向修复（Forward-Fix）。
--   - 本回滚脚本仅安全移除新增普通索引，不触碰任何历史业务数据。
-- ============================================================================

SET NAMES utf8mb4;

SET @has_idx_ref_batch := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credit_refund' AND INDEX_NAME = 'idx_refund_batch'
);
SET @sql := IF(@has_idx_ref_batch > 0,
  'ALTER TABLE `credit_refund` DROP INDEX `idx_refund_batch`',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
