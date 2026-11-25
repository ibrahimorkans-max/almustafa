<?php

declare(strict_types=1);

namespace App\Models\Masters;

use App\Domain\Tenancy\TenantContext;
use App\Models\LoginAccount;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\Rule;

/**
 * Stock is always kept in kilograms; sale_unit only controls how quantities are entered/shown.
 *
 * @property string $code
 * @property string $name
 * @property string $category
 * @property string|null $variety
 * @property string|null $pct_code
 * @property string|null $tax_rate_id
 * @property string|null $brand_id
 * @property string $sale_unit
 * @property string|null $bag_weight_kg
 * @property bool $is_stock_item
 * @property string $status
 * @property int|null $valuation_paise_per_kg
 * @property string|null $default_godown_id where its production output goes unless changed
 * @property-read TaxRate|null $taxRate
 * @property-read Brand|null $brand
 */
class Product extends MasterModel
{
    public const SYNC_TYPE = 'product';

    /**
     * What a product is. The recovery of a batch is worked out from these: rice = finished goods,
     * by_product = by-products (bran, husk, broken …), recoverable_waste = waste that is kept and sold
     * (dust, chaff), waste = waste with no value. Any number of products may be added in each.
     */
    public const CATEGORIES = ['paddy', 'rice', 'by_product', 'recoverable_waste', 'waste', 'packing', 'consumable', 'other'];

    /** What a milling batch may produce. */
    public const OUTPUT_CATEGORIES = ['rice', 'by_product', 'recoverable_waste', 'waste'];

    public const WASTE_CATEGORIES = ['recoverable_waste', 'waste'];

    public const CATEGORY_LABELS = [
        'paddy' => 'Paddy', 'rice' => 'Rice (finished goods)', 'by_product' => 'By-product (bran, husk, broken, short green)',
        'recoverable_waste' => 'Recoverable waste (dust, chaff)', 'waste' => 'Non-recoverable waste', 'packing' => 'Packing material',
        'consumable' => 'Consumable', 'other' => 'Other',
    ];

    public const SALE_UNITS = ['kg', 'maund', 'quintal', 'ton', 'bag'];

    protected $fillable = [
        'code', 'name', 'category', 'variety', 'pct_code', 'tax_rate_id', 'brand_id',
        'sale_unit', 'bag_weight_kg', 'is_stock_item', 'status', 'valuation_paise_per_kg', 'paddy_variety_id', 'default_godown_id',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'active', 'is_stock_item' => true];

    protected function casts(): array
    {
        return [
            'bag_weight_kg' => 'decimal:3',
            'is_stock_item' => 'boolean',
            'valuation_paise_per_kg' => 'integer',
            'version' => 'integer',
            'archived_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<TaxRate, $this> */
    public function taxRate(): BelongsTo
    {
        return $this->belongsTo(TaxRate::class);
    }

    /** @return BelongsTo<Brand, $this> */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    /** @return BelongsTo<Godown, $this> */
    public function defaultGodown(): BelongsTo
    {
        return $this->belongsTo(Godown::class, 'default_godown_id');
    }

    /** @return BelongsTo<PaddyVariety, $this> the variety of a paddy product */
    public function paddyVariety(): BelongsTo
    {
        return $this->belongsTo(PaddyVariety::class);
    }

    public static function writeRules(?MasterModel $existing): array
    {
        $entity = app(TenantContext::class)->entityId();

        return [
            'code' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9._-]+$/'],
            'name' => ['required', 'string', 'max:160'],
            'category' => ['required', Rule::in(self::CATEGORIES)],
            'variety' => ['nullable', 'string', 'max:60'],
            'pct_code' => ['nullable', 'regex:/^\d{4}(\.\d{2,4})?$/'],
            'tax_rate_id' => ['nullable', 'uuid', Rule::exists('tax_rates', 'id')->where('entity_id', $entity)],
            'brand_id' => ['nullable', 'uuid', Rule::exists('brands', 'id')->where('entity_id', $entity)],
            'sale_unit' => ['required', Rule::in(self::SALE_UNITS)],
            'bag_weight_kg' => ['nullable', 'required_if:sale_unit,bag', 'regex:/^\d{1,6}(\.\d{1,3})?$/'],
            'is_stock_item' => ['sometimes', 'boolean'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
            'default_godown_id' => ['nullable', 'uuid', Rule::exists('godowns', 'id')->where('entity_id', $entity)],
        ];
    }

    public static function writableFields(): array
    {
        return [
            'code', 'name', 'category', 'variety', 'pct_code', 'tax_rate_id', 'brand_id',
            'sale_unit', 'bag_weight_kg', 'is_stock_item', 'status', 'default_godown_id',
        ];
    }

    public function toSyncArray(LoginAccount $viewer): array
    {
        return $this->syncEnvelope() + [
            'code' => $this->code, 'name' => $this->name, 'category' => $this->category, 'variety' => $this->variety,
            'pct_code' => $this->pct_code, 'tax_rate_id' => $this->tax_rate_id, 'brand_id' => $this->brand_id,
            'sale_unit' => $this->sale_unit, 'bag_weight_kg' => $this->bag_weight_kg,
            'is_stock_item' => $this->is_stock_item, 'status' => $this->status,
        ];
    }
}
