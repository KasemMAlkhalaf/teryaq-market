"""Checkout and orders (was Modules/Checkout + Modules/Orders).

Cart -> order in one transaction: validate, verify prices and availability, reserve stock, create
the parent order and one seller order per store, start the payment, empty the cart. Safe to retry:
the same Idempotency-Key from the same customer returns the order already placed.

A seller order moves:  pending -> confirmed -> processing -> shipped -> delivered -> completed,
and pending/confirmed/processing -> cancelled. The parent order's status, totals and payment are
always derived from its parts.
"""
import random
import re
from datetime import timedelta

from django.db import IntegrityError, transaction
from django.db.models import Count, F, Q

from . import payments
from .catalog import visible_offers, with_available, available_quantity
from .conf import cfg
from .identity import (ORDERS_MANAGE, ORDERS_VIEW_ALL, PROMOTIONS_MANAGE, SELLER_PORTAL, _strip_tags,
                       address_one_line, address_snapshot)
from .inventory import available as stock_available, consume, lock, release, reserve
from .models import (Cart, CartItem, Coupon, CouponRedemption, Order, OrderItem, OrderStatusHistory, Payment,
                     ProductImage, SellerOffer, SellerOrder, Store, User, UserAddress)
from .search import normalize
from .sellers import PROCESS_ORDERS, authorize, commission_rate_bp
from .shared import audit, images, phone
from .shared.clock import app_tz, iso, now, parse_date
from .shared.errors import DomainError, NotFound
from .shared.http import endpoint, get_or_404, header, inputs, int_id, route
from .shared.responses import Page, created, ok
from .shared.validation import validate

# ---------------------------------------------------------------- statuses

ORDER_LABELS = {
    "placed": "تم الطلب",
    "processing": "قيد التنفيذ",
    "shipped": "في الطريق",
    "delivered": "تم التسليم",
    "completed": "مكتمل",
    "cancelled": "ملغى",
}

SELLER_STATUSES = ["pending", "confirmed", "processing", "shipped", "delivered", "completed", "cancelled"]

SELLER_LABELS = {
    "pending": "بانتظار تأكيد المتجر",
    "confirmed": "تم التأكيد",
    "processing": "قيد التجهيز",
    "shipped": "في الطريق إليك",
    "delivered": "تم التسليم",
    "completed": "مكتمل",
    "cancelled": "ملغى",
}

_MOVES = {
    "pending": ["confirmed", "cancelled"],
    "confirmed": ["processing", "shipped", "cancelled"],
    "processing": ["shipped", "cancelled"],
    "shipped": ["delivered"],
    "delivered": ["completed"],
    "completed": [],
    "cancelled": [],
}

STEPS = {"pending": 0, "confirmed": 1, "processing": 1, "shipped": 2, "delivered": 3, "completed": 3, "cancelled": -1}

PAYMENT_LABELS = {
    "pending": "بانتظار الدفع عند الاستلام",
    "paid": "مدفوع",
    "failed": "فشل الدفع",
    "cancelled": "ملغى",
    "refunded": "مسترد",
}


def can_become(current, nxt):
    return nxt in _MOVES[current]


def allows(current, actor, nxt):
    """Who may make each move: customer | seller | admin | system."""
    if not can_become(current, nxt):
        return False
    if actor == "admin":
        return True
    if actor == "seller":
        # The store runs fulfilment.
        return nxt != "completed"
    if actor == "customer":
        # Cancel before the store starts preparing; confirm the parcel arrived.
        return (nxt == "cancelled" and current in ("pending", "confirmed")) or (current == "delivered" and nxt == "completed")
    if actor == "system":
        # Unconfirmed orders expire; delivered orders complete on their own.
        return (current == "pending" and nxt == "cancelled") or (current == "delivered" and nxt == "completed")
    return False


def order_status_from_parts(parts):
    active = [s for s in parts if s != "cancelled"]
    if not active:
        return "cancelled"

    def every(*allowed):
        return all(s in allowed for s in active)

    if every("completed"):
        return "completed"
    if every("delivered", "completed"):
        return "delivered"
    if every("shipped", "delivered", "completed"):
        return "shipped"
    if every("pending"):
        return "placed"
    return "processing"


def laravel_date(dt):
    """A datetime cast serialised by Eloquent's toArray(): 2026-12-21T10:00:00.000000Z."""
    if dt is None:
        return None
    from zoneinfo import ZoneInfo
    utc = dt.replace(tzinfo=app_tz()).astimezone(ZoneInfo("UTC"))
    return utc.strftime("%Y-%m-%dT%H:%M:%S.000000Z")


def _first_image_paths(product_ids):
    out = {}
    for pid, path in ProductImage.objects.filter(product_id__in=list(product_ids)).order_by("sort_order", "id").values_list("product_id", "path"):
        out.setdefault(pid, path)
    return out


# ---------------------------------------------------------------- coupons & delivery

def discount_for(coupon, subtotal):
    d = subtotal * coupon.value // 100 if coupon.type == "percent" else coupon.value
    if coupon.max_discount_minor is not None:
        d = min(d, coupon.max_discount_minor)
    return max(0, min(d, subtotal))


