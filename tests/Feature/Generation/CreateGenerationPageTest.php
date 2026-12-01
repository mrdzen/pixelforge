<?php

namespace Tests\Feature\Generation;

use App\Models\Generation;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Http::fake();
});

it('redirects guests to login', function () {
    $this->get(route('generations.create'))->assertRedirect(route('login'));
});

it('shows the default estimate and the form options', function () {
    cachePixelforgePricing();

    $this->actingAs(User::factory()->create())
        ->get(route('generations.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('generations/Create')
            ->where('options', [
                'sizes' => ['1024x1024', '1536x1024', '1024x1536'],
                'qualities' => ['low', 'medium', 'high'],
                'maxPromptLength' => 4000,
                'maxReferenceImages' => 4,
            ])
            ->where('estimate.max', ['formatted' => '$0.0863', 'exact' => '0.086250000'])
            ->where('estimate.min', ['formatted' => '$0.0582', 'exact' => '0.058125000'])
            ->where('activeCount', 0)
            ->where('activeLimit', 3));

    Http::assertNothingSent();
});

it('prices the inputs given in the query string (AC-1)', function () {
    cachePixelforgePricing();

    $this->actingAs(User::factory()->create())
        ->get(route('generations.create', ['size' => '1536x1024', 'quality' => 'high', 'characters' => 40, 'references' => 2]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('estimate.max', ['formatted' => '$0.4667', 'exact' => '0.466700000'])
            ->where('estimate.min', ['formatted' => '$0.3573', 'exact' => '0.357300000']));
});

it('shows no price when the cached pricing is missing or stale', function (bool $stale) {
    if ($stale) {
        cachePixelforgePricing();
        $this->travel(config('pixelforge.pricing.max_age_seconds') + 1)->seconds();
    }

    $this->actingAs(User::factory()->create())
        ->get(route('generations.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('estimate', null));

    Http::assertNothingSent();
})->with(['missing' => [false], 'stale' => [true]]);

it('rejects query values outside the allowed inputs', function (array $query, string $field) {
    $this->actingAs(User::factory()->create())
        ->get(route('generations.create', $query))
        ->assertSessionHasErrors($field);
})->with([
    'size' => [['size' => '512x512'], 'size'],
    'quality' => [['quality' => 'ultra'], 'quality'],
    'characters' => [['characters' => 4001], 'characters'],
    'references' => [['references' => 5], 'references'],
]);

it('counts only the user\'s own unfinished generations', function () {
    $user = User::factory()->create();
    Generation::factory()->for($user)->create();
    Generation::factory()->for($user)->processing()->create();
    Generation::factory()->for($user)->failedByApp()->create();
    Generation::factory()->create();

    $this->actingAs($user)
        ->get(route('generations.create'))
        ->assertInertia(fn (Assert $page) => $page->where('activeCount', 2));
});
