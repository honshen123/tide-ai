<?php
declare(strict_types=1);

namespace app\controller\api;

use app\common\ApiResponse;
use app\common\RedisClient;
use app\common\ServiceAuth;
use app\service\ModelCenterService;
use think\facade\Db;
use think\Request;
use think\Response;
use Throwable;

class OperationsController
{
    /**
     * 爆款趋势分析：
     * 1) real_data: 实时查询本平台模板引用、7日创作趋势与租户任务分布
     * 2) ai_predictions: 按平台 + 市场 + 分类调用 AI 服务动态生成（带 24h Redis 缓存，支持手动刷新）
     */
    public function trends(Request $request): Response
    {
        $platform = trim((string)$request->get('platform', ''));
        $market = trim((string)$request->get('market', ''));
        $category = trim((string)$request->get('category', ''));
        $forceRefresh = in_array(strtolower(trim((string)$request->get('refresh', ''))), ['1', 'true', 'yes'], true);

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
        $rawTemplates = $tplQuery->order('usage_count', 'desc')->order('id', 'asc')->select()->toArray();
        $templates = [];
        $seenTpl = [];
        foreach ($rawTemplates as $t) {
            $k = ($t['category'] ?? '') . '::' . trim((string)($t['title'] ?? ''));
            if (isset($seenTpl[$k])) {
                continue;
            }
            $seenTpl[$k] = true;
            $templates[] = $t;
        }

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

        // 2. 动态 AI 趋势分析（按 平台+市场+分类 组合缓存 24 小时，支持 refresh=1 实时重算）
        $cacheKey = 'tide:trends:ai:' . md5($platform . '|' . $market . '|' . $category);
        $aiPredictions = null;
        $fromCache = false;

        if (!$forceRefresh) {
            try {
                $cachedRaw = RedisClient::instance()->get($cacheKey);
                if (is_string($cachedRaw) && $cachedRaw !== '') {
                    $decoded = json_decode($cachedRaw, true);
                    if (is_array($decoded) && !empty($decoded['keywords'])) {
                        $aiPredictions = $decoded;
                        $fromCache = true;
                    }
                }
            } catch (Throwable $e) {
                // Redis 不可用时平滑降级为实时计算
            }
        }

        if ($aiPredictions === null) {
            $llmModelId = (int)Db::name('ai_model')
                ->whereIn('model_type', ['image_vision', 'prompt_opt', 'text'])
                ->where('status', 1)
                ->order('is_default', 'desc')
                ->value('id');
            $runtime = $llmModelId > 0 ? (new ModelCenterService())->resolveModelRuntimeConfig($llmModelId) : null;

            try {
                $resp = ServiceAuth::postToAiService('/internal/assist', [
                    'action'        => 'trend_insights',
                    'tenant_id'     => (int)$request->tenantId,
                    'payload'       => [
                        'platform' => $platform,
                        'market'   => $market,
                        'category' => $category,
                    ],
                    'assets'        => [],
                    'model_runtime' => $runtime,
                ], 25.0);
                if (is_array($resp) && !empty($resp['keywords'])) {
                    $aiPredictions = $resp;
                    try {
                        RedisClient::instance()->setex($cacheKey, 86400, json_encode($aiPredictions, JSON_UNESCAPED_UNICODE));
                    } catch (Throwable $e) {
                        // 忽略缓存写入异常
                    }
                }
            } catch (Throwable $e) {
                $aiPredictions = null;
            }
        }

        if ($aiPredictions === null) {
            $marketLabel = $market ?: '东南亚及国内综合市场';
            $platformLabel = $platform ?: '综合电商平台';
            $aiPredictions = [
                'is_ai_prediction' => true,
                'llm_used'         => false,
                'source'           => 'fallback',
                'generated_at'     => date('Y-m-d H:i:s'),
                'market'           => $marketLabel,
                'platform'         => $platformLabel,
                'disclaimer'       => '智能分析服务暂忙，当前展示基础参考建议，可点击右上角重新分析。',
                'keywords'         => [
                    [
                        'keyword'            => '高级极简棚拍',
                        'heat_index'         => 92,
                        'growth'             => '+26%',
                        'scene'              => "{$marketLabel} · 服饰/美妆主图",
                        'recommended_prompt' => "{$platformLabel} {$marketLabel}商业商品主图摄影，高级极简棚拍，柔光箱侧逆光，主体居中突出材质细节，干净留白",
                    ],
                ],
                'visual_analysis'  => [],
            ];
        }

        $aiPredictions['cached'] = $fromCache;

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
