<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Database\Factories\ProductFactory;
use Modules\Inventory\Models\Category;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\SalesChannel;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ProductTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private int $supplierId;
    private SalesChannel $channel;

    protected function setUp(): void
    {
        parent::setUp();

        app(SettingsService::class)->set('module.inventory', true);

        // Reset Spatie cache so freshly created permissions are found
        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        foreach (['view_products', 'create_products', 'edit_products', 'delete_products'] as $perm) {
            Permission::create(['name' => $perm, 'guard_name' => 'web']);
        }

        $this->user = User::factory()->create(['active_modules' => ['inventory']]);
        $this->user->givePermissionTo(['view_products', 'create_products', 'edit_products', 'delete_products']);

        $this->supplierId = DB::table('inv_supplier_masters')->insertGetId([
            'supplier_code' => 'SUP-0001',
            'supplier_name' => 'Test Supplier',
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        $this->channel = SalesChannel::create(['sales_channel_name' => 'Retail', 'type' => 'Retail']);
    }

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'name'              => 'Test Product',
            'display_name'      => 'Test Product',
            'product_type'      => 'Product',
            'supplier_ids'      => [$this->supplierId],
            'category_id'       => Category::firstOrCreate(['category_name' => 'Test Category'])->id,
            'base_unit_type_id' => ProductFactory::defaultUnitType()->id,
            'cost_details'      => [[
                'sales_channel_id' => $this->channel->id,
                'num_of_units'     => 1,
                'cost_price'       => 800,
                'selling_price'    => 1500,
            ]],
        ], $overrides);
    }

    // ── Auth ──────────────────────────────────────────────────────────────────

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->getJson('/api/v1/products')->assertUnauthorized();
    }

    // ── Permissions ───────────────────────────────────────────────────────────

    public function test_user_without_view_permission_is_forbidden(): void
    {
        $restricted = User::factory()->create(['active_modules' => ['inventory']]);

        $this->actingAs($restricted)
            ->getJson('/api/v1/products')
            ->assertForbidden();
    }

    public function test_user_without_create_permission_is_forbidden(): void
    {
        $restricted = User::factory()->create(['active_modules' => ['inventory']]);
        $restricted->givePermissionTo('view_products');

        $this->actingAs($restricted)
            ->postJson('/api/v1/products', $this->validPayload())
            ->assertForbidden();
    }

    // ── Index ─────────────────────────────────────────────────────────────────

    public function test_index_returns_paginated_list(): void
    {
        Product::factory()->count(3)->create();

        $this->actingAs($this->user)
            ->getJson('/api/v1/products')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [['id', 'name', 'product_code', 'product_type', 'created_at', 'updated_at']],
                'meta' => ['current_page', 'last_page', 'per_page', 'total'],
            ])
            ->assertJsonPath('meta.total', 3);
    }

    public function test_index_includes_suppliers_relationship(): void
    {
        Product::factory()->create(['name' => 'Widget']);

        $this->actingAs($this->user)
            ->getJson('/api/v1/products')
            ->assertOk()
            ->assertJsonStructure(['data' => [['suppliers']]]);
    }

    // ── Store ─────────────────────────────────────────────────────────────────

    public function test_store_creates_a_product(): void
    {
        $this->actingAs($this->user)
            ->postJson('/api/v1/products', $this->validPayload())
            ->assertCreated()
            ->assertJsonPath('data.name', 'Test Product')
            ->assertJsonPath('data.product_code', 'PRD-0001')
            ->assertJsonPath('data.product_type', 'Product')
            ->assertJsonPath('data.lock_purchase', false);

        $this->assertDatabaseHas('inv_products', [
            'name'         => 'Test Product',
            'product_code' => 'PRD-0001',
        ]);
    }

    public function test_store_requires_name(): void
    {
        $this->actingAs($this->user)
            ->postJson('/api/v1/products', $this->validPayload(['name' => '']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name']);
    }

    public function test_store_requires_the_fields_a_product_cannot_work_without(): void
    {
        $required = ['display_name', 'supplier_ids', 'category_id', 'base_unit_type_id', 'cost_details'];

        $this->actingAs($this->user)
            ->postJson('/api/v1/products', array_diff_key($this->validPayload(), array_flip($required)))
            ->assertStatus(422)
            ->assertJsonValidationErrors($required);

        $this->assertDatabaseCount('inv_products', 0);
    }

    public function test_store_ignores_a_typed_product_code_and_takes_the_next_one(): void
    {
        Product::factory()->create(['product_code' => 'PRD-0001']);

        // The code is generated at save time — a typed one, even a taken one, is ignored.
        $this->actingAs($this->user)
            ->postJson('/api/v1/products', $this->validPayload(['product_code' => 'PRD-0001']))
            ->assertCreated()
            ->assertJsonPath('data.product_code', 'PRD-0002');

        $this->assertSame(1, Product::where('product_code', 'PRD-0001')->count());
    }

    public function test_store_rejects_invalid_tracking_type(): void
    {
        $this->actingAs($this->user)
            ->postJson('/api/v1/products', $this->validPayload(['tracking_type' => 'RFID']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['tracking_type']);
    }

    public function test_store_accepts_valid_tracking_types(): void
    {
        foreach (['Batch', 'Serial'] as $type) {
            $this->actingAs($this->user)
                ->postJson('/api/v1/products', $this->validPayload([
                    'name'          => "Product {$type}",
                    'tracking_type' => $type,
                ]))
                ->assertCreated()
                ->assertJsonPath('data.tracking_type', $type);
        }
    }

    public function test_store_rejects_negative_reorder_values(): void
    {
        $this->actingAs($this->user)
            ->postJson('/api/v1/products', $this->validPayload(['reorder_level' => -5]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reorder_level']);
    }

    public function test_store_accepts_all_boolean_flags(): void
    {
        $this->actingAs($this->user)
            ->postJson('/api/v1/products', $this->validPayload([
                'lock_purchase'             => true,
                'allow_complimentary_items' => true,
                'free_issue'                => true,
                'allow_minus'               => true,
                'not_allow_direct_sale'     => true,
                'non_returnable'            => true,
                'is_empty'                  => true,
                'service_charge'            => true,
                'loyalty'                   => true,
            ]))
            ->assertCreated()
            ->assertJsonPath('data.lock_purchase', true)
            ->assertJsonPath('data.loyalty', true);
    }

    public function test_next_code_preview_matches_the_code_the_product_gets(): void
    {
        Product::factory()->create(['product_code' => 'PRD-0041']);

        $preview = $this->actingAs($this->user)->getJson('/api/v1/products/next-code')->assertOk();
        $this->assertStringContainsString('PRD-0042', (string) $preview->getContent());

        $this->actingAs($this->user)
            ->postJson('/api/v1/products', $this->validPayload())
            ->assertCreated()
            ->assertJsonPath('data.product_code', 'PRD-0042');
    }

    // ── Show ──────────────────────────────────────────────────────────────────

    public function test_show_returns_product_with_suppliers(): void
    {
        $product = Product::factory()->create(['name' => 'Widget']);

        $this->actingAs($this->user)
            ->getJson("/api/v1/products/{$product->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $product->id)
            ->assertJsonPath('data.name', 'Widget')
            ->assertJsonStructure(['data' => ['suppliers']]);
    }

    public function test_show_returns_404_for_missing_product(): void
    {
        $this->actingAs($this->user)
            ->getJson('/api/v1/products/9999')
            ->assertNotFound();
    }

    // ── Update ────────────────────────────────────────────────────────────────

    public function test_update_modifies_product(): void
    {
        $product = Product::factory()->create(['name' => 'Test Product', 'product_type' => 'Product']);

        $this->actingAs($this->user)
            ->putJson("/api/v1/products/{$product->id}", $this->validPayload([
                'name'          => 'Updated Widget',
                'product_type'  => 'Service',
                'reorder_level' => 10.5,
            ]))
            ->assertOk()
            ->assertJsonPath('data.name', 'Updated Widget')
            ->assertJsonPath('data.product_type', 'Service');

        $this->assertDatabaseHas('inv_products', [
            'id'   => $product->id,
            'name' => 'Updated Widget',
        ]);
    }

    public function test_update_never_changes_the_product_code(): void
    {
        Product::factory()->create(['product_code' => 'PRD-0002', 'name' => 'Other']);
        $product = Product::factory()->create(['product_code' => 'PRD-0001', 'name' => 'Widget']);

        // Same code, another product's code or a new one: the assigned code stays.
        foreach (['PRD-0001', 'PRD-0002', 'PRD-9999'] as $typed) {
            $this->actingAs($this->user)
                ->putJson("/api/v1/products/{$product->id}", $this->validPayload([
                    'product_code' => $typed,
                    'name'         => 'Widget Updated',
                ]))
                ->assertOk()
                ->assertJsonPath('data.name', 'Widget Updated')
                ->assertJsonPath('data.product_code', 'PRD-0001');
        }
    }

    // ── Destroy ───────────────────────────────────────────────────────────────

    public function test_destroy_deletes_product(): void
    {
        $product = Product::factory()->create();

        $this->actingAs($this->user)
            ->deleteJson("/api/v1/products/{$product->id}")
            ->assertNoContent();

        $this->assertDatabaseMissing('inv_products', ['id' => $product->id]);
    }

    public function test_destroy_returns_404_for_missing_product(): void
    {
        $this->actingAs($this->user)
            ->deleteJson('/api/v1/products/9999')
            ->assertNotFound();
    }
}