def apply_coupon(code, user, subtotal, lock_row=False):
    qs = Coupon.objects.filter(code=code.strip().upper())
    coupon = (qs.select_for_update() if lock_row else qs).first()

    def fail(why):
        raise DomainError("coupon_invalid", why, 422, {"coupon_code": code})

    t = now()
    if coupon is None or not coupon.is_active:
        fail("كود الخصم غير صحيح.")
    if coupon.starts_at and coupon.starts_at > t:
        fail("كود الخصم لم يبدأ بعد.")
    if coupon.ends_at and coupon.ends_at < t:
        fail("انتهت صلاحية كود الخصم.")
    if coupon.usage_limit is not None and coupon.used_count >= coupon.usage_limit:
        fail("نفدت مرات استخدام كود الخصم.")
    if CouponRedemption.objects.filter(coupon_id=coupon.id, user_id=user.id).count() >= coupon.per_user_limit:
        fail("استخدمت هذا الكود من قبل.")
    if subtotal < coupon.min_subtotal_minor:
        fail("الحد الأدنى للطلب مع هذا الكود " + f"{coupon.min_subtotal_minor // 100:,}" + " ل.س.")
    return coupon, discount_for(coupon, subtotal)


def delivery_for(store, city, subtotal, handling_days):
    """One price within the store's city, another between cities, free above a threshold."""
    c = cfg("delivery")
    same = normalize(store.city) == normalize(city)
    price = c["same_city_minor"] if same else c["other_city_minor"]
    if c["free_over_minor"] is not None and subtotal >= c["free_over_minor"]:
        price = 0
    return {"shipping_minor": price, "days": handling_days + (c["same_city_days"] if same else c["other_city_days"]), "same_city": same}


# ---------------------------------------------------------------- checkout

def _cart_items(user):
    cart = Cart.objects.filter(user_id=user.id).first()
    return list(CartItem.objects.filter(cart_id=cart.id).order_by("id")) if cart else []


def _address(user, address_id, required):
    if address_id is None:
        if required:
            raise DomainError("address_required", "اختر عنوان التوصيل.", 422)
        return UserAddress.objects.filter(user_id=user.id, is_default=True).first()
    a = UserAddress.objects.filter(user_id=user.id, pk=address_id).first()
    if a is None:
        raise NotFound()
    return a


def _quote(user, items, address, coupon_code, available_for, lock_rows):
    """Prices, delivery and discount per store."""
    ids = [i.seller_offer_id for i in items]
    offers = {o.id: o for o in SellerOffer.objects.filter(id__in=ids).select_related("store", "store__seller", "product_variant")}
    visible = set(visible_offers().filter(id__in=ids).values_list("id", flat=True))
    from .models import Product
    products = {p.id: p for p in Product.objects.filter(id__in=[o.product_variant.product_id for o in offers.values()])}
    first_images = _first_image_paths(products)

    problems = []
    by_store = {}
    for item in items:
        offer = offers.get(item.seller_offer_id)
        available = available_for(item.seller_offer_id)
        product = products.get(offer.product_variant.product_id) if offer else None
        if offer is None or offer.id not in visible or product is None or product.status != "active":
            problem = "unavailable"
        elif available <= 0:
            problem = "out_of_stock"
        elif available < item.quantity:
            problem = "not_enough_stock"
        else:
            problem = None
        if problem:
            problems.append({"cart_item_id": item.id, "offer_id": item.seller_offer_id, "problem": problem, "available": max(0, available)})
            continue
        offer.product = product
        offer.image_path = first_images.get(product.id)
        by_store.setdefault(offer.store_id, []).append({"offer": offer, "quantity": item.quantity, "cart_item_id": item.id})

    groups = []
    for lines in by_store.values():
        store = lines[0]["offer"].store
        subtotal = sum(l["offer"].price_minor * l["quantity"] for l in lines)
        handling = max(l["offer"].handling_days for l in lines)
        delivery = delivery_for(store, address.city, subtotal, handling) if address else {"shipping_minor": 0, "days": handling, "same_city": True}
        groups.append({
            "store": store,
            "lines": lines,
            "subtotal_minor": subtotal,
            "shipping_minor": delivery["shipping_minor"],
            "delivery_days": delivery["days"],
            "discount_minor": 0,
        })

    subtotal = sum(g["subtotal_minor"] for g in groups)
    coupon, discount, coupon_error = None, 0, None
    if coupon_code is not None and coupon_code != "" and groups:
        try:
            coupon, discount = apply_coupon(coupon_code, user, subtotal, lock_rows)
        except DomainError as e:
            if lock_rows:
                raise
            coupon_error = e.message

    # Share the discount across stores by subtotal; the last takes the rounding.
    left = discount
    for i, g in enumerate(groups):
        share = left if i == len(groups) - 1 else discount * g["subtotal_minor"] // max(1, subtotal)
        g["discount_minor"] = share
        g["total_minor"] = g["subtotal_minor"] - share + g["shipping_minor"]
        left -= share

    shipping = sum(g["shipping_minor"] for g in groups)
    return {
        "groups": groups,
        "problems": problems,
        "coupon": coupon,
        "coupon_error": coupon_error,
        "address": address,
        "totals": {
            "subtotal_minor": subtotal,
            "discount_minor": discount,
            "shipping_minor": shipping,
            "total_minor": subtotal - discount + shipping,
            "currency": cfg("currency"),
        },
    }


