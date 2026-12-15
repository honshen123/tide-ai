<?php
declare(strict_types=1);

namespace app\controller\api;

use app\common\ApiResponse;
use app\common\BizException;
use app\common\EnvLoader;
use app\common\IdGenerator;
use app\service\ModelCenterService;
use app\service\StorageService;
use app\service\TaskQueueService;
use GuzzleHttp\Client;
use think\facade\Db;
use think\Request;
use think\Response;
use Throwable;

class AgentController
{
    public function skills(): Response
    {
        $skills = Db::name('ai_skill')->where('status', 1)->order('sort_order', 'asc')->select()->toArray();
        return ApiResponse::success($skills);
    }

    public function conversations(Request $request): Response
    {
        $items = Db::name('ai_conversation')
            ->where('tenant_id', (int)$request->tenantId)
            ->where('user_id', (int)$request->userId)
            ->whereNull('deleted_at')
            ->order('updated_at', 'desc')
            ->limit(30)
            ->select()
            ->toArray();
        return ApiResponse::success($items);
    }

    public function conversationDetail(Request $request, string $no): Response
    {
        $conv = Db::name('ai_conversation')
            ->where('conversation_no', $no)
            ->where('tenant_id', (int)$request->tenantId)
            ->whereNull('deleted_at')
            ->find();
        if (!$conv) {
            throw new BizException('对话不存在或无权访问', 40450, 404);
        }
        $messages = Db::name('ai_message')
            ->where('conversation_id', $conv['id'])
            ->order('id', 'asc')
            ->select()
            ->toArray();
        foreach ($messages as &$m) {
            $m['attachments'] = json_decode((string)($m['attachments_json'] ?? '[]'), true) ?: [];
            $m['structured_plan'] = json_decode((string)($m['structured_plan_json'] ?? 'null'), true);
        }
        unset($m);
        $conv['messages'] = $messages;
        return ApiResponse::success($conv);
    }

    public function deleteConversation(Request $request, string $no): Response
    {
        Db::name('ai_conversation')
            ->where('conversation_no', $no)
            ->where('tenant_id', (int)$request->tenantId)
            ->update(['deleted_at' => date('Y-m-d H:i:s')]);
        return ApiResponse::success(['deleted' => true]);
    }

