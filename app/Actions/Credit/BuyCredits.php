<?php

namespace App\Actions\Credit;

use App\Enums\CreditEntryType;
use App\Models\CreditEntry;
use App\Models\User;
use App\Support\Money;
use Illuminate\Validation\ValidationException;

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
    /**
     * @return Money the pack size, added now or by this user's earlier request with this id
     *
     * @throws ValidationException on `purchase_id` when the id belongs to another entry
     *                             (another user's purchase), so nothing was added
     */
    public function handle(User $user, string $purchaseId): Money
    {
        $pack = Money::parseUsd((string) config('pixelforge.credits.pack_usd'));

        // insertOrIgnore skips the model's creating hook; the sign CHECK constraint still applies.
        $inserted = CreditEntry::query()->insertOrIgnore([
            'user_id' => $user->id,
            'type' => CreditEntryType::Purchase->value,
            'amount_nano' => $pack->nano,
            'idempotency_key' => $purchaseId,
            'created_at' => now(),
        ]);

        // The key is unique across the whole ledger: a skipped insert is a repeat only
        // when the existing entry is this user's purchase.
        if ($inserted === 0 && ! $user->creditEntries()
            ->where('idempotency_key', $purchaseId)
            ->where('type', CreditEntryType::Purchase)
            ->exists()) {
            throw ValidationException::withMessages([
                'purchase_id' => 'This purchase could not be completed. Please try again.',
            ]);
        }

        return $pack;
    }
}
