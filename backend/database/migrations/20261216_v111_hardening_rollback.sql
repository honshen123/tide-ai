-- Rollback V1.1.1 hardening additions (non-destructive to existing business tables)
DROP TABLE IF EXISTS `ai_worker_callback_outbox`;
