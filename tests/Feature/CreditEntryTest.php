<?php

use App\Enums\CreditEntryType;
use App\Models\CreditEntry;
use App\Models\Generation;
use Illuminate\Database\QueryException;

it('stores an entry with its sign', function (CreditEntryType $type, int $amount) {
    $entry = CreditEntry::factory()->create(['type' => $type, 'amount_nano' => $amount, 'note' => 'Manual correction']);

    expect($entry->refresh()->amount_nano)->toBe($amount)
        ->and($entry->type)->toBe($type)
        ->and($entry->created_at)->not->toBeNull();
})->with([
    'purchase' => [CreditEntryType::Purchase, 5_000_000_000],
    'hold' => [CreditEntryType::Hold, -86_250_000],
    'release' => [CreditEntryType::Release, 86_250_000],
    'charge' => [CreditEntryType::Charge, -73_000_000],
    'positive adjustment' => [CreditEntryType::Adjustment, 1_000],
    'negative adjustment' => [CreditEntryType::Adjustment, -1_000],
]);

it('refuses an amount with the wrong sign or zero', function (CreditEntryType $type, int $amount) {
    CreditEntry::factory()->create(['type' => $type, 'amount_nano' => $amount, 'note' => 'x']);
})->with([
    'negative purchase' => [CreditEntryType::Purchase, -1],
    'positive hold' => [CreditEntryType::Hold, 1],
    'negative release' => [CreditEntryType::Release, -1],
    'positive charge' => [CreditEntryType::Charge, 1],
    'zero adjustment' => [CreditEntryType::Adjustment, 0],
    'zero purchase' => [CreditEntryType::Purchase, 0],
])->throws(LogicException::class);

it('requires a note on an adjustment', function () {
    CreditEntry::factory()->create(['type' => CreditEntryType::Adjustment, 'amount_nano' => 1_000, 'note' => null]);
})->throws(LogicException::class, 'needs a note');

it('cannot be updated', function () {
    $entry = CreditEntry::factory()->create();

    $entry->update(['amount_nano' => 1]);
})->throws(LogicException::class, 'append-only');

it('cannot be deleted', function () {
    $entry = CreditEntry::factory()->create();

    $entry->delete();
})->throws(LogicException::class, 'append-only');

it('allows only one entry of each type per generation', function () {
    $generation = Generation::factory()->create();
    $hold = ['user_id' => $generation->user_id, 'generation_id' => $generation->id, 'type' => CreditEntryType::Hold, 'amount_nano' => -1, 'idempotency_key' => null];

    CreditEntry::factory()->create($hold);
    CreditEntry::factory()->create($hold);
})->throws(QueryException::class);

it('refuses a reused idempotency key', function () {
    CreditEntry::factory()->create(['idempotency_key' => 'a6f0a5d2-1111-4c4c-9c9c-000000000001']);
    CreditEntry::factory()->create(['idempotency_key' => 'a6f0a5d2-1111-4c4c-9c9c-000000000001']);
})->throws(QueryException::class);
