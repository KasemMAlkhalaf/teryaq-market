<?php

namespace App\Modules\Payments;

use App\Modules\Orders\Enums\SellerOrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\SellerOrder;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\TeryaqBank\TeryaqBankClient;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Keeps online (Teryaq Bank) payments in step with their orders:
 *
 * - paid():   the bank says the customer paid → the order is paid and the
 *             stores may start.
 * - failed(): the request expired or was cancelled unpaid → the order is
 *             cancelled and its stock released.
 * - reconcile(): after any cancellation (whole order, a store's part, or a
 *             few items) the money that is no longer owed goes back to the
 *             customer as a refund at the bank. Refund keys are derived from
 *             the running total, so retries never refund twice.
 */
class OnlinePayments
{
    public function __construct(
        private readonly TeryaqBankClient $bank,
        private readonly Audit $audit,
    ) {}

    public function paid(string $reference, int $amountMinor): ?Payment
    {
        return DB::transaction(function () use ($reference, $amountMinor) {
            $payment = Payment::where('provider', 'teryaq_bank')->where('reference', $reference)->lockForUpdate()->first();
            if ($payment === null) {
                return null;
            }
            // 'cancelled' here means the order was cancelled while the customer
            // was already paying: record the payment, and the reconcile below
            // refunds it in full.
            if (! in_array($payment->status, ['pending', 'cancelled'], true)) {
                return $payment; // a repeated webhook
            }
            if ($amountMinor !== $payment->amount_minor) {
                throw new DomainException('amount_mismatch', 'المبلغ المدفوع لا يطابق الطلب.', 422);
            }
            $payment->forceFill(['status' => 'paid', 'paid_minor' => $amountMinor, 'paid_at' => now()])->save();
            $order = $payment->order;
            $this->audit->record('payment.paid', $order, ['reference' => $reference, 'amount_minor' => $amountMinor]);
            // An order cancelled while the customer was paying is refunded at once.
            $order->refreshFromParts();

            return $payment;
        });
    }

    public function failed(string $reference, string $why): ?Payment
    {
        return DB::transaction(function () use ($reference, $why) {
            $payment = Payment::where('provider', 'teryaq_bank')->where('reference', $reference)->lockForUpdate()->first();
            if ($payment === null || $payment->status !== 'pending') {
                return $payment;
            }
            $payment->forceFill(['status' => 'failed'])->save();
            $order = $payment->order;
            $orders = app(OrderService::class);
            $order->sellerOrders()->where('status', SellerOrderStatus::Pending)->get()
                ->each(fn (SellerOrder $so) => $orders->transition($so, SellerOrderStatus::Cancelled, 'system', null, $why));
            $this->audit->record('payment.failed', $order, ['reference' => $reference, 'why' => $why]);

            return $payment;
        });
    }

    /** Called by Order::refreshFromParts() for online payments. */
    public function reconcile(Order $order, Payment $payment, bool $orderCancelled): void
    {
        if ($payment->status === 'pending' && $orderCancelled) {
            $payment->forceFill(['status' => 'cancelled'])->save();
            try {
                $this->bank->cancel($payment->reference);
            } catch (DomainException $e) {
                report($e); // it expires at the bank anyway
            }

            return;
        }
        if (! in_array($payment->status, ['paid', 'refunded'], true)) {
            return;
        }

        $stillOwed = $orderCancelled ? 0 : $order->total_minor;
        $due = $payment->paid_minor - $payment->refunded_minor - $stillOwed;
        if ($due <= 0) {
            return;
        }
        $refundedAfter = $payment->refunded_minor + $due;
        // Throws if the bank refuses: the cancellation that caused it rolls back.
        $this->bank->refund($payment->reference, $due, "استرداد من الطلب {$order->number}", "market-refund-{$payment->id}-{$refundedAfter}");
        $payment->forceFill([
            'refunded_minor' => $refundedAfter,
            'status' => $refundedAfter >= $payment->paid_minor ? 'refunded' : 'paid',
        ])->save();
        $this->audit->record('payment.refunded', $order, ['amount_minor' => $due, 'reference' => $payment->reference]);
    }
}
