<?php

namespace App\Services\Pixelforge;

use App\Services\Pixelforge\Data\Pricing;
use App\Services\Pixelforge\Exceptions\InvalidProviderData;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Our copy of Pixelforge's pricing table. Written by `pixelforge:refresh-pricing`;
 * web requests only read it and never call Pixelforge.
 */
class PricingCache
{
    public function put(Pricing $pricing): void
    {
        Cache::forever($this->key(), [
            'fetched_at' => now()->getTimestamp(),
            'pricing' => $pricing->source,
        ]);
    }

    /**
     * The cached table, or null when there is none or it is too old to quote prices from.
     * A copy dated in the future (clock skew between hosts) is not trusted either.
     */
    public function current(): ?Pricing
    {
        $entry = Cache::get($this->key());

        if (! is_array($entry) || ! is_int($entry['fetched_at'] ?? null) || ! is_array($entry['pricing'] ?? null)) {
            return null;
        }

        $age = now()->getTimestamp() - $entry['fetched_at'];

        if ($age < 0 || $age > (int) config('pixelforge.pricing.max_age_seconds')) {
            return null;
        }

        try {
            return Pricing::fromArray($entry['pricing']);
        } catch (InvalidProviderData $e) {
            Log::critical('Cached Pixelforge pricing cannot be read.', ['error' => $e->getMessage()]);

            return null;
        }
    }

    private function key(): string
    {
        return (string) config('pixelforge.pricing.cache_key');
    }
}
