<?php
declare(strict_types=1);

namespace app\service;

use app\common\BizException;

/** Deterministic production brief compiler. No model call or credit freeze during planning. */
final class VisualProPlanner
{
    public const VERSION = '1.3';
    private const CATEGORIES = [
        'general' => ['通用商品', '真实尺度、完整轮廓、材质与使用方式'],
        'fashion' => ['服饰鞋包', '保持款式、裁剪、颜色、纹理、缝线与配件，不改变尺码观感'],
        'beauty' => ['美妆个护', '保持包装、瓶身比例、标签及容量，不暗示未经证实的功效'],
        'electronics' => ['数码家电', '保持接口、按键、屏幕、结构与配件，不虚构技术参数'],
        'home' => ['家居生活', '保持材质、纹理、结构与实际尺寸，不虚构功能'],
    ];
    private const PLATFORMS = [
        'china_market' => ['国内货架电商', '1:1'],
        'social_commerce' => ['内容电商 / 短视频封面', '3:4'],
        'cross_border' => ['跨境货架电商', '1:1'],
        'custom' => ['自定义创意', '1:1'],
    ];
    private const SLOTS = [
        'hero' => ['主图', 'main', '商业棚拍，清晰完整的单一商品主体，简洁背景，保留安全边距'],
        'benefit' => ['卖点图', 'selling_point', '用构图突出已提供的核心卖点，避免虚构测试结果或功能'],
        'detail' => ['材质细节', 'feature', '真实材质和结构的近景，避免改变标签、纹理和部件'],
        'scene' => ['使用场景', 'scene', '真实、合理的使用环境，保持实物比例，背景辅助而非遮挡商品'],
        'angle' => ['多角度展示', 'feature', '从不同合理视角展示已知外观，不臆造未提供的结构'],
        'spec' => ['规格说明', 'feature', '保留规格信息排版空间，仅呈现明确提供的参数'],
        'lifestyle' => ['生活方式', 'model', '符合品类的自然使用情境，商品为画面焦点'],
        'campaign' => ['营销视觉', 'promo', '统一品牌色与商业氛围，保留标题排版区域，不生成虚假折扣或认证'],
    ];

    public static function catalog(): array
    {
        return [
            'version' => self::VERSION,
            'categories' => array_map(fn($k, $v) => ['code' => $k, 'label' => $v[0]], array_keys(self::CATEGORIES), array_values(self::CATEGORIES)),
            'platforms' => array_map(fn($k, $v) => ['code' => $k, 'label' => $v[0], 'suggested_ratio' => $v[1]], array_keys(self::PLATFORMS), array_values(self::PLATFORMS)),
            'slots' => array_map(fn($k, $v) => ['code' => $k, 'label' => $v[0], 'direction' => $v[2]], array_keys(self::SLOTS), array_values(self::SLOTS)),
            'default_slots' => ['hero', 'benefit', 'detail', 'scene', 'angle'],
            'resolutions' => ['1K', '2K', '4K'],
            'ratios' => ['1:1', '3:4', '4:3', '9:16', '16:9'],
        ];
    }