    /**
     * AI 创作首页核心对话与 Agent 智能编排接口
     * 自动识别商品类型、卖点、目标市场、平台、图片数量、比例、风格与模型，并可选自动创建生成任务
     */
    public function chat(Request $request): Response
    {
        $tenantId = (int)$request->tenantId;
        $userId = (int)$request->userId;
        $message = trim((string)$request->post('message', ''));
        if ($message === '') {
            throw new BizException('请输入您的创作需求', 42250, 422);
        }

        $mode = (string)$request->post('mode', 'create');
        $agentEnabled = (bool)$request->post('agent_mode', true);
        $autoCreateTask = (bool)$request->post('auto_create_task', false);
        $skillCode = $request->post('skill_code') ? (string)$request->post('skill_code') : null;
        $preferredModelId = (int)$request->post('model_id', 0);
        $assetIds = array_values(array_unique(array_filter(array_map('intval', (array)$request->post('asset_ids', [])))));

        // 创建或复用会话
        $convNo = trim((string)$request->post('conversation_no', ''));
        $conv = null;
        if ($convNo !== '') {
            $conv = Db::name('ai_conversation')
                ->where('conversation_no', $convNo)
                ->where('tenant_id', $tenantId)
                ->whereNull('deleted_at')
                ->find();
        }
        $now = date('Y-m-d H:i:s');
        if (!$conv) {
            $convNo = IdGenerator::generate('CNV');
            $convId = (int)Db::name('ai_conversation')->insertGetId([
                'conversation_no' => $convNo,
                'tenant_id'       => $tenantId,
                'user_id'         => $userId,
                'mode'            => $mode,
                'agent_code'      => 'tide_ecommerce_agent',
                'title'           => mb_substr($message, 0, 40),
                'status'          => 1,
                'created_at'      => $now,
                'updated_at'      => $now,
            ]);
            $conv = Db::name('ai_conversation')->where('id', $convId)->find();
        }

        // 读取引用的租户素材
        $assets = [];
        if (!empty($assetIds)) {
            $rows = Db::name('asset_file')
                ->where('tenant_id', $tenantId)
                ->whereIn('id', $assetIds)
                ->whereNull('deleted_at')
                ->select()
                ->toArray();
            $storage = new StorageService();
            foreach ($rows as $a) {
                $assets[] = [
                    'id'         => (int)$a['id'],
                    'name'       => $a['original_name'],
                    'file_url'   => $a['file_url'],
                    'local_path' => $storage->getAbsolutePath($a['storage_key']),
                    'category'   => $a['category'],
                ];
            }
        }

        // 写入用户消息
        Db::name('ai_message')->insert([
            'conversation_id'  => (int)$conv['id'],
            'tenant_id'        => $tenantId,
            'user_id'          => $userId,
            'role'             => 'user',
            'content'          => $message,
            'skill_code'       => $skillCode,
            'attachments_json' => json_encode($assets, JSON_UNESCAPED_UNICODE),
            'created_at'       => $now,
        ]);

        // 获取历史消息（最近 8 轮）与可用模型
        $history = Db::name('ai_message')
            ->where('conversation_id', (int)$conv['id'])
            ->order('id', 'desc')
            ->limit(10)
            ->select()
            ->toArray();
        $history = array_reverse($history);

        $modelCenter = new ModelCenterService();
        $availableModels = $modelCenter->listAvailableModels('image_gen');
        $llmModelId = (int)Db::name('ai_model')->whereIn('model_type', ['image_vision', 'prompt_opt', 'text'])->where('status', 1)->order('is_default', 'desc')->value('id');
        $llmRuntime = $llmModelId > 0 ? $modelCenter->resolveModelRuntimeConfig($llmModelId) : null;

        $aiUrl = rtrim((string)EnvLoader::get('AI_SERVICE_URL', 'http://127.0.0.1:8001'), '/');
        try {
            $client = new Client(['timeout' => 45]);
            $resp = $client->post("{$aiUrl}/internal/agent/plan", [
                'json' => [
                    'message'          => $message,
                    'mode'             => $mode,
                    'agent_mode'       => $agentEnabled,
                    'skill_code'       => $skillCode,
                    'assets'           => $assets,
                    'history'          => array_map(fn($h) => ['role' => $h['role'], 'content' => $h['content']], $history),
                    'available_models' => $availableModels,
                    'model_runtime'    => $llmRuntime,
                ],
            ]);
            $agentResult = json_decode((string)$resp->getBody(), true) ?: [];
        } catch (Throwable $e) {
            throw new BizException('AI Agent 服务暂时不可用: ' . $e->getMessage(), 50320, 503);
        }

        $replyText = (string)($agentResult['reply'] ?? '已完成需求识别与视觉方案规划。');
        $plan = $agentResult['plan'] ?? null;
        $createdTask = null;
        $taskError = null;

        // 若开启自动创建任务且 Agent 识别出了可执行生图方案，则直接调用标准任务队列（走完整积分冻结与幂等流程）
        if ($autoCreateTask && is_array($plan) && !empty($plan['recommended_task_type'])) {
            try {
                $targetModelId = $preferredModelId;
                if ($targetModelId <= 0 && !empty($plan['recommended_model_code'])) {
                    $targetModelId = (int)Db::name('ai_model')->where('model_code', $plan['recommended_model_code'])->where('status', 1)->value('id');
                }
                if ($targetModelId <= 0 && !empty($availableModels)) {
                    // 优先选择已配置模型
                    foreach ($availableModels as $m) {
                        if ($m['is_configured'] && !$m['is_sandbox']) {
                            $targetModelId = (int)$m['id'];
                            break;
                        }
                    }
                    if ($targetModelId <= 0) {
                        $targetModelId = (int)$availableModels[0]['id'];
                    }
                }

                $taskPayload = [
                    'model_id'        => $targetModelId,
                    'prompt'          => (string)($plan['master_prompt'] ?? $message),
                    'title'           => (string)($plan['task_title'] ?? ('Agent策划: ' . mb_substr($message, 0, 32))),
                    'input_asset_ids' => $assetIds,
                    'resolution'      => (string)($plan['resolution'] ?? '2K'),
                    'aspect_ratio'    => (string)($plan['aspect_ratio'] ?? '3:4'),
                    'count'           => (int)($plan['image_count'] ?? 1),
                    'platform'        => (string)($plan['platform'] ?? 'TikTok Shop'),
                    'market'          => (string)($plan['market'] ?? '中国'),
                    'language'        => (string)($plan['language'] ?? '中文'),
                    'style'           => (string)($plan['style'] ?? '高级轻奢'),
                    'slots'           => $plan['slots'] ?? [],
                ];

                $taskRes = (new TaskQueueService())->createGenerationTask(
                    $tenantId,
                    $userId,
                    (string)$plan['recommended_task_type'],
                    $taskPayload,
                    'agent_' . $convNo . '_' . bin2hex(random_bytes(4))
                );
                $createdTask = $taskRes['task'];
            } catch (Throwable $te) {
                $taskError = $te->getMessage();
            }
        }

        // 写入助手回复消息
        Db::name('ai_message')->insert([
            'conversation_id'      => (int)$conv['id'],
            'tenant_id'            => $tenantId,
            'user_id'              => $userId,
            'role'                 => 'assistant',
            'content'              => $replyText . ($taskError ? "\n\n> 任务自动创建未执行：{$taskError}" : ''),
            'skill_code'           => $skillCode,
            'structured_plan_json' => json_encode($plan, JSON_UNESCAPED_UNICODE),
            'linked_task_no'       => $createdTask['task_no'] ?? null,
            'created_at'           => date('Y-m-d H:i:s'),
        ]);

        Db::name('ai_conversation')->where('id', $conv['id'])->update(['updated_at' => date('Y-m-d H:i:s')]);

        return ApiResponse::success([
            'conversation_no' => $convNo,
            'reply'           => $replyText,
            'plan'            => $plan,
            'tool_calls'      => $agentResult['tool_calls'] ?? [],
            'llm_used'        => (bool)($agentResult['llm_used'] ?? false),
            'created_task'    => $createdTask,
            'task_error'      => $taskError,
        ]);
    }
}
