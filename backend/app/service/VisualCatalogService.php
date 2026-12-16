<?php
declare(strict_types=1);

namespace app\service;

use app\common\BizException;
use think\facade\Db;

/** Tenant-owned reusable product facts and brand rules. Tasks retain immutable snapshots. */
final class VisualCatalogService
{
    private const TABLES = ['brands' => 'visual_brand_profile', 'products' => 'visual_product_profile'];

    private static function table(string $type): string
    {
        if (!isset(self::TABLES[$type])) throw new BizException('目录类型不存在', 40460, 404);
        return self::TABLES[$type];
    }

    public static function text(array $input, string $key, int $max, bool $required = true): string
    {
        $value = $input[$key] ?? '';
        if (!is_string($value)) self::invalid("字段 {$key} 格式无效");
        $value = trim($value);
        if (($required && $value === '') || mb_strlen($value, 'UTF-8') > $max) self::invalid("字段 {$key} 未填写或超过 {$max} 字");
        return $value;
    }

    public static function positiveInt(mixed $value): int
    {
        if ((!is_int($value) && !is_string($value)) || ($int = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) === false) {
            self::invalid('编号或版本无效');
        }
        return $int;
    }

    public static function ids(mixed $input, int $max): array
    {
        if (!is_array($input) || !array_is_list($input) || count($input) < 1 || count($input) > $max) self::invalid("请选择 1-{$max} 项");
        $ids = array_map([self::class, 'positiveInt'], $input);
        if (count(array_unique($ids)) !== count($ids)) self::invalid('不能重复选择');
        return $ids;
    }

    public static function brandData(array $input): array
    {
        $palette = strtoupper(self::text($input, 'palette', 60, false));
        if ($palette !== '' && !preg_match('/^#[0-9A-F]{6}(?:\s*,\s*#[0-9A-F]{6}){0,3}$/D', $palette)) self::invalid('品牌色需要 1-4 个 HEX 色值');
        $platform = self::text($input, 'platform', 32);
        if (!in_array($platform, array_column(VisualProPlanner::catalog()['platforms'], 'code'), true)) self::invalid('视觉渠道无效');
        return [
            'name' => self::text($input, 'name', 80), 'palette' => $palette, 'style' => self::text($input, 'style', 100),
            'platform' => $platform, 'market' => self::text($input, 'market', 80), 'language' => self::text($input, 'language', 40),
        ];
    }

    public static function productData(array $input): array
    {
        $sku = strtoupper(self::text($input, 'sku_code', 64));
        if (!preg_match('/^[A-Z0-9][A-Z0-9_.-]{0,63}$/D', $sku)) self::invalid('SKU 仅支持字母、数字、点、下划线和短横线');
        $category = self::text($input, 'category', 32);
        if (!in_array($category, array_column(VisualProPlanner::catalog()['categories'], 'code'), true)) self::invalid('商品品类无效');
        $brandId = $input['brand_id'] ?? null;
        return [
            'sku_code' => $sku, 'product_name' => self::text($input, 'product_name', 100),
            'product_facts' => self::text($input, 'product_facts', 1500),
            'approved_copy' => self::text($input, 'approved_copy', 500, false),
            'category' => $category, 'brand_id' => $brandId === null ? null : self::positiveInt($brandId),
            'asset_ids_json' => json_encode(self::ids($input['asset_ids'] ?? null, 4), JSON_THROW_ON_ERROR),
        ];
    }