def preview(user, address_id, coupon_code):
    address = _address(user, address_id, False)
    items = _cart_items(user)
    live = {o.id: available_quantity(o) for o in with_available(visible_offers().filter(id__in=[i.seller_offer_id for i in items]))}
    return _quote(user, items, address, coupon_code, lambda oid: live.get(oid, 0), False)


_ALPHABET = "23456789ABCDEFGHJKLMNPQRSTUVWXYZ"


def _number():
    """TM-261116-7K3QX9: date, then 6 characters that can't be confused (no 0/O, 1/I)."""
    rng = random.SystemRandom()
    while True:
        n = "TM-" + now().strftime("%y%m%d") + "-" + "".join(rng.choice(_ALPHABET) for _ in range(6))
        if not Order.objects.filter(number=n).exists():
            return n


def place(user, data, key):
    """Returns (order, created_now)."""
    existing = Order.objects.filter(user_id=user.id, idempotency_key=key).first()
    if existing:
        return existing, False
    prov = payments.provider(data["payment_method"])
    try:
        with transaction.atomic():
            order = _place_locked(user, data, key, prov)
    except IntegrityError:
        # The same key raced in from a double tap: the other request won.
        existing = Order.objects.filter(user_id=user.id, idempotency_key=key).first()
        if existing:
            return existing, False
        raise
    return order, True


def _place_locked(user, data, key, prov):
    # One checkout per customer at a time.
    Cart.objects.select_for_update().filter(user_id=user.id).first()
    address = _address(user, data.get("address_id"), True)
    items = _cart_items(user)
    if not items:
        raise DomainError("cart_empty", "السلة فارغة.", 422)

    # Lock every stock row involved, in id order, then decide.
    stock = lock([i.seller_offer_id for i in items])
    quote = _quote(user, items, address, data.get("coupon_code"), lambda oid: stock_available(stock.get(oid, [])), True)

    if quote["problems"]:
        raise DomainError("cart_changed", "تغيّرت السلة: بعض المنتجات لم تعد متوفرة بالكمية المطلوبة.", 409, {"problems": quote["problems"]})
    if data.get("expected_total_minor") is not None and int(data["expected_total_minor"]) != quote["totals"]["total_minor"]:
        raise DomainError("totals_changed", "تغيّر المجموع منذ عرضه. راجع الطلب وأكّد من جديد.", 409, {"total_minor": quote["totals"]["total_minor"]})

    t = now()
    coupon = quote["coupon"]
    order = Order.objects.create(
        number=_number(), user_id=user.id, status="placed", address=address_snapshot(address),
        delivery_method="standard", payment_method=prov.method, payment_status="pending", currency=cfg("currency"),
        subtotal_minor=quote["totals"]["subtotal_minor"], discount_minor=quote["totals"]["discount_minor"],
        shipping_minor=quote["totals"]["shipping_minor"], total_minor=quote["totals"]["total_minor"],
        coupon_id=coupon.id if coupon else None, coupon_code=coupon.code if coupon else None,
        notes=data.get("notes"), idempotency_key=key, placed_at=t,
    )

    for i, group in enumerate(quote["groups"]):
        store = group["store"]
        bp = commission_rate_bp(store.seller)
        commission = int(php_round(group["subtotal_minor"] * bp / 10000))
        so = SellerOrder.objects.create(
            order_id=order.id, store_id=store.id, seller_id=store.seller_id, number=f"{order.number}-{i + 1}",
            status="pending", subtotal_minor=group["subtotal_minor"], discount_minor=group["discount_minor"],
            shipping_minor=group["shipping_minor"], total_minor=group["total_minor"], commission_bp=bp,
            commission_minor=commission,
            # The marketplace pays for coupons; the seller gets the full price.
            seller_payable_minor=group["subtotal_minor"] - commission + group["shipping_minor"],
            estimated_delivery_date=(t + timedelta(days=group["delivery_days"])).date(),
        )
        for line in group["lines"]:
            offer = line["offer"]
            variant = offer.product_variant
            item = OrderItem.objects.create(
                seller_order_id=so.id, seller_offer_id=offer.id, product_id=variant.product_id,
                product_variant_id=variant.id, name_ar=offer.product.name_ar, variant_title=variant.title_ar,
                sku=variant.sku, image_path=offer.image_path, unit_price_minor=offer.price_minor,
                quantity=line["quantity"], warranty_months=offer.warranty_months,
            )
            reserve(item, stock.get(offer.id), line["quantity"])
        OrderStatusHistory.objects.create(order_id=order.id, seller_order_id=so.id, from_status=None,
                                          to_status="pending", actor_id=user.id, actor_type="customer")

    if coupon:
        Coupon.objects.filter(pk=coupon.id).update(used_count=F("used_count") + 1, updated_at=now())
        CouponRedemption.objects.create(coupon_id=coupon.id, user_id=user.id, order_id=order.id,
                                        discount_minor=quote["totals"]["discount_minor"], created_at=now())

    # Inside the transaction: a provider that fails rolls everything back.
    prov.start(order)

    CartItem.objects.filter(id__in=[i.id for i in items]).delete()
    audit.record("order.placed", order, {"total_minor": order.total_minor, "stores": len(quote["groups"]),
                                         "payment_method": prov.method}, user)
    return order


