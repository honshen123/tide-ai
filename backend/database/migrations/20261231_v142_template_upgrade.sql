-- TIDE V1.4.2: AI 图片与 AI 视频模版功能全面升级
-- 1) 用户模版收藏表 ai_prompt_template_favorite
-- 2) 10 套官方精选 AI 视频脚本模版入库（幂等）
-- 3) 补充官方图片模版默认封面与后台模版管理权限码

CREATE TABLE IF NOT EXISTS `ai_prompt_template_favorite` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `template_id` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tpl_fav_user` (`user_id`, `template_id`),
  KEY `idx_tpl_fav_tenant` (`tenant_id`, `user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='用户模版收藏表';

-- 补充部分官方图片模版默认样片封面（仅在 cover_url 为空时填充）
UPDATE `ai_prompt_template` SET `cover_url` = '/images/welcome/home-ai.jpg'
WHERE `tenant_id` IS NULL AND `category` = 'image_gen' AND (`cover_url` IS NULL OR `cover_url` = '')
  AND `title` IN ('奶油风居家生活场景', '天然大理石静物展台', '母婴柔和马卡龙场景');

UPDATE `ai_prompt_template` SET `cover_url` = '/images/welcome/apparel-ai.jpg'
WHERE `tenant_id` IS NULL AND `category` = 'image_gen' AND (`cover_url` IS NULL OR `cover_url` = '')
  AND `title` IN ('TikTok 印尼清新模特街拍', '韩系自然光穿搭氛围图', '高级极简棚拍主图');

UPDATE `ai_prompt_template` SET `cover_url` = '/images/welcome/beauty-ai.jpg'
WHERE `tenant_id` IS NULL AND `category` = 'image_gen' AND (`cover_url` IS NULL OR `cover_url` = '')
  AND `title` IN ('美妆水光清透微距图', '轻奢珠宝黑金质感图', '国潮东方美学茶饮图');

-- 10 套官方精选 AI 视频脚本模版（幂等写入）
INSERT INTO `ai_prompt_template` (`tenant_id`, `category`, `title`, `description`, `prompt_content`, `style_tag`, `platform_tag`, `cover_url`, `default_params`, `usage_count`, `is_featured`, `status`)
SELECT NULL, 'video', '爆款首图 3 秒强吸睛种草', '适合抖音/TikTok 信息流投放，前 3 秒快速聚焦核心卖点',
  '电影级电商带货短视频，主角商品为{{商品名称}}，突出{{核心卖点}}。镜头从快速推近特写开场，暖调自然窗光勾勒产品材质高光，中景展示使用瞬间与真实质感，节奏紧凑干脆，高转化竖屏构图，配合清脆环境音效',
  '爆款带货', '抖音', '/images/welcome/beauty-ai.jpg',
  '{"aspect_ratio":"9:16","resolution":"1080p","duration":8,"with_audio":true,"recommended_model":"video-sora-2","shots":["0-2s 强钩子特写","2-5s 卖点演示","5-8s 质感定格"]}',
  460, 1, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `ai_prompt_template` WHERE `tenant_id` IS NULL AND `category`='video' AND `title`='爆款首图 3 秒强吸睛种草');

INSERT INTO `ai_prompt_template` (`tenant_id`, `category`, `title`, `description`, `prompt_content`, `style_tag`, `platform_tag`, `cover_url`, `default_params`, `usage_count`, `is_featured`, `status`)
SELECT NULL, 'video', 'TikTok 东南亚快节奏开箱', '适合跨境日用、美妆与小家电，高节奏手部演示拉满完播率',
  'TikTok Shop 热门快节奏手持开箱视频，桌面明亮热带自然光，真实手部优雅拆开{{商品名称}}包装并展示{{核心卖点}}，丝滑运镜切换微距细节，色彩明快通透，竖屏 9:16，附带真实开箱轻脆音效',
  '爆款带货', 'TikTok Shop', '/images/welcome/home-ai.jpg',
  '{"aspect_ratio":"9:16","resolution":"720p","duration":8,"with_audio":true,"recommended_model":"video-sora-2","shots":["0-2s 拆盒入镜","2-6s 手持演示","6-8s 亮点特写"]}',
  410, 1, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `ai_prompt_template` WHERE `tenant_id` IS NULL AND `category`='video' AND `title`='TikTok 东南亚快节奏开箱');

