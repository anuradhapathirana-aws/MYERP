<?php

declare(strict_types=1);

namespace Modules\Inventory\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Models\StockReferenceType;

/**
 * The average cost stock is valued at: the weighted average of what was PAID.
 *
 * Only GRN and opening-stock rows count. Goods a customer returned are back on
 * hand and are valued like the rest of the stock, but their ledger row carries
 * the SELLING price, so it must not feed the average. A transfer only moves
 * stock, and an adjustment repeats the last GRN price.
 *
 * Shared by the Stock Valuation report, the dashboard and the Profit & Loss
 * (InventoryStockValuation), so all three price stock the same way.
 */
final class StockAverageCost
{
    /** Movements whose unit_price is a purchase cost. */
    public const COST_SOURCES = [
        StockReferenceType::CODE_GRN,
        StockReferenceType::CODE_OPENING_STOCK,
    ];

    /** One row per product: product_id, avg_unit_cost (per stocking unit, all time). */
    public static function perProduct(): Builder
    {
        return DB::table('inv_stock_transactions')
            ->whereIn('reference_type', self::COST_SOURCES)
            ->where('qty_in', '>', 0)
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(qty_in * COALESCE(unit_price, 0)) / NULLIF(SUM(qty_in), 0) AS avg_unit_cost');
    }
}
