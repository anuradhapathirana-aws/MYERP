<?php

declare(strict_types=1);

namespace Modules\Inventory\Services;

use App\Support\Like;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\DTOs\StockTransferData;
use Modules\Inventory\Enums\BatchStatus;
use Modules\Inventory\Enums\StockTransferStatus;
use Modules\Inventory\Models\Attribute;
use Modules\Inventory\Models\Batch;
use Modules\Inventory\Models\GrnItemPiece;
use Modules\Inventory\Models\Location;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\ProductLocationStore;
use Modules\Inventory\Models\ProductVariant;
use Modules\Inventory\Models\StockReferenceType;
use Modules\Inventory\Models\StockTransaction;
use Modules\Inventory\Models\StockTransfer;
use Modules\Inventory\Models\StockTransferItem;
use Modules\Inventory\Models\Store;

/**
 * Transfer of Goods (TOG) — moves stock between stores / locations of one company.
 *
 *  - Dispatch: locks the source balances, checks availability (product, variant,
 *    colour, batch, roll), fixes each line's unit cost at the product's weighted
 *    average (the Stock Valuation report's figure) and writes an OUT ledger row at
 *    the source. Rolls go "in_transit".
 *  - Receive: writes an IN ledger row at the destination at the SAME unit cost for
 *    what actually arrived. Anything dispatched but not received is transit loss
 *    (short_quantity, with a reason); a missing roll becomes "lost".
 *  - Dispatch & Receive: both in one transaction, for a same-location move.
 *
 * Every transition locks the header and re-checks its status inside the
 * transaction. Rows are locked in a fixed order: header → rolls (by id) →
 * balance rows (by product, store, location) — the same rolls-before-balances
 * order as DO confirm and Stock Reconciliation approve.
 */
class StockTransferService
{
    private const EPSILON = 0.000001;

    public function __construct(
        private readonly UnitConversionService $units,
        private readonly ColourStockService $colourStock,
        private readonly VariantStockService $variantStock,
    ) {
    }

    // ── Queries ────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $filters */
    public function paginate(int $perPage = 50, array $filters = []): LengthAwarePaginator
    {
        $query = StockTransfer::with(['fromStore:id,store_name', 'toStore:id,store_name', 'fromLocation:id,location_name', 'toLocation:id,location_name', 'createdBy:id,name'])
            ->withCount('items')
            ->withSum('items as short_quantity_total', 'short_quantity')
            ->orderByDesc('id');

        if (! empty($filters['search'])) {
            $term = Like::contains((string) $filters['search']);
            $query->where(fn ($q) => $q->where('transfer_no', 'like', $term)->orWhere('remarks', 'like', $term));
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['from_store_id'])) {
            $query->where('from_store_id', (int) $filters['from_store_id']);
        }

        if (! empty($filters['to_store_id'])) {
            $query->where('to_store_id', (int) $filters['to_store_id']);
        }

        if (! empty($filters['date_from'])) {
            $query->whereDate('transfer_date', '>=', $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $query->whereDate('transfer_date', '<=', $filters['date_to']);
        }

        if (! empty($filters['has_loss'])) {
            $query->whereHas('items', fn ($q) => $q->where('short_quantity', '>', 0));
        }

        return $query->paginate($perPage);
    }

    public function find(int $id): StockTransfer
    {
        return StockTransfer::with([
            'fromStore:id,store_name', 'toStore:id,store_name',
            'fromLocation:id,location_name', 'toLocation:id,location_name',
            'createdBy:id,name', 'dispatchedBy:id,name', 'receivedBy:id,name', 'cancelledBy:id,name',
            'items.product:id,name,product_code,base_unit_type_id,stock_tracking',
            'items.product.baseUnit:id,symbol',
            'items.attribute:id,attribute_name',
            'items.variant:id,sku,variant_label',
            'items.batch:id,batch_no,expiry_date',
            'items.piece:id,piece_code,roll_no,weight,status',
            'items.unit:id,symbol',
        ])->findOrFail($id);
    }

