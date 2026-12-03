<?php

declare(strict_types=1);

namespace Modules\Inventory\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Enums\CostingStatus;
use Modules\Inventory\Enums\GrnStatus;
use Modules\Inventory\Models\GoodsReceivedNoteItem;
use Modules\Inventory\Models\GrnItemPiece;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Support\Quantity;

/**
 * Single source of truth for product price resolution.
 *
 * Selling prices live on the "Channels / Price List" pivot
 * (inv_product_sales_channels); purchase costs live on confirmed GRN
 * lines (per-shipment history) with the latest cost mirrored onto the
 * pivot's cost_price by syncLastCost(). Keep every price lookup here so
 * future pricing strategies (customer-type price lists, promotions,
 * quantity breaks) extend one class instead of leaking into documents.
 */
class ProductPricingService
{
    private const PIVOT_TABLE = 'inv_product_sales_channels';

    public function __construct(private readonly UnitConversionService $units)
    {
    }

    /**
     * Default selling price for a product — the primary (first) price-list row,
     * expressed PER THE PRODUCT'S STOCKING UOM. Null when the product has no channel
     * pricing, or when its price is filed in a unit that cannot be converted.
     *
     * Every price this class returns is per the base UOM, because a price is meaningless
     * without its unit: a list price of 400 filed against "m" is not 400 per yard, and
     * handing that number to a yard-denominated sales line overcharges by 9%.
     */
    public function sellingPriceFor(int $productId, ?int $variantId = null): ?float
    {
        if ($variantId !== null) {
            return $this->variantSellingPrices($productId, [$variantId])[$variantId] ?? null;
        }

        $row = DB::table(self::PIVOT_TABLE)
            ->where('product_id', $productId)
            ->orderBy('id')
            ->first(['selling_price', 'unit_type_id']);

        return $this->toBasePrice(
            $productId,
            $row?->unit_type_id !== null ? (int) $row->unit_type_id : null,
            $row?->selling_price !== null ? (float) $row->selling_price : null,
        );
    }

    /**
     * Default selling price of each variant, per the stocking UOM: the variant's
     * own price on the product's primary price-list channel, else that channel's
     * product price. A variant price is filed in the same unit as the channel's
     * product row, so it converts the same way.
     *
     * @param  array<int, int>  $variantIds
     * @return array<int, ?float> variant id => price
     */
    public function variantSellingPrices(int $productId, array $variantIds): array
    {
        if ($variantIds === []) {
            return [];
        }

        $row = DB::table(self::PIVOT_TABLE)
            ->where('product_id', $productId)
            ->orderBy('id')
            ->first(['sales_channel_id', 'selling_price', 'unit_type_id']);

        $own = $row === null ? collect() : DB::table('inv_product_variant_prices')
            ->whereIn('variant_id', $variantIds)
            ->where('sales_channel_id', $row->sales_channel_id)
            ->whereNotNull('selling_price')
            ->pluck('selling_price', 'variant_id');

        $unitId = $row?->unit_type_id !== null ? (int) $row->unit_type_id : null;
        $result = [];

        foreach ($variantIds as $variantId) {
            $price = $own[$variantId] ?? $row?->selling_price;
            $result[$variantId] = $this->toBasePrice($productId, $unitId, $price !== null ? (float) $price : null);
        }

        return $result;
    }

    /** Latest confirmed-GRN purchase cost (last-cost method), per the stocking UOM. */
    public function lastCostFor(int $productId): ?float
    {
        $line = GoodsReceivedNoteItem::where('product_id', $productId)
            ->whereHas('grn', fn ($q) => $q->where('status', GrnStatus::Confirmed->value))
            ->orderByDesc('id')
            ->first(['unit_price', 'unit_id']);

        return $this->toBasePrice(
            $productId,
            $line?->unit_id !== null ? (int) $line->unit_id : null,
            $line?->unit_price !== null ? (float) $line->unit_price : null,
        );
    }

