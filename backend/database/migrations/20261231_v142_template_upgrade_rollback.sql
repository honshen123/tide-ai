-- TIDE V1.4.2 非破坏性回滚脚本：仅下架 v142 预置官方视频模版，保留用户收藏记录
UPDATE `ai_prompt_template`
SET `status` = 0, `updated_at` = NOW()
WHERE `tenant_id` IS NULL AND `category` = 'video';

-- 若确认需彻底回退且无用户收藏记录，可手动取消注释以下语句：
-- DROP TABLE IF EXISTS `ai_prompt_template_favorite`;
