<?php

namespace Tests\Feature\Generation;

use App\Actions\Generation\ApplyGenerationUpdate;
use App\Enums\FailureSource;
use App\Enums\GenerationStatus;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Services\Pixelforge\Data\ProviderGeneration;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

const BUSY = 'Pixelforge is busy right now. Please try again. You were not charged.';
const CREATE_URL = 'pixelforge.test/v1/generations';

beforeEach(function () {
    $this->travelTo(now()->setDateTime(2026, 12, 1, 12, 0, 0));
    cachePixelforgePricing();
});

function pendingGeneration(array $attributes = []): Generation
{
    return Generation::factory()->create($attributes);
}

/** Run the job once, as a worker would, with its queue interactions faked. */
function runSubmit(Generation $generation, int $attempts = 1): SubmitGeneration
{
    $job = (new SubmitGeneration($generation->id))->withFakeQueueInteractions();
    $job->job->attempts = $attempts;
    app()->call([$job, 'handle']);

    return $job;
}

/** @return array<string, mixed> the provider object for this generation in the given status */
function providerObject(Generation $generation, string $status = 'queued'): array
{
    return array_merge(pixelforgeFixture('generation-succeeded'), [
        'id' => 'gen_01JD8X4Q2W',
        'status' => $status,
        'metadata' => ['generation_id' => $generation->uuid],
        'usage' => null, 'image_url' => null, 'image_url_expires_at' => null,
        'started_at' => $status === 'processing' ? '2026-12-01T12:00:01Z' : null,
        'completed_at' => null,
    ]);
}

function providerError(string $code, int $status, ?int $retryAfter = null)
{
    return Http::response(
        ['error' => ['type' => 'error', 'code' => $code, 'message' => 'Nope.']],
        $status,
        $retryAfter === null ? [] : ['Retry-After' => (string) $retryAfter],
    );
}

function expectFailedBusy(Generation $generation): void
{
    $generation->refresh();

    expect($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->failure_source)->toBe(FailureSource::App)
        ->and($generation->error_code)->toBe('pixelforge_busy')
        ->and($generation->error_message)->toBe(BUSY)
        ->and($generation->provider_cost_nano)->toBe(0)
        ->and($generation->charge_nano)->toBe(0)
        ->and($generation->completed_at)->not->toBeNull();
}

function expectConfirming(Generation $generation, string $code, string $message): void
{
    $generation->refresh();

    expect($generation->status)->toBe(GenerationStatus::Queued)
        ->and($generation->create_outcome_unknown)->toBeTrue()
        ->and($generation->confirming_since)->not->toBeNull()
        ->and($generation->error_code)->toBe($code)
        ->and($generation->error_message)->toBe($message)
        ->and($generation->charge_nano)->toBeNull();
}