    /**
     * Re-express a stored price per the product's stocking UOM.
     *
     * A price is always filed against the unit its document used (a GRN line's receiving
     * unit, a price-list row's unit). Converting it is the exact mirror of what the stock
     * ledger does with the quantity — 250 per Kg is 0.25 per g — so that a price and a
     * quantity can always be multiplied together and mean something.
     *
     * Returns null when there is no rate: better no default than a confidently wrong one.
     */
    private function toBasePrice(int $productId, ?int $unitId, ?float $price): ?float
    {
        if ($price === null) {
            return null;
        }

        $baseUnitId = Product::where('id', $productId)->value('base_unit_type_id');

        // No stocking UOM, or a price with no unit recorded (pre-dates the UOM work):
        // there is nothing to convert from, so it is already in whatever base means here.
        if ($baseUnitId === null || $unitId === null || $unitId === (int) $baseUnitId) {
            return $price;
        }

        $factor = $this->units->tryFactor($unitId, (int) $baseUnitId);

        return $factor !== null ? $this->units->priceToBase($price, $factor) : null;
    }

    /**
     * Both prices in one call — selling for the sale-price default,
     * cost for the below-cost guard.
     *
     * @return array{selling_price: ?float, cost_price: ?float}
     */
    public function pricingFor(int $productId): array
    {
        return [
            'selling_price' => $this->sellingPriceFor($productId),
            'cost_price'    => $this->lastCostFor($productId),
        ];
    }

    /**
     * Shipment-specific selling price: the confirmed costing's per-line price
     * for a GRN item. Unique by design — a GRN can live in only one CONFIRMED
     * costing (enforced by CostingService::confirm). Null = not costed yet.
     *
     * Read straight off selling_price_base — the costing already computed it per the
     * stocking UOM using the GRN line's FROZEN conversion factor. Re-deriving it here
     * from inv_unit_conversions would disagree with the stock ledger the moment someone
     * edits a rate, and on pre-UOM lines (factor 1, base unit backfilled to something
     * finer) it divided a per-kg price by 1000 and sold the roll for a thousandth of
     * its price. The costing is the authority on what its own shipment sells for.
     */
    public function sellingPriceForGrnItem(int $grnItemId): ?float
    {
        return $this->costingPricingForGrnItem($grnItemId)['selling_price'] ?? null;
    }

    /**
     * The full price pair a GRN item's confirmed costing filed, per the stocking UOM:
     * selling_price (AFTER tax — VAT inside) and before_tax_price, plus the VAT %
     * the costing actually applied between them (line override, else the costing
     * header, 0 when the costing had VAT off).
     *
     * Tax invoices bill before_tax_price + vat_pct per line; non-tax invoices bill
     * selling_price with no VAT added. Null = this GRN item was never costed.
     *
     * @return array{selling_price: float, before_tax_price: float, vat_pct: float}|null
     */
    public function costingPricingForGrnItem(int $grnItemId): ?array
    {
        $row = DB::table('inv_costing_items')
            ->join('inv_costings', 'inv_costings.id', '=', 'inv_costing_items.costing_id')
            ->where('inv_costing_items.grn_item_id', $grnItemId)
            ->where('inv_costings.status', CostingStatus::Confirmed->value)
            ->whereNull('inv_costings.deleted_at')
            ->orderByDesc('inv_costing_items.id')
            ->first([
                'inv_costing_items.selling_price_base',
                'inv_costing_items.before_tax_price_base',
                'inv_costing_items.vat_pct as line_vat_pct',
                'inv_costings.vat_pct as header_vat_pct',
                'inv_costings.apply_vat',
            ]);

        if ($row === null || $row->selling_price_base === null) {
            return null;
        }

        return [
            'selling_price'    => (float) $row->selling_price_base,
            'before_tax_price' => (float) $row->before_tax_price_base,
            'vat_pct'          => $row->apply_vat
                ? (float) ($row->line_vat_pct ?? $row->header_vat_pct)
                : 0.0,
        ];
    }

