<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use App\Models\Location;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Inventory\Enums\StockTransferStatus;

/** Transfer of Goods (TOG) header. */
class StockTransfer extends Model
{
    use SoftDeletes;

    protected $table = 'inv_stock_transfers';

    protected $fillable = [
        'transfer_no',
        'transfer_date',
        'company_id',
        'from_store_id',
        'from_location_id',
        'to_store_id',
        'to_location_id',
        'status',
        'remarks',
        'short_reason',
        'created_by',
        'dispatched_by',
        'dispatched_at',
        'received_by',
        'received_at',
        'cancelled_by',
        'cancelled_at',
    ];

    protected $casts = [
        'transfer_date'    => 'date',
        'company_id'       => 'integer',
        'from_store_id'    => 'integer',
        'from_location_id' => 'integer',
        'to_store_id'      => 'integer',
        'to_location_id'   => 'integer',
        'status'           => StockTransferStatus::class,
        'created_by'       => 'integer',
        'dispatched_by'    => 'integer',
        'dispatched_at'    => 'datetime',
        'received_by'      => 'integer',
        'received_at'      => 'datetime',
        'cancelled_by'     => 'integer',
        'cancelled_at'     => 'datetime',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(StockTransferItem::class, 'transfer_id')->orderBy('id');
    }

    public function fromStore(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'from_store_id');
    }

    public function fromLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'from_location_id');
    }

    public function toStore(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'to_store_id');
    }

    public function toLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'to_location_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function dispatchedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dispatched_by');
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
