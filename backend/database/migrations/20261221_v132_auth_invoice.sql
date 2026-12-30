-- TIDE AI V1.3.2 Commercial Operations Readiness
-- 1. 邮箱验证码表（用于注册校验与忘记密码重置，仅存储哈希，防暴力破解）
-- 2. 商家电子发票开票申请表（严格绑定租户与已支付订单）
-- 3. 注册验证码开关系统配置项（幂等插入）

CREATE TABLE IF NOT EXISTS auth_verification_code (
  id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
  target VARCHAR(128) NOT NULL COMMENT '接收邮箱',
  purpose VARCHAR(32) NOT NULL COMMENT 'register | reset_password',
  code_hash CHAR(64) NOT NULL COMMENT 'HMAC-SHA256 验证码摘要',
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '错误尝试次数',
  ip VARCHAR(64) NOT NULL DEFAULT '',
  expires_at DATETIME NOT NULL,
  used_at DATETIME DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_verify_target_purpose (target, purpose, created_at),
  INDEX idx_verify_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS invoice_request (
  id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
  invoice_no VARCHAR(48) NOT NULL,
  tenant_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  order_no VARCHAR(64) NOT NULL,
  order_type VARCHAR(24) NOT NULL COMMENT 'membership | recharge',
  amount DECIMAL(10,2) NOT NULL,
  invoice_type VARCHAR(24) NOT NULL DEFAULT 'normal' COMMENT 'normal | special',
  title VARCHAR(160) NOT NULL COMMENT '发票抬头',
  tax_id VARCHAR(64) NOT NULL DEFAULT '' COMMENT '纳税人识别号',
  receiver_email VARCHAR(128) NOT NULL COMMENT '接收电子发票邮箱',
  bank_name VARCHAR(128) NOT NULL DEFAULT '',
  bank_account VARCHAR(64) NOT NULL DEFAULT '',
  company_address VARCHAR(255) NOT NULL DEFAULT '',
  company_phone VARCHAR(32) NOT NULL DEFAULT '',
  status VARCHAR(24) NOT NULL DEFAULT 'pending' COMMENT 'pending | issued | rejected',
  invoice_code VARCHAR(128) NOT NULL DEFAULT '' COMMENT '开具后的发票号码或下载链接',
  reject_reason VARCHAR(255) NOT NULL DEFAULT '',
  reviewed_by BIGINT UNSIGNED DEFAULT NULL,
  reviewed_at DATETIME DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uk_invoice_no (invoice_no),
  INDEX idx_invoice_tenant (tenant_id, created_at),
  INDEX idx_invoice_order (order_no, status),
  INDEX idx_invoice_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO system_config (config_group, config_key, config_value, value_type, description)
VALUES ('auth', 'require_register_verification', '0', 'boolean', '是否强制要求注册邮箱验证码（生产环境始终强制开启）');
