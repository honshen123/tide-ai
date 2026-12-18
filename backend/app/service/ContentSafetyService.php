<?php
declare(strict_types=1);

namespace app\service;

use app\common\BizException;
use think\facade\Db;

class ContentSafetyService
{
    /**
     * 内置合规底线规则（违法违规、去除第三方水印、高仿侵权等）
     */
    private const BUILTIN_RULES = [
        'remove_watermark'  => '/(去除.{0,4}水印|去水印|擦除.{0,4}水印|抹除.{0,4}logo|remove\s+watermark)/iu',
        'counterfeit_brand' => '/(高仿.{0,6}(奢侈品|名牌|大牌)|假冒.{0,4}品牌|1比1复刻.{0,4}(LV|Gucci|Chanel|Nike|Adidas))/iu',
        'illegal_adult'     => '/(色情|裸体|黄暴|成人色情|porn|nsfw|nude)/iu',
        'illegal_violence'  => '/(暴力血腥|恐怖袭击|违禁枪支|制作炸药|毒品交易)/iu',
    ];

    /**
     * 校验提示词与标题内容安全，违规直接拦截（不扣减任何积分）并写入审计表
     */
    public function assertSafeContent(int $tenantId, int $userId, string $scene, string $text, string $ip = ''): void
    {
        $enabled = (string)(Db::name('system_config')->where('config_key', 'content_safety_enabled')->value('config_value') ?? '1');
        if (in_array(strtolower($enabled), ['0', 'false', 'off'], true)) {
            return;
        }

        $text = trim($text);
        if ($text === '') {
            return;
        }

        $matchedRule = '';
        foreach (self::BUILTIN_RULES as $ruleName => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                $matchedRule = "builtin:{$ruleName}";
                break;
            }
        }

        if ($matchedRule === '') {
            $rawKeywords = (string)(Db::name('system_config')->where('config_key', 'content_safety_keywords')->value('config_value') ?? '');
            $keywords = array_filter(array_map('trim', preg_split('/[,，\n]+/u', $rawKeywords) ?: []));
            $lowerText = mb_strtolower($text, 'UTF-8');
            foreach ($keywords as $kw) {
                if ($kw !== '' && mb_stripos($lowerText, mb_strtolower($kw, 'UTF-8')) !== false) {
                    $matchedRule = "keyword:{$kw}";
                    break;
                }
            }
        }

        if ($matchedRule !== '') {
            Db::name('content_safety_audit')->insert([
                'tenant_id'       => $tenantId,
                'user_id'         => $userId,
                'scene'           => mb_substr($scene, 0, 32),
                'content_excerpt' => mb_substr($text, 0, 500),
                'matched_rule'    => mb_substr($matchedRule, 0, 128),
                'action'          => 'blocked',
                'ip'              => mb_substr($ip, 0, 64),
                'created_at'      => date('Y-m-d H:i:s'),
            ]);

            throw new BizException(
                '内容安全审核未通过：检测到违规词、侵权仿冒或去除第三方水印指令，已拦截本次生成（未扣除任何积分）。',
                42290,
                422
            );
        }
    }

    public function listAuditLogs(int $limit = 100): array
    {
        return Db::name('content_safety_audit')->alias('a')
            ->leftJoin('sys_tenant t', 't.id = a.tenant_id')
            ->leftJoin('sys_user u', 'u.id = a.user_id')
            ->field('a.*, t.name as tenant_name, u.username')
            ->order('a.id', 'desc')
            ->limit(max(1, min(200, $limit)))
            ->select()
            ->toArray();
    }
}
