<?php

use App\Modules\Analytics\Http\Controllers\ReportsController;
use App\Modules\Identity\Permissions;
use Illuminate\Support\Facades\Route;

// Loaded under /api/v1 by the ModuleServiceProvider.

Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::get('seller/stores/{store}/reports', [ReportsController::class, 'store'])
        ->middleware('permission:'.Permissions::SELLER_PORTAL)
        ->name('v1.seller.reports');

    Route::prefix('admin')->name('v1.admin.')->group(function () {
        Route::get('reports', [ReportsController::class, 'marketplace'])
            ->middleware('permission:'.Permissions::FINANCE_VIEW)
            ->name('reports');
        // Work queues for the admin home page; any staff member may see them.
        Route::get('queues', [ReportsController::class, 'queues'])
            ->middleware('permission:'.Permissions::USERS_VIEW)
            ->name('queues');
    });
});
