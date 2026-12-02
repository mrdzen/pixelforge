<?php

namespace App\Actions\Credit;

use App\Enums\CreditEntryType;
use App\Models\CreditEntry;
use App\Models\User;
use App\Support\Money;

/**
 * Add one credit pack (pixelforge.credits.pack_usd) to the user's balance. There
 * are no real payments: the press itself is the purchase.
 *
 * Idempotent per purchase id: the page sends the same id until a purchase succeeds,
 * so a double click or a resent request inserts nothing the second time. A repeat
 * is "zero rows inserted", never a caught unique violation (which on Postgres would
 * abort a surrounding transaction).
 */
class BuyCredits
{
    /** @return Money the pack size, added now or by the earlier request with this id */
    public function handle(User $user, string $purchaseId): Money
    {
        $pack = Money::parseUsd((string) config('pixelforge.credits.pack_usd'));

        // insertOrIgnore skips the model's creating hook; the sign CHECK constraint still applies.
        CreditEntry::query()->insertOrIgnore([
            'user_id' => $user->id,
            'type' => CreditEntryType::Purchase->value,
            'amount_nano' => $pack->nano,
            'idempotency_key' => $purchaseId,
            'created_at' => now(),
        ]);

        return $pack;
    }
}