    /** Preview the next document number (lock-free, display only). */
    public function nextTransferNo(): string
    {
        return $this->generateTransferNo(lock: false);
    }

    /**
     * In-stock rolls of a product at the source store/location — the roll picker.
     *
     * @return array<int, array<string, mixed>>
     */
    public function availableRolls(int $productId, int $storeId, int $locationId, ?string $search = null): array
    {
        return GrnItemPiece::with(['grn:id,grn_no', 'grnItem:id,attribute_id', 'grnItem.attribute:id,attribute_name', 'batch:id,batch_no'])
            ->where('product_id', $productId)
            ->where('store_id', $storeId)
            ->where('location_id', $locationId)
            ->where('status', GrnItemPiece::STATUS_IN_STOCK)
            ->whereNotNull('piece_code')
            ->when($search, fn ($q) => $q->where(fn ($qq) => $qq
                ->where('piece_code', 'like', Like::contains((string) $search))
                ->orWhere('roll_no', 'like', Like::contains((string) $search))))
            ->orderBy('id')
            ->get()
            ->map(fn (GrnItemPiece $p): array => [
                'id'           => $p->id,
                'piece_code'   => $p->piece_code,
                'roll_no'      => $p->roll_no,
                'weight'       => (float) $p->weight,
                'attribute_id' => $p->grnItem?->attribute_id,
                'color'        => $p->grnItem?->attribute?->attribute_name,
                'batch_id'     => $p->batch_id,
                'batch_no'     => $p->batch?->batch_no,
                'grn_no'       => $p->grn?->grn_no,
            ])
            ->values()
            ->all();
    }

    // ── Draft maintenance ──────────────────────────────────────────────────

    public function create(StockTransferData $data): StockTransfer
    {
        $id = DB::transaction(function () use ($data): int {
            $transfer = StockTransfer::create([
                'transfer_no'      => $this->generateTransferNo(),
                'transfer_date'    => $data->transferDate,
                'company_id'       => $this->companyOf($data->fromLocationId),
                'from_store_id'    => $data->fromStoreId,
                'from_location_id' => $data->fromLocationId,
                'to_store_id'      => $data->toStoreId,
                'to_location_id'   => $data->toLocationId,
                'status'           => StockTransferStatus::Draft,
                'remarks'          => $data->remarks,
                'created_by'       => Auth::id(),
            ]);

            $this->writeLines($transfer, $data);

            return $transfer->id;
        });

        return $this->find($id);
    }

    public function update(StockTransfer $transfer, StockTransferData $data): StockTransfer
    {
        DB::transaction(function () use ($transfer, $data): void {
            $locked = $this->lockHeader($transfer->id);
            abort_if($locked->status !== StockTransferStatus::Draft, 422, 'Only a draft transfer can be edited.');

            $locked->update([
                'transfer_date'    => $data->transferDate,
                'company_id'       => $this->companyOf($data->fromLocationId),
                'from_store_id'    => $data->fromStoreId,
                'from_location_id' => $data->fromLocationId,
                'to_store_id'      => $data->toStoreId,
                'to_location_id'   => $data->toLocationId,
                'remarks'          => $data->remarks,
            ]);

            StockTransferItem::where('transfer_id', $locked->id)->delete();
            $this->writeLines($locked, $data);
        });

        return $this->find($transfer->id);
    }

    public function delete(StockTransfer $transfer): void
    {
        DB::transaction(function () use ($transfer): void {
            $locked = $this->lockHeader($transfer->id);
            abort_if($locked->status !== StockTransferStatus::Draft, 422, 'Only a draft transfer can be deleted.');

            $locked->delete();
        });
    }

