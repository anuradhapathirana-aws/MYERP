<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Inventory\Models\Batch;
use Modules\Inventory\Models\GrnItemPiece;
use Modules\Inventory\Models\Location;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\ProductAttribute;
use Modules\Inventory\Models\ProductVariant;
use Modules\Inventory\Models\Store;

/**
 * Create / update a Transfer of Goods draft. Status, document number and cost
 * are never accepted from input.
 */
class StoreStockTransferRequest extends FormRequest
{
    /** A variant line's colour is the variant's — never trusted from input. */
    protected function prepareForValidation(): void
    {
        $items = $this->input('items');
        if (! is_array($items)) {
            return;
        }

        foreach ($items as $i => $row) {
            if (is_array($row) && is_numeric($row['variant_id'] ?? null)) {
                $variant = ProductVariant::with('values')->find((int) $row['variant_id']);
                if ($variant !== null) {
                    $items[$i]['attribute_id'] = $variant->colourAttributeId();
                }
            }
        }

        $this->merge(['items' => $items]);
    }

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'transfer_date'    => ['required', 'date'],
            'from_store_id'    => ['required', 'integer', 'exists:inv_stores,id'],
            'from_location_id' => ['required', 'integer', 'exists:inv_locations,id'],
            'to_store_id'      => ['required', 'integer', 'exists:inv_stores,id'],
            'to_location_id'   => ['required', 'integer', 'exists:inv_locations,id'],
            'remarks'          => ['nullable', 'string', 'max:2000'],

            'items'                     => ['required', 'array', 'min:1', 'max:500'],
            'items.*.product_id'        => ['required', 'integer', 'exists:inv_products,id'],
            'items.*.attribute_id'      => ['nullable', 'integer', 'exists:inv_attributes,id'],
            'items.*.variant_id'        => ['nullable', 'integer', 'exists:inv_product_variants,id'],
            'items.*.batch_id'          => ['nullable', 'integer', 'exists:inv_batches,id'],
            'items.*.grn_item_piece_id' => ['nullable', 'integer', 'distinct', 'exists:inv_grn_item_pieces,id'],
            'items.*.unit_id'           => ['nullable', 'integer', 'exists:inv_unit_types,id'],
            'items.*.quantity'          => ['nullable', 'numeric', 'gt:0', 'max:999999999'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $this->validateRoute($validator);
            $this->validateLines($validator);
        });
    }

    private function validateRoute(Validator $validator): void
    {
        $fromStore = (int) $this->input('from_store_id');
        $fromLoc   = (int) $this->input('from_location_id');
        $toStore   = (int) $this->input('to_store_id');
        $toLoc     = (int) $this->input('to_location_id');

        if ($fromStore === $toStore && $fromLoc === $toLoc) {
            $validator->errors()->add('to_store_id', 'The destination must be a different store or location from the source.');
            return;
        }

        // A store that belongs to a location may only be used at that location.
        $stores = Store::whereIn('id', [$fromStore, $toStore])->get(['id', 'location_id', 'is_active'])->keyBy('id');
        foreach (['from' => [$fromStore, $fromLoc], 'to' => [$toStore, $toLoc]] as $side => [$storeId, $locationId]) {
            $store = $stores->get($storeId);
            if ($store !== null && $store->location_id !== null && (int) $store->location_id !== $locationId) {
                $validator->errors()->add("{$side}_location_id", 'This store does not belong to the selected location.');
            }
        }
        if (! (bool) $stores->get($toStore)?->is_active) {
            $validator->errors()->add('to_store_id', 'The destination store is inactive.');
        }

        // Inter-company transfers need a Finance posting and are out of scope.
        $companies = Location::whereIn('id', [$fromLoc, $toLoc])->pluck('company_id', 'id');
        if (($companies[$fromLoc] ?? null) !== ($companies[$toLoc] ?? null)) {
            $validator->errors()->add('to_location_id', 'Both locations must belong to the same company. Inter-company transfers are not supported.');
        }
    }

    private function validateLines(Validator $validator): void
    {
        $items      = (array) $this->input('items', []);
        $productIds = collect($items)->pluck('product_id')->map('intval')->unique()->values()->all();
        $products   = Product::whereIn('id', $productIds)->get(['id', 'stock_tracking', 'name'])->keyBy('id');
        $withVariants = ProductVariant::productIdsWithVariants($productIds);
        // A colour product's stock is held per colour: an uncoloured line would
        // leave the moved stock unusable at the destination (SO/DO need a colour).
        $withColours  = ProductAttribute::colourProductIds($productIds);

        $pieceIds = collect($items)->pluck('grn_item_piece_id')->filter()->map('intval')->all();
        $pieces   = GrnItemPiece::whereIn('id', $pieceIds)->get(['id', 'product_id', 'store_id', 'location_id', 'status', 'piece_code'])->keyBy('id');

        foreach ($items as $i => $row) {
            $product = $products->get((int) ($row['product_id'] ?? 0));
            if ($product === null) {
                continue;
            }

            $pieceId = is_numeric($row['grn_item_piece_id'] ?? null) ? (int) $row['grn_item_piece_id'] : null;

            if ($product->isRollTracked()) {
                if ($pieceId === null) {
                    $validator->errors()->add("items.{$i}.grn_item_piece_id", "{$product->name} is roll-tracked — select the roll(s) to transfer.");
                    continue;
                }

                $piece = $pieces->get($pieceId);
                if ($piece === null || (int) $piece->product_id !== $product->id) {
                    $validator->errors()->add("items.{$i}.grn_item_piece_id", 'This roll does not belong to the selected product.');
                } elseif ((int) $piece->store_id !== (int) $this->input('from_store_id')
                    || (int) $piece->location_id !== (int) $this->input('from_location_id')) {
                    $validator->errors()->add("items.{$i}.grn_item_piece_id", "Roll {$piece->piece_code} is not in the source store/location.");
                }
                continue;
            }

            if ($pieceId !== null) {
                $validator->errors()->add("items.{$i}.grn_item_piece_id", 'Only roll-tracked products are transferred by roll.');
                continue;
            }

            if (is_numeric($row['batch_id'] ?? null)
                && (int) Batch::whereKey((int) $row['batch_id'])->value('product_id') !== $product->id) {
                $validator->errors()->add("items.{$i}.batch_id", 'This batch does not belong to the selected product.');
            }

            if (! is_numeric($row['quantity'] ?? null)) {
                $validator->errors()->add("items.{$i}.quantity", 'Enter the quantity to transfer.');
            }

            $variantId = is_numeric($row['variant_id'] ?? null) ? (int) $row['variant_id'] : null;
            if ($variantId !== null) {
                if ((int) ProductVariant::whereKey($variantId)->value('product_id') !== $product->id) {
                    $validator->errors()->add("items.{$i}.variant_id", 'This variant does not belong to the selected product.');
                }
            } elseif (in_array($product->id, $withVariants, true)) {
                $validator->errors()->add("items.{$i}.variant_id", "Select the variant of {$product->name} to transfer.");
            } elseif (! is_numeric($row['attribute_id'] ?? null) && in_array($product->id, $withColours, true)) {
                $validator->errors()->add("items.{$i}.attribute_id", "Select the colour of {$product->name} to transfer.");
            }
        }
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'from_store_id'    => 'source store',
            'from_location_id' => 'source location',
            'to_store_id'      => 'destination store',
            'to_location_id'   => 'destination location',
            'items'            => 'lines',
            'items.*.quantity' => 'quantity',
        ];
    }
}
