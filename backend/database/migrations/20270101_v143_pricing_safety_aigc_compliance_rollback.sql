-- TIDE V1.4.3 非破坏性回滚脚本：恢复套餐月度额度、高成本模型定价基线并移除新增安全配置键

-- 1. 恢复套餐月度积分额度（回滚至 v143 前基线）
UPDATE `membership_plan`
SET `monthly_credits` = 2000,
    `features_json` = '["每月2000积分", "商品套图与详情长图", "20GB素材空间", "最多3名团队成员"]',
    `updated_at` = NOW()
WHERE `code` = 'basic';

UPDATE `membership_plan`
SET `monthly_credits` = 8000,
    `features_json` = '["每月8000积分", "SKU批量图与爆款复刻", "AI Agent智能编排", "100GB高速存储", "10人协作"]',
    `updated_at` = NOW()
WHERE `code` = 'pro';

UPDATE `membership_plan`
SET `monthly_credits` = 35000,
    `features_json` = '["每月35000积分", "专属模型路由与最高并发", "500GB企业资产库", "50人企业团队", "SLA保障"]',
    `updated_at` = NOW()
WHERE `code` = 'enterprise';

-- 2. 恢复模型积分单价（回滚至 v143 前基线）
UPDATE `ai_model_price` p
JOIN `ai_model` m ON m.id = p.model_id
SET p.credits_per_unit = CASE
    WHEN p.resolution = '1K' AND p.task_type IN ('detail_page', 'replicate') THEN 12
    WHEN p.resolution = '1K' THEN 10
    WHEN p.resolution = '2K' AND p.task_type IN ('detail_page', 'replicate') THEN 18
    WHEN p.resolution = '2K' THEN 16
    WHEN p.resolution = '4K' THEN 28
    ELSE p.credits_per_unit
  END,
  p.updated_at = NOW()
WHERE m.model_code = 'seedream-5.0-pro';

UPDATE `ai_model_price` p
JOIN `ai_model` m ON m.id = p.model_id
SET p.credits_per_unit = CASE
    WHEN p.resolution = '720p' THEN 60
    WHEN p.resolution = '1080p' THEN 100
    ELSE p.credits_per_unit
  END,
  p.updated_at = NOW()
WHERE m.model_code = 'video-seedance-pro';

UPDATE `ai_model_price` p
JOIN `ai_model` m ON m.id = p.model_id
SET p.credits_per_unit = CASE
    WHEN p.resolution = '720p' THEN 80
    WHEN p.resolution = '1080p' THEN 140
    ELSE p.credits_per_unit
  END,
  p.updated_at = NOW()
WHERE m.model_code = 'video-sora-2';

-- 3. 清理 v143 新增的图片审核与 AIGC 配置项（保留已有审计日志表与业务数据）
DELETE FROM `system_config`
WHERE `config_group` = 'safety'
  AND `config_key` IN (
    'image_moderation_enabled',
    'image_moderation_provider',
    'image_moderation_endpoint',
    'image_moderation_access_key',
    'image_moderation_secret_key',
    'image_moderation_fail_closed',
    'aigc_metadata_enabled',
    'aigc_visible_watermark'
  );
