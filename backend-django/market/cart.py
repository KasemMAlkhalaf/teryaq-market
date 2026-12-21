"""The signed-in customer's cart (was Modules/Cart). It holds offers, so one cart spans many sellers.
Nothing is reserved here (stock is reserved at checkout); the cart is re-priced every time it is
read and says what changed since items were added.
"""
from django.db import transaction

from .catalog import OFFER_CONDITION, available_quantity, visible_offers, with_available
from .conf import cfg
from .models import Cart, CartItem, Product, ProductImage, ProductVariant, SellerOffer, Store
from .shared import images
from .shared.errors import DomainError, NotFound
from .shared.http import endpoint, get_or_404, inputs, int_id, route
from .shared.responses import ok
from .shared.validation import validate

MAX_LINE_QUANTITY = 50
MAX_LINES = 100


def cart_for(user):
    cart = Cart.objects.filter(user_id=user.id).first()
    if cart is None:
        cart = Cart.objects.create(user_id=user.id)
    return cart


def _buyable(offer_id):
    offer = with_available(visible_offers().filter(
        pk=offer_id, product_variant__product__status="active", product_variant__product__deleted_at__isnull=True)).first()
    if offer is None:
        raise DomainError("offer_unavailable", "هذا العرض غير متاح حالياً.", 422)
    return offer


def _assert_quantity(offer, quantity):
    available = available_quantity(offer)
    if available <= 0:
        raise DomainError("out_of_stock", "نفدت الكمية من هذا المتجر.", 422)
    mx = min(MAX_LINE_QUANTITY, available)
    if quantity > mx:
        raise DomainError("quantity_unavailable", f"المتوفر حالياً {mx} فقط.", 422, {"available": mx})


def _assert_own(user, item):
    if Cart.objects.filter(pk=item.cart_id).values_list("user_id", flat=True).first() != user.id:
        raise NotFound()


def add(user, offer_id, quantity):
    offer = _buyable(offer_id)
    with transaction.atomic():
        cart = Cart.objects.select_for_update().get(pk=cart_for(user).pk)
        item = CartItem.objects.filter(cart_id=cart.id, seller_offer_id=offer.id).first()
        total = (item.quantity if item else 0) + quantity
        if item is None and CartItem.objects.filter(cart_id=cart.id).count() >= MAX_LINES:
            raise DomainError("cart_full", "السلة ممتلئة.", 422)
        _assert_quantity(offer, total)
        item = item or CartItem(cart_id=cart.id, seller_offer_id=offer.id)
        item.quantity = total
        if item.added_price_minor is None:
            item.added_price_minor = offer.price_minor
        item.save()
        cart.save()  # touch
        return item


def set_quantity(user, item, quantity):
    _assert_own(user, item)
    offer = _buyable(item.seller_offer_id)
    _assert_quantity(offer, quantity)
    # Accepting the new quantity also accepts today's price.
    item.quantity = quantity
    item.added_price_minor = offer.price_minor
    item.save()
    return item


def remove(user, item):
    _assert_own(user, item)
    item.delete()


def clear(user):
    CartItem.objects.filter(cart_id=cart_for(user).id).delete()


