<?php

namespace App\Modules\Payments;

use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\Payment;

/**
 * The customer pays the courier in cash. The payment stays pending until
 * every part of the order is delivered (Order::refreshFromParts()).
 */
class CashOnDelivery implements PaymentProvider
{
    public function method(): string
    {
        return 'cod';
    }

    public function label(): string
    {
        return 'الدفع نقداً عند الاستلام';
    }

    public function start(Order $order): Payment
    {
        return $order->payments()->create([
            'method' => 'cod',
            'provider' => 'cash_on_delivery',
            'status' => 'pending',
            'amount_minor' => $order->total_minor,
            'currency' => $order->currency,
        ]);
    }
}
