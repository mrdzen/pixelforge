<?php

namespace App\Services\Pixelforge\Data;

/**
 * One page of GET /v1/generations, newest first.
 */
final readonly class GenerationPage
{
    /**
     * @param  list<ProviderGeneration>  $generations
     */
    public function __construct(
        public array $generations,
        public bool $hasMore,
        public ?string $nextCursor,
    ) {}
}
