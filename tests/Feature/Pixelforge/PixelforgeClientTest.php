<?php

namespace Tests\Feature\Pixelforge;

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\GenerationStatus;
use App\Services\Pixelforge\Data\NewGeneration;
use App\Services\Pixelforge\Exceptions\InvalidProviderData;
use App\Services\Pixelforge\Exceptions\PixelforgeRequestFailed;
use App\Services\Pixelforge\Exceptions\PixelforgeUnreachable;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PixelforgeErrorCode;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const UUID = '9b2f7c1e-3d4a-4f6b-8c9d-0e1f2a3b4c5d';

function client(): PixelforgeClient
{
    return app(PixelforgeClient::class);
}

function newGeneration(): NewGeneration
{
    return new NewGeneration(UUID, 'A lighthouse at dawn', GenerationSize::Landscape, GenerationQuality::High, ['https://example.com/a.png']);
}

function queuedObject(): array
{
    return array_merge(pixelforgeFixture('generation-succeeded'), [
        'status' => 'queued', 'usage' => null, 'image_url' => null,
        'image_url_expires_at' => null, 'started_at' => null, 'completed_at' => null,
    ]);
}

function errorBody(string $code, string $message = 'Nope.'): array
{
    return ['error' => ['type' => 'some_error', 'code' => $code, 'message' => $message]];
}

/** The PixelforgeRequestFailed a create call throws against the current fake. */
function createFailure(): PixelforgeRequestFailed
{
    try {
        client()->createGeneration(newGeneration());
    } catch (PixelforgeRequestFailed $e) {
        return $e;
    }

    throw new \RuntimeException('Expected PixelforgeRequestFailed.');
}

it('creates a generation with our uuid as idempotency key and metadata, in a fixed body order', function () {
    Http::fake(['pixelforge.test/v1/generations' => Http::response(queuedObject(), 202)]);

    $generation = client()->createGeneration(newGeneration());

    expect($generation->id)->toBe('gen_01JD8X4Q2W')
        ->and($generation->status)->toBe(GenerationStatus::Queued)
        ->and($generation->generationUuid())->toBe(UUID);

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === 'https://pixelforge.test/v1/generations'
        && $request->header('Idempotency-Key') === [UUID]
        && $request->header('Authorization') === ['Bearer pf_test_key']
        && $request->body() === json_encode([
            'prompt' => 'A lighthouse at dawn',
            'size' => '1536x1024',
            'quality' => 'high',
            'reference_images' => ['https://example.com/a.png'],
            'metadata' => ['generation_id' => UUID],
        ]));
});

it('reads a succeeded generation object', function () {
    Http::fake(['pixelforge.test/v1/generations/gen_01JD8X4Q2W' => Http::response(pixelforgeFixture('generation-succeeded'))]);

    $generation = client()->getGeneration('gen_01JD8X4Q2W');

    expect($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->usage['total_tokens'])->toBe(1749)
        ->and($generation->rates['reasoning_tokens'])->toBe('12.50')
        ->and($generation->imageUrlExpiresAt?->toIso8601ZuluString())->toBe('2026-11-05T14:03:41Z')
        ->and($generation->completedAt?->toIso8601ZuluString())->toBe('2026-11-04T14:03:41Z')
        ->and($generation->errorCode)->toBeNull();
});

it('reads a failed generation object with its error', function () {
    Http::fake(['pixelforge.test/v1/generations/*' => Http::response(array_merge(queuedObject(), [
        'status' => 'failed',
        'error' => ['code' => 'generation_failed', 'message' => 'The model could not produce an image.'],
    ]))]);

    $generation = client()->getGeneration('gen_01JD8X4Q2W');

    expect($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->errorCode)->toBe('generation_failed')
        ->and($generation->errorMessage)->toBe('The model could not produce an image.');
});

