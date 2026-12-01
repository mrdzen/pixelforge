<?php

namespace Tests\Feature\Generation;

use App\Enums\FailureReason;
use App\Enums\FailureSource;
use App\Enums\GenerationStatus;
use App\Models\CreditEntry;
use App\Models\Generation;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    $this->travelTo(now()->setDateTime(2026, 12, 1, 12, 0, 0));
});

/** A provider list page in the documented shape. */
function listPage(array $objects, ?string $nextCursor = null): array
{
    return ['object' => 'list', 'data' => $objects, 'has_more' => $nextCursor !== null, 'next_cursor' => $nextCursor];
}

/** An object of someone else's generation, created at the given time. */
function foreignObject(string $id, string $createdAt): array
{
    return array_merge(pixelforgeFixture('generation-succeeded'), [
        'id' => $id, 'metadata' => ['generation_id' => 'a0000000-0000-4000-8000-000000000000'], 'created_at' => $createdAt,
    ]);
}

function reconcile(): void
{
    test()->artisan('pixelforge:reconcile')->assertSuccessful();
}

/** A generation whose create call ended without an answer, made at the given time. */
function lostCreate(array $attributes = []): Generation
{
    return Generation::factory()->create(array_merge(['created_at' => now()], $attributes))
        ->forceFill(['create_outcome_unknown' => true, 'last_submit_at' => now()]);
}

it('is scheduled every minute without overlapping', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'pixelforge:reconcile'));

    expect($event?->expression)->toBe('* * * * *')
        ->and($event?->withoutOverlapping)->toBeTrue()
        ->and($event?->expiresAt)->toBe(10);
});

describe('pass 1: accepted generations', function () {
    it('completes a quiet generation from Pixelforge when no webhook came (AC-8)', function () {
        $generation = Generation::factory()->processing()->create(['provider_id' => 'gen_01JD8X4Q2W']);
        $this->travel(2)->minutes();
        Http::fake(['pixelforge.test/v1/generations/gen_01JD8X4Q2W' => Http::response(providerObject($generation, 'succeeded'))]);

        reconcile();

        expect($generation->refresh()->status)->toBe(GenerationStatus::Succeeded)
            ->and($generation->charge_nano)->toBe(EXAMPLE_CHARGE)
            ->and(CreditEntry::count())->toBe(1);
    });

    it('skips generations updated within the last 2 minutes', function () {
        Generation::factory()->processing()->create();
        $this->travel(119)->seconds();
        Http::fake();

        reconcile();

        Http::assertNothingSent();
    });

    it('touches a polled generation so it is polled at most every 2 minutes', function () {
        $generation = Generation::factory()->processing()->create(['provider_id' => 'gen_01JD8X4Q2W']);
        $this->travel(5)->minutes();
        Http::fake(['pixelforge.test/v1/generations/*' => Http::response(providerObject($generation, 'processing'))]);

        reconcile();
        reconcile();

        Http::assertSentCount(1);
        expect($generation->refresh()->updated_at->equalTo(now()))->toBeTrue();
    });

    it('fails a generation Pixelforge does not know', function () {
        Log::spy();
        $generation = Generation::factory()->processing()->create(['provider_id' => 'gen_gone']);
        $this->travel(3)->minutes();
        Http::fake(['pixelforge.test/v1/generations/gen_gone' => Http::response(['error' => ['code' => 'not_found', 'message' => 'No such generation.']], 404)]);

        reconcile();

        expect($generation->refresh()->status)->toBe(GenerationStatus::Failed)
            ->and($generation->failure_source)->toBe(FailureSource::App)
            ->and($generation->error_code)->toBe('provider_not_found')
            ->and($generation->charge_nano)->toBe(0);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message) => str_contains($message, 'does not know'))->once();
    });

    it('ends the pass on a 429 so create calls keep their budget', function () {
        Generation::factory()->count(3)->processing()->create();
        $this->travel(3)->minutes();
        Http::fake(['pixelforge.test/v1/generations/*' => Http::response(['error' => ['code' => 'rate_limit_exceeded', 'message' => 'Slow down.']], 429)]);

        reconcile();

        Http::assertSentCount(1);
    });

    it('keeps polling after other errors, and leaves the generation unfinished', function () {
        $generations = Generation::factory()->count(2)->processing()->create();
        $this->travel(3)->minutes();
        Http::fake(['pixelforge.test/v1/generations/*' => Http::response(['error' => ['code' => 'overloaded', 'message' => 'Busy.']], 503)]);

        reconcile();

        Http::assertSentCount(2);
        expect($generations[0]->refresh()->status)->toBe(GenerationStatus::Processing);
    });

    it('ends the pass when Pixelforge is unreachable', function () {
        Generation::factory()->count(3)->processing()->create();
        $this->travel(3)->minutes();
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;

            throw new ConnectionException('Connection timed out');
        });

        reconcile();

        expect($calls)->toBe(1);
    });

    it('reports a row that fails unexpectedly and keeps going with the rest', function () {
        $broken = Generation::factory()->processing()->create(['provider_id' => 'gen_broken']);
        $this->travel(1)->seconds();
        $fine = Generation::factory()->processing()->create(['provider_id' => 'gen_01JD8X4Q2W']);
        $this->travel(3)->minutes();
        Http::fake([
            // A success that cannot be billed throws inside the update.
            'pixelforge.test/v1/generations/gen_broken' => Http::response(providerObject($broken, 'succeeded', ['id' => 'gen_broken', 'usage' => null])),
            'pixelforge.test/v1/generations/gen_01JD8X4Q2W' => Http::response(providerObject($fine, 'succeeded')),
        ]);

        reconcile();

        expect($broken->refresh()->status)->toBe(GenerationStatus::Processing)
            ->and($broken->updated_at->equalTo(now()))->toBeTrue()
            ->and($fine->refresh()->status)->toBe(GenerationStatus::Succeeded);
    });
});