def php_round(x):
    """PHP round(): halves away from zero."""
    from decimal import ROUND_HALF_UP, Decimal
    return int(Decimal(repr(x)).quantize(Decimal(1), rounding=ROUND_HALF_UP))


# ---------------------------------------------------------------- order service

def refresh_from_parts(order):
    """Re-derives status, totals and payment state from the seller orders. Returns the fresh order."""
    order = Order.objects.get(pk=order.pk)
    parts = list(SellerOrder.objects.filter(order_id=order.id).order_by("id"))
    active = [p for p in parts if p.status != "cancelled"]
    order.status = order_status_from_parts([p.status for p in parts])
    order.subtotal_minor = sum(p.subtotal_minor for p in active)
    order.discount_minor = sum(p.discount_minor for p in active)
    order.shipping_minor = sum(p.shipping_minor for p in active)
    order.total_minor = sum(p.total_minor for p in active)

    payment = Payment.objects.filter(order_id=order.id).order_by("-id").first()
    if payment and payment.method != "cod":
        # Online: status comes from the bank's webhooks; what is no longer owed is refunded.
        payments.reconcile(order, payment, order.status == "cancelled")
        order.payment_status = payment.status
        order.save()
        return order
    if payment:
        if order.status == "cancelled":
            status = "cancelled"
        elif order.status in ("delivered", "completed"):
            # Cash on delivery: paid once every remaining part is delivered.
            status = "paid"
        else:
            status = payment.status
        if status != payment.status or payment.amount_minor != order.total_minor:
            if status == "paid" and payment.paid_at is None:
                payment.paid_at = now()
            payment.status = status
            payment.amount_minor = order.total_minor
            payment.save()
        order.payment_status = status
    order.save()
    return order


def recalculate(so):
    """Money after items were (partly) cancelled; the coupon share shrinks with the subtotal."""
    subtotal = sum(i.unit_price_minor * (i.quantity - i.cancelled_quantity) for i in OrderItem.objects.filter(seller_order_id=so.id))
    discount = so.discount_minor * subtotal // so.subtotal_minor if so.subtotal_minor > 0 else 0
    shipping = so.shipping_minor if subtotal > 0 else 0
    commission = php_round(subtotal * so.commission_bp / 10000)
    so.subtotal_minor = subtotal
    so.discount_minor = min(discount, subtotal)
    so.shipping_minor = shipping
    so.total_minor = subtotal - min(discount, subtotal) + shipping
    so.commission_minor = commission
    so.seller_payable_minor = subtotal - commission + shipping
    so.save()


def _history(so, frm, to, actor, by, note):
    OrderStatusHistory.objects.create(order_id=so.order_id, seller_order_id=so.id, from_status=frm, to_status=to,
                                      actor_id=by.id if by else None, actor_type=actor,
                                      note=note[:500] if note is not None else None)


def transition(seller_order, nxt, actor, by=None, note=None):
    with transaction.atomic():
        so = SellerOrder.objects.select_for_update().get(pk=seller_order.pk)
        frm = so.status
        order = Order.objects.get(pk=so.order_id)
        if order.payment_method != "cod" and order.payment_status != "paid" and nxt in ("confirmed", "processing", "shipped"):
            raise DomainError("awaiting_payment", "لم يُدفع الطلب بعد؛ لا تبدأ بتجهيزه قبل الدفع.", 409)
        if not allows(frm, actor, nxt):
            raise DomainError("invalid_transition", f"لا يمكن نقل الطلب من «{SELLER_LABELS[frm]}» إلى «{SELLER_LABELS[nxt]}».",
                              409, {"from": frm, "to": nxt})

        items = list(OrderItem.objects.filter(seller_order_id=so.id).order_by("id"))
        if nxt == "cancelled":
            for i in items:
                release(i)
        elif nxt == "shipped":
            for i in items:
                consume(i)

        t = now()
        so.status = nxt
        if nxt == "confirmed":
            so.confirmed_at = t
        elif nxt == "shipped":
            so.shipped_at = t
            so.confirmed_at = so.confirmed_at or t
        elif nxt == "delivered":
            so.delivered_at = t
        elif nxt == "completed":
            so.completed_at = t
        elif nxt == "cancelled":
            so.cancelled_at = t
            so.cancelled_by = actor
            so.cancel_reason = note
        so.save()

        _history(so, frm, nxt, actor, by, note)
        refresh_from_parts(order)
        if actor != "customer":
            audit.record("order.status_changed", so, {"from": frm, "to": nxt, "by": actor, "note": note}, by)
        return so


