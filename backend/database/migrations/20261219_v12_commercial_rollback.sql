-- TIDE V1.2 非破坏性回滚脚本：保留全部商业化历史订单、对账与 Checkout 会话记录，仅提供手工下线注释
SELECT 1;

-- 如确认无生产支付/结算/交付记录并需彻底回退，可按依赖顺序手工执行：
-- DROP TABLE IF EXISTS `payment_gateway_checkout`;
