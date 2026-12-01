<?php

namespace App\Actions\Generation;

use App\Enums\FailureSource;
use App\Enums\GenerationStatus;
use App\Models\Generation;
use Illuminate\Support\Facades\DB;

/**
 * Mark a generation failed by our app: free, with a user-facing message.
 * Does nothing if the generation is already final.
 */
class FailGeneration
{
    public function handle(Generation $generation, string $code, string $message): void
    {
        DB::transaction(function () use ($generation, $code, $message): void {
            $row = Generation::query()->lockForUpdate()->findOrFail($generation->id);

            if ($row->status->isFinal()) {
                return;
            }

            $row->forceFill([
                'status' => GenerationStatus::Failed,
                'failure_source' => FailureSource::App,
                'error_code' => $code,
                'error_message' => $message,
                'provider_cost_nano' => 0,
                'charge_nano' => 0,
                'completed_at' => now(),
            ])->save();

            // Phase 7: release the hold here.
        });
    }
}
