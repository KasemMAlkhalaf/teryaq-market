<?php

use App\Modules\Checkout\Http\Controllers\CheckoutController;
use App\Modules\Identity\Permissions;
use App\Modules\Orders\Http\Controllers\AdminOrdersController;
use App\Modules\Orders\Http\Controllers\CustomerOrdersController;
use App\Modules\Orders\Http\Controllers\SellerOrdersController;
use Illuminate\Support\Facades\Route;

// Loaded under /api/v1 by the ModuleServiceProvider.

Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::get('checkout', [CheckoutController::class, 'preview'])->name('v1.checkout.preview');
    Route::post('checkout', [CheckoutController::class, 'place'])->middleware('throttle:checkout')->name('v1.checkout.place');

    Route::prefix('orders')->name('v1.orders.')->group(function () {
        Route::get('/', [CustomerOrdersController::class, 'index'])->name('index');
        Route::get('{order}', [CustomerOrdersController::class, 'show'])->name('show');
        Route::post('{order}/cancel', [CustomerOrdersController::class, 'cancel'])->name('cancel');
        Route::post('{order}/confirm-receipt', [CustomerOrdersController::class, 'confirmReceipt'])->name('confirm-receipt');
    });

    Route::prefix('seller/stores/{store}/orders')->name('v1.seller.orders.')
        ->middleware('permission:'.Permissions::SELLER_PORTAL)
        ->group(function () {
            Route::get('/', [SellerOrdersController::class, 'index'])->name('index');
            Route::get('{sellerOrder}', [SellerOrdersController::class, 'show'])->name('show');
            Route::post('{sellerOrder}/status', [SellerOrdersController::class, 'status'])->name('status');
            Route::post('{sellerOrder}/cancel', [SellerOrdersController::class, 'cancel'])->name('cancel');
            Route::post('{sellerOrder}/items/{item}/cancel', [SellerOrdersController::class, 'cancelItem'])->name('items.cancel');
        });

    Route::prefix('admin')->name('v1.admin.')->group(function () {
        Route::middleware('permission:'.Permissions::ORDERS_VIEW_ALL)->group(function () {
            Route::get('orders', [AdminOrdersController::class, 'index'])->name('orders.index');
            Route::get('orders/{order}', [AdminOrdersController::class, 'show'])->name('orders.show');
        });
        Route::post('seller-orders/{sellerOrder}/status', [AdminOrdersController::class, 'sellerOrderStatus'])
            ->middleware('permission:'.Permissions::ORDERS_MANAGE)
            ->name('seller-orders.status');

        Route::middleware('permission:'.Permissions::PROMOTIONS_MANAGE)->group(function () {
            Route::get('coupons', [AdminOrdersController::class, 'coupons'])->name('coupons.index');
            Route::post('coupons', [AdminOrdersController::class, 'storeCoupon'])->name('coupons.store');
            Route::patch('coupons/{coupon}', [AdminOrdersController::class, 'updateCoupon'])->name('coupons.update');
        });
    });
});
