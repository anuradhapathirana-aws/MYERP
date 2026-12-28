<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use App\Models\Location;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductLocationStore extends Model
{
    protected $table = 'inv_product_location_stores';

    protected $fillable = [
        'product_id',
        'location_id',
        'store_id',
        'current_stock',
    ];

    protected $casts = [
        'product_id'    => 'integer',
        'location_id'   => 'integer',
        'store_id'      => 'integer',
        // Must match the column, decimal(20,6): a base-UOM balance can carry six places
        // (45.720046 m), and a shorter cast would round them off on every read.
        'current_stock' => 'decimal:6',
    ];

    /**
     * The balance row for one stock position, LOCKED for update and created at
     * zero when missing. Used by Transfer of Goods. Must be called inside a DB
     * transaction.
     *
     * The row is created with INSERT IGNORE against the unique
     * (product_id, store_id, location_id) index, then re-read under the lock: two
     * transactions creating the same new position at once end up on ONE row
     * instead of each adding stock to its own duplicate.
     */
    public static function lockPosition(int $productId, ?int $storeId, ?int $locationId): self
    {
        $find = fn () => static::query()
            ->where('product_id', $productId)
            ->when($storeId === null, fn ($q) => $q->whereNull('store_id'), fn ($q) => $q->where('store_id', $storeId))
            ->when($locationId === null, fn ($q) => $q->whereNull('location_id'), fn ($q) => $q->where('location_id', $locationId))
            ->orderBy('id')
            ->lockForUpdate()
            ->first();

        $row = $find();
        if ($row !== null) {
            return $row;
        }

        $now = now();
        static::query()->insertOrIgnore([
            'product_id'    => $productId,
            'store_id'      => $storeId,
            'location_id'   => $locationId,
            'current_stock' => 0,
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);

        return $find();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_id');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_id');
    }
}
