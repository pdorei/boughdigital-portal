<?php

use App\Http\Controllers\CollaborationController;
use Illuminate\Support\Facades\Route;

// Server to server: no session or CSRF. The shared secret is checked first, then each person's ticket.
Route::prefix('collaboration')->name('collaboration.')->controller(CollaborationController::class)->group(function (): void {
    foreach (['open', 'seed', 'check', 'store'] as $step) {
        Route::post($step, $step)->name($step);
    }
});
