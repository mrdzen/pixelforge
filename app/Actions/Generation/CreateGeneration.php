<?php

namespace App\Actions\Generation;

use App\Enums\CreditEntryType;
use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\GenerationStatus;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Models\User;
use App\Services\Pixelforge\PricingCache;
use App\Services\Pixelforge\PricingCalculator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Store a queued generation with its worst-case estimate, hold that estimate from
 * the user's balance, and queue its submission. Checked under a lock on the user row,
 * so two quick submits cannot both pass the per-user cap or spend the same credits.
 */
class CreateGeneration
{
    public function __construct(
        private readonly PricingCache $pricing,
        private readonly PricingCalculator $calculator,
    ) {}

    /**
     * @param  list<string>  $referenceImages
     *
     * @throws ValidationException on `prompt` when pricing is unavailable, the user is at the cap,
     *                             or the available balance is below the estimate
     */
    public function handle(User $user, string $prompt, GenerationSize $size, GenerationQuality $quality, array $referenceImages): Generation
    {
        return DB::transaction(function () use ($user, $prompt, $size, $quality, $referenceImages): Generation {
            User::query()->lockForUpdate()->findOrFail($user->id);

            $pricing = $this->pricing->current()
                ?? throw ValidationException::withMessages(['prompt' => 'Prices are unavailable right now. Please try again shortly.']);

            $limit = (int) config('pixelforge.user_active_limit');

            if ($user->generations()->unfinished()->count() >= $limit) {
                throw ValidationException::withMessages([
                    'prompt' => "You have {$limit} generations in progress — wait for one to finish.",
                ]);
            }

            $markupBps = (int) config('pixelforge.markup_bps');

            $estimate = $this->calculator->estimate(
                $pricing, mb_strlen($prompt), $size, $quality, count($referenceImages), $markupBps,
            );

            if ($user->availableBalance()->lessThan($estimate->max)) {
                throw ValidationException::withMessages([
                    'prompt' => "Not enough credits — this needs up to {$estimate->max->formatRoundedUp()}.",
                ]);
            }

            $generation = $user->generations()->create([
                'uuid' => (string) Str::uuid(),
                'status' => GenerationStatus::Queued,
                'prompt' => $prompt,
                'size' => $size,
                'quality' => $quality,
                'reference_images' => $referenceImages,
                'markup_bps' => $markupBps,
                'estimated_charge_nano' => $estimate->max->nano,
            ]);

            // Reserve the worst case until the generation is final (ReleaseHold).
            $generation->creditEntries()->create([
                'user_id' => $user->id,
                'type' => CreditEntryType::Hold,
                'amount_nano' => $estimate->max->negate()->nano,
            ]);

            SubmitGeneration::dispatch($generation->id)->afterCommit();

            return $generation;
        });
    }
}
