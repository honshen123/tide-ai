-- ============================================================================
-- TIDE 潮汐 AI 电商内容工作台 - 初始种子数据
-- 默认账号:
--   平台管理员: admin / admin@tide-ai.com / Admin@123456
--   示例商家:   merchant / merchant@tide-ai.com / Merchant@123456
-- ============================================================================

SET NAMES utf8mb4;

-- 1. 套餐方案 (4档)
INSERT INTO `membership_plan` (`id`, `code`, `name`, `description`, `price_monthly`, `price_yearly`, `duration_days`, `monthly_credits`, `image_quota`, `video_quota`, `max_concurrency`, `max_upload_mb`, `storage_quota_gb`, `max_team_members`, `allowed_models_json`, `features_json`, `sort_order`, `status`) VALUES
(1, 'free', '免费体验版', '适合个人卖家快速体验 AI 电商视觉创作', 0.00, 0.00, 30, 200, 50, 2, 2, 30, 5, 1, '["seedream-5.0-pro","verification-sandbox-image"]', '["基础AI商品图生成","每日签到领积分","5GB素材空间","单次最多4张参考图"]', 1, 1),
(2, 'basic', '基础版', '适合成长型电商店铺日常上新与主图制作', 99.00, 990.00, 30, 1800, 500, 20, 4, 30, 20, 3, '["seedream-5.0-pro","seedream-4.0","openai-image-1","verification-sandbox-image"]', '["每月1800积分","商品套图与详情长图","20GB素材空间","最多3名团队成员"]', 2, 1),
(3, 'pro', '专业版', '适合品牌商家与跨境大卖批量生产高转化素材', 299.00, 2990.00, 30, 6000, 2500, 100, 8, 30, 100, 10, '["seedream-5.0-pro","seedream-4.0","openai-image-1","video-seedance-pro","verification-sandbox-image"]', '["每月6000积分","SKU批量图与爆款复刻","AI Agent智能编排","100GB高速存储","10人协作"]', 3, 1),
(4, 'enterprise', '企业版', '面向头部品牌与MCN机构，支持高并发与专属模型路由', 999.00, 9990.00, 30, 22000, 15000, 500, 20, 30, 500, 50, '["*"]', '["每月22000积分","专属模型路由与最高并发","500GB企业资产库","50人企业团队","SLA保障"]', 4, 1)
ON DUPLICATE KEY UPDATE `name`=VALUES(`name`);

-- 2. 初始租户
INSERT INTO `sys_tenant` (`id`, `tenant_code`, `name`, `contact_name`, `contact_phone`, `contact_email`, `industry`, `audit_status`, `plan_id`, `plan_expire_at`, `storage_quota_bytes`, `max_concurrency`, `max_members`, `status`) VALUES
(1, 'TIDE_PLATFORM', 'TIDE 平台运营中心', '系统管理员', '13800000000', 'admin@tide-ai.com', '平台管理', 'approved', 4, DATE_ADD(NOW(), INTERVAL 3650 DAY), 536870912000, 20, 50, 1),
(2, 'MCH_DEMO_001', '潮汐优选跨境电商旗舰店', '林晓峰', '13900001111', 'merchant@tide-ai.com', '女装与服饰', 'approved', 3, DATE_ADD(NOW(), INTERVAL 365 DAY), 107374182400, 8, 10, 1)
ON DUPLICATE KEY UPDATE `name`=VALUES(`name`);

-- 3. 初始用户 (Admin@123456 / Merchant@123456)
INSERT INTO `sys_user` (`id`, `tenant_id`, `username`, `email`, `phone`, `password_hash`, `nickname`, `is_super_admin`, `status`) VALUES
(1, 1, 'admin', 'admin@tide-ai.com', '13800000000', '$2y$10$3UIb7cd0IfzRAVZARnRcJe1wHl2H9GW1SNCpHtBDihzNhFS3CEGvO', 'TIDE 超级管理员', 1, 1),
(2, 2, 'merchant', 'merchant@tide-ai.com', '13900001111', '$2y$10$p3eNL2cmOd1ArOXg.7fBB.PWgUjdayFoZQyKCXYzo2EpXIywPJ3Hy', '潮汐商家体验号', 0, 1)
ON DUPLICATE KEY UPDATE `nickname`=VALUES(`nickname`);

