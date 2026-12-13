<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The store / location a Sales Order sells from. Its rolls and its stock checks
 * are limited to that store; a Delivery Order copies it as the ship-from store.
 *
 * Nullable: orders saved before this column keep selling from all stores.
 * Soft links only (masters of this module), no foreign keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inv_sales_orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('location_id')->nullable()->after('delivery_address');
            $table->unsignedBigInteger('store_id')->nullable()->after('location_id');

            $table->index(['store_id', 'location_id']);
        });
    }

    public function down(): void
    {
        Schema::table('inv_sales_orders', function (Blueprint $table): void {
            $table->dropIndex(['store_id', 'location_id']);
            $table->dropColumn(['location_id', 'store_id']);
        });
    }
};
