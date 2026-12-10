<?php

use App\Modules\Payments\Http\TeryaqBankWebhookController;
use Illuminate\Support\Facades\Route;

// Signed events from Teryaq Bank (no user token; the signature is the auth).
Route::post('payments/teryaq-bank/webhook', TeryaqBankWebhookController::class)
    ->withoutMiddleware('throttle:api')
    ->name('v1.payments.teryaq-bank.webhook');
