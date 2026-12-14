<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One balance row per stock position (product + store + location).
 *
 * Without this index, two transactions creating the same new position at the same
 * moment (e.g. two Transfers of Goods received into a store that never held the
 * product) each insert their own row, and the store's stock ends up split across
 * duplicates that DO confirm / stock checks read only one of.
 *
 * Any existing duplicates are merged first: their current_stock is added onto the
 * oldest row and the others are deleted, so no stock is lost.
 */
return new class extends Migration
{
    private const INDEX = 'inv_pls_product_store_location_unique';

    public function up(): void
    {
        DB::transaction(function (): void {
            $groups = DB::table('inv_product_location_stores')
                ->selectRaw('product_id, store_id, location_id, MIN(id) AS keep_id, COUNT(*) AS c')
                ->groupBy('product_id', 'store_id', 'location_id')
                ->havingRaw('COUNT(*) > 1')
                ->get();

            foreach ($groups as $g) {
                $rows = DB::table('inv_product_location_stores')
                    ->where('product_id', $g->product_id)
                    ->where('store_id', $g->store_id)
                    ->where('location_id', $g->location_id)
                    ->lockForUpdate()
                    ->get(['id', 'current_stock']);

                DB::table('inv_product_location_stores')
                    ->where('id', $g->keep_id)
                    ->update(['current_stock' => $rows->sum(fn ($r) => (float) $r->current_stock)]);

                DB::table('inv_product_location_stores')
                    ->whereIn('id', $rows->pluck('id')->reject(fn ($id) => (int) $id === (int) $g->keep_id)->all())
                    ->delete();
            }
        });

        Schema::table('inv_product_location_stores', function (Blueprint $table): void {
            $table->unique(['product_id', 'store_id', 'location_id'], self::INDEX);
        });
    }

    public function down(): void
    {
        // MySQL lets the product_id foreign key lean on this index (it starts with
        // product_id), so give the key its own index before dropping this one.
        $needsProductIndex = ! Schema::hasIndex('inv_product_location_stores', 'inv_pls_product_id_index');

        Schema::table('inv_product_location_stores', function (Blueprint $table) use ($needsProductIndex): void {
            if ($needsProductIndex) {
                $table->index('product_id', 'inv_pls_product_id_index');
            }
            $table->dropUnique(self::INDEX);
        });
    }
};
