<?php

declare(strict_types=1);

namespace Modules\Inventory\DTOs;

use Modules\Inventory\Http\Requests\StoreStockTransferRequest;

final class StockTransferData
{
    /**
     * @param array<int, array{product_id:int, attribute_id:?int, variant_id:?int, batch_id:?int, grn_item_piece_id:?int, unit_id:?int, quantity:?float}> $items
     */
    public function __construct(
        public readonly string  $transferDate,
        public readonly int     $fromStoreId,
        public readonly int     $fromLocationId,
        public readonly int     $toStoreId,
        public readonly int     $toLocationId,
        public readonly ?string $remarks,
        public readonly array   $items,
    ) {}

    public static function fromRequest(StoreStockTransferRequest $request): self
    {
        $int = fn (mixed $v): ?int => $v !== null && $v !== '' ? (int) $v : null;

        return new self(
            transferDate:   (string) $request->validated('transfer_date'),
            fromStoreId:    (int) $request->validated('from_store_id'),
            fromLocationId: (int) $request->validated('from_location_id'),
            toStoreId:      (int) $request->validated('to_store_id'),
            toLocationId:   (int) $request->validated('to_location_id'),
            remarks:        $request->validated('remarks'),
            items:          array_map(fn (array $row): array => [
                'product_id'        => (int) $row['product_id'],
                'attribute_id'      => $int($row['attribute_id'] ?? null),
                'variant_id'        => $int($row['variant_id'] ?? null),
                'batch_id'          => $int($row['batch_id'] ?? null),
                'grn_item_piece_id' => $int($row['grn_item_piece_id'] ?? null),
                'unit_id'           => $int($row['unit_id'] ?? null),
                'quantity'          => isset($row['quantity']) && $row['quantity'] !== '' ? (float) $row['quantity'] : null,
            ], array_values((array) $request->validated('items'))),
        );
    }
}