it('maps every documented error code', function (int $status, string $code, PixelforgeErrorCode $expected, bool $createdNothing) {
    Http::fake(['*' => Http::response(errorBody($code), $status)]);

    $e = createFailure();

    expect($e->status)->toBe($status)
        ->and($e->errorCode)->toBe($expected)
        ->and($e->isDefiniteRejection())->toBe($createdNothing);
})->with([
    [401, 'invalid_api_key', PixelforgeErrorCode::InvalidApiKey, true],
    [422, 'validation_failed', PixelforgeErrorCode::ValidationFailed, true],
    [400, 'content_policy_violation', PixelforgeErrorCode::ContentPolicyViolation, true],
    [404, 'not_found', PixelforgeErrorCode::NotFound, true],
    // Proof that a generation already exists under our key — never a rejection.
    [409, 'idempotency_key_reused', PixelforgeErrorCode::IdempotencyKeyReused, false],
    [429, 'rate_limit_exceeded', PixelforgeErrorCode::RateLimitExceeded, true],
    [429, 'concurrency_limit_exceeded', PixelforgeErrorCode::ConcurrencyLimitExceeded, true],
    [429, 'daily_limit_exceeded', PixelforgeErrorCode::DailyLimitExceeded, true],
    [503, 'overloaded', PixelforgeErrorCode::Overloaded, true],
    [422, 'date_range_too_long', PixelforgeErrorCode::DateRangeTooLong, true],
]);

it('treats a failed response without a known error code as unknown, not a rejection', function (int $status, mixed $body) {
    Http::fake(['*' => Http::response($body, $status)]);

    $e = createFailure();

    expect($e->errorCode)->toBe(PixelforgeErrorCode::Unknown)
        ->and($e->isDefiniteRejection())->toBeFalse();
})->with([
    'html 502' => [502, '<html>Bad gateway</html>'],
    'empty 500' => [500, ''],
    'unknown code' => [500, ['error' => ['code' => 'something_new', 'message' => 'x']]],
]);

it('reports a timeout or connection error as unreachable', function () {
    Http::fake(['*' => Http::failedConnection()]);

    client()->createGeneration(newGeneration());
})->throws(PixelforgeUnreachable::class);

it('passes on Retry-After in seconds', function () {
    Http::fake(['*' => Http::response(errorBody('concurrency_limit_exceeded'), 429, ['Retry-After' => '5'])]);

    expect(createFailure()->retryAfterSeconds)->toBe(5);
});

it('parses Retry-After headers', function (?string $header, ?int $seconds) {
    $this->travelTo(now()->setDateTime(2026, 12, 1, 12, 0, 0));

    expect(PixelforgeClient::parseRetryAfter($header))->toBe($seconds);
})->with([
    'seconds' => ['2', 2],
    'zero' => ['0', 0],
    'padded' => [' 10 ', 10],
    'http date' => ['Tue, 01 Dec 2026 12:00:30 GMT', 30],
    'past http date' => ['Tue, 01 Dec 2026 11:59:00 GMT', 0],
    'missing' => [null, null],
    'empty' => ['', null],
    'garbage' => ['soon', null],
    'negative' => ['-5', null],
]);

it('refuses a 2xx body it cannot read', function (mixed $body) {
    Http::fake(['*' => Http::response($body, 200)]);

    client()->getGeneration('gen_1');
})->throws(InvalidProviderData::class)->with([
    'not json' => ['oops'],
    'no id' => [['status' => 'queued']],
    'unknown status' => [['id' => 'gen_1', 'status' => 'cancelled']],
    'bad timestamp' => [['id' => 'gen_1', 'status' => 'queued', 'created_at' => 'yesterday-ish']],
    'relative timestamp' => [['id' => 'gen_1', 'status' => 'queued', 'completed_at' => 'tomorrow']],
    'empty timestamp' => [['id' => 'gen_1', 'status' => 'queued', 'completed_at' => '']],
    'timestamp without zone' => [['id' => 'gen_1', 'status' => 'queued', 'completed_at' => '2026-11-04T14:03:41']],
]);

it('lists generations with cursor pagination', function () {
    Http::fake([
        'pixelforge.test/v1/generations?limit=100' => Http::response([
            'object' => 'list', 'data' => [queuedObject()], 'has_more' => true, 'next_cursor' => 'eyJj',
        ]),
        'pixelforge.test/v1/generations?limit=100&cursor=eyJj' => Http::response([
            'object' => 'list', 'data' => [], 'has_more' => false, 'next_cursor' => null,
        ]),
    ]);

    $first = client()->listGenerations();
    $second = client()->listGenerations($first->nextCursor);

    expect($first->generations)->toHaveCount(1)
        ->and($first->hasMore)->toBeTrue()
        ->and($first->nextCursor)->toBe('eyJj')
        ->and($second->generations)->toBe([])
        ->and($second->hasMore)->toBeFalse()
        ->and($second->nextCursor)->toBeNull();
});

