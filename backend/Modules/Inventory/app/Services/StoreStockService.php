<?php

declare(strict_types=1);

namespace Modules\Inventory\Services;

use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\ProductLocationStore;

/**
 * What one store holds of a sales line, in the product's stocking UOM.
 *
 * The same rule DO confirm applies: a variant line reads its variant's balance,
 * a colour line of a quantity-tracked product reads that colour's balance, and
 * everything else reads the product's balance row for the store.
 * Used by the Sales Order and Delivery Order forms and their save checks.
 */
class StoreStockService
{
    public function __construct(
        private readonly ColourStockService $colourStock,
        private readonly VariantStockService $variantStock,
    ) {
    }

    public function available(Product $product, ?int $variantId, ?int $attributeId, int $storeId, ?int $locationId): float
    {
        if ($variantId !== null) {
            return $this->variantStock->available($product->id, $variantId, $storeId, $locationId);
        }

        if ($attributeId !== null && ! $product->isRollTracked()) {
            return $this->colourStock->available($product->id, $attributeId, $storeId, $locationId);
        }

        return (float) ProductLocationStore::where('product_id', $product->id)
            ->where('store_id', $storeId)
            ->when($locationId !== null, fn ($q) => $q->where('location_id', $locationId))
            ->sum('current_stock');
    }

    /** Grouping key: lines with the same key draw on the same balance. */
    public static function key(Product $product, ?int $variantId, ?int $attributeId): string
    {
        if ($variantId !== null) {
            return "v|{$product->id}|{$variantId}";
        }

        return $attributeId !== null && ! $product->isRollTracked()
            ? "c|{$product->id}|{$attributeId}"
            : "p|{$product->id}";
    }
}
