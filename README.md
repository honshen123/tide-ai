# TIDE 潮汐 AI 电商内容工作台 V1.4.3

面向淘宝、天猫、拼多多、抖音电商、京东、TikTok Shop、Shopee、Lazada 等商家的商业级 AI 电商视觉内容生产 SaaS 平台。

## 版本与近期更新（V1.3.2 – V1.4.3）

- **V1.4.3 商业定价重算、内容安全合规与存储 GC**
  - **套餐与模型定价重算**：优化会员套餐月度额度（免费版 `200` / 基础版 `1,800` / 专业版 `6,000` / 企业版 `22,000`）及高成本模型单次积分（`seedream-5.0-pro`、`video-seedance-pro`、`video-sora-2`），消除年付倒挂；全套餐×全非沙箱模型实测毛利率 ≥ `35%`（`CommercialPricing::auditPlanModelMargins()`），种子数据 `seeds.sql` 与迁移基线完全对齐。
  - **多渠道图片审核与 SSRF 防护**：在素材上传、任务提交（参考图复检）及生成结果入库三道关口执行内容安全审核（`ContentSafetyService`），支持本地规则与元数据预检以及阿里云内容安全 2.0、腾讯云 IMS、自定义 HTTPS Webhook 接入；自定义 Webhook 强制 HTTPS 并拦截私网/回环/元数据 IP。违规请求直接拦截并记录审计，零扣费。
  - **AIGC 合规标识**：生成图片（PNG / JPEG / WEBP）自动注入 AIGC 隐式元数据标识，后台 `system_config` 中的 `aigc_metadata_enabled` 与 `aigc_visible_watermark` 开关通过任务载荷实时透传至 AI Worker 动态控制。
  - **全渠道云存储 GC 与自动补单**：`StorageService::purgeExpiredDeletedAssets()` 覆盖本地磁盘、阿里云 OSS、腾讯云 COS、S3/MinIO 软删除过期文件清理，仅在本地与云端确认删除后才释放数据库索引与租户空间；`deploy/scripts/ops_cron.sh` 新增 `reconcile` 模式，定期对 `pending` 真实支付订单主动查单补单并执行账本一致性巡检。
  - **回滚与副本验证**：补齐 `20270101_v143_pricing_safety_aigc_compliance_rollback.sql`，并将 `database/verify_migrations_replica.php` 校验范围扩展至 `v11`–`v143` 全链路（含幂等重跑与非破坏性回滚校验）。

- **V1.4.x 支付交易链路与退款加固**
  - 已注册 `POST /api/v1/payment/callback/alipay`、`POST /api/v1/payment/callback/wechat` 与 `POST /api/v1/payment/stripe/webhook` 三大真实支付回调路由，接入对应网关验签、`app_id` 二次核对及金额分位校验。
  - 退款流程采用事务行锁先抢占 `refunding` 状态并持久化唯一 `refund_no` 再调用外部网关（支持支付宝 RSA2、微信 V3、Stripe `POST /v1/refunds`），杜绝并发双退与假成功；上游返回 `processing` 时延迟回退积分与权益；同步修正充值积分扣回、会员降级与日营收冲减。

- **V1.3.x 模版、通知、趋势与运营后台升级**
  - **模版中心升级**：AI 图片与 AI 视频右侧模版库去重并扩展风格筛选，支持样片封面、收藏、租户私有模版、`{{variable}}` 参数快填与后台模版管理（`/admin/templates`）。
  - **用户级消息通知**：建立 `system_notice_read` 独立已读表与真实业务事件通知（任务完成、退款、会员到期提醒等），按登录用户精准隔离。
  - **动态爆款趋势**：`/operations/trends` 接入大模型趋势洞察与 24 小时 Redis 缓存，支持手动刷新及一键带入提示词跳转生图。
  - **账号、开票与运维**：支持邮箱验证码注册与忘记密码重置（注销旧会话）、《用户服务协议》与《隐私保护政策》、商家开票申请与后台审核、登录失败锁定与异常登录提醒、独立日志管理页与企业线索管理。
  - **后台菜单与权限重构**：左侧菜单新增独立「套餐管理」（`/admin/plans`）、「支付管理」（`/admin/payments`）、「日志管理」、「模版管理」，积分快捷充值包移至「积分管理」顶部；新增后台一键创建商家租户与创建用户（受 RBAC 权限控制）；系统设置改为白色顶部选项卡布局，内置「基础设置」「积分计费」「对象存储」「邮件配置」「网络白名单」等分组，支持品牌 Logo 直传对象存储及沙箱测试通道开关。

## 核心能力

- **产品官网与落地页**：`/` 默认展示商业级产品官网，包含全渠道电商生态展示、场景案例与常见问题解答。
- **AI 创作首页与 Agent 智能编排**：自然语言输入、参考图上传与 `@素材` 引用、8 大电商技能、对话历史、自动识别商品品类/平台/市场/语言/风格/比例/分镜套图并一键提交异步生成任务。
- **AI 图片工作台**：
  - **图片生成**：最多 4 张参考图（单张 ≤ 30MB，真实 MIME 魔数校验）、AI 提示词优化、动态模型/分辨率/比例选择、服务端积分预估、精选/私有模板与历史记录。
  - **商品套图**：商品图/场景图/角色图 3 槽位（最多 10 张）、跨平台/跨国家市场/多语言配置、AI 帮写卖点与标题、智能配置/自定义槽位、整套 ZIP 下载。
  - **详情长图**：可排序多屏详情结构规划、在线文字图层编辑器（拖拽/样式/预设/无损导出入库）、升级版 Canvas 局部重绘蒙版编辑器、切片 ZIP 下载。
  - **SKU 批量图**：CSV 模板下载与导入、外观一致性锁定提示词构造、按 SKU 自动命名并打包下载。
  - **爆款复刻**：OpenCV 主色调/构图/光影拆解 + 提示词反推与合规声明。
