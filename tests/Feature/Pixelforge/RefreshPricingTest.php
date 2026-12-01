<?php

namespace Tests\Feature\Pixelforge;

use App\Services\Pixelforge\PricingCache;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    $this->travelTo(now()->setDateTime(2026, 12, 1, 12, 0, 0));
});

it('stores the provider pricing response', function () {
    Http::fake(['pixelforge.test/v1/pricing' => Http::response(pixelforgeFixture('pricing'))]);

    $this->artisan('pixelforge:refresh-pricing')->assertSuccessful();

    expect(app(PricingCache::class)->current()?->source)->toBe(pixelforgeFixture('pricing'));
});

it('keeps the previous copy when Pixelforge fails', function (bool $noAnswer) {
    $sequence = Http::sequence()->push(pixelforgeFixture('pricing'));
    $noAnswer
        ? $sequence->pushFailedConnection()
        : $sequence->push(['error' => ['code' => 'overloaded', 'message' => 'Busy']], 503);
    Http::fake(['pixelforge.test/v1/pricing' => $sequence]);

    $this->artisan('pixelforge:refresh-pricing')->assertSuccessful();
    $this->travel(1)->minutes();
    $this->artisan('pixelforge:refresh-pricing')->assertFailed();

    expect(app(PricingCache::class)->current()?->rates->outputNano)->toBe(40_000);
})->with([
    'overloaded' => [false],
    'no answer' => [true],
]);

it('does not store a pricing response with a 4-decimal rate, and logs it as critical', function () {
    Log::spy();
    $pricing = pixelforgeFixture('pricing');
    $pricing['rates']['output_tokens'] = '40.0001';
    Http::fake(['pixelforge.test/v1/pricing' => Http::response($pricing)]);

    $this->artisan('pixelforge:refresh-pricing')->assertFailed();

    expect(app(PricingCache::class)->current())->toBeNull();
    Log::shouldHaveReceived('critical')->once();
});

it('treats a copy older than 10 minutes as missing', function () {
    Http::fake(['pixelforge.test/v1/pricing' => Http::response(pixelforgeFixture('pricing'))]);
    $this->artisan('pixelforge:refresh-pricing')->assertSuccessful();

    $this->travel(10)->minutes();
    expect(app(PricingCache::class)->current())->not->toBeNull();

    $this->travel(1)->seconds();
    expect(app(PricingCache::class)->current())->toBeNull();
});

it('does not trust a copy dated in the future', function () {
    Http::fake(['pixelforge.test/v1/pricing' => Http::response(pixelforgeFixture('pricing'))]);
    $this->artisan('pixelforge:refresh-pricing')->assertSuccessful();

    $this->travel(-1)->minutes();

    expect(app(PricingCache::class)->current())->toBeNull();
});

it('has no pricing before the first refresh', function () {
    expect(app(PricingCache::class)->current())->toBeNull();
});

it('is scheduled every five minutes, with an overlap lock that expires after 2 minutes', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, 'pixelforge:refresh-pricing'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('*/5 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(2);
});
