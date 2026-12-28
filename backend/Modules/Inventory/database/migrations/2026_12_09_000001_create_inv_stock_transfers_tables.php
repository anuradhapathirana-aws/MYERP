<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transfer of Goods (TOG): moves stock from one store/location to another.
 *
 * Draft → Dispatched (in transit) → Received, or Draft → Received in one step
 * for a same-location move. Dispatch writes the OUT ledger rows at the source,
 * Receive writes the IN rows at the destination at the same unit cost. A
 * quantity dispatched but not received is a transit loss (short_quantity).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inv_stock_transfers', function (Blueprint $table): void {
            $table->id();
            $table->string('transfer_no', 30)->unique();
            $table->date('transfer_date');

            // Soft links (masters of this module / core)
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('from_store_id');
            $table->unsignedBigInteger('from_location_id');
            $table->unsignedBigInteger('to_store_id');
            $table->unsignedBigInteger('to_location_id');

            $table->string('status', 20)->default('draft');
            $table->text('remarks')->nullable();
            $table->string('short_reason', 500)->nullable();

            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('dispatched_by')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->unsignedBigInteger('received_by')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->timestamp('cancelled_at')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index('status');
            $table->index('transfer_date');
            $table->index('company_id');
            $table->index(['from_store_id', 'from_location_id']);
            $table->index(['to_store_id', 'to_location_id']);
        });

        Schema::create('inv_stock_transfer_items', function (Blueprint $table): void {
            $table->id();

            // Genuine parent-child relation inside the module — real FK.
            $table->foreignId('transfer_id')
                ->constrained('inv_stock_transfers')
                ->cascadeOnDelete();

            // Soft links
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('attribute_id')->nullable();
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->unsignedBigInteger('batch_id')->nullable();
            // A roll line moves exactly one whole roll (inv_grn_item_pieces).
            $table->unsignedBigInteger('grn_item_piece_id')->nullable();

            // What the user keyed, in the unit they keyed it in …
            $table->unsignedBigInteger('unit_id')->nullable();
            $table->decimal('quantity', 20, 6);
            // … and the same quantity in the product's stocking UOM.
            $table->decimal('base_quantity', 20, 6);

            // Cost per stocking UOM, fixed at dispatch (weighted average).
            $table->decimal('unit_cost', 20, 8)->nullable();

            // Stocking UOM; set at receive.
            $table->decimal('received_quantity', 20, 6)->nullable();
            $table->decimal('short_quantity', 20, 6)->default(0);

            $table->timestamps();

            $table->index('product_id');
            $table->index('variant_id');
            $table->index('grn_item_piece_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inv_stock_transfer_items');
        Schema::dropIfExists('inv_stock_transfers');
    }
};
