-- ============================================================================
-- TIDE 潮汐 AI V1.1 数据库迁移回滚脚本（仅回滚新增结构，严禁删除已有业务表）
-- ============================================================================
SET NAMES utf8mb4;

DROP TABLE IF EXISTS `task_outbox`;
DROP TABLE IF EXISTS `task_callback_event`;
DROP TABLE IF EXISTS `task_state_audit`;
DROP TABLE IF EXISTS `asset_download_token`;
DROP TABLE IF EXISTS `sys_user_session`;

DELETE FROM `system_config` WHERE `config_key` = 'ai_provider_allowed_domains';
