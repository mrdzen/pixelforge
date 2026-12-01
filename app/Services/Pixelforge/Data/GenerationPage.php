<?php

namespace App\Services\Pixelforge\Data;

/**
 * One page of GET /v1/generations, newest first. Items that cannot be read are kept
 * apart, with our uuid when their metadata carries one, so a caller can tell whether
 * an unreadable item could be one of its own generations.
 */
final readonly class GenerationPage
{
    /**
     * @param  list<ProviderGeneration>  $generations
     * @param  list<array{generationUuid: string|null, error: string}>  $unreadable
     */
    public function __construct(
        public array $generations,
        public bool $hasMore,
        public ?string $nextCursor,
        public array $unreadable = [],
    ) {}
}
