<?php
declare(strict_types=1);

namespace app\controller\api;

use app\common\ApiResponse;
use think\facade\Db;
use think\Request;
use think\Response;

class OperationsController
{
    /**
     * 第九阶段: 爆款趋势分析（严格区分【真实平台数据】与【AI 趋势预测】，绝不混淆）
     */
    public function trends(Request $request): Response
    {
        $platform = trim((string)$request->get('platform', ''));
        $market = trim((string)$request->get('market', ''));
        $category = trim((string)$request->get('category', ''));

        // 1. 真实数据：来自本平台 ai_prompt_template 与 statistics_daily / ai_generation_task
        $tplQuery = Db::name('ai_prompt_template')->where('status', 1);
        if ($platform !== '') {
            $tplQuery->where('platform_tag', $platform);
        }
        if ($category !== '') {
            $tplQuery->where('category', $category);
        }
        if ($market !== '') {
            $tplQuery->where('title|description|prompt_content', 'like', "%{$market}%");
        }
        $templates = $tplQuery->order('usage_count', 'desc')->select()->toArray();

        $dailyRows = Db::name('statistics_daily')
            ->where('stat_date', '>=', date('Y-m-d', strtotime('-6 days')))
            ->order('stat_date', 'asc')
            ->select()
            ->toArray();

        $taskTypeCounts = Db::name('ai_generation_task')
            ->where('tenant_id', (int)$request->tenantId)
            ->whereNull('deleted_at')
            ->field('task_type, COUNT(*) as count')
            ->group('task_type')
            ->select()
            ->toArray();

        // 2. AI 趋势预测数据（显式标记 is_ai_prediction=true，与真实数据分离）
        $marketLabel = $market ?: '东南亚及国内综合市场';
        $platformLabel = $platform ?: 'TikTok Shop / 天猫 / 抖音';
        $aiPredictions = [
            'is_ai_prediction' => true,
            'disclaimer'       => '以下关键词热度与视觉趋势洞察为 AI 模型基于电商类目经验生成的预测建议，非第三方平台实时销量数据。',
            'market'           => $marketLabel,
            'platform'         => $platformLabel,
            'keywords'         => [
                ['keyword' => '高级极简棚拍', 'heat_index' => 94, 'growth' => '+28%', 'scene' => '女装/配饰主图'],
                ['keyword' => '热带自然光街拍', 'heat_index' => 91, 'growth' => '+35%', 'scene' => 'TikTok Shop 印尼/泰国'],
                ['keyword' => '微距面料工艺特写', 'heat_index' => 87, 'growth' => '+19%', 'scene' => '卖点图/详情页'],
                ['keyword' => '暗调金属轮廓光', 'heat_index' => 84, 'growth' => '+22%', 'scene' => '3C数码/小家电'],
                ['keyword' => '奶油风居家场景', 'heat_index' => 82, 'growth' => '+16%', 'scene' => '家居/母婴'],
            ],
            'visual_analysis' => [
                [
                    'title'       => '东南亚高点击率服饰视觉结构',
                    'ratio'       => '3:4 竖屏',
                    'lighting'    => '自然暖调侧逆光',
                    'composition' => '主体居中占比 62% + 顶部 18% 促销标题留白',
                    'palette'     => ['#F6F1EA', '#D8B998', '#3E5BFF', '#20232B'],
                ],
                [
                    'title'       => '3C 数码暗调质感转化结构',
                    'ratio'       => '1:1 方形',
                    'lighting'    => '冷蓝+暖金双边缘轮廓光',
                    'composition' => '45° 悬浮透视 + 底部核心参数卖点角标',
                    'palette'     => ['#141B2D', '#408AFF', '#F5A623', '#FFFFFF'],
                ],
            ],
        ];

        return ApiResponse::success([
            'real_data' => [
                'is_real_data'     => true,
                'templates'        => $templates,
                'heat_trend_7d'    => $dailyRows,
                'task_type_counts' => $taskTypeCounts,
            ],
            'ai_predictions' => $aiPredictions,
        ]);
    }
}
