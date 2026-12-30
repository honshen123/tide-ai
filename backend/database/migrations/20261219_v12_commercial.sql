-- Additive release migration; no business rows deleted.
CREATE TABLE IF NOT EXISTS payment_gateway_checkout (
  payment_no VARCHAR(64) NOT NULL PRIMARY KEY,
  session_id VARCHAR(128) NOT NULL UNIQUE,
  currency CHAR(3) NOT NULL,
  amount_minor BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS payment_gateway_receipt (
  channel VARCHAR(32) NOT NULL,
  trade_no VARCHAR(128) NOT NULL,
  payment_no VARCHAR(64) NOT NULL UNIQUE,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (channel, trade_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Conservative Ark 5.0 Pro CNY estimate, including up to three additional inputs.
-- Applies to the bundled model only; operators must verify contractual rates before approving production.
UPDATE ai_model_price p JOIN ai_model m ON m.id=p.model_id
SET p.provider_unit_cost=GREATEST(p.provider_unit_cost, CASE WHEN p.resolution='1K' THEN 0.36 ELSE 0.66 END)
WHERE m.model_code='seedream-5.0-pro';

UPDATE payment_channel SET notify_url='/api/v1/payment/stripe/webhook' WHERE code='stripe';
UPDATE payment_channel SET is_enabled=0,is_default=0 WHERE code IN ('wechat','alipay');
