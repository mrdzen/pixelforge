<?php

namespace Database\Factories;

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
    public function confirming(string $code = 'pixelforge_busy', string $message = 'Pixelforge is busy right now. Please try again. You were not charged.'): static
    {
        return $this->afterMaking(fn (Generation $generation) => $generation->forceFill([
            'create_outcome_unknown' => true,
            'confirming_since' => now(),
            'last_submit_at' => now(),
            'error_code' => $code,
            'error_message' => $message,
        ]));
    }

    /** Failed by our app before Pixelforge accepted it. */
    public function failedByApp(): static
    {
        return $this->state(fn () => [
            'status' => GenerationStatus::Failed,
        ])->afterMaking(fn (Generation $generation) => $generation->forceFill([
            'failure_source' => FailureSource::App,
            'error_code' => 'pixelforge_busy',
            'error_message' => 'Pixelforge is busy right now. Please try again. You were not charged.',
            'provider_cost_nano' => 0,
            'charge_nano' => 0,
            'completed_at' => now(),
        ]));
    }
}
