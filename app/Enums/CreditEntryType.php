<?php

namespace App\Enums;

enum CreditEntryType: string
{
    case Purchase = 'purchase';
    case Hold = 'hold';
    case Release = 'release';
    case Charge = 'charge';
    case Adjustment = 'adjustment';

    /**
     * The sign each type must carry: purchases and releases add to the balance,
     * holds and charges take from it, an adjustment may go either way but is never zero.
     */
    public function allowsAmount(int $amountNano): bool
    {
        return match ($this) {
            self::Purchase, self::Release => $amountNano > 0,
            self::Hold, self::Charge => $amountNano < 0,
            self::Adjustment => $amountNano !== 0,
        };
    }
}