def cancel_item(seller_order, item, quantity, actor, by, reason):
    """Partial fulfilment: the store can't supply [quantity] of a line."""
    if item.seller_order_id != seller_order.id:
        raise NotFound()
    with transaction.atomic():
        so = SellerOrder.objects.select_for_update().get(pk=seller_order.pk)
        if so.status not in ("pending", "confirmed", "processing"):
            raise DomainError("invalid_transition", "لا يمكن تعديل طلب بعد شحنه.", 409)
        item = OrderItem.objects.get(pk=item.pk)
        active = item.quantity - item.cancelled_quantity
        if quantity < 1 or quantity > active:
            raise DomainError("invalid_quantity", "الكمية أكبر من المتبقي في هذا السطر.", 422, {"max": active})

        release(item, quantity)
        item.cancelled_quantity += quantity
        item.save()
        recalculate(so)
        _history(so, so.status, so.status, actor, by, f"إلغاء {quantity} من «{item.name_ar}»: {reason}")
        audit.record("order.item_cancelled", so, {"item_id": item.id, "quantity": quantity, "reason": reason}, by)

        if so.subtotal_minor == 0:
            return transition(so, "cancelled", actor, by, "لم يبقَ شيء في الطلب: " + reason)
        refresh_from_parts(Order(pk=so.order_id))
        return so


def customer_cancel(order, customer, reason):
    cancellable = [so for so in SellerOrder.objects.filter(order_id=order.id).order_by("id") if allows(so.status, "customer", "cancelled")]
    if not cancellable:
        raise DomainError("not_cancellable", "لا يمكن إلغاء الطلب الآن؛ بدأ المتجر بتجهيزه أو شحنه.", 409)
    for so in cancellable:
        transition(so, "cancelled", "customer", customer, reason or "ألغاه الزبون")
    return Order.objects.get(pk=order.pk)


def confirm_receipt(order, customer):
    delivered = list(SellerOrder.objects.filter(order_id=order.id, status="delivered").order_by("id"))
    if not delivered:
        raise DomainError("not_delivered", "لم يُسلَّم أي جزء من الطلب بعد.", 409)
    for so in delivered:
        transition(so, "completed", "customer", customer)
    return Order.objects.get(pk=order.pk)


def expire_unconfirmed():
    """Scheduled: stores that never confirmed lose the order (stock goes back)."""
    hours = int(cfg("orders.confirm_within_hours"))
    count = 0
    for so in SellerOrder.objects.filter(status="pending", created_at__lt=now() - timedelta(hours=hours)).order_by("id"):
        transition(so, "cancelled", "system", None, "لم يؤكد المتجر الطلب في الوقت المحدد")
        count += 1
    return count


def auto_complete():
    """Scheduled: delivered orders complete on their own after a while."""
    days = int(cfg("orders.auto_complete_after_days"))
    count = 0
    for so in SellerOrder.objects.filter(status="delivered", delivered_at__lt=now() - timedelta(days=days)).order_by("id"):
        transition(so, "completed", "system")
        count += 1
    return count


# ---------------------------------------------------------------- presenters

def _items_of(so):
    return list(OrderItem.objects.filter(seller_order_id=so.id).order_by("id"))


def summary(order, parts=None):
    parts = parts if parts is not None else list(SellerOrder.objects.filter(order_id=order.id).order_by("id"))
    items = {so.id: _items_of(so) for so in parts}
    first = items[parts[0].id][0].image_path if parts and items[parts[0].id] else None
    return {
        "number": order.number,
        "status": order.status,
        "status_label": ORDER_LABELS[order.status],
        "placed_at": iso(order.placed_at),
        "total_minor": order.total_minor,
        "currency": order.currency,
        "items_count": sum(i.quantity - i.cancelled_quantity for lst in items.values() for i in lst),
        "stores_count": len(parts),
        "image_url": images.url(first),
    }


def _part(so):
    store = Store.objects.filter(pk=so.store_id).first()
    return {
        "id": so.id,
        "number": so.number,
        "store": {"id": store.id, "slug": store.slug, "name": store.name, "city": store.city, "phone": store.phone} if store else None,
        "status": so.status,
        "status_label": SELLER_LABELS[so.status],
        "step": STEPS[so.status],
        "estimated_delivery_date": so.estimated_delivery_date.isoformat() if so.estimated_delivery_date else None,
        "cancel_reason": so.cancel_reason,
        "subtotal_minor": so.subtotal_minor,
        "discount_minor": so.discount_minor,
        "shipping_minor": so.shipping_minor,
        "total_minor": so.total_minor,
        "items": [{
            "id": i.id,
            "product_id": i.product_id,
            "name_ar": i.name_ar,
            "variant_title": i.variant_title,
            "sku": i.sku,
            "image_url": images.url(i.image_path),
            "unit_price_minor": i.unit_price_minor,
            "quantity": i.quantity,
            "cancelled_quantity": i.cancelled_quantity,
            "line_total_minor": i.unit_price_minor * (i.quantity - i.cancelled_quantity),
            "warranty_months": i.warranty_months,
        } for i in _items_of(so)],
        "history": [{
            "status": h.to_status,
            "status_label": SELLER_LABELS[h.to_status],
            "by": h.actor_type,
            "note": h.note,
            "at": iso(h.created_at),
        } for h in OrderStatusHistory.objects.filter(seller_order_id=so.id).order_by("id")],
    }


def _payment_action(order):
    payment = Payment.objects.filter(order_id=order.id).order_by("-id").first()
    if order.payment_method != "teryaq_pay" or payment is None or payment.status != "pending":
        return None
    return {
        "type": "teryaq_pay",
        "payment_id": payment.reference,
        "qr_payload": payments.TeryaqPay.payload(payment.reference),
        "amount_minor": payment.amount_minor,
        "expires_at": iso(payment.expires_at),
    }


