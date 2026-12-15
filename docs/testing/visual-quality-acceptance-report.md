# Section 10 商品视觉质量验收报告（Visual Quality Acceptance Report）

> **严格分离原则**：自动化流水线测试（队列、计费、文件落盘、SKU 绑定）与人工商业视觉质量验收（真实商用 AI 出图主观评审）必须分别记录；在未注入真实商用 AI 模型 API Key 前，下列 6 大品类的人工商业视觉评分均诚实标记为 **NOT TESTED**。

## 一、自动化流水线验证状态（Pipeline Automation）

- **验证范围**：主图（`image_gen`）、商品套图（`product_set`）、详情长图（`detail_page`）、SKU 批量图（`sku_batch`）的任务拆分、异步执行、结果落盘资产库与积分结算。
- **使用适配器**：`verification-sandbox-image`（独立测试适配器，非商用出图模型）。
- **结论**：**PASS**（已在 PHPUnit 11/11 与 Playwright 全栈 E2E 中实测通过）。

## 二、6 大核心电商类目人工视觉质量验收矩阵（Real Commercial AI Output）

基准数据集定义：[manifest.json](./visual-quality-dataset/manifest.json)

| 样本编号 | 商品品类 | 原始商品图 | 真实 AI 生成结果 | 主体一致性 (1-5) | 颜色准确性 (1-5) | 结构完整性 (1-5) | 文字准确性 (1-5) | 套图风格一致性 (1-5) | SKU 对应准确率 (%) | 人工审核结论 | 失败样本分析 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| APPAREL-001 | 服装 | 待注入实拍图 | 待触发 live-model | NOT TESTED | NOT TESTED | NOT TESTED | NOT TESTED | NOT TESTED | NOT TESTED | **NOT TESTED** | 待实测采集 |
| FOOTWEAR-BAG-001 | 鞋包 | 待注入实拍图 | 待触发 live-model | NOT TESTED | NOT TESTED | NOT TESTED | NOT TESTED | NOT TESTED | NOT TESTED | **NOT TESTED** | 待实测采集 |
| BEAUTY-001 | 美妆 | 待注入实拍图 | 待触发 live-model | NOT TESTED | NOT TESTED | NOT TESTED | NOT TESTED | NOT TESTED | NOT TESTED | **NOT TESTED** | 待实测采集 |
| HOME-001 | 家居 | 待注入实拍图 | 待触发 live-model | NOT TESTED | NOT TESTED | NOT TESTED | NOT TESTED | NOT TESTED | NOT TESTED | **NOT TESTED** | 待实测采集 |
| FOOD-001 | 食品 | 待注入实拍图 | 待触发 live-model | NOT TESTED | NOT TESTED | NOT TESTED | NOT TESTED | NOT TESTED | NOT TESTED | **NOT TESTED** | 待实测采集 |
| DIGITAL-001 | 数码产品 | 待注入实拍图 | 待触发 live-model | NOT TESTED | NOT TESTED | NOT TESTED | NOT TESTED | NOT TESTED | NOT TESTED | **NOT TESTED** | 待实测采集 |
