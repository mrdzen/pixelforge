<?php

namespace App\Support;

use App\Models\Generation;

/**
 * The shared Pixelforge queue as one page render sees it. Each figure is read at most
 * once per render, and only when a card needs it.
 */
final class GenerationQueue
{
    private ?bool $slotsFull = null;

    /** @var array<int, int>|null ids of generations still waiting to be sent */
    private ?array $waitingIds = null;

    public function slotsAreFull(): bool
    {
        return $this->slotsFull ??= Generation::providerSlotsAreFull();
    }

    /**
     * Generations of all users still waiting to be sent, with a smaller id.
     * Approximate: retry pauses differ per job, so slots are not handed out strictly in order.
     */
    public function aheadOf(Generation $generation): int
    {
        $this->waitingIds ??= Generation::query()->waitingToSubmit()->toBase()->pluck('id')->all();

        return count(array_filter($this->waitingIds, fn (int $id) => $id < $generation->id));
    }
}
