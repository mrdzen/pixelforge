<?php

namespace App\Actions\Generation;

use App\Actions\Credit\ReleaseHold;
use App\Enums\CreditEntryType;
use App\Enums\FailureSource;
use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Services\Pixelforge\Data\ProviderGeneration;
use App\Services\Pixelforge\Data\Rates;
use App\Services\Pixelforge\Data\TokenUsage;
use App\Services\Pixelforge\Exceptions\InvalidProviderData;
use App\Services\Pixelforge\PricingCache;
use App\Services\Pixelforge\PricingCalculator;
use App\Support\Bill;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The one writer of provider state. The create response, webhooks, and polling each
 * hand it a full provider generation object; it locks the row and only ever moves the
 * generation forward (see the transition table in the spec's Generation Lifecycle).
 *
 * A succeeded object whose usage or rates cannot be billed exactly throws
 * InvalidProviderData after logging a critical error: nothing is written, the
 * generation stays unfinished, and the webhook is retried / reconcile keeps polling.
 */
class ApplyGenerationUpdate
{
    /** Used when Pixelforge reports a failure without a message. */
    public const string PROVIDER_FAILURE_MESSAGE = 'Pixelforge could not generate this image. You were not charged.';

    public function __construct(
        private readonly PricingCache $pricing,
        private readonly PricingCalculator $calculator,
        private readonly ReleaseHold $releaseHold,
    ) {}

    public function handle(Generation $generation, ProviderGeneration $object): void
    {
        DB::transaction(function () use ($generation, $object): void {
            $row = Generation::query()->lockForUpdate()->findOrFail($generation->id);

            if (! $this->belongsTo($row, $object)) {
                return;
            }

            if ($row->status === GenerationStatus::Succeeded) {
                $this->checkRepeatedSuccess($row, $object);

                return;
            }

            if ($row->status === GenerationStatus::Failed && $row->failure_source !== FailureSource::App) {
                return;
            }

            // Bill first: if this throws, nothing below has been written.
            $bill = $object->status === GenerationStatus::Succeeded ? $this->bill($row, $object) : null;

            if ($row->status === GenerationStatus::Failed) {
                $this->clearAppFailure($row);
            }

            $this->accept($row, $object);

            if ($bill !== null) {
                $this->markSucceeded($row, $object, $bill);
            } elseif ($object->status === GenerationStatus::Processing) {
                $this->markProcessing($row, $object);
            } elseif ($object->status === GenerationStatus::Failed) {
                $this->markFailed($row, $object);
            }

            $row->save();

            if ($bill !== null && ! $bill->charge->isZero()) {
                $this->warnIfNotCovered($row, $bill->charge);

                $row->creditEntries()->create([
                    'user_id' => $row->user_id,
                    'type' => CreditEntryType::Charge,
                    'amount_nano' => $bill->charge->negate()->nano,
                ]);
            }

            if ($row->status->isFinal()) {
                $this->releaseHold->handle($row);
            }
        });
    }

    /**
     * A charge is posted even when no open hold covers it (the spec accepts this: an
     * app failure released the hold, or rates rose after the estimate). The user's
     * balance can then go below zero, so leave a trace for whoever investigates it.
     */
    private function warnIfNotCovered(Generation $row, Money $charge): void
    {
        $hold = $row->openHold();
        $held = $hold === null ? null : Money::ofNano(-$hold->amount_nano);

        if ($held !== null && ! $held->lessThan($charge)) {
            return;
        }

        Log::warning($held === null ? 'Charge posted without an open hold.' : 'Charge exceeds its hold.', [
            'generation_id' => $row->id,
            'user_id' => $row->user_id,
            'charge' => $charge->exact(),
            'hold' => $held?->exact(),
        ]);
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
     * Exact cost from the object's own usage and rates (fixed by Pixelforge at creation).
     *
     * @throws InvalidProviderData
     */
    private function bill(Generation $row, ProviderGeneration $object): Bill
    {
        try {
            $usage = TokenUsage::fromArray($object->usage ?? throw new InvalidProviderData('Succeeded generation has no usage.'));
            $rates = Rates::fromArray($object->rates ?? $row->rates ?? throw new InvalidProviderData('Succeeded generation has no rates.'));
        } catch (InvalidProviderData $e) {
            Log::critical('Pixelforge reported a success we cannot bill exactly; the generation stays unfinished.', [
                'generation_id' => $row->id, 'provider_id' => $object->id, 'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        $cost = $this->calculator->providerCost($usage, $rates);

        return new Bill($usage, $cost, $this->calculator->charge($cost, $row->markup_bps));
    }

    /** Our app gave up too early: Pixelforge's later word wins. */
    private function clearAppFailure(Generation $row): void
    {
        $row->status = GenerationStatus::Queued;
        $row->failure_source = null;
        $row->error_code = null;
        $row->error_message = null;
        $row->provider_cost_nano = null;
        $row->charge_nano = null;
        $row->completed_at = null;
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

    private function markProcessing(Generation $row, ProviderGeneration $object): void
    {
        if ($row->status === GenerationStatus::Queued) {
            $row->status = GenerationStatus::Processing;
            $row->started_at = $object->startedAt ?? now();
        }
    }

    private function markSucceeded(Generation $row, ProviderGeneration $object, Bill $bill): void
    {
        $row->status = GenerationStatus::Succeeded;
        $row->input_text_tokens = $bill->usage->inputText;
        $row->input_image_tokens = $bill->usage->inputImage;
        $row->output_tokens = $bill->usage->output;
        $row->reasoning_tokens = $bill->usage->reasoning;
        $row->provider_cost_nano = $bill->cost->nano;
        $row->charge_nano = $bill->charge->nano;
        $row->image_url = $object->imageUrl;
        $row->image_url_expires_at = $object->imageUrlExpiresAt;
        $row->started_at ??= $object->startedAt;
        $row->completed_at = $object->completedAt ?? now();
    }

    private function markFailed(Generation $row, ProviderGeneration $object): void
    {
        $row->status = GenerationStatus::Failed;
        $row->failure_source = FailureSource::Provider;
        // error_code is a short string column; error_message is text.
        $row->error_code = Str::limit($object->errorCode ?? 'generation_failed', 250, '');
        $row->error_message = $object->errorMessage ?? self::PROVIDER_FAILURE_MESSAGE;
        $row->provider_cost_nano = 0;
        $row->charge_nano = 0;
        $row->started_at ??= $object->startedAt;
        $row->completed_at = $object->completedAt ?? now();
    }

    /** Pixelforge reporting two different bills for one generation is logged, never applied. */
    private function checkRepeatedSuccess(Generation $row, ProviderGeneration $object): void
    {
        if ($object->status !== GenerationStatus::Succeeded) {
            return;
        }

        $stored = [$row->input_text_tokens, $row->input_image_tokens, $row->output_tokens, $row->reasoning_tokens];
        $reported = array_map(fn (string $field) => $object->usage[$field] ?? null, TokenUsage::FIELDS);

        if ($stored !== $reported) {
            Log::critical('Pixelforge reported a different usage for a generation that already succeeded.', [
                'generation_id' => $row->id, 'stored' => $stored, 'reported' => $reported,
            ]);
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
