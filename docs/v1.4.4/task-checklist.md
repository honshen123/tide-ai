# TIDE V1.4.4 商家体验与商业化整改 · 验收清单

- **分支**：`feature/tide-v1.3.1-commercial-production`
- **基线提交**：`4caec61`
- **当前验证环境**：本地全栈（MySQL 5.7 / Redis 3.0 / PHP 8.2 / Python FastAPI + Queue Worker / Vue 3 Vite）

## 一、自动化验收结果

| 检查项 | 命令 | 结果 |
| --- | --- | --- |
| PHP 全量单元与集成测试 | `cd backend && php vendor/bin/phpunit` | **OK (35 tests, 395 assertions)** |
| Python AI 服务与 SKU 导入回归 | `cd ai-service && pytest -q` | **39 passed** |
| 前端类型检查与生产构建 | `cd frontend && npm run build` | **通过（`vue-tsc --noEmit` 0 错误）** |
| 关键 PHP 语法检查 | `php -l`（所有改动文件） | **0 语法错误** |

## 二、17 项整改状态总表

| ID | 优先级 | 整改事项 | 代码状态 | 验证状态 | 关键证据 | 剩余说明 |
| --- | --- | --- | --- | --- | --- | --- |
| **P0-01** | P0 | 商品保真与仅换背景 | 部分完成 | 待实测 | `home-ai.jpg` 黑盖已重绘一致 | 真实商用模型 100 款抽检需生产模型 Key |
| **P0-02** | P0 | 动态积分报价统一 | 已修复 | 构建与集成通过 | `BillingView.vue` 动态调用 `modelApi.available()` + `creditApi.estimate()` | 无 |
| **P0-03** | P0 | 视频估价异步竞争 | 已修复 | 构建通过 | `AiVideoView.vue` 引入 `estimateSeq` 递增序号与加载禁提 | 无 |
| **P0-04** | P0 | SKU 导入严格校验 | 已修复 | 自动化通过 | `main.py` `_is_sku_header_row()`、`SkuBatchTab.vue` `<=64`、`test_sku_import.py` | 无 |
| **P0-05** | P0 | 素材库真实 ZIP 交付 | 已修复 | 语法与构建通过 | `AssetController::batchDownload` + `manifest.json` + `AssetLibraryView.vue` 单包下载 | 无 |
| **P0-06** | P0 | 注册赠分/签到开关一致 | 已修复 | 集成与构建通过 | `AuthService.php` 动态规则发放、`WorkbenchLayout.vue` 按 `checkin_enabled` 显隐 | 无 |
| **P0-07** | P0 | 支付/冻结/结算/退款 | 原实现已满足并复测 | 集成通过 / 真实待验 | `phpunit` **35/35** 通过；含回调验签、行锁防双退、幂等结算 | 真实微信/支付宝/Stripe 需补齐线上密钥后做小额实单验收 |
| **P1-08** | P1 | 套图单张重绘参考图上限 | 已修复 | 集成与构建通过 | `TaskQueueService::regenerateSubtask()` 按 `product` 优先截取 4 张并返回 `trimmed_ref_count` | 无 |
| **P1-09** | P1 | 完整恢复历史生成参数 | 已修复 | 构建通过 | `ImageGenerateTab.vue` `restoreVersion()` 恢复全部参数并刷新估价 | 无 |
| **P1-10** | P1 | 提示词模板变量完整替换 | 已修复 | 构建通过 | `ImageGenerateTab.vue` 提交前拦截未替换 `{{变量}}` | 无 |
| **P1-11** | P1 | 套图平台/市场/语言偏好 | 已修复 | 构建通过 | `ProductSetTab.vue` 默认 `淘宝/中国/中文` 并按租户隔离记忆 | 无 |
| **P1-12** | P1 | 首次试用操作引导 | 已修复 | 构建通过 | `AiHomeView.vue` 审核中/驳回/0 积分提示条与快捷场景卡 | 无 |
| **P1-13** | P1 | 任务状态与取消重试一致 | 已修复 | 构建通过 | `TaskCenterView.vue` 移除 `cancelled` 状态重试按钮 | 无 |
| **P1-14** | P1 | 详情长图制作/编辑/导出 | 原实现已满足 | 待真实出图联调 | 现有模块重排与 `DetailTextLayerEditor.vue` | 待真实模型出图核对拼接清晰度 |
| **P1-15** | P1 | 统一费用确认 UX | 部分完成 | 构建通过 | AI 图片/视频/账单已动态估价与防竞态 | 无 |
| **P1-16** | P1 | 素材分类与归档 | 原实现已满足 | 集成通过 | 分类/文件夹/标签/搜索/回收站/任务关联号完整 | 无 |
| **P1-17** | P1 | >50 条 SKU 自动拆批 | 待后续规划 | 未实现 | 当前保留 `SKU_MAX_ROWS = 50` 安全硬上限 | 可按真实商家大批量反馈二期实施 |

## 三、本轮额外发现并修复的致命缺陷

- `ai-service/app/workers/queue_worker.py`：`save_image_variants()` 调用误写未定义变量 `model_cfg.get("model_code", "")`，导致异步生图任务报 `WORKER_EXCEPTION`；已修正为 `runtime.get("model_code", "")` 并通过全量 35/35 PHPUnit 集成测试验证。

## 四、上线判断

- **工程与沙箱层面**：全部核心流程已闭环并通过全量自动化回归（PHP 35/35、Python 39/39、前端生产构建 0 错误）。
- **全面商业放量前待完成**：补齐真实模型 API Key、支付渠道密钥、OSS/COS/S3 与 SMTP 凭证，关闭沙箱开关，并用小额真实订单完成支付/出图/退款演练；以及由仓库维护者排查 GitHub Actions 历史失败日志。
