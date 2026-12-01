<?php

namespace Tests\Feature\Generation;

use App\Enums\FailureSource;
use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->user = User::factory()->create();
});

/** @param  callable(Assert): mixed  $assert */
function historyPage(User $user, callable $assert, array $query = []): void
{
    test()->actingAs($user)
        ->get(route('generations.index', $query))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $assert($page->component('generations/Index')));
}

/** Fill every Pixelforge slot with someone else's accepted, unfinished generations. */
function fillProviderSlots(): void
{
    Generation::factory()->count((int) config('pixelforge.submit.provider_slots'))->accepted()->create();
}

it('redirects guests to login', function () {
    $this->get(route('generations.index'))->assertRedirect(route('login'));
});

it('lists only the user\'s own generations, newest first (AC-9)', function () {
    $older = Generation::factory()->for($this->user)->succeeded()->create();
    Generation::factory()->succeeded()->create(); // another user's
    $newer = Generation::factory()->for($this->user)->create();

    historyPage($this->user, fn (Assert $page) => $page
        ->where('generations.total', 2)
        ->where('generations.data.0.id', $newer->uuid)
        ->where('generations.data.1.id', $older->uuid));
});

it('shows a succeeded generation with its image and both costs, and nothing from the provider (AC-9)', function () {
    $generation = Generation::factory()->for($this->user)->succeeded()->create([
        'reference_images' => ['https://example.com/a.png'],
    ]);

    historyPage($this->user, fn (Assert $page) => $page
        ->where('hasActive', false)
        ->where('generations.data.0', [
            'id' => $generation->uuid,
            'status' => 'succeeded',
            'statusDetail' => null,
            'prompt' => $generation->prompt,
            'size' => '1024x1024',
            'quality' => 'medium',
            'referenceImages' => ['https://example.com/a.png'],
            'estimatedCost' => ['formatted' => '$0.0864', 'exact' => '0.086325000'],
            'actualCost' => ['formatted' => '$0.0651', 'exact' => '0.065056250'],
            'imageUrl' => 'https://pixelforge.promptedit.dev/images/gen_example.png',
            'imageExpired' => false,
            'errorMessage' => null,
            'createdAt' => $generation->created_at->toIso8601String(),
            'completedAt' => $generation->completed_at->toIso8601String(),
        ]));
});

it('shows an image until the moment it expires, then a placeholder (AC-10)', function (int $secondsUntilExpiry, bool $expired) {
    $this->travelTo('2026-12-01 12:00:00');
    Generation::factory()->for($this->user)->succeeded()->create([
        'image_url_expires_at' => now()->addSeconds($secondsUntilExpiry),
    ]);

    historyPage($this->user, fn (Assert $page) => $page
        ->where('generations.data.0.imageUrl', $expired ? null : 'https://pixelforge.promptedit.dev/images/gen_example.png')
        ->where('generations.data.0.imageExpired', $expired)
        ->where('generations.data.0.actualCost.formatted', '$0.0651'));
})->with([
    'one minute left' => [60, false],
    'expiring this second' => [0, false],
    'one second past' => [-1, true],
]);

it('never sends an image URL that is not https', function (string $url) {
    Generation::factory()->for($this->user)->succeeded()->create(['image_url' => $url]);

    historyPage($this->user, fn (Assert $page) => $page
        ->where('generations.data.0.imageUrl', null)
        ->where('generations.data.0.imageExpired', false));
})->with(['javascript:alert(1)', 'http://pixelforge.promptedit.dev/images/gen_example.png']);

it('does not invent a $0 charge for a succeeded generation without one', function () {
    Generation::factory()->for($this->user)->succeeded()->create(['charge_nano' => null]);

    historyPage($this->user, fn (Assert $page) => $page->where('generations.data.0.actualCost', null));
});

it('shows a failed generation as not charged with its failure message (AC-9)', function (FailureSource $source) {
    Generation::factory()->for($this->user)->failedByApp()->create()->forceFill([
        'failure_source' => $source,
        'error_message' => 'Pixelforge rejected this prompt. You were not charged.',
    ])->save();

    historyPage($this->user, fn (Assert $page) => $page
        ->where('hasActive', false)
        ->where('generations.data.0.status', 'failed')
        ->where('generations.data.0.statusDetail', null)
        ->where('generations.data.0.actualCost', ['formatted' => '$0.0000', 'exact' => '0.000000000'])
        ->where('generations.data.0.imageUrl', null)
        ->where('generations.data.0.imageExpired', false)
        ->where('generations.data.0.errorMessage', 'Pixelforge rejected this prompt. You were not charged.'));
})->with([FailureSource::App, FailureSource::Provider]);