def for_customer(order):
    parts = list(SellerOrder.objects.filter(order_id=order.id).order_by("id"))
    if order.payment_method == "teryaq_pay" and order.payment_status == "pending":
        payment_label = "بانتظار الدفع من ترياق بنك"
    else:
        payment_label = PAYMENT_LABELS.get(order.payment_status, order.payment_status)
    return {
        **summary(order, parts),
        "address": order.address,
        "payment_method": order.payment_method,
        "payment_status": order.payment_status,
        "payment_status_label": payment_label,
        "payment_action": _payment_action(order),
        "coupon_code": order.coupon_code,
        "notes": order.notes,
        "totals": {
            "subtotal_minor": order.subtotal_minor,
            "discount_minor": order.discount_minor,
            "shipping_minor": order.shipping_minor,
            "total_minor": order.total_minor,
            "currency": order.currency,
        },
        "seller_orders": [{**_part(so), "can_cancel": allows(so.status, "customer", "cancelled")} for so in parts],
        "can_cancel": any(allows(so.status, "customer", "cancelled") for so in parts),
        "can_confirm_receipt": any(so.status == "delivered" for so in parts),
    }


def for_seller(so):
    order = Order.objects.get(pk=so.order_id)
    user = User.objects.get(pk=order.user_id)
    address = order.address or {}
    return {
        **_part(so),
        "order_number": order.number,
        "placed_at": iso(order.placed_at),
        "payment_method": order.payment_method,
        "customer": {
            "name": address.get("recipient_name") if address.get("recipient_name") is not None else user.name,
            "phone": address.get("phone") if address.get("phone") is not None else user.phone,
        },
        "address": order.address,
        "notes": order.notes,
        "commission_bp": so.commission_bp,
        "commission_minor": so.commission_minor,
        "seller_payable_minor": so.seller_payable_minor,
        # What the store can do next (the server checks again anyway).
        "next_statuses": [{"value": s, "label": SELLER_LABELS[s]} for s in SELLER_STATUSES if allows(so.status, "seller", s)],
    }


def for_admin(order):
    user = User.objects.get(pk=order.user_id)
    parts = list(SellerOrder.objects.filter(order_id=order.id).order_by("id"))
    return {
        **for_customer(order),
        "customer": {"id": user.id, "name": user.name, "phone": user.phone},
        "seller_orders": [{
            **_part(so),
            "commission_minor": so.commission_minor,
            "seller_payable_minor": so.seller_payable_minor,
            "cancelled_by": so.cancelled_by,
        } for so in parts],
        "payments": [{
            "method": p.method,
            "provider": p.provider,
            "status": p.status,
            "amount_minor": p.amount_minor,
            "paid_at": laravel_date(p.paid_at),
        } for p in Payment.objects.filter(order_id=order.id).order_by("id")],
    }


# ---------------------------------------------------------------- checkout views

_KEY = re.compile(r"[A-Za-z0-9_\-:.]{8,80}")


@endpoint("GET")
def preview_view(request):
    data = validate(inputs(request), {"address_id": "nullable|integer", "coupon_code": "nullable|string|max:40"})
    aid = data.get("address_id")
    q = preview(request.user, int(aid) if aid is not None else None, data.get("coupon_code"))
    a = q["address"]
    t = now()
    return ok({
        "address": {"id": a.id, **address_snapshot(a), "one_line": address_one_line(a)} if a else None,
        "groups": [{
            "store": {"id": g["store"].id, "name": g["store"].name, "city": g["store"].city},
            "items": [{
                "offer_id": l["offer"].id,
                "name_ar": l["offer"].product.name_ar,
                "variant_title": l["offer"].product_variant.title_ar,
                "image_url": images.url(l["offer"].image_path),
                "unit_price_minor": l["offer"].price_minor,
                "quantity": l["quantity"],
            } for l in g["lines"]],
            "subtotal_minor": g["subtotal_minor"],
            "shipping_minor": g["shipping_minor"],
            "discount_minor": g["discount_minor"],
            "total_minor": g["total_minor"],
            "estimated_delivery_date": (t + timedelta(days=g["delivery_days"])).date().isoformat(),
        } for g in q["groups"]],
        "totals": q["totals"],
        "coupon": {"code": q["coupon"].code, "description_ar": q["coupon"].description_ar} if q["coupon"] else None,
        "coupon_error": q["coupon_error"],
        "problems": q["problems"],
        "payment_methods": payments.available_methods(),
        "can_place": a is not None and bool(q["groups"]) and not q["problems"] and q["coupon_error"] is None,
    })


@endpoint("POST", throttle="checkout")
def place_view(request):
    key = header(request._request, "Idempotency-Key") or ""
    if not _KEY.fullmatch(key):
        raise DomainError("idempotency_key_required", "أعد المحاولة من التطبيق (مفتاح الطلب ناقص).", 400)
    data = validate(inputs(request), {
        "address_id": "required|integer",
        "payment_method": "required|string|max:20",
        "coupon_code": "nullable|string|max:40",
        "notes": "nullable|string|max:500",
        # The total the customer saw; if it changed, they confirm again.
        "expected_total_minor": "nullable|integer|min:0",
    })
    data["address_id"] = int(data["address_id"])
    if data.get("notes") is not None:
        data["notes"] = _strip_tags(data["notes"]).strip() or None
    order, was_created = place(request.user, data, key)
    return ok(for_customer(Order.objects.get(pk=order.pk)), {"created": was_created}, 201 if was_created else 200)


