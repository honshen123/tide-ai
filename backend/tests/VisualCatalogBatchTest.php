<?php
declare(strict_types=1);

namespace Tests;

use app\common\BizException;
use app\service\VisualBatchService;
use app\service\VisualCatalogService;
use PHPUnit\Framework\TestCase;

final class VisualCatalogBatchTest extends TestCase
{
    private function product(): array
    {
        return ['sku_code'=>'cup-001', 'product_name'=>'保温杯', 'product_facts'=>'500ml 黑色杯', 'category'=>'home',
            'asset_ids'=>[10,11], 'brand_id'=>null, 'approved_copy'=>'500ml'];
    }

    public function testProductNormalizationAndStrictValidation(): void
    {
        $data = VisualCatalogService::productData($this->product());
        self::assertSame('CUP-001', $data['sku_code']);
        self::assertSame([10,11], json_decode($data['asset_ids_json'], true));
        foreach ([['sku_code'=>'../bad'], ['asset_ids'=>[]], ['asset_ids'=>[1,1]], ['asset_ids'=>[true]], ['brand_id'=>false],
            ['product_facts'=>''], ['category'=>'unknown']] as $patch) {
            try {
                VisualCatalogService::productData(array_replace($this->product(), $patch));
                self::fail('Invalid product accepted');
            } catch (BizException $e) { self::assertSame(42260, $e->getBizCode()); }
        }
    }

    public function testBrandRulesRejectInvalidPaletteAndChannel(): void
    {
        $input = ['name'=>'Brand','palette'=>'#abcdef,#ffffff','style'=>'studio','platform'=>'china_market','market'=>'CN','language'=>'zh'];
        self::assertSame('#ABCDEF,#FFFFFF', VisualCatalogService::brandData($input)['palette']);
        $this->expectException(BizException::class);
        VisualCatalogService::brandData(array_replace($input, ['palette'=>'javascript:bad']));
    }

    public function testBatchIntentContainsOnlySupportedProductionSettings(): void
    {
        $input = ['title'=>' batch ', 'product_ids'=>[3,2], 'settings'=>['model_id'=>7,'resolution'=>'1K','aspect_ratio'=>'1:1','slots'=>['detail','hero'],
            'product_facts'=>'injected override','brand'=>'injected brand','platform'=>'','market'=>'日本']];
        $normalized = VisualBatchService::normalize($input);
        self::assertSame('batch', $normalized['title']);
        self::assertSame([3,2], $normalized['product_ids']);
        self::assertSame(['detail','hero'], $normalized['settings']['slots']);
        self::assertSame('日本', $normalized['settings']['market']);
        self::assertArrayNotHasKey('product_facts', $normalized['settings']);
        self::assertArrayNotHasKey('brand', $normalized['settings']);
        self::assertArrayNotHasKey('platform', $normalized['settings']);
        foreach ([['product_ids'=>[1,1]], ['product_ids'=>range(1,9)], ['settings'=>array_replace($input['settings'], ['slots'=>['hero','hero']])],
            ['settings'=>array_replace($input['settings'], ['resolution'=>'8K'])]] as $patch) {
            try {
                VisualBatchService::normalize(array_replace($input, $patch));
                self::fail('Invalid batch accepted');
            } catch (BizException $e) { self::assertSame(422, $e->getHttpStatus()); }
        }
    }
}
