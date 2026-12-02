<?php

namespace Tests\Feature\Credit;

use App\Enums\CreditEntryType;
use App\Models\CreditEntry;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;

function openingBalanceMigration(): Migration
{
    return require database_path('migrations/2026_12_02_200000_add_opening_balance_adjustments.php');
}

it('brings every negative balance to zero with a noted adjustment', function () {
    $charged = Generation::factory()->succeeded()->create();
    $charged->creditEntries()->create(['user_id' => $charged->user_id, 'type' => CreditEntryType::Charge, 'amount_nano' => -65_056_250]);
    $second = Generation::factory()->for($charged->user)->succeeded()->create();
    $second->creditEntries()->create(['user_id' => $charged->user_id, 'type' => CreditEntryType::Charge, 'amount_nano' => -1]);
    $funded = User::factory()->withCredits()->create();
    $untouched = User::factory()->create();

    openingBalanceMigration()->up();

    $adjustment = CreditEntry::query()->where('type', CreditEntryType::Adjustment)->sole();

    expect($adjustment->user_id)->toBe($charged->user_id)
        ->and($adjustment->amount_nano)->toBe(65_056_251)
        ->and($adjustment->note)->toBe('opening balance before credits')
        ->and($adjustment->generation_id)->toBeNull()
        ->and($charged->user->availableBalance()->isZero())->toBeTrue()
        ->and($funded->availableBalance()->exact())->toBe('5.000000000')
        ->and($untouched->availableBalance()->isZero())->toBeTrue();
});

it('keeps the ledger when rolled back', function () {
    $charged = Generation::factory()->succeeded()->create();
    $charged->creditEntries()->create(['user_id' => $charged->user_id, 'type' => CreditEntryType::Charge, 'amount_nano' => -1_000]);

    openingBalanceMigration()->up();
    openingBalanceMigration()->down();

    expect(CreditEntry::count())->toBe(2);
});
