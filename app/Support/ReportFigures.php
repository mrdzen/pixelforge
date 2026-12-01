<?php

namespace App\Support;

/**
 * Generations, credit spend, and provider cost for one cell of the admin report —
 * a user's day, a day's total, or the grand total. Profit is derived.
 */
final readonly class ReportFigures
{
    public function __construct(
        public int $generations,
        public Money $spend,
        public Money $providerCost,
    ) {}

    public static function zero(): self
    {
        return new self(0, Money::zero(), Money::zero());
    }

    public function plus(self $other): self
    {
        return new self(
            $this->generations + $other->generations,
            $this->spend->plus($other->spend),
            $this->providerCost->plus($other->providerCost),
        );
    }

    /**
     * @return array{generations: int, spend: array{formatted: string, exact: string}, providerCost: array{formatted: string, exact: string}, profit: array{formatted: string, exact: string}}
     */
    public function toArray(): array
    {
        return [
            'generations' => $this->generations,
            'spend' => $this->spend->toExactAmount(),
            'providerCost' => $this->providerCost->toExactAmount(),
            'profit' => $this->spend->minus($this->providerCost)->toExactAmount(),
        ];
    }
}