it('refuses a list page that has more pages but no cursor', function () {
    Http::fake(['*' => Http::response(['object' => 'list', 'data' => [], 'has_more' => true])]);

    client()->listGenerations();
})->throws(InvalidProviderData::class);

it('fetches and validates pricing', function () {
    Http::fake(['pixelforge.test/v1/pricing' => Http::response(pixelforgeFixture('pricing'))]);

    $pricing = client()->pricing();

    expect($pricing->rates->outputNano)->toBe(40_000)
        ->and($pricing->source)->toBe(pixelforgeFixture('pricing'));
});

it('reads usage days with exact costs', function () {
    Http::fake(['pixelforge.test/v1/usage?start_date=2026-11-01&end_date=2026-11-02' => Http::response([
        'object' => 'usage', 'start_date' => '2026-11-01', 'end_date' => '2026-11-02',
        'data' => [
            ['date' => '2026-11-01', 'generations' => 0, 'input_text_tokens' => 0, 'input_image_tokens' => 0, 'output_tokens' => 0, 'reasoning_tokens' => 0, 'cost_usd' => '0.000000000'],
            ['date' => '2026-11-02', 'generations' => 2, 'input_text_tokens' => 210, 'input_image_tokens' => 765, 'output_tokens' => 2200, 'reasoning_tokens' => 1300, 'cost_usd' => '0.169080000'],
        ],
    ])]);

    $days = client()->usage('2026-11-01', '2026-11-02');

    expect($days)->toHaveCount(2)
        ->and($days[1]->date)->toBe('2026-11-02')
        ->and($days[1]->generations)->toBe(2)
        ->and($days[1]->tokens->total())->toBe(4475)
        ->and($days[1]->cost->nano)->toBe(169_080_000);
});

it('sets explicit connect and total timeouts from config', function () {
    config(['pixelforge.http.connect_timeout' => 3, 'pixelforge.http.timeout' => 11]);
    $seen = [];

    Http::fake(function (Request $request, array $options) use (&$seen) {
        $seen = [$options['connect_timeout'] ?? null, $options['timeout'] ?? null];

        return Http::response(queuedObject());
    });

    client()->getGeneration('gen_01JD8X4Q2W');

    expect($seen)->toBe([3, 11]);
});

it('keeps only string metadata values', function () {
    Http::fake(['*' => Http::response(array_merge(queuedObject(), [
        'metadata' => ['generation_id' => UUID, 'flag' => true, 'count' => 3],
    ]))]);

    expect(client()->getGeneration('gen_01JD8X4Q2W')->metadata)->toBe(['generation_id' => UUID]);
});

it('sets aside list items it cannot read, keeping our uuid when present', function () {
    Http::fake(['*' => Http::response(['object' => 'list', 'has_more' => false, 'data' => [
        'gen_1',
        array_merge(queuedObject(), ['id' => 'gen_new', 'status' => 'canceled']),
        queuedObject(),
    ]])]);

    $page = client()->listGenerations();

    expect($page->generations)->toHaveCount(1)
        ->and($page->generations[0]->id)->toBe('gen_01JD8X4Q2W')
        ->and($page->unreadable)->toHaveCount(2)
        ->and($page->unreadable[0]['generationUuid'])->toBeNull()
        ->and($page->unreadable[1]['generationUuid'])->toBe(UUID)
        ->and($page->unreadable[1]['error'])->toContain('unknown status');
});

it('refuses a list without a data array', function () {
    Http::fake(['*' => Http::response(['object' => 'list', 'has_more' => false])]);

    client()->listGenerations();
})->throws(InvalidProviderData::class, 'no data array');

it('refuses to build a client without an API key or base URL', function (string $key) {
    config([$key => '']);
    app()->forgetInstance(PixelforgeClient::class);

    client();
})->throws(\RuntimeException::class, 'Pixelforge is not configured')->with([
    'services.pixelforge.api_key',
    'services.pixelforge.base_url',
]);
