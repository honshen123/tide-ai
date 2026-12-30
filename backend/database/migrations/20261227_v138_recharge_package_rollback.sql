-- TIDE V1.3.8 非破坏性回滚脚本：仅下架默认快捷充值包，保留自定义数据与历史订单
UPDATE `recharge_package`
SET `status` = 0, `updated_at` = NOW()
WHERE `code` IN ('pack_500', 'pack_2000', 'pack_6000', 'pack_20000');

-- 若确认需彻底回退且无自定义充值包，可手动取消注释以下语句：
-- DROP TABLE IF EXISTS `recharge_package`;
