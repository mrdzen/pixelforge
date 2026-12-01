<?php

namespace App\Services\Pixelforge\Data;

use App\Services\Pixelforge\Exceptions\InvalidProviderData;
use App\Support\Money;

/**
 * One UTC day of GET /v1/usage for the API key that made the call.
 */
final readonly class UsageDay
{
    public function __construct(
        public string $date,
        public int $generations,
        public TokenUsage $tokens,
        public Money $cost,
    ) {}

    /**
     * @param  array<mixed>  $day
     */
    public static function fromArray(array $day): self
    {
        $date = ProviderFields::string($day, 'date', 'Usage day');

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            throw new InvalidProviderData("Usage day [{$date}] is not a YYYY-MM-DD date.");
        }

        $context = "Usage day [{$date}]";
        $cost = ProviderFields::string($day, 'cost_usd', $context);

        return new self(
            $date,
            ProviderFields::nonNegativeInt($day, 'generations', $context),
            TokenUsage::fromCounts($day, $context),
            ProviderFields::money(fn () => Money::parseUsd($cost)),
        );
    }
}
