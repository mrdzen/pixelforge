<?php

use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Credit\CreditPurchaseController;
use App\Http\Controllers\Generation\GenerationController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/generations/create')->name('home');

Route::middleware(['auth'])->group(function () {
    Route::redirect('dashboard', '/generations/create')->name('dashboard');

    Route::resource('generations', GenerationController::class)->only(['index', 'create', 'store']);

    Route::post('credits', [CreditPurchaseController::class, 'store'])->name('credits.store');

    Route::get('admin/report', [ReportController::class, 'index'])
        ->middleware('can:view-admin-report')
        ->name('admin.report.index');
});

require __DIR__.'/settings.php';
