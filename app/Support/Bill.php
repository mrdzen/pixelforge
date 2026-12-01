<?php

namespace App\Support;

use App\Services\Pixelforge\Data\TokenUsage;

/**
 * What one succeeded generation costs: the provider's usage, Pixelforge's cost for it,
 * and the user's charge (cost plus markup).
 */
final readonly class Bill
{
    public function __construct(
        public TokenUsage $usage,
        public Money $cost,
        public Money $charge,
    ) {}
}
