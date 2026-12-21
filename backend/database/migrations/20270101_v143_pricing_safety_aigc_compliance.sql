-- TIDE V1.4.3: 商业毛利重算（消除年付倒挂，确保全套餐×全模型毛利率 >= 35%）+ 图片合规审核与 AIGC 标识配置

-- 1. 重算会员套餐月度积分额度（使最低单积分折算价 Enterprise 年付 = 9990 / (22000*12) = 0.03784 元/积分，彻底消除年付倒挂）
UPDATE `membership_plan`
SET `monthly_credits` = 1800,
    `features_json` = '["每月1800积分", "商品套图与详情长图", "20GB素材空间", "最多3名团队成员"]',
    `updated_at` = NOW()
WHERE `code` = 'basic';

UPDATE `membership_plan`
SET `monthly_credits` = 6000,
    `features_json` = '["每月6000积分", "SKU批量图与爆款复刻", "AI Agent智能编排", "100GB高速存储", "10人协作"]',
    `updated_at` = NOW()
WHERE `code` = 'pro';

UPDATE `membership_plan`
SET `monthly_credits` = 22000,
    `features_json` = '["每月22000积分", "专属模型路由与最高并发", "500GB企业资产库", "50人企业团队", "SLA保障"]',
    `updated_at` = NOW()
WHERE `code` = 'enterprise';

-- 2. 重算高成本模型单次消耗积分（保证即使在企业版年付 0.03784 元/积分 最低单价下，全组合毛利率仍 >= 37%）
-- Seedream 5.0 Pro: 1K 成本 0.36 -> 16 积分 (0.605元, 毛利 40.5%); 2K 成本 0.66 -> 28 积分 (1.060元, 毛利 37.7%); 4K -> 36 积分 (51.5%)
UPDATE `ai_model_price` p
JOIN `ai_model` m ON m.id = p.model_id
SET p.credits_per_unit = CASE
    WHEN p.resolution = '1K' AND p.task_type IN ('detail_page', 'replicate') THEN 18
    WHEN p.resolution = '1K' THEN 16
    WHEN p.resolution = '2K' AND p.task_type IN ('detail_page', 'replicate') THEN 30
    WHEN p.resolution = '2K' THEN 28
    WHEN p.resolution = '4K' THEN 36
    ELSE GREATEST(p.credits_per_unit, 16)
  END,
  p.updated_at = NOW()
WHERE m.model_code = 'seedream-5.0-pro';

-- Seedance 电商视频模型: 720p 成本 1.50 -> 68 积分 (2.573元, 毛利 41.7%); 1080p 成本 2.50 -> 110 积分 (4.162元, 毛利 39.9%)
UPDATE `ai_model_price` p
JOIN `ai_model` m ON m.id = p.model_id
SET p.credits_per_unit = CASE
    WHEN p.resolution = '720p' THEN 68
    WHEN p.resolution = '1080p' THEN 110
    ELSE GREATEST(p.credits_per_unit, 68)
  END,
  p.updated_at = NOW()
WHERE m.model_code = 'video-seedance-pro';

-- OpenAI Sora 2 视频模型: 720p 成本 2.20 -> 96 积分 (3.633元, 毛利 39.4%); 1080p 成本 3.80 -> 165 积分 (6.244元, 毛利 39.1%)
UPDATE `ai_model_price` p
JOIN `ai_model` m ON m.id = p.model_id
SET p.credits_per_unit = CASE
    WHEN p.resolution = '720p' THEN 96
    WHEN p.resolution = '1080p' THEN 165
    ELSE GREATEST(p.credits_per_unit, 96)
  END,
  p.updated_at = NOW()
WHERE m.model_code = 'video-sora-2';

-- 3. 补齐第三方图片内容安全审核与 AIGC 合规标识配置项
INSERT IGNORE INTO `system_config` (`config_group`, `config_key`, `config_value`, `value_type`, `description`) VALUES
('safety', 'image_moderation_enabled', '1', 'boolean', '是否开启图片鉴黄与侵权审核'),
('safety', 'image_moderation_provider', 'local', 'string', '图片审核服务商（local / aliyun_green / tencent_ims / custom_webhook）'),
('safety', 'image_moderation_endpoint', '', 'string', '第三方图片审核接口地址（阿里云/腾讯云/自定义Webhook）'),
('safety', 'image_moderation_access_key', '', 'string', '第三方图片审核 AccessKey / SecretId'),
('safety', 'image_moderation_secret_key', '', 'string', '第三方图片审核 SecretKey（加密存库）'),
('safety', 'image_moderation_fail_closed', '1', 'boolean', '第三方图片审核异常时是否阻断放行'),
('safety', 'aigc_metadata_enabled', '1', 'boolean', '是否为 AI 生成内容写入 AIGC 合规隐式元数据标识'),
('safety', 'aigc_visible_watermark', '0', 'boolean', '是否为 AI 生成图片叠加可见合规角标');
