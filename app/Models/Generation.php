<?php

namespace App\Models;

use App\Enums\CreditEntryType;
use App\Enums\FailureSource;
use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\GenerationStatus;
use App\Services\Pixelforge\Data\NewGeneration;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Database\Factories\GenerationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One image generation and everything needed to bill it exactly.
 * Money columns are integer nanodollars.
 *
 * @property int $id
 * @property string $uuid
 * @property int $user_id
 * @property string|null $provider_id
 * @property GenerationStatus $status
 * @property string $prompt
 * @property GenerationSize $size
 * @property GenerationQuality $quality
 * @property list<string> $reference_images
 * @property int $markup_bps
 * @property int $estimated_charge_nano
 * @property array<string, mixed>|null $rates
 * @property int|null $input_text_tokens
 * @property int|null $input_image_tokens
 * @property int|null $output_tokens
 * @property int|null $reasoning_tokens
 * @property int|null $provider_cost_nano
 * @property int|null $charge_nano
 * @property string|null $image_url
 * @property CarbonImmutable|null $image_url_expires_at
 * @property FailureSource|null $failure_source
 * @property string|null $error_code
 * @property string|null $error_message
 * @property int $submit_errors
 * @property bool $create_outcome_unknown
 * @property CarbonImmutable|null $confirming_since
 * @property CarbonImmutable|null $last_submit_at
 * @property CarbonImmutable|null $accepted_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Fillable(['uuid', 'user_id', 'status', 'prompt', 'size', 'quality', 'reference_images', 'markup_bps', 'estimated_charge_nano'])]
class Generation extends Model
{
    /** @use HasFactory<GenerationFactory> */
    use HasFactory;

    protected $attributes = [
        'submit_errors' => 0,
        'create_outcome_unknown' => false,
    ];

    protected function casts(): array
    {
        return [
            'status' => GenerationStatus::class,
            'size' => GenerationSize::class,
            'quality' => GenerationQuality::class,
            'reference_images' => 'array',
            'rates' => 'array',
            'failure_source' => FailureSource::class,
            'markup_bps' => 'integer',
            'estimated_charge_nano' => 'integer',
            'provider_cost_nano' => 'integer',
            'charge_nano' => 'integer',
            'submit_errors' => 'integer',
            'create_outcome_unknown' => 'boolean',
            'image_url_expires_at' => 'datetime',
            'confirming_since' => 'datetime',
            'last_submit_at' => 'datetime',
            'accepted_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<CreditEntry, $this> */
    public function creditEntries(): HasMany
    {
        return $this->hasMany(CreditEntry::class);
    }

    /** The hold on this generation's estimate, or null if it never had one or it was released. */
    public function openHold(): ?CreditEntry
    {
        if ($this->creditEntries()->where('type', CreditEntryType::Release)->exists()) {
            return null;
        }

        return $this->creditEntries()->where('type', CreditEntryType::Hold)->first();
    }

    /**
     * Not yet succeeded or failed — including confirming generations.
     *
     * @param  Builder<self>  $query
     */
    public function scopeUnfinished(Builder $query): void
    {
        $query->whereIn('status', [GenerationStatus::Queued, GenerationStatus::Processing]);
    }

    /**
     * Accepted by Pixelforge and still running: these occupy the account's slots.
     *
     * @param  Builder<self>  $query
     */
    public function scopeInFlightAtProvider(Builder $query): void
    {
        $query->unfinished()->whereNotNull('provider_id');
    }

    /**
     * Queued, not accepted by Pixelforge, and not confirming: still to be sent. A
     * confirming generation is never sent again.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWaitingToSubmit(Builder $query): void
    {
        $query->where('status', GenerationStatus::Queued)->whereNull('provider_id')->whereNull('confirming_since');
    }

    /** Every Pixelforge slot of the account is taken by one of our accepted, unfinished generations. */
    public static function providerSlotsAreFull(): bool
    {
        return self::query()->inFlightAtProvider()->count() >= (int) config('pixelforge.submit.provider_slots');
    }

    public function isConfirming(): bool
    {
        return $this->confirming_since !== null;
    }

    public function estimatedCharge(): Money
    {
        return Money::ofNano($this->estimated_charge_nano);
    }

    /** What the user was charged: set once the generation is final, zero when it failed. */
    public function charge(): ?Money
    {
        return $this->charge_nano === null ? null : Money::ofNano($this->charge_nano);
    }

    /** The create request, built only from stored columns so every retry sends the same body. */
    public function toNewGeneration(): NewGeneration
    {
        return new NewGeneration($this->uuid, $this->prompt, $this->size, $this->quality, $this->reference_images);
    }
}
