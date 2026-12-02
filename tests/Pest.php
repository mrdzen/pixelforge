<?php

use App\Models\Generation;
use App\Services\Pixelforge\Data\Pricing;
use App\Services\Pixelforge\PricingCache;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/*
| Feature tests run against a fresh database. The starter kit's own tests are
| PHPUnit classes that declare their traits themselves; Pest runs them as is.
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

// Tests that may talk to Pixelforge use a fake host and may never reach the network.
pest()->beforeEach(function () {
    config([
        'services.pixelforge.base_url' => 'https://pixelforge.test/v1',
        'services.pixelforge.api_key' => 'pf_test_key',
    ]);

    Http::preventStrayRequests();
})->in('Feature/Pixelforge', 'Feature/Generation', 'Feature/Webhook');

/**
 * A decoded Pixelforge fixture from tests/Fixtures/pixelforge (the API's documented examples).
 *
 * @return array<mixed>
 */
function pixelforgeFixture(string $name): array
{
    return json_decode(
        (string) file_get_contents(__DIR__."/Fixtures/pixelforge/{$name}.json"),
        true,
        flags: JSON_THROW_ON_ERROR,
    );
}

/** The scheduled event that runs the given artisan command, if any. */
function scheduledEvent(string $command): ?Event
{
    return collect(app(Schedule::class)->events())
        ->first(fn (Event $event) => str_contains((string) $event->command, $command));
}

/** Store the documented pricing as the current cached copy, as the refresh command would. */
function cachePixelforgePricing(): void
{
    app(PricingCache::class)->put(Pricing::fromArray(pixelforgeFixture('pricing')));
}

// The documented example usage (9 / 0 / 1100 / 640) at the documented rates:
// 45,000 + 0 + 44,000,000 + 8,000,000 nanodollars, and that plus the 25% markup.
const EXAMPLE_PROVIDER_COST = 52_045_000;
const EXAMPLE_CHARGE = 65_056_250;

// The worst case for a 40-character square medium prompt with no reference images:
// the factory's estimated_charge_nano, and the hold CreateGeneration places for it.
const EXAMPLE_ESTIMATE = 86_325_000;

/**
 * The Pixelforge object for one of our generations in the given status: the documented
 * succeeded example, carrying our uuid, with the fields of other statuses blanked.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function providerObject(Generation $generation, string $status = 'queued', array $overrides = []): array
{
    $object = array_merge(pixelforgeFixture('generation-succeeded'), [
        'id' => 'gen_01JD8X4Q2W',
        'status' => $status,
        'metadata' => ['generation_id' => $generation->uuid],
        'started_at' => in_array($status, ['processing', 'succeeded', 'failed'], true) ? '2026-12-01T12:00:01Z' : null,
    ]);

    if ($status !== 'succeeded') {
        $object = array_merge($object, ['usage' => null, 'image_url' => null, 'image_url_expires_at' => null, 'completed_at' => null]);
    } else {
        $object = array_merge($object, ['completed_at' => '2026-12-01T12:00:30Z', 'image_url_expires_at' => '2026-12-02T12:00:30Z']);
    }

    if ($status === 'failed') {
        $object['completed_at'] = '2026-12-01T12:00:20Z';
        $object['error'] = ['code' => 'generation_failed', 'message' => 'The model could not produce an image for this prompt. You were not charged.'];
    }

    return array_merge($object, $overrides);
}
