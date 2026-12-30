-- TIDE V1.3.1 非破坏性回滚脚本：保留历史商品目录与批次数据，仅提供手工删除注释
SELECT 1;

-- 如确认无历史目录/批次业务数据并需彻底回退，可按依赖顺序手工执行：
-- DROP TABLE IF EXISTS `visual_batch_item`;
-- DROP TABLE IF EXISTS `visual_batch`;
-- DROP TABLE IF EXISTS `visual_catalog_product`;
-- DROP TABLE IF EXISTS `visual_brand_profile`;
