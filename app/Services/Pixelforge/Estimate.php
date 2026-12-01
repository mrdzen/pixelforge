<?php

namespace App\Services\Pixelforge;

use App\Support\Money;

/**
 * The user charge range for a generation before it runs: `max` is what is shown
 * as "up to", stored, and (Phase 7) held; `min` is the "usually from" line.
 */
final readonly class Estimate
{
    public function __construct(
        public Money $max,
        public Money $min,
    ) {}
}