checkout_view = route(GET=preview_view, POST=place_view)


# ---------------------------------------------------------------- customer orders

def _order(number):
    return get_or_404(Order, number=str(number))


def _own(request, order):
    """Someone else's order number answers 404, like an unknown one."""
    if order.user_id != request.user.id:
        raise NotFound()
    return order


def _per_page(request, default, cap=None):
    raw = request.query_params.get("per_page")
    try:
        n = int(raw) if raw not in (None, "") else default
    except (TypeError, ValueError):
        n = 0
    if cap is not None:
        n = min(cap, n)
    return n if n > 0 else 15


@endpoint("GET")
def customer_index_view(request):
    page = Page(Order.objects.filter(user_id=request.user.id).order_by("-placed_at"), request, _per_page(request, 20, 50))
    return ok([summary(o) for o in page.items], page.meta())


@endpoint("GET")
def customer_show_view(request, order):
    return ok(for_customer(_own(request, _order(order))))


@endpoint("POST")
def customer_cancel_view(request, order):
    o = _order(order)
    data = validate(inputs(request), {"reason": "nullable|string|max:300"})
    o = customer_cancel(_own(request, o), request.user, data.get("reason"))
    return ok(for_customer(o))


@endpoint("POST")
def customer_confirm_view(request, order):
    o = _order(order)
    return ok(for_customer(confirm_receipt(_own(request, o), request.user)))


# ---------------------------------------------------------------- seller orders

def _store(store_id):
    return get_or_404(Store, pk=int_id(store_id))


def _seller_order(so_id):
    return get_or_404(SellerOrder, pk=int_id(so_id))


def _guard(request, store, so):
    authorize(request.user, store, PROCESS_ORDERS)
    if so.store_id != store.id:
        raise NotFound()


_STATUS_IN = "in:" + ",".join(SELLER_STATUSES)


@endpoint("GET", permission=SELLER_PORTAL)
def seller_index_view(request, store):
    s = _store(store)
    authorize(request.user, s, PROCESS_ORDERS)
    f = validate(inputs(request), {"status": f"nullable|{_STATUS_IN}", "per_page": "nullable|integer|min:1|max:100"})
    status = f.get("status")
    open_ = status in ("pending", "confirmed", "processing")
    qs = SellerOrder.objects.filter(store_id=s.id)
    if status:
        qs = qs.filter(status=status)
    qs = qs.order_by("created_at" if open_ else "-created_at")
    page = Page(qs, request, int(f.get("per_page") or 25))
    counts = {r["status"]: r["n"] for r in SellerOrder.objects.filter(store_id=s.id).values("status").annotate(n=Count("id")).order_by()}
    return ok([for_seller(so) for so in page.items], {**page.meta(), "counts": counts or []})


@endpoint("GET", permission=SELLER_PORTAL)
def seller_show_view(request, store, seller_order):
    s, so = _store(store), _seller_order(seller_order)
    _guard(request, s, so)
    return ok(for_seller(so))


@endpoint("POST", permission=SELLER_PORTAL)
def seller_status_view(request, store, seller_order):
    s, so = _store(store), _seller_order(seller_order)
    _guard(request, s, so)
    data = validate(inputs(request), {"status": "required|in:confirmed,processing,shipped,delivered", "note": "nullable|string|max:300"})
    so = transition(so, data["status"], "seller", request.user, data.get("note"))
    return ok(for_seller(so.fresh()))


@endpoint("POST", permission=SELLER_PORTAL)
def seller_cancel_view(request, store, seller_order):
    s, so = _store(store), _seller_order(seller_order)
    _guard(request, s, so)
    data = validate(inputs(request), {"reason": "required|string|min:3|max:300"},
                    {"reason.required": "اكتب سبب الإلغاء؛ سيراه الزبون."})
    so = transition(so, "cancelled", "seller", request.user, data["reason"])
    return ok(for_seller(so.fresh()))


@endpoint("POST", permission=SELLER_PORTAL)
def seller_cancel_item_view(request, store, seller_order, item):
    s, so = _store(store), _seller_order(seller_order)
    it = get_or_404(OrderItem, pk=int_id(item))
    _guard(request, s, so)
    data = validate(inputs(request), {"quantity": "required|integer|min:1", "reason": "required|string|min:3|max:300"})
    so = cancel_item(so, it, int(data["quantity"]), "seller", request.user, data["reason"])
    return ok(for_seller(so.fresh()))


# ---------------------------------------------------------------- admin orders