describe('acceptance', function () {
    it('records the provider id and rates when Pixelforge accepts the generation', function () {
        $generation = pendingGeneration();
        Http::fake([CREATE_URL => Http::response(providerObject($generation), 202)]);

        $job = runSubmit($generation);

        $job->assertNotReleased();
        $generation->refresh();
        expect($generation->status)->toBe(GenerationStatus::Queued)
            ->and($generation->provider_id)->toBe('gen_01JD8X4Q2W')
            ->and($generation->rates)->toBe(pixelforgeFixture('pricing')['rates'])
            ->and($generation->accepted_at)->not->toBeNull()
            ->and($generation->create_outcome_unknown)->toBeFalse()
            ->and($generation->last_submit_at)->not->toBeNull();
    });

    it('sends the stored request with the generation uuid as idempotency key', function () {
        $generation = pendingGeneration([
            'prompt' => 'A fox', 'size' => '1536x1024', 'quality' => 'high',
            'reference_images' => ['https://example.com/a.png'],
        ]);
        Http::fake([CREATE_URL => Http::response(providerObject($generation), 202)]);

        runSubmit($generation);

        Http::assertSent(fn (Request $request) => $request->header('Idempotency-Key') === [$generation->uuid]
            && $request->data() === [
                'prompt' => 'A fox',
                'size' => '1536x1024',
                'quality' => 'high',
                'reference_images' => ['https://example.com/a.png'],
                'metadata' => ['generation_id' => $generation->uuid],
            ]);
    });

    it('moves to processing when Pixelforge has already started it', function () {
        $generation = pendingGeneration();
        Http::fake([CREATE_URL => Http::response(providerObject($generation, 'processing'), 202)]);

        runSubmit($generation);

        $generation->refresh();
        expect($generation->status)->toBe(GenerationStatus::Processing)
            ->and($generation->started_at?->toIso8601String())->toBe('2026-12-01T12:00:01+00:00');
    });

    it('reuses the same idempotency key and body when retried', function () {
        $generation = pendingGeneration();
        Http::fake([CREATE_URL => Http::sequence()
            ->push(['error' => ['type' => 'e', 'code' => 'overloaded', 'message' => 'Busy']], 503, ['Retry-After' => '2'])
            ->push(providerObject($generation), 202)]);

        runSubmit($generation)->assertReleased(2);
        $this->travel(2)->seconds();
        runSubmit($generation)->assertNotReleased();

        $sent = Http::recorded()->map(fn (array $pair) => [$pair[0]->header('Idempotency-Key'), $pair[0]->body()]);
        expect($sent)->toHaveCount(2)
            ->and($sent[0])->toBe($sent[1])
            ->and($generation->refresh()->provider_id)->toBe('gen_01JD8X4Q2W');
    });

    it('marks the outcome unknown in the database before the HTTP call is made', function () {
        $generation = pendingGeneration();
        $flagDuringCall = null;
        Http::fake([CREATE_URL => function () use ($generation, &$flagDuringCall) {
            $flagDuringCall = Generation::find($generation->id)?->create_outcome_unknown;

            return Http::response(providerObject($generation), 202);
        }]);

        runSubmit($generation);

        expect($flagDuringCall)->toBeTrue()
            ->and($generation->refresh()->create_outcome_unknown)->toBeFalse();
    });

    it('does not apply a provider object that carries another uuid', function () {
        Log::spy();
        $generation = pendingGeneration();
        Http::fake([CREATE_URL => Http::response(providerObject(pendingGeneration()), 202)]);

        runSubmit($generation);

        expect($generation->refresh()->provider_id)->toBeNull()
            ->and($generation->create_outcome_unknown)->toBeTrue();
        Log::shouldHaveReceived('critical')->withArgs(fn (string $message) => str_contains($message, 'uuid'))->once();
    });

    it('warns when the accepted rates differ from the cached rates', function () {
        Log::spy();
        $generation = pendingGeneration();
        $object = providerObject($generation);
        $object['rates']['output_tokens'] = '45.00';
        Http::fake([CREATE_URL => Http::response($object, 202)]);

        runSubmit($generation);

        expect($generation->refresh()->rates['output_tokens'])->toBe('45.00');
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'rates'))->once();
    });
});

describe('waiting for capacity (AC-11)', function () {
    it('waits in our queue without calling Pixelforge while all provider slots are ours', function () {
        Generation::factory()->count(2)->accepted()->create();
        Generation::factory()->processing()->create();
        $generation = pendingGeneration();
        Http::fake();

        runSubmit($generation)->assertReleased(5);

        Http::assertNothingSent();
        expect($generation->refresh()->status)->toBe(GenerationStatus::Queued)
            ->and($generation->create_outcome_unknown)->toBeFalse();
    });

    it('ignores finished and unaccepted generations when counting slots', function () {
        Generation::factory()->count(2)->accepted()->create();
        Generation::factory()->failedByApp()->create(['provider_id' => 'gen_old']);
        Generation::factory()->count(3)->create();
        $generation = pendingGeneration();
        Http::fake([CREATE_URL => Http::response(providerObject($generation), 202)]);

        runSubmit($generation);

        expect($generation->refresh()->provider_id)->toBe('gen_01JD8X4Q2W');
    });

    it('fails with the busy message once the deadline has passed, without calling Pixelforge', function () {
        $generation = pendingGeneration();
        Http::fake();
        $this->travel(180)->seconds();

        runSubmit($generation)->assertNotReleased();

        Http::assertNothingSent();
        expectFailedBusy($generation);
    });

    it('fails at once when a slot wait would end after the deadline', function () {
        Generation::factory()->count(3)->accepted()->create();
        $generation = pendingGeneration();
        $this->travel(176)->seconds();

        runSubmit($generation)->assertNotReleased();

        expectFailedBusy($generation);
    });

    it('pauses on concurrency_limit_exceeded without counting it as an error, growing the pause', function (int $attempts, int $pause) {
        $generation = pendingGeneration();
        Http::fake([CREATE_URL => providerError('concurrency_limit_exceeded', 429, 5)]);

        runSubmit($generation, $attempts)->assertReleased($pause);

        $generation->refresh();
        expect($generation->submit_errors)->toBe(0)
            ->and($generation->create_outcome_unknown)->toBeFalse()
            ->and($generation->status)->toBe(GenerationStatus::Queued);
    })->with([
        'first attempt' => [1, 5],
        'second attempt' => [2, 10],
        'fourth attempt' => [4, 40],
        'capped' => [10, 60],
    ]);
});

