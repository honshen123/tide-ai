-- ============================================================================
-- TIDE 潮汐 AI V1.1.1 第三轮加固增量迁移脚本（非破坏性）
-- 包含：P1-013 Worker回调Outbox表 + P1-015 多轮重试独立计费批次
-- ============================================================================

SET NAMES utf8mb4;

-- 1. P1-013: Worker 持久化回调 Outbox 表
CREATE TABLE IF NOT EXISTS `ai_worker_callback_outbox` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id` VARCHAR(128) NOT NULL COMMENT '全局唯一回调事件ID',
  `task_no` VARCHAR(64) NOT NULL,
  `subtask_no` VARCHAR(64) DEFAULT NULL,
  `target_service` VARCHAR(64) NOT NULL DEFAULT 'tide-php-backend',
  `request_path` VARCHAR(255) NOT NULL DEFAULT '/api/v1/internal/worker/callback',
  `target_url` VARCHAR(512) NOT NULL,
  `payload` LONGTEXT NOT NULL COMMENT '完整JSON回调载荷',
  `status` VARCHAR(24) NOT NULL DEFAULT 'pending' COMMENT 'pending|processing|succeeded|dead_letter',
  `retry_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `max_retries` INT UNSIGNED NOT NULL DEFAULT 8,
  `next_retry_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `locked_by` VARCHAR(64) DEFAULT NULL,
  `locked_until` DATETIME DEFAULT NULL,
  `last_error` TEXT DEFAULT NULL,
  `succeeded_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_wcb_event_id` (`event_id`),
  KEY `idx_wcb_poll` (`status`, `next_retry_at`),
  KEY `idx_wcb_task` (`task_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Worker回调事件持久化Outbox表';

-- 2. P1-015: credit_freeze 支持多轮重试独立 billing_batch_id（保留全部历史冻结记录不覆盖）
SET @col_fb := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credit_freeze' AND COLUMN_NAME = 'billing_batch_id'
);
SET @sql := IF(@col_fb = 0,
  'ALTER TABLE `credit_freeze` ADD COLUMN `billing_batch_id` VARCHAR(64) DEFAULT NULL COMMENT ''独立计费批次ID'' AFTER `freeze_no`',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

UPDATE `credit_freeze` SET `billing_batch_id` = CONCAT('BAT_LEGACY_', `id`) WHERE `billing_batch_id` IS NULL;

-- 将 uk_freeze_task(task_no) 替换为普通索引 + uk_freeze_batch(billing_batch_id)
SET @has_uk_task := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credit_freeze' AND INDEX_NAME = 'uk_freeze_task'
);
SET @sql := IF(@has_uk_task > 0,
  'ALTER TABLE `credit_freeze` DROP INDEX `uk_freeze_task`, ADD KEY `idx_freeze_task` (`task_no`)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_uk_batch := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credit_freeze' AND INDEX_NAME = 'uk_freeze_batch'
);
SET @sql := IF(@has_uk_batch = 0,
  'ALTER TABLE `credit_freeze` ADD UNIQUE KEY `uk_freeze_batch` (`billing_batch_id`)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. P1-015: ai_generation_subtask 增加 billing_batch_id 与 billed_in_batch_id（防已成功子任务重复扣费）
SET @col_sb := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_generation_subtask' AND COLUMN_NAME = 'billing_batch_id'
);
SET @sql := IF(@col_sb = 0,
  'ALTER TABLE `ai_generation_subtask`
     ADD COLUMN `billing_batch_id` VARCHAR(64) DEFAULT NULL COMMENT ''当前所属计费批次'' AFTER `unit_credits`,
     ADD COLUMN `billed_in_batch_id` VARCHAR(64) DEFAULT NULL COMMENT ''已结算扣费批次(防重扣)'' AFTER `billing_batch_id`',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4. P1-015: credit_refund 增加 billing_batch_id（支持多轮部分失败各自独立退款不覆盖历史）
SET @col_rb := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credit_refund' AND COLUMN_NAME = 'billing_batch_id'
);
SET @sql := IF(@col_rb = 0,
  'ALTER TABLE `credit_refund` ADD COLUMN `billing_batch_id` VARCHAR(64) DEFAULT NULL AFTER `task_no`',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 5. P1-015: ai_generation_task 增加 current_billing_batch_id
SET @col_tb := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_generation_task' AND COLUMN_NAME = 'current_billing_batch_id'
);
SET @sql := IF(@col_tb = 0,
  'ALTER TABLE `ai_generation_task` ADD COLUMN `current_billing_batch_id` VARCHAR(64) DEFAULT NULL AFTER `price_version`',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
