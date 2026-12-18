-- V1.3.1: additive tenant catalog and production batch tables.
-- Retained history is intentional: archive catalog rows instead of deleting.
CREATE TABLE IF NOT EXISTS visual_brand_profile (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(80) NOT NULL,
  palette VARCHAR(60) NOT NULL DEFAULT '',
  style VARCHAR(100) NOT NULL,
  platform VARCHAR(32) NOT NULL,
  market VARCHAR(80) NOT NULL,
  language VARCHAR(40) NOT NULL,
  revision INT UNSIGNED NOT NULL DEFAULT 1,
  status TINYINT UNSIGNED NOT NULL DEFAULT 1,
  created_by BIGINT UNSIGNED NOT NULL,
  updated_by BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_visual_brand_name (tenant_id,name),
  KEY idx_visual_brand_status (tenant_id,status,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS visual_product_profile (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id BIGINT UNSIGNED NOT NULL,
  sku_code VARCHAR(64) NOT NULL,
  product_name VARCHAR(100) NOT NULL,
  product_facts TEXT NOT NULL,
  approved_copy TEXT NOT NULL,
  category VARCHAR(32) NOT NULL,
  brand_id BIGINT UNSIGNED DEFAULT NULL,
  asset_ids_json JSON NOT NULL,
  revision INT UNSIGNED NOT NULL DEFAULT 1,
  status TINYINT UNSIGNED NOT NULL DEFAULT 1,
  created_by BIGINT UNSIGNED NOT NULL,
  updated_by BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_visual_product_sku (tenant_id,sku_code),
  KEY idx_visual_product_status (tenant_id,status,id),
  KEY idx_visual_product_brand (tenant_id,brand_id,status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS visual_pro_batch (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  batch_no VARCHAR(64) NOT NULL,
  tenant_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(100) NOT NULL,
  idempotency_key VARCHAR(100) NOT NULL,
  request_hash CHAR(64) NOT NULL,
  fingerprint CHAR(64) NOT NULL,
  product_count INT UNSIGNED NOT NULL,
  planned_count INT UNSIGNED NOT NULL,
  estimated_credits BIGINT UNSIGNED NOT NULL,
  settings_json JSON NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_visual_batch_no (batch_no),
  UNIQUE KEY uk_visual_batch_idem (tenant_id,idempotency_key),
  KEY idx_visual_batch_tenant (tenant_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS visual_pro_batch_item (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  batch_id BIGINT UNSIGNED NOT NULL,
  tenant_id BIGINT UNSIGNED NOT NULL,
  seq_index INT UNSIGNED NOT NULL,
  product_id BIGINT UNSIGNED NOT NULL,
  product_revision INT UNSIGNED NOT NULL,
  brand_id BIGINT UNSIGNED DEFAULT NULL,
  brand_revision INT UNSIGNED DEFAULT NULL,
  sku_code VARCHAR(64) NOT NULL,
  product_name VARCHAR(100) NOT NULL,
  task_no VARCHAR(64) NOT NULL,
  planned_count INT UNSIGNED NOT NULL,
  estimated_credits BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_visual_batch_seq (batch_id,seq_index),
  UNIQUE KEY uk_visual_batch_task (task_no),
  KEY idx_visual_batch_item_tenant (tenant_id,batch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
