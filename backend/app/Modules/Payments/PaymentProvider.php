<?php

namespace App\Modules\Payments;

use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\Payment;

/**
 * A way to pay. Cash on delivery is the only one for now; licensed online
 * providers plug in here later. start() runs inside the checkout
 * transaction: throwing a PaymentFailed rolls the whole order back,
 * reservations included.
 */
interface PaymentProvider
{
    /** e.g. "cod" */
    public function method(): string;

    public function label(): string;

    /** Records the payment for a new order. */
    public function start(Order $order): Payment;
}
