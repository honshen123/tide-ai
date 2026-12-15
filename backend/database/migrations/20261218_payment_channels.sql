-- ============================================================================
-- TIDE 潮汐 AI - 支付渠道后台动态配置表 (payment_channel)
-- 支持管理员在后台动态配置微信支付、支付宝、Stripe 及沙箱支付渠道、密钥加密存库与默认渠道切换
-- ============================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `payment_channel` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(32) NOT NULL COMMENT '渠道标识: sandbox|wechat|alipay|stripe',
  `name` VARCHAR(64) NOT NULL COMMENT '渠道显示名称',
  `driver` VARCHAR(32) NOT NULL COMMENT '驱动类型: sandbox|wechat_v3|alipay_rsa2|stripe_checkout',
  `is_enabled` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '是否启用: 1启用 0禁用',
  `is_default` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '是否为默认支付渠道',
  `is_sandbox` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '是否测试沙箱渠道',
  `app_id` VARCHAR(128) DEFAULT NULL COMMENT '应用ID / Publishable Key',
  `mch_id` VARCHAR(128) DEFAULT NULL COMMENT '商户号 / Account ID',
  `secret_encrypted` TEXT DEFAULT NULL COMMENT 'AES-256-GCM 加密的商户密钥/API Secret/回调签名密钥',
  `secret_masked` VARCHAR(64) NOT NULL DEFAULT '未配置' COMMENT '脱敏密钥展示',
  `public_key` TEXT DEFAULT NULL COMMENT '渠道公钥 / Webhook 验签公钥',
  `notify_url` VARCHAR(255) DEFAULT NULL COMMENT '异步回调通知地址',
  `extra_config_json` JSON DEFAULT NULL COMMENT '扩展参数',
  `sort_order` INT NOT NULL DEFAULT 10,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_payment_channel_code` (`code`),
  KEY `idx_payment_channel_enabled` (`is_enabled`, `is_default`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='支付渠道后台配置表';

INSERT IGNORE INTO `payment_channel`
  (`code`, `name`, `driver`, `is_enabled`, `is_default`, `is_sandbox`, `secret_masked`, `notify_url`, `sort_order`)
VALUES
  ('sandbox', '沙箱验签支付 (测试)', 'sandbox', 1, 1, 1, 'ENV-SANDBOX', '/api/v1/payment/callback', 1),
  ('wechat',  '微信支付 (Native/H5)', 'wechat_v3', 0, 0, 0, '未配置', '/api/v1/payment/callback', 2),
  ('alipay',  '支付宝 (电脑网站/当面付)', 'alipay_rsa2', 0, 0, 0, '未配置', '/api/v1/payment/callback', 3),
  ('stripe',  'Stripe 国际信用卡', 'stripe_checkout', 0, 0, 0, '未配置', '/api/v1/payment/callback', 4);