    /**
     * The newest confirmed-costing price of a product + colour (or + variant,
     * when given — Red / M and Red / L are costed apart), regardless of which GRN
     * line it costed — the quantity-tracked counterpart of costingPricingForGrnItem
     * (those products have no rolls to trace back).
     *
     * @return array{selling_price: float, before_tax_price: float, vat_pct: float}|null
     */
    public function latestCostingPricingFor(int $productId, ?int $attributeId, ?int $variantId = null): ?array
    {
        $grnItemId = DB::table('inv_costing_items')
            ->join('inv_costings', 'inv_costings.id', '=', 'inv_costing_items.costing_id')
            ->where('inv_costing_items.product_id', $productId)
            ->when(
                $variantId !== null,
                fn ($q) => $q->where('inv_costing_items.variant_id', $variantId),
                fn ($q) => $q->when(
                    $attributeId === null,
                    fn ($q) => $q->whereNull('inv_costing_items.attribute_id'),
                    fn ($q) => $q->where('inv_costing_items.attribute_id', $attributeId),
                ),
            )
            ->where('inv_costings.status', CostingStatus::Confirmed->value)
            ->whereNull('inv_costings.deleted_at')
            ->whereNotNull('inv_costing_items.grn_item_id')
            ->orderByDesc('inv_costing_items.id')
            ->value('inv_costing_items.grn_item_id');

        return $grnItemId !== null ? $this->costingPricingForGrnItem((int) $grnItemId) : null;
    }

    /**
     * The price a specific roll sells at: its shipment's confirmed-costing
     * price first ("old stock at old price, new stock at new price"), the
     * product price list as fallback.
     *
     * before_tax_price / vat_pct ride along when the price came from a costing —
     * the price list holds only the one (after-tax) figure, so they stay null there.
     *
     * @return array{price: ?float, source: 'costing'|'price_list'|null, before_tax_price: ?float, vat_pct: ?float}
     */
    public function resolvePieceSellingPrice(GrnItemPiece $piece): array
    {
        if ($piece->grn_item_id !== null) {
            $costing = $this->costingPricingForGrnItem((int) $piece->grn_item_id);
            if ($costing !== null) {
                return [
                    'price'            => $costing['selling_price'],
                    'source'           => 'costing',
                    'before_tax_price' => $costing['before_tax_price'],
                    'vat_pct'          => $costing['vat_pct'],
                ];
            }
        }

        $listPrice = $this->sellingPriceFor((int) $piece->product_id);

        return [
            'price'            => $listPrice,
            'source'           => $listPrice !== null ? 'price_list' : null,
            'before_tax_price' => null,
            'vat_pct'          => null,
        ];
    }

    /**
     * Mirror a newly received purchase cost onto the product's price-list
     * rows (last-cost method). Selling prices are NEVER touched — margins
     * are the user's decision on the Product form / Costing.
     */
    public function syncLastCost(int $productId, ?int $unitTypeId, float $cost): void
    {
        $this->targetRows($productId, $unitTypeId)
            ->update(['cost_price' => $cost, 'updated_at' => now()]);
    }

