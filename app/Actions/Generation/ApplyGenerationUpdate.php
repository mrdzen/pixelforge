<?php

namespace App\Actions\Generation;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Services\Pixelforge\Data\ProviderGeneration;
use App\Services\Pixelforge\Data\Rates;
use App\Services\Pixelforge\Exceptions\InvalidProviderData;
use App\Services\Pixelforge\PricingCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The one writer of provider state. The create response, webhooks, and polling each
 * hand it a full provider generation object; it locks the row and only ever moves the
 * generation forward.
 *
 * Phase 2 covers acceptance (`queued` / `processing`). Final provider states and the
 * override of an app failure arrive in Phase 3 with cost computation.
 */
class ApplyGenerationUpdate
{
    public function __construct(private readonly PricingCache $pricing) {}

    public function handle(Generation $generation, ProviderGeneration $object): void
    {
        DB::transaction(function () use ($generation, $object): void {
            $row = Generation::query()->lockForUpdate()->findOrFail($generation->id);

            if (! $this->belongsTo($row, $object)) {
                return;
            }

            if ($row->status->isFinal()) {
                return;
            }

            $this->accept($row, $object);

            if ($object->status === GenerationStatus::Processing && $row->status === GenerationStatus::Queued) {
                $row->status = GenerationStatus::Processing;
                $row->started_at = $object->startedAt ?? now();
            }

            $row->save();
        });
    }

    /**
     * A provider object is ours only if it carries our uuid and, once we know the
     * provider id, the same id. Anything else would mean a second provider generation
     * for one of ours.
     */
    private function belongsTo(Generation $row, ProviderGeneration $object): bool
    {
        if ($object->generationUuid() !== $row->uuid) {
            Log::critical('Pixelforge object does not carry this generation\'s uuid.', [
                'generation_id' => $row->id, 'provider_id' => $object->id, 'metadata' => $object->metadata,
            ]);

            return false;
        }

        if ($row->provider_id !== null && $row->provider_id !== $object->id) {
            Log::critical('Second Pixelforge generation for one of ours.', [
                'generation_id' => $row->id, 'known_provider_id' => $row->provider_id, 'provider_id' => $object->id,
            ]);

            return false;
        }

        return true;
    }

    /**
     * Record that Pixelforge holds this generation. Every applied provider object also
     * settles an unknown create outcome and ends confirming, dropping the kept reason.
     */
    private function accept(Generation $row, ProviderGeneration $object): void
    {
        if ($row->provider_id === null) {
            $row->provider_id = $object->id;
            $row->accepted_at = now();
        }

        if ($row->rates === null && $object->rates !== null) {
            $row->rates = $object->rates;
            $this->warnIfRatesDrifted($row, $object->rates);
        }

        $row->create_outcome_unknown = false;

        if ($row->isConfirming()) {
            $row->confirming_since = null;
            $row->error_code = null;
            $row->error_message = null;
        }
    }

    /**
     * The estimate was made at our cached rates; Pixelforge fixes the generation's own
     * rates at creation. If they differ, the charge may exceed the estimate.
     *
     * @param  array<mixed>  $rates
     */
    private function warnIfRatesDrifted(Generation $row, array $rates): void
    {
        try {
            $accepted = Rates::fromArray($rates);
        } catch (InvalidProviderData $e) {
            Log::critical('Pixelforge accepted a generation at rates we cannot bill exactly.', [
                'generation_id' => $row->id, 'rates' => $rates, 'error' => $e->getMessage(),
            ]);

            return;
        }

        $cached = $this->pricing->current()?->rates;

        if ($cached !== null && $cached != $accepted) {
            Log::warning('Pixelforge rates at acceptance differ from the cached rates; the charge may exceed the estimate.', [
                'generation_id' => $row->id, 'rates' => $rates,
            ]);
        }
    }
}