it('has no actual cost and no image while a generation is unfinished, and asks the page to poll (AC-9)', function () {
    Generation::factory()->for($this->user)->succeeded()->create();
    Generation::factory()->for($this->user)->processing()->create();

    historyPage($this->user, fn (Assert $page) => $page
        ->where('hasActive', true)
        ->where('generations.data.0.status', 'processing')
        ->where('generations.data.0.statusDetail', null)
        ->where('generations.data.0.actualCost', null)
        ->where('generations.data.0.imageUrl', null)
        ->where('generations.data.0.completedAt', null));
});

it('keeps polling while an unfinished generation is only on another page', function () {
    Generation::factory()->for($this->user)->processing()->create();
    Generation::factory()->count(20)->for($this->user)->succeeded()->create();

    historyPage($this->user, fn (Assert $page) => $page
        ->where('generations.data.0.status', 'succeeded')
        ->where('hasActive', true));
});

it('hides the reason a confirming generation keeps until it has actually failed', function () {
    Generation::factory()->for($this->user)->confirming()->create();

    historyPage($this->user, fn (Assert $page) => $page
        ->where('generations.data.0.statusDetail', 'Confirming with Pixelforge…')
        ->where('generations.data.0.errorMessage', null)
        ->where('generations.data.0.actualCost', null));
});

it('says why a queued generation is waiting (AC-9)', function (callable $make, string $detail) {
    $make($this->user);

    historyPage($this->user, fn (Assert $page) => $page
        ->where('generations.data.0.status', 'queued')
        ->where('generations.data.0.statusDetail', $detail));
})->with([
    'accepted by Pixelforge' => [
        fn (User $user) => Generation::factory()->for($user)->accepted()->create(),
        'Queued at Pixelforge',
    ],
    'confirming wins over retrying and full slots' => [
        function (User $user) {
            fillProviderSlots();
            Generation::factory()->for($user)->confirming()->create(['submit_errors' => 2]);
        },
        'Confirming with Pixelforge…',
    ],
    'retrying after a transient error, even with full slots' => [
        function (User $user) {
            fillProviderSlots();
            Generation::factory()->for($user)->create(['submit_errors' => 1]);
        },
        'Pixelforge is busy — retrying',
    ],
    'all slots taken, first in line' => [
        function (User $user) {
            fillProviderSlots();
            Generation::factory()->for($user)->create();
        },
        'Waiting for a free slot',
    ],
    'not sent yet, slots free' => [
        function (User $user) {
            Generation::factory()->count((int) config('pixelforge.submit.provider_slots') - 1)->accepted()->create();
            Generation::factory()->for($user)->create();
        },
        'Sending to Pixelforge…',
    ],
]);

it('counts earlier queued generations of every user as ahead in line, except confirming ones', function () {
    fillProviderSlots();
    $others = User::factory()->create();

    Generation::factory()->for($others)->create();                     // ahead
    Generation::factory()->for($this->user)->create();                 // ahead (own)
    Generation::factory()->for($others)->accepted()->create();         // accepted at Pixelforge: not waiting
    Generation::factory()->for($others)->failedByApp()->create();      // final: not waiting
    Generation::factory()->for($others)->confirming()->create();       // never sent again: not waiting
    $mine = Generation::factory()->for($this->user)->create();
    Generation::factory()->for($others)->create();                     // behind

    historyPage($this->user, fn (Assert $page) => $page
        ->where('generations.data.0.id', $mine->uuid)
        ->where('generations.data.0.statusDetail', 'Waiting for a free slot — about 2 ahead of you')
        ->where('generations.data.1.statusDetail', 'Waiting for a free slot — about 1 ahead of you'));
});

it('reads the queue once per page, not once per card', function () {
    fillProviderSlots();
    $queriesFor = function (int $cards): int {
        Generation::query()->where('user_id', $this->user->id)->delete();
        Generation::factory()->count($cards)->for($this->user)->create();

        DB::flushQueryLog();
        DB::enableQueryLog();
        historyPage($this->user, fn (Assert $page) => $page->has('generations.data', $cards));
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    expect($queriesFor(5))->toBe($queriesFor(1));
});

it('paginates 20 per page, newest first', function () {
    Generation::factory()->count(21)->for($this->user)->succeeded()->create();

    historyPage($this->user, fn (Assert $page) => $page
        ->where('generations.current_page', 2)
        ->where('generations.last_page', 2)
        ->has('generations.data', 1)
        ->where('generations.prev_page_url', route('generations.index', ['page' => 1])), ['page' => 2]);
});

it('sets hasActive from whether the status is final', function (GenerationStatus $status) {
    Generation::factory()->for($this->user)->create(['status' => $status]);

    historyPage($this->user, fn (Assert $page) => $page->where('hasActive', ! $status->isFinal()));
})->with(GenerationStatus::cases());
