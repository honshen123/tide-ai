# TIDE 潮汐 AI 电商内容工作台 - 数据库设计文档

- 数据库引擎：**MySQL 8.0 / InnoDB**（强制支持行级锁与 ACID 事务）
- 字符集：`utf8mb4` / `utf8mb4_unicode_ci`
- 建表脚本：`backend/database/schema.sql`
- 种子数据：`backend/database/seeds.sql`
- 迁移执行：`php backend/database/migrate.php [--fresh]`

## 全部 47 张核心数据表清单

| 模块分组 | 表数量 | 数据表清单 | 关键约束与索引 |
| --- | :---: | --- | --- |
| 基础业务与多租户 RBAC | 9 | `sys_tenant`, `sys_user`, `sys_tenant_user`, `sys_role`, `sys_permission`, `sys_role_permission`, `sys_user_role`, `sys_login_log`, `sys_operation_log` | `uk_tenant_code`, `uk_user_username`, `uk_user_email`, `uk_tenant_user`, `fk_user_tenant` |
| AI 模型服务中心 | 5 | `ai_provider`, `ai_model`, `ai_model_config`, `ai_model_price`, `ai_model_call_log` | `uk_provider_code`, `uk_model_code`, `uk_model_price_dim`, `api_key_encrypted` AES-256-GCM 密文 |
| AI 创作、Agent 与任务 | 8 | `ai_agent`, `ai_skill`, `ai_prompt_template`, `ai_conversation`, `ai_message`, `ai_generation_task`, `ai_generation_subtask`, `ai_generation_result` | `uk_task_no`(不可预测随机编号), `uk_task_idempotency(tenant_id,idempotency_key)`, `uk_subtask_no` |
| 资产库管理 | 5 | `asset_folder`, `asset_file`, `asset_tag`, `asset_file_tag`, `asset_favorite` | `uk_asset_file_no`, `idx_asset_tenant_cat`, 原图/预览图/缩略图三级路径 |
| 任务队列与监控 | 4 | `task_queue_record`, `task_execution_log`, `task_retry_record`, `task_worker` | `uk_queue_task_no`, `uk_worker_id` |
| 积分与计费系统 | 5 | `credit_account`, `credit_freeze`, `credit_transaction`, `credit_refund`, `credit_rule` | 整数非负积分 `INT UNSIGNED`, `version`乐观锁, `uk_freeze_task`, `uk_credit_tx_idem`, 流水只追加不可修改 |
| 套餐与支付系统 | 5 | `membership_plan`, `membership_order`, `recharge_order`, `payment_transaction`, `payment_refund` | `DECIMAL(10,2)`金额, `uk_morder_no`, `uk_rorder_no`, `uk_payment_order` |
| 运营统计 | 3 | `statistics_daily`, `statistics_model_cost`, `statistics_tenant_usage` | `uk_stat_date`, `uk_model_cost_date`, `uk_tenant_usage_date` |
| 系统配置与字典 | 3 | `system_config`, `system_notice`, `system_dict` | `uk_sys_config_key`, `uk_dict_type_code` |
