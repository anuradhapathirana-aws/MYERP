<?php

declare(strict_types=1);

namespace Modules\Inventory\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Inventory\Models\ProductLocationStore;
use Modules\Inventory\Models\StockReferenceType;

/**
 * One-time repair for a confirmed roll-tracked GRN line whose stock-in ledger row
 * was posted short of the line's received quantity.
 *
 * Found on live: GRN-2026-0001 line #2336 (product 9, colour 238) received 633.1 m
 * in 25 labelled rolls, but its ledger row posted only 336.5 m — every report and
 * the store balance were 296.6 m short of the rolls on the shelf.
 *
 * The fix corrects the line's own ledger row (the one its rolls point to) up to the
 * line's base quantity, at the row's unchanged cost, and adds the same difference to
 * the store balance. Re-running is harmless: once the row matches the line there is
 * nothing left to do.
 *
 * Previews by default; writes only with --apply.
 *
 *   php artisan inventory:repair-grn-line-stock 2336
 *   php artisan inventory:repair-grn-line-stock 2336 --apply
 */
class RepairGrnLineStock extends Command
{
    protected $signature = 'inventory:repair-grn-line-stock
                            {grn_item_id : The GRN line (inv_goods_received_note_items.id)}
                            {--apply : Write the correction (default is a preview)}';

    protected $description = 'Correct a confirmed roll GRN line whose stock-in was posted short of the received quantity';

    private const EPSILON = 0.000001;

    public function handle(): int
    {
        $lineId = (int) $this->argument('grn_item_id');
        $apply  = (bool) $this->option('apply');

        try {
            return DB::transaction(fn (): int => $this->repair($lineId, $apply));
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function repair(int $lineId, bool $apply): int
    {
        $line = DB::table('inv_goods_received_note_items')->where('id', $lineId)->lockForUpdate()->first();
        if ($line === null) {
            throw new \RuntimeException("GRN line #{$lineId} not found.");
        }

        $grn = DB::table('inv_goods_received_notes')->where('id', $line->grn_id)->first(['id', 'grn_no', 'status']);
        if ($grn === null || $grn->status !== 'confirmed') {
            throw new \RuntimeException("GRN line #{$lineId} does not belong to a confirmed GRN.");
        }

        // Original rolls only (a partial sale splits off child pieces).
        $rolls = DB::table('inv_grn_item_pieces')->where('grn_item_id', $lineId)->whereNull('parent_piece_id')->get(['id', 'weight', 'status', 'stock_transaction_id']);
        if ($rolls->isEmpty()) {
            throw new \RuntimeException("GRN line #{$lineId} has no rolls — this repair is for roll-tracked lines only.");
        }

        $txIds = $rolls->pluck('stock_transaction_id')->filter()->unique()->values();
        if ($txIds->count() !== 1) {
            throw new \RuntimeException("The rolls of line #{$lineId} point to {$txIds->count()} ledger rows; expected exactly one. Not repaired.");
        }
        $txId = (int) $txIds->first();

        if (DB::table('inv_grn_item_pieces')->where('stock_transaction_id', $txId)->where('grn_item_id', '<>', $lineId)->exists()) {
            throw new \RuntimeException("Ledger row #{$txId} is shared with another GRN line. Not repaired.");
        }

        $tx = DB::table('inv_stock_transactions')->where('id', $txId)->lockForUpdate()->first();
        if ($tx === null
            || $tx->reference_type !== StockReferenceType::CODE_GRN
            || (int) $tx->reference_id !== (int) $grn->id
            || (int) $tx->product_id !== (int) $line->product_id
            || (float) $tx->qty_out > self::EPSILON) {
            throw new \RuntimeException("Ledger row #{$txId} is not this GRN line's stock-in row. Not repaired.");
        }

        $target  = (float) $line->base_quantity;
        $posted  = (float) $tx->qty_in;
        $missing = round($target - $posted, 6);

        $this->table(['', 'Value'], [
            ['GRN / line',              "{$grn->grn_no} / #{$lineId}"],
            ['Product / colour',        "#{$line->product_id} / " . ($line->attribute_id ?? '—')],
            ['Store / location',        "#{$tx->store_id} / #{$tx->location_id}"],
            ['Line received (base)',    number_format($target, 4)],
            ['Rolls (count / total)',   $rolls->count() . ' / ' . number_format((float) $rolls->sum('weight'), 4)],
            ["Ledger row #{$txId} qty", number_format($posted, 4)],
            ['Missing',                 number_format($missing, 4)],
            ['Unit cost',               number_format((float) $tx->unit_price, 4)],
            ['Value of missing stock',  number_format($missing * (float) $tx->unit_price, 2)],
        ]);

        if (abs($missing) <= self::EPSILON) {
            $this->info('Ledger already matches the GRN line — nothing to do.');

            return self::SUCCESS;
        }

        if ($missing < 0) {
            throw new \RuntimeException('The ledger row is HIGHER than the line received — this repair only adds missing stock. Not repaired.');
        }

        if (! $apply) {
            $this->warn("[PREVIEW] Would raise ledger row #{$txId} from {$posted} to {$target} and add {$missing} to store #{$tx->store_id}'s balance. Re-run with --apply to write.");

            return self::SUCCESS;
        }

        // The entered quantity follows the base when the row was entered in the base unit.
        $enteredQty = (int) $tx->entered_unit_id === (int) $tx->unit_id ? $target : (float) $line->quantity_received;

        DB::table('inv_stock_transactions')->where('id', $txId)->update([
            'qty_in'      => $target,
            'entered_qty' => $enteredQty,
            'updated_at'  => now(),
        ]);

        $balance = ProductLocationStore::lockPosition((int) $tx->product_id, $tx->store_id !== null ? (int) $tx->store_id : null, $tx->location_id !== null ? (int) $tx->location_id : null);
        $before  = (float) $balance->current_stock;
        $balance->increment('current_stock', $missing);

        Log::warning('inventory:repair-grn-line-stock applied', [
            'grn_no'          => $grn->grn_no,
            'grn_item_id'     => $lineId,
            'stock_tx_id'     => $txId,
            'qty_in_before'   => $posted,
            'qty_in_after'    => $target,
            'balance_before'  => $before,
            'balance_after'   => $before + $missing,
        ]);

        $this->info("Done: ledger row #{$txId} {$posted} → {$target}; store #{$tx->store_id} balance " . number_format($before, 4) . ' → ' . number_format($before + $missing, 4) . '.');

        return self::SUCCESS;
    }
}