describe('pass 2: unknown create outcomes (AC-18)', function () {
    it('finds a lost generation in the list by our uuid and completes it', function (?string $state) {
        $generation = ($state === null ? Generation::factory() : Generation::factory()->{$state}())->create();
        $generation->forceFill(['create_outcome_unknown' => true, 'last_submit_at' => now()])->save();
        $this->travel(2)->minutes();
        Http::fake(['pixelforge.test/v1/generations*' => Http::response(listPage([providerObject($generation, 'succeeded')]))]);

        reconcile();

        $generation->refresh();
        expect($generation->status)->toBe(GenerationStatus::Succeeded)
            ->and($generation->provider_id)->toBe('gen_01JD8X4Q2W')
            ->and($generation->create_outcome_unknown)->toBeFalse()
            ->and($generation->confirming_since)->toBeNull()
            ->and($generation->failure_source)->toBeNull()
            ->and(CreditEntry::count())->toBe(1);
    })->with([
        'still queued' => [null],
        'confirming' => ['confirming'],
        'failed by our app after a timeout' => ['failedByApp'],
    ]);

    it('clears the flag after a complete scan started 60 seconds after the last create call', function () {
        $generation = tap(lostCreate())->save();
        $this->travel(60)->seconds();
        Http::fake(['pixelforge.test/v1/generations*' => Http::response(listPage([]))]);

        reconcile();

        expect($generation->refresh()->create_outcome_unknown)->toBeFalse()
            ->and($generation->status)->toBe(GenerationStatus::Queued);
    });

    it('keeps the flag when the scan starts too soon after the last create call', function () {
        $generation = tap(lostCreate())->save();
        $this->travel(59)->seconds();
        Http::fake(['pixelforge.test/v1/generations*' => Http::response(listPage([]))]);

        reconcile();

        expect($generation->refresh()->create_outcome_unknown)->toBeTrue();
    });

    it('keeps the flag when the scan fails part-way', function () {
        $generation = tap(lostCreate())->save();
        $this->travel(2)->minutes();
        Http::fake(['pixelforge.test/v1/generations*' => Http::sequence()
            ->push(listPage([foreignObject('gen_new', '2026-12-01T12:01:00Z')], 'cursor_2'))
            ->push(['error' => ['code' => 'overloaded', 'message' => 'Busy.']], 503)]);

        reconcile();

        expect($generation->refresh()->create_outcome_unknown)->toBeTrue();
    });

    it('pages back with the cursor and stops once past the oldest candidate', function () {
        $generation = tap(lostCreate())->save();
        $this->travel(10)->minutes();
        Http::fake(['pixelforge.test/v1/generations*' => Http::sequence()
            ->push(listPage([foreignObject('gen_a', '2026-12-01T12:09:00Z')], 'cursor_2'))
            ->push(listPage([providerObject($generation, 'queued'), foreignObject('gen_b', '2026-12-01T11:50:00Z')], 'cursor_3'))
            ->push(listPage([foreignObject('gen_c', '2026-12-01T11:00:00Z')]))]);

        reconcile();

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'cursor=cursor_2'));
        expect($generation->refresh()->provider_id)->toBe('gen_01JD8X4Q2W');
    });

    it('skips list items it cannot read when they are not ours', function () {
        $generation = tap(lostCreate())->save();
        $this->travel(2)->minutes();
        Http::fake(['pixelforge.test/v1/generations*' => Http::response(listPage([
            array_merge(foreignObject('gen_new', '2026-12-01T12:01:00Z'), ['status' => 'canceled']),
        ]))]);

        reconcile();

        expect($generation->refresh()->create_outcome_unknown)->toBeFalse();
    });

    it('settles nothing when one of our generations is listed in a form it cannot read', function () {
        $generation = tap(lostCreate())->save();
        $this->travel(2)->minutes();
        Http::fake(['pixelforge.test/v1/generations*' => Http::response(listPage([
            providerObject($generation, 'queued', ['status' => 'canceled']),
        ]))]);

        reconcile();

        expect($generation->refresh()->create_outcome_unknown)->toBeTrue();
    });

    it('settles nothing when the scan hits the page cap', function () {
        config(['pixelforge.reconcile.max_scan_pages' => 2]);
        $generation = tap(lostCreate())->save();
        $this->travel(2)->minutes();
        Http::fake(['pixelforge.test/v1/generations*' => Http::response(listPage([foreignObject('gen_new', '2026-12-01T12:01:00Z')], 'more'))]);

        reconcile();

        Http::assertSentCount(2);
        expect($generation->refresh()->create_outcome_unknown)->toBeTrue();
    });

    it('keeps the flag when a create call is recorded while the scan runs', function () {
        $generation = tap(lostCreate())->save();
        $this->travel(2)->minutes();
        Http::fake(['pixelforge.test/v1/generations*' => function () use ($generation) {
            // A retry of the job makes a new create call before the scan settles anything.
            Generation::query()->whereKey($generation->id)->update(['last_submit_at' => now()]);

            return Http::response(listPage([]));
        }]);

        reconcile();

        expect($generation->refresh()->create_outcome_unknown)->toBeTrue();
    });

    it('fails a confirming generation with its stored reason once a complete scan does not find it', function () {
        $generation = Generation::factory()->confirming('content_policy_violation', 'Pixelforge rejected this prompt. You were not charged.')->create();
        $this->travel(2)->minutes();
        Http::fake(['pixelforge.test/v1/generations*' => Http::response(listPage([]))]);

        reconcile();

        $generation->refresh();
        expect($generation->status)->toBe(GenerationStatus::Failed)
            ->and($generation->failure_source)->toBe(FailureSource::App)
            ->and($generation->error_code)->toBe('content_policy_violation')
            ->and($generation->error_message)->toBe('Pixelforge rejected this prompt. You were not charged.')
            ->and($generation->charge_nano)->toBe(0)
            ->and($generation->create_outcome_unknown)->toBeFalse();
    });

    it('keeps a generation confirming while scans fail, with a critical log after 15 minutes', function () {
        Log::spy();
        $generation = Generation::factory()->confirming()->create();
        Http::fake(['pixelforge.test/v1/generations*' => Http::response(['error' => ['code' => 'overloaded', 'message' => 'Busy.']], 503)]);

        $this->travel(15)->minutes();
        reconcile();
        Log::shouldNotHaveReceived('critical');

        $this->travel(1)->seconds();
        reconcile();

        expect($generation->refresh()->status)->toBe(GenerationStatus::Queued)
            ->and($generation->isConfirming())->toBeTrue();
        Log::shouldHaveReceived('critical')->withArgs(fn (string $message) => str_contains($message, 'confirming'))->once();
    });

    it('makes no list call when no create outcome is unknown', function () {
        Generation::factory()->accepted()->create();
        Http::fake();

        reconcile();

        Http::assertNothingSent();
    });
});

