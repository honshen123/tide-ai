-- ============================================================================
-- TIDE 潮汐 AI V1.1.2 生产发布前增量迁移脚本（幂等、非破坏性）
-- 1. P1-018: 统一回调 Outbox 架构 —— 唯一真实数据源为 Worker 共享卷 SQLite WAL，
--    清理无实际读写用途的冗余 MySQL 表 ai_worker_callback_outbox
-- 2. P1-021: 兜底检查历史 credit_freeze 批次号与索引完整性（不删除任何业务列）
-- ============================================================================

SET NAMES utf8mb4;

-- 1. P1-018: 删除未使用的冗余 MySQL Outbox 表（唯一数据源为 SQLite WAL）
DROP TABLE IF EXISTS `ai_worker_callback_outbox`;

-- 2. P1-021: 保障所有历史与新增冻结记录均具备非空 billing_batch_id
UPDATE `credit_freeze`
SET `billing_batch_id` = CONCAT('BAT_LEGACY_', `id`)
WHERE `billing_batch_id` IS NULL OR `billing_batch_id` = '';

-- 3. 确保 credit_refund.billing_batch_id 存在索引便于按批次对账
SET @has_idx_ref_batch := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credit_refund' AND INDEX_NAME = 'idx_refund_batch'
);
SET @sql := IF(@has_idx_ref_batch = 0,
  'ALTER TABLE `credit_refund` ADD KEY `idx_refund_batch` (`billing_batch_id`)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
