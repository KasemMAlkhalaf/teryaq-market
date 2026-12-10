<?php

use App\Modules\Identity\Http\Controllers\AccountController;
use App\Modules\Identity\Http\Controllers\AddressController;
use App\Modules\Identity\Http\Controllers\AdminRolesController;
use App\Modules\Identity\Http\Controllers\AdminUsersController;
use App\Modules\Identity\Http\Controllers\AuthController;
use App\Modules\Identity\Permissions;
use App\Shared\Http\Controllers\AuditLogController;
use Illuminate\Support\Facades\Route;

// Loaded under /api/v1 by the ModuleServiceProvider. Route names start with "v1.".

Route::prefix('auth')->name('v1.auth.')->group(function () {
    // Per-IP and per-phone limits against guessing and spam.
    Route::middleware('throttle:auth')->group(function () {
        Route::post('register', [AuthController::class, 'register'])->name('register');
        Route::post('login', [AuthController::class, 'login'])->name('login');
        Route::post('password/forgot', [AccountController::class, 'forgotPassword'])->name('password.forgot');
        Route::post('password/reset', [AccountController::class, 'resetPassword'])->name('password.reset');
    });

    Route::middleware(['auth:sanctum', 'active'])->group(function () {
        Route::get('me', [AuthController::class, 'me'])->name('me');
        Route::patch('me', [AccountController::class, 'updateProfile'])->name('profile');
        Route::post('logout', [AuthController::class, 'logout'])->name('logout');
        Route::post('logout-all', [AuthController::class, 'logoutAll'])->name('logout-all');
        Route::post('password/change', [AccountController::class, 'changePassword'])->name('password.change');
    });
});

Route::prefix('me/addresses')->name('v1.addresses.')->middleware(['auth:sanctum', 'active'])->group(function () {
    Route::get('/', [AddressController::class, 'index'])->name('index');
    Route::post('/', [AddressController::class, 'store'])->name('store');
    Route::patch('{address}', [AddressController::class, 'update'])->name('update');
    Route::delete('{address}', [AddressController::class, 'destroy'])->name('destroy');
});

Route::prefix('auth')->name('v1.auth.')->group(function () {
    Route::middleware(['auth:sanctum', 'active'])->group(function () {

        Route::middleware('throttle:otp')->group(function () {
            Route::post('phone/send-code', [AccountController::class, 'sendPhoneCode'])->name('phone.send');
            Route::post('phone/verify', [AccountController::class, 'verifyPhone'])->name('phone.verify');
        });
    });
});

Route::prefix('admin')->name('v1.admin.')->middleware(['auth:sanctum', 'active'])->group(function () {
    Route::middleware('permission:'.Permissions::USERS_VIEW)->group(function () {
        Route::get('roles', AdminRolesController::class)->name('roles');
        Route::get('users', [AdminUsersController::class, 'index'])->name('users.index');
        Route::get('users/{user}', [AdminUsersController::class, 'show'])->name('users.show');
    });

    Route::middleware('permission:'.Permissions::USERS_MANAGE)->group(function () {
        Route::post('users/{user}/suspend', [AdminUsersController::class, 'suspend'])->name('users.suspend');
        Route::post('users/{user}/unsuspend', [AdminUsersController::class, 'unsuspend'])->name('users.unsuspend');
        Route::post('users/{user}/roles', [AdminUsersController::class, 'grantRole'])->name('users.roles.grant');
        Route::delete('users/{user}/roles/{role}', [AdminUsersController::class, 'revokeRole'])->name('users.roles.revoke');
    });

    Route::get('audit-logs', AuditLogController::class)
        ->middleware('permission:'.Permissions::AUDIT_VIEW)
        ->name('audit-logs');
});