- **AI 视频工作台**：统一异步视频 Provider 架构，支持 **OpenAI Sora 2** 与 **Seedance** 电商视频模型下拉切换，未配置真实密钥时明确提示并自动退还冻结积分。
- **统一资产库**：分类、文件夹、标签、收藏、回收站归档与恢复、分级存储（原图 / 1280px 预览图 / 360px 缩略图），支持 **本地 / S3-MinIO / 阿里云 OSS / 腾讯云 COS** 四种独立配置驱动与短时预签名直链下载/CDN 加速。
- **异步任务中心**：Redis 优先级队列 + Python Worker、批量任务拆分子任务、SSE 实时进度推送、失败子任务重试、取消自动结算退款、宕机租约恢复与持久化回调 Outbox。
- **事务级积分与商业化**：MySQL InnoDB 行锁 `FOR UPDATE` 冻结/结算/退款、请求幂等防重复扣费、财务对账与 CSV 导出、4 档商家套餐、数据库化快捷充值包、支付宝/微信/Stripe/沙箱四渠道管理。
- **SaaS 平台运营后台**：ECharts 数据看板、商家审核与套餐/到期管理、用户与 RBAC 权限管理（菜单与路由双层守卫）、AI 服务商密钥加密存库（AES-256-GCM）与连通测试、队列与 Outbox 重试监控、人工积分调账、订单退款与审计日志。

## 快速启动

### 方式一：Docker Compose 一键部署（推荐生产/测试环境）

```bash
cp .env.example .env
# 按需修改 .env 中的密钥、数据库密码、APP_URL 及支付/存储密钥
docker compose up -d --build
```

访问地址：`http://localhost:8080`

生产环境推荐配置定时运维脚本（`deploy/scripts/ops_cron.sh`）：

```cron
*/5 * * * *  /opt/tide-ai/deploy/scripts/ops_cron.sh alert      >> /var/log/tide-ops-alert.log 2>&1
*/5 * * * *  /opt/tide-ai/deploy/scripts/ops_cron.sh reconcile  >> /var/log/tide-ops-reconcile.log 2>&1
0   2 * * *  /opt/tide-ai/deploy/scripts/ops_cron.sh membership >> /var/log/tide-ops-membership.log 2>&1
0   3 * * *  /opt/tide-ai/deploy/scripts/ops_cron.sh backup     >> /var/log/tide-ops-backup.log 2>&1
30  4 * * 0  /opt/tide-ai/deploy/scripts/ops_cron.sh gc         >> /var/log/tide-ops-gc.log 2>&1
```

### 方式二：本地开发环境启动

1. **初始化 MySQL 数据库（基础表、增量迁移与种子数据）**：
   ```bash
   php backend/database/migrate.php --fresh
   ```
2. **启动 PHP ThinkPHP 8 业务后端（8000 端口）**：
   ```bash
   cd backend
   composer install
   php -S 127.0.0.1:8000 -t public public/router.php
   ```
3. **启动 Python 3.12 FastAPI AI 服务（8001 端口）与 Redis Worker**：
   ```bash
   cd ai-service
   pip install -r requirements.txt
   uvicorn app.main:app --host 127.0.0.1 --port 8001
   # 另开终端启动队列消费者
   python -m app.workers.queue_worker
   ```
4. **启动 Vue 3 前端工作台（5173 端口）**：
   ```bash
   cd frontend
   npm install
   npm run dev
   ```

## 默认测试账号

仅在 `APP_ENV=testing/development` 环境下初始化以下演示账号；生产环境不会创建默认演示账号。

| 角色 | 用户名 | 邮箱 | 密码 | 初始积分 |
| --- | --- | --- | --- | --- |
| 平台超级管理员 | `admin` | `admin@tide-ai.com` | `Admin@123456` | 100,000 |
| 示例商家账号 | `merchant` | `merchant@tide-ai.com` | `Merchant@123456` | 1,200 |

## 自动化测试与自检

```bash
# 数据库副本迁移幂等与回滚校验（覆盖 v11–v143）
php backend/database/verify_migrations_replica.php

# PHP 后端单元测试与集成测试 (PHPUnit)
cd backend && ./vendor/bin/phpunit --testdox

# Python AI 服务、AIGC 合规标识与 Worker 单元测试 (Pytest)
cd ai-service && python -m pytest -q

# Vue 3 前端类型检查、单元测试与生产构建
cd frontend && npx vue-tsc --noEmit && npm run test && npm run build
```

## 文档导航

- 系统架构文档：`docs/architecture/system-architecture.md`
- 数据库设计文档：`docs/database/database-design.md`（当前含基础表与增量迁移共 `68` 张表）
- OpenAPI 3.0 接口文档：`docs/api/openapi.json`（在线访问 `/api/v1/openapi.json`）
- 安装部署与备份指南：`docs/deployment/deployment-guide.md`
- 管理员与商家使用手册：`docs/guides/admin-and-merchant-guide.md`
- V1.2 商业化就绪与部署手册：`docs/testing/v1.2-commercial-readiness-report.md` / `docs/deployment/v1.2-commercial-deployment.md`
- 自动化测试与最终验收报告：`docs/testing/acceptance-report.md`
