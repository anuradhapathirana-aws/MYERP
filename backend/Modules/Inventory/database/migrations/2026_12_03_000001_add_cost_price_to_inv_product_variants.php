<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-variant purchase cost (Finish Good products), per the product's STOCKING
     * unit. NULL = "use the product's own Cost Price" — so adding the column changes
     * nothing for any existing row.
     *
     * One-time seed: a variant that has been received before gets the NET price
     * (unit price less the line discount %) of its newest CONFIRMED GRN, restated per
     * the stocking unit with the factor that GRN line froze at confirm. When that GRN
     * has the variant on several lines, the highest price is kept — the same rule
     * GoodsReceivedNoteService::confirm applies from now on.
     *
     * Writes ONLY into the new column, and only where it is still NULL: idempotent,
     * and no existing value anywhere is changed.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('inv_product_variants', 'cost_price')) {
            Schema::table('inv_product_variants', function (Blueprint $table): void {
                $table->decimal('cost_price', 18, 8)->nullable()->after('barcode');
            });
        }

        $variantIds = DB::table('inv_product_variants')
            ->whereNull('cost_price')
            ->pluck('id');

        foreach ($variantIds as $variantId) {
            $lines = DB::table('inv_goods_received_note_items as i')
                ->join('inv_goods_received_notes as g', 'g.id', '=', 'i.grn_id')
                ->where('i.variant_id', $variantId)
                ->where('g.status', 'confirmed')
                ->whereNull('g.deleted_at')
                ->where('i.unit_price', '>', 0)
                ->orderByDesc('g.grn_date')
                ->orderByDesc('g.id')
                ->get(['i.grn_id', 'i.unit_price', 'i.discount', 'i.conversion_factor']);

            if ($lines->isEmpty()) {
                continue;
            }

            $newestGrnId = $lines->first()->grn_id;

            $cost = $lines
                ->where('grn_id', $newestGrnId)
                ->map(function (object $line): float {
                    $discount = min(max((float) $line->discount, 0.0), 100.0);
                    $net      = (float) $line->unit_price * (1 - $discount / 100);
                    $factor   = (float) $line->conversion_factor;

                    return $factor > 0.0 ? $net / $factor : $net;
                })
                ->max();

            DB::table('inv_product_variants')
                ->where('id', $variantId)
                ->whereNull('cost_price')
                ->update(['cost_price' => round($cost, 8)]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('inv_product_variants', 'cost_price')) {
            Schema::table('inv_product_variants', function (Blueprint $table): void {
                $table->dropColumn('cost_price');
            });
        }
    }
};
