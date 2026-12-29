<?php

declare(strict_types=1);

namespace Modules\Inventory\Support;

use App\Support\Money\Amount;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Enums\CustomerReturnStatus;
use Modules\Inventory\Enums\InvoiceStatus;

/**
 * The single definition of sales in the dashboard and the Sales Summary report.
 *
 *   net sales = invoices dated in the period (Issued, Paid or Returned)
 *             − confirmed customer returns dated in the period
 *
 * both before VAT and SSCL: tax collected from a customer is owed to the tax
 * office, it is not income. The tax is split exactly as Finance posts it
 * (Posting\InvoiceLineSplit, restated in SQL below; NetSalesTest holds the two
 * together), each tax rounded once per document, so the figures match the ledger.
 *
 * Dates are inclusive 'Y-m-d' strings; null = open ended.
 */
final class NetSales
{
    /** One row per invoice: id, doc_date, customer_id, gross, tax. */
    public static function invoices(?string $from, ?string $to): Builder
    {
        [$vat, $sscl] = self::taxSql('ii', 'ii');

        $perInvoice = self::dated(self::soldInvoices(), 'i.invoice_date', $from, $to)
            ->join('inv_invoice_items as ii', 'ii.invoice_id', '=', 'i.id')
            ->groupBy('i.id')
            ->selectRaw("i.id as doc_id, ROUND(SUM({$vat}), ?) + ROUND(SUM({$sscl}), ?) as tax", [Amount::decimals(), Amount::decimals()]);

        return self::dated(self::soldInvoices(), 'i.invoice_date', $from, $to)
            ->leftJoinSub($perInvoice, 'x', 'x.doc_id', '=', 'i.id')
            ->selectRaw('i.id, i.invoice_date as doc_date, i.customer_id, i.grand_total as gross, COALESCE(x.tax, 0) as tax');
    }

    /** One row per confirmed return: id, doc_date (the return's), customer_id, gross, tax. */
    public static function returns(?string $from, ?string $to): Builder
    {
        [$vat, $sscl] = self::taxSql('ri', 'src');

        $perReturn = self::dated(self::confirmedReturns(), 'cr.return_date', $from, $to)
            ->join('inv_customer_return_items as ri', 'ri.return_id', '=', 'cr.id')
            ->leftJoin('inv_invoice_items as src', 'src.id', '=', 'ri.invoice_item_id')
            ->groupBy('cr.id')
            ->selectRaw("cr.id as doc_id, ROUND(SUM({$vat}), ?) + ROUND(SUM({$sscl}), ?) as tax", [Amount::decimals(), Amount::decimals()]);

        return self::dated(self::confirmedReturns(), 'cr.return_date', $from, $to)
            ->leftJoinSub($perReturn, 'x', 'x.doc_id', '=', 'cr.id')
            ->selectRaw('cr.id, cr.return_date as doc_date, i.customer_id, cr.total_amount as gross, COALESCE(x.tax, 0) as tax');
    }

    /** @return array{invoiced: float, returns: float, net: float, net_with_tax: float, count: int} */
    public static function totals(?string $from, ?string $to): array
    {
        $sum = fn (Builder $documents): object => DB::query()->fromSub($documents, 'd')
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(d.gross), 0) as gross, COALESCE(SUM(d.gross - d.tax), 0) as net')
            ->first();

        $sold     = $sum(self::invoices($from, $to));
        $returned = $sum(self::returns($from, $to));

        return [
            'invoiced'     => round((float) $sold->net, 2),
            'returns'      => round((float) $returned->net, 2),
            'net'          => round((float) $sold->net - (float) $returned->net, 2),
            'net_with_tax' => round((float) $sold->gross - (float) $returned->gross, 2),
            'count'        => (int) $sold->cnt,
        ];
    }

    /**
     * One row per sold line, and one NEGATIVE row per returned line:
     * product_id, quantity (as invoiced), amount before VAT and SSCL.
     */
    public static function lines(?string $from, ?string $to): Builder
    {
        $soldTax     = implode(' + ', self::taxSql('ii', 'ii'));
        $returnedTax = implode(' + ', self::taxSql('ri', 'src'));

        $sold = self::dated(self::soldInvoices(), 'i.invoice_date', $from, $to)
            ->join('inv_invoice_items as ii', 'ii.invoice_id', '=', 'i.id')
            ->selectRaw("ii.product_id, ii.quantity as quantity, ii.line_total - ({$soldTax}) as amount");

        $returned = self::dated(self::confirmedReturns(), 'cr.return_date', $from, $to)
            ->join('inv_customer_return_items as ri', 'ri.return_id', '=', 'cr.id')
            ->leftJoin('inv_invoice_items as src', 'src.id', '=', 'ri.invoice_item_id')
            ->selectRaw("ri.product_id, -ri.quantity as quantity, -(ri.line_total - ({$returnedTax})) as amount");

        return $sold->unionAll($returned);
    }

    private static function soldInvoices(): Builder
    {
        return DB::table('inv_invoices as i')
            ->whereIn('i.status', [InvoiceStatus::Issued->value, InvoiceStatus::Paid->value, InvoiceStatus::Returned->value])
            ->whereNull('i.deleted_at');
    }

    private static function confirmedReturns(): Builder
    {
        return self::soldInvoices()
            ->join('inv_customer_returns as cr', 'cr.invoice_id', '=', 'i.id')
            ->where('cr.status', CustomerReturnStatus::Confirmed->value)
            ->whereNull('cr.deleted_at');
    }

    /** Written as [from, to + 1 day): the test suite's SQLite stores dates with a time part. */
    private static function dated(Builder $query, string $column, ?string $from, ?string $to): Builder
    {
        return $query
            ->when($from, fn (Builder $q) => $q->where($column, '>=', $from))
            ->when($to, fn (Builder $q) => $q->where($column, '<', date('Y-m-d', strtotime($to . ' +1 day'))));
    }

    /**
     * InvoiceLineSplit's VAT + SSCL of a line. $line carries the amount, tax and
     * discount; $rates (the invoice line) the rates stamped at issue.
     *
     * @return array{0: string, 1: string} VAT, SSCL
     */
    private static function taxSql(string $line, string $rates): array
    {
        // 1.0 * keeps SQLite from dividing integers.
        $amount = "1.0 * {$line}.line_total";
        $vat    = "(CASE
            WHEN COALESCE({$line}.tax, 0) > 0 AND COALESCE({$rates}.vat_on_net, 0) = 1
                THEN {$amount} * {$line}.tax / (100 + {$line}.tax)
            WHEN COALESCE({$line}.tax, 0) > 0
                THEN CASE WHEN 100 - COALESCE({$line}.discount, 0) + {$line}.tax > 0
                          THEN {$amount} * {$line}.tax / (100 - COALESCE({$line}.discount, 0) + {$line}.tax) ELSE 0 END
            WHEN COALESCE({$rates}.vat_inclusive_pct, 0) > 0
                THEN {$amount} * {$rates}.vat_inclusive_pct / (100 + {$rates}.vat_inclusive_pct)
            ELSE 0 END)";
        $sscl   = "(CASE WHEN COALESCE({$rates}.sscl_pct, 0) > 0
            THEN ({$amount} - {$vat}) * {$rates}.sscl_pct / (100 + {$rates}.sscl_pct) ELSE 0 END)";

        return [$vat, $sscl];
    }
}
