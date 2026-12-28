<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Models\GoodsReceivedNote;
use Modules\Inventory\Models\GoodsReceivedNoteItem;
use Modules\Inventory\Models\GrnItemPiece;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\ProductLocationStore;
use Modules\Inventory\Models\StockReferenceType;
use Modules\Inventory\Models\StockTransaction;
use Tests\TestCase;

/**
 * inventory:repair-grn-line-stock — the one-time fix for a roll GRN line whose
 * ledger row was posted short (live: GRN-2026-0001 line #2336, 296.6 m missing).
 */
class RepairGrnLineStockTest extends TestCase
{
    use RefreshDatabase;

    private int $locationId;
    private int $storeId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->locationId = DB::table('inv_locations')->insertGetId([
            'company_id' => 1, 'industry_id' => 1, 'location_code' => 'LOC-R', 'location_name' => 'Main',
            'country' => 'LK', 'loc_street_address' => 'Street', 'loc_city' => 'City', 'loc_country' => 'LK',
            'loc_state' => 'State', 'loc_postal_zip_code' => '00000', 'financial_year' => '2026',
            'stock_releasing_method' => 'FIFO', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->storeId = DB::table('inv_stores')->insertGetId([
            'store_type_id' => 1, 'location_id' => $this->locationId, 'store_code' => 'ST-R',
            'store_name' => 'Main Warehouse', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * A confirmed GRN line of 4 rolls (10 + 20 + 30 + 40 = 100) whose ledger row
     * posted only $posted, with the store balance matching that short ledger.
     *
     * @return array{0: GoodsReceivedNoteItem, 1: StockTransaction, 2: Product}
     */
    private function shortLine(float $posted): array
    {
        $product = Product::factory()->create();
        $grn  = GoodsReceivedNote::create([
            'grn_no' => 'GRN-2026-0001', 'grn_date' => '2026-07-15', 'status' => 'confirmed',
            'store_id' => $this->storeId, 'location_id' => $this->locationId,
        ]);
        $line = GoodsReceivedNoteItem::create([
            'grn_id' => $grn->id, 'product_id' => $product->id, 'quantity_received' => 100,
            'base_quantity' => 100, 'conversion_factor' => 1, 'unit_price' => 50, 'no_of_pieces' => 4,
        ]);
        $tx = StockTransaction::create([
            'transaction_date' => '2026-07-15 11:20:51', 'reference_type' => StockReferenceType::CODE_GRN,
            'reference_id' => $grn->id, 'product_id' => $product->id, 'store_id' => $this->storeId,
            'location_id' => $this->locationId, 'qty_in' => $posted, 'qty_out' => 0,
            'unit_id' => $product->base_unit_type_id, 'entered_unit_id' => $product->base_unit_type_id,
            'entered_qty' => $posted, 'unit_price' => 50,
        ]);
        foreach ([10, 20, 30, 40] as $n => $weight) {
            GrnItemPiece::create([
                'grn_item_id' => $line->id, 'grn_id' => $grn->id, 'product_id' => $product->id,
                'stock_transaction_id' => $tx->id, 'store_id' => $this->storeId, 'location_id' => $this->locationId,
                'piece_no' => $n + 1, 'weight' => $weight, 'piece_code' => "R-{$line->id}-{$n}",
                'status' => GrnItemPiece::STATUS_IN_STOCK,
            ]);
        }
        ProductLocationStore::create([
            'product_id' => $product->id, 'store_id' => $this->storeId,
            'location_id' => $this->locationId, 'current_stock' => $posted,
        ]);

        return [$line, $tx, $product];
    }

    private function balance(Product $product): float
    {
        return (float) ProductLocationStore::where('product_id', $product->id)->where('store_id', $this->storeId)->value('current_stock');
    }

    public function test_preview_changes_nothing(): void
    {
        [$line, $tx, $product] = $this->shortLine(70);

        $this->artisan('inventory:repair-grn-line-stock', ['grn_item_id' => $line->id])
            ->expectsOutputToContain('[PREVIEW]')
            ->assertSuccessful();

        $this->assertEqualsWithDelta(70.0, (float) $tx->fresh()->qty_in, 1e-6);
        $this->assertEqualsWithDelta(70.0, $this->balance($product), 1e-6);
    }

    public function test_apply_raises_the_ledger_row_and_the_store_balance_once(): void
    {
        [$line, $tx, $product] = $this->shortLine(70);

        $this->artisan('inventory:repair-grn-line-stock', ['grn_item_id' => $line->id, '--apply' => true])
            ->assertSuccessful();

        $tx = $tx->fresh();
        $this->assertEqualsWithDelta(100.0, (float) $tx->qty_in, 1e-6);
        $this->assertEqualsWithDelta(100.0, (float) $tx->entered_qty, 1e-6);
        $this->assertEqualsWithDelta(50.0, (float) $tx->unit_price, 1e-6, 'Cost is unchanged.');
        $this->assertEqualsWithDelta(100.0, $this->balance($product), 1e-6);
        $this->assertSame(1, StockTransaction::where('product_id', $product->id)->count(), 'No extra ledger row.');

        // Running it again is harmless.
        $this->artisan('inventory:repair-grn-line-stock', ['grn_item_id' => $line->id, '--apply' => true])
            ->expectsOutputToContain('nothing to do')
            ->assertSuccessful();
        $this->assertEqualsWithDelta(100.0, $this->balance($product), 1e-6);
    }

    public function test_it_refuses_a_ledger_row_higher_than_the_line(): void
    {
        [$line, $tx, $product] = $this->shortLine(120);

        $this->artisan('inventory:repair-grn-line-stock', ['grn_item_id' => $line->id, '--apply' => true])
            ->assertFailed();

        $this->assertEqualsWithDelta(120.0, (float) $tx->fresh()->qty_in, 1e-6);
    }

    public function test_it_refuses_a_line_that_is_not_on_a_confirmed_grn(): void
    {
        [$line, $tx] = $this->shortLine(70);
        GoodsReceivedNote::whereKey($line->grn_id)->update(['status' => 'draft']);

        $this->artisan('inventory:repair-grn-line-stock', ['grn_item_id' => $line->id, '--apply' => true])
            ->assertFailed();

        $this->assertEqualsWithDelta(70.0, (float) $tx->fresh()->qty_in, 1e-6);
    }
}
