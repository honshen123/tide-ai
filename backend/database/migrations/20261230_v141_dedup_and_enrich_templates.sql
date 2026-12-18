-- TIDE V1.4.1: 清理 ai_prompt_template 历史重复官方模版并补充多样化商业风格模版
-- 幂等执行，重复运行安全

-- 1. 清理同一 category + title 重复插入的官方精选模版（保留最小 ID）
DELETE t1 FROM `ai_prompt_template` t1
INNER JOIN `ai_prompt_template` t2
  ON t1.id > t2.id
  AND t1.tenant_id IS NULL
  AND t2.tenant_id IS NULL
  AND t1.category = t2.category
  AND t1.title = t2.title;

-- 2. 按「不存在则插入」幂等补充 9 套差异化高转化电商视觉风格模版
INSERT INTO `ai_prompt_template` (`tenant_id`, `category`, `title`, `description`, `prompt_content`, `style_tag`, `platform_tag`, `default_params`, `usage_count`, `is_featured`, `status`)
SELECT NULL, 'image_gen', '奶油风居家生活场景', '适合小家电、收纳家居、香薰与软装产品，突出温暖治愈居家氛围',
  '现代奶油风居家客厅场景，柔和午后阳光透过纱帘洒在原木与米白亚麻桌面上，商品主体自然摆放于视觉焦点，旁边点缀绿植与极简陶瓷饰品，浅景深自然虚化，干净留白构图，高质感商业实拍',
  '奶油居家风', '淘宝', '{"aspect_ratio":"3:4","resolution":"2K"}', 680, 1, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `ai_prompt_template` WHERE `tenant_id` IS NULL AND `category`='image_gen' AND `title`='奶油风居家生活场景');

INSERT INTO `ai_prompt_template` (`tenant_id`, `category`, `title`, `description`, `prompt_content`, `style_tag`, `platform_tag`, `default_params`, `usage_count`, `is_featured`, `status`)
SELECT NULL, 'image_gen', '美妆水光清透微距图', '适合护肤精华、面霜、防晒与彩妆单品，强化水润通透质感',
  '高端美妆商业摄影，清透水珠与流动水波纹环绕商品瓶身，通透冷暖平衡柔光箱打光，玻璃与膏体折射细腻高光，浅蓝白纯净渐变背景，顶部预留标题留白，8K微距商业精修',
  '水光清透风', '抖音', '{"aspect_ratio":"3:4","resolution":"2K"}', 840, 1, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `ai_prompt_template` WHERE `tenant_id` IS NULL AND `category`='image_gen' AND `title`='美妆水光清透微距图');

INSERT INTO `ai_prompt_template` (`tenant_id`, `category`, `title`, `description`, `prompt_content`, `style_tag`, `platform_tag`, `default_params`, `usage_count`, `is_featured`, `status`)
SELECT NULL, 'image_gen', '食品生鲜食欲感俯拍', '适合零食、烘焙、茶饮、生鲜与调味品，强化鲜香诱人色泽',
  '高食欲感商业美食摄影，暖调自然侧逆光勾勒食材新鲜色泽与诱人纹理，深色石板或暖木桌面搭配少量新鲜原料点缀，微距细节清晰，画面干净有层次，适合高点击率首图',
  '暖调美食风', '抖音', '{"aspect_ratio":"1:1","resolution":"2K"}', 590, 1, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `ai_prompt_template` WHERE `tenant_id` IS NULL AND `category`='image_gen' AND `title`='食品生鲜食欲感俯拍');

INSERT INTO `ai_prompt_template` (`tenant_id`, `category`, `title`, `description`, `prompt_content`, `style_tag`, `platform_tag`, `default_params`, `usage_count`, `is_featured`, `status`)
SELECT NULL, 'image_gen', '轻奢珠宝黑金质感图', '适合手表、首饰、香水、高端礼盒与金属配饰，呈现奢华高级感',
  '黑金轻奢品牌棚拍，深邃丝绒黑与暗纹黑金大理石展台，精准聚光灯突出金属拉丝与宝石切面火彩，微妙金色轮廓光与镜面倒影，杂志大片级质感，极简构图无杂物',
  '黑金轻奢风', '天猫', '{"aspect_ratio":"1:1","resolution":"2K"}', 515, 1, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `ai_prompt_template` WHERE `tenant_id` IS NULL AND `category`='image_gen' AND `title`='轻奢珠宝黑金质感图');

