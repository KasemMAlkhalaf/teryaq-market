<?php

namespace App\Modules\Payments;

use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\TeryaqBank\TeryaqBankClient;
use Illuminate\Support\Carbon;

/**
 * The customer pays from their Teryaq Bank wallet. At checkout a payment
 * request is created at the bank (inside the checkout transaction: if the
 * bank refuses or can't be reached, no order is placed). The app opens it
 * with the QR payload; the bank's signed webhook marks the order paid.
 * Stores can't start on an order until it is paid.
 */
class TeryaqPay implements PaymentProvider
{
    public function __construct(private readonly TeryaqBankClient $bank) {}

    public function method(): string
    {
        return 'teryaq_pay';
    }

    public function label(): string
    {
        return 'الدفع بمحفظة ترياق بنك';
    }

    public function start(Order $order): Payment
    {
        $remote = $this->bank->createPayment(
            $order->total_minor,
            $order->number,
            "طلب {$order->number} من ترياق ماركت",
            "market-order-{$order->id}",
        );

        return $order->payments()->create([
            'method' => 'teryaq_pay',
            'provider' => 'teryaq_bank',
            'status' => 'pending',
            'amount_minor' => $order->total_minor,
            'currency' => $order->currency,
            'reference' => $remote['id'],
            'expires_at' => Carbon::parse($remote['expires_at']),
        ]);
    }

    /** What the app opens to pay (the Teryaq Bank app handles this link). */
    public static function payload(string $reference): string
    {
        return 'teryaqpay://pay/'.$reference;
    }
}
