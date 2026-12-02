<?php

namespace Tests\Feature\Credit;

use App\Actions\Credit\BuyCredits;
use App\Enums\CreditEntryType;
use App\Models\CreditEntry;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** @param  array<string, mixed>|null  $input  defaults to a fresh purchase id */
function buy(User $user, ?array $input = null): TestResponse
{
    return test()->actingAs($user)->post(route('credits.store'), $input ?? ['purchase_id' => (string) Str::uuid()]);
}

it('redirects guests to login', function () {
    $this->post(route('credits.store'), ['purchase_id' => (string) Str::uuid()])
        ->assertRedirect(route('login'));

    expect(CreditEntry::count())->toBe(0);
});

it('adds exactly one $5.00 pack and goes back (AC-15)', function () {
    $user = User::factory()->create();
    $purchaseId = (string) Str::uuid();

    test()->from(route('generations.create'));

    buy($user, ['purchase_id' => $purchaseId])
        ->assertRedirect(route('generations.create'))
        ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Added $5.0000 to your balance.']);

    $entry = CreditEntry::sole();

    expect($entry->user_id)->toBe($user->id)
        ->and($entry->type)->toBe(CreditEntryType::Purchase)
        ->and($entry->amount_nano)->toBe(5_000_000_000)
        ->and($entry->idempotency_key)->toBe($purchaseId)
        ->and($entry->generation_id)->toBeNull()
        ->and($user->availableBalance()->exact())->toBe('5.000000000');
});

it('adds nothing when the same purchase id arrives again (AC-15)', function () {
    $user = User::factory()->create();
    $purchaseId = (string) Str::uuid();

    foreach ([1, 2] as $_) {
        test()->from(route('generations.index'));

        buy($user, ['purchase_id' => $purchaseId])
            ->assertRedirect(route('generations.index'))
            ->assertSessionHasNoErrors();
    }

    expect(CreditEntry::count())->toBe(1)
        ->and($user->availableBalance()->exact())->toBe('5.000000000');
});

it('adds a pack for each new purchase id', function () {
    $user = User::factory()->create();

    buy($user);
    buy($user);

    expect($user->availableBalance()->exact())->toBe('10.000000000');
});

it('refuses, without a success toast, another user who replays a purchase id', function () {
    $buyer = User::factory()->create();
    $other = User::factory()->create();
    $purchaseId = (string) Str::uuid();

    // Directly, so the buyer's own toast is not left in the test session.
    app(BuyCredits::class)->handle($buyer, $purchaseId);

    test()->from(route('generations.create'));

    buy($other, ['purchase_id' => $purchaseId])
        ->assertRedirect(route('generations.create'))
        ->assertSessionHasErrors(['purchase_id' => 'This purchase could not be completed. Please try again.'])
        ->assertInertiaFlashMissing('toast');

    expect($buyer->availableBalance()->exact())->toBe('5.000000000')
        ->and($other->availableBalance()->exact())->toBe('0.000000000');
});

it('takes the pack size from config, never from input', function () {
    config(['pixelforge.credits.pack_usd' => '2.50']);
    $user = User::factory()->create();

    buy($user, [
        'purchase_id' => (string) Str::uuid(),
        'amount_nano' => 999_000_000_000,
        'user_id' => User::factory()->create()->id,
    ]);

    expect(CreditEntry::sole())
        ->user_id->toBe($user->id)
        ->amount_nano->toBe(2_500_000_000);
});

it('rejects a missing or malformed purchase id', function (array $input) {
    buy(User::factory()->create(), $input)
        ->assertSessionHasErrors('purchase_id');

    expect(CreditEntry::count())->toBe(0);
})->with([
    'missing' => [[]],
    'not a uuid' => [['purchase_id' => 'abc']],
    'not a string' => [['purchase_id' => ['x']]],
]);
