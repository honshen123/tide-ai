-- ============================================================================
-- TIDE 潮汐 AI V1.1 第九阶段：团队邀请表增量迁移（非破坏性）
-- ============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `sys_team_invitation` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `inviter_user_id` BIGINT UNSIGNED NOT NULL,
  `email` VARCHAR(128) NOT NULL,
  `member_role` VARCHAR(32) NOT NULL DEFAULT 'member',
  `invite_code` VARCHAR(64) NOT NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'pending' COMMENT 'pending|accepted|revoked|expired',
  `expires_at` DATETIME NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_invite_code` (`invite_code`),
  KEY `idx_invite_tenant` (`tenant_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='商家团队成员邀请表';
