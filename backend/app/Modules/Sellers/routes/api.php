<?php

use App\Modules\Identity\Permissions;
use App\Modules\Sellers\Http\Controllers\AdminSellersController;
use App\Modules\Sellers\Http\Controllers\AdminStoresController;
use App\Modules\Sellers\Http\Controllers\SellerApplicationController;
use App\Modules\Sellers\Http\Controllers\SellerStoresController;
use App\Modules\Sellers\Http\Controllers\StoreMembersController;
use Illuminate\Support\Facades\Route;

// Loaded under /api/v1 by the ModuleServiceProvider.

Route::middleware(['auth:sanctum', 'active'])->group(function () {
    // Applying to sell: any signed-in user with a confirmed phone number.
    Route::prefix('seller/application')->name('v1.seller.application.')->group(function () {
        Route::get('/', [SellerApplicationController::class, 'show'])->name('show');
        Route::middleware('phone.verified')->group(function () {
            Route::put('/', [SellerApplicationController::class, 'submit'])->name('submit');
            Route::post('documents', [SellerApplicationController::class, 'uploadDocument'])->name('documents.store');
            Route::delete('documents/{document}', [SellerApplicationController::class, 'deleteDocument'])->name('documents.destroy');
        });
    });

    // The seller dashboard. Which store a user may touch, and how, is
    // decided per store by StoreAccess (store_users), not by this group.
    Route::prefix('seller/stores')->name('v1.seller.stores.')
        ->middleware('permission:'.Permissions::SELLER_PORTAL)
        ->group(function () {
            Route::get('/', [SellerStoresController::class, 'index'])->name('index');
            Route::post('/', [SellerStoresController::class, 'store'])->name('store');
            Route::get('{store}', [SellerStoresController::class, 'show'])->name('show');
            Route::patch('{store}', [SellerStoresController::class, 'update'])->name('update');
            Route::post('{store}/status', [SellerStoresController::class, 'status'])->name('status');
            Route::post('{store}/{kind}', [SellerStoresController::class, 'image'])->whereIn('kind', ['logo', 'banner'])->name('image');

            Route::get('{store}/members', [StoreMembersController::class, 'index'])->name('members.index');
            Route::post('{store}/members', [StoreMembersController::class, 'store'])->name('members.store');
            Route::patch('{store}/members/{user}', [StoreMembersController::class, 'update'])->name('members.update');
            Route::delete('{store}/members/{user}', [StoreMembersController::class, 'destroy'])->name('members.destroy');
        });

    Route::prefix('admin')->name('v1.admin.')->group(function () {
        Route::middleware('permission:'.Permissions::SELLERS_REVIEW)->prefix('sellers')->name('sellers.')->group(function () {
            Route::get('/', [AdminSellersController::class, 'index'])->name('index');
            Route::get('{seller}', [AdminSellersController::class, 'show'])->name('show');
            Route::get('{seller}/documents/{document}/file', [AdminSellersController::class, 'document'])->name('documents.file');
            Route::post('{seller}/documents/{document}/review', [AdminSellersController::class, 'reviewDocument'])->name('documents.review');
            Route::post('{seller}/approve', [AdminSellersController::class, 'approve'])->name('approve');
            Route::post('{seller}/reject', [AdminSellersController::class, 'reject'])->name('reject');
            Route::post('{seller}/suspend', [AdminSellersController::class, 'suspend'])->name('suspend');
            Route::post('{seller}/reinstate', [AdminSellersController::class, 'reinstate'])->name('reinstate');
            Route::patch('{seller}/commission', [AdminSellersController::class, 'commission'])->name('commission');
        });

        Route::middleware('permission:'.Permissions::STORES_MANAGE)->prefix('stores')->name('stores.')->group(function () {
            Route::get('/', [AdminStoresController::class, 'index'])->name('index');
            Route::get('{store}', [AdminStoresController::class, 'show'])->name('show');
            Route::post('{store}/suspend', [AdminStoresController::class, 'suspend'])->name('suspend');
            Route::post('{store}/reinstate', [AdminStoresController::class, 'reinstate'])->name('reinstate');
        });
    });
});