    public function cancel(StockTransfer $transfer): StockTransfer
    {
        DB::transaction(function () use ($transfer): void {
            $locked = $this->lockHeader($transfer->id);
            abort_unless(
                $locked->status->canTransitionTo(StockTransferStatus::Cancelled),
                422,
                'Only a draft transfer can be cancelled — once dispatched, the goods have left the source store; receive it instead.',
            );

            $locked->update([
                'status'       => StockTransferStatus::Cancelled,
                'cancelled_by' => Auth::id(),
                'cancelled_at' => now(),
            ]);
        });

        return $this->find($transfer->id);
    }

    // ── Transitions ────────────────────────────────────────────────────────

    public function dispatch(StockTransfer $transfer): StockTransfer
    {
        DB::transaction(function () use ($transfer): void {
            $locked = $this->lockHeader($transfer->id);
            abort_unless(
                $locked->status->canTransitionTo(StockTransferStatus::Dispatched),
                422,
                "Only a draft transfer can be dispatched (this one is {$locked->status->label()}).",
            );

            $this->postDispatch($locked);

            $locked->update([
                'status'        => StockTransferStatus::Dispatched,
                'dispatched_by' => Auth::id(),
                'dispatched_at' => now(),
            ]);
        });

        return $this->find($transfer->id);
    }

    /**
     * @param array<int, float> $received  transfer item id => quantity received (stocking UOM);
     *                                     a line left out is received in full
     */
    public function receive(StockTransfer $transfer, array $received, ?string $shortReason): StockTransfer
    {
        DB::transaction(function () use ($transfer, $received, $shortReason): void {
            $locked = $this->lockHeader($transfer->id);
            abort_unless(
                $locked->status === StockTransferStatus::Dispatched,
                422,
                "Only a transfer in transit can be received (this one is {$locked->status->label()}).",
            );

            $this->postReceive($locked, $received, $shortReason);

            $locked->update([
                'status'       => StockTransferStatus::Received,
                'short_reason' => $shortReason,
                'received_by'  => Auth::id(),
                'received_at'  => now(),
            ]);
        });

        return $this->find($transfer->id);
    }

    /** Single step for a move inside one location: dispatch and receive in full. */
    public function dispatchAndReceive(StockTransfer $transfer): StockTransfer
    {
        DB::transaction(function () use ($transfer): void {
            $locked = $this->lockHeader($transfer->id);
            abort_unless(
                $locked->status === StockTransferStatus::Draft,
                422,
                "Only a draft transfer can be dispatched (this one is {$locked->status->label()}).",
            );
            abort_if(
                (int) $locked->from_location_id !== (int) $locked->to_location_id,
                422,
                'Single-step transfer is only for stores in the same location — dispatch it and let the destination receive it.',
            );

            // Both ends are written in this transaction. Same order as everywhere
            // else (rolls, then balance rows); source and destination balances are
            // locked together, sorted, so two opposite moves (A → B and B → A)
            // cannot deadlock each other.
            $lines = StockTransferItem::where('transfer_id', $locked->id)->get(['id', 'product_id', 'grn_item_piece_id']);
            $this->lockPieces($lines);
            $this->lockPositions($lines->pluck('product_id')->unique()->flatMap(fn ($p) => [
                [(int) $p, (int) $locked->from_store_id, (int) $locked->from_location_id],
                [(int) $p, (int) $locked->to_store_id, (int) $locked->to_location_id],
            ])->all());

            $this->postDispatch($locked);
            $this->postReceive($locked, [], null);

            $locked->update([
                'status'        => StockTransferStatus::Received,
                'dispatched_by' => Auth::id(),
                'dispatched_at' => now(),
                'received_by'   => Auth::id(),
                'received_at'   => now(),
            ]);
        });

        return $this->find($transfer->id);
    }

    // ── Posting ────────────────────────────────────────────────────────────

