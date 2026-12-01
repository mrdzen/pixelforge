<?php

namespace App\Actions\Generation;

use App\Enums\FailureReason;
use App\Models\Generation;
use Illuminate\Support\Facades\DB;

/**
 * The only way the submission job (and reconcile) ends an unaccepted generation.
 *
 * Decides from the row as it is now, re-read under its lock: a generation that is
 * final, already has a provider_id (a webhook won the race), or is already
 * confirming is left alone. Otherwise it fails at once when every create call got
 * a definite answer, and is kept `queued` as confirming — hold kept, reason stored —
 * when one may have created it at Pixelforge. Reconcile pass 2 settles those.
 */
class GiveUpGeneration
{
    public function __construct(private readonly FailGeneration $fail) {}

    public function handle(Generation $generation, FailureReason $reason, ?string $code = null): void
    {
        DB::transaction(function () use ($generation, $reason, $code): void {
            $row = Generation::query()->lockForUpdate()->findOrFail($generation->id);

            if ($row->status->isFinal() || $row->provider_id !== null || $row->isConfirming()) {
                return;
            }

            if (! $row->create_outcome_unknown) {
                $this->fail->handle($row, $code ?? $reason->value, $reason->message());

                return;
            }

            $row->forceFill([
                'confirming_since' => now(),
                'error_code' => $code ?? $reason->value,
                'error_message' => $reason->message(),
            ])->save();
        });
    }
}