    public static function compile(array $input): array
    {
        $name = self::field($input, 'product_name', 100, true);
        $facts = self::field($input, 'product_facts', 1500, true);
        $brand = self::field($input, 'brand', 80);
        $palette = self::field($input, 'palette', 60);
        $style = self::field($input, 'style', 100, true);
        $market = self::field($input, 'market', 80, true);
        $language = self::field($input, 'language', 40, true);
        $copy = self::field($input, 'approved_copy', 500);
        $category = self::field($input, 'category', 32, true);
        $platform = self::field($input, 'platform', 32, true);
        $resolution = self::field($input, 'resolution', 8, true);
        $ratio = self::field($input, 'aspect_ratio', 8, true);
        $model = filter_var($input['model_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!isset(self::CATEGORIES[$category], self::PLATFORMS[$platform]) || !in_array($resolution, self::catalog()['resolutions'], true) ||
            !in_array($ratio, self::catalog()['ratios'], true) || $model === false) {
            self::invalid('请选择有效的品类、平台、模型、分辨率和比例');
        }
        if ($palette !== '' && !preg_match('/^#[0-9A-Fa-f]{6}(?:\s*,\s*#[0-9A-Fa-f]{6}){0,3}$/D', $palette)) {
            self::invalid('品牌色请输入 1-4 个 HEX 色值，以逗号分隔');
        }
        $ids = $input['asset_ids'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || count($ids) < 1 || count($ids) > 4) {
            self::invalid('专业版必须引用 1-4 张真实商品参考图');
        }
        $assetIds = [];
        foreach ($ids as $id) {
            $value = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($value === false || in_array($value, $assetIds, true)) self::invalid('参考图编号无效或重复');
            $assetIds[] = $value;
        }
        $selected = $input['slots'] ?? null;
        if (!is_array($selected) || !array_is_list($selected) || count($selected) < 1 || count($selected) > count(self::SLOTS)) {
            self::invalid('请选择 1-8 个不同的生产分镜');
        }
        $slots = [];
        $brief = [
            'product_name' => $name, 'product_facts' => $facts, 'brand' => $brand,
            'palette' => strtoupper($palette), 'style' => $style, 'market' => $market, 'language' => $language,
            'approved_copy' => $copy, 'category' => $category, 'platform' => $platform,
            'model_id' => $model, 'resolution' => $resolution, 'aspect_ratio' => $ratio,
            'asset_ids' => $assetIds, 'slots' => $selected,
        ];
        $common = [
            "商品：{$name}。已核实商品事实：{$facts}。",
            '参考图是商品身份基准，只允许调整布景、机位、光影与构图；保持主体外形、颜色、材质、包装和标识一致。',
            self::CATEGORIES[$category][1] . '。',
            '统一商业摄影视觉：' . $style . '；目标创意：' . self::PLATFORMS[$platform][0] . "；市场：{$market}；语言：{$language}。",
            $brand !== '' ? "品牌：{$brand}；不得添加其他品牌标识。" : '不添加新品牌标识。',
            $palette !== '' ? '背景及辅助色：' . strtoupper($palette) . '；不可据此改变商品实际颜色。' : '画面统一配色，不改变商品实际颜色。',
            $copy !== '' ? "仅允许以下核准文案（逐字保留，不扩写）：{$copy}；若无法准确排版则留白。" : '不生成营销文字，保留必要的干净排版区域。',
            '禁止虚构功效、参数、成分、价格、折扣、认证或赠品；不用参考图中的第三方水印作为创意元素。',
        ];
        $basePrompt = implode("\n", $common);
        foreach ($selected as $code) {
            if (!is_string($code) || !isset(self::SLOTS[$code]) || isset($slots[$code])) self::invalid('分镜无效或重复');
            [$label, $type, $direction] = self::SLOTS[$code];
            $slots[$code] = ['code' => $code, 'slot_label' => $label, 'slot_type' => $type,
                'aspect_ratio' => $ratio, 'direction' => $direction, 'prompt' => $basePrompt . "\n分镜要求：{$direction}。"];
        }
        return [
            'version' => self::VERSION, 'brief' => $brief, 'slots' => array_values($slots),
            'prompt' => $basePrompt,
            'fingerprint' => hash('sha256', json_encode([self::VERSION, $brief, $slots], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
        ];
    }

    private static function field(array $input, string $key, int $max, bool $required = false): string
    {
        $value = $input[$key] ?? '';
        if (!is_string($value)) self::invalid("字段 {$key} 格式错误");
        $value = trim($value);
        if (($required && $value === '') || mb_strlen($value, 'UTF-8') > $max) self::invalid("字段 {$key} 未填写或长度超过 {$max}");
        return $value;
    }

    private static function invalid(string $message): never
    {
        throw new BizException($message, 42290, 422);
    }
}
