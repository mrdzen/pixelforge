<?php

use App\Services\Pixelforge\Data\Pricing;
use App\Services\Pixelforge\PricingCache;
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
})->in('Feature/Pixelforge', 'Feature/Generation');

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

/** Store the documented pricing as the current cached copy, as the refresh command would. */
function cachePixelforgePricing(): void
{
    app(PricingCache::class)->put(Pricing::fromArray(pixelforgeFixture('pricing')));
}
