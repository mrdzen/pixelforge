<?php

namespace App\Models;

use App\Services\Pixelforge\Data\UsageDay;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Pixelforge's own usage for one UTC day (GET /v1/usage), as of `synced_at`.
 * A cache of the provider's numbers for the admin report; written only by
 * pixelforge:sync-usage.
 *
 * @property string $date
 * @property int $generations
 * @property int $input_text_tokens
 * @property int $input_image_tokens
 * @property int $output_tokens
 * @property int $reasoning_tokens
 * @property int $cost_nano
 * @property CarbonImmutable $synced_at
 */
class ProviderUsageDay extends Model
{
    protected $primaryKey = 'date';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'generations' => 'integer',
            'input_text_tokens' => 'integer',
            'input_image_tokens' => 'integer',
            'output_tokens' => 'integer',
            'reasoning_tokens' => 'integer',
            'cost_nano' => 'integer',
            'synced_at' => 'immutable_datetime',
        ];
    }

    /**
     * The row for one provider usage day, ready for an upsert.
     *
     * @return array<string, int|string|CarbonImmutable>
     */
    public static function rowFrom(UsageDay $day, CarbonImmutable $syncedAt): array
    {
        return [
            'date' => $day->date,
            'generations' => $day->generations,
            'input_text_tokens' => $day->tokens->inputText,
            'input_image_tokens' => $day->tokens->inputImage,
            'output_tokens' => $day->tokens->output,
            'reasoning_tokens' => $day->tokens->reasoning,
            'cost_nano' => $day->cost->nano,
            'synced_at' => $syncedAt,
        ];
    }

    public function cost(): Money
    {
        return Money::ofNano($this->cost_nano);
    }

    public function totalTokens(): int
    {
        return $this->input_text_tokens + $this->input_image_tokens + $this->output_tokens + $this->reasoning_tokens;
    }

    /** Pixelforge recorded anything at all on this day. */
    public function hasActivity(): bool
    {
        return $this->generations > 0 || $this->cost_nano > 0 || $this->totalTokens() > 0;
    }
}
