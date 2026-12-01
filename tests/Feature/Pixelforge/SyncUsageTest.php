<?php

namespace Tests\Feature\Pixelforge;

use App\Models\ProviderUsageDay;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 12:00:00'));
});

/** @return array<string, mixed> */
function usageEntry(string $date, int $generations, string $cost): array
{
    return [
        'date' => $date, 'generations' => $generations,
        'input_text_tokens' => 9 * $generations, 'input_image_tokens' => 0,
        'output_tokens' => 1100 * $generations, 'reasoning_tokens' => 640 * $generations,
        'cost_usd' => $cost,
    ];
}

/** @param  list<array<string, mixed>>  $days */
function usageResponse(array $days): array
{
    return ['object' => 'usage', 'start_date' => '2026-09-02', 'end_date' => '2026-12-02', 'data' => $days];
}

it('asks for the last 92 UTC days and stores each day with its exact cost', function () {
    Http::fake(['pixelforge.test/v1/usage*' => Http::response(usageResponse([
        usageEntry('2026-12-01', 3, '0.163327500'),
        usageEntry('2026-12-02', 0, '0.000000000'),
    ]))]);

    $this->artisan('pixelforge:sync-usage')->assertSuccessful();

    Http::assertSent(fn (Request $request) => $request['start_date'] === '2026-09-02' && $request['end_date'] === '2026-12-02');

    $day = ProviderUsageDay::query()->findOrFail('2026-12-01');
    expect($day->generations)->toBe(3)
        ->and($day->cost_nano)->toBe(163_327_500)
        ->and($day->input_text_tokens)->toBe(27)
        ->and($day->output_tokens)->toBe(3300)
        ->and($day->reasoning_tokens)->toBe(1920)
        ->and($day->totalTokens())->toBe(5247)
        ->and($day->synced_at->toDateTimeString())->toBe('2026-12-02 12:00:00')
        ->and(ProviderUsageDay::query()->count())->toBe(2);
});

it('updates days it already has instead of adding rows', function () {
    Http::fake(['pixelforge.test/v1/usage*' => Http::sequence()
        ->push(usageResponse([usageEntry('2026-12-02', 1, '0.052045000')]))
        ->push(usageResponse([usageEntry('2026-12-02', 2, '0.104090000')]))]);

    $this->artisan('pixelforge:sync-usage')->assertSuccessful();
    $this->travel(10)->minutes();
    $this->artisan('pixelforge:sync-usage')->assertSuccessful();

    $day = ProviderUsageDay::query()->sole();
    expect($day->generations)->toBe(2)
        ->and($day->cost_nano)->toBe(104_090_000)
        ->and($day->synced_at->toDateTimeString())->toBe('2026-12-02 12:10:00');
});

it('keeps the previous copy when Pixelforge fails', function (bool $noAnswer) {
    $sequence = Http::sequence()->push(usageResponse([usageEntry('2026-12-02', 1, '0.052045000')]));
    $noAnswer
        ? $sequence->pushFailedConnection()
        : $sequence->push(['error' => ['code' => 'overloaded', 'message' => 'Busy']], 503);
    Http::fake(['pixelforge.test/v1/usage*' => $sequence]);

    $this->artisan('pixelforge:sync-usage')->assertSuccessful();
    $this->travel(10)->minutes();
    $this->artisan('pixelforge:sync-usage')->assertFailed();

    $day = ProviderUsageDay::query()->sole();
    expect($day->cost_nano)->toBe(52_045_000)
        ->and($day->synced_at->toDateTimeString())->toBe('2026-12-02 12:00:00');
})->with([
    'overloaded' => [false],
    'no answer' => [true],
]);

it('stores nothing from a response it cannot read, and logs it as critical', function () {
    Log::spy();
    Http::fake(['pixelforge.test/v1/usage*' => Http::response(usageResponse([
        usageEntry('2026-12-01', 1, '0.052045000'),
        usageEntry('2026-12-02', 1, '0.05204500001'),
    ]))]);

    $this->artisan('pixelforge:sync-usage')->assertFailed();

    expect(ProviderUsageDay::query()->count())->toBe(0);
    Log::shouldHaveReceived('critical')->once();
});

it('stores nothing when Pixelforge lists a day twice, and logs it as critical', function () {
    Log::spy();
    Http::fake(['pixelforge.test/v1/usage*' => Http::response(usageResponse([
        usageEntry('2026-12-02', 1, '0.052045000'),
        usageEntry('2026-12-02', 2, '0.104090000'),
    ]))]);

    $this->artisan('pixelforge:sync-usage')->assertFailed();

    expect(ProviderUsageDay::query()->count())->toBe(0);
    Log::shouldHaveReceived('critical')->once();
});

it('leaves the days it has untouched when Pixelforge answers with none', function () {
    Http::fake(['pixelforge.test/v1/usage*' => Http::sequence()
        ->push(usageResponse([usageEntry('2026-12-02', 1, '0.052045000')]))
        ->push(usageResponse([]))]);

    $this->artisan('pixelforge:sync-usage')->assertSuccessful();
    $this->travel(10)->minutes();
    $this->artisan('pixelforge:sync-usage')->assertSuccessful();

    $day = ProviderUsageDay::query()->sole();
    expect($day->cost_nano)->toBe(52_045_000)
        ->and($day->synced_at->toDateTimeString())->toBe('2026-12-02 12:00:00');
});

it('records the sync time in whole seconds, taken before the call', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 12:00:00.700'));
    Http::fake(['pixelforge.test/v1/usage*' => Http::response(usageResponse([usageEntry('2026-12-02', 1, '0.052045000')]))]);

    $this->artisan('pixelforge:sync-usage')->assertSuccessful();

    expect(ProviderUsageDay::query()->sole()->synced_at->format('H:i:s.u'))->toBe('12:00:00.000000');
});

it('is scheduled every ten minutes, with an overlap lock that expires after 2 minutes', function () {
    $event = scheduledEvent('pixelforge:sync-usage');

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('*/10 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(2);
});
