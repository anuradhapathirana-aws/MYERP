<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Enums\ProductServiceType;
use Modules\Inventory\Models\Attribute;
use Modules\Inventory\Models\AttributeType;
use Modules\Inventory\Models\Batch;
use Modules\Inventory\Models\Category;
use Modules\Inventory\Models\GoodsReceivedNote;
use Modules\Inventory\Models\GoodsReceivedNoteItem;
use Modules\Inventory\Models\GrnItemPiece;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\ProductAttribute;
use Modules\Inventory\Models\ProductLocationStore;
use Modules\Inventory\Models\ProductVariant;
use Modules\Inventory\Models\StockReferenceType;
use Modules\Inventory\Models\StockTransaction;
use Modules\Inventory\Services\ColourStockService;
use Modules\Inventory\Services\VariantStockService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Transfer of Goods (TOG): Draft → Dispatched (in transit) → Received, or one
 * step for a same-location move. Stock leaves the source at weighted-average
 * cost and arrives at the destination at the same cost; anything not received
 * is transit loss.
 */
class StockTransferTest extends TestCase
{
    use RefreshDatabase;

    private const PERMISSIONS = [
        'view_stock_transfers', 'create_stock_transfers', 'edit_stock_transfers',
        'delete_stock_transfers', 'dispatch_stock_transfers', 'receive_stock_transfers',
        'view_cost_prices',
    ];

    private User $user;
    private int $locA;
    private int $locB;
    private int $storeA1;
    private int $storeA2;
    private int $storeB1;

    protected function setUp(): void
    {
        parent::setUp();

        app(SettingsService::class)->set('module.inventory', true);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::PERMISSIONS as $perm) {
            // The permissions migration already registers these.
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $this->user = User::factory()->create(['active_modules' => ['inventory']]);
        $this->user->givePermissionTo(self::PERMISSIONS);

        $this->locA    = $this->location('LOC-A', 1);
        $this->locB    = $this->location('LOC-B', 1);
        $this->storeA1 = $this->store('A1', $this->locA);
        $this->storeA2 = $this->store('A2', $this->locA);
        $this->storeB1 = $this->store('B1', $this->locB);
    }

    // ── Fixtures ───────────────────────────────────────────────────────────

    private function location(string $code, int $companyId): int
    {
        return DB::table('inv_locations')->insertGetId([
            'company_id'             => $companyId,
            'industry_id'            => 1,
            'location_code'          => $code,
            'location_name'          => "Location {$code}",
            'country'                => 'LK',
            'loc_street_address'     => 'Street',
            'loc_city'               => 'City',
            'loc_country'            => 'LK',
            'loc_state'              => 'State',
            'loc_postal_zip_code'    => '00000',
            'financial_year'         => '2026',
            'stock_releasing_method' => 'FIFO',
            'created_at'             => now(),
            'updated_at'             => now(),
        ]);
    }