    private function postDispatch(StockTransfer $transfer): void
    {
        $items = StockTransferItem::where('transfer_id', $transfer->id)->orderBy('id')->get();
        abort_if($items->isEmpty(), 422, 'A transfer needs at least one line.');

        $products = Product::with('baseUnit')->whereIn('id', $items->pluck('product_id')->unique())->get()->keyBy('id');
        $storeId    = (int) $transfer->from_store_id;
        $locationId = (int) $transfer->from_location_id;

        // ── Rolls: locked by id, must still be in stock at the source ──────
        $pieces = $this->lockPieces($items);
        foreach ($items->filter->isRollLine() as $item) {
            $piece = $pieces->get($item->grn_item_piece_id);
            abort_if($piece === null, 422, 'One of the rolls on this transfer no longer exists.');
            abort_if(
                $piece->status !== GrnItemPiece::STATUS_IN_STOCK,
                422,
                "Roll {$piece->piece_code} is not in stock (status: {$piece->status}) and cannot be dispatched.",
            );
            abort_if(
                (int) $piece->store_id !== $storeId || (int) $piece->location_id !== $locationId,
                422,
                "Roll {$piece->piece_code} is no longer in the source store/location.",
            );
            // The roll's weight may have been corrected since the draft was saved.
            if (abs((float) $item->base_quantity - (float) $piece->weight) > self::EPSILON) {
                $item->update(['quantity' => $piece->weight, 'base_quantity' => $piece->weight]);
            }
        }

        // ── Balances: lock the source positions, then check availability ───
        $pivots = $this->lockPositions($items->pluck('product_id')->unique()->map(fn ($p) => [(int) $p, $storeId, $locationId])->all());

        // Batch-tracked stock leaves by batch, First-Expiry-First-Out, so the
        // destination receives each batch (and DO FEFO / the expiry report there
        // follow it). Under the balance locks above, so the split is stable.
        $items = $this->splitByBatch($items, $products, $storeId, $locationId);

        $byProduct = [];
        foreach ($items as $item) {
            $byProduct[$item->product_id] = ($byProduct[$item->product_id] ?? 0.0) + (float) $item->base_quantity;
        }
        foreach ($byProduct as $productId => $needed) {
            $balance = (float) $pivots["{$productId}|{$storeId}|{$locationId}"]->current_stock;
            $this->assertCovers($products->get($productId), null, $balance, $needed);
        }

        // Quantity-tracked products: each variant / colour / batch covers its own lines.
        $needs = [];
        foreach ($items as $item) {
            if ($item->isRollLine()) {
                continue;
            }
            if ($item->variant_id !== null) {
                $needs["v|{$item->product_id}|{$item->variant_id}"] = ($needs["v|{$item->product_id}|{$item->variant_id}"] ?? 0.0) + (float) $item->base_quantity;
            } elseif ($item->attribute_id !== null) {
                $needs["c|{$item->product_id}|{$item->attribute_id}"] = ($needs["c|{$item->product_id}|{$item->attribute_id}"] ?? 0.0) + (float) $item->base_quantity;
            }
            if ($item->batch_id !== null) {
                $needs["b|{$item->product_id}|{$item->batch_id}"] = ($needs["b|{$item->product_id}|{$item->batch_id}"] ?? 0.0) + (float) $item->base_quantity;
            }
        }
        foreach ($needs as $key => $needed) {
            [$kind, $productId, $refId] = explode('|', $key);
            $product = $products->get((int) $productId);

            [$balance, $label] = match ($kind) {
                'v' => [
                    $this->variantStock->available((int) $productId, (int) $refId, $storeId, $locationId),
                    ProductVariant::whereKey((int) $refId)->value('variant_label') ?: "variant #{$refId}",
                ],
                'c' => [
                    $this->colourStock->available((int) $productId, (int) $refId, $storeId, $locationId),
                    Attribute::whereKey((int) $refId)->value('attribute_name') ?: "colour #{$refId}",
                ],
                default => [
                    $this->batchBalance((int) $productId, (int) $refId, $storeId, $locationId),
                    'batch ' . (Batch::whereKey((int) $refId)->value('batch_no') ?: "#{$refId}"),
                ],
            };

            $this->assertCovers($product, $label, $balance, $needed);
        }

        // ── Post OUT rows at cost ───────────────────────────────────────────
        // The product's weighted average cost, the same figure the Stock Valuation
        // report uses. The IN row at the destination carries the same cost, so the
        // transfer leaves that average unchanged.
        $averages = $this->averageCosts($items->pluck('product_id')->unique()->all());
        foreach ($items as $item) {
            $product = $products->get($item->product_id);
            $cost    = round($averages[(int) $item->product_id] ?? 0.0, 8);

            $this->writeLedgerRow($transfer, $item, $product, $storeId, $locationId, (float) $item->base_quantity, out: true, unitCost: $cost);

            $pivots["{$item->product_id}|{$storeId}|{$locationId}"]->decrement('current_stock', (float) $item->base_quantity);

            $item->update(['unit_cost' => $cost]);

            if ($item->isRollLine()) {
                $pieces->get($item->grn_item_piece_id)->update(['status' => GrnItemPiece::STATUS_IN_TRANSIT]);
            }
        }
    }

