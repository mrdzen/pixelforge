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

test('auth.can.viewAdminReport is true for an admin and false for anyone else', function () {
    $this->actingAs(User::factory()->admin()->create())->get(route('generations.create'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('auth.can.viewAdminReport', true));

    $this->actingAs(User::factory()->create())->get(route('generations.create'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('auth.can.viewAdminReport', false));
});

test('auth.user is null and auth.can.viewAdminReport false for a guest', function () {
    $this->get(route('login'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('auth.user', null)
            ->where('auth.can.viewAdminReport', false));
});
