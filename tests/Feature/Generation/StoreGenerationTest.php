<?php

namespace Tests\Feature\Generation;

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\GenerationStatus;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Queue::fake();
    cachePixelforgePricing();
});

/** @return array<string, mixed> */
function validInput(array $overrides = []): array
{
    return array_merge([
        'prompt' => 'A lighthouse at dawn, watercolor, soft light',
        'size' => '1024x1024',
        'quality' => 'medium',
        'reference_images' => [],
    ], $overrides);
}

it('redirects guests to login', function () {
    $this->post(route('generations.store'), validInput())->assertRedirect(route('login'));

    expect(Generation::count())->toBe(0);
});

it('stores a queued generation with its worst-case estimate and queues its submission (AC-2)', function () {
    $user = User::factory()->create();
    $prompt = str_repeat('ab', 20); // 40 characters

    $this->actingAs($user)
        ->post(route('generations.store'), validInput(['prompt' => $prompt, 'reference_images' => ['https://example.com/a.png']]))
        ->assertRedirect(route('generations.index'))
        ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Generation queued.']);

    $generation = Generation::sole();

    expect($generation->user_id)->toBe($user->id)
        ->and($generation->status)->toBe(GenerationStatus::Queued)
        ->and($generation->prompt)->toBe($prompt)
        ->and($generation->size)->toBe(GenerationSize::Square)
        ->and($generation->quality)->toBe(GenerationQuality::Medium)
        ->and($generation->reference_images)->toBe(['https://example.com/a.png'])
        ->and($generation->markup_bps)->toBe(2500)
        // 40 characters, square, medium, 1 reference image at the documented rates.
        ->and($generation->estimated_charge_nano)->toBe(95_887_500)
        ->and($generation->uuid)->toBeUuid()
        ->and($generation->provider_id)->toBeNull()
        ->and($generation->create_outcome_unknown)->toBeFalse();

    Queue::assertPushed(SubmitGeneration::class, fn (SubmitGeneration $job) => $job->generationId === $generation->id && $job->afterCommit === true);
});

it('counts prompt characters as Unicode code points', function () {
    $this->actingAs(User::factory()->create())
        ->post(route('generations.store'), validInput(['prompt' => str_repeat('я', 40)]))
        ->assertRedirect(route('generations.index'));

    expect(Generation::sole()->estimated_charge_nano)->toBe(86_325_000);
});

it('shows the new generation on the history page', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('generations.store'), validInput());

    $this->get(route('generations.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('generations/Index')
            ->has('generations.data', 1)
            ->where('generations.data.0.id', Generation::sole()->uuid)
            ->where('generations.data.0.status', 'queued')
            ->where('generations.data.0.errorMessage', null));
});

it('validates the input', function (array $overrides, string $field) {
    $this->actingAs(User::factory()->create())
        ->post(route('generations.store'), validInput($overrides))
        ->assertSessionHasErrors($field);

    expect(Generation::count())->toBe(0);
    Queue::assertNothingPushed();
})->with([
    'missing prompt' => [['prompt' => ''], 'prompt'],
    'prompt over 4,000 characters' => [['prompt' => str_repeat('a', 4001)], 'prompt'],
    'unknown size' => [['size' => '512x512'], 'size'],
    'unknown quality' => [['quality' => 'ultra'], 'quality'],
    'more than 4 reference images' => [['reference_images' => array_map(fn ($i) => "https://example.com/{$i}.png", range(1, 5))], 'reference_images'],
    'reference images not a list' => [['reference_images' => 'https://example.com/a.png'], 'reference_images'],
    'reference image not a URL' => [['reference_images' => ['not a url']], 'reference_images.0'],
    'reference image with a non-http scheme' => [['reference_images' => ['ftp://example.com/a.png']], 'reference_images.0'],
    'reference image URL too long' => [['reference_images' => ['https://example.com/'.str_repeat('a', 2030)]], 'reference_images.0'],
    'duplicate reference images' => [['reference_images' => ['https://example.com/a.png', 'https://example.com/a.png']], 'reference_images.1'],
]);

it('accepts a prompt of exactly 4,000 characters and 4 reference images', function () {
    $this->actingAs(User::factory()->create())
        ->post(route('generations.store'), validInput([
            'prompt' => str_repeat('a', 4000),
            'reference_images' => array_map(fn ($i) => "https://example.com/{$i}.png", range(1, 4)),
        ]))
        ->assertSessionHasNoErrors();

    expect(Generation::count())->toBe(1);
});

it('rejects a 4th unfinished generation and creates nothing (AC-12)', function () {
    $user = User::factory()->create();
    Generation::factory()->for($user)->create();
    Generation::factory()->for($user)->processing()->create();
    Generation::factory()->for($user)->confirming()->create();

    $this->actingAs($user)
        ->post(route('generations.store'), validInput())
        ->assertSessionHasErrors(['prompt' => 'You have 3 generations in progress — wait for one to finish.']);

    expect(Generation::count())->toBe(3);
    Queue::assertNothingPushed();
});

it('does not count finished generations or other users\' toward the cap', function () {
    $user = User::factory()->create();
    Generation::factory()->for($user)->count(2)->create();
    Generation::factory()->for($user)->failedByApp()->create();
    Generation::factory()->count(3)->create();

    $this->actingAs($user)
        ->post(route('generations.store'), validInput())
        ->assertSessionHasNoErrors();

    expect($user->generations()->count())->toBe(4);
});

it('rejects the submission when prices are unavailable', function () {
    $this->travel(config('pixelforge.pricing.max_age_seconds') + 1)->seconds();

    $this->actingAs(User::factory()->create())
        ->post(route('generations.store'), validInput())
        ->assertSessionHasErrors(['prompt' => 'Prices are unavailable right now. Please try again shortly.']);

    expect(Generation::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('lists only the user\'s own generations, newest first', function () {
    $user = User::factory()->create();
    $older = Generation::factory()->for($user)->create();
    $newer = Generation::factory()->for($user)->failedByApp()->create();
    Generation::factory()->create();

    $this->actingAs($user)
        ->get(route('generations.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('generations.data', 2)
            ->where('generations.data.0.id', $newer->uuid)
            ->where('generations.data.0.errorMessage', 'Pixelforge is busy right now. Please try again. You were not charged.')
            ->where('generations.data.1.id', $older->uuid)
            ->missing('generations.data.0.user_id')
            ->missing('generations.data.0.provider_id'));
});

it('does not show the kept reason of a confirming generation', function () {
    $user = User::factory()->create();
    Generation::factory()->for($user)->confirming()->create();

    $this->actingAs($user)
        ->get(route('generations.index'))
        ->assertInertia(fn (Assert $page) => $page->where('generations.data.0.errorMessage', null));
});

it('redirects guests away from the history page', function () {
    $this->get(route('generations.index'))->assertRedirect(route('login'));
});