    /**
     * Confirmed-costing write-back: the price list mirrors the NEWEST costed
     * shipment — landed cost into cost_price, costing selling price into
     * selling_price. Older shipments keep pricing from their own costing
     * (resolved per roll via resolvePieceSellingPrice).
     *
     * Both figures arrive per the product's STOCKING UOM. Each price-list row states
     * the unit its own price is filed in, so every row is written a number in THAT unit
     * — a per-Kg figure parked in a per-Roll row is read straight back as per-Roll and
     * sells a 50 Kg roll for the price of a kilo. A row whose unit has no rate to the
     * stocking UOM is left alone: no price beats a confidently wrong one.
     */
    public function syncFromCosting(int $productId, ?int $baseUnitId, float $landedCostBase, float $sellingPriceBase): void
    {
        $rows = DB::table(self::PIVOT_TABLE)
            ->where('product_id', $productId)
            ->get(['id', 'unit_type_id']);

        foreach ($rows as $row) {
            $rowUnitId = $row->unit_type_id !== null ? (int) $row->unit_type_id : null;

            // A row with no unit recorded is implicitly already in the stocking UOM.
            $factor = ($rowUnitId === null || $baseUnitId === null || $rowUnitId === $baseUnitId)
                ? 1.0
                : $this->units->tryFactor($rowUnitId, $baseUnitId);

            if ($factor === null || $factor <= 0.0) {
                continue;
            }

            // A price per unit U is worth factor(U → base) base units, so it scales by
            // the same factor as the quantity: 660/Kg × 50 Kg/Roll = 33,000/Roll.
            DB::table(self::PIVOT_TABLE)->where('id', $row->id)->update([
                'cost_price'    => Quantity::roundPrice($landedCostBase * $factor),
                'selling_price' => Quantity::roundPrice($sellingPriceBase * $factor),
                'updated_at'    => now(),
            ]);
        }
    }

    /**
     * Confirmed-costing write-back for a variant line: the variant's own selling
     * price on every channel of the product, restated in that channel row's unit
     * (the same conversion syncFromCosting applies to the product rows). The
     * product's own price list is left alone — other variants still sell at it.
     */
    public function syncVariantFromCosting(int $productId, int $variantId, ?int $baseUnitId, float $sellingPriceBase): void
    {
        $rows = DB::table(self::PIVOT_TABLE)
            ->where('product_id', $productId)
            ->get(['sales_channel_id', 'unit_type_id']);

        foreach ($rows as $row) {
            $rowUnitId = $row->unit_type_id !== null ? (int) $row->unit_type_id : null;

            $factor = ($rowUnitId === null || $baseUnitId === null || $rowUnitId === $baseUnitId)
                ? 1.0
                : $this->units->tryFactor($rowUnitId, $baseUnitId);

            if ($factor === null || $factor <= 0.0) {
                continue;
            }

            $price    = Quantity::roundPrice($sellingPriceBase * $factor);
            $existing = DB::table('inv_product_variant_prices')
                ->where('variant_id', $variantId)
                ->where('sales_channel_id', $row->sales_channel_id)
                ->first(['id']);

            $existing !== null
                ? DB::table('inv_product_variant_prices')->where('id', $existing->id)->update(['selling_price' => $price, 'updated_at' => now()])
                : DB::table('inv_product_variant_prices')->insert([
                    'variant_id'       => $variantId,
                    'sales_channel_id' => $row->sales_channel_id,
                    'selling_price'    => $price,
                    'created_at'       => now(),
                    'updated_at'       => now(),
                ]);
        }
    }

    /**
     * Master purchase cost of Finish Good products and their variants, per the
     * stocking UOM — what the GRN form pre-fills as Purchasing Unit Price.
     *
     *   product  = the primary (first) price-list row's Cost Price, restated per
     *              the stocking UOM (same row sellingPriceFor() reads);
     *   variant  = the variant's own Cost Price, else the product's.
     *
     * @param  array<int, int>  $productIds
     * @return array<int, array{cost_price: ?float, variants: array<int, ?float>}>  keyed by product id
     */
    public function masterCostPrices(array $productIds): array
    {
        $productIds = array_values(array_unique(array_map('intval', $productIds)));
        if ($productIds === []) {
            return [];
        }

        $baseUnits = Product::whereIn('id', $productIds)->pluck('base_unit_type_id', 'id');

        $primaryRows = DB::table(self::PIVOT_TABLE)
            ->whereIn('product_id', $productIds)
            ->orderBy('id')
            ->get(['product_id', 'unit_type_id', 'cost_price'])
            ->unique('product_id')
            ->keyBy('product_id');

        $variants = DB::table('inv_product_variants')
            ->whereIn('product_id', $productIds)
            ->where('is_active', true)
            ->get(['id', 'product_id', 'cost_price'])
            ->groupBy('product_id');

        $result = [];

        foreach ($baseUnits as $productId => $baseUnitId) {
            $row         = $primaryRows->get($productId);
            $productCost = $this->baseCostFromRow(
                $row?->cost_price !== null ? (float) $row->cost_price : null,
                $row?->unit_type_id !== null ? (int) $row->unit_type_id : null,
                $baseUnitId !== null ? (int) $baseUnitId : null,
            );

            $result[(int) $productId] = [
                'cost_price' => $productCost,
                'variants'   => ($variants->get($productId) ?? collect())
                    ->mapWithKeys(fn (object $v) => [
                        (int) $v->id => $v->cost_price !== null ? (float) $v->cost_price : $productCost,
                    ])
                    ->all(),
            ];
        }

        return $result;
    }

