<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * A Sales Order sells from one store (store_id + location_id are required), and
 * its rolls and stock must sit in that store. This gives a test one such store —
 * created on first use, or the test's own via useSellFrom().
 */
trait SellsFromStore
{
    /** @var array{location_id:int, store_id:int}|null */
    private ?array $sellFromStore = null;

    /** @return array{location_id:int, store_id:int} */
    protected function sellFrom(): array
    {
        if ($this->sellFromStore !== null) {
            return $this->sellFromStore;
        }

        // A test that already has its own store sells from it.
        if (isset($this->storeId, $this->locationId)) {
            return ['location_id' => (int) $this->locationId, 'store_id' => (int) $this->storeId];
        }

        $locationId = (int) DB::table('inv_locations')->insertGetId([
            'company_id'             => 1,
            'industry_id'            => 1,
            'location_code'          => 'LOC-SELL',
            'location_name'          => 'Selling Location',
            'country'                => 'LK',
            'loc_street_address'     => 'Street',
            'loc_city'               => 'City',
            'loc_country'            => 'LK',
            'loc_state'              => 'State',
            'loc_postal_zip_code'    => '00000',
            'financial_year'         => '2026',
            'stock_releasing_method' => 'FIFO',
            'created_at'             => now(),
            'updated_at'             => now(),
        ]);

        $storeId = (int) DB::table('inv_stores')->insertGetId([
            'store_type_id' => 1,
            'location_id'   => $locationId,
            'store_code'    => 'ST-SELL',
            'store_name'    => 'Selling Store',
            'is_active'     => true,
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        return $this->sellFromStore = ['location_id' => $locationId, 'store_id' => $storeId];
    }

    /** Sell from a store the test has already set up. */
    protected function useSellFrom(int $storeId, int $locationId): void
    {
        $this->sellFromStore = ['location_id' => $locationId, 'store_id' => $storeId];
    }
}
