<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A Non-Tax invoice is all sales with no Output Tax (the client's accountant's
 * decision). Invoices issued before that rule had a VAT % stamped on their lines
 * to be split out later; clear it.
 *
 * An invoice that already has a journal keeps its stamp: a return must reverse
 * exactly what was posted.
 */
return new class extends Migration
{
    public function up(): void
    {
        $invoices = DB::table('inv_invoices')->where('invoice_type', 'non_tax')->pluck('id');

        // Soft link to Finance: the table is absent when that module is not installed.
        if (Schema::hasTable('fin_journal_entries')) {
            $invoices = $invoices->diff(
                DB::table('fin_journal_entries')->where('source_type', 'invoice')->pluck('source_id'),
            );
        }

        foreach ($invoices->chunk(500) as $ids) {
            DB::table('inv_invoice_items')
                ->whereIn('invoice_id', $ids->values()->all())
                ->whereNotNull('vat_inclusive_pct')
                ->update(['vat_inclusive_pct' => null]);
        }
    }

    /** The cleared stamps are not kept, and nothing needs them back. */
    public function down(): void
    {
    }
};