    private function store(string $code, int $locationId): int
    {
        return DB::table('inv_stores')->insertGetId([
            'store_type_id' => 1,
            'location_id'   => $locationId,
            'store_code'    => $code,
            'store_name'    => "Store {$code}",
            'is_active'     => true,
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);
    }

    /** Receive stock with a GRN ledger row at the given cost. */
    private function receiveStock(Product $product, int $storeId, int $locationId, float $qty, float $cost, ?int $attributeId = null, ?int $variantId = null, ?int $batchId = null): void
    {
        StockTransaction::create([
            'transaction_date' => now(),
            'reference_type'   => StockReferenceType::CODE_GRN,
            'reference_id'     => 1,
            'product_id'       => $product->id,
            'attribute_id'     => $attributeId,
            'variant_id'       => $variantId,
            'batch_id'         => $batchId,
            'store_id'         => $storeId,
            'location_id'      => $locationId,
            'qty_in'           => $qty,
            'qty_out'          => 0,
            'unit_id'          => $product->base_unit_type_id,
            'unit_price'       => $cost,
        ]);

        $pivot = ProductLocationStore::firstOrCreate(
            ['product_id' => $product->id, 'store_id' => $storeId, 'location_id' => $locationId],
            ['current_stock' => 0],
        );
        $pivot->increment('current_stock', $qty);
    }

    private function balance(Product $product, int $storeId, int $locationId): float
    {
        return (float) (ProductLocationStore::where('product_id', $product->id)
            ->where('store_id', $storeId)->where('location_id', $locationId)
            ->value('current_stock') ?? 0);
    }

    /** @param array<int, array<string, mixed>> $items */
    private function draft(array $items, int $fromStore, int $fromLoc, int $toStore, int $toLoc): int
    {
        return $this->actingAs($this->user)->postJson('/api/v1/stock-transfers', [
            'transfer_date'    => '2026-12-09',
            'from_store_id'    => $fromStore,
            'from_location_id' => $fromLoc,
            'to_store_id'      => $toStore,
            'to_location_id'   => $toLoc,
            'items'            => $items,
        ])->assertCreated()->json('data.id');
    }

    private function colour(string $name): Attribute
    {
        $category = Category::firstOrCreate(['category_name' => 'Colour Holder'], ['product_service_type' => ProductServiceType::Product]);
        $type     = AttributeType::firstOrCreate(
            ['category_id' => $category->id, 'attribute_type_name' => 'Colour'],
            ['product_service_type' => ProductServiceType::Product],
        );

        return Attribute::create(['attribute_type_id' => $type->id, 'attribute_name' => $name]);
    }

    private function roll(Product $product, float $weight, string $code): GrnItemPiece
    {
        $grn = GoodsReceivedNote::create([
            'grn_no' => "GRN-{$code}", 'grn_date' => '2026-12-01', 'status' => 'confirmed',
            'store_id' => $this->storeA1, 'location_id' => $this->locA,
        ]);
        $item = GoodsReceivedNoteItem::create([
            'grn_id' => $grn->id, 'product_id' => $product->id, 'quantity_received' => $weight,
            'base_quantity' => $weight, 'conversion_factor' => 1, 'unit_price' => 100,
        ]);
        $this->receiveStock($product, $this->storeA1, $this->locA, $weight, 100);

        return GrnItemPiece::create([
            'grn_item_id' => $item->id, 'grn_id' => $grn->id, 'product_id' => $product->id,
            'store_id' => $this->storeA1, 'location_id' => $this->locA, 'piece_no' => 1,
            'weight' => $weight, 'piece_code' => $code, 'status' => GrnItemPiece::STATUS_IN_STOCK,
        ]);
    }

    // ── Draft ──────────────────────────────────────────────────────────────

    public function test_draft_gets_a_server_generated_number_and_ignores_status_and_number_input(): void
    {
        $product = Product::factory()->quantityTracked()->create();

        $this->actingAs($this->user)->getJson('/api/v1/stock-transfers/next-transfer-no')
            ->assertOk()->assertJsonPath('data', 'TOG-' . now()->year . '-0001');

        $res = $this->actingAs($this->user)->postJson('/api/v1/stock-transfers', [
            'transfer_no'      => 'HACKED-1',
            'status'           => 'received',
            'transfer_date'    => '2026-12-09',
            'from_store_id'    => $this->storeA1,
            'from_location_id' => $this->locA,
            'to_store_id'      => $this->storeB1,
            'to_location_id'   => $this->locB,
            'items'            => [['product_id' => $product->id, 'quantity' => 5]],
        ])->assertCreated();

        $res->assertJsonPath('data.transfer_no', 'TOG-' . now()->year . '-0001')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.company_id', 1);

        // A draft moves nothing.
        $this->assertSame(0, StockTransaction::where('reference_type', StockReferenceType::CODE_STOCK_TRANSFER)->count());
    }

    public function test_source_and_destination_must_differ_and_belong_to_one_company(): void
    {
        $product = Product::factory()->quantityTracked()->create();
        $item    = [['product_id' => $product->id, 'quantity' => 1]];

        $this->actingAs($this->user)->postJson('/api/v1/stock-transfers', [
            'transfer_date' => '2026-12-09', 'items' => $item,
            'from_store_id' => $this->storeA1, 'from_location_id' => $this->locA,
            'to_store_id'   => $this->storeA1, 'to_location_id'   => $this->locA,
        ])->assertStatus(422)->assertJsonValidationErrors('to_store_id');

        $otherCompanyLoc   = $this->location('LOC-X', 2);
        $otherCompanyStore = $this->store('X1', $otherCompanyLoc);

        $this->actingAs($this->user)->postJson('/api/v1/stock-transfers', [
            'transfer_date' => '2026-12-09', 'items' => $item,
            'from_store_id' => $this->storeA1, 'from_location_id' => $this->locA,
            'to_store_id'   => $otherCompanyStore, 'to_location_id' => $otherCompanyLoc,
        ])->assertStatus(422)->assertJsonValidationErrors('to_location_id');

        // A store used at a location it does not belong to.
        $this->actingAs($this->user)->postJson('/api/v1/stock-transfers', [
            'transfer_date' => '2026-12-09', 'items' => $item,
            'from_store_id' => $this->storeA1, 'from_location_id' => $this->locA,
            'to_store_id'   => $this->storeB1, 'to_location_id'   => $this->locA,
        ])->assertStatus(422)->assertJsonValidationErrors('to_location_id');
    }

    public function test_permissions_are_enforced_per_action(): void
    {
        $product = Product::factory()->quantityTracked()->create();
        $this->receiveStock($product, $this->storeA1, $this->locA, 10, 100);
        $id = $this->draft([['product_id' => $product->id, 'quantity' => 2]], $this->storeA1, $this->locA, $this->storeB1, $this->locB);

        $viewer = User::factory()->create(['active_modules' => ['inventory']]);
        $viewer->givePermissionTo(['view_stock_transfers']);

        $this->actingAs($viewer)->getJson("/api/v1/stock-transfers/{$id}")->assertOk();
        $this->actingAs($viewer)->postJson("/api/v1/stock-transfers/{$id}/dispatch")->assertForbidden();
        $this->actingAs($viewer)->deleteJson("/api/v1/stock-transfers/{$id}")->assertForbidden();

        // Dispatching alone does not allow receiving.
        $dispatcher = User::factory()->create(['active_modules' => ['inventory']]);
        $dispatcher->givePermissionTo(['view_stock_transfers', 'dispatch_stock_transfers']);
        $this->actingAs($dispatcher)->postJson("/api/v1/stock-transfers/{$id}/dispatch")->assertOk();
        $this->actingAs($dispatcher)->postJson("/api/v1/stock-transfers/{$id}/receive")->assertForbidden();
    }

    // ── Two-step flow ──────────────────────────────────────────────────────

    public function test_dispatch_then_receive_moves_stock_at_weighted_average_cost(): void
    {
        $product = Product::factory()->quantityTracked()->create();
        // 10 @ 100 + 10 @ 200 → weighted average cost 150.
        $this->receiveStock($product, $this->storeA1, $this->locA, 10, 100);
        $this->receiveStock($product, $this->storeA1, $this->locA, 10, 200);

        $id = $this->draft([['product_id' => $product->id, 'quantity' => 6]], $this->storeA1, $this->locA, $this->storeB1, $this->locB);

        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$id}/dispatch")
            ->assertOk()
            ->assertJsonPath('data.status', 'dispatched')
            ->assertJsonPath('data.items.0.unit_cost', 150);

        // In transit: gone from the source, not yet at the destination.
        $this->assertEqualsWithDelta(14.0, $this->balance($product, $this->storeA1, $this->locA), 1e-6);
        $this->assertEqualsWithDelta(0.0, $this->balance($product, $this->storeB1, $this->locB), 1e-6);

        $out = StockTransaction::where('reference_type', StockReferenceType::CODE_STOCK_TRANSFER)->where('qty_out', '>', 0)->sole();
        $this->assertSame($this->storeA1, $out->store_id);
        $this->assertEqualsWithDelta(6.0, (float) $out->qty_out, 1e-6);
        $this->assertEqualsWithDelta(150.0, (float) $out->unit_price, 1e-6);

        // Dispatched → read-only.
        $this->actingAs($this->user)->deleteJson("/api/v1/stock-transfers/{$id}")->assertStatus(422);
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$id}/dispatch")->assertStatus(422);

        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$id}/receive")
            ->assertOk()
            ->assertJsonPath('data.status', 'received')
            ->assertJsonPath('data.items.0.received_quantity', 6)
            ->assertJsonPath('data.items.0.short_quantity', 0);

        $this->assertEqualsWithDelta(6.0, $this->balance($product, $this->storeB1, $this->locB), 1e-6);

        $in = StockTransaction::where('reference_type', StockReferenceType::CODE_STOCK_TRANSFER)->where('qty_in', '>', 0)->sole();
        $this->assertSame($this->storeB1, $in->store_id);
        $this->assertSame($this->locB, $in->location_id);
        $this->assertEqualsWithDelta(150.0, (float) $in->unit_price, 1e-6);

        // The two ledger rows balance: the company's total stock is unchanged.
        $net = (float) StockTransaction::where('reference_type', StockReferenceType::CODE_STOCK_TRANSFER)->sum(DB::raw('qty_in - qty_out'));
        $this->assertEqualsWithDelta(0.0, $net, 1e-6);

        // Received twice? No.
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$id}/receive")->assertStatus(422);
    }

    public function test_dispatch_is_rejected_when_the_source_cannot_cover_it(): void
    {
        $product = Product::factory()->quantityTracked()->create();
        $this->receiveStock($product, $this->storeA1, $this->locA, 3, 100);

        $id = $this->draft([['product_id' => $product->id, 'quantity' => 5]], $this->storeA1, $this->locA, $this->storeB1, $this->locB);

        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$id}/dispatch")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Insufficient stock for ' . $product->name . ' in the source store: available 3.0000 tu, required 5.0000 tu.']);

        $this->assertEqualsWithDelta(3.0, $this->balance($product, $this->storeA1, $this->locA), 1e-6);
        $this->assertSame(0, StockTransaction::where('reference_type', StockReferenceType::CODE_STOCK_TRANSFER)->count());
        $this->assertDatabaseHas('inv_stock_transfers', ['id' => $id, 'status' => 'draft']);
    }

    public function test_two_transfers_cannot_both_take_the_last_units(): void
    {
        $product = Product::factory()->quantityTracked()->create();
        $this->receiveStock($product, $this->storeA1, $this->locA, 5, 100);

        $first  = $this->draft([['product_id' => $product->id, 'quantity' => 5]], $this->storeA1, $this->locA, $this->storeB1, $this->locB);
        $second = $this->draft([['product_id' => $product->id, 'quantity' => 5]], $this->storeA1, $this->locA, $this->storeA2, $this->locA);

        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$first}/dispatch")->assertOk();
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$second}/dispatch")->assertStatus(422);

        $this->assertEqualsWithDelta(0.0, $this->balance($product, $this->storeA1, $this->locA), 1e-6);
    }

    public function test_colour_balance_must_cover_its_own_line(): void
    {
        $red  = $this->colour('Red');
        $blue = $this->colour('Blue');
        $product = Product::factory()->quantityTracked()->create();
        $this->receiveStock($product, $this->storeA1, $this->locA, 2, 100, $red->id);
        $this->receiveStock($product, $this->storeA1, $this->locA, 8, 100, $blue->id);

        // 10 in the store, but only 2 of them are Red.
        $id = $this->draft([['product_id' => $product->id, 'attribute_id' => $red->id, 'quantity' => 5]], $this->storeA1, $this->locA, $this->storeB1, $this->locB);

        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$id}/dispatch")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Insufficient stock for ' . $product->name . ' (Red) in the source store: available 2.0000 tu, required 5.0000 tu.']);
    }

    // ── Short receipt ──────────────────────────────────────────────────────

    public function test_short_receipt_needs_a_reason_and_records_transit_loss(): void
    {
        $product = Product::factory()->quantityTracked()->create();
        $this->receiveStock($product, $this->storeA1, $this->locA, 20, 100);

        $id = $this->draft([['product_id' => $product->id, 'quantity' => 10]], $this->storeA1, $this->locA, $this->storeB1, $this->locB);
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$id}/dispatch")->assertOk();

        $itemId = $this->actingAs($this->user)->getJson("/api/v1/stock-transfers/{$id}")->json('data.items.0.id');

        // No reason → rejected, nothing posted.
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$id}/receive", [
            'items' => [['id' => $itemId, 'received_quantity' => 8]],
        ])->assertStatus(422);
        $this->assertEqualsWithDelta(0.0, $this->balance($product, $this->storeB1, $this->locB), 1e-6);

        // More than was dispatched → rejected.
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$id}/receive", [
            'items' => [['id' => $itemId, 'received_quantity' => 11]],
        ])->assertStatus(422);

        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$id}/receive", [
            'items'        => [['id' => $itemId, 'received_quantity' => 8]],
            'short_reason' => 'Two cartons damaged in the lorry',
        ])->assertOk()
            ->assertJsonPath('data.items.0.received_quantity', 8)
            ->assertJsonPath('data.items.0.short_quantity', 2)
            ->assertJsonPath('data.short_reason', 'Two cartons damaged in the lorry');

        // 10 left the source, 8 arrived: 20 → 10 + 8 = 18 on hand, 2 lost.
        $this->assertEqualsWithDelta(10.0, $this->balance($product, $this->storeA1, $this->locA), 1e-6);
        $this->assertEqualsWithDelta(8.0, $this->balance($product, $this->storeB1, $this->locB), 1e-6);
    }

    // ── Cancel / single step ───────────────────────────────────────────────

    public function test_only_a_draft_can_be_cancelled(): void
    {
        $product = Product::factory()->quantityTracked()->create();
        $this->receiveStock($product, $this->storeA1, $this->locA, 10, 100);

        $draft = $this->draft([['product_id' => $product->id, 'quantity' => 1]], $this->storeA1, $this->locA, $this->storeB1, $this->locB);
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$draft}/cancel")
            ->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$draft}/dispatch")->assertStatus(422);

        $sent = $this->draft([['product_id' => $product->id, 'quantity' => 1]], $this->storeA1, $this->locA, $this->storeB1, $this->locB);
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$sent}/dispatch")->assertOk();
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$sent}/cancel")->assertStatus(422);
        $this->assertDatabaseHas('inv_stock_transfers', ['id' => $sent, 'status' => 'dispatched']);
    }

    public function test_single_step_is_only_for_a_same_location_move(): void
    {
        $product = Product::factory()->quantityTracked()->create();
        $this->receiveStock($product, $this->storeA1, $this->locA, 10, 100);

        $acrossSites = $this->draft([['product_id' => $product->id, 'quantity' => 4]], $this->storeA1, $this->locA, $this->storeB1, $this->locB);
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$acrossSites}/dispatch-and-receive")->assertStatus(422);

        $sameSite = $this->draft([['product_id' => $product->id, 'quantity' => 4]], $this->storeA1, $this->locA, $this->storeA2, $this->locA);
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$sameSite}/dispatch-and-receive")
            ->assertOk()
            ->assertJsonPath('data.status', 'received');

        $this->assertEqualsWithDelta(6.0, $this->balance($product, $this->storeA1, $this->locA), 1e-6);
        $this->assertEqualsWithDelta(4.0, $this->balance($product, $this->storeA2, $this->locA), 1e-6);
    }

    // ── Rolls ──────────────────────────────────────────────────────────────

    public function test_a_roll_moves_whole_and_changes_store(): void
    {
        $product = Product::factory()->create(); // roll-tracked by default
        $roll    = $this->roll($product, 45.5, 'R-0001');

        // A roll product must be moved by roll, not by typed quantity.
        $this->actingAs($this->user)->postJson('/api/v1/stock-transfers', [
            'transfer_date' => '2026-12-09',
            'from_store_id' => $this->storeA1, 'from_location_id' => $this->locA,
            'to_store_id'   => $this->storeB1, 'to_location_id'   => $this->locB,
            'items'         => [['product_id' => $product->id, 'quantity' => 10]],
        ])->assertStatus(422)->assertJsonValidationErrors('items.0.grn_item_piece_id');

        $id = $this->draft([['product_id' => $product->id, 'grn_item_piece_id' => $roll->id]], $this->storeA1, $this->locA, $this->storeB1, $this->locB);

        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$id}/dispatch")
            ->assertOk()->assertJsonPath('data.items.0.base_quantity', 45.5);
        $this->assertSame(GrnItemPiece::STATUS_IN_TRANSIT, $roll->fresh()->status);

        // A roll in transit is not offered to another transfer.
        $this->actingAs($this->user)->getJson("/api/v1/stock-transfers/available-rolls?product_id={$product->id}&store_id={$this->storeA1}&location_id={$this->locA}")
            ->assertOk()->assertJsonCount(0, 'data');

        $itemId = $this->actingAs($this->user)->getJson("/api/v1/stock-transfers/{$id}")->json('data.items.0.id');

        // Part of a roll cannot be received.
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$id}/receive", [
            'items' => [['id' => $itemId, 'received_quantity' => 20]], 'short_reason' => 'x',
        ])->assertStatus(422);

        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$id}/receive")->assertOk();

        $roll->refresh();
        $this->assertSame(GrnItemPiece::STATUS_IN_STOCK, $roll->status);
        $this->assertSame($this->storeB1, $roll->store_id);
        $this->assertSame($this->locB, $roll->location_id);
        $this->assertEqualsWithDelta(45.5, $this->balance($product, $this->storeB1, $this->locB), 1e-6);
        $this->assertEqualsWithDelta(0.0, $this->balance($product, $this->storeA1, $this->locA), 1e-6);
    }

    public function test_a_missing_roll_is_marked_lost(): void
    {
        $product = Product::factory()->create();
        $roll    = $this->roll($product, 30, 'R-0002');

        $id = $this->draft([['product_id' => $product->id, 'grn_item_piece_id' => $roll->id]], $this->storeA1, $this->locA, $this->storeB1, $this->locB);
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$id}/dispatch")->assertOk();
        $itemId = $this->actingAs($this->user)->getJson("/api/v1/stock-transfers/{$id}")->json('data.items.0.id');

        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$id}/receive", [
            'items' => [['id' => $itemId, 'received_quantity' => 0]], 'short_reason' => 'Roll not on the vehicle',
        ])->assertOk()->assertJsonPath('data.items.0.short_quantity', 30);

        $this->assertSame(GrnItemPiece::STATUS_LOST, $roll->fresh()->status);
        $this->assertEqualsWithDelta(0.0, $this->balance($product, $this->storeB1, $this->locB), 1e-6);
    }

    // ── Cost visibility / company access ───────────────────────────────────

    public function test_unit_cost_is_hidden_without_view_cost_prices(): void
    {
        $product = Product::factory()->quantityTracked()->create();
        $this->receiveStock($product, $this->storeA1, $this->locA, 10, 100);
        $id = $this->draft([['product_id' => $product->id, 'quantity' => 1]], $this->storeA1, $this->locA, $this->storeB1, $this->locB);
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$id}/dispatch")->assertOk();

        $viewer = User::factory()->create(['active_modules' => ['inventory']]);
        $viewer->givePermissionTo('view_stock_transfers');

        $item = $this->actingAs($viewer)->getJson("/api/v1/stock-transfers/{$id}")->assertOk()->json('data.items.0');
        $this->assertArrayNotHasKey('unit_cost', $item);
    }


    // ── QA follow-ups ──────────────────────────────────────────────────────

    public function test_a_colour_product_needs_the_colour_on_each_line(): void
    {
        $red     = $this->colour('Red');
        $product = Product::factory()->quantityTracked()->create();
        ProductAttribute::create(['product_id' => $product->id, 'attribute_type_id' => $red->attribute_type_id, 'attribute_id' => $red->id]);
        $this->receiveStock($product, $this->storeA1, $this->locA, 10, 100, $red->id);

        $payload = [
            'transfer_date' => '2026-12-09',
            'from_store_id' => $this->storeA1, 'from_location_id' => $this->locA,
            'to_store_id'   => $this->storeB1, 'to_location_id'   => $this->locB,
        ];

        $this->actingAs($this->user)->postJson('/api/v1/stock-transfers', $payload + [
            'items' => [['product_id' => $product->id, 'quantity' => 4]],
        ])->assertStatus(422)->assertJsonValidationErrors('items.0.attribute_id');

        $id = $this->actingAs($this->user)->postJson('/api/v1/stock-transfers', $payload + [
            'items' => [['product_id' => $product->id, 'attribute_id' => $red->id, 'quantity' => 4]],
        ])->assertCreated()->json('data.id');

        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$id}/dispatch")->assertOk();
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$id}/receive")->assertOk();

        // The colour travels with the stock: 4 Red usable at the destination.
        $this->assertEqualsWithDelta(4.0, app(ColourStockService::class)->available($product->id, $red->id, $this->storeB1, $this->locB), 1e-6);
        $this->assertEqualsWithDelta(6.0, app(ColourStockService::class)->available($product->id, $red->id, $this->storeA1, $this->locA), 1e-6);
    }

    public function test_a_variant_line_moves_that_variant_only(): void
    {
        $product = Product::factory()->quantityTracked()->create();
        $redM    = ProductVariant::create(['product_id' => $product->id, 'sku' => 'TSH-RED-M', 'variant_label' => 'Red / M', 'combination_hash' => 'h-red-m', 'is_active' => true]);
        $blueM   = ProductVariant::create(['product_id' => $product->id, 'sku' => 'TSH-BLU-M', 'variant_label' => 'Blue / M', 'combination_hash' => 'h-blue-m', 'is_active' => true]);
        $this->receiveStock($product, $this->storeA1, $this->locA, 3, 100, variantId: $redM->id);
        $this->receiveStock($product, $this->storeA1, $this->locA, 7, 100, variantId: $blueM->id);

        $payload = [
            'transfer_date' => '2026-12-09',
            'from_store_id' => $this->storeA1, 'from_location_id' => $this->locA,
            'to_store_id'   => $this->storeB1, 'to_location_id'   => $this->locB,
        ];

        // A product with variants is moved per variant.
        $this->actingAs($this->user)->postJson('/api/v1/stock-transfers', $payload + [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertStatus(422)->assertJsonValidationErrors('items.0.variant_id');

        // 10 in the store, but only 3 of them are Red / M.
        $tooMany = $this->draft([['product_id' => $product->id, 'variant_id' => $redM->id, 'quantity' => 5]], $this->storeA1, $this->locA, $this->storeB1, $this->locB);
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$tooMany}/dispatch")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Insufficient stock for ' . $product->name . ' (Red / M) in the source store: available 3.0000 tu, required 5.0000 tu.']);

        $ok = $this->draft([['product_id' => $product->id, 'variant_id' => $redM->id, 'quantity' => 3]], $this->storeA1, $this->locA, $this->storeB1, $this->locB);
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$ok}/dispatch")->assertOk();
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$ok}/receive")->assertOk();

        $variantStock = app(VariantStockService::class);
        $this->assertEqualsWithDelta(3.0, $variantStock->available($product->id, $redM->id, $this->storeB1, $this->locB), 1e-6);
        $this->assertEqualsWithDelta(0.0, $variantStock->available($product->id, $redM->id, $this->storeA1, $this->locA), 1e-6);
        $this->assertEqualsWithDelta(7.0, $variantStock->available($product->id, $blueM->id, $this->storeA1, $this->locA), 1e-6);
    }

    public function test_batch_stock_moves_by_batch_earliest_expiry_first(): void
    {
        $product = Product::factory()->quantityTracked()->create(['is_batch' => true]);
        $late  = Batch::create(['batch_no' => 'B-LATE', 'product_id' => $product->id, 'expiry_date' => '2027-06-30', 'received_date' => '2026-12-01', 'initial_qty' => 10, 'current_qty' => 10, 'status' => 'active']);
        $early = Batch::create(['batch_no' => 'B-EARLY', 'product_id' => $product->id, 'expiry_date' => '2027-01-31', 'received_date' => '2026-12-01', 'initial_qty' => 10, 'current_qty' => 10, 'status' => 'active']);
        $this->receiveStock($product, $this->storeA1, $this->locA, 10, 100, batchId: $late->id);
        $this->receiveStock($product, $this->storeA1, $this->locA, 10, 100, batchId: $early->id);

        $id = $this->draft([['product_id' => $product->id, 'quantity' => 15]], $this->storeA1, $this->locA, $this->storeB1, $this->locB);
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$id}/dispatch")->assertOk()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.batch.batch_no', 'B-EARLY')
            ->assertJsonPath('data.items.0.base_quantity', 10)
            ->assertJsonPath('data.items.1.batch.batch_no', 'B-LATE')
            ->assertJsonPath('data.items.1.base_quantity', 5);
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$id}/receive")->assertOk();

        $atDestination = fn (Batch $b): float => (float) StockTransaction::where('batch_id', $b->id)
            ->where('store_id', $this->storeB1)->sum(DB::raw('qty_in - qty_out'));
        $this->assertEqualsWithDelta(10.0, $atDestination($early), 1e-6);
        $this->assertEqualsWithDelta(5.0, $atDestination($late), 1e-6);

        // A batch balance is company-wide: moving it between stores leaves it as is.
        $this->assertEqualsWithDelta(10.0, (float) $early->fresh()->current_qty, 1e-6);
        $this->assertEqualsWithDelta(10.0, (float) $late->fresh()->current_qty, 1e-6);
    }


    public function test_two_lines_of_one_batch_product_share_the_batches(): void
    {
        $product = Product::factory()->quantityTracked()->create(['is_batch' => true]);
        $b1 = Batch::create(['batch_no' => 'B1', 'product_id' => $product->id, 'expiry_date' => '2027-01-31', 'received_date' => '2026-12-01', 'initial_qty' => 8, 'current_qty' => 8, 'status' => 'active']);
        $b2 = Batch::create(['batch_no' => 'B2', 'product_id' => $product->id, 'expiry_date' => '2027-03-31', 'received_date' => '2026-12-01', 'initial_qty' => 10, 'current_qty' => 10, 'status' => 'active']);
        $this->receiveStock($product, $this->storeA1, $this->locA, 8, 100, batchId: $b1->id);
        $this->receiveStock($product, $this->storeA1, $this->locA, 10, 100, batchId: $b2->id);

        // 5 + 5 from a store holding B1 = 8 and B2 = 10: the second line must not
        // count B1's 8 again — 8 from B1, then 2 from B2.
        $id = $this->draft([
            ['product_id' => $product->id, 'quantity' => 5],
            ['product_id' => $product->id, 'quantity' => 5],
        ], $this->storeA1, $this->locA, $this->storeB1, $this->locB);

        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$id}/dispatch")->assertOk();

        $out = fn (Batch $b): float => (float) StockTransaction::where('batch_id', $b->id)
            ->where('store_id', $this->storeA1)->sum('qty_out');
        $this->assertEqualsWithDelta(8.0, $out($b1), 1e-6);
        $this->assertEqualsWithDelta(2.0, $out($b2), 1e-6);
    }

    public function test_goods_a_customer_returned_move_at_purchase_cost_not_selling_price(): void
    {
        $product = Product::factory()->quantityTracked()->create();
        $this->receiveStock($product, $this->storeA1, $this->locA, 100, 10);
        $this->receiveStock($product, $this->storeA1, $this->locA, 50, 40);   // came back at its selling price
        StockTransaction::where('product_id', $product->id)->where('unit_price', 40)
            ->update(['reference_type' => StockReferenceType::CODE_CUSTOMER_RETURN]);

        $move = $this->draft([['product_id' => $product->id, 'quantity' => 120]], $this->storeA1, $this->locA, $this->storeB1, $this->locB);
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$move}/dispatch")
            ->assertOk()->assertJsonPath('data.items.0.unit_cost', 10);
    }

    public function test_transfers_do_not_shift_the_average_cost(): void
    {
        $product = Product::factory()->quantityTracked()->create();
        $this->receiveStock($product, $this->storeA1, $this->locA, 100, 10);

        $move = $this->draft([['product_id' => $product->id, 'quantity' => 100]], $this->storeA1, $this->locA, $this->storeA2, $this->locA);
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$move}/dispatch-and-receive")->assertOk();

        $this->receiveStock($product, $this->storeA1, $this->locA, 100, 20);

        // What was paid: (100 × 10 + 100 × 20) / 200 = 15 — the transfer's IN row
        // (100 @ 10) must not drag it down to 13.33.
        $next = $this->draft([['product_id' => $product->id, 'quantity' => 10]], $this->storeA1, $this->locA, $this->storeB1, $this->locB);
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$next}/dispatch")
            ->assertOk()->assertJsonPath('data.items.0.unit_cost', 15);
    }


    public function test_goods_cannot_be_received_into_a_deactivated_store(): void
    {
        $product = Product::factory()->quantityTracked()->create();
        $this->receiveStock($product, $this->storeA1, $this->locA, 10, 100);
        $id = $this->draft([['product_id' => $product->id, 'quantity' => 2]], $this->storeA1, $this->locA, $this->storeB1, $this->locB);
        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$id}/dispatch")->assertOk();

        DB::table('inv_stores')->where('id', $this->storeB1)->update(['is_active' => false]);

        $this->actingAs($this->user)->postJson("/api/v1/stock-transfers/{$id}/receive")->assertStatus(422);
        $this->assertDatabaseHas('inv_stock_transfers', ['id' => $id, 'status' => 'dispatched']);
    }

    public function test_a_stock_position_has_one_balance_row(): void
    {
        $product = Product::factory()->create();
        $storeId = $this->storeA1;
        $locId   = $this->locA;

        $first  = DB::transaction(fn () => ProductLocationStore::lockPosition($product->id, $storeId, $locId));
        $second = DB::transaction(fn () => ProductLocationStore::lockPosition($product->id, $storeId, $locId));

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, ProductLocationStore::where('product_id', $product->id)->where('store_id', $storeId)->count());

        // The unique index refuses a second row for the same position outright.
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        ProductLocationStore::create(['product_id' => $product->id, 'store_id' => $storeId, 'location_id' => $locId, 'current_stock' => 0]);
    }
}
