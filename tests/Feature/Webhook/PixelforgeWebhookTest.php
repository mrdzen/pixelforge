<?php

namespace Tests\Feature\Webhook;

use App\Enums\GenerationStatus;
use App\Http\Middleware\VerifyPixelforgeSignature;
use App\Models\CreditEntry;
use App\Models\Generation;
use App\Models\WebhookEvent;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

const SECRET = 'whsec_test_secret';

beforeEach(function () {
    config(['services.pixelforge.webhook_secret' => SECRET]);
    $this->travelTo(now()->setDateTime(2026, 12, 1, 12, 1, 0));
});

/** @return array<string, mixed> */
function event(string $type, ?array $object = null, string $id = 'evt_01JC2Z9B7K2M4P6R8T0V3X5Z7A'): array
{
    return [
        'id' => $id,
        'object' => 'event',
        'type' => $type,
        'created_at' => '2026-12-01T12:00:30Z',
        'data' => $object === null ? new \stdClass : ['object' => $object],
    ];
}

function signature(string $body, ?int $timestamp = null, string $secret = SECRET): string
{
    $timestamp ??= now()->getTimestamp();

    return "t={$timestamp},v1=".hash_hmac('sha256', "{$timestamp}.{$body}", $secret);
}

/** POST the exact body, signed unless a header is given. */
function deliver(array|string $event, ?string $header = null): TestResponse
{
    $body = is_string($event) ? $event : json_encode($event, JSON_THROW_ON_ERROR);
    $server = ['CONTENT_TYPE' => 'application/json'];

    if ($header !== '') {
        $server['HTTP_PIXELFORGE_SIGNATURE'] = $header ?? signature($body);
    }

    return test()->call('POST', '/webhooks/pixelforge', server: $server, content: $body);
}

it('records the exact cost and one charge for generation.succeeded (AC-3)', function () {
    $generation = Generation::factory()->processing()->create(['provider_id' => 'gen_01JD8X4Q2W']);

    deliver(event('generation.succeeded', providerObject($generation, 'succeeded')))->assertNoContent();

    $generation->refresh();
    expect($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->provider_cost_nano)->toBe(EXAMPLE_PROVIDER_COST)
        ->and($generation->charge_nano)->toBe(EXAMPLE_CHARGE)
        ->and(CreditEntry::query()->where('generation_id', $generation->id)->pluck('amount_nano')->all())->toBe([-EXAMPLE_CHARGE]);

    $stored = WebhookEvent::sole();
    expect($stored->event_id)->toBe('evt_01JC2Z9B7K2M4P6R8T0V3X5Z7A')
        ->and($stored->type)->toBe('generation.succeeded')
        ->and($stored->provider_generation_id)->toBe('gen_01JD8X4Q2W')
        ->and($stored->payload['data']['object']['id'])->toBe('gen_01JD8X4Q2W');
});

it('records a failure at no cost and with Pixelforge\'s message (AC-4)', function () {
    $generation = Generation::factory()->processing()->create(['provider_id' => 'gen_01JD8X4Q2W']);

    deliver(event('generation.failed', providerObject($generation, 'failed')))->assertNoContent();

    expect($generation->refresh()->status)->toBe(GenerationStatus::Failed)
        ->and($generation->charge_nano)->toBe(0)
        ->and($generation->error_message)->toEndWith('You were not charged.')
        ->and(CreditEntry::count())->toBe(0);
});

it('changes nothing when the same event is delivered again (AC-5)', function () {
    $generation = Generation::factory()->processing()->create(['provider_id' => 'gen_01JD8X4Q2W']);
    $event = event('generation.succeeded', providerObject($generation, 'succeeded'));

    deliver($event)->assertNoContent();
    $this->travel(30)->seconds();
    deliver($event)->assertNoContent();

    expect(WebhookEvent::count())->toBe(1)
        ->and(CreditEntry::count())->toBe(1)
        ->and($generation->refresh()->charge_nano)->toBe(EXAMPLE_CHARGE);
});

it('does not apply a redelivered event even when the generation changed since', function () {
    $generation = Generation::factory()->accepted()->create(['provider_id' => 'gen_01JD8X4Q2W']);
    $processing = event('generation.processing', providerObject($generation, 'processing'), 'evt_processing');

    deliver($processing)->assertNoContent();
    // A failure decided by our app, then the old event is redelivered.
    $generation->refresh()->forceFill(['status' => GenerationStatus::Queued])->save();
    deliver($processing)->assertNoContent();

    expect($generation->refresh()->status)->toBe(GenerationStatus::Queued);
});

