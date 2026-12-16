-- TIDE AI V1.3.5: Add OpenAI Sora 2 & Sora 2 Pro Video Models (idempotent)

INSERT INTO ai_provider (code, name, adapter_class, api_base_url, api_key_encrypted, api_key_masked, auth_type, is_sandbox, timeout_seconds, max_concurrency, weight, status)
VALUES ('openai_sora', 'OpenAI Sora 2 视频生成服务', 'video_generic', 'https://api.openai.com/v1', NULL, '未配置', 'bearer', 0, 300, 4, 120, 1)
ON DUPLICATE KEY UPDATE name = VALUES(name), adapter_class = VALUES(adapter_class);

INSERT INTO ai_model (provider_id, model_code, provider_model_name, display_name, model_type, description, capabilities, is_default, is_sandbox, max_concurrency, timeout_seconds, weight, sort_order, status)
SELECT p.id, 'video-sora-2', 'sora-2', 'OpenAI Sora 2 商业视频模型', 'video_gen',
       '新一代物理真实感与声画同步带货视频模型，支持 4/8/12 秒商品展示、场景演绎与营销广告视频',
       '{"durations":[4,8,12],"aspect_ratios":["9:16","16:9","1:1"],"resolutions":["720p","1080p"],"supports_audio":true,"supports_ref_image":true,"badge":"推荐 · 声画同步"}',
       1, 0, 4, 300, 120, 1, 1
FROM ai_provider p WHERE p.code = 'openai_sora'
ON DUPLICATE KEY UPDATE display_name = VALUES(display_name), capabilities = VALUES(capabilities), sort_order = VALUES(sort_order);

INSERT INTO ai_model (provider_id, model_code, provider_model_name, display_name, model_type, description, capabilities, is_default, is_sandbox, max_concurrency, timeout_seconds, weight, sort_order, status)
SELECT p.id, 'video-sora-2-pro', 'sora-2-pro', 'OpenAI Sora 2 Pro 电影级视频模型', 'video_gen',
       '电影级高精光影与复杂运镜视频模型，适合品牌旗舰店大片、高级模特走秀与高客单价商品广告',
       '{"durations":[4,8,12,16],"aspect_ratios":["9:16","16:9","1:1"],"resolutions":["720p","1080p"],"supports_audio":true,"supports_ref_image":true,"badge":"电影级 Pro"}',
       0, 0, 2, 360, 100, 2, 1
FROM ai_provider p WHERE p.code = 'openai_sora'
ON DUPLICATE KEY UPDATE display_name = VALUES(display_name), capabilities = VALUES(capabilities), sort_order = VALUES(sort_order);

INSERT INTO ai_model_price (model_id, task_type, resolution, credits_per_unit, provider_unit_cost, platform_fee_rate, status)
SELECT m.id, 'video_gen', '720p', 80, 2.2000, 0.3000, 1 FROM ai_model m WHERE m.model_code = 'video-sora-2'
ON DUPLICATE KEY UPDATE credits_per_unit = VALUES(credits_per_unit);

INSERT INTO ai_model_price (model_id, task_type, resolution, credits_per_unit, provider_unit_cost, platform_fee_rate, status)
SELECT m.id, 'video_gen', '1080p', 140, 3.8000, 0.3000, 1 FROM ai_model m WHERE m.model_code = 'video-sora-2'
ON DUPLICATE KEY UPDATE credits_per_unit = VALUES(credits_per_unit);

INSERT INTO ai_model_price (model_id, task_type, resolution, credits_per_unit, provider_unit_cost, platform_fee_rate, status)
SELECT m.id, 'video_gen', '720p', 120, 3.5000, 0.3000, 1 FROM ai_model m WHERE m.model_code = 'video-sora-2-pro'
ON DUPLICATE KEY UPDATE credits_per_unit = VALUES(credits_per_unit);

INSERT INTO ai_model_price (model_id, task_type, resolution, credits_per_unit, provider_unit_cost, platform_fee_rate, status)
SELECT m.id, 'video_gen', '1080p', 200, 5.8000, 0.3000, 1 FROM ai_model m WHERE m.model_code = 'video-sora-2-pro'
ON DUPLICATE KEY UPDATE credits_per_unit = VALUES(credits_per_unit);
