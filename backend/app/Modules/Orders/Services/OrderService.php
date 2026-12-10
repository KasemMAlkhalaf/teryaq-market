<?php

namespace App\Modules\Orders\Services;

use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Services\ReservationService;
use App\Modules\Orders\Enums\SellerOrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Models\OrderStatusHistory;
use App\Modules\Orders\Models\SellerOrder;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Moves seller orders through their states, with the side effects each move
 * has on stock (cancel → release, ship → use up), the history, and the parent
 * order's status, totals and payment.
 */
class OrderService
{
    public function __construct(
        private readonly ReservationService $reservations,
        private readonly Audit $audit,
    ) {}

    /** @param string $actor customer | seller | admin | system */
    public function transition(SellerOrder $sellerOrder, SellerOrderStatus $next, string $actor, ?User $by = null, ?string $note = null): SellerOrder
    {
        return DB::transaction(function () use ($sellerOrder, $next, $actor, $by, $note) {
            $so = SellerOrder::whereKey($sellerOrder->id)->lockForUpdate()->firstOrFail();
            $from = $so->status;
            $order = $so->order;
            if ($order->payment_method !== 'cod' && $order->payment_status !== 'paid'
                && in_array($next, [SellerOrderStatus::Confirmed, SellerOrderStatus::Processing, SellerOrderStatus::Shipped], true)) {
                throw new DomainException('awaiting_payment', 'لم يُدفع الطلب بعد؛ لا تبدأ بتجهيزه قبل الدفع.', 409);
            }
            if (! $from->allows($actor, $next)) {
                throw new DomainException(
                    'invalid_transition',
                    "لا يمكن نقل الطلب من «{$from->label()}» إلى «{$next->label()}».",
                    409,
                    ['from' => $from->value, 'to' => $next->value],
                );
            }

            match ($next) {
                SellerOrderStatus::Cancelled => $so->items->each(fn (OrderItem $i) => $this->reservations->release($i)),
                SellerOrderStatus::Shipped => $so->items->each(fn (OrderItem $i) => $this->reservations->consume($i)),
                default => null,
            };

            $so->forceFill([
                'status' => $next,
                ...match ($next) {
                    SellerOrderStatus::Confirmed => ['confirmed_at' => now()],
                    SellerOrderStatus::Shipped => ['shipped_at' => now(), 'confirmed_at' => $so->confirmed_at ?? now()],
                    SellerOrderStatus::Delivered => ['delivered_at' => now()],
                    SellerOrderStatus::Completed => ['completed_at' => now()],
                    SellerOrderStatus::Cancelled => ['cancelled_at' => now(), 'cancelled_by' => $actor, 'cancel_reason' => $note],
                    default => [],
                },
            ])->save();

            $this->history($so, $from, $next, $actor, $by, $note);
            $so->order->refreshFromParts();
            if ($actor !== 'customer') {
                $this->audit->record('order.status_changed', $so, ['from' => $from->value, 'to' => $next->value, 'by' => $actor, 'note' => $note], $by);
            }

            return $so;
        });
    }

