<?php

namespace App\Services\Pixelforge\Data;

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;

/**
 * A create request. Built only from the stored generation row, so a retry —
 * even after a deploy — sends the same body under the same Idempotency-Key.
 */
final readonly class NewGeneration
{
    /**
     * @param  string  $generationUuid  our generation's uuid: Idempotency-Key and metadata.generation_id
     * @param  list<string>  $referenceImages
     */
    public function __construct(
        public string $generationUuid,
        public string $prompt,
        public GenerationSize $size,
        public GenerationQuality $quality,
        public array $referenceImages,
    ) {}

    /**
     * The request body, with a fixed key order.
     *
     * @return array{prompt: string, size: string, quality: string, reference_images: list<string>, metadata: array{generation_id: string}}
     */
    public function toBody(): array
    {
        return [
            'prompt' => $this->prompt,
            'size' => $this->size->value,
            'quality' => $this->quality->value,
            'reference_images' => $this->referenceImages,
            'metadata' => ['generation_id' => $this->generationUuid],
        ];
    }
}
