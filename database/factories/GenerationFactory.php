<?php

namespace Database\Factories;

use App\Enums\CreditEntryType;
use App\Enums\FailureReason;
use App\Enums\FailureSource;
use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Generation>
 */
class GenerationFactory extends Factory
{
    /**
     * A queued generation that has not been sent to Pixelforge yet.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'user_id' => User::factory(),
            'status' => GenerationStatus::Queued,
            'prompt' => fake()->sentence(),
            'size' => GenerationSize::Square,
            'quality' => GenerationQuality::Medium,
            'reference_images' => [],
            'markup_bps' => 2500,
            'estimated_charge_nano' => 86_325_000,
        ];
    }

    /** Accepted by Pixelforge and waiting in its queue. */
    public function accepted(): static
    {
        return $this->state(fn () => [
            'provider_id' => 'gen_'.Str::random(12),
            'accepted_at' => now(),
        ])->afterMaking(function (Generation $generation): void {
            $generation->forceFill(['rates' => [
                'input_text_tokens' => '5.00',
                'input_image_tokens' => '10.00',
                'output_tokens' => '40.00',
                'reasoning_tokens' => '12.50',
            ]]);
        });
    }

    public function processing(): static
    {
        return $this->accepted()->state(fn () => [
            'status' => GenerationStatus::Processing,
        ])->afterMaking(fn (Generation $generation) => $generation->forceFill(['started_at' => now()]));
    }

    /** The job gave up while a create call had no answer; reconcile decides. */
    public function confirming(?string $code = null, ?string $message = null): static
    {
        return $this->afterMaking(fn (Generation $generation) => $generation->forceFill([
            'create_outcome_unknown' => true,
            'confirming_since' => now(),
            'last_submit_at' => now(),
            'error_code' => $code ?? FailureReason::Busy->value,
            'error_message' => $message ?? FailureReason::Busy->message(),
        ]));
    }

    /**
     * Completed and billed: the documented example usage (9 / 0 / 1100 / 640) at the
     * documented rates. Writes no ledger entry; tests that need one add it.
     */
    public function succeeded(): static
    {
        return $this->processing()->state(fn () => [
            'status' => GenerationStatus::Succeeded,
            'input_text_tokens' => 9,
            'input_image_tokens' => 0,
            'output_tokens' => 1100,
            'reasoning_tokens' => 640,
            'provider_cost_nano' => 52_045_000,
            'charge_nano' => 65_056_250,
            'image_url' => 'https://pixelforge.promptedit.dev/images/gen_example.png',
            'image_url_expires_at' => now()->addDay(),
            'completed_at' => now(),
        ]);
    }

    /** Failed by our app before Pixelforge accepted it. */
    public function failedByApp(): static
    {
        return $this->state(fn () => [
            'status' => GenerationStatus::Failed,
        ])->afterMaking(fn (Generation $generation) => $generation->forceFill([
            'failure_source' => FailureSource::App,
            'error_code' => FailureReason::Busy->value,
            'error_message' => FailureReason::Busy->message(),
            'provider_cost_nano' => 0,
            'charge_nano' => 0,
            'completed_at' => now(),
        ]));
    }

    /**
     * Its estimate is held from the owner's balance, as CreateGeneration does; with
     * `released`, the hold was already given back (a final, or app-failed, generation).
     */
    public function held(bool $released = false): static
    {
        return $this->afterCreating(function (Generation $generation) use ($released): void {
            $generation->creditEntries()->create([
                'user_id' => $generation->user_id,
                'type' => CreditEntryType::Hold,
                'amount_nano' => -$generation->estimated_charge_nano,
            ]);

            if ($released) {
                $generation->creditEntries()->create([
                    'user_id' => $generation->user_id,
                    'type' => CreditEntryType::Release,
                    'amount_nano' => $generation->estimated_charge_nano,
                ]);
            }
        });
    }
}
