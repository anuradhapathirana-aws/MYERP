<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StockTransferResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        // Cost is commercially sensitive: only for view_cost_prices.
        $canSeeCost = (bool) $request->user()?->can('view_cost_prices');

        return [
            'id'               => $this->id,
            'transfer_no'      => $this->transfer_no,
            'transfer_date'    => $this->transfer_date?->toDateString(),
            'company_id'       => $this->company_id,
            'from_store_id'    => $this->from_store_id,
            'from_location_id' => $this->from_location_id,
            'to_store_id'      => $this->to_store_id,
            'to_location_id'   => $this->to_location_id,
            'status'           => $this->status->value,
            'status_label'     => $this->status->label(),
            'remarks'          => $this->remarks,
            'short_reason'     => $this->short_reason,
            'dispatched_at'    => $this->dispatched_at?->toDateTimeString(),
            'received_at'      => $this->received_at?->toDateTimeString(),
            'cancelled_at'     => $this->cancelled_at?->toDateTimeString(),

            'items_count'          => $this->whenCounted('items'),
            'short_quantity_total' => $this->when(
                $this->short_quantity_total !== null,
                fn () => (float) $this->short_quantity_total,
            ),

            'from_store'    => $this->whenLoaded('fromStore', fn () => $this->fromStore ? ['id' => $this->fromStore->id, 'name' => $this->fromStore->store_name] : null),
            'to_store'      => $this->whenLoaded('toStore', fn () => $this->toStore ? ['id' => $this->toStore->id, 'name' => $this->toStore->store_name] : null),
            'from_location' => $this->whenLoaded('fromLocation', fn () => $this->fromLocation ? ['id' => $this->fromLocation->id, 'name' => $this->fromLocation->location_name] : null),
            'to_location'   => $this->whenLoaded('toLocation', fn () => $this->toLocation ? ['id' => $this->toLocation->id, 'name' => $this->toLocation->location_name] : null),
            'created_by'    => $this->whenLoaded('createdBy', fn () => $this->createdBy ? ['id' => $this->createdBy->id, 'name' => $this->createdBy->name] : null),
            'dispatched_by' => $this->whenLoaded('dispatchedBy', fn () => $this->dispatchedBy ? ['id' => $this->dispatchedBy->id, 'name' => $this->dispatchedBy->name] : null),
            'received_by'   => $this->whenLoaded('receivedBy', fn () => $this->receivedBy ? ['id' => $this->receivedBy->id, 'name' => $this->receivedBy->name] : null),
            'cancelled_by'  => $this->whenLoaded('cancelledBy', fn () => $this->cancelledBy ? ['id' => $this->cancelledBy->id, 'name' => $this->cancelledBy->name] : null),

            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => ($canSeeCost
                ? ['unit_cost' => $item->unit_cost !== null ? (float) $item->unit_cost : null]
                : []) + [
                'id'                => $item->id,
                'product_id'        => $item->product_id,
                'attribute_id'      => $item->attribute_id,
                'variant_id'        => $item->variant_id,
                'batch_id'          => $item->batch_id,
                'grn_item_piece_id' => $item->grn_item_piece_id,
                'unit_id'           => $item->unit_id,
                'quantity'          => (float) $item->quantity,
                'base_quantity'     => (float) $item->base_quantity,
                'received_quantity' => $item->received_quantity !== null ? (float) $item->received_quantity : null,
                'short_quantity'    => (float) $item->short_quantity,
                'product'           => $item->product ? [
                    'id'               => $item->product->id,
                    'name'             => $item->product->name,
                    'product_code'     => $item->product->product_code,
                    'stock_tracking'   => $item->product->stockTrackingValue(),
                    'base_unit_symbol' => $item->product->baseUnit?->symbol,
                ] : null,
                'color'      => $item->attribute?->attribute_name,
                'variant'    => $item->variant ? ['id' => $item->variant->id, 'sku' => $item->variant->sku, 'name' => $item->variant->variant_label] : null,
                'batch'      => $item->batch ? ['id' => $item->batch->id, 'batch_no' => $item->batch->batch_no] : null,
                'piece'      => $item->piece ? ['id' => $item->piece->id, 'piece_code' => $item->piece->piece_code, 'roll_no' => $item->piece->roll_no, 'status' => $item->piece->status] : null,
                'unit'       => $item->unit ? ['id' => $item->unit->id, 'symbol' => $item->unit->symbol] : null,
            ])->values()),

            'created_at' => $this->created_at?->toDateTimeString(),
            'updated_at' => $this->updated_at?->toDateTimeString(),
        ];
    }
}