def view(user):
    """Lines grouped by store, each re-priced and checked, and totals over what can actually be bought."""
    cart = cart_for(user)
    items = list(CartItem.objects.filter(cart_id=cart.id).order_by("id"))
    offer_ids = [i.seller_offer_id for i in items]
    offers = {o.id: o for o in SellerOffer.all_objects.filter(id__in=offer_ids)}
    live = {o.id: o for o in with_available(visible_offers().filter(id__in=offer_ids))}
    variants = {v.id: v for v in ProductVariant.objects.filter(id__in=[o.product_variant_id for o in offers.values()])}
    products = {p.id: p for p in Product.objects.filter(id__in=[v.product_id for v in variants.values()])}
    stores = {s.id: s for s in Store.objects.filter(id__in=[o.store_id for o in offers.values()])}
    first_images = {}
    for img in ProductImage.objects.filter(product_id__in=list(products)).order_by("sort_order", "id"):
        first_images.setdefault(img.product_id, img.path)

    lines = []
    for item in items:
        offer = offers.get(item.seller_offer_id)
        lv = live.get(item.seller_offer_id)
        available = available_quantity(lv) if lv is not None else 0
        variant = variants.get(offer.product_variant_id) if offer else None
        product = products.get(variant.product_id) if variant else None
        if lv is None or (product.status if product else None) != "active":
            state = "unavailable"
        elif available <= 0:
            state = "out_of_stock"
        elif item.quantity > available:
            state = "not_enough_stock"
        else:
            state = "ok"
        lines.append({
            "id": item.id,
            "offer_id": item.seller_offer_id,
            "store_id": offer.store_id if offer else None,
            "quantity": item.quantity,
            "unit_price_minor": offer.price_minor if offer else None,
            "compare_at_price_minor": offer.compare_at_price_minor if offer else None,
            "line_total_minor": offer.price_minor * item.quantity if state == "ok" else 0,
            "price_changed_from_minor": item.added_price_minor if offer and offer.price_minor != item.added_price_minor else None,
            "state": state,
            "available_quantity": available if state == "not_enough_stock" else None,
            "product": {
                "id": product.id,
                "slug": product.slug,
                "name_ar": product.name_ar,
                "image_url": images.url(first_images.get(product.id)),
            } if product else None,
            "variant": {"id": variant.id, "title_ar": variant.title_ar, "options": variant.options or {}} if variant else None,
            "condition_label": OFFER_CONDITION[offer.condition] if offer else None,
            "warranty_months": offer.warranty_months if offer else None,
        })

    grouped = {}
    for line in lines:
        grouped.setdefault(line["store_id"], []).append(line)
    groups = []
    for store_id, store_lines in grouped.items():
        s = stores.get(store_id)
        groups.append({
            "store": {"id": s.id, "slug": s.slug, "name": s.name, "city": s.city, "return_policy": s.return_policy} if s else None,
            "items": store_lines,
            "subtotal_minor": sum(l["line_total_minor"] for l in store_lines),
        })
    good = [l for l in lines if l["state"] == "ok"]
    savings = sum((l["compare_at_price_minor"] - l["unit_price_minor"]) * l["quantity"] if l["compare_at_price_minor"] else 0 for l in good)
    return {
        "groups": groups,
        "totals": {
            "items_count": sum(l["quantity"] for l in good),
            "lines_count": len(lines),
            "subtotal_minor": sum(l["line_total_minor"] for l in good),
            "savings_minor": int(savings),
            # Delivery is priced at checkout per seller and zone.
            "shipping_minor": None,
            "currency": cfg("currency"),
        },
        "has_problems": any(l["state"] != "ok" or l["price_changed_from_minor"] is not None for l in lines),
        "can_checkout": bool(good) and all(l["state"] == "ok" for l in lines),
    }


# ---------------------------------------------------------------- views

@endpoint("GET")
def show_view(request):
    return ok(view(request.user))


@endpoint("DELETE")
def clear_view(request):
    clear(request.user)
    return ok(view(request.user))


@endpoint("POST")
def add_view(request):
    data = validate(inputs(request), {
        "offer_id": "required|integer",
        "quantity": f"sometimes|integer|min:1|max:{MAX_LINE_QUANTITY}",
    })
    add(request.user, int(data["offer_id"]), int(data["quantity"]) if data.get("quantity") is not None else 1)
    return ok(view(request.user), status=201)


def _item(item_id):
    return get_or_404(CartItem, pk=int_id(item_id))


@endpoint("PATCH")
def update_view(request, item):
    it = _item(item)
    data = validate(inputs(request), {"quantity": f"required|integer|min:1|max:{MAX_LINE_QUANTITY}"})
    set_quantity(request.user, it, int(data["quantity"]))
    return ok(view(request.user))


@endpoint("DELETE")
def remove_view(request, item):
    remove(request.user, _item(item))
    return ok(view(request.user))


cart_view = route(GET=show_view, DELETE=clear_view)
item_view = route(PATCH=update_view, DELETE=remove_view)