    /** @param array<int, float> $received */
    private function postReceive(StockTransfer $transfer, array $received, ?string $shortReason): void
    {
        $items = StockTransferItem::where('transfer_id', $transfer->id)->orderBy('id')->get();

        foreach (array_keys($received) as $itemId) {
            abort_unless($items->contains('id', $itemId), 422, 'A received line does not belong to this transfer.');
        }

        $products   = Product::with('baseUnit')->whereIn('id', $items->pluck('product_id')->unique())->get()->keyBy('id');
        $storeId    = (int) $transfer->to_store_id;
        $locationId = (int) $transfer->to_location_id;

        // Checked at draft time too, but a store can be closed while goods are on the road.
        abort_unless(
            (bool) Store::whereKey($storeId)->value('is_active'),
            422,
            'The destination store has been deactivated — reactivate it before receiving these goods.',
        );

        // Work out what arrived before touching anything.
        $plan       = [];
        $anyShort   = false;
        foreach ($items as $item) {
            $sent = (float) $item->base_quantity;
            $got  = array_key_exists($item->id, $received) ? (float) $received[$item->id] : $sent;

            abort_if($got < -self::EPSILON, 422, 'A received quantity cannot be negative.');
            abort_if($got > $sent + self::EPSILON, 422, 'A line cannot receive more than was dispatched — record extra stock with a Stock Reconciliation.');

            if ($item->isRollLine() && $got > self::EPSILON && abs($got - $sent) > self::EPSILON) {
                abort(422, 'A roll is either received whole or marked missing.');
            }

            $got  = min(max($got, 0.0), $sent);
            $short = $sent - $got < self::EPSILON ? 0.0 : $sent - $got;
            $anyShort = $anyShort || $short > 0.0;

            $plan[$item->id] = [$got, $short];
        }

        abort_if(
            $anyShort && trim((string) $shortReason) === '',
            422,
            'Enter the reason for the transit loss (quantity dispatched but not received).',
        );

        $pieces = $this->lockPieces($items);
        foreach ($items->filter->isRollLine() as $item) {
            $piece = $pieces->get($item->grn_item_piece_id);
            abort_if(
                $piece === null || $piece->status !== GrnItemPiece::STATUS_IN_TRANSIT,
                422,
                'Roll ' . ($piece?->piece_code ?? "#{$item->grn_item_piece_id}") . ' is not in transit on this transfer.',
            );
        }

        $pivots = $this->lockPositions($items->pluck('product_id')->unique()->map(fn ($p) => [(int) $p, $storeId, $locationId])->all());

        foreach ($items as $item) {
            [$got, $short] = $plan[$item->id];
            $product = $products->get($item->product_id);

            if ($got > 0.0) {
                $this->writeLedgerRow($transfer, $item, $product, $storeId, $locationId, $got, out: false, unitCost: (float) $item->unit_cost);
                $pivots["{$item->product_id}|{$storeId}|{$locationId}"]->increment('current_stock', $got);
            }

            // A batch balance is company-wide (inv_batches has no store), so it moves
            // only by what was lost on the way.
            $batchId = $item->batch_id;
            if ($short > 0.0 && $batchId !== null) {
                Batch::whereKey($batchId)->lockForUpdate()->first()?->decrement('current_qty', $short);
            }

            if ($item->isRollLine()) {
                $piece = $pieces->get($item->grn_item_piece_id);
                $piece->update($got > 0.0
                    ? ['status' => GrnItemPiece::STATUS_IN_STOCK, 'store_id' => $storeId, 'location_id' => $locationId]
                    : ['status' => GrnItemPiece::STATUS_LOST]);
            }

            $item->update(['received_quantity' => $got, 'short_quantity' => $short]);
        }
    }