INSERT INTO `sys_tenant_user` (`tenant_id`, `user_id`, `is_owner`, `member_role`, `status`) VALUES
(1, 1, 1, 'owner', 1),
(2, 2, 1, 'owner', 1)
ON DUPLICATE KEY UPDATE `member_role`=VALUES(`member_role`);

-- 4. RBAC 角色与权限
INSERT INTO `sys_role` (`id`, `tenant_id`, `code`, `name`, `description`, `is_system`, `status`) VALUES
(1, NULL, 'super_admin', '平台超级管理员', '拥有全平台管理与模型配置权限', 1, 1),
(2, NULL, 'ops_admin', '平台运营管理员', '拥有商家、任务、财务与统计查看权限', 1, 1),
(3, NULL, 'merchant_owner', '商家主账号', '拥有本租户全部AI创作、素材与订单权限', 1, 1),
(4, NULL, 'merchant_member', '商家操作员', '拥有本租户AI创作与素材使用权限', 1, 1)
ON DUPLICATE KEY UPDATE `name`=VALUES(`name`);

INSERT INTO `sys_permission` (`id`, `code`, `name`, `module`, `http_method`, `route_pattern`) VALUES
(1, 'workspace:create', 'AI内容创作', 'workspace', 'POST', '/api/v1/generation/*'),
(2, 'workspace:assets', '资产库管理', 'assets', '*', '/api/v1/assets/*'),
(3, 'workspace:tasks', '任务管理', 'tasks', '*', '/api/v1/tasks/*'),
(4, 'workspace:billing', '套餐与充值', 'billing', '*', '/api/v1/billing/*'),
(5, 'admin:dashboard', '控制台统计', 'admin', 'GET', '/api/v1/admin/statistics*'),
(6, 'admin:tenants', '商家租户管理', 'admin', '*', '/api/v1/admin/tenants*'),
(7, 'admin:users', '用户权限管理', 'admin', '*', '/api/v1/admin/users*'),
(8, 'admin:models', 'AI模型配置与测试', 'admin', '*', '/api/v1/admin/models*'),
(9, 'admin:tasks', '全平台任务与队列监控', 'admin', '*', '/api/v1/admin/tasks*'),
(10, 'admin:credits', '积分管理与调账', 'admin', '*', '/api/v1/admin/credits*'),
(11, 'admin:orders', '套餐与订单管理', 'admin', '*', '/api/v1/admin/orders*'),
(12, 'admin:assets', '平台资产合规管理', 'admin', '*', '/api/v1/admin/assets*'),
(13, 'admin:settings', '系统配置管理', 'admin', '*', '/api/v1/admin/settings*')
ON DUPLICATE KEY UPDATE `name`=VALUES(`name`);

INSERT IGNORE INTO `sys_role_permission` (`role_id`, `permission_id`) VALUES
(1,1),(1,2),(1,3),(1,4),(1,5),(1,6),(1,7),(1,8),(1,9),(1,10),(1,11),(1,12),(1,13),
(2,1),(2,2),(2,3),(2,5),(2,6),(2,7),(2,9),(2,11),(2,12),
(3,1),(3,2),(3,3),(3,4),
(4,1),(4,2),(4,3);

INSERT IGNORE INTO `sys_user_role` (`user_id`, `role_id`) VALUES
(1, 1),
(2, 3);

-- 5. 初始积分账户与规则
INSERT INTO `credit_account` (`tenant_id`, `available_credits`, `frozen_credits`, `total_recharged`, `total_consumed`, `total_gifted`) VALUES
(1, 100000, 0, 0, 0, 100000),
(2, 1200, 0, 0, 0, 1200)
ON DUPLICATE KEY UPDATE `tenant_id`=VALUES(`tenant_id`);

