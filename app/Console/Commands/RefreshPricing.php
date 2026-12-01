<?php

namespace App\Console\Commands;

use App\Services\Pixelforge\Exceptions\InvalidProviderData;
use App\Services\Pixelforge\Exceptions\PixelforgeException;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PricingCache;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('pixelforge:refresh-pricing')]
#[Description('Fetch GET /v1/pricing and store it as the pricing copy web requests read')]
class RefreshPricing extends Command
{
    public function handle(PixelforgeClient $client, PricingCache $cache): int
    {
        try {
            $pricing = $client->pricing();
        } catch (InvalidProviderData $e) {
            // Not stored: the previous copy ages out and submissions stop with
            // "price unavailable" rather than run at rates we cannot bill exactly.
            Log::critical('Pixelforge pricing rejected; previous copy kept.', ['error' => $e->getMessage()]);
            $this->error('Pricing rejected: '.$e->getMessage());

            return self::FAILURE;
        } catch (PixelforgeException $e) {
            Log::warning('Pixelforge pricing refresh failed; previous copy kept.', ['error' => $e->getMessage()]);
            $this->error('Pricing refresh failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $cache->put($pricing);
        $this->info('Pricing refreshed.');

        return self::SUCCESS;
    }
}
