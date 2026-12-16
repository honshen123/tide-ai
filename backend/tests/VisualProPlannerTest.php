<?php
declare(strict_types=1);

namespace Tests;

use app\common\BizException;
use app\service\VisualProPlanner;
use app\service\VisualProService;
use PHPUnit\Framework\TestCase;

final class VisualProPlannerTest extends TestCase
{
    private function brief(): array
    {
        return [
            'product_name' => '保温杯', 'product_facts' => '500ml 黑色不锈钢杯', 'category' => 'home',
            'platform' => 'china_market', 'market' => '中国', 'language' => '中文',
            'brand' => '自有品牌', 'palette' => '#000000,#FFFFFF', 'style' => '商业棚拍',
            'approved_copy' => '500ml', 'asset_ids' => [11, 12], 'model_id' => 7,
            'resolution' => '1K', 'aspect_ratio' => '1:1', 'slots' => ['detail', 'hero'],
        ];
    }

    public function testOrderedSlotsAndConsistentProductConstraints(): void
    {
        $plan = VisualProPlanner::compile($this->brief());
        self::assertSame(['detail', 'hero'], array_column($plan['slots'], 'code'));
        self::assertSame([11, 12], $plan['brief']['asset_ids']);
        foreach ($plan['slots'] as $slot) {
            self::assertStringContainsString('保持主体外形、颜色、材质、包装和标识一致', $slot['prompt']);
            self::assertStringContainsString('500ml', $slot['prompt']);
            self::assertStringContainsString('禁止虚构', $slot['prompt']);
        }
        self::assertSame($plan['fingerprint'], VisualProPlanner::compile($this->brief())['fingerprint']);
        self::assertNotSame($plan['fingerprint'], VisualProPlanner::compile(array_replace($this->brief(), ['slots' => ['hero', 'detail']]))['fingerprint']);
    }

    public function testEveryInvalidBriefIsRejected(): void
    {
        foreach ([
            ['asset_ids' => []], ['asset_ids' => [1,1]], ['asset_ids' => [1,2,3,4,5]],
            ['asset_ids' => ['bogus']], ['slots' => []], ['slots' => ['hero','hero']],
            ['slots' => ['unknown']], ['product_facts' => ''], ['palette' => 'red'],
            ['model_id' => -1], ['resolution' => '8K'], ['aspect_ratio' => '11:19'],
        ] as $change) {
            try {
                VisualProPlanner::compile(array_replace($this->brief(), $change));
                self::fail('Invalid brief accepted: ' . json_encode($change));
            } catch (BizException $e) {
                self::assertSame(42290, $e->getBizCode());
            }
        }
    }

    public function testDeliveryNeverTreatsSandboxOrUnreviewedResultsAsApproved(): void
    {
        $result = [
            'is_sandbox_output' => 0,
            'metadata_json' => json_encode([
                'visual_quality' => ['version' => VisualProPlanner::VERSION, 'technical_status' => 'pass'],
                'visual_review' => [
                    'decision' => 'approved', 'checklist' => ['identity', 'color_packaging', 'claim_accuracy', 'rights'],
                    'reviewer_id' => 2, 'reviewed_at' => '2026-12-16T11:00:00+00:00',
                ],
            ]),
        ];
        self::assertTrue(VisualProService::isDeliverable($result));
        $incomplete = json_decode($result['metadata_json'], true);
        array_pop($incomplete['visual_review']['checklist']);
        self::assertFalse(VisualProService::isDeliverable(array_replace($result, ['metadata_json' => json_encode($incomplete)])));
        self::assertFalse(VisualProService::isDeliverable(array_replace($result, ['is_sandbox_output' => 1])));
        self::assertFalse(VisualProService::isDeliverable(array_replace($result, ['metadata_json' => '{"visual_quality":{"technical_status":"pass"}}'])));
        self::assertFalse(VisualProService::isDeliverable(array_replace($result, ['metadata_json' => '{"visual_quality":{"technical_status":"review"},"visual_review":{"decision":"approved"}}'])));
    }
}