INSERT INTO `credit_rule` (`rule_code`, `name`, `rule_type`, `credits_amount`, `config_json`, `description`, `status`) VALUES
('register_gift', '新用户注册赠送积分', 'grant', 200, '{"once_per_tenant":true}', '新注册商家自动获得200体验积分', 1),
('daily_checkin', '每日签到赠送积分', 'grant', 20, '{"max_per_day":1}', '每日首次签到可领取20积分', 1),
('fail_auto_refund', '任务失败自动退还积分', 'refund', 0, '{"refund_ratio":1.0,"partial_refund_failed_subtasks":true}', '生成失败或部分失败时按失败子任务自动退还对应积分', 1),
('cancel_settlement', '取消任务按未完成比例退款', 'refund', 0, '{"charge_succeeded_only":true}', '用户取消任务时仅扣除已完成子任务积分，其余退还', 1)
ON DUPLICATE KEY UPDATE `name`=VALUES(`name`);

-- 6. AI 服务商与模型 (含 Seedream 5.0 Pro、OpenAI兼容、视频预留、以及显式标识的验证测试沙箱适配器)
INSERT INTO `ai_provider` (`id`, `code`, `name`, `adapter_class`, `api_base_url`, `api_key_encrypted`, `api_key_masked`, `auth_type`, `is_sandbox`, `timeout_seconds`, `max_concurrency`, `weight`, `status`) VALUES
(1, 'seedream', '火山方舟 Seedream (Volcengine Ark)', 'seedream', 'https://ark.cn-beijing.volces.com/api/v3', NULL, '未配置', 'bearer', 0, 120, 10, 100, 1),
(2, 'openai_compatible', 'OpenAI 兼容大模型网关', 'openai_compatible', 'https://api.openai.com/v1', NULL, '未配置', 'bearer', 0, 120, 10, 100, 1),
(3, 'video_generic', 'AI 视频生成服务 (待配置)', 'video_generic', '', NULL, '未配置', 'bearer', 0, 300, 4, 100, 1),
(4, 'verification_sandbox', '本地验证测试沙箱适配器 (非真实AI)', 'verification_sandbox', 'local://sandbox', NULL, 'SANDBOX-LOCAL', 'none', 1, 30, 20, 10, 1)
ON DUPLICATE KEY UPDATE `name`=VALUES(`name`);

INSERT INTO `ai_model` (`id`, `provider_id`, `model_code`, `provider_model_name`, `display_name`, `model_type`, `description`, `capabilities`, `is_default`, `is_sandbox`, `max_concurrency`, `timeout_seconds`, `weight`, `sort_order`, `status`) VALUES
(1, 1, 'seedream-5.0-pro', 'doubao-seedream-5-0-pro', 'Seedream 5.0 Pro', 'image_gen', '火山方舟旗舰级电商生图模型，支持高精度文字渲染、1K/2K/4K多分辨率与商品一致性保持（需配置方舟API Key）', '{"resolutions":["1K","2K","4K"],"aspect_ratios":["1:1","3:4","4:3","9:16","16:9"],"max_ref_images":4,"supports_batch":true}', 1, 0, 10, 120, 100, 1, 1),
(2, 1, 'seedream-4.0', 'doubao-seedream-4-0', 'Seedream 4.0', 'image_gen', '高性价比电商商品图与场景图生成模型（需配置方舟API Key）', '{"resolutions":["1K","2K"],"aspect_ratios":["1:1","3:4","4:3","9:16","16:9"],"max_ref_images":4,"supports_batch":true}', 0, 0, 10, 120, 80, 2, 1),
(3, 2, 'openai-image-1', 'gpt-image-1', 'GPT Image 1 (OpenAI兼容)', 'image_gen', '支持通过 OpenAI 兼容网关调用的通用生图模型（需配置兼容API Key）', '{"resolutions":["1K","2K"],"aspect_ratios":["1:1","3:4","4:3","9:16","16:9"],"max_ref_images":4,"supports_batch":true}', 0, 0, 8, 120, 60, 3, 1),
(4, 2, 'tide-vision-llm', 'gpt-4o-mini', 'TIDE 多模态视觉分析模型', 'image_vision', '用于商品识别、爆款拆解、提示词反推与 Agent 规划（需配置文本/视觉API Key）', '{"supports_vision":true,"supports_json":true}', 1, 0, 15, 60, 100, 4, 1),
(5, 2, 'tide-prompt-opt', 'gpt-4o-mini', 'TIDE 提示词优化引擎', 'prompt_opt', '电商专业视觉提示词扩展与多语言营销文案生成', '{"supports_text":true}', 1, 0, 15, 60, 100, 5, 1),
(6, 3, 'video-seedance-pro', 'doubao-seedance-1-0-pro', 'Seedance 电商视频模型 (未配置)', 'video_gen', '商品图转动态带货视频与模特走秀视频，需先在模型中心配置视频服务商 API Key', '{"durations":[5,10],"aspect_ratios":["9:16","16:9","1:1"],"resolutions":["720p","1080p"]}', 1, 0, 4, 300, 100, 6, 1),
(7, 4, 'verification-sandbox-image', 'sandbox-render-v1', '沙箱联调测试适配器 (明确标记非真实AI)', 'image_gen', '仅供未配置外部API时验证队列、计费、资产存储与下载闭环，输出图片带有明确测试水印，绝不冒充真实AI生成', '{"resolutions":["1K","2K","4K"],"aspect_ratios":["1:1","3:4","4:3","9:16","16:9"],"max_ref_images":10,"is_sandbox":true}', 0, 1, 20, 30, 10, 99, 1)
ON DUPLICATE KEY UPDATE `display_name`=VALUES(`display_name`);