it('ignores an older event that arrives after the final one (AC-6)', function () {
    $generation = Generation::factory()->accepted()->create(['provider_id' => 'gen_01JD8X4Q2W']);

    deliver(event('generation.succeeded', providerObject($generation, 'succeeded'), 'evt_succeeded'))->assertNoContent();
    deliver(event('generation.processing', providerObject($generation, 'processing'), 'evt_processing'))->assertNoContent();

    expect($generation->refresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and(WebhookEvent::count())->toBe(2)
        ->and(CreditEntry::count())->toBe(1);
});

it('matches an event that arrives before the create response by our uuid', function () {
    $generation = Generation::factory()->create(['create_outcome_unknown' => true]);

    deliver(event('generation.processing', providerObject($generation, 'processing')))->assertNoContent();

    expect($generation->refresh()->status)->toBe(GenerationStatus::Processing)
        ->and($generation->provider_id)->toBe('gen_01JD8X4Q2W')
        ->and($generation->create_outcome_unknown)->toBeFalse();
});

it('answers 204 to ping, unknown types, and unknown generations', function (array $event) {
    deliver($event)->assertNoContent();

    expect(CreditEntry::count())->toBe(0);
})->with([
    'ping' => [event('ping', id: 'evt_ping')],
    'unknown type' => [event('account.updated', id: 'evt_account')],
    'unknown generation' => [event('generation.succeeded', array_merge(pixelforgeFixture('generation-succeeded'), ['id' => 'gen_unknown']), 'evt_unknown')],
    'metadata that is not a uuid' => [event('generation.succeeded', array_merge(pixelforgeFixture('generation-succeeded'), ['metadata' => ['generation_id' => 'test-1']]), 'evt_not_uuid')],
    'no metadata' => [event('generation.processing', array_merge(pixelforgeFixture('generation-succeeded'), ['status' => 'processing', 'metadata' => []]), 'evt_no_metadata')],
]);

it('rejects a bad, missing, stale, or future-dated signature with 400 and stores nothing (AC-7)', function (\Closure $header) {
    $generation = Generation::factory()->processing()->create(['provider_id' => 'gen_01JD8X4Q2W']);
    $body = json_encode(event('generation.succeeded', providerObject($generation, 'succeeded')), JSON_THROW_ON_ERROR);

    deliver($body, $header($body))->assertStatus(400);

    expect(WebhookEvent::count())->toBe(0)
        ->and($generation->refresh()->status)->toBe(GenerationStatus::Processing)
        ->and(CreditEntry::count())->toBe(0);
})->with([
    'missing' => [fn (string $body) => ''],
    'malformed' => [fn (string $body) => 'garbage'],
    'wrong secret' => [fn (string $body) => signature($body, secret: 'whsec_other')],
    'body changed after signing' => [fn (string $body) => signature($body.' ')],
    'no v1' => [fn (string $body) => 't='.now()->getTimestamp()],
    'older than 5 minutes' => [fn (string $body) => signature($body, now()->getTimestamp() - 301)],
    'more than 5 minutes ahead' => [fn (string $body) => signature($body, now()->getTimestamp() + 301)],
]);

it('accepts a signature at the edge of the tolerance', function (int $offset) {
    deliver($body = json_encode(event('ping'), JSON_THROW_ON_ERROR), signature($body, now()->getTimestamp() + $offset))->assertNoContent();
})->with([-300, 300]);

it('accepts any matching v1 signature when several are sent', function () {
    $body = json_encode(event('ping'), JSON_THROW_ON_ERROR);
    $valid = signature($body);
    [$t, $v1] = explode(',', $valid);

    deliver($body, "{$t},v1=deadbeef,{$v1}")->assertNoContent();
});

it('rejects every delivery when no signing secret is configured, and logs it', function () {
    Log::spy();
    config(['services.pixelforge.webhook_secret' => '']);

    deliver($body = json_encode(event('ping'), JSON_THROW_ON_ERROR), signature($body, secret: ''))->assertStatus(400);

    Log::shouldHaveReceived('critical')->once();
});

it('is outside the web group: no session, no CSRF', function () {
    expect(Route::getRoutes()->getByName('webhooks.pixelforge')?->gatherMiddleware())
        ->toBe([VerifyPixelforgeSignature::class]);
});

it('fails the delivery, storing nothing, when a success cannot be billed', function () {
    $generation = Generation::factory()->processing()->create(['provider_id' => 'gen_01JD8X4Q2W']);
    $object = providerObject($generation, 'succeeded', ['usage' => ['input_text_tokens' => 9, 'total_tokens' => 9]]);

    deliver(event('generation.succeeded', $object))->assertServerError();

    expect(WebhookEvent::count())->toBe(0)
        ->and($generation->refresh()->status)->toBe(GenerationStatus::Processing);
});

it('fails the delivery, storing nothing, when the generation object cannot be read', function (array $object) {
    deliver(event('generation.processing', $object))->assertServerError();

    expect(WebhookEvent::count())->toBe(0);
})->with([
    'unknown status' => [array_merge(pixelforgeFixture('generation-succeeded'), ['status' => 'canceled'])],
    'no id' => [array_merge(pixelforgeFixture('generation-succeeded'), ['id' => null])],
]);

it('stores a failure with a long message from Pixelforge', function () {
    $generation = Generation::factory()->processing()->create(['provider_id' => 'gen_01JD8X4Q2W']);
    $message = str_repeat('Something went wrong while generating. ', 10).'You were not charged.';

    deliver(event('generation.failed', providerObject($generation, 'failed', ['error' => ['code' => 'internal_error', 'message' => $message]])))->assertNoContent();

    expect($generation->refresh()->error_message)->toBe($message);
});
