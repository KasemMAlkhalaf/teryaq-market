<?php

namespace App\Modules\Payments\TeryaqBank;

use App\Shared\Exceptions\DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Talks to the Teryaq Bank merchant API (a separate service, ADR-18).
 * The market is a merchant there: it authenticates with its API key and
 * receives signed webhooks. Nothing here touches card data; customers pay
 * inside the Teryaq Bank app.
 */
class TeryaqBankClient
{
    /** @return array<string, mixed> the payment object */
    public function createPayment(int $amountMinor, string $reference, string $description, string $idempotencyKey): array
    {
        return $this->send('post', 'merchant-api/payments', [
            'amount_minor' => $amountMinor,
            'reference' => $reference,
            'description' => mb_substr($description, 0, 140),
            'expires_in_minutes' => (int) config('services.teryaq_bank.payment_ttl_minutes'),
        ], $idempotencyKey);
    }

    /** @return array<string, mixed> the refund object */
    public function refund(string $paymentId, int $amountMinor, string $reason, string $idempotencyKey): array
    {
        return $this->send('post', "merchant-api/payments/$paymentId/refunds", [
            'amount_minor' => $amountMinor,
            'reason' => mb_substr($reason, 0, 255),
        ], $idempotencyKey);
    }

    public function cancel(string $paymentId): void
    {
        $this->send('post', "merchant-api/payments/$paymentId/cancel", []);
    }

    /**
     * Checks `Teryaq-Signature: t={unix},v1={hex}` = HMAC-SHA256(secret, "{t}.{body}")
     * and refuses signatures older than 5 minutes (replays).
     */
    public static function verifySignature(?string $header, string $body, string $secret, int $toleranceSeconds = 300): bool
    {
        if ($header === null || $secret === '' || ! preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $header, $m)) {
            return false;
        }
        if (abs(now()->getTimestamp() - (int) $m[1]) > $toleranceSeconds) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $m[1].'.'.$body, $secret), $m[2]);
    }

    /** @return array<string, mixed> */
    private function send(string $method, string $path, array $body, ?string $idempotencyKey = null): array
    {
        $cfg = config('services.teryaq_bank');
        try {
            /** @var Response $response */
            $response = Http::baseUrl(rtrim((string) $cfg['url'], '/').'/api/v1/')
                ->timeout((int) $cfg['timeout'])
                ->withToken((string) $cfg['api_key'])
                ->acceptJson()
                ->withHeaders($idempotencyKey ? ['Idempotency-Key' => $idempotencyKey] : [])
                ->$method($path, $body);
        } catch (ConnectionException) {
            throw new DomainException('payment_provider_unavailable', 'تعذّر الوصول إلى ترياق بنك. حاول بعد قليل أو اختر الدفع عند الاستلام.', 503);
        }

        if (! $response->successful()) {
            report(new \RuntimeException("Teryaq Bank {$path}: HTTP {$response->status()} ".$response->body()));
            throw new DomainException(
                'payment_provider_error',
                $response->json('error.message') ?? 'رفض ترياق بنك العملية.',
                502,
                ['provider_code' => $response->json('error.code')],
            );
        }

        return $response->json('data');
    }
}
