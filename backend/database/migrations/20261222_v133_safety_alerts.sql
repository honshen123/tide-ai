-- TIDE AI V1.3.3 Content Safety Moderation & Production Alerting
-- 1. 内容安全审核拦截日志表
-- 2. 内容安全与生产告警系统配置项（幂等插入）

CREATE TABLE IF NOT EXISTS content_safety_audit (
  id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
  tenant_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  scene VARCHAR(32) NOT NULL COMMENT 'prompt | title | asset',
  content_excerpt VARCHAR(512) NOT NULL,
  matched_rule VARCHAR(128) NOT NULL,
  action VARCHAR(24) NOT NULL DEFAULT 'blocked' COMMENT 'blocked | warned',
  ip VARCHAR(64) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_safety_tenant (tenant_id, created_at),
  INDEX idx_safety_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO system_config (config_group, config_key, config_value, value_type, description) VALUES
('safety', 'content_safety_enabled', '1', 'boolean', '是否开启生成提示词内容安全审核拦截'),
('safety', 'content_safety_keywords', '去除水印,去水印,仿冒名牌,高仿奢侈品,违禁品,色情,暴力血腥,赌博诈骗', 'string', '自定义违禁词库（英文逗号分隔）'),
('alert', 'alert_enabled', '1', 'boolean', '是否开启生产环境队列与失败率告警'),
('alert', 'alert_webhook_url', '', 'string', '生产告警 Webhook 地址（支持飞书/钉钉/企业微信 HTTPS 机器人）'),
('alert', 'alert_queue_backlog_threshold', '100', 'integer', 'Redis 队列积压告警阈值'),
('alert', 'alert_failure_rate_threshold', '20', 'integer', '近 1 小时任务失败率告警阈值（百分比）');
