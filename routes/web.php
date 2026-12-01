<?php

use App\Http\Controllers\Generation\GenerationController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/generations/create')->name('home');

Route::middleware(['auth'])->group(function () {
    Route::redirect('dashboard', '/generations/create')->name('dashboard');

    Route::resource('generations', GenerationController::class)->only(['index', 'create', 'store']);
});

require __DIR__.'/settings.php';