-- 模型定价 (按模型、任务类型、分辨率动态配置，与 v143 毛利基线一致：全套餐×全模型 >= 35%)
INSERT INTO `ai_model_price` (`model_id`, `task_type`, `resolution`, `credits_per_unit`, `provider_unit_cost`, `platform_fee_rate`, `status`) VALUES
(1, 'default', '1K', 16, 0.3600, 0.3000, 1),
(1, 'default', '2K', 28, 0.6600, 0.3000, 1),
(1, 'default', '4K', 36, 0.6600, 0.3000, 1),
(2, 'default', '1K', 6, 0.1200, 0.2500, 1),
(2, 'default', '2K', 10, 0.2000, 0.2500, 1),
(3, 'default', '1K', 12, 0.2500, 0.3000, 1),
(3, 'default', '2K', 20, 0.4000, 0.3000, 1),
(6, 'video_gen', '720p', 68, 1.5000, 0.3000, 1),
(6, 'video_gen', '1080p', 110, 2.5000, 0.3000, 1),
(7, 'default', '1K', 5, 0.0000, 0.0000, 1),
(7, 'default', '2K', 8, 0.0000, 0.0000, 1),
(7, 'default', '4K', 12, 0.0000, 0.0000, 1)
ON DUPLICATE KEY UPDATE `credits_per_unit`=VALUES(`credits_per_unit`);

-- 7. AI Agent 与 8 大电商技能
INSERT INTO `ai_agent` (`code`, `name`, `description`, `system_prompt`, `default_model_code`, `allowed_tools`, `status`) VALUES
('tide_ecommerce_agent', 'TIDE 潮汐电商创作 Agent', '专为跨境与国内电商打造的智能视觉策划与任务编排 Agent', '你是 TIDE 潮汐 AI 电商内容工作台的资深视觉总监与电商策划 Agent。你必须识别用户的商品类型、核心卖点、目标市场、目标平台、图片数量、比例和视觉风格，并生成结构化的创作方案与任务编排。', 'tide-vision-llm', '["analyze_product_image","extract_selling_points","plan_product_set","optimize_prompt","translate_marketing_copy","create_generation_task"]', 1)
ON DUPLICATE KEY UPDATE `name`=VALUES(`name`);