    /**
     * Partial fulfilment: the store can't supply [$quantity] of a line. That
     * stock is released and the totals shrink; if nothing is left the whole
     * seller order is cancelled.
     */
    public function cancelItem(SellerOrder $sellerOrder, OrderItem $item, int $quantity, string $actor, User $by, string $reason): SellerOrder
    {
        if ($item->seller_order_id !== $sellerOrder->id) {
            throw (new ModelNotFoundException)->setModel(OrderItem::class, [$item->id]);
        }

        return DB::transaction(function () use ($sellerOrder, $item, $quantity, $actor, $by, $reason) {
            $so = SellerOrder::whereKey($sellerOrder->id)->lockForUpdate()->firstOrFail();
            if (! in_array($so->status, [SellerOrderStatus::Pending, SellerOrderStatus::Confirmed, SellerOrderStatus::Processing], true)) {
                throw new DomainException('invalid_transition', 'لا يمكن تعديل طلب بعد شحنه.', 409);
            }
            $item->refresh();
            if ($quantity < 1 || $quantity > $item->activeQuantity()) {
                throw new DomainException('invalid_quantity', 'الكمية أكبر من المتبقي في هذا السطر.', 422, ['max' => $item->activeQuantity()]);
            }

            $this->reservations->release($item, $quantity);
            $item->forceFill(['cancelled_quantity' => $item->cancelled_quantity + $quantity])->save();
            $so->recalculate();
            $this->history($so, $so->status, $so->status, $actor, $by, "إلغاء {$quantity} من «{$item->name_ar}»: {$reason}");
            $this->audit->record('order.item_cancelled', $so, ['item_id' => $item->id, 'quantity' => $quantity, 'reason' => $reason], $by);

            if ($so->subtotal_minor === 0) {
                return $this->transition($so, SellerOrderStatus::Cancelled, $actor, $by, 'لم يبقَ شيء في الطلب: '.$reason);
            }
            $so->order->refreshFromParts();

            return $so;
        });
    }

    /** The customer cancels every part that may still be cancelled. */
    public function customerCancel(Order $order, User $customer, ?string $reason): Order
    {
        $cancellable = $order->sellerOrders()->get()->filter(fn (SellerOrder $so) => $so->status->allows('customer', SellerOrderStatus::Cancelled));
        if ($cancellable->isEmpty()) {
            throw new DomainException('not_cancellable', 'لا يمكن إلغاء الطلب الآن؛ بدأ المتجر بتجهيزه أو شحنه.', 409);
        }
        foreach ($cancellable as $so) {
            $this->transition($so, SellerOrderStatus::Cancelled, 'customer', $customer, $reason ?: 'ألغاه الزبون');
        }

        return $order->refresh();
    }

    /** The customer says the parcels arrived. */
    public function confirmReceipt(Order $order, User $customer): Order
    {
        $delivered = $order->sellerOrders()->where('status', SellerOrderStatus::Delivered)->get();
        if ($delivered->isEmpty()) {
            throw new DomainException('not_delivered', 'لم يُسلَّم أي جزء من الطلب بعد.', 409);
        }
        foreach ($delivered as $so) {
            $this->transition($so, SellerOrderStatus::Completed, 'customer', $customer);
        }

        return $order->refresh();
    }

    /** Scheduled: stores that never confirmed lose the order (stock goes back). */
    public function expireUnconfirmed(): int
    {
        $hours = (int) config('market.orders.confirm_within_hours');
        $count = 0;
        SellerOrder::where('status', SellerOrderStatus::Pending)->where('created_at', '<', now()->subHours($hours))
            ->each(function (SellerOrder $so) use (&$count) {
                $this->transition($so, SellerOrderStatus::Cancelled, 'system', null, 'لم يؤكد المتجر الطلب في الوقت المحدد');
                $count++;
            });

        return $count;
    }

    /** Scheduled: delivered orders complete on their own after a while. */
    public function autoComplete(): int
    {
        $days = (int) config('market.orders.auto_complete_after_days');
        $count = 0;
        SellerOrder::where('status', SellerOrderStatus::Delivered)->where('delivered_at', '<', now()->subDays($days))
            ->each(function (SellerOrder $so) use (&$count) {
                $this->transition($so, SellerOrderStatus::Completed, 'system');
                $count++;
            });

        return $count;
    }

    private function history(SellerOrder $so, SellerOrderStatus $from, SellerOrderStatus $to, string $actor, ?User $by, ?string $note): void
    {
        OrderStatusHistory::create([
            'order_id' => $so->order_id,
            'seller_order_id' => $so->id,
            'from_status' => $from->value,
            'to_status' => $to->value,
            'actor_id' => $by?->id,
            'actor_type' => $actor,
            'note' => $note !== null ? mb_substr($note, 0, 500) : null,
        ]);
    }
}
