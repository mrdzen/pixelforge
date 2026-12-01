<?php

use App\Models\User;

test('guests are redirected to the login page', function () {
    $this->get(route('generations.create'))->assertRedirect(route('login'));
});

test('the home page and the dashboard redirect to the generate page', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('home'))->assertRedirect(route('generations.create'));
    $this->get(route('dashboard'))->assertRedirect(route('generations.create'));
});

test('an unverified user can open the generate page', function () {
    $this->actingAs(User::factory()->unverified()->create());

    $this->get(route('generations.create'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('generations/Create'));
});