    private function writeLedgerRow(
        StockTransfer $transfer,
        StockTransferItem $item,
        ?Product $product,
        int $storeId,
        int $locationId,
        float $qty,
        bool $out,
        float $unitCost,
    ): void {
        $batch  = $item->batch_id !== null ? Batch::find($item->batch_id) : null;
        $factor = (float) $item->base_quantity > 0 ? (float) $item->quantity / (float) $item->base_quantity : 1.0;

        StockTransaction::create([
            'transaction_date' => now(),
            'reference_type'   => StockReferenceType::CODE_STOCK_TRANSFER,
            'reference_id'     => $transfer->id,
            'product_id'       => $item->product_id,
            'attribute_id'     => $item->attribute_id,
            'variant_id'       => $item->variant_id,
            'store_id'         => $storeId,
            'location_id'      => $locationId,
            'batch_no'         => $batch?->batch_no,
            'batch_id'         => $item->batch_id,
            'expiry_date'      => $batch?->expiry_date,
            'qty_in'           => $out ? 0 : $qty,
            'qty_out'          => $out ? $qty : 0,
            'unit_id'          => $product?->base_unit_type_id,
            'entered_unit_id'  => $item->unit_id ?? $product?->base_unit_type_id,
            'entered_qty'      => $qty * $factor,
            'unit_price'       => $unitCost, // cost, never a selling price
            'created_by'       => Auth::id(),
        ]);
    }

    // ── Helpers ────────────────────────────────────────────────────────────

    private function writeLines(StockTransfer $transfer, StockTransferData $data): void
    {
        $products = Product::whereIn('id', array_column($data->items, 'product_id'))->get()->keyBy('id');
        $pieceIds = array_values(array_filter(array_column($data->items, 'grn_item_piece_id')));
        $pieces   = GrnItemPiece::with('grnItem:id,attribute_id')->whereIn('id', $pieceIds)->get()->keyBy('id');

        foreach ($data->items as $row) {
            $product = $products->get($row['product_id']);
            abort_if($product === null, 422, 'A selected product no longer exists.');

            if ($row['grn_item_piece_id'] !== null) {
                // A roll moves whole: its weight IS the quantity, in the stocking UOM.
                $piece  = $pieces->get($row['grn_item_piece_id']);
                $weight = (float) $piece->weight;

                StockTransferItem::create([
                    'transfer_id'       => $transfer->id,
                    'product_id'        => $product->id,
                    'attribute_id'      => $piece->grnItem?->attribute_id,
                    'variant_id'        => null,
                    'batch_id'          => $piece->batch_id,
                    'grn_item_piece_id' => $piece->id,
                    'unit_id'           => $this->units->baseUnitIdFor($product),
                    'quantity'          => $weight,
                    'base_quantity'     => $weight,
                ]);
                continue;
            }

            $base = $this->units->toBase($product, $row['unit_id'], (float) $row['quantity']);

            StockTransferItem::create([
                'transfer_id'   => $transfer->id,
                'product_id'    => $product->id,
                'attribute_id'  => $row['attribute_id'],
                'variant_id'    => $row['variant_id'],
                'batch_id'      => $row['batch_id'],
                'unit_id'       => $row['unit_id'] ?? $base['base_unit_id'],
                'quantity'      => $row['quantity'],
                'base_quantity' => $base['qty'],
            ]);
        }
    }

