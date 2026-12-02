<?php

namespace App\Actions\Credit;

use App\Enums\CreditEntryType;
use App\Models\Generation;

/**
 * Give back the estimate held for a generation that reached a final state. The one
 * shared step used by every final transition; call it inside the transaction that
 * holds the generation's row lock.
 *
 * Inserts a release only if the generation has a hold and no release yet. Its amount
 * is read from the hold row, never recomputed, so hold + release is always zero. A
 * generation our app failed and Pixelforge later completed keeps its single earlier
 * release; the hold is not re-created.
 */
class ReleaseHold
{
    public function handle(Generation $generation): void
    {
        $hold = $generation->openHold();

        if ($hold === null) {
            return;
        }

        $generation->creditEntries()->create([
            'user_id' => $hold->user_id,
            'type' => CreditEntryType::Release,
            'amount_nano' => -$hold->amount_nano,
        ]);
    }
}