INSERT INTO `ai_prompt_template` (`tenant_id`, `category`, `title`, `description`, `prompt_content`, `style_tag`, `platform_tag`, `default_params`, `usage_count`, `is_featured`, `status`)
SELECT NULL, 'image_gen', '韩系自然光穿搭氛围图', '适合女装、鞋靴、箱包与日常配饰，打造高收藏率种草首图',
  '韩系极简街拍穿搭风格，柔和自然阴天散射光，浅米灰城市建筑与咖啡馆门头自然虚化背景，模特自然站姿展示服装垂坠版型与面料细节，低饱和胶片高级色调，3:4竖屏构图',
  '韩系自然风', '淘宝', '{"aspect_ratio":"3:4","resolution":"2K"}', 790, 1, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `ai_prompt_template` WHERE `tenant_id` IS NULL AND `category`='image_gen' AND `title`='韩系自然光穿搭氛围图');

INSERT INTO `ai_prompt_template` (`tenant_id`, `category`, `title`, `description`, `prompt_content`, `style_tag`, `platform_tag`, `default_params`, `usage_count`, `is_featured`, `status`)
SELECT NULL, 'image_gen', '天然大理石静物展台', '适合个护洗护、香薰、杯壶与跨境标品，干净耐看百搭',
  '商业静物产品摄影，天然米白洞石与几何石膏阶梯展台，柔和斜射窗光形成细腻树叶光斑投影，商品居中稳重呈现，高锐度还原包装印刷与材质质感，干净留白便于排版卖点',
  '质感静物风', 'Shopee', '{"aspect_ratio":"1:1","resolution":"2K"}', 640, 1, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `ai_prompt_template` WHERE `tenant_id` IS NULL AND `category`='image_gen' AND `title`='天然大理石静物展台');

INSERT INTO `ai_prompt_template` (`tenant_id`, `category`, `title`, `description`, `prompt_content`, `style_tag`, `platform_tag`, `default_params`, `usage_count`, `is_featured`, `status`)
SELECT NULL, 'image_gen', '户外露营阳光实景图', '适合运动装备、防晒服饰、便携电源与户外好物',
  '真实户外山野露营场景，金色清晨阳光穿过树林形成自然丁达尔光束，商品置于露营折叠桌或草地前景核心位置，背景远山与帐篷柔和虚化，色彩通透有活力，户外生活方式大片',
  '户外生活风', 'TikTok Shop', '{"aspect_ratio":"3:4","resolution":"2K"}', 475, 1, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `ai_prompt_template` WHERE `tenant_id` IS NULL AND `category`='image_gen' AND `title`='户外露营阳光实景图');

INSERT INTO `ai_prompt_template` (`tenant_id`, `category`, `title`, `description`, `prompt_content`, `style_tag`, `platform_tag`, `default_params`, `usage_count`, `is_featured`, `status`)
SELECT NULL, 'image_gen', '母婴柔和马卡龙场景', '适合童装、婴童用品、益智玩具与萌宠周边，安全亲和力强',
  '温馨柔和马卡龙色系商业棚拍，奶黄与浅粉云朵感柔和背景，棉质织物与圆润原木展台衬托商品柔软安全质感，均匀漫反射无硬阴影，画面明亮干净，极具亲和力',
  '柔和治愈风', '淘宝', '{"aspect_ratio":"1:1","resolution":"2K"}', 430, 1, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `ai_prompt_template` WHERE `tenant_id` IS NULL AND `category`='image_gen' AND `title`='母婴柔和马卡龙场景');

INSERT INTO `ai_prompt_template` (`tenant_id`, `category`, `title`, `description`, `prompt_content`, `style_tag`, `platform_tag`, `default_params`, `usage_count`, `is_featured`, `status`)
SELECT NULL, 'image_gen', '国潮东方美学茶饮图', '适合茶叶、中式糕点、汉服配饰、文创礼盒与国货美妆',
  '新中式东方美学商业静物摄影，温润青瓷与深胡桃木茶席展台，留白宣纸屏风背景映出淡淡竹影，暖调侧光勾勒器物与礼盒温润光泽，雅致克制的东方意境，高清商业精修',
  '新中式国潮风', '天猫', '{"aspect_ratio":"3:4","resolution":"2K"}', 560, 1, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `ai_prompt_template` WHERE `tenant_id` IS NULL AND `category`='image_gen' AND `title`='国潮东方美学茶饮图');
