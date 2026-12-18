-- TIDE AI V1.3.4 Enterprise Lead & Demo Booking Capture
CREATE TABLE IF NOT EXISTS enterprise_lead (
  id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
  lead_no VARCHAR(48) NOT NULL,
  contact_name VARCHAR(64) NOT NULL,
  company_name VARCHAR(160) NOT NULL,
  contact_info VARCHAR(128) NOT NULL COMMENT '手机号或微信号',
  email VARCHAR(128) NOT NULL DEFAULT '',
  monthly_volume VARCHAR(64) NOT NULL DEFAULT '' COMMENT '月出图/上新规模',
  requirements VARCHAR(500) NOT NULL DEFAULT '',
  status VARCHAR(24) NOT NULL DEFAULT 'new' COMMENT 'new | contacted | converted | closed',
  follow_up_note VARCHAR(255) NOT NULL DEFAULT '',
  ip VARCHAR(64) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uk_lead_no (lead_no),
  INDEX idx_lead_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