    public function list(int $tenantId, string $type, int $page, string $q, string $status): array
    {
        $query = Db::name(self::table($type))->where('tenant_id', $tenantId);
        if (!in_array($status, ['active', 'archived', 'all'], true)) self::invalid('筛选状态无效');
        if ($status !== 'all') $query->where('status', $status === 'active' ? 1 : 0);
        if ($q !== '') {
            // Escape SQL LIKE wildcards, preserve literal user search.
            $term = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_substr($q, 0, 100)) . '%';
            if ($type === 'products') $query->whereRaw("(product_name LIKE ? ESCAPE '!' OR sku_code LIKE ? ESCAPE '!')", [$term, $term]);
            else $query->whereRaw("name LIKE ? ESCAPE '!'", [$term]);
        }
        $total = (int)(clone $query)->count();
        return ['items' => array_map(fn($row) => $this->serialize($type, $row), $query->order('id', 'desc')->page($page, 20)->select()->toArray()),
            'total' => $total, 'page' => $page, 'page_size' => 20];
    }

    public function find(int $tenantId, string $type, int $id, bool $activeOnly = false): array
    {
        $query = Db::name(self::table($type))->where('tenant_id', $tenantId)->where('id', $id);
        if ($activeOnly) $query->where('status', 1);
        $row = $query->find();
        if (!$row) throw new BizException('资料不存在、已归档或无权访问', 40461, 404);
        return $this->serialize($type, $row);
    }

    public function save(int $tenantId, int $userId, string $type, ?int $id, array $input): array
    {
        $table = self::table($type);
        $data = $type === 'brands' ? self::brandData($input) : self::productData($input);
        return Db::transaction(function () use ($tenantId, $userId, $type, $table, $id, $input, $data) {
            // Serialize edits, SKU uniqueness, archive rules and batch snapshot admission.
            Db::name('sys_tenant')->where('id', $tenantId)->lock(true)->find();
            $existing = null;
            if ($id !== null) {
                $existing = $this->find($tenantId, $type, $id);
                if ((int)$existing['revision'] !== self::positiveInt($input['revision'] ?? null)) self::conflict();
                if ((int)$existing['status'] !== 1) throw new BizException('请先恢复归档资料', 40962, 409);
            } else {
                $limit = $type === 'brands' ? 100 : 1000;
                if ((int)Db::name($table)->where('tenant_id', $tenantId)->count() >= $limit) {
                    throw new BizException("目录最多保留 {$limit} 条资料", 42261, 422);
                }
            }
            if ($type === 'products') {
                (new VisualProService())->assertAssets($tenantId, json_decode($data['asset_ids_json'], true, 512, JSON_THROW_ON_ERROR));
                if ($data['brand_id'] !== null) $this->find($tenantId, 'brands', $data['brand_id'], true);
            }
            $unique = $type === 'brands' ? 'name' : 'sku_code';
            $same = Db::name($table)->where('tenant_id', $tenantId)->where($unique, $data[$unique]);
            if ($id !== null) $same->where('id', '<>', $id);
            if ($same->find()) throw new BizException('名称或 SKU 已存在（含归档资料）', 40961, 409);
            $row = $data + ['updated_by' => $userId, 'updated_at' => date('Y-m-d H:i:s')];
            if ($existing) {
                $row['revision'] = (int)$existing['revision'] + 1;
                Db::name($table)->where('tenant_id', $tenantId)->where('id', $id)->update($row);
            } else {
                $id = (int)Db::name($table)->insertGetId($row + ['tenant_id' => $tenantId, 'created_by' => $userId]);
            }
            return $this->find($tenantId, $type, $id);
        });
    }

    public function status(int $tenantId, int $userId, string $type, int $id, array $input): array
    {
        $table = self::table($type);
        $revision = self::positiveInt($input['revision'] ?? null);
        $status = $input['status'] ?? null;
        if (!in_array($status, [0, 1], true)) self::invalid('状态无效');
        return Db::transaction(function () use ($tenantId, $userId, $type, $table, $id, $revision, $status) {
            Db::name('sys_tenant')->where('id', $tenantId)->lock(true)->find();
            $row = $this->find($tenantId, $type, $id);
            if ((int)$row['revision'] !== $revision) self::conflict();
            if ((int)$row['status'] === $status) return $row;
            if ($type === 'brands' && $status === 0 && Db::name('visual_product_profile')->where('tenant_id', $tenantId)->where('brand_id', $id)->where('status', 1)->count()) {
                throw new BizException('品牌仍关联启用商品，请先变更商品品牌或归档商品', 40963, 409);
            }
            if ($type === 'products' && $status === 1) {
                (new VisualProService())->assertAssets($tenantId, $row['asset_ids']);
                if ($row['brand_id'] !== null) $this->find($tenantId, 'brands', (int)$row['brand_id'], true);
            }
            Db::name($table)->where('tenant_id', $tenantId)->where('id', $id)->update([
                'status' => $status, 'revision' => $revision + 1, 'updated_by' => $userId, 'updated_at' => date('Y-m-d H:i:s'),
            ]);
            return $this->find($tenantId, $type, $id);
        });
    }

    /** No client-supplied product or brand override when compiling a catalog production batch. */
    public function resolveProduct(int $tenantId, int $id, array $settings): array
    {
        $product = $this->find($tenantId, 'products', $id, true);
        $brand = $product['brand_id'] === null ? null : $this->find($tenantId, 'brands', (int)$product['brand_id'], true);
        $brief = [
            'product_name' => $product['product_name'], 'product_facts' => $product['product_facts'], 'approved_copy' => $product['approved_copy'],
            'category' => $product['category'], 'asset_ids' => $product['asset_ids'], 'brand' => $brand['name'] ?? '',
            'palette' => $brand['palette'] ?? '', 'style' => $brand['style'] ?? '清爽商业棚拍',
            'platform' => $settings['platform'] ?? $brand['platform'] ?? 'china_market',
            'market' => $settings['market'] ?? $brand['market'] ?? '中国',
            'language' => $settings['language'] ?? $brand['language'] ?? '中文',
            'model_id' => $settings['model_id'], 'resolution' => $settings['resolution'],
            'aspect_ratio' => $settings['aspect_ratio'], 'slots' => $settings['slots'],
        ];
        return ['brief' => $brief, 'source' => [
            'product_id' => (int)$product['id'], 'product_revision' => (int)$product['revision'],
            'sku_code' => $product['sku_code'], 'product_name' => $product['product_name'],
            'brand_id' => $brand === null ? null : (int)$brand['id'], 'brand_revision' => $brand === null ? null : (int)$brand['revision'],
        ]];
    }

    private function serialize(string $type, array $row): array
    {
        if ($type === 'products') {
            $row['asset_ids'] = json_decode((string)$row['asset_ids_json'], true, 512, JSON_THROW_ON_ERROR);
            unset($row['asset_ids_json']);
        }
        foreach (['id','revision','status','brand_id'] as $key) {
            if (isset($row[$key])) $row[$key] = (int)$row[$key];
        }
        unset($row['tenant_id'], $row['created_by'], $row['updated_by']);
        return $row;
    }

    private static function invalid(string $message): never { throw new BizException($message, 42260, 422); }
    private static function conflict(): never { throw new BizException('资料已被其他操作更新，请刷新后重新编辑', 40960, 409); }
}