    private function lockHeader(int $id): StockTransfer
    {
        return StockTransfer::whereKey($id)->lockForUpdate()->firstOrFail();
    }

    /** @return Collection<int, GrnItemPiece> keyed by id */
    private function lockPieces(Collection $items): Collection
    {
        $ids = $items->pluck('grn_item_piece_id')->filter()->map('intval')->sort()->values();

        return $ids->isEmpty()
            ? collect()
            : GrnItemPiece::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /**
     * Lock (creating at zero when missing) each balance row, in a fixed order.
     *
     * @param  list<array{0:int, 1:int, 2:int}> $positions
     * @return array<string, ProductLocationStore> keyed "product|store|location"
     */
    private function lockPositions(array $positions): array
    {
        usort($positions, fn (array $a, array $b): int => $a <=> $b);

        $locked = [];
        foreach ($positions as [$productId, $storeId, $locationId]) {
            $locked["{$productId}|{$storeId}|{$locationId}"] = ProductLocationStore::lockPosition($productId, $storeId, $locationId);
        }

        return $locked;
    }

    private function assertCovers(?Product $product, ?string $label, float $balance, float $needed): void
    {
        if ($balance - $needed >= -self::EPSILON) {
            return;
        }

        $symbol = $product?->baseUnit?->symbol ?? '';

        abort(422, sprintf(
            'Insufficient stock for %s%s in the source store: available %s %s, required %s %s.',
            $product?->name ?? 'a product',
            $label !== null ? " ({$label})" : '',
            number_format($balance, 4),
            $symbol,
            number_format($needed, 4),
            $symbol,
        ));
    }

    /**
     * Split each batch-less line of a batch-tracked product across the batches
     * the source position holds (earliest expiry first). Whatever the batches
     * cannot cover stays batch-less (stock received before batches were used).
     *
     * @param  Collection<int, StockTransferItem> $items
     * @param  Collection<int, Product>           $products
     * @return Collection<int, StockTransferItem>
     */
    private function splitByBatch(Collection $items, Collection $products, int $storeId, int $locationId): Collection
    {
        $split = false;

        // Quantity each batch has already given to lines of THIS transfer, so a second
        // line of the same product does not count the same batch stock again. Lines the
        // user pinned to a batch claim theirs up front.
        $scope = fn ($item, $batchId): string => $item->product_id . '|' . ($item->variant_id ?? 0) . '|' . ($item->attribute_id ?? 0) . '|' . $batchId;
        $used  = [];
        foreach ($items as $item) {
            if (! $item->isRollLine() && $item->batch_id !== null) {
                $key        = $scope($item, (int) $item->batch_id);
                $used[$key] = ($used[$key] ?? 0.0) + (float) $item->base_quantity;
            }
        }

        foreach ($items as $item) {
            $product = $products->get($item->product_id);
            if ($item->isRollLine() || $item->batch_id !== null || ! $product?->is_batch) {
                continue;
            }

            $batches = DB::table('inv_stock_transactions as st')
                ->join('inv_batches as b', 'b.id', '=', 'st.batch_id')
                ->where('st.product_id', $item->product_id)
                ->where('st.store_id', $storeId)
                ->where('st.location_id', $locationId)
                ->where('b.status', BatchStatus::Active->value)
                ->when(
                    $item->variant_id !== null,
                    fn ($q) => $q->where('st.variant_id', $item->variant_id),
                    fn ($q) => $q->when($item->attribute_id !== null, fn ($qq) => $qq->where('st.attribute_id', $item->attribute_id)),
                )
                ->groupBy('st.batch_id', 'b.expiry_date')
                // Literal, not a binding: SQLite compares a bound float as TEXT.
                ->havingRaw('SUM(st.qty_in - st.qty_out) > 0.000001')
                ->orderByRaw('b.expiry_date IS NULL')
                ->orderBy('b.expiry_date')
                ->orderBy('st.batch_id')
                ->selectRaw('st.batch_id, SUM(st.qty_in - st.qty_out) AS balance')
                ->get();

            $remaining = (float) $item->base_quantity;
            $parts     = [];
            foreach ($batches as $batch) {
                if ($remaining <= self::EPSILON) {
                    break;
                }
                $key  = $scope($item, (int) $batch->batch_id);
                $free = (float) $batch->balance - ($used[$key] ?? 0.0);
                if ($free <= self::EPSILON) {
                    continue;
                }
                $take        = min($remaining, $free);
                $parts[]     = [(int) $batch->batch_id, $take];
                $used[$key]  = ($used[$key] ?? 0.0) + $take;
                $remaining  -= $take;
            }
            if ($parts === []) {
                continue;
            }
            if ($remaining > self::EPSILON) {
                $parts[] = [null, $remaining];
            }

            // quantity / base_quantity keeps the line's entered unit on every part.
            $ratio = (float) $item->base_quantity > 0 ? (float) $item->quantity / (float) $item->base_quantity : 1.0;

            foreach ($parts as $n => [$batchId, $qty]) {
                $values = ['batch_id' => $batchId, 'base_quantity' => $qty, 'quantity' => round($qty * $ratio, 6)];
                $n === 0
                    ? $item->update($values)
                    : StockTransferItem::create($values + $item->only(['transfer_id', 'product_id', 'attribute_id', 'variant_id', 'unit_id']));
            }
            $split = true;
        }

        return $split
            ? StockTransferItem::where('transfer_id', $items->first()->transfer_id)->orderBy('id')->get()
            : $items;
    }

    private function batchBalance(int $productId, int $batchId, int $storeId, int $locationId): float
    {
        return (float) DB::table('inv_stock_transactions')
            ->where('product_id', $productId)
            ->where('batch_id', $batchId)
            ->where('store_id', $storeId)
            ->where('location_id', $locationId)
            ->sum(DB::raw('qty_in - qty_out'));
    }

    /**
     * Weighted average cost per product: SUM(qty_in × unit_price) / SUM(qty_in)
     * over the ledger, as in ReportController::stockValuation. Transfer rows are
     * left out: a move between stores is not a purchase and must not shift it.
     *
     * @param  list<int>         $productIds
     * @return array<int, float> product id => average cost per stocking UOM
     */
    private function averageCosts(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return DB::table('inv_stock_transactions')
            ->whereIn('product_id', $productIds)
            ->where('qty_in', '>', 0)
            ->where('reference_type', '!=', StockReferenceType::CODE_STOCK_TRANSFER)
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(qty_in * unit_price) / NULLIF(SUM(qty_in), 0) AS avg_cost')
            ->pluck('avg_cost', 'product_id')
            ->map(fn ($cost): float => (float) $cost)
            ->all();
    }

    private function companyOf(int $locationId): ?int
    {
        $companyId = Location::whereKey($locationId)->value('company_id');

        return $companyId !== null ? (int) $companyId : null;
    }

    /** Next TOG-YYYY-NNNN, under lock when saving. */
    private function generateTransferNo(bool $lock = true): string
    {
        $prefix = 'TOG-' . now()->year . '-';

        $query = StockTransfer::withTrashed()
            ->where('transfer_no', 'like', $prefix . '%')
            ->orderByDesc('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        $last = $query->value('transfer_no');
        $next = $last ? (int) substr($last, strlen($prefix)) + 1 : 1;

        return $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }
}