INSERT INTO `ai_prompt_template` (`tenant_id`, `category`, `title`, `description`, `prompt_content`, `style_tag`, `platform_tag`, `cover_url`, `default_params`, `usage_count`, `is_featured`, `status`)
SELECT NULL, 'video', '美妆精华水光流动实测', '适合护肤、精华、面霜、彩妆，凸显水润光泽与流动性',
  '高端美妆微距商业短片，{{商品名称}}瓶身置于清透水波展台，镜头缓慢环绕捕捉水珠飞溅与精华滴落的细腻慢动作，突出{{核心卖点}}，冷暖平衡柔光箱打光，高级护肤广告质感',
  '爆款带货', '抖音', '/images/welcome/beauty-ai.jpg',
  '{"aspect_ratio":"9:16","resolution":"1080p","duration":5,"with_audio":false,"recommended_model":"video-seedance-pro","shots":["0-2s 水波滴落","2-5s 瓶身环绕"]}',
  385, 1, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `ai_prompt_template` WHERE `tenant_id` IS NULL AND `category`='video' AND `title`='美妆精华水光流动实测');

INSERT INTO `ai_prompt_template` (`tenant_id`, `category`, `title`, `description`, `prompt_content`, `style_tag`, `platform_tag`, `cover_url`, `default_params`, `usage_count`, `is_featured`, `status`)
SELECT NULL, 'video', '轻奢单品 360° 环绕棚拍大片', '适合箱包、腕表、珠宝、香氛及品牌旗舰店首图视频',
  '品牌杂志级商业棚拍视频，{{商品名称}}稳重置于天然石材展台中央，摄影机 360 度平稳轨道环绕，精准聚光灯勾勒金属与材质边缘高光，展现{{核心卖点}}，低饱和极简背景，4K 电影级胶片质感',
  '质感大片', '天猫', NULL,
  '{"aspect_ratio":"1:1","resolution":"1080p","duration":5,"with_audio":false,"recommended_model":"video-seedance-pro","shots":["0-3s 缓慢环绕","3-5s 高光定格"]}',
  350, 1, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `ai_prompt_template` WHERE `tenant_id` IS NULL AND `category`='video' AND `title`='轻奢单品 360° 环绕棚拍大片');

INSERT INTO `ai_prompt_template` (`tenant_id`, `category`, `title`, `description`, `prompt_content`, `style_tag`, `platform_tag`, `cover_url`, `default_params`, `usage_count`, `is_featured`, `status`)
SELECT NULL, 'video', '3C 数码暗调科技光轨转场', '适合耳机、键鼠、充电宝、小家电与智能硬件',
  '暗调科技商业广告视频，{{商品名称}}悬浮于深空灰金属质感空间，冷蓝与暖金双边缘光轨沿机身线条流动扫过，微距推进展示精密接口与{{核心卖点}}，节奏利落有未来感，配低沉科技转场音效',
  '质感大片', '京东', NULL,
  '{"aspect_ratio":"16:9","resolution":"1080p","duration":8,"with_audio":true,"recommended_model":"video-sora-2","shots":["0-3s 光轨点亮","3-6s 精密微距","6-8s 悬浮全景"]}',
  315, 1, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `ai_prompt_template` WHERE `tenant_id` IS NULL AND `category`='video' AND `title`='3C 数码暗调科技光轨转场');

INSERT INTO `ai_prompt_template` (`tenant_id`, `category`, `title`, `description`, `prompt_content`, `style_tag`, `platform_tag`, `cover_url`, `default_params`, `usage_count`, `is_featured`, `status`)
SELECT NULL, 'video', '新中式国潮茶饮微距意境', '适合茶叶、中式糕点、香薰与国风礼盒',
  '东方美学商业短片，温润青瓷茶席与深胡桃木桌面，轻柔茶烟袅袅升起，镜头缓慢平移展现{{商品名称}}礼盒与器物纹理，突出{{核心卖点}}，午后暖阳竹影摇曳，意境雅致克制',
  '质感大片', '天猫', NULL,
  '{"aspect_ratio":"9:16","resolution":"1080p","duration":8,"with_audio":true,"recommended_model":"video-sora-2","shots":["0-3s 竹影茶烟","3-6s 礼盒推镜","6-8s 东方留白"]}',
  260, 1, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `ai_prompt_template` WHERE `tenant_id` IS NULL AND `category`='video' AND `title`='新中式国潮茶饮微距意境');