describe('transient errors (AC-11)', function () {
    it('retries and fails with the busy message on the 4th transient error, after exactly 4 calls', function (int $status, string $code, int $retryAfter, array $pauses) {
        $generation = pendingGeneration();
        Http::fake([CREATE_URL => providerError($code, $status, $retryAfter)]);

        foreach ($pauses as $pause) {
            runSubmit($generation)->assertReleased($pause);
            expect($generation->refresh()->status)->toBe(GenerationStatus::Queued);
            $this->travel($pause)->seconds();
        }

        runSubmit($generation)->assertNotReleased();

        Http::assertSentCount(4);
        expect($generation->refresh()->submit_errors)->toBe(4);
        expectFailedBusy($generation);
    })->with([
        '503 overloaded' => [503, 'overloaded', 2, [2, 5, 10]],
        '429 rate limit' => [429, 'rate_limit_exceeded', 7, [7, 7, 10]],
    ]);

    it('fails at once when Retry-After reaches past the deadline', function () {
        $generation = pendingGeneration();
        Http::fake([CREATE_URL => providerError('overloaded', 503, 30)]);
        $this->travel(160)->seconds();

        runSubmit($generation)->assertNotReleased();

        expectFailedBusy($generation);
    });

    it('puts the flag back after a 503 on a first call', function () {
        $generation = pendingGeneration();
        Http::fake([CREATE_URL => providerError('overloaded', 503, 2)]);

        runSubmit($generation);

        expect($generation->refresh()->create_outcome_unknown)->toBeFalse()
            ->and($generation->submit_errors)->toBe(1);
    });

    it('leaves the flag set after a call with no answer', function () {
        $generation = pendingGeneration();
        Http::fake([CREATE_URL => Http::failedConnection()]);

        runSubmit($generation)->assertReleased(2);

        expect($generation->refresh()->create_outcome_unknown)->toBeTrue()
            ->and($generation->submit_errors)->toBe(1);
    });

    it('leaves the flag set after a 503 that follows an unanswered call', function () {
        $generation = pendingGeneration();
        Http::fake([CREATE_URL => Http::sequence()->pushFailedConnection()->push(['error' => ['code' => 'overloaded', 'message' => 'Busy']], 503)]);

        runSubmit($generation);
        $this->travel(2)->seconds();
        runSubmit($generation);

        expect($generation->refresh()->create_outcome_unknown)->toBeTrue();
    });

    it('treats an unexplained 5xx as possibly created', function () {
        $generation = pendingGeneration();
        Http::fake([CREATE_URL => Http::response('<html>Bad gateway</html>', 502)]);

        runSubmit($generation)->assertReleased(2);

        expect($generation->refresh()->create_outcome_unknown)->toBeTrue()
            ->and($generation->submit_errors)->toBe(1);
    });

    it('treats an unreadable 2xx as possibly created, and logs it as critical', function () {
        Log::spy();
        $generation = pendingGeneration();
        Http::fake([CREATE_URL => Http::response(['id' => 'gen_x'], 202)]);

        runSubmit($generation)->assertReleased(2);

        expect($generation->refresh()->create_outcome_unknown)->toBeTrue()
            ->and($generation->provider_id)->toBeNull();
        Log::shouldHaveReceived('critical')->once();
    });
});

