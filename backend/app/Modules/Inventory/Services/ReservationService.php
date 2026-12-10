<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\InventoryReservation;
use App\Modules\Orders\Models\OrderItem;
use Illuminate\Support\Collection;
use LogicException;

/**
 * Holds, releases and uses up stock. Every method expects to run inside a
 * transaction and locks the inventory rows it touches (SELECT ... FOR
 * UPDATE), always in id order so two checkouts can't deadlock. The CHECK
 * constraint 0 <= reserved <= quantity is the last guard: even a bug here
 * cannot oversell.
 */
class ReservationService
{
    /**
     * Locks the stock rows of these offers, in a fixed order.
     *
     * @param  list<int>  $offerIds
     * @return Collection<int, Collection<int, InventoryItem>> rows by offer id
     */
    public function lock(array $offerIds): Collection
    {
        return InventoryItem::whereIn('seller_offer_id', $offerIds)
            ->whereHas('warehouse', fn ($q) => $q->where('is_active', true))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->groupBy('seller_offer_id');
    }

    /** @param Collection<int, InventoryItem> $rows locked rows of one offer */
    public static function available(Collection $rows): int
    {
        return (int) $rows->sum(fn (InventoryItem $r) => $r->quantity - $r->reserved);
    }

    /**
     * Reserves [$quantity] for an order line across the offer's (locked)
     * rows, fullest first.
     *
     * @param  Collection<int, InventoryItem>  $rows
     */
    public function reserve(OrderItem $item, Collection $rows, int $quantity): void
    {
        if (self::available($rows) < $quantity) {
            throw new LogicException('reserve() called without enough stock; check availability under the lock first.');
        }
        $left = $quantity;
        foreach ($rows->sortByDesc(fn ($r) => $r->quantity - $r->reserved) as $row) {
            $take = min($left, $row->quantity - $row->reserved);
            if ($take <= 0) {
                continue;
            }
            $row->forceFill(['reserved' => $row->reserved + $take])->save();
            InventoryReservation::create(['inventory_id' => $row->id, 'order_item_id' => $item->id, 'quantity' => $take, 'status' => 'active']);
            $left -= $take;
            if ($left === 0) {
                break;
            }
        }
    }

    /** Gives back [$quantity] (default: all) of a line's held stock. Returns how many were released. */
    public function release(OrderItem $item, ?int $quantity = null): int
    {
        $active = $item->reservations()->where('status', 'active')->orderByDesc('id')->get();
        $rows = InventoryItem::whereIn('id', $active->pluck('inventory_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $left = $quantity ?? (int) $active->sum('quantity');
        $released = 0;

        foreach ($active as $reservation) {
            if ($left <= 0) {
                break;
            }
            $take = min($left, $reservation->quantity);
            $row = $rows[$reservation->inventory_id];
            $row->forceFill(['reserved' => $row->reserved - $take])->save();

            if ($take === $reservation->quantity) {
                $reservation->forceFill(['status' => 'released'])->save();
            } else {
                // Split: keep the rest active, record what went back.
                $reservation->forceFill(['quantity' => $reservation->quantity - $take])->save();
                InventoryReservation::create(['inventory_id' => $row->id, 'order_item_id' => $item->id, 'quantity' => $take, 'status' => 'released']);
            }
            $left -= $take;
            $released += $take;
        }

        return $released;
    }

    /** The parcel left the store: held units leave the stock for good. */
    public function consume(OrderItem $item): void
    {
        $active = $item->reservations()->where('status', 'active')->get();
        $rows = InventoryItem::whereIn('id', $active->pluck('inventory_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($active as $reservation) {
            $row = $rows[$reservation->inventory_id];
            $row->forceFill([
                'quantity' => $row->quantity - $reservation->quantity,
                'reserved' => $row->reserved - $reservation->quantity,
            ])->save();
            $reservation->forceFill(['status' => 'consumed'])->save();
        }
    }
}
