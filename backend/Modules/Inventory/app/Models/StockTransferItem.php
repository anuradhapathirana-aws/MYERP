<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a Transfer of Goods. A quantity line moves `base_quantity` of a
 * product (+ colour / variant / batch); a roll line moves one whole roll
 * (grn_item_piece_id) and its base_quantity is the roll's weight.
 */
class StockTransferItem extends Model
{
    protected $table = 'inv_stock_transfer_items';

    protected $fillable = [
        'transfer_id',
        'product_id',
        'attribute_id',
        'variant_id',
        'batch_id',
        'grn_item_piece_id',
        'unit_id',
        'quantity',
        'base_quantity',
        'unit_cost',
        'received_quantity',
        'short_quantity',
    ];

    protected $casts = [
        'transfer_id'       => 'integer',
        'product_id'        => 'integer',
        'attribute_id'      => 'integer',
        'variant_id'        => 'integer',
        'batch_id'          => 'integer',
        'grn_item_piece_id' => 'integer',
        'unit_id'           => 'integer',
        'quantity'          => 'decimal:6',
        'base_quantity'     => 'decimal:6',
        'unit_cost'         => 'decimal:8',
        'received_quantity' => 'decimal:6',
        'short_quantity'    => 'decimal:6',
    ];

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(StockTransfer::class, 'transfer_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function attribute(): BelongsTo
    {
        return $this->belongsTo(Attribute::class, 'attribute_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class, 'batch_id');
    }

    public function piece(): BelongsTo
    {
        return $this->belongsTo(GrnItemPiece::class, 'grn_item_piece_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(UnitType::class, 'unit_id');
    }

    public function isRollLine(): bool
    {
        return $this->grn_item_piece_id !== null;
    }
}