INSERT INTO `ai_skill` (`code`, `name`, `category`, `description`, `prompt_template`, `icon`, `sort_order`, `status`) VALUES
('product_analysis', '商品分析技能', 'analysis', '自动识别商品类目、材质工艺、颜色结构与核心差异化卖点', '分析上传的商品图，输出品类、颜色、材质、目标人群与5条高转化核心卖点。', 'Search', 1, 1),
('hero_image', '商品主图技能', 'generation', '打造高点击率(CTR)的电商首图与白底/场景主图', '围绕核心卖点设计高点击率电商主图，主体占比65%，自然棚拍布光，商业级清晰质感。', 'Picture', 2, 1),
('product_set', '商品套图技能', 'generation', '一键规划主图、卖点图、场景图、模特图、促销图完整套图', '根据目标平台与国家市场，自动规划完整电商套图序列并输出每张分镜提示词。', 'Grid', 3, 1),
('detail_page', '商品详情页技能', 'generation', '规划品牌故事、功能材质、参数对比、售后保障长图模块', '规划转化导向的商品详情长图结构，含首屏痛点、卖点拆解、材质特写、场景与售后模块。', 'Document', 4, 1),
('sku_batch', 'SKU 图片技能', 'generation', '保持商品核心外观一致，批量生成多颜色/多规格 SKU 展示图', '严格锁定原商品版型轮廓与材质细节，仅按指定SKU颜色与规格生成标准化展示图。', 'Files', 5, 1),
('viral_replicate', '爆款复刻技能', 'analysis', '拆解参考爆款构图、光影、色彩与排版结构，生成原创相似风格方案', '分析参考图的构图层次、光影方向、色板与营销结构（严禁复制第三方品牌Logo或去水印），输出原创复刻提示词。', 'MagicStick', 6, 1),
('copy_optimize', '文案优化技能', 'copywriting', '生成高搜索权重电商标题、卖点短句与促销角标文案', '结合平台搜索算法优化商品标题、核心卖点标语与行动号召文案。', 'EditPen', 7, 1),
('multilingual_marketing', '多语言营销技能', 'translation', '支持中文/英文/印尼语/泰语/越南语/马来语地道本地化营销文案转换', '将电商卖点与画面文案本地化翻译为目标市场母语表达，符合当地消费习惯。', 'Connection', 8, 1)
ON DUPLICATE KEY UPDATE `name`=VALUES(`name`);

-- 8. 精选提示词模板
INSERT INTO `ai_prompt_template` (`tenant_id`, `category`, `title`, `description`, `prompt_content`, `style_tag`, `platform_tag`, `default_params`, `usage_count`, `is_featured`, `status`) VALUES
(NULL, 'image_gen', '高级极简棚拍主图', '适用于服饰、美妆、3C配件的高级莫兰迪灰白棚拍主图', '商业电商棚拍主图，产品居中放置在微纹理暖灰石膏几何展台上，柔和侧逆光勾勒轮廓，干净极简高级留白，8K超清材质纹理，无杂物', '极简商务', '天猫', '{"resolution":"2K","aspect_ratio":"1:1","count":2}', 1280, 1, 1),
(NULL, 'image_gen', 'TikTok 印尼清新模特街拍', '东南亚热带阳光感穿搭展示图，高自然点击率', '东南亚时尚女装外景实拍，印尼雅加达现代轻奢咖啡馆自然阳光，模特优雅展示服装剪裁与垂坠质感，温暖明亮色调，真实生活氛围', 'ins风', 'TikTok Shop', '{"resolution":"2K","aspect_ratio":"3:4","count":4}', 960, 1, 1),
(NULL, 'image_gen', '科技感 3C 暗调光效图', '适用于耳机、小家电、数码配件的金属光影质感主图', '赛博轻奢科技产品广告摄影，深邃炭黑哑光背景，边缘冷蓝与暖金轮廓光，悬浮水滴或微粒子质感，微距镜头突出金属拉丝与工艺细节', '科技未来', '京东', '{"resolution":"2K","aspect_ratio":"1:1","count":2}', 745, 1, 1),
(NULL, 'product_set', '东南亚女装 5 张转化套图', '含主图、面料卖点图、咖啡馆场景图、模特上身图、大促活动图', '为女士连衣裙打造 TikTok Shop 印尼市场5张套图：1.极简棚拍主图 2.透气亲肤面料微距卖点图 3.热带度假场景图 4.模特全身穿搭展示 5.大促限时折扣海报', '高级轻奢', 'TikTok Shop', '{"platform":"TikTok Shop","market":"印尼","language":"印尼语","style":"高级轻奢"}', 620, 1, 1),
(NULL, 'detail_page', '高转化母婴/家居详情长图', '品牌信任背书+核心卖点+材质安全+使用场景+售后保障', '温暖奶油风家居产品详情长图，包含品牌故事、四大核心功能图标拆解、安全环保材质微距特写、温馨居家实景和30天无忧退换售后模块', '日系清新', '淘宝', '{"width":750,"sections":6}', 410, 1, 1),
(NULL, 'replicate', '美妆大牌水光质感复刻', '纯净玻璃折射光影与清爽水波纹背景构图方案', '高级护肤精华商业摄影，清澈水波纹与自然折射光斑背景，柔和顶光与透明亚克力折射台面，突出通透水润质感，高级极简构图', '高级轻奢', '抖音', '{"aspect_ratio":"3:4","resolution":"2K"}', 530, 1, 1)
ON DUPLICATE KEY UPDATE `title`=VALUES(`title`);

