<?php

namespace Tests\Feature\Credit;

use App\Enums\CreditEntryType;
use App\Models\CreditEntry;
use App\Models\Generation;
use Illuminate\Support\Facades\DB;

function succeeded(int $charge, bool $withEntry = true): Generation
{
    $generation = Generation::factory()->succeeded()->create(['charge_nano' => $charge, 'provider_cost_nano' => intdiv($charge * 4, 5)]);

    if ($withEntry) {
        chargeEntry($generation, -$charge);
    }

    return $generation;
}

function chargeEntry(Generation $generation, int $amount): void
{
    CreditEntry::factory()->create([
        'user_id' => $generation->user_id, 'generation_id' => $generation->id,
        'type' => CreditEntryType::Charge, 'amount_nano' => $amount, 'idempotency_key' => null,
    ]);
}

it('passes on a consistent ledger', function () {
    succeeded(65_056_250);
    succeeded(78_806_250);
    Generation::factory()->failedByApp()->create();
    Generation::factory()->processing()->create();
    CreditEntry::factory()->create(); // a purchase is not a charge

    $this->artisan('app:audit-ledger')->expectsOutput('Ledger is consistent.')->assertSuccessful();
});

it('passes on an empty ledger', function () {
    $this->artisan('app:audit-ledger')->assertSuccessful();
});

it('fails, naming the generation, when a succeeded generation has no charge', function () {
    $generation = succeeded(65_056_250, withEntry: false);

    $this->artisan('app:audit-ledger')
        ->expectsOutputToContain("Generation {$generation->id} has 0 charge entries; expected 1.")
        ->expectsOutputToContain("User {$generation->user_id}: charge entries sum to 0.000000000, generations charged 0.065056250.")
        ->assertFailed();
});

it('fails when a charge entry has the wrong amount', function () {
    $generation = succeeded(65_056_250, withEntry: false);
    chargeEntry($generation, -65_056_251);

    $this->artisan('app:audit-ledger')
        ->expectsOutputToContain("Generation {$generation->id}: charge entry -0.065056251 does not match its charge -0.065056250.")
        ->assertFailed();
});

it('fails when a generation that did not succeed has a charge entry', function () {
    $generation = Generation::factory()->failedByApp()->create();
    chargeEntry($generation, -1_000);

    $this->artisan('app:audit-ledger')
        ->expectsOutputToContain("Generation {$generation->id} (failed, charged 0) has a charge entry.")
        ->assertFailed();
});

it('fails when the per-user sums disagree even though each generation looks right', function () {
    $generation = succeeded(65_056_250);
    // A charge recorded on the generation row after the entry was written.
    DB::table('generations')->where('id', $generation->id)->update(['charge_nano' => 65_056_000]);

    $this->artisan('app:audit-ledger')
        ->expectsOutputToContain("User {$generation->user_id}:")
        ->expectsOutputToContain('Overall:')
        ->assertFailed();
});

it('changes nothing', function () {
    succeeded(65_056_250, withEntry: false);
    $before = [Generation::query()->get()->toArray(), CreditEntry::query()->get()->toArray()];

    $this->artisan('app:audit-ledger')->assertFailed();

    expect([Generation::query()->get()->toArray(), CreditEntry::query()->get()->toArray()])->toBe($before);
});
