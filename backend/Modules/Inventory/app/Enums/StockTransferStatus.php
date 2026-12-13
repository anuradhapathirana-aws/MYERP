<?php

declare(strict_types=1);

namespace Modules\Inventory\Enums;

/**
 * Transfer of Goods lifecycle.
 *
 *   Draft ──dispatch──▶ Dispatched (in transit) ──receive──▶ Received
 *     │                                                        ▲
 *     ├──dispatch & receive (same location, one step)──────────┘
 *     └──cancel──▶ Cancelled
 *
 * Once dispatched, stock has left the source: the transfer can only be
 * received (short quantities become transit loss), never cancelled.
 */
enum StockTransferStatus: string
{
    case Draft      = 'draft';
    case Dispatched = 'dispatched';
    case Received   = 'received';
    case Cancelled  = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft      => 'Draft',
            self::Dispatched => 'In Transit',
            self::Received   => 'Received',
            self::Cancelled  => 'Cancelled',
        };
    }

    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::Draft      => in_array($next, [self::Dispatched, self::Received, self::Cancelled], true),
            self::Dispatched => $next === self::Received,
            default          => false,
        };
    }
}