INSERT INTO `ai_prompt_template` (`tenant_id`, `category`, `title`, `description`, `prompt_content`, `style_tag`, `platform_tag`, `cover_url`, `default_params`, `usage_count`, `is_featured`, `status`)
SELECT NULL, 'video', '沉浸式桌面 ASMR 开箱特写', '适合文创、数码配件、香薰、礼盒，强沉浸感高停留时长',
  '第一视角沉浸式 ASMR 开箱特写，柔光木质书桌，镜头近距离记录打开{{商品名称}}磁吸礼盒、抚过表面肌理并启动使用的全过程，重点呈现{{核心卖点}}，细节清晰锐利，配清晰细腻环境白噪音',
  '口播开箱', '淘宝', '/images/welcome/home-ai.jpg',
  '{"aspect_ratio":"9:16","resolution":"1080p","duration":12,"with_audio":true,"recommended_model":"video-sora-2","shots":["0-4s 轻启礼盒","4-8s 材质微距","8-12s 使用演示"]}',
  295, 1, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `ai_prompt_template` WHERE `tenant_id` IS NULL AND `category`='video' AND `title`='沉浸式桌面 ASMR 开箱特写');

INSERT INTO `ai_prompt_template` (`tenant_id`, `category`, `title`, `description`, `prompt_content`, `style_tag`, `platform_tag`, `cover_url`, `default_params`, `usage_count`, `is_featured`, `status`)
SELECT NULL, 'video', '服饰多角度上身动态走秀', '适合女装、男装、鞋靴、箱包，展示垂坠版型与动态垂感',
  '韩系自然光街拍穿搭短视频，模特身着{{商品名称}}自然迈步转身，镜头由全身平稳推至面料细节，充分展现剪裁轮廓与{{核心卖点}}，浅米灰城市街景柔焦虚化，自然胶片色调',
  '口播开箱', '淘宝', '/images/welcome/apparel-ai.jpg',
  '{"aspect_ratio":"9:16","resolution":"1080p","duration":5,"with_audio":false,"recommended_model":"video-seedance-pro","shots":["0-2s 迈步全景","2-5s 转身面料特写"]}',
  340, 1, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `ai_prompt_template` WHERE `tenant_id` IS NULL AND `category`='video' AND `title`='服饰多角度上身动态走秀');

INSERT INTO `ai_prompt_template` (`tenant_id`, `category`, `title`, `description`, `prompt_content`, `style_tag`, `platform_tag`, `cover_url`, `default_params`, `usage_count`, `is_featured`, `status`)
SELECT NULL, 'video', '奶油风居家生活氛围短片', '适合家居收纳、小家电、灯饰与母婴软装',
  '现代奶油风温馨居家场景，金色午后阳光透过微风拂动的纱帘洒入客厅，镜头轻盈滑过原木桌面上的{{商品名称}}，自然演绎{{核心卖点}}，治愈温暖氛围感，适合种草信息流',
  '场景种草', '淘宝', '/images/welcome/home-ai.jpg',
  '{"aspect_ratio":"9:16","resolution":"720p","duration":8,"with_audio":true,"recommended_model":"video-sora-2","shots":["0-3s 纱帘光影","3-6s 居家入镜","6-8s 细节特写"]}',
  275, 1, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `ai_prompt_template` WHERE `tenant_id` IS NULL AND `category`='video' AND `title`='奶油风居家生活氛围短片');

INSERT INTO `ai_prompt_template` (`tenant_id`, `category`, `title`, `description`, `prompt_content`, `style_tag`, `platform_tag`, `cover_url`, `default_params`, `usage_count`, `is_featured`, `status`)
SELECT NULL, 'video', '户外露营阳光实景种草', '适合防晒服饰、户外装备、便携电源与运动水杯',
  '真实山野露营生活方式短片，清晨金色阳光穿透树林，镜头跟随手部将{{商品名称}}摆放在露营折叠桌上，微风轻拂背景远山与帐篷柔焦虚化，突出{{核心卖点}}，色彩明亮富有生命力',
  '场景种草', 'TikTok Shop', NULL,
  '{"aspect_ratio":"16:9","resolution":"1080p","duration":8,"with_audio":true,"recommended_model":"video-sora-2","shots":["0-3s 山野晨光","3-6s 户外实景","6-8s 品牌定格"]}',
  230, 1, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `ai_prompt_template` WHERE `tenant_id` IS NULL AND `category`='video' AND `title`='户外露营阳光实景种草');

-- 后台模版管理细粒度 RBAC 权限码
INSERT IGNORE INTO `sys_permission` (`code`, `name`, `module`, `http_method`, `route_pattern`) VALUES
('admin:template:view', '模版库查看', 'admin', 'GET', '/api/v1/admin/templates'),
('admin:template:edit', '模版库管理', 'admin', '*', '/api/v1/admin/templates*');

INSERT IGNORE INTO `sys_role_permission` (`role_id`, `permission_id`)
SELECT 1, id FROM `sys_permission`
WHERE `code` IN ('admin:template:view', 'admin:template:edit');
