<?php

use Illuminate\Support\Facades\Route;

Route::redirect('/', '/generations/create')->name('home');

Route::middleware(['auth'])->group(function () {
    Route::redirect('dashboard', '/generations/create')->name('dashboard');

    // Placeholder until Phase 2 replaces it with GenerationController@create.
    Route::inertia('generations/create', 'generations/Create')->name('generations.create');
});

require __DIR__.'/settings.php';