describe('giving up', function () {
    it('fails at once on a permanent error when no earlier call is unanswered', function (string $code, int $status, string $message) {
        $generation = pendingGeneration();
        Http::fake([CREATE_URL => providerError($code, $status)]);

        runSubmit($generation)->assertNotReleased();

        $generation->refresh();
        expect($generation->status)->toBe(GenerationStatus::Failed)
            ->and($generation->failure_source)->toBe(FailureSource::App)
            ->and($generation->error_code)->toBe($code)
            ->and($generation->error_message)->toBe($message)
            ->and($generation->charge_nano)->toBe(0)
            ->and($generation->create_outcome_unknown)->toBeFalse();
    })->with([
        'content policy' => ['content_policy_violation', 400, 'Pixelforge rejected this prompt. You were not charged.'],
        'daily limit' => ['daily_limit_exceeded', 429, "Today's generation limit is used up. Try again tomorrow. You were not charged."],
        'validation failed' => ['validation_failed', 422, 'Something went wrong on our side. You were not charged.'],
        'invalid api key' => ['invalid_api_key', 401, 'Something went wrong on our side. You were not charged.'],
    ]);

    it('keeps the generation confirming on a permanent error after an unanswered call', function () {
        $generation = pendingGeneration();
        Http::fake([CREATE_URL => Http::sequence()->pushFailedConnection()->push(['error' => ['code' => 'content_policy_violation', 'message' => 'No']], 400)]);

        runSubmit($generation);
        $this->travel(2)->seconds();
        runSubmit($generation)->assertNotReleased();

        expectConfirming($generation, 'content_policy_violation', 'Pixelforge rejected this prompt. You were not charged.');
    });

    it('keeps the generation confirming at the deadline after an unanswered call', function () {
        $generation = pendingGeneration();
        Http::fake([CREATE_URL => Http::failedConnection()]);

        runSubmit($generation);
        $this->travel(180)->seconds();
        runSubmit($generation)->assertNotReleased();

        Http::assertSentCount(1);
        expectConfirming($generation, 'pixelforge_busy', BUSY);
    });

    it('keeps the generation confirming on the 4th error when one call was unanswered', function () {
        $generation = pendingGeneration();
        Http::fake([CREATE_URL => Http::sequence()
            ->pushFailedConnection()
            ->push(['error' => ['code' => 'overloaded', 'message' => 'Busy']], 503)
            ->push(['error' => ['code' => 'overloaded', 'message' => 'Busy']], 503)
            ->push(['error' => ['code' => 'overloaded', 'message' => 'Busy']], 503)]);

        foreach ([2, 5, 10] as $pause) {
            runSubmit($generation)->assertReleased($pause);
            $this->travel($pause)->seconds();
        }
        runSubmit($generation)->assertNotReleased();

        expectConfirming($generation, 'pixelforge_busy', BUSY);
    });

    it('keeps the flag and leaves the generation confirming on 409 idempotency_key_reused', function () {
        Log::spy();
        $generation = pendingGeneration();
        Http::fake([CREATE_URL => providerError('idempotency_key_reused', 409)]);

        runSubmit($generation)->assertNotReleased();

        expectConfirming($generation, 'idempotency_key_reused', 'Something went wrong on our side. You were not charged.');
        Log::shouldHaveReceived('critical')->once();
    });

    it('makes no HTTP call for a confirming generation', function () {
        $generation = Generation::factory()->confirming()->create();
        Http::fake();

        runSubmit($generation)->assertNotReleased();

        Http::assertNothingSent();
        expect($generation->refresh()->status)->toBe(GenerationStatus::Queued);
    });

    it('makes no HTTP call for an accepted or finished generation', function (string $state) {
        $generation = Generation::factory()->{$state}()->create();
        Http::fake();

        runSubmit($generation);

        Http::assertNothingSent();
    })->with(['accepted', 'processing', 'failedByApp']);

    it('leaves a generation that a webhook accepted mid-call alone after a rejection', function () {
        $generation = pendingGeneration();
        Http::fake([CREATE_URL => function () use ($generation) {
            app(ApplyGenerationUpdate::class)->handle(
                $generation,
                ProviderGeneration::fromArray(providerObject($generation, 'processing')),
            );

            return providerError('content_policy_violation', 400);
        }]);

        runSubmit($generation)->assertNotReleased();

        $generation->refresh();
        expect($generation->status)->toBe(GenerationStatus::Processing)
            ->and($generation->provider_id)->toBe('gen_01JD8X4Q2W')
            ->and($generation->create_outcome_unknown)->toBeFalse()
            ->and($generation->error_message)->toBeNull()
            ->and($generation->charge_nano)->toBeNull();
    });

    it('gives up as busy when the job fails for good', function () {
        $generation = pendingGeneration();

        (new SubmitGeneration($generation->id))->failed(new RuntimeException('Worker died.'));

        expectFailedBusy($generation);
    });

    it('applying a provider object ends confirming and drops the kept reason', function () {
        $generation = Generation::factory()->confirming()->create();

        app(ApplyGenerationUpdate::class)->handle($generation, ProviderGeneration::fromArray(providerObject($generation)));

        $generation->refresh();
        expect($generation->provider_id)->toBe('gen_01JD8X4Q2W')
            ->and($generation->create_outcome_unknown)->toBeFalse()
            ->and($generation->confirming_since)->toBeNull()
            ->and($generation->error_code)->toBeNull()
            ->and($generation->error_message)->toBeNull();
    });
});
