-- TIDE V1.3.2 非破坏性回滚脚本：仅移除新增配置项与空表校验，避免误删历史开票记录
DELETE FROM `system_config`
WHERE `config_group` = 'auth'
  AND `config_key` = 'require_register_verification';

-- 若确认需彻底回退且无线上数据，可手动取消注释以下语句：
-- DROP TABLE IF EXISTS `auth_verification_code`;
-- DROP TABLE IF EXISTS `invoice_request`;
