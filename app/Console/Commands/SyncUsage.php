<?php

namespace App\Console\Commands;

use App\Models\ProviderUsageDay;
use App\Services\Pixelforge\Data\UsageDay;
use App\Services\Pixelforge\Exceptions\InvalidProviderData;
use App\Services\Pixelforge\Exceptions\PixelforgeException;
use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('pixelforge:sync-usage')]
#[Description('Copy GET /v1/usage for the configured window of UTC days into provider_usage_days')]
class SyncUsage extends Command
{
    public function handle(PixelforgeClient $client): int
    {
        // Taken before the call, in whole seconds as the column stores it: a generation
        // that completes while the call is in flight (or in the same second) may be
        // missing from the answer, and the report then calls its day "awaiting sync".
        $syncedAt = now()->startOfSecond();
        $days = (int) config('pixelforge.usage.sync_days');

        try {
            $usage = $client->usage(
                $syncedAt->subDays($days - 1)->toDateString(),
                $syncedAt->toDateString(),
            );
        } catch (InvalidProviderData $e) {
            Log::critical('Pixelforge usage could not be read; previous copy kept.', ['error' => $e->getMessage()]);
            $this->error('Usage rejected: '.$e->getMessage());

            return self::FAILURE;
        } catch (PixelforgeException $e) {
            Log::warning('Pixelforge usage sync failed; previous copy kept.', ['error' => $e->getMessage()]);
            $this->error('Usage sync failed: '.$e->getMessage());

            return self::FAILURE;
        }

        ProviderUsageDay::query()->upsert(
            array_map(fn (UsageDay $day) => ProviderUsageDay::rowFrom($day, $syncedAt), $usage),
            ['date'],
        );

        $this->info('Usage synced: '.count($usage).' days.');

        return self::SUCCESS;
    }
}
