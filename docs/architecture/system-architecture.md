# TIDE 潮汐 AI 电商内容工作台 - 系统架构文档

## 1. 总体架构

平台采用**模块化单体业务后端 + 独立横向可扩展 AI 执行服务**的分层架构：

```mermaid
flowchart LR
    U[商家/管理员浏览器] --> N[Nginx 反向代理]
    N --> FE[Vue 3 + TypeScript + Element Plus + Tailwind]
    N --> BE[PHP 8.3 ThinkPHP 8 业务后端]
    N --> ST[(本地存储 / MinIO S3)]

    BE --> DB[(MySQL 8 InnoDB - 47张表)]
    BE --> RD[(Redis 7 优先级队列 / 限流 / JWT黑名单)]
    BE -->|HTTP同步辅助/Agent/测试| AI[Python 3.12 FastAPI AI服务]
    RD -->|ZSET优先级队列 + 租约| WK[Python Async Queue Worker]
    WK -->|Pillow / OpenCV| ST
    WK -->|HMAC-SHA256签名回调| BE
    WK --> P1[Seedream 适配器]
    WK --> P2[OpenAI兼容适配器]
    WK --> P3[AI视频适配器]
    WK --> P4[显式沙箱验证适配器]
```

## 2. 核心设计保障

1. **多租户强制隔离**：所有租户资源（`asset_file`, `ai_generation_task`, `ai_conversation`, `credit_account`, `membership_order`）均在服务端由 JWT 解析的 `tenant_id` 强制过滤，严禁信任前端传入的 `tenant_id`。
2. **RBAC 细粒度权限控制**：`sys_role` / `sys_permission` / `sys_role_permission` / `sys_user_role` 驱动 `RbacMiddleware`，严格拦截普通商家访问 `/api/v1/admin/*` 与 `/api/v1/models/test`。
3. **事务级积分与幂等安全**：
   - 服务端动态算价（忽略任何前端传入价格）。
   - 任务创建时在 MySQL InnoDB 事务内执行 `SELECT ... FOR UPDATE` 行锁冻结积分。
   - 请求头 `X-Idempotency-Key` 绑定 `(tenant_id, idempotency_key)` 唯一约束，重复提交绝不重复扣费。
   - Worker 回调使用 `HMAC-SHA256` 验签，结算与退款受 `credit_freeze.status` 与 `credit_transaction.idempotency_key` 双重幂等保护。
4. **异步队列高可靠与容错**：
   - Redis ZSET 优先级队列 + 全局/用户/模型三级并发计数器。
   - 批量任务（套图/详情长图/SKU）按子任务独立执行，单张失败不丢失同批成功图片，且仅重试失败子任务。
   - Worker 定时上报心跳至 `task_worker`，并扫描 `tide:queue:leased` 过期租约实现宕机自动恢复。
5. **AI 适配器与密钥安全**：
   - 服务商 API Key 采用 `AES-256-GCM` 加密存储，前端接口仅返回脱敏摘要（如 `sk-a****9f21`）。
   - 未配置真实 API Key 时明确返回 `PROVIDER_NOT_CONFIGURED` 并自动全额退款，绝不伪造随机图冒充真实 AI 输出。