@endpoint("GET", permission=ORDERS_VIEW_ALL)
def admin_index_view(request):
    f = validate(inputs(request), {
        "status": "nullable|in:" + ",".join(ORDER_LABELS),
        "search": "nullable|string|max:60",
        "store_id": "nullable|integer",
        "per_page": "nullable|integer|min:1|max:100",
    })
    qs = Order.objects.all()
    if f.get("status"):
        qs = qs.filter(status=f["status"])
    if f.get("store_id"):
        qs = qs.filter(id__in=SellerOrder.objects.filter(store_id=int(f["store_id"])).values("order_id"))
    if f.get("search"):
        s = str(f["search"])
        cond = Q(number__icontains=s)
        p = phone.normalize(s)
        if p:
            cond |= Q(user_id__in=User.objects.filter(phone=p).values("id"))
        qs = qs.filter(cond)
    page = Page(qs.order_by("-placed_at"), request, int(f.get("per_page") or 25))
    users = {u.id: u for u in User.objects.filter(id__in=[o.user_id for o in page.items])}

    def row(o):
        u = users[o.user_id]
        return {**summary(o), "customer": {"id": u.id, "name": u.name, "phone": u.phone}, "payment_status": o.payment_status}

    return ok([row(o) for o in page.items], page.meta())


@endpoint("GET", permission=ORDERS_VIEW_ALL)
def admin_show_view(request, order):
    return ok(for_admin(_order(order)))


@endpoint("POST", permission=ORDERS_MANAGE)
def admin_seller_order_status_view(request, seller_order):
    so = _seller_order(seller_order)
    raw = inputs(request)
    # Rule::requiredIf: a plain "required" when the status is cancelled.
    note = ("required|" if raw.get("status") == "cancelled" else "") + "nullable|string|max:300"
    data = validate(raw, {"status": f"required|{_STATUS_IN}", "note": note})
    transition(so, data["status"], "admin", request.user, data.get("note"))
    return ok(for_admin(Order.objects.get(pk=so.order_id)))


# ---------------------------------------------------------------- coupons

COUPON_COLUMNS = ["id", "code", "description_ar", "type", "value", "max_discount_minor", "min_subtotal_minor",
                  "starts_at", "ends_at", "usage_limit", "per_user_limit", "used_count", "is_active",
                  "created_at", "updated_at"]


def coupon_json(c):
    out = {}
    for k in COUPON_COLUMNS:
        v = getattr(c, k)
        if k in ("starts_at", "ends_at", "created_at", "updated_at"):
            v = laravel_date(v)
        elif k == "is_active":
            v = bool(v)
        out[k] = v
    return out


def _coupon_rules(data, create, coupon=None):
    req = "required" if create else "sometimes"

    def unique(value, _data):
        qs = Coupon.objects.filter(code=value)
        if coupon is not None:
            qs = qs.exclude(pk=coupon.id)
        return "The code has already been taken." if qs.exists() else None

    kind = data.get("type", coupon.type if coupon else None)
    return {
        "code": [req, "string", "min:3", "max:40", "regex:/^[A-Za-z0-9_-]+$/", unique],
        "description_ar": "sometimes|nullable|string|max:200",
        "type": f"{req}|in:percent,fixed",
        # Percent coupons: 1-90 (%); fixed: minor units.
        "value": f"{req}|integer|min:1|max:" + ("90" if kind == "percent" else "1000000000000"),
        "max_discount_minor": "sometimes|nullable|integer|min:1",
        "min_subtotal_minor": "sometimes|integer|min:0",
        "starts_at": "sometimes|nullable|date",
        "ends_at": "sometimes|nullable|date|after:starts_at",
        "usage_limit": "sometimes|nullable|integer|min:1",
        "per_user_limit": "sometimes|integer|min:1|max:100",
        "is_active": "sometimes|boolean",
    }


def _fill_coupon(c, data):
    changed = []
    for k in COUPON_COLUMNS:
        if k not in data or k in ("id", "used_count", "created_at", "updated_at"):
            continue
        v = data[k]
        if k == "code":
            v = str(v).strip().upper()
        elif k in ("value", "max_discount_minor", "min_subtotal_minor", "usage_limit", "per_user_limit") and v is not None:
            v = int(v)
        elif k in ("starts_at", "ends_at") and v is not None:
            v = parse_date(v)
        elif k == "is_active":
            v = v in (True, 1, "1", "true")
        if c.pk is None or getattr(c, k) != v:
            changed.append(k)
        setattr(c, k, v)
    return changed


@endpoint("GET", permission=PROMOTIONS_MANAGE)
def coupons_index_view(request):
    return ok([coupon_json(c) for c in Coupon.objects.order_by("-id")])


@endpoint("POST", permission=PROMOTIONS_MANAGE)
def coupons_store_view(request):
    raw = inputs(request)
    data = validate(raw, _coupon_rules(raw, True))
    c = Coupon()
    _fill_coupon(c, data)
    for k, d in (("min_subtotal_minor", 0), ("per_user_limit", 1), ("used_count", 0), ("is_active", True)):
        if getattr(c, k) is None:
            setattr(c, k, d)
    c.save()
    audit.record("coupon.created", c, {"code": c.code}, request.user)
    return created(coupon_json(Coupon.objects.get(pk=c.pk)))


@endpoint("PATCH", permission=PROMOTIONS_MANAGE)
def coupons_update_view(request, coupon):
    c = get_or_404(Coupon, pk=int_id(coupon))
    raw = inputs(request)
    data = validate(raw, _coupon_rules(raw, False, c))
    changed = _fill_coupon(c, data)
    if changed:
        c.save()
    audit.record("coupon.updated", c, {"changed": changed}, request.user)
    return ok(coupon_json(c))


coupons_view = route(GET=coupons_index_view, POST=coupons_store_view)
