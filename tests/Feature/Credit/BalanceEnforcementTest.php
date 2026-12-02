<?php

namespace Tests\Feature\Credit;

use App\Actions\Generation\ApplyGenerationUpdate;
use App\Actions\Generation\FailGeneration;
use App\Actions\Generation\GiveUpGeneration;
use App\Enums\CreditEntryType;
use App\Enums\FailureReason;
use App\Enums\GenerationStatus;
use App\Jobs\SubmitGeneration;
use App\Models\CreditEntry;
use App\Models\Generation;
use App\Models\User;
use App\Services\Pixelforge\Data\ProviderGeneration;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

// 40 characters, square, medium, no reference images: held as EXAMPLE_ESTIMATE.
const PROMPT = 'A lighthouse at dawn, watercolor, soft l';
const PACK = 5_000_000_000;

beforeEach(function () {
    Queue::fake();
    cachePixelforgePricing();
});

function submit(User $user): TestResponse
{
    return test()->actingAs($user)->post(route('generations.store'), [
        'prompt' => PROMPT,
        'size' => '1024x1024',
        'quality' => 'medium',
        'reference_images' => [],
    ]);
}

function balanceOf(User $user): int
{
    return $user->availableBalance()->nano;
}

describe('affordability (AC-16)', function () {
    it('rejects a submission when the available balance is below the estimate', function (int $credits) {
        $user = User::factory()->withCredits($credits)->create();

        submit($user)->assertSessionHasErrors(['prompt' => 'Not enough credits — this needs up to $0.0864.']);

        expect(Generation::count())->toBe(0)
            ->and(CreditEntry::query()->where('type', '!=', CreditEntryType::Purchase)->count())->toBe(0)
            ->and(balanceOf($user))->toBe($credits);
        Queue::assertNothingPushed();
    })->with([
        'one nanodollar short' => EXAMPLE_ESTIMATE - 1,
        'a few cents' => 50_000_000,
    ]);

    it('rejects a user who never bought credits', function () {
        $user = User::factory()->create();

        submit($user)->assertSessionHasErrors('prompt');

        expect(Generation::count())->toBe(0);
    });

    it('accepts a balance exactly equal to the estimate', function () {
        $user = User::factory()->withCredits(EXAMPLE_ESTIMATE)->create();

        submit($user)->assertRedirect(route('generations.index'));

        expect(Generation::count())->toBe(1)
            ->and(balanceOf($user))->toBe(0);
    });

    it('counts open holds against the balance', function () {
        $user = User::factory()->withCredits(EXAMPLE_ESTIMATE * 2 - 1)->create();

        submit($user)->assertRedirect(route('generations.index'));
        submit($user)->assertSessionHasErrors('prompt');

        expect(Generation::count())->toBe(1)
            ->and(balanceOf($user))->toBe(EXAMPLE_ESTIMATE - 1);
    });

    it('checks the per-user cap before the balance', function () {
        $user = User::factory()->create();
        Generation::factory()->count(3)->for($user)->create();

        submit($user)->assertSessionHasErrors(['prompt' => 'You have 3 generations in progress — wait for one to finish.']);
    });
});

describe('holds (AC-17)', function () {
    it('holds the estimate when a submission is accepted', function () {
        $user = User::factory()->withCredits()->create();

        submit($user);

        $generation = Generation::sole();
        $hold = CreditEntry::query()->where('type', CreditEntryType::Hold)->sole();

        expect($hold->generation_id)->toBe($generation->id)
            ->and($hold->user_id)->toBe($user->id)
            ->and($hold->amount_nano)->toBe(-$generation->estimated_charge_nano)
            ->and(balanceOf($user))->toBe(PACK - EXAMPLE_ESTIMATE);
        Queue::assertPushed(SubmitGeneration::class);
    });

    it('ends a successful generation with only its actual cost taken from the balance', function () {
        $user = User::factory()->withCredits()->create();
        submit($user);
        $generation = Generation::sole();

        app(ApplyGenerationUpdate::class)->handle($generation, ProviderGeneration::fromArray(providerObject($generation, 'succeeded')));

        expect($generation->refresh()->status)->toBe(GenerationStatus::Succeeded)
            ->and(balanceOf($user))->toBe(PACK - EXAMPLE_CHARGE);
        $this->artisan('app:audit-ledger')->assertSuccessful();
    });

    it('releases the hold when our app fails the generation', function () {
        $user = User::factory()->withCredits()->create();
        submit($user);

        app(FailGeneration::class)->handle(Generation::sole(), FailureReason::Busy->value, FailureReason::Busy->message());

        expect(balanceOf($user))->toBe(PACK)
            ->and(CreditEntry::query()->where('type', CreditEntryType::Release)->sole()->amount_nano)->toBe(EXAMPLE_ESTIMATE);
    });

    it('keeps the hold of a confirming generation until it is settled', function () {
        $user = User::factory()->withCredits()->create();
        submit($user);
        $generation = Generation::sole();
        $generation->forceFill(['create_outcome_unknown' => true])->save();

        app(GiveUpGeneration::class)->handle($generation, FailureReason::Busy);

        expect($generation->refresh()->isConfirming())->toBeTrue()
            ->and(balanceOf($user))->toBe(PACK - EXAMPLE_ESTIMATE);

        // Reconcile pass 2 proved it was never created.
        app(FailGeneration::class)->handle($generation, FailureReason::Busy->value, FailureReason::Busy->message());

        expect(balanceOf($user))->toBe(PACK);
    });
});

describe('balance on the generation pages', function () {
    it('shows the available balance rounded down on the generate page', function () {
        $user = User::factory()->withCredits(1_234_567_891)->create();

        $this->actingAs($user)->get(route('generations.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('generations/Create')
                ->where('balance', ['formatted' => '$1.2345', 'exact' => '1.234567891']));
    });

    it('shows the available balance, net of holds, on the history page', function () {
        $user = User::factory()->withCredits()->create();
        Generation::factory()->for($user)->held()->create();

        $this->actingAs($user)->get(route('generations.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('generations/Index')
                ->where('balance', ['formatted' => '$4.9136', 'exact' => '4.913675000'])
                ->reloadOnly('balance', fn (Assert $reload) => $reload
                    ->where('balance.exact', '4.913675000')
                    ->missing('generations')));
    });

    it('shows a negative balance when a charge exceeded its hold', function () {
        $user = User::factory()->withCredits(1_000)->create();
        CreditEntry::factory()->for($user)->create(['type' => CreditEntryType::Charge, 'amount_nano' => -2_000, 'idempotency_key' => null]);

        $this->actingAs($user)->get(route('generations.create'))
            ->assertInertia(fn (Assert $page) => $page->where('balance', ['formatted' => '-$0.0001', 'exact' => '-0.000001000']));
    });
});
