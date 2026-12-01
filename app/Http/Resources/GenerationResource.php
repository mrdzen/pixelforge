<?php

namespace App\Http\Resources;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Support\GenerationQueue;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One history card. No provider ids, rates, token counts, provider cost, or markup
 * reach the browser.
 *
 * @property Generation $resource
 */
class GenerationResource extends JsonResource
{
    /**
     * The queue is shared by every card of one page, so its figures are read once per
     * render; that is why the list is built with `new` in the paginator's `through()`
     * instead of `collection()`, whose factory passes only the model.
     */
    public function __construct(Generation $generation, private readonly GenerationQueue $queue)
    {
        parent::__construct($generation);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $generation = $this->resource;
        $imageExpired = $this->imageExpired();

        return [
            'id' => $generation->uuid,
            'status' => $generation->status->value,
            'statusDetail' => $this->statusDetail(),
            'prompt' => $generation->prompt,
            'size' => $generation->size->value,
            'quality' => $generation->quality->value,
            'referenceImages' => $generation->reference_images,
            'estimatedCost' => $generation->estimatedCharge()->toAmount(roundUp: true),
            'actualCost' => $this->actualCost()?->toAmount(roundUp: true),
            'imageUrl' => $generation->status === GenerationStatus::Succeeded && ! $imageExpired
                ? $this->safeImageUrl()
                : null,
            'imageExpired' => $imageExpired,
            // A confirming generation keeps its give-up reason, but it has not failed.
            'errorMessage' => $generation->status === GenerationStatus::Failed ? $generation->error_message : null,
            'createdAt' => $generation->created_at->toIso8601String(),
            'completedAt' => $generation->completed_at?->toIso8601String(),
        ];
    }

    /** Why a queued generation is waiting; the first matching rule wins. */
    private function statusDetail(): ?string
    {
        $generation = $this->resource;

        if ($generation->status !== GenerationStatus::Queued) {
            return null;
        }

        if ($generation->provider_id !== null) {
            return __('Queued at Pixelforge');
        }

        if ($generation->isConfirming()) {
            return __('Confirming with Pixelforge…');
        }

        if ($generation->submit_errors > 0) {
            return __('Pixelforge is busy — retrying');
        }

        if ($this->queue->slotsAreFull()) {
            $ahead = $this->queue->aheadOf($generation);

            return $ahead === 0
                ? __('Waiting for a free slot')
                : __('Waiting for a free slot — about :count ahead of you', ['count' => $ahead]);
        }

        return __('Sending to Pixelforge…');
    }

    /**
     * Null until final. A failed generation costs nothing; a succeeded one shows its
     * charge, and a missing charge stays visible as null instead of a made-up "$0".
     */
    private function actualCost(): ?Money
    {
        return match ($this->resource->status) {
            GenerationStatus::Failed => Money::zero(),
            GenerationStatus::Succeeded => $this->resource->charge(),
            default => null,
        };
    }

    /** Only an https URL reaches `src` / `href`, so a provider value can never be a `javascript:` link. */
    private function safeImageUrl(): ?string
    {
        $url = $this->resource->image_url;

        return $url !== null && str_starts_with(strtolower($url), 'https://') ? $url : null;
    }

    private function imageExpired(): bool
    {
        $generation = $this->resource;

        return $generation->status === GenerationStatus::Succeeded
            && $generation->image_url !== null
            && $generation->image_url_expires_at?->isPast() === true;
    }
}
