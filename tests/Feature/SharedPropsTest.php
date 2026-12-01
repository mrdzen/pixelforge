<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia;

test('auth.user holds exactly id, name, and email for a signed-in user', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('generations.create'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('auth.user', [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ]));
});

test('auth.user is null for a guest', function () {
    $this->get(route('login'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('auth.user', null));
});
