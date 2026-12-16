# TIDE 潮汐 AI 电商内容工作台 V1.3.1 商业生产升级（候选版）

面向淘宝、天猫、拼多多、抖音、TikTok Shop、Shopee、Lazada 等电商商家的商业级 AI 商品视觉内容生产 SaaS 平台。

## V1.3.1 商品目录与批次商业生产

- `/visual-catalog`：租户内唯一 SKU、1–4 张参考图、商品事实、核准文案、品牌规范的创建、编辑、搜索、归档与恢复；版本锁防止覆盖其他成员的修改。
- `/visual-batches`：每批 1–8 个商品复用各自品牌规范，按 1–8 个分镜确定性规划，报价指纹绑定商品/品牌版本和积分单价。
- 全部子任务、积分冻结及 Outbox 在一个事务内提交，成功后才投递 Redis；按商品复用 V1.3 验收和交付流程。
- 新增四张增量表，原 V1.3 专业版任务、计费和历史数据兼容。详见 [商业化升级及验收报告](docs/testing/v1.3.1-commercial-production-report.md)。
- 生产开放收费仍需通过 V1.2 的真实支付、退款、对账、成本及真实模型质量门禁。本版本未修改支付渠道。

## V1.3 商品视觉生产专业版

- 新增独立工作台 `/visual-pro`：商品事实、品牌辅助色、已核准文案、1–4 张实物参考图、5 类品类和 8 种可选分镜。
- 服务端确定性生产方案、价格版本确认、原有商品套图队列与事务积分；失败重试、历史回看、单张重新规划。
- 参考图强制校验，模型必须实际支持参考图；自动分辨率/比例技术质检与人工审核分离。
- 正式 ZIP 仅包含通过技术质检和人工审核的图片及交付清单；沙箱图只能联调，不能作为正式交付。
- 私有图像鉴权预览不依赖公开存储 URL。详见 [V1.3 技术与验收说明](docs/testing/v1.3-visual-pro-release-report.md)。

## 核心能力

- **AI 创作首页与 Agent 智能编排**：自然语言输入、参考图上传与 `@素材` 引用、8 大电商技能、对话历史、自动识别商品品类/平台/市场/语言/风格/比例/分镜套图并一键提交异步生成任务。
- **AI 图片工作台**：
  - **图片生成**：最多 4 张参考图（单张 ≤ 30MB，真实 MIME 魔数校验）、AI 提示词优化、动态模型/分辨率/比例选择、服务端积分预估、精选模板与历史记录。
  - **商品套图**：商品图/场景图/角色图 3 槽位（最多 10 张）、跨平台/跨国家市场/多语言配置、AI 帮写卖点与标题、智能配置/自定义槽位配置、整套 ZIP 下载。
  - **详情长图**：可排序多屏详情结构规划、自定义导出宽高、连贯预览与切片 ZIP 下载。
  - **SKU 批量图**：CSV 模板下载与导入、外观一致性锁定提示词构造、按 SKU 自动命名并打包下载。
  - **爆款复刻**：OpenCV 主色调/构图/光影拆解 + 提示词反推与合规声明（严禁去水印或仿冒受保护品牌标识）。
- **AI 视频模块**：统一异步视频 Provider 架构（图生视频/商品展示/模特走秀/营销广告、脚本助手），未配置真实视频密钥时明确提示并自动退还积分。
- **统一资产库**：分类、文件夹、标签、收藏、分级存储（原图 / 1280px 预览图 / 360px 缩略图）、本地与 MinIO/S3 双存储适配器、批量删除与 ZIP 下载、租户存储配额控制。
- **异步任务中心**：Redis 优先级队列 + Python Worker、批量任务拆分子任务、单张失败不影响整批结果、SSE 实时进度推送、仅重试失败子任务、取消自动结算退款、宕机租约恢复。
- **事务级积分与商业化**：MySQL InnoDB 行锁 `FOR UPDATE` 冻结/结算/退款、请求幂等防重复扣费、回调幂等防重复退款、4 档商家套餐、充值包与 HMAC-SHA256 验签沙箱支付状态机。
- **SaaS 平台运营后台**：ECharts 数据看板、多租户商家审核与启停、用户与 RBAC 权限管理、AI 服务商 AES-256-GCM 密钥加密管理与实时连通测试、队列与 Worker 心跳监控、人工积分调账、订单退款与操作审计日志。

## V1.2 商业发布门禁

- 部署前阅读 [V1.2 交付报告](docs/testing/v1.2-commercial-readiness-report.md) 与 [上线操作手册](docs/deployment/v1.2-commercial-deployment.md)。
- 生产环境默认关闭真实支付和模型成本批准，不能直接开放收费；仅在真实支付、出图品质、成本及恢复验收完成后按手册放行。
- 产品与价格入口：`/welcome`。微信/支付宝为未实现渠道，不能启用。Stripe Checkout 真实交易尚需商户配置与验收。
- 生产初始化不会创建默认演示账号。下文测试账号仅用于 `APP_ENV=testing/development` 环境。

## 快速启动

### 方式一：Docker Compose 一键部署（推荐生产/测试环境）

```bash
cp .env.example .env
# 按需修改 .env 中的密钥与数据库密码
docker compose up -d --build
```

访问地址：`http://localhost:8080`

### 方式二：本地开发环境启动

1. **初始化 MySQL 8 数据库（基础表、增量迁移与种子数据）**：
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

| 角色 | 用户名 | 邮箱 | 密码 | 初始积分 |
| --- | --- | --- | --- | --- |
| 平台超级管理员 | `admin` | `admin@tide-ai.com` | `Admin@123456` | 100,000 |
| 示例商家账号 | `merchant` | `merchant@tide-ai.com` | `Merchant@123456` | 1,200 |

## 自动化测试执行

```bash
# PHP 后端集成测试 (PHPUnit)
cd backend && ./vendor/bin/phpunit --testdox

# Python AI 服务与 Worker 单元测试 (Pytest)
cd ai-service && python -m pytest -v

# Vue 3 前端类型检查、构建与单元测试 (Vitest)
cd frontend && npm run test && npm run build
```

## 文档导航

- 系统架构文档：`docs/architecture/system-architecture.md`
- 数据库设计文档（47张表）：`docs/database/database-design.md`
- OpenAPI 3.0 接口文档：`docs/api/openapi.json`（在线访问 `/api/v1/openapi.json`）
- 安装部署与备份指南：`docs/deployment/deployment-guide.md`
- 管理员与商家使用手册：`docs/guides/admin-and-merchant-guide.md`
- 自动化测试与最终验收报告：`docs/testing/acceptance-report.md`
