# P1-025 真实商用 AI 模型验收报告（Live Model Acceptance Report）

> **声明**：本文档严格区分「独立测试适配器（`verification-sandbox-image`）」与「真实商用模型 API（Seedream / OpenAI）」。严禁将 Sandbox 或 Mock 结果填写为真实模型验收通过。

## 一、执行方式与安全门禁

- **独立手动 Workflow**：`.github/workflows/live-model-smoke-test.yml`（`workflow_dispatch` 手动触发，不随常规 PR 自动消耗额度）。
- **执行脚本**：`ai-service/scripts/live_model_smoke_test.py`
- **安全约束**：
  - API Key 仅通过 GitHub Secrets（`SEEDREAM_API_KEY` / `OPENAI_API_KEY`）注入，源码与仓库零明文密钥。
  - 硬性单次生成上限：`count <= 4`；硬性费用预算上限：`max_budget_usd <= $5.00`。
  - 产物留存：脱敏请求参数、响应摘要、延迟（ms）、预估成本及真实生成图片均自动上传为 GitHub Actions Artifact 供人工复核。

## 二、当前真实商用 API 验收记录

| 模型供应商 | 模型代码 | 凭证配置状态 | 延迟 (ms) | 实际成本 (USD) | 生成产物 | 验收状态 |
|---|---|---|---|---|---|---|
| BytePlus / 火山方舟 Seedream | `seedream-5.0-pro` | 未在当前环境注入 `SEEDREAM_API_KEY` | N/A | N/A | N/A | **NOT TESTED** |
| OpenAI Image API | `openai-image-1` | 未在当前环境注入 `OPENAI_API_KEY` | N/A | N/A | N/A | **NOT TESTED** |

> **放行前必做**：在 GitHub Repository Settings → Secrets 配置 `SEEDREAM_API_KEY` / `OPENAI_API_KEY` 后，手动触发 `Live Commercial AI Model Smoke Test (P1-025 Manual)`，下载 Artifact 并由产品/视觉负责人填写上表实测数据与签字。
