-- ============================================================================
-- TIDE 潮汐 AI V1.1 P0/P1 安全与可靠性加固数据库迁移脚本
-- 安全幂等设计：禁止删除生产数据，全部使用 IF NOT EXISTS / 安全增量变更
-- ============================================================================

SET NAMES utf8mb4;

-- 1. P0-005: 管理员首次登录强制修改密码标记
SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sys_user' AND COLUMN_NAME = 'must_change_password'
);
SET @sql := IF(@col_exists = 0,
  'ALTER TABLE `sys_user` ADD COLUMN `must_change_password` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''首次登录强制修改密码'' AFTER `is_super_admin`',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. P1-001: 数据库 Outbox 可靠投递表
CREATE TABLE IF NOT EXISTS `task_outbox` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id` VARCHAR(64) NOT NULL COMMENT '全局唯一事件ID(防重复投递)',
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `task_id` BIGINT UNSIGNED NOT NULL,
  `task_no` VARCHAR(64) NOT NULL,
  `event_type` VARCHAR(48) NOT NULL DEFAULT 'task.dispatch' COMMENT 'task.dispatch|task.retry|task.cancel',
  `payload` LONGTEXT NOT NULL COMMENT 'JSON任务投递载荷',
  `status` VARCHAR(24) NOT NULL DEFAULT 'pending' COMMENT 'pending|dispatched|failed|dead_letter',
  `retry_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `max_retries` INT UNSIGNED NOT NULL DEFAULT 5,
  `next_retry_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `dispatched_at` DATETIME DEFAULT NULL,
  `last_error` TEXT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_outbox_event_id` (`event_id`),
  KEY `idx_outbox_poll` (`status`, `next_retry_at`),
  KEY `idx_outbox_task` (`task_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='任务可靠投递Outbox表';

-- 3. P1-003: Worker 回调幂等事件去重表
CREATE TABLE IF NOT EXISTS `task_callback_event` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id` VARCHAR(128) NOT NULL,
  `task_no` VARCHAR(64) NOT NULL,
  `subtask_no` VARCHAR(64) DEFAULT NULL,
  `event_type` VARCHAR(32) NOT NULL,
  `worker_id` VARCHAR(64) DEFAULT NULL,
  `payload_hash` VARCHAR(64) NOT NULL,
  `processed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cb_event_id` (`event_id`),
  KEY `idx_cb_task_no` (`task_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Worker回调幂等事件表';

-- 4. P1-004: 任务状态机迁移审计表
CREATE TABLE IF NOT EXISTS `task_state_audit` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `task_id` BIGINT UNSIGNED NOT NULL,
  `task_no` VARCHAR(64) NOT NULL,
  `subtask_id` BIGINT UNSIGNED DEFAULT NULL,
  `old_status` VARCHAR(32) NOT NULL,
  `new_status` VARCHAR(32) NOT NULL,
  `operator_id` BIGINT UNSIGNED DEFAULT NULL,
  `operator_source` VARCHAR(32) NOT NULL COMMENT 'user|admin|worker|system|outbox',
  `reason` VARCHAR(255) DEFAULT NULL,
  `event_id` VARCHAR(128) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_state_audit_task` (`task_id`, `created_at`),
  KEY `idx_state_audit_task_no` (`task_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='任务状态迁移审计表';

-- 5. P1-007 & P1-009: 任务价格快照与估算/实际成本字段
SET @col_snap := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_generation_task' AND COLUMN_NAME = 'price_snapshot_json'
);
SET @sql := IF(@col_snap = 0,
  'ALTER TABLE `ai_generation_task`
     ADD COLUMN `price_snapshot_json` JSON DEFAULT NULL COMMENT ''创建时价格快照'' AFTER `params_json`,
     ADD COLUMN `price_version` VARCHAR(32) DEFAULT ''v1'' COMMENT ''价格版本'' AFTER `price_snapshot_json`,
     ADD COLUMN `estimated_model_cost` DECIMAL(12,4) NOT NULL DEFAULT 0.0000 COMMENT ''预估模型成本'' AFTER `refunded_credits`,
     ADD COLUMN `actual_model_cost` DECIMAL(12,4) NOT NULL DEFAULT 0.0000 COMMENT ''实际模型成本'' AFTER `estimated_model_cost`,
     ADD COLUMN `cost_is_estimated` TINYINT(1) NOT NULL DEFAULT 1 COMMENT ''1估算成本 0供应商真实账单'' AFTER `actual_model_cost`',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 6. P1-007: 为全部种子模型补充精确 (model_id, task_type, resolution) 定价，支持严禁兜底的精确匹配
INSERT IGNORE INTO `ai_model_price` (`model_id`, `task_type`, `resolution`, `credits_per_unit`, `provider_unit_cost`, `platform_fee_rate`, `status`) VALUES
(1, 'image_gen', '1K', 10, 0.2000, 0.3000, 1),
(1, 'image_gen', '2K', 16, 0.3200, 0.3000, 1),
(1, 'image_gen', '4K', 28, 0.5500, 0.3000, 1),
(1, 'product_set', '1K', 10, 0.2000, 0.3000, 1),
(1, 'product_set', '2K', 16, 0.3200, 0.3000, 1),
(1, 'product_set', '4K', 28, 0.5500, 0.3000, 1),
(1, 'detail_page', '1K', 12, 0.2200, 0.3000, 1),
(1, 'detail_page', '2K', 18, 0.3400, 0.3000, 1),
(1, 'sku_batch', '1K', 10, 0.2000, 0.3000, 1),
(1, 'sku_batch', '2K', 16, 0.3200, 0.3000, 1),
(1, 'replicate', '1K', 12, 0.2200, 0.3000, 1),
(1, 'replicate', '2K', 18, 0.3400, 0.3000, 1),
(2, 'image_gen', '1K', 6, 0.1200, 0.2500, 1),
(2, 'image_gen', '2K', 10, 0.2000, 0.2500, 1),
(2, 'product_set', '1K', 6, 0.1200, 0.2500, 1),
(2, 'sku_batch', '1K', 6, 0.1200, 0.2500, 1),
(3, 'image_gen', '1K', 12, 0.2500, 0.3000, 1),
(3, 'image_gen', '2K', 20, 0.4000, 0.3000, 1),
(7, 'image_gen', '1K', 5, 0.0000, 0.0000, 1),
(7, 'image_gen', '2K', 8, 0.0000, 0.0000, 1),
(7, 'image_gen', '4K', 12, 0.0000, 0.0000, 1),
(7, 'product_set', '1K', 5, 0.0000, 0.0000, 1),
(7, 'product_set', '2K', 8, 0.0000, 0.0000, 1),
(7, 'detail_page', '1K', 5, 0.0000, 0.0000, 1),
(7, 'sku_batch', '1K', 5, 0.0000, 0.0000, 1),
(7, 'replicate', '1K', 5, 0.0000, 0.0000, 1);

-- 7. P1-010: 细粒度 RBAC 权限码矩阵
INSERT IGNORE INTO `sys_permission` (`code`, `name`, `module`, `http_method`, `route_pattern`) VALUES
('admin:dashboard:view', '控制台统计查看', 'admin', 'GET', '/api/v1/admin/statistics'),
('admin:tenant:view', '商家租户查看', 'admin', 'GET', '/api/v1/admin/tenants'),
('admin:tenant:audit', '商家租户审核', 'admin', 'PUT', '/api/v1/admin/tenants/:id'),
('admin:tenant:edit', '商家租户编辑', 'admin', 'PUT', '/api/v1/admin/tenants/:id'),
('admin:tenant:disable', '商家租户启停', 'admin', 'PUT', '/api/v1/admin/tenants/:id'),
('admin:user:view', '平台用户查看', 'admin', 'GET', '/api/v1/admin/users'),
('admin:user:create', '平台用户创建', 'admin', 'POST', '/api/v1/admin/users'),
('admin:user:edit', '平台用户编辑', 'admin', 'PUT', '/api/v1/admin/users/:id'),
('admin:user:disable', '平台用户启停', 'admin', 'PUT', '/api/v1/admin/users/:id'),
('admin:model:view', '模型配置查看', 'admin', 'GET', '/api/v1/admin/models'),
('admin:model:manage', '模型配置与密钥管理', 'admin', '*', '/api/v1/admin/models*'),
('admin:task:view', '全平台任务查看', 'admin', 'GET', '/api/v1/admin/tasks'),
('admin:task:retry', '全平台任务重试', 'admin', 'POST', '/api/v1/admin/tasks/:taskNo/retry'),
('admin:task:cancel', '全平台任务取消', 'admin', 'POST', '/api/v1/admin/tasks/:taskNo/cancel'),
('admin:credit:view', '积分账本查看', 'admin', 'GET', '/api/v1/admin/credits'),
('admin:credit:adjust', '积分人工调账', 'admin', 'POST', '/api/v1/admin/credits/adjust'),
('admin:order:view', '订单与套餐查看', 'admin', 'GET', '/api/v1/admin/orders'),
('admin:order:refund', '订单退款审核', 'admin', 'POST', '/api/v1/admin/orders/:orderNo/refund'),
('admin:system:view', '系统配置与日志查看', 'admin', 'GET', '/api/v1/admin/settings'),
('admin:system:edit', '系统配置修改', 'admin', 'PUT', '/api/v1/admin/settings');

-- 为 super_admin (role_id=1) 授予全部细粒度权限
INSERT IGNORE INTO `sys_role_permission` (`role_id`, `permission_id`)
SELECT 1, id FROM `sys_permission`;

-- 新增只读任务运营角色 (ops_task_viewer)，用于验证最小权限与越权拦截
INSERT IGNORE INTO `sys_role` (`code`, `name`, `description`, `is_system`, `status`) VALUES
('ops_task_viewer', '任务查看专员', '仅拥有任务查看权限，严禁修改模型、调账或系统配置', 1, 1);

INSERT IGNORE INTO `sys_role_permission` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `sys_role` r, `sys_permission` p
WHERE r.code = 'ops_task_viewer' AND p.code IN ('admin:task:view', 'admin:dashboard:view');

-- 8. P1-012 & 第五阶段: 私有素材默认标志 + 短时一次性下载/SSE授权凭证表
SET @col_pub := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'asset_file' AND COLUMN_NAME = 'is_public'
);
SET @sql := IF(@col_pub = 0,
  'ALTER TABLE `asset_file` ADD COLUMN `is_public` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''0默认私有 1用户主动公开'' AFTER `status`',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS `asset_download_token` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `token_hash` VARCHAR(64) NOT NULL COMMENT 'SHA256(token)不存明文',
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `resource_type` VARCHAR(24) NOT NULL COMMENT 'asset|asset_batch|task_zip|task_stream',
  `resource_id` VARCHAR(255) NOT NULL COMMENT '素材ID/任务号/批量ID列表',
  `max_uses` INT UNSIGNED NOT NULL DEFAULT 1,
  `used_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `expires_at` DATETIME NOT NULL,
  `revoked_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_dl_token_hash` (`token_hash`),
  KEY `idx_dl_tenant_exp` (`tenant_id`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='短时一次性下载与SSE授权凭证表';

-- 9. 在线会话管理表（支持设备管理与强制下线）
CREATE TABLE IF NOT EXISTS `sys_user_session` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `jti` VARCHAR(64) NOT NULL,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `ip` VARCHAR(64) NOT NULL,
  `device_info` VARCHAR(128) DEFAULT NULL,
  `user_agent` VARCHAR(512) DEFAULT NULL,
  `expires_at` DATETIME NOT NULL,
  `revoked_at` DATETIME DEFAULT NULL,
  `last_active_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_session_jti` (`jti`),
  KEY `idx_session_tenant_user` (`tenant_id`, `user_id`, `revoked_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='用户在线设备会话表';

-- 10. 系统配置增加 SSRF 白名单配置项
INSERT IGNORE INTO `system_config` (`config_group`, `config_key`, `config_value`, `value_type`, `description`) VALUES
('ai', 'ai_provider_allowed_domains', 'ark.cn-beijing.volces.com,ark.ap-southeast.bytepluses.com,api.openai.com,dashscope.aliyuncs.com,api.deepseek.com,api.klingai.com,api.runwayml.com', 'string', '允许的模型供应商HTTPS域名白名单(逗号分隔)');
