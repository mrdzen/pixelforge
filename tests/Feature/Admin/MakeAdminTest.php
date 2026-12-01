<?php

namespace Tests\Feature\Admin;

use App\Models\User;

it('marks an existing user as admin', function () {
    $user = User::factory()->create(['email' => 'ops@example.com']);

    $this->artisan('app:make-admin', ['email' => 'ops@example.com'])
        ->expectsOutputToContain('is now an admin')
        ->assertSuccessful();

    expect($user->fresh()->is_admin)->toBeTrue();
});

it('keeps an admin an admin when run again', function () {
    $user = User::factory()->admin()->create(['email' => 'ops@example.com']);

    $this->artisan('app:make-admin', ['email' => 'ops@example.com'])->assertSuccessful();

    expect($user->fresh()->is_admin)->toBeTrue();
});

it('fails for an unknown email and changes nobody', function () {
    $user = User::factory()->create();

    $this->artisan('app:make-admin', ['email' => 'nobody@example.com'])->assertFailed();

    expect($user->fresh()->is_admin)->toBeFalse();
});

it('never lets is_admin be mass-assigned', function () {
    $user = User::factory()->create();

    $user->fill(['is_admin' => true])->save();

    expect($user->fresh()->is_admin)->toBeFalse();
});
