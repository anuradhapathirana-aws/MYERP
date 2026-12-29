<?php

declare(strict_types=1);

namespace Modules\Inventory\Services\Dashboard;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Enums\CustomerReceiptStatus;
use Modules\Inventory\Enums\DashboardPeriod;
use Modules\Inventory\Support\NetSales;

/**
 * Sales & Collections figures for the dashboard.
 *
 *   Net sales   = invoices billed in the period less the goods returned in it, before
 *                 VAT and SSCL (Support\NetSales). The Sales Summary report's Net Sale
 *                 comes from the same place, so the two always agree, and the months
 *                 of the trend add up to the year. Top products and customers are
 *                 measured the same way.
 *   Collections = money received on confirmed Customer Receipts in the period, by
 *                 payment method (settlement lines, the same source as the
 *                 Sales Summary report).
 *
 * Collections are only included when the caller may see customer receipts —
 * staff do not by default.
 */
class SalesDashboardService
{
    private const TREND_MONTHS = 12;
    private const TOP_N        = 5;

    /** @return array<string, mixed> */
    public function build(DashboardPeriod $period, bool $withCollections): array
    {
        [$from, $to]         = $period->range();
        [$prevFrom, $prevTo] = $period->previousRange();

        $sales     = NetSales::totals($from->toDateString(), $to->toDateString());
        $prevSales = NetSales::totals($prevFrom->toDateString(), $prevTo->toDateString());

        $kpis = [
            'net_sales'          => $sales['net'],
            'net_sales_previous' => $prevSales['net'],
            'net_sales_with_tax' => $sales['net_with_tax'],
            'invoiced'           => $sales['invoiced'],
            'returns'            => $sales['returns'],
            'invoice_count'      => $sales['count'],
            'average_invoice'    => $sales['count'] > 0 ? round($sales['invoiced'] / $sales['count'], 2) : 0.0,
        ];

        if ($withCollections) {
            $kpis['collections']          = $this->collections($from, $to);
            $kpis['collections_previous'] = $this->collections($prevFrom, $prevTo);
        }

        return [
            'period'           => ['key' => $period->value, 'label' => $period->label(), 'from' => $from->toDateString(), 'to' => $to->toDateString()],
            'kpis'             => $kpis,
            'trend'            => $this->trend($withCollections),
            'top_products'     => $this->topProducts($from, $to),
            'top_customers'    => $this->topCustomers($from, $to),
            'collection_modes' => $withCollections ? $this->collectionModes($from, $to) : null,
        ];
    }

    private function settlements(): Builder
    {
        return DB::table('inv_customer_receipt_settlements as s')
            ->join('inv_customer_receipts as r', 'r.id', '=', 's.receipt_id')
            ->where('r.status', CustomerReceiptStatus::Confirmed->value)
            ->whereNull('r.deleted_at');
    }

    private function collections(CarbonImmutable $from, CarbonImmutable $to): float
    {
        return round((float) DashboardQuery::inDays($this->settlements(), 'r.receipt_date', $from, $to)->sum('s.amount'), 2);
    }