    /**
     * GRN-confirm write-back of a variant's purchase cost (per the stocking UOM).
     * Only the variant row changes — the product's own Cost Price and the other
     * variants keep theirs.
     */
    public function syncVariantCost(int $variantId, float $costBase): void
    {
        DB::table('inv_product_variants')
            ->where('id', $variantId)
            ->update(['cost_price' => Quantity::roundPrice($costBase), 'updated_at' => now()]);
    }

    /**
     * GRN-confirm write-back of a Finish Good product's purchase cost onto EVERY
     * price-list row, restated in that row's own unit (the conversion
     * syncFromCosting applies). Selling prices are never touched.
     */
    public function syncProductCostFromBase(int $productId, ?int $baseUnitId, float $costBase): void
    {
        $rows = DB::table(self::PIVOT_TABLE)
            ->where('product_id', $productId)
            ->get(['id', 'unit_type_id']);

        foreach ($rows as $row) {
            $factor = $this->rowFactor($row->unit_type_id !== null ? (int) $row->unit_type_id : null, $baseUnitId);

            if ($factor === null || $factor <= 0.0) {
                continue;
            }

            DB::table(self::PIVOT_TABLE)->where('id', $row->id)->update([
                'cost_price' => Quantity::roundPrice($costBase * $factor),
                'updated_at' => now(),
            ]);
        }
    }

    /** A price-list cost restated per the stocking UOM; null when it has no rate. */
    private function baseCostFromRow(?float $cost, ?int $rowUnitId, ?int $baseUnitId): ?float
    {
        if ($cost === null) {
            return null;
        }

        $factor = $this->rowFactor($rowUnitId, $baseUnitId);

        return $factor !== null ? $this->units->priceToBase($cost, $factor) : null;
    }

    /**
     * factor(row unit → stocking unit). A row with no unit recorded is implicitly
     * already in the stocking UOM. Null = no conversion rate.
     */
    private function rowFactor(?int $rowUnitId, ?int $baseUnitId): ?float
    {
        if ($rowUnitId === null || $baseUnitId === null || $rowUnitId === $baseUnitId) {
            return 1.0;
        }

        return $this->units->tryFactor($rowUnitId, $baseUnitId);
    }

    /**
     * Price-list rows a sync applies to: rows matching the unit (or carrying
     * no unit); if none match, every row of the product, so single-list
     * products stay in sync regardless of unit setup. No rows = no-op update.
     */
    private function targetRows(int $productId, ?int $unitTypeId): Builder
    {
        $base = DB::table(self::PIVOT_TABLE)->where('product_id', $productId);

        $scoped = $unitTypeId !== null
            ? (clone $base)->where(fn ($q) => $q->where('unit_type_id', $unitTypeId)->orWhereNull('unit_type_id'))
            : $base;

        return ($unitTypeId !== null && ! (clone $scoped)->exists()) ? $base : $scoped;
    }
}
