-- ============================================================================
-- TIDE 潮汐 AI 电商内容工作台 - 完整数据库建表脚本 (MySQL 8.0 / InnoDB)
-- 包含全部 47 张核心业务表、索引、唯一约束与外键关系
-- ============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ============================================================================
-- 一、基础业务与多租户 RBAC (9 张表)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `sys_tenant` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_code` VARCHAR(32) NOT NULL COMMENT '租户编码',
  `name` VARCHAR(128) NOT NULL COMMENT '商家/租户名称',
  `contact_name` VARCHAR(64) DEFAULT NULL COMMENT '联系人',
  `contact_phone` VARCHAR(32) DEFAULT NULL COMMENT '联系电话',
  `contact_email` VARCHAR(128) DEFAULT NULL COMMENT '联系邮箱',
  `industry` VARCHAR(64) DEFAULT '电商零售' COMMENT '主营类目',
  `audit_status` VARCHAR(20) NOT NULL DEFAULT 'approved' COMMENT 'pending|approved|rejected',
  `plan_id` BIGINT UNSIGNED DEFAULT NULL COMMENT '当前套餐ID',
  `plan_expire_at` DATETIME DEFAULT NULL COMMENT '套餐到期时间',
  `storage_quota_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 5368709120 COMMENT '存储配额(字节,默认5GB)',
  `storage_used_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '已用存储(字节)',
  `max_concurrency` INT UNSIGNED NOT NULL DEFAULT 3 COMMENT '最大并发任务数',
  `max_members` INT UNSIGNED NOT NULL DEFAULT 5 COMMENT '最大成员数',
  `status` TINYINT NOT NULL DEFAULT 1 COMMENT '1正常 0禁用',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tenant_code` (`tenant_code`),
  KEY `idx_tenant_status` (`status`, `audit_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='多租户/商家表';

CREATE TABLE IF NOT EXISTS `sys_user` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id` BIGINT UNSIGNED NOT NULL COMMENT '所属默认租户ID',
  `username` VARCHAR(64) NOT NULL COMMENT '登录账号',
  `email` VARCHAR(128) NOT NULL COMMENT '邮箱',
  `phone` VARCHAR(32) DEFAULT NULL COMMENT '手机号',
  `password_hash` VARCHAR(255) NOT NULL COMMENT 'bcrypt密码哈希',
  `nickname` VARCHAR(64) NOT NULL COMMENT '昵称',
  `avatar` VARCHAR(512) DEFAULT NULL COMMENT '头像URL',
  `is_super_admin` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '是否平台超管',
  `last_login_at` DATETIME DEFAULT NULL,
  `last_login_ip` VARCHAR(64) DEFAULT NULL,
  `last_checkin_date` DATE DEFAULT NULL COMMENT '上次签到日期',
  `status` TINYINT NOT NULL DEFAULT 1 COMMENT '1正常 0禁用',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_user_username` (`username`),
  UNIQUE KEY `uk_user_email` (`email`),
  KEY `idx_user_tenant` (`tenant_id`),
  CONSTRAINT `fk_user_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `sys_tenant` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='系统用户表';

CREATE TABLE IF NOT EXISTS `sys_tenant_user` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `is_owner` TINYINT(1) NOT NULL DEFAULT 0,
  `member_role` VARCHAR(32) NOT NULL DEFAULT 'member' COMMENT 'owner|admin|operator|member',
  `status` TINYINT NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tenant_user` (`tenant_id`, `user_id`),
  KEY `idx_tu_user` (`user_id`),
  CONSTRAINT `fk_tu_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `sys_tenant` (`id`),
  CONSTRAINT `fk_tu_user` FOREIGN KEY (`user_id`) REFERENCES `sys_user` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='租户成员关系表';

CREATE TABLE IF NOT EXISTS `sys_role` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id` BIGINT UNSIGNED DEFAULT NULL COMMENT 'NULL为平台内置角色',
  `code` VARCHAR(64) NOT NULL COMMENT '角色标识',
  `name` VARCHAR(64) NOT NULL COMMENT '角色名称',
  `description` VARCHAR(255) DEFAULT NULL,
  `is_system` TINYINT(1) NOT NULL DEFAULT 0,
  `status` TINYINT NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_role_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='RBAC角色表';

CREATE TABLE IF NOT EXISTS `sys_permission` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(128) NOT NULL COMMENT '权限标识如 admin:models:manage',
  `name` VARCHAR(128) NOT NULL,
  `module` VARCHAR(64) NOT NULL,
  `http_method` VARCHAR(16) DEFAULT '*',
  `route_pattern` VARCHAR(255) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_perm_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='RBAC权限表';

CREATE TABLE IF NOT EXISTS `sys_role_permission` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `role_id` BIGINT UNSIGNED NOT NULL,
  `permission_id` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_role_perm` (`role_id`, `permission_id`),
  CONSTRAINT `fk_rp_role` FOREIGN KEY (`role_id`) REFERENCES `sys_role` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rp_perm` FOREIGN KEY (`permission_id`) REFERENCES `sys_permission` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='角色权限关联表';

CREATE TABLE IF NOT EXISTS `sys_user_role` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `role_id` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_user_role` (`user_id`, `role_id`),
  CONSTRAINT `fk_ur_user` FOREIGN KEY (`user_id`) REFERENCES `sys_user` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ur_role` FOREIGN KEY (`role_id`) REFERENCES `sys_role` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='用户角色关联表';

CREATE TABLE IF NOT EXISTS `sys_login_log` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id` BIGINT UNSIGNED DEFAULT NULL,
  `user_id` BIGINT UNSIGNED DEFAULT NULL,
  `username` VARCHAR(64) NOT NULL,
  `ip` VARCHAR(64) NOT NULL,
  `user_agent` VARCHAR(512) DEFAULT NULL,
  `device_info` VARCHAR(128) DEFAULT NULL,
  `login_status` VARCHAR(16) NOT NULL COMMENT 'success|failed',
  `message` VARCHAR(255) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_login_user` (`user_id`, `created_at`),
  KEY `idx_login_ip` (`ip`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='登录日志表';

CREATE TABLE IF NOT EXISTS `sys_operation_log` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id` BIGINT UNSIGNED DEFAULT NULL,
  `user_id` BIGINT UNSIGNED DEFAULT NULL,
  `module` VARCHAR(64) NOT NULL,
  `action` VARCHAR(64) NOT NULL,
  `http_method` VARCHAR(16) NOT NULL,
  `path` VARCHAR(255) NOT NULL,
  `ip` VARCHAR(64) DEFAULT NULL,
  `request_summary` JSON DEFAULT NULL,
  `response_code` INT NOT NULL DEFAULT 200,
  `duration_ms` INT UNSIGNED DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_oplog_tenant_time` (`tenant_id`, `created_at`),
  KEY `idx_oplog_user_time` (`user_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='操作审计日志表';

-- ============================================================================
-- 二、AI 模型服务中心 (5 张表)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `ai_provider` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(64) NOT NULL COMMENT 'seedream|openai_compatible|video_generic|verification_sandbox',
  `name` VARCHAR(128) NOT NULL,
  `adapter_class` VARCHAR(128) NOT NULL COMMENT 'Python适配器标识',
  `api_base_url` VARCHAR(512) DEFAULT NULL,
  `api_key_encrypted` TEXT DEFAULT NULL COMMENT 'AES-256-GCM加密后的API Key',
  `api_key_masked` VARCHAR(64) DEFAULT NULL COMMENT '脱敏显示如 sk-****1234',
  `auth_type` VARCHAR(32) NOT NULL DEFAULT 'bearer' COMMENT 'bearer|header|none',
  `extra_headers` JSON DEFAULT NULL,
  `is_sandbox` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '是否仅限验证的沙箱模拟适配器',
  `timeout_seconds` INT UNSIGNED NOT NULL DEFAULT 120,
  `max_concurrency` INT UNSIGNED NOT NULL DEFAULT 10,
  `weight` INT UNSIGNED NOT NULL DEFAULT 100 COMMENT '负载均衡权重',
  `status` TINYINT NOT NULL DEFAULT 1,
  `last_test_at` DATETIME DEFAULT NULL,
  `last_test_status` VARCHAR(20) DEFAULT NULL,
  `last_test_message` VARCHAR(512) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_provider_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='AI模型服务商表';

CREATE TABLE IF NOT EXISTS `ai_model` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `provider_id` BIGINT UNSIGNED NOT NULL,
  `model_code` VARCHAR(128) NOT NULL COMMENT '平台内唯一模型标识',
  `provider_model_name` VARCHAR(128) NOT NULL COMMENT '服务商实际model参数名',
  `display_name` VARCHAR(128) NOT NULL COMMENT '前端展示名如 Seedream 5.0 Pro',
  `model_type` VARCHAR(32) NOT NULL COMMENT 'text|image_gen|image_vision|prompt_opt|video_gen',
  `description` VARCHAR(512) DEFAULT NULL,
  `capabilities` JSON DEFAULT NULL COMMENT '支持的分辨率、比例、最大参考图数等',
  `is_default` TINYINT(1) NOT NULL DEFAULT 0,
  `is_sandbox` TINYINT(1) NOT NULL DEFAULT 0,
  `max_concurrency` INT UNSIGNED NOT NULL DEFAULT 10,
  `timeout_seconds` INT UNSIGNED NOT NULL DEFAULT 120,
  `weight` INT UNSIGNED NOT NULL DEFAULT 100,
  `sort_order` INT NOT NULL DEFAULT 0,
  `status` TINYINT NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_model_code` (`model_code`),
  KEY `idx_model_type_status` (`model_type`, `status`),
  CONSTRAINT `fk_model_provider` FOREIGN KEY (`provider_id`) REFERENCES `ai_provider` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='AI模型表';

CREATE TABLE IF NOT EXISTS `ai_model_config` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `model_id` BIGINT UNSIGNED NOT NULL,
  `config_key` VARCHAR(64) NOT NULL,
  `config_value` TEXT NOT NULL,
  `description` VARCHAR(255) DEFAULT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_model_config_key` (`model_id`, `config_key`),
  CONSTRAINT `fk_mcfg_model` FOREIGN KEY (`model_id`) REFERENCES `ai_model` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='AI模型扩展配置表';

CREATE TABLE IF NOT EXISTS `ai_model_price` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `model_id` BIGINT UNSIGNED NOT NULL,
  `task_type` VARCHAR(32) NOT NULL DEFAULT 'default' COMMENT 'default|image_gen|product_set|detail_page|sku_batch|replicate|video_gen',
  `resolution` VARCHAR(16) NOT NULL DEFAULT '1K' COMMENT '1K|2K|4K|720p|1080p',
  `credits_per_unit` INT UNSIGNED NOT NULL DEFAULT 10 COMMENT '单张/单位积分单价',
  `provider_unit_cost` DECIMAL(12,4) NOT NULL DEFAULT 0.0000 COMMENT '上游成本(人民币)',
  `platform_fee_rate` DECIMAL(6,4) NOT NULL DEFAULT 0.2000 COMMENT '平台服务费率',
  `status` TINYINT NOT NULL DEFAULT 1,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_model_price_dim` (`model_id`, `task_type`, `resolution`),
  CONSTRAINT `fk_mprice_model` FOREIGN KEY (`model_id`) REFERENCES `ai_model` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='AI模型积分定价表';

CREATE TABLE IF NOT EXISTS `ai_model_call_log` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id` BIGINT UNSIGNED DEFAULT NULL,
  `user_id` BIGINT UNSIGNED DEFAULT NULL,
  `task_no` VARCHAR(64) DEFAULT NULL,
  `provider_code` VARCHAR(64) NOT NULL,
  `model_code` VARCHAR(128) NOT NULL,
  `call_type` VARCHAR(32) NOT NULL COMMENT 'image_gen|text|vision|video_gen|test',
  `request_payload` JSON DEFAULT NULL,
  `response_summary` JSON DEFAULT NULL,
  `http_status` INT DEFAULT NULL,
  `latency_ms` INT UNSIGNED DEFAULT 0,
  `estimated_cost` DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
  `is_success` TINYINT(1) NOT NULL DEFAULT 0,
  `error_code` VARCHAR(64) DEFAULT NULL,
  `error_message` TEXT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_call_tenant_time` (`tenant_id`, `created_at`),
  KEY `idx_call_model_time` (`model_code`, `created_at`),
  KEY `idx_call_task` (`task_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='AI模型调用日志表';

-- ============================================================================
-- 三、AI 创作、Agent、技能与生成任务 (8 张表)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `ai_agent` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(64) NOT NULL,
  `name` VARCHAR(128) NOT NULL,
  `description` VARCHAR(512) DEFAULT NULL,
  `system_prompt` TEXT NOT NULL,
  `default_model_code` VARCHAR(128) DEFAULT NULL,
  `allowed_tools` JSON DEFAULT NULL,
  `status` TINYINT NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_agent_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='AI Agent配置表';

CREATE TABLE IF NOT EXISTS `ai_skill` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(64) NOT NULL,
  `name` VARCHAR(128) NOT NULL,
  `category` VARCHAR(32) NOT NULL COMMENT 'analysis|generation|copywriting|translation',
  `description` VARCHAR(512) DEFAULT NULL,
  `prompt_template` TEXT NOT NULL,
  `input_schema` JSON DEFAULT NULL,
  `icon` VARCHAR(64) DEFAULT NULL,
  `sort_order` INT NOT NULL DEFAULT 0,
  `status` TINYINT NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_skill_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='AI技能表';

CREATE TABLE IF NOT EXISTS `ai_prompt_template` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id` BIGINT UNSIGNED DEFAULT NULL COMMENT 'NULL为官方精选模板',
  `category` VARCHAR(64) NOT NULL COMMENT 'image_gen|product_set|detail_page|sku_batch|replicate|video',
  `title` VARCHAR(128) NOT NULL,
  `description` VARCHAR(512) DEFAULT NULL,
  `prompt_content` TEXT NOT NULL,
  `style_tag` VARCHAR(64) DEFAULT NULL,
  `platform_tag` VARCHAR(64) DEFAULT NULL,
  `cover_url` VARCHAR(512) DEFAULT NULL,
  `default_params` JSON DEFAULT NULL,
  `usage_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `is_featured` TINYINT(1) NOT NULL DEFAULT 0,
  `status` TINYINT NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_tpl_category` (`category`, `is_featured`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='创作提示词模板表';

CREATE TABLE IF NOT EXISTS `ai_conversation` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `conversation_no` VARCHAR(64) NOT NULL,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `mode` VARCHAR(32) NOT NULL DEFAULT 'create' COMMENT 'create|operate',
  `agent_code` VARCHAR(64) DEFAULT 'tide_ecommerce_agent',
  `title` VARCHAR(255) NOT NULL DEFAULT '新对话',
  `context_json` JSON DEFAULT NULL,
  `status` TINYINT NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_conv_no` (`conversation_no`),
  KEY `idx_conv_tenant_user` (`tenant_id`, `user_id`, `updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='AI对话会话表';

CREATE TABLE IF NOT EXISTS `ai_message` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `conversation_id` BIGINT UNSIGNED NOT NULL,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `role` VARCHAR(20) NOT NULL COMMENT 'user|assistant|system|tool',
  `content` TEXT NOT NULL,
  `skill_code` VARCHAR(64) DEFAULT NULL,
  `attachments_json` JSON DEFAULT NULL COMMENT '引用的资产ID或图片列表',
  `structured_plan_json` JSON DEFAULT NULL COMMENT 'Agent解析出的任务规划',
  `linked_task_no` VARCHAR(64) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_msg_conv` (`conversation_id`, `created_at`),
  CONSTRAINT `fk_msg_conv` FOREIGN KEY (`conversation_id`) REFERENCES `ai_conversation` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='AI对话消息表';

CREATE TABLE IF NOT EXISTS `ai_generation_task` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `task_no` VARCHAR(64) NOT NULL COMMENT '不可预测唯一任务号',
  `idempotency_key` VARCHAR(128) NOT NULL COMMENT '请求幂等键',
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `task_type` VARCHAR(32) NOT NULL COMMENT 'image_gen|product_set|detail_page|sku_batch|replicate|video_gen',
  `title` VARCHAR(255) DEFAULT NULL,
  `model_id` BIGINT UNSIGNED NOT NULL,
  `model_code` VARCHAR(128) NOT NULL,
  `prompt` TEXT NOT NULL,
  `input_assets_json` JSON DEFAULT NULL,
  `params_json` JSON NOT NULL,
  `priority` INT NOT NULL DEFAULT 5 COMMENT '1高 5普通 10低',
  `total_count` INT UNSIGNED NOT NULL DEFAULT 1,
  `completed_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `failed_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `progress` TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0-100',
  `estimated_credits` INT UNSIGNED NOT NULL DEFAULT 0,
  `actual_credits` INT UNSIGNED NOT NULL DEFAULT 0,
  `refunded_credits` INT UNSIGNED NOT NULL DEFAULT 0,
  `status` VARCHAR(32) NOT NULL DEFAULT 'queued' COMMENT 'pending|queued|processing|succeeded|partial_success|failed|cancelled|refunding',
  `is_sandbox_output` TINYINT(1) NOT NULL DEFAULT 0,
  `error_code` VARCHAR(64) DEFAULT NULL,
  `error_message` TEXT DEFAULT NULL,
  `started_at` DATETIME DEFAULT NULL,
  `finished_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_task_no` (`task_no`),
  UNIQUE KEY `uk_task_idempotency` (`tenant_id`, `idempotency_key`),
  KEY `idx_task_tenant_status` (`tenant_id`, `status`, `created_at`),
  KEY `idx_task_user_time` (`user_id`, `created_at`),
  KEY `idx_task_type_time` (`task_type`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='AI生成主任务表';

CREATE TABLE IF NOT EXISTS `ai_generation_subtask` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `task_id` BIGINT UNSIGNED NOT NULL,
  `task_no` VARCHAR(64) NOT NULL,
  `subtask_no` VARCHAR(64) NOT NULL,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `seq_index` INT UNSIGNED NOT NULL DEFAULT 0,
  `slot_type` VARCHAR(64) DEFAULT 'main' COMMENT 'main|selling_point|scene|model|feature|promo|detail_section|sku|video',
  `slot_label` VARCHAR(128) DEFAULT NULL,
  `sku_code` VARCHAR(64) DEFAULT NULL,
  `prompt` TEXT NOT NULL,
  `params_json` JSON DEFAULT NULL,
  `unit_credits` INT UNSIGNED NOT NULL DEFAULT 0,
  `retry_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `status` VARCHAR(32) NOT NULL DEFAULT 'queued' COMMENT 'queued|processing|succeeded|failed|cancelled',
  `error_code` VARCHAR(64) DEFAULT NULL,
  `error_message` TEXT DEFAULT NULL,
  `started_at` DATETIME DEFAULT NULL,
  `finished_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_subtask_no` (`subtask_no`),
  KEY `idx_subtask_task` (`task_id`, `seq_index`),
  KEY `idx_subtask_tenant_status` (`tenant_id`, `status`),
  CONSTRAINT `fk_subtask_task` FOREIGN KEY (`task_id`) REFERENCES `ai_generation_task` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='AI生成子任务表';

CREATE TABLE IF NOT EXISTS `ai_generation_result` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `task_id` BIGINT UNSIGNED NOT NULL,
  `subtask_id` BIGINT UNSIGNED NOT NULL,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `asset_file_id` BIGINT UNSIGNED DEFAULT NULL,
  `result_type` VARCHAR(32) NOT NULL DEFAULT 'image' COMMENT 'image|video|text|analysis',
  `slot_type` VARCHAR(64) DEFAULT NULL,
  `slot_label` VARCHAR(128) DEFAULT NULL,
  `sku_code` VARCHAR(64) DEFAULT NULL,
  `file_url` VARCHAR(512) DEFAULT NULL,
  `preview_url` VARCHAR(512) DEFAULT NULL,
  `thumbnail_url` VARCHAR(512) DEFAULT NULL,
  `width` INT UNSIGNED DEFAULT NULL,
  `height` INT UNSIGNED DEFAULT NULL,
  `mime_type` VARCHAR(64) DEFAULT NULL,
  `file_size` BIGINT UNSIGNED DEFAULT 0,
  `is_sandbox_output` TINYINT(1) NOT NULL DEFAULT 0,
  `metadata_json` JSON DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_result_task` (`task_id`),
  KEY `idx_result_tenant` (`tenant_id`, `created_at`),
  CONSTRAINT `fk_result_task` FOREIGN KEY (`task_id`) REFERENCES `ai_generation_task` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_result_subtask` FOREIGN KEY (`subtask_id`) REFERENCES `ai_generation_subtask` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='AI生成结果表';

-- ============================================================================
-- 四、资产库管理 (5 张表)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `asset_folder` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `parent_id` BIGINT UNSIGNED DEFAULT NULL,
  `name` VARCHAR(128) NOT NULL,
  `sort_order` INT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_folder_tenant` (`tenant_id`, `parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='资产文件夹表';

CREATE TABLE IF NOT EXISTS `asset_file` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `file_no` VARCHAR(64) NOT NULL,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `folder_id` BIGINT UNSIGNED DEFAULT NULL,
  `category` VARCHAR(32) NOT NULL DEFAULT 'upload' COMMENT 'product|scene|character|generated|detail_page|sku|video|upload',
  `original_name` VARCHAR(255) NOT NULL,
  `storage_driver` VARCHAR(32) NOT NULL DEFAULT 'local' COMMENT 'local|s3',
  `storage_key` VARCHAR(512) NOT NULL,
  `preview_key` VARCHAR(512) DEFAULT NULL,
  `thumbnail_key` VARCHAR(512) DEFAULT NULL,
  `file_url` VARCHAR(512) NOT NULL,
  `preview_url` VARCHAR(512) DEFAULT NULL,
  `thumbnail_url` VARCHAR(512) DEFAULT NULL,
  `mime_type` VARCHAR(128) NOT NULL,
  `extension` VARCHAR(16) NOT NULL,
  `file_size` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `width` INT UNSIGNED DEFAULT NULL,
  `height` INT UNSIGNED DEFAULT NULL,
  `sha256_hash` VARCHAR(64) DEFAULT NULL,
  `linked_task_no` VARCHAR(64) DEFAULT NULL,
  `is_violation` TINYINT(1) NOT NULL DEFAULT 0,
  `violation_reason` VARCHAR(255) DEFAULT NULL,
  `status` TINYINT NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_asset_file_no` (`file_no`),
  KEY `idx_asset_tenant_cat` (`tenant_id`, `category`, `created_at`),
  KEY `idx_asset_folder` (`tenant_id`, `folder_id`),
  KEY `idx_asset_hash` (`tenant_id`, `sha256_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='资产文件表';

CREATE TABLE IF NOT EXISTS `asset_tag` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `name` VARCHAR(64) NOT NULL,
  `color` VARCHAR(16) DEFAULT '#405CFF',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tenant_tag` (`tenant_id`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='资产标签表';

CREATE TABLE IF NOT EXISTS `asset_file_tag` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `asset_file_id` BIGINT UNSIGNED NOT NULL,
  `asset_tag_id` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_file_tag` (`asset_file_id`, `asset_tag_id`),
  CONSTRAINT `fk_aft_file` FOREIGN KEY (`asset_file_id`) REFERENCES `asset_file` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_aft_tag` FOREIGN KEY (`asset_tag_id`) REFERENCES `asset_tag` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='资产与标签关联表';

CREATE TABLE IF NOT EXISTS `asset_favorite` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `asset_file_id` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_user_fav` (`user_id`, `asset_file_id`),
  CONSTRAINT `fk_fav_file` FOREIGN KEY (`asset_file_id`) REFERENCES `asset_file` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='资产收藏表';

-- ============================================================================
-- 五、任务队列监控与容错 (4 张表)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `task_queue_record` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `task_id` BIGINT UNSIGNED NOT NULL,
  `task_no` VARCHAR(64) NOT NULL,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `queue_name` VARCHAR(64) NOT NULL DEFAULT 'tide:queue:tasks',
  `priority` INT NOT NULL DEFAULT 5,
  `worker_id` VARCHAR(64) DEFAULT NULL,
  `status` VARCHAR(32) NOT NULL DEFAULT 'queued' COMMENT 'queued|leased|completed|failed|dead_letter|cancelled',
  `enqueued_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `leased_at` DATETIME DEFAULT NULL,
  `lease_expire_at` DATETIME DEFAULT NULL,
  `finished_at` DATETIME DEFAULT NULL,
  `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
  `max_attempts` INT UNSIGNED NOT NULL DEFAULT 3,
  `last_error` TEXT DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_queue_task_no` (`task_no`),
  KEY `idx_queue_status_prio` (`status`, `priority`, `enqueued_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='任务队列记录表';

CREATE TABLE IF NOT EXISTS `task_execution_log` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `task_id` BIGINT UNSIGNED NOT NULL,
  `subtask_id` BIGINT UNSIGNED DEFAULT NULL,
  `task_no` VARCHAR(64) NOT NULL,
  `worker_id` VARCHAR(64) DEFAULT NULL,
  `level` VARCHAR(16) NOT NULL DEFAULT 'INFO' COMMENT 'INFO|WARN|ERROR',
  `event` VARCHAR(64) NOT NULL,
  `message` TEXT NOT NULL,
  `context_json` JSON DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_exec_log_task` (`task_id`, `created_at`),
  KEY `idx_exec_log_task_no` (`task_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='任务执行日志表';

CREATE TABLE IF NOT EXISTS `task_retry_record` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `task_id` BIGINT UNSIGNED NOT NULL,
  `subtask_id` BIGINT UNSIGNED DEFAULT NULL,
  `attempt_no` INT UNSIGNED NOT NULL,
  `backoff_seconds` INT UNSIGNED NOT NULL DEFAULT 5,
  `reason` TEXT NOT NULL,
  `scheduled_at` DATETIME NOT NULL,
  `executed_at` DATETIME DEFAULT NULL,
  `status` VARCHAR(32) NOT NULL DEFAULT 'scheduled' COMMENT 'scheduled|executed|exhausted',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_retry_task` (`task_id`, `attempt_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='任务重试记录表';

CREATE TABLE IF NOT EXISTS `task_worker` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `worker_id` VARCHAR(64) NOT NULL,
  `hostname` VARCHAR(128) DEFAULT NULL,
  `concurrency` INT UNSIGNED NOT NULL DEFAULT 4,
  `active_jobs` INT UNSIGNED NOT NULL DEFAULT 0,
  `processed_total` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `failed_total` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `status` VARCHAR(32) NOT NULL DEFAULT 'online' COMMENT 'online|busy|offline',
  `last_heartbeat_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_worker_id` (`worker_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='AI队列Worker监控表';

-- ============================================================================
-- 六、积分与计费系统 (5 张表 - 事务/幂等/防负积分)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `credit_account` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `available_credits` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '可用积分(非负整数)',
  `frozen_credits` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '冻结积分',
  `total_recharged` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '累计充值积分',
  `total_consumed` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '累计消费积分',
  `total_gifted` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '累计赠送积分',
  `version` INT UNSIGNED NOT NULL DEFAULT 1 COMMENT '乐观锁版本号',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_credit_tenant` (`tenant_id`),
  CONSTRAINT `fk_credit_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `sys_tenant` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='租户积分账户表';

CREATE TABLE IF NOT EXISTS `credit_freeze` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `freeze_no` VARCHAR(64) NOT NULL,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `task_no` VARCHAR(64) NOT NULL,
  `frozen_amount` INT UNSIGNED NOT NULL,
  `settled_amount` INT UNSIGNED NOT NULL DEFAULT 0,
  `released_amount` INT UNSIGNED NOT NULL DEFAULT 0,
  `status` VARCHAR(32) NOT NULL DEFAULT 'frozen' COMMENT 'frozen|settled|released|partial_settled',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `settled_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_freeze_no` (`freeze_no`),
  UNIQUE KEY `uk_freeze_task` (`task_no`),
  KEY `idx_freeze_tenant_status` (`tenant_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='积分冻结记录表';

CREATE TABLE IF NOT EXISTS `credit_transaction` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tx_no` VARCHAR(64) NOT NULL,
  `idempotency_key` VARCHAR(128) NOT NULL COMMENT '防重复记账幂等键',
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED DEFAULT NULL,
  `tx_type` VARCHAR(32) NOT NULL COMMENT 'register_gift|checkin|plan_grant|recharge|activity_gift|freeze|consume|unfreeze|refund|admin_adjust',
  `amount` INT NOT NULL COMMENT '变动额(正为入账/解冻,负为冻结/扣除)',
  `balance_before` INT UNSIGNED NOT NULL,
  `balance_after` INT UNSIGNED NOT NULL,
  `frozen_before` INT UNSIGNED NOT NULL DEFAULT 0,
  `frozen_after` INT UNSIGNED NOT NULL DEFAULT 0,
  `ref_type` VARCHAR(32) DEFAULT NULL COMMENT 'task|order|checkin|admin',
  `ref_no` VARCHAR(64) DEFAULT NULL,
  `remark` VARCHAR(255) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_credit_tx_no` (`tx_no`),
  UNIQUE KEY `uk_credit_tx_idem` (`idempotency_key`),
  KEY `idx_credit_tx_tenant` (`tenant_id`, `created_at`),
  KEY `idx_credit_tx_ref` (`ref_type`, `ref_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='不可篡改积分流水表';

CREATE TABLE IF NOT EXISTS `credit_refund` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `refund_no` VARCHAR(64) NOT NULL,
  `idempotency_key` VARCHAR(128) NOT NULL,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED DEFAULT NULL,
  `task_no` VARCHAR(64) NOT NULL,
  `refund_amount` INT UNSIGNED NOT NULL,
  `reason` VARCHAR(255) NOT NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'completed',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_credit_refund_no` (`refund_no`),
  UNIQUE KEY `uk_credit_refund_idem` (`idempotency_key`),
  KEY `idx_refund_task` (`task_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='积分退款记录表';

CREATE TABLE IF NOT EXISTS `credit_rule` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `rule_code` VARCHAR(64) NOT NULL,
  `name` VARCHAR(128) NOT NULL,
  `rule_type` VARCHAR(32) NOT NULL COMMENT 'grant|pricing|refund',
  `credits_amount` INT NOT NULL DEFAULT 0,
  `config_json` JSON DEFAULT NULL,
  `description` VARCHAR(255) DEFAULT NULL,
  `status` TINYINT NOT NULL DEFAULT 1,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_credit_rule_code` (`rule_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='积分规则配置表';

-- ============================================================================
-- 七、商家套餐与支付系统 (5 张表)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `membership_plan` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(32) NOT NULL COMMENT 'free|basic|pro|enterprise',
  `name` VARCHAR(64) NOT NULL,
  `description` VARCHAR(255) DEFAULT NULL,
  `price_monthly` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `price_yearly` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `duration_days` INT UNSIGNED NOT NULL DEFAULT 30,
  `monthly_credits` INT UNSIGNED NOT NULL DEFAULT 0,
  `image_quota` INT UNSIGNED NOT NULL DEFAULT 100,
  `video_quota` INT UNSIGNED NOT NULL DEFAULT 0,
  `max_concurrency` INT UNSIGNED NOT NULL DEFAULT 2,
  `max_upload_mb` INT UNSIGNED NOT NULL DEFAULT 30,
  `storage_quota_gb` INT UNSIGNED NOT NULL DEFAULT 5,
  `max_team_members` INT UNSIGNED NOT NULL DEFAULT 1,
  `allowed_models_json` JSON DEFAULT NULL,
  `features_json` JSON DEFAULT NULL,
  `sort_order` INT NOT NULL DEFAULT 0,
  `status` TINYINT NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_plan_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='商家套餐定义表';

CREATE TABLE IF NOT EXISTS `membership_order` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_no` VARCHAR(64) NOT NULL,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `plan_id` BIGINT UNSIGNED NOT NULL,
  `billing_cycle` VARCHAR(16) NOT NULL DEFAULT 'monthly' COMMENT 'monthly|yearly',
  `amount` DECIMAL(10,2) NOT NULL,
  `credits_granted` INT UNSIGNED NOT NULL DEFAULT 0,
  `order_type` VARCHAR(16) NOT NULL DEFAULT 'new' COMMENT 'new|renew|upgrade',
  `status` VARCHAR(20) NOT NULL DEFAULT 'pending' COMMENT 'pending|paid|cancelled|refunded|expired',
  `paid_at` DATETIME DEFAULT NULL,
  `expire_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_morder_no` (`order_no`),
  KEY `idx_morder_tenant` (`tenant_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='套餐购买订单表';

CREATE TABLE IF NOT EXISTS `recharge_order` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_no` VARCHAR(64) NOT NULL,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `package_name` VARCHAR(64) NOT NULL,
  `amount` DECIMAL(10,2) NOT NULL,
  `credits_amount` INT UNSIGNED NOT NULL,
  `bonus_credits` INT UNSIGNED NOT NULL DEFAULT 0,
  `status` VARCHAR(20) NOT NULL DEFAULT 'pending' COMMENT 'pending|paid|cancelled|refunded',
  `paid_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_rorder_no` (`order_no`),
  KEY `idx_rorder_tenant` (`tenant_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='积分充值订单表';

CREATE TABLE IF NOT EXISTS `payment_transaction` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `payment_no` VARCHAR(64) NOT NULL,
  `order_type` VARCHAR(20) NOT NULL COMMENT 'membership|recharge',
  `order_no` VARCHAR(64) NOT NULL,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `channel` VARCHAR(32) NOT NULL DEFAULT 'sandbox' COMMENT 'sandbox|alipay|wechat|stripe',
  `channel_trade_no` VARCHAR(128) DEFAULT NULL,
  `amount` DECIMAL(10,2) NOT NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'pending' COMMENT 'pending|succeeded|failed|refunded',
  `callback_verified` TINYINT(1) NOT NULL DEFAULT 0,
  `callback_payload` JSON DEFAULT NULL,
  `paid_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_payment_no` (`payment_no`),
  UNIQUE KEY `uk_payment_order` (`order_no`),
  KEY `idx_payment_tenant` (`tenant_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='支付交易流水表';

CREATE TABLE IF NOT EXISTS `payment_refund` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `refund_no` VARCHAR(64) NOT NULL,
  `payment_no` VARCHAR(64) NOT NULL,
  `order_no` VARCHAR(64) NOT NULL,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `amount` DECIMAL(10,2) NOT NULL,
  `reason` VARCHAR(255) NOT NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'succeeded' COMMENT 'pending|succeeded|failed',
  `processed_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_pay_refund_no` (`refund_no`),
  KEY `idx_pay_refund_order` (`order_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='支付退款记录表';

-- ============================================================================
-- 八、运营统计 (3 张表)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `statistics_daily` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `stat_date` DATE NOT NULL,
  `new_tenants` INT UNSIGNED NOT NULL DEFAULT 0,
  `active_users` INT UNSIGNED NOT NULL DEFAULT 0,
  `tasks_total` INT UNSIGNED NOT NULL DEFAULT 0,
  `tasks_succeeded` INT UNSIGNED NOT NULL DEFAULT 0,
  `images_generated` INT UNSIGNED NOT NULL DEFAULT 0,
  `videos_generated` INT UNSIGNED NOT NULL DEFAULT 0,
  `credits_consumed` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `recharge_revenue` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `ai_model_cost` DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
  `gross_profit` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_stat_date` (`stat_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='平台每日运营统计表';

CREATE TABLE IF NOT EXISTS `statistics_model_cost` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `stat_date` DATE NOT NULL,
  `model_code` VARCHAR(128) NOT NULL,
  `call_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `success_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `total_cost` DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
  `credits_billed` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `avg_latency_ms` INT UNSIGNED NOT NULL DEFAULT 0,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_model_cost_date` (`stat_date`, `model_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='模型调用成本统计表';

CREATE TABLE IF NOT EXISTS `statistics_tenant_usage` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `stat_date` DATE NOT NULL,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `tasks_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `images_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `videos_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `credits_consumed` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `storage_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tenant_usage_date` (`stat_date`, `tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='租户用量统计表';

-- ============================================================================
-- 九、系统配置、通知与数据字典 (3 张表)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `system_config` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `config_group` VARCHAR(32) NOT NULL DEFAULT 'site' COMMENT 'site|auth|payment|storage|ai|queue|mail|sms',
  `config_key` VARCHAR(64) NOT NULL,
  `config_value` TEXT DEFAULT NULL,
  `value_type` VARCHAR(16) NOT NULL DEFAULT 'string' COMMENT 'string|number|boolean|json|secret',
  `description` VARCHAR(255) DEFAULT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_sys_config_key` (`config_key`),
  KEY `idx_sys_config_group` (`config_group`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='系统配置表';

CREATE TABLE IF NOT EXISTS `system_notice` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id` BIGINT UNSIGNED DEFAULT NULL COMMENT 'NULL为全平台通知',
  `user_id` BIGINT UNSIGNED DEFAULT NULL,
  `title` VARCHAR(128) NOT NULL,
  `content` TEXT NOT NULL,
  `notice_type` VARCHAR(32) NOT NULL DEFAULT 'system' COMMENT 'system|task|billing|security',
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_notice_target` (`tenant_id`, `user_id`, `is_read`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='系统消息通知表';

CREATE TABLE IF NOT EXISTS `system_dict` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `dict_type` VARCHAR(64) NOT NULL COMMENT 'platform|market|language|style|aspect_ratio',
  `dict_code` VARCHAR(64) NOT NULL,
  `dict_label` VARCHAR(128) NOT NULL,
  `extra_json` JSON DEFAULT NULL,
  `sort_order` INT NOT NULL DEFAULT 0,
  `status` TINYINT NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_dict_type_code` (`dict_type`, `dict_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='系统数据字典表';

SET FOREIGN_KEY_CHECKS = 1;
