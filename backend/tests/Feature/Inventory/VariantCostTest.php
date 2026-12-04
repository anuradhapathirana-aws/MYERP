<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Models\GoodsReceivedNote;
use Modules\Inventory\Models\GoodsReceivedNoteItem;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\ProductVariant;
use Modules\Inventory\Services\ProductVariantService;
use Spatie\Permission\Models\Permission;
use Tests\Feature\Inventory\Concerns\VariantFixtures;
use Tests\TestCase;

/**
 * Hotfix: per-variant Cost Price for Finish Good products.
 *  - Product form stores a cost per variant (stocking unit; empty = product cost).
 *  - GRN form pre-fills from it (master-cost-prices endpoint).
 *  - GRN confirm writes the NET (after discount) price back; same variant on
 *    several lines → highest; FG without variants → product Cost Price.
 *  - Costing never takes Finish Good lines.
 */
class VariantCostTest extends TestCase
{
    use RefreshDatabase;
    use VariantFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootVariantWorld();
    }

    private function productCost(Product $product): float
    {
        return (float) DB::table('inv_product_sales_channels')->where('product_id', $product->id)->value('cost_price');
    }

    // ── Product form ───────────────────────────────────────────────────────

    public function test_variant_cost_is_saved_cleared_and_kept_when_omitted(): void
    {
        $red  = $this->attrValue('Colour', 'Red');
        $blue = $this->attrValue('Colour', 'Blue');
        [$product, [$redV, $blueV]] = $this->variantProduct([[$red], [$blue]]);

        $service = app(ProductVariantService::class);

        $service->sync($product, [
            ['id' => $redV->id, 'cost_price' => 950.5],
            ['id' => $blueV->id, 'cost_price' => 700],
        ]);
        $this->assertEquals(950.5, (float) $redV->fresh()->cost_price);
        $this->assertEquals(700.0, (float) $blueV->fresh()->cost_price);

        // Empty clears it (falls back to product cost); omitted key leaves it alone.
        $service->sync($product, [
            ['id' => $redV->id, 'cost_price' => ''],
            ['id' => $blueV->id],
        ]);
        $this->assertNull($redV->fresh()->cost_price);
        $this->assertEquals(700.0, (float) $blueV->fresh()->cost_price);
    }

    public function test_product_update_rejects_negative_variant_cost(): void
    {
        $red = $this->attrValue('Colour', 'Red');
        [$product, [$redV]] = $this->variantProduct([[$red]]);

        $this->actingAs($this->user)
            ->putJson("/api/v1/products/{$product->id}", [
                'variants' => [['id' => $redV->id, 'cost_price' => -5]],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('variants.0.cost_price');
    }

    // ── GRN pre-fill ───────────────────────────────────────────────────────

    public function test_master_cost_prices_returns_variant_cost_with_product_fallback(): void
    {
        $red  = $this->attrValue('Colour', 'Red');
        $blue = $this->attrValue('Colour', 'Blue');
        [$product, [$redV, $blueV]] = $this->variantProduct([[$red], [$blue]]);
        $redV->update(['cost_price' => 1100]);

        $roll = Product::factory()->create(['stock_tracking' => 'roll']);

        $data = $this->actingAs($this->user)
            ->getJson("/api/v1/goods-received-notes/master-cost-prices?product_ids[]={$product->id}&product_ids[]={$roll->id}")
            ->assertOk()
            ->json('data');

        $this->assertEquals(800, $data[$product->id]['cost_price']);                 // product price list
        $this->assertEquals(1100, $data[$product->id]['variants'][$redV->id]);       // own cost
        $this->assertEquals(800, $data[$product->id]['variants'][$blueV->id]);       // fallback
        $this->assertArrayNotHasKey($roll->id, $data);                               // roll keeps last-GRN default

        // A single id without brackets (?product_ids=12) works too.
        $this->actingAs($this->user)
            ->getJson("/api/v1/goods-received-notes/master-cost-prices?product_ids={$product->id}")
            ->assertOk()
            ->assertJsonPath("data.{$product->id}.variants.{$redV->id}", 1100);
    }

    public function test_master_cost_prices_requires_grn_view_permission(): void
    {
        $other = \App\Models\User::factory()->create(['active_modules' => ['inventory']]);

        $this->actingAs($other)
            ->getJson('/api/v1/goods-received-notes/master-cost-prices?product_ids[]=1')
            ->assertForbidden();
    }

    // ── GRN confirm write-back ─────────────────────────────────────────────

    public function test_grn_confirm_writes_net_highest_price_to_each_variant_only(): void
    {
        $red  = $this->attrValue('Colour', 'Red');
        $blue = $this->attrValue('Colour', 'Blue');
        [$product, [$redV, $blueV]] = $this->variantProduct([[$red], [$blue]]);

        $this->receive([
            $this->grnLine($product, 5, $redV, 1000, ['discount' => 10]),   // net 900
            $this->grnLine($product, 3, $redV, 950),                        // net 950 → highest
            $this->grnLine($product, 2, $blueV, 720, ['discount' => 0]),
        ]);

        $this->assertEquals(950.0, (float) $redV->fresh()->cost_price);
        $this->assertEquals(720.0, (float) $blueV->fresh()->cost_price);
        // The product's own Cost Price is not overwritten by a variant's purchase.
        $this->assertEquals(800.0, $this->productCost($product));
    }

    public function test_next_grn_prefill_follows_the_last_confirmed_grn(): void
    {
        $red = $this->attrValue('Colour', 'Red');
        [$product, [$redV]] = $this->variantProduct([[$red]]);

        $this->receive([$this->grnLine($product, 5, $redV, 1250)], 'SHIP-A');
        $this->receive([$this->grnLine($product, 5, $redV, 1180, ['discount' => 5])], 'SHIP-B'); // net 1121

        $this->actingAs($this->user)
            ->getJson("/api/v1/goods-received-notes/master-cost-prices?product_ids[]={$product->id}")
            ->assertOk()
            ->assertJsonPath("data.{$product->id}.variants.{$redV->id}", 1121);
    }

    public function test_grn_confirm_updates_product_cost_for_finish_good_without_variants(): void
    {
        $product = Product::factory()->quantityTracked()->create();
        DB::table('inv_product_sales_channels')->insert([
            'product_id'       => $product->id,
            'sales_channel_id' => $this->channel->id,
            'unit_type_id'     => $product->base_unit_type_id,
            'num_of_units'     => 1,
            'cost_price'       => 500,
            'selling_price'    => 900,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        $this->receive([
            $this->grnLine($product, 4, null, 640, ['discount' => 25]),  // net 480
            $this->grnLine($product, 1, null, 470),
        ]);

        $this->assertEquals(480.0, $this->productCost($product));
        $this->assertEquals(900.0, (float) DB::table('inv_product_sales_channels')->where('product_id', $product->id)->value('selling_price'));
    }

    public function test_zero_price_line_never_overwrites_cost(): void
    {
        $red = $this->attrValue('Colour', 'Red');
        [$product, [$redV]] = $this->variantProduct([[$red]]);
        $redV->update(['cost_price' => 990]);

        $this->receive([$this->grnLine($product, 2, $redV, 0)]);

        $this->assertEquals(990.0, (float) $redV->fresh()->cost_price);
    }

    // ── Costing excludes Finish Good ───────────────────────────────────────

    private function grantCostingPermissions(): void
    {
        foreach (['view_costings', 'create_costings'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }
        $this->user->givePermissionTo(['view_costings', 'create_costings']);
    }

    private function confirmedGrn(string $no, array $lines): GoodsReceivedNote
    {
        $grn = GoodsReceivedNote::create([
            'grn_no'      => $no,
            'grn_date'    => '2026-12-01',
            'supplier_id' => $this->supplierId,
            'status'      => 'confirmed',
        ]);

        foreach ($lines as [$product, $price]) {
            GoodsReceivedNoteItem::create([
                'grn_id'            => $grn->id,
                'product_id'        => $product->id,
                'quantity_received' => 1,
                'unit_price'        => $price,
            ]);
        }

        return $grn;
    }

    public function test_costing_lists_only_roll_lines_and_hides_finish_good_only_grns(): void
    {
        $this->grantCostingPermissions();
        $roll = Product::factory()->create(['stock_tracking' => 'roll']);
        $fg   = Product::factory()->quantityTracked()->create();

        $mixed  = $this->confirmedGrn('GRN-MIX', [[$roll, 100], [$fg, 200]]);
        $fgOnly = $this->confirmedGrn('GRN-FG', [[$fg, 300]]);

        $rows = collect($this->actingAs($this->user)
            ->getJson("/api/v1/costings/supplier-grns/{$this->supplierId}")
            ->assertOk()
            ->json('data'))->keyBy('id');

        $this->assertTrue($rows->has($mixed->id));
        $this->assertFalse($rows->has($fgOnly->id));
        $this->assertSame([$roll->id], array_column($rows[$mixed->id]['items'], 'product_id'));

        // Preview of the mixed GRN costs the roll line only; an FG-only GRN is refused.
        $preview = $this->actingAs($this->user)
            ->postJson('/api/v1/costings/calculate-preview', ['grn_ids' => [$mixed->id]])
            ->assertOk()
            ->json('data');
        $this->assertSame([$roll->id], array_column($preview['items'], 'product_id'));

        $this->actingAs($this->user)
            ->postJson('/api/v1/costings/calculate-preview', ['grn_ids' => [$fgOnly->id]])
            ->assertStatus(422);
    }

    // ── Migration back-fill ────────────────────────────────────────────────

    public function test_migration_backfills_only_empty_variant_costs_from_newest_confirmed_grn(): void
    {
        $red  = $this->attrValue('Colour', 'Red');
        $blue = $this->attrValue('Colour', 'Blue');
        $grey = $this->attrValue('Colour', 'Grey');
        [$product, [$redV, $blueV, $greyV]] = $this->variantProduct([[$red], [$blue], [$grey]]);

        $this->receive([$this->grnLine($product, 1, $redV, 500)], 'SHIP-OLD');
        $this->receive([
            $this->grnLine($product, 1, $redV, 610, ['discount' => 10]),  // 549
            $this->grnLine($product, 1, $redV, 560),                      // highest
            $this->grnLine($product, 1, $blueV, 300),
        ], 'SHIP-NEW');

        // As on live before the hotfix: nothing set, except one value a user typed.
        ProductVariant::query()->update(['cost_price' => null]);
        $blueV->update(['cost_price' => 333]);

        $migration = require base_path('Modules/Inventory/database/migrations/2026_12_03_000001_add_cost_price_to_inv_product_variants.php');
        $migration->up();
        $migration->up(); // idempotent

        $this->assertEquals(560.0, (float) $redV->fresh()->cost_price);
        $this->assertEquals(333.0, (float) $blueV->fresh()->cost_price);  // untouched
        $this->assertNull($greyV->fresh()->cost_price);                   // never received
    }
}
