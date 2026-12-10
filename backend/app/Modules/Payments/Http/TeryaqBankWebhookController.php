<?php

namespace App\Modules\Payments\Http;

use App\Modules\Payments\OnlinePayments;
use App\Modules\Payments\TeryaqBank\TeryaqBankClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/v1/payments/teryaq-bank/webhook — events from Teryaq Bank.
 * Only correctly signed, recent requests are accepted; handling is
 * idempotent, so the bank's retries are harmless. 2xx tells the bank to
 * stop retrying.
 */
class TeryaqBankWebhookController
{
    public function __invoke(Request $request, OnlinePayments $payments): JsonResponse
    {
        $body = $request->getContent();
        if (! TeryaqBankClient::verifySignature($request->header('Teryaq-Signature'), $body, (string) config('services.teryaq_bank.webhook_secret'))) {
            return response()->json(['error' => ['code' => 'bad_signature', 'message' => 'Invalid signature.']], 400);
        }

        $event = json_decode($body, true);
        $data = $event['data'] ?? [];

        match ($event['type'] ?? null) {
            'payment.succeeded' => $payments->paid((string) $data['id'], (int) $data['amount_minor']),
            'payment.expired' => $payments->failed((string) $data['id'], 'انتهت مهلة الدفع بترياق بنك'),
            'payment.cancelled' => $payments->failed((string) $data['id'], 'أُلغي طلب الدفع'),
            default => null, // refund.succeeded etc.: we started those ourselves
        };

        return response()->json(['received' => true]);
    }
}
