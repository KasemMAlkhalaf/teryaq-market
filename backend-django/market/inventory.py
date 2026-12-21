"""Stock held, released and used up for order lines (was Modules/Inventory ReservationService).

Every function expects to run inside a transaction and locks the inventory rows it touches
(SELECT ... FOR UPDATE), always in id order so two checkouts can't deadlock. The CHECK
constraint 0 <= reserved <= quantity is the last guard: even a bug here cannot oversell.
"""
from collections import defaultdict

from .models import Inventory, InventoryReservation


def lock(offer_ids):
    """The stock rows of these offers in active warehouses, locked: {offer_id: [rows]}."""
    rows = (Inventory.objects.select_for_update(of=("self",))
            .filter(seller_offer_id__in=list(offer_ids), warehouse__is_active=True).order_by("id"))
    grouped = defaultdict(list)
    for r in rows:
        grouped[r.seller_offer_id].append(r)
    return grouped


def available(rows):
    return int(sum(r.quantity - r.reserved for r in rows))


def reserve(item, rows, quantity):
    """Holds [quantity] for an order line across the offer's (locked) rows, fullest first."""
    if available(rows) < quantity:
        raise RuntimeError("reserve() called without enough stock; check availability under the lock first.")
    left = quantity
    for row in sorted(rows, key=lambda r: r.quantity - r.reserved, reverse=True):
        take = min(left, row.quantity - row.reserved)
        if take <= 0:
            continue
        row.reserved += take
        row.save()
        InventoryReservation.objects.create(inventory_id=row.id, order_item_id=item.id, quantity=take, status="active")
        left -= take
        if left == 0:
            break


def release(item, quantity=None):
    """Gives back [quantity] (default: all) of a line's held stock. Returns how many were released."""
    active = list(InventoryReservation.objects.filter(order_item_id=item.id, status="active").order_by("-id"))
    rows = {r.id: r for r in Inventory.objects.select_for_update().filter(id__in=[a.inventory_id for a in active]).order_by("id")}
    left = quantity if quantity is not None else sum(a.quantity for a in active)
    released = 0
    for reservation in active:
        if left <= 0:
            break
        take = min(left, reservation.quantity)
        row = rows[reservation.inventory_id]
        row.reserved -= take
        row.save()
        if take == reservation.quantity:
            reservation.status = "released"
            reservation.save()
        else:
            # Split: keep the rest active, record what went back.
            reservation.quantity -= take
            reservation.save()
            InventoryReservation.objects.create(inventory_id=row.id, order_item_id=item.id, quantity=take, status="released")
        left -= take
        released += take
    return released


def consume(item):
    """The parcel left the store: held units leave the stock for good."""
    active = list(InventoryReservation.objects.filter(order_item_id=item.id, status="active"))
    rows = {r.id: r for r in Inventory.objects.select_for_update().filter(id__in=[a.inventory_id for a in active]).order_by("id")}
    for reservation in active:
        row = rows[reservation.inventory_id]
        row.quantity -= reservation.quantity
        row.reserved -= reservation.quantity
        row.save()
        reservation.status = "consumed"
        reservation.save()
