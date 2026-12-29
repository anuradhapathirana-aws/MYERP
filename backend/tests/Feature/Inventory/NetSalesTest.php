<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Enums\DashboardPeriod;
use Modules\Inventory\Models\CustomerMaster;
use Modules\Inventory\Models\CustomerReturn;
use Modules\Inventory\Models\Invoice;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Posting\CustomerReturnJournal;
use Modules\Inventory\Posting\InvoiceJournal;
use Modules\Inventory\Services\Dashboard\SalesDashboardService;
use Modules\Inventory\Support\NetSales;
use Tests\TestCase;

/**
 * Net sales must equal what Finance posts to Sales Revenue and Sales Returns.
 * NetSales restates InvoiceLineSplit in SQL; these tests hold the two together
 * for every way a line can carry VAT and SSCL.
 */
class NetSalesTest extends TestCase
{
    use RefreshDatabase;

    private int $customerId;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-12 10:00:00');
        $this->customerId = CustomerMaster::create([
            'customer_code' => 'CUS-1', 'customer_name' => 'Acme', 'customer_type' => 'Retail',
        ])->id;
        $this->product = Product::factory()->create();
    }

    /** @param array<string, mixed> $line */
    private function invoice(array $line, string $date = '2026-11-03', float $transport = 0): Invoice
    {
        static $seq = 0;
        $seq++;

        $invoice = Invoice::create([
            'invoice_no' => "INV-NS-{$seq}", 'so_id' => $seq, 'customer_id' => $this->customerId,
            'invoice_date' => $date, 'status' => 'issued', 'invoice_type' => 'tax',
            'subtotal' => $line['line_total'], 'transport_charge' => $transport,
            'grand_total' => $line['line_total'] + $transport,
        ]);

        DB::table('inv_invoice_items')->insert([
            'invoice_id' => $invoice->id, 'so_item_id' => 1, 'product_id' => $this->product->id,
            'unit_id' => $this->product->base_unit_type_id, 'quantity' => 10, 'unit_price' => 100,
            'discount' => 0, 'tax' => 0, 'vat_on_net' => false,
            'created_at' => now(), 'updated_at' => now(), ...$line,
        ]);

        return $invoice->fresh();
    }

    private function giveBack(Invoice $invoice, float $amount, float $qty, string $date): CustomerReturn
    {
        static $seq = 0;
        $seq++;
        $line = $invoice->items->first();

        $id = DB::table('inv_customer_returns')->insertGetId([
            'return_no' => "SRN-NS-{$seq}", 'return_date' => $date, 'customer_id' => $this->customerId,
            'invoice_id' => $invoice->id, 'store_id' => 1, 'location_id' => 1, 'status' => 'confirmed',
            'total_amount' => $amount, 'applied_to_invoice' => $amount, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('inv_customer_return_items')->insert([
            'return_id' => $id, 'invoice_item_id' => $line->id, 'product_id' => $line->product_id,
            'unit_id' => $line->unit_id, 'quantity' => $qty, 'base_quantity' => $qty, 'unit_price' => $line->unit_price,
            'discount' => $line->discount, 'tax' => $line->tax, 'line_total' => $amount, 'store_id' => 1,
            'location_id' => 1, 'condition' => 'good', 'reason' => 'other', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return CustomerReturn::findOrFail($id);
    }

    /** What the journal puts on the Sales Revenue / Sales Returns line. */
    private function posted(object $journal, string $role): float
    {
        return (float) collect($journal->lines)
            ->filter(fn ($line): bool => $line->role === $role)
            ->sum(fn ($line): float => (float) $line->debit + (float) $line->credit);
    }

    public function test_every_kind_of_line_matches_what_finance_posts(): void
    {
        $lines = [
            'no tax'                    => ['line_total' => 1000],
            'VAT on the net (new)'      => ['line_total' => 1062, 'tax' => 18, 'discount' => 10, 'vat_on_net' => true],
            'VAT on the gross (old)'    => ['line_total' => 1080, 'tax' => 18, 'discount' => 10],
            'VAT inside the price'      => ['line_total' => 1180, 'vat_inclusive_pct' => 18],
            'SSCL inside, VAT on top'   => ['line_total' => 1333.33, 'tax' => 18, 'vat_on_net' => true, 'sscl_pct' => 1.25],
            'SSCL and VAT inside'       => ['line_total' => 777.77, 'vat_inclusive_pct' => 18, 'sscl_pct' => 1.25],
        ];

        $revenue = $returned = 0.0;

        foreach ($lines as $line) {
            $invoice   = $this->invoice($line, transport: 50);
            $return    = $this->giveBack($invoice, round($line['line_total'] / 4, 2), 2.5, '2026-11-08');
            $revenue  += $this->posted(InvoiceJournal::build($invoice), 'sales_revenue');
            $returned += $this->posted(CustomerReturnJournal::build($return), 'sales_returns');
        }

        $this->assertGreaterThan(0, $returned);

        $totals = NetSales::totals('2026-11-01', '2026-11-30');

        $this->assertEqualsWithDelta($revenue, $totals['invoiced'], 0.001);
        $this->assertEqualsWithDelta($returned, $totals['returns'], 0.001);
        $this->assertEqualsWithDelta($revenue - $returned, $totals['net'], 0.001);
        $this->assertSame(6, $totals['count']);
    }

    public function test_top_products_and_customers_are_before_vat_and_less_returns(): void
    {
        $invoice = $this->invoice(['line_total' => 1180, 'tax' => 18, 'vat_on_net' => true]);
        $this->giveBack($invoice, 236, 2, '2026-11-08');

        $data = app(SalesDashboardService::class)->build(DashboardPeriod::Month, false);

        $this->assertEquals(800, $data['kpis']['net_sales']);
        $this->assertEquals(944, $data['kpis']['net_sales_with_tax']);
        $this->assertEquals(800, $data['trend'][11]['sales']);
        $this->assertEquals(800, $data['top_products'][0]['amount']);
        $this->assertEquals(8, $data['top_products'][0]['quantity']);
        $this->assertEquals(800, $data['top_customers'][0]['amount']);
        $this->assertSame(1, $data['top_customers'][0]['invoices']);
    }

    public function test_a_customer_who_only_returned_goods_in_the_period_is_not_a_top_customer(): void
    {
        $invoice = $this->invoice(['line_total' => 1000], '2026-10-05');
        $this->giveBack($invoice, 100, 1, '2026-11-08');

        $data = app(SalesDashboardService::class)->build(DashboardPeriod::Month, false);

        $this->assertEquals(-100, $data['kpis']['net_sales']);
        $this->assertSame([], $data['top_products']);
        $this->assertSame([], $data['top_customers']);
    }
}