    /**
     * Last 12 calendar months, oldest first, every month present even when empty
     * so the chart's x-axis never skips.
     *
     * @return list<array{month: string, label: string, sales: float, collections: float|null}>
     */
    private function trend(bool $withCollections): array
    {
        $end   = CarbonImmutable::today()->endOfMonth()->startOfDay();
        $start = $end->subMonthsNoOverflow(self::TREND_MONTHS - 1)->startOfMonth();

        $byMonth = fn (Builder $documents) => DB::query()->fromSub($documents, 'd')
            ->groupBy(DB::raw(DashboardQuery::monthKey('d.doc_date')))
            ->selectRaw(DashboardQuery::monthKey('d.doc_date') . ' as ym, SUM(d.gross - d.tax) as total')
            ->pluck('total', 'ym');

        $invoiced = $byMonth(NetSales::invoices($start->toDateString(), $end->toDateString()));
        $returned = $byMonth(NetSales::returns($start->toDateString(), $end->toDateString()));

        $collected = $withCollections
            ? DashboardQuery::inDays($this->settlements(), 'r.receipt_date', $start, $end)
                ->groupBy(DB::raw(DashboardQuery::monthKey('r.receipt_date')))
                ->selectRaw(DashboardQuery::monthKey('r.receipt_date') . ' as ym, SUM(s.amount) as total')
                ->pluck('total', 'ym')
            : collect();

        $rows = [];

        for ($m = $start; $m->lte($end); $m = $m->addMonthNoOverflow()) {
            $key    = $m->format('Y-m');
            $rows[] = [
                'month'       => $key,
                'label'       => $m->format('M y'),
                'sales'       => round((float) ($invoiced[$key] ?? 0) - (float) ($returned[$key] ?? 0), 2),
                'collections' => $withCollections ? round((float) ($collected[$key] ?? 0), 2) : null,
            ];
        }

        return $rows;
    }

    /** @return list<array{id: int, name: string, code: string|null, amount: float, quantity: float}> */
    private function topProducts(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return DB::query()->fromSub(NetSales::lines($from->toDateString(), $to->toDateString()), 'l')
            ->join('inv_products as p', 'p.id', '=', 'l.product_id')
            ->groupBy('p.id', 'p.name', 'p.product_code')
            ->selectRaw('p.id, p.name, p.product_code, SUM(l.amount) as amount, SUM(l.quantity) as quantity')
            ->havingRaw('SUM(l.amount) > 0')   // only returns in the period: nothing sold
            ->orderByDesc('amount')
            ->limit(self::TOP_N)
            ->get()
            ->map(fn ($r): array => [
                'id'       => (int) $r->id,
                'name'     => (string) $r->name,
                'code'     => $r->product_code,
                'amount'   => round((float) $r->amount, 2),
                'quantity' => round((float) $r->quantity, 2),
            ])
            ->all();
    }

    /** @return list<array{id: int, name: string, amount: float, invoices: int}> */
    private function topCustomers(CarbonImmutable $from, CarbonImmutable $to): array
    {
        [$start, $end] = [$from->toDateString(), $to->toDateString()];

        $documents = DB::query()->fromSub(NetSales::invoices($start, $end), 's')
            ->selectRaw('s.customer_id, s.gross - s.tax as amount, 1 as invoices')
            ->unionAll(DB::query()->fromSub(NetSales::returns($start, $end), 'r')
                ->selectRaw('r.customer_id, -(r.gross - r.tax) as amount, 0 as invoices'));

        return DB::query()->fromSub($documents, 'd')
            ->join('inv_customer_masters as cu', 'cu.id', '=', 'd.customer_id')
            ->groupBy('cu.id', 'cu.customer_name')
            ->selectRaw('cu.id, cu.customer_name, SUM(d.amount) as amount, SUM(d.invoices) as invoices')
            ->havingRaw('SUM(d.amount) > 0')
            ->orderByDesc('amount')
            ->limit(self::TOP_N)
            ->get()
            ->map(fn ($r): array => [
                'id'       => (int) $r->id,
                'name'     => (string) $r->customer_name,
                'amount'   => round((float) $r->amount, 2),
                'invoices' => (int) $r->invoices,
            ])
            ->all();
    }

    /** @return list<array{mode: string, amount: float}> */
    private function collectionModes(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return DashboardQuery::inDays($this->settlements(), 'r.receipt_date', $from, $to)
            ->groupBy('s.payment_mode_name')
            ->selectRaw('s.payment_mode_name as mode, SUM(s.amount) as amount')
            ->orderByDesc('amount')
            ->get()
            ->filter(fn ($r): bool => (float) $r->amount > 0)
            ->map(fn ($r): array => ['mode' => (string) $r->mode, 'amount' => round((float) $r->amount, 2)])
            ->values()
            ->all();
    }
}