-- 9. 系统配置与数据字典
INSERT INTO `system_config` (`config_group`, `config_key`, `config_value`, `value_type`, `description`) VALUES
('site', 'site_name', 'TIDE 潮汐 AI 电商内容工作台', 'string', '平台名称'),
('site', 'site_slogan', '开启你的 AI 带货模式', 'string', '首页标语'),
('site', 'site_logo', '/logo-tide.svg', 'string', '品牌Logo路径'),
('auth', 'allow_register', 'true', 'boolean', '是否开放商家自主注册'),
('auth', 'login_rate_limit_per_min', '20', 'number', '单IP每分钟最大登录尝试次数'),
('queue', 'global_max_concurrency', '20', 'number', '全平台最大任务并发数'),
('queue', 'default_user_concurrency', '3', 'number', '单用户默认最大并发数'),
('queue', 'task_timeout_seconds', '180', 'number', '单个子任务超时时间(秒)'),
('storage', 'max_upload_mb', '30', 'number', '单文件最大上传限制(MB)'),
('payment', 'sandbox_enabled', 'true', 'boolean', '是否启用可验证的沙箱支付通道')
ON DUPLICATE KEY UPDATE `config_value`=VALUES(`config_value`);

INSERT INTO `system_dict` (`dict_type`, `dict_code`, `dict_label`, `sort_order`) VALUES
('platform','taobao','淘宝',1),('platform','tmall','天猫',2),('platform','pdd','拼多多',3),
('platform','jd','京东',4),('platform','douyin','抖音',5),('platform','tiktok_shop','TikTok Shop',6),
('platform','shopee','Shopee',7),('platform','lazada','Lazada',8),('platform','custom','自定义',9),
('market','CN','中国',1),('market','ID','印尼',2),('market','TH','泰国',3),('market','VN','越南',4),
('market','MY','马来西亚',5),('market','PH','菲律宾',6),('market','SG','新加坡',7),('market','US','美国',8),
('language','zh','中文',1),('language','en','英文',2),('language','id','印尼语',3),
('language','th','泰语',4),('language','vi','越南语',5),('language','ms','马来语',6),
('style','minimal_biz','极简商务',1),('style','luxury','高级轻奢',2),('style','promo','电商促销',3),
('style','tech_future','科技未来',4),('style','ins','ins 风',5),('style','jp_fresh','日系清新',6),
('style','eu_fashion','欧美时尚',7),('style','lifestyle','生活场景',8)
ON DUPLICATE KEY UPDATE `dict_label`=VALUES(`dict_label`);

-- 10. 欢迎系统通知
INSERT INTO `system_notice` (`tenant_id`, `user_id`, `title`, `content`, `notice_type`, `is_read`) VALUES
(2, 2, '欢迎使用 TIDE 潮汐 AI 电商内容工作台', '已为您的商家账户赠送体验积分。请在【管理后台-模型管理】中配置火山方舟 Seedream 或 OpenAI 兼容 API Key 以启用真实 AI 生图；联调验证时可显式选择【沙箱联调测试适配器】。', 'system', 0);
