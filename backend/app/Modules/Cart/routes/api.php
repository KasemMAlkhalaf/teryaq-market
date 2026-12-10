<?php

use App\Modules\Cart\Http\Controllers\CartController;
use Illuminate\Support\Facades\Route;

// Loaded under /api/v1 by the ModuleServiceProvider. Signed-in customers only.

Route::prefix('cart')->name('v1.cart.')->middleware(['auth:sanctum', 'active'])->group(function () {
    Route::get('/', [CartController::class, 'show'])->name('show');
    Route::delete('/', [CartController::class, 'clear'])->name('clear');
    Route::post('items', [CartController::class, 'add'])->name('items.add');
    Route::patch('items/{item}', [CartController::class, 'update'])->name('items.update');
    Route::delete('items/{item}', [CartController::class, 'remove'])->name('items.remove');
});