describe('pass 3: lost submissions', function () {
    it('fails a queued generation whose job was lost, when every create call was answered', function () {
        $generation = Generation::factory()->create();
        $this->travel(301)->seconds();
        Http::fake();

        reconcile();

        expect($generation->refresh()->status)->toBe(GenerationStatus::Failed)
            ->and($generation->error_message)->toBe(FailureReason::Busy->message())
            ->and($generation->charge_nano)->toBe(0);
    });

    it('makes it confirming instead when a create call is unaccounted for', function () {
        $generation = tap(lostCreate())->save();
        $this->travel(301)->seconds();
        Http::fake(['pixelforge.test/v1/generations*' => Http::response(['error' => ['code' => 'overloaded', 'message' => 'Busy.']], 503)]);

        reconcile();

        expect($generation->refresh()->status)->toBe(GenerationStatus::Queued)
            ->and($generation->isConfirming())->toBeTrue()
            ->and($generation->create_outcome_unknown)->toBeTrue()
            ->and($generation->error_message)->toBe(FailureReason::Busy->message());
    });

    it('leaves a generation still within its job\'s retry window alone', function () {
        $generation = Generation::factory()->create();
        $this->travel(300)->seconds();
        Http::fake();

        reconcile();

        expect($generation->refresh()->status)->toBe(GenerationStatus::Queued);
    });
});
