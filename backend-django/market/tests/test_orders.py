import json

import uuid
from unittest import mock

from django.conf import settings
from django.db.models import Sum
from rest_framework.test import APIClient

from market import orders as order_service, payments
from market.models import (CartItem, Coupon, Inventory, Order, OrderItem, OrderStatusHistory, Payment, Seller,
                           SellerOrder, StoreUser, User, UserAddress)
from market.shared.clock import iso, now, timestamp, travel
from market.shared.errors import DomainError
from market.tests.base import MarketTestCase
from market.tests.test_customer import CustomerHelpers


def reserved(**filters):
    return int(Inventory.objects.filter(**filters).aggregate(s=Sum("reserved"))["s"] or 0)


class OrderHelpers(CustomerHelpers):
    """Stores in دمشق (A) and حلب (B), a customer in دمشق with a default address."""

    def make_order_world(self):
        self.make_shop()
        self.store_b.city = "حلب"
        self.store_b.save()
        self.customer = self.user_with_role("customer")
        self.address = UserAddress.objects.create(user_id=self.customer.id, recipient_name="سارة", phone="+963933123456",
                                                  city="دمشق", area="المزة", is_default=True)

    def fill_cart(self, lines):
        for offer_id, qty in lines.items():
            self.post("cart/items", {"offer_id": offer_id, "quantity": qty}, self.as_user(self.customer)).created()

    def checkout(self, extra=None, key=None):
        return self.post("checkout", {"address_id": self.address.id, "payment_method": "cod", **(extra or {})},
                         {**self.as_user(self.customer), "Idempotency-Key": key or str(uuid.uuid4())})

    def owner(self, store):
        return User.objects.get(pk=Seller.objects.get(pk=store.seller_id).owner_id)


# ---------------------------------------------------------------- cart

class CartTest(CustomerHelpers, MarketTestCase):
    def setUp(self):
        super().setUp()
        self.make_shop()

    def test_one_cart_holds_items_from_several_stores_with_totals(self):
        phone = self.publish("nova-x5", "هاتف نوفا X5", None, self.phones, "nova", {"a": (195000000, 215000000, 5), "b": (189000000, None, 2)})
        pan = self.publish("pan", "طقم طناجر", None, self.kitchen, None, {"a": (49900000, None, 3)})
        h = self.as_user(self.user_with_role("customer"))
        self.post("cart/items", {"offer_id": self.offer_of(phone, self.store_a).id, "quantity": 2}, h).created()
        self.post("cart/items", {"offer_id": self.offer_of(pan, self.store_a).id}, h).created()
        cart = self.post("cart/items", {"offer_id": self.offer_of(phone, self.store_b).id}, h).created().json("data")

        self.assertEqual(len(cart["groups"]), 2, "grouped by store")
        self.assertEqual(cart["groups"][0]["subtotal_minor"], 2 * 195000000 + 49900000)
        self.assertEqual(cart["totals"]["subtotal_minor"], 2 * 195000000 + 49900000 + 189000000)
        self.assertEqual(cart["totals"]["items_count"], 4)
        self.assertEqual(cart["totals"]["savings_minor"], 2 * 20000000)
        self.assertTrue(cart["can_checkout"])
        # Adding the same offer again adds to the line.
        self.post("cart/items", {"offer_id": self.offer_of(pan, self.store_a).id, "quantity": 2}, h).path("data.groups.0.items.1.quantity", 3)

    def test_quantities_are_limited_by_stock(self):
        phone = self.publish("nova-x5", "هاتف", None, self.phones, None, {"b": (189000000, None, 2)})
        h = self.as_user(self.user_with_role("customer"))
        offer = self.offer_of(phone, self.store_b)
        self.post("cart/items", {"offer_id": offer.id, "quantity": 3}, h).error(422, "quantity_unavailable").path("error.details.available", 2)
        self.post("cart/items", {"offer_id": offer.id, "quantity": 2}, h).created()
        item = CartItem.objects.get()
        self.patch(f"cart/items/{item.id}", {"quantity": 5}, h).assert_status(422)
        self.patch(f"cart/items/{item.id}", {"quantity": 1}, h).ok().path("data.totals.items_count", 1)

    def test_the_cart_tells_what_changed_since_adding(self):
        phone = self.publish("nova-x5", "هاتف", None, self.phones, None, {"a": (195000000, None, 5)})
        pan = self.publish("pan", "طقم طناجر", None, self.kitchen, None, {"b": (49900000, None, 3)})
        h = self.as_user(self.user_with_role("customer"))
        self.post("cart/items", {"offer_id": self.offer_of(phone, self.store_a).id, "quantity": 4}, h)
        self.post("cart/items", {"offer_id": self.offer_of(pan, self.store_b).id}, h)

        # The seller raises the price; stock drops; the other store is suspended.
        o = self.offer_of(phone, self.store_a)
        o.price_minor = 199000000
        o.save()
        Inventory.objects.filter(seller_offer_id=o.id).update(quantity=3)
        self.store_b.status = "suspended"
        self.store_b.save()

        cart = self.get("cart", h).ok().json("data")
        line = cart["groups"][0]["items"][0]
        self.assertEqual(line["price_changed_from_minor"], 195000000)
        self.assertEqual(line["state"], "not_enough_stock")
        self.assertEqual(line["available_quantity"], 3)
        self.assertEqual(cart["groups"][1]["items"][0]["state"], "unavailable")
        self.assertEqual(cart["totals"]["subtotal_minor"], 0, "only lines that can be bought count")
        self.assertTrue(cart["has_problems"])
        self.assertFalse(cart["can_checkout"])
        # Fixing the quantity accepts the new price.
        (self.patch(f"cart/items/{line['id']}", {"quantity": 3}, h).ok()
         .path("data.groups.0.items.0.state", "ok").path("data.groups.0.items.0.price_changed_from_minor", None))

    def test_carts_are_private_and_need_sign_in(self):
        phone = self.publish("nova-x5", "هاتف", None, self.phones, None, {"a": (195000000, None, 5)})
        self.post("cart/items", {"offer_id": self.offer_of(phone, self.store_a).id}).unauthorized()
        alice_user = self.user_with_role("customer")
        self.post("cart/items", {"offer_id": self.offer_of(phone, self.store_a).id}, self.as_user(alice_user)).created()
        item = CartItem.objects.get()
        bob = self.as_user(self.user_with_role("customer"))
        self.patch(f"cart/items/{item.id}", {"quantity": 2}, bob).not_found()
        self.delete(f"cart/items/{item.id}", {}, bob).not_found()
        self.get("cart", bob).path("data.groups", [])
        self.delete(f"cart/items/{item.id}", {}, self.as_user(alice_user)).ok().path("data.groups", [])

    def test_unbuyable_offers_cannot_be_added(self):
        empty = self.publish("empty", "نفد", None, self.phones, None, {"a": (100, None, 0)})
        h = self.as_user(self.user_with_role("customer"))
        self.post("cart/items", {"offer_id": self.offer_of(empty, self.store_a).id}, h).error(422, "out_of_stock")
        o = self.offer_of(empty, self.store_a)
        o.status = "paused"
        o.save()
        self.post("cart/items", {"offer_id": o.id}, h).error(422, "offer_unavailable")

    def test_the_cart_body_matches_laravel(self):
        phone = self.publish("nova-x5", "هاتف", None, self.phones, None, {"a": (195000000, 215000000, 5)})
        h = self.as_user(self.user_with_role("customer"))
        body = self.post("cart/items", {"offer_id": self.offer_of(phone, self.store_a).id}, h).created().json("data")
        line = body["groups"][0]["items"][0]
        self.assertEqual(list(body), ["groups", "totals", "has_problems", "can_checkout"])
        self.assertEqual(list(line), ["id", "offer_id", "store_id", "quantity", "unit_price_minor", "compare_at_price_minor",
                                      "line_total_minor", "price_changed_from_minor", "state", "available_quantity", "product",
                                      "variant", "condition_label", "warranty_months"])
        self.assertEqual(line["variant"]["options"], {})
        self.assertEqual(line["condition_label"], "جديد")
        self.assertEqual(body["totals"]["shipping_minor"], None)
        self.assertEqual(body["totals"]["currency"], "SYP")


# ---------------------------------------------------------------- checkout

class CheckoutTest(OrderHelpers, MarketTestCase):
    def setUp(self):
        super().setUp()
        self.make_order_world()

    def test_preview_prices_delivery_per_store_and_a_coupon(self):
        phone = self.publish("x5", "هاتف", None, self.phones, None, {"a": (20000000, None, 5)})
        pan = self.publish("pan", "طناجر", None, self.kitchen, None, {"b": (10000000, None, 5)})
        self.fill_cart({self.offer_of(phone, self.store_a).id: 1, self.offer_of(pan, self.store_b).id: 2})
        Coupon.objects.create(code="TERYAQ10", type="percent", value=10, max_discount_minor=3000000)

        p = self.get("checkout?coupon_code=TERYAQ10", self.as_user(self.customer)).ok().json("data")
        self.assertEqual(p["address"]["id"], self.address.id, "the default address")
        a, b = p["groups"]
        self.assertEqual(a["shipping_minor"], 1000000, "same city")
        self.assertEqual(b["shipping_minor"], 2500000, "other city")
        # 10% of 400,000 = 40,000, capped at 30,000; split by subtotal.
        self.assertEqual(p["totals"]["discount_minor"], 3000000)
        self.assertEqual(a["discount_minor"], 1500000)
        self.assertEqual(b["discount_minor"], 1500000)
        self.assertEqual(p["totals"]["total_minor"], 40000000 - 3000000 + 3500000)
        self.assertEqual(p["payment_methods"], [{"method": "cod", "label": "الدفع نقداً عند الاستلام"}])
        self.assertTrue(p["can_place"])

        bad = self.get("checkout?coupon_code=NOPE", self.as_user(self.customer)).json("data")
        self.assertEqual(bad["coupon_error"], "كود الخصم غير صحيح.")
        self.assertFalse(bad["can_place"])

    def test_placing_reserves_stock_splits_by_store_and_empties_the_cart(self):
        phone = self.publish("x5", "هاتف نوفا", None, self.phones, None, {"a": (20000000, None, 5)})
        pan = self.publish("pan", "طناجر", None, self.kitchen, None, {"b": (10000000, None, 3)})
        self.fill_cart({self.offer_of(phone, self.store_a).id: 2, self.offer_of(pan, self.store_b).id: 3})

        r = (self.checkout({"notes": "اتصلوا قبل الوصول"}).created().path("meta.created", True).path("data.status", "placed")
             .path("data.payment_status", "pending").path("data.address.area", "المزة").count(2, "data.seller_orders"))
        order = r.json("data")
        self.assertRegex(order["number"], r"^TM-\d{6}-[2-9A-HJ-NP-Z]{6}$")
        self.assertEqual(order["seller_orders"][0]["number"], order["number"] + "-1")
        self.assertEqual(order["totals"]["total_minor"], 40000000 + 30000000 + 1000000 + 2500000)
        self.assertEqual(order["notes"], "اتصلوا قبل الوصول")

        row = Inventory.objects.get(seller_offer_id=self.offer_of(phone, self.store_a).id)
        self.assertEqual((row.quantity, row.reserved), (5, 2))
        row = Inventory.objects.get(seller_offer_id=self.offer_of(pan, self.store_b).id)
        self.assertEqual((row.quantity, row.reserved), (3, 3))
        self.assertEqual(CartItem.objects.count(), 0)

        # Commission: 8% default, coupons paid by the marketplace.
        so = SellerOrder.objects.get(store_id=self.store_a.id)
        self.assertEqual(so.commission_minor, 3200000)
        self.assertEqual(so.seller_payable_minor, 40000000 - 3200000 + 1000000)
        self.assertEqual(Payment.objects.filter(status="pending").count(), 1)
        # The product page no longer offers what's reserved.
        self.get("catalog/products/pan").path("data.variants.0.offers.0.in_stock", False)

    def test_the_order_body_matches_laravel(self):
        phone = self.publish("x5", "هاتف نوفا", None, self.phones, None, {"a": (20000000, None, 5)})
        self.fill_cart({self.offer_of(phone, self.store_a).id: 1})
        order = self.checkout().created().json("data")
        self.assertEqual(list(order), ["number", "status", "status_label", "placed_at", "total_minor", "currency", "items_count",
                                       "stores_count", "image_url", "address", "payment_method", "payment_status",
                                       "payment_status_label", "payment_action", "coupon_code", "notes", "totals",
                                       "seller_orders", "can_cancel", "can_confirm_receipt"])
        # jsonb keeps keys shortest first, as Laravel read them back.
        self.assertEqual(list(order["address"]), ["lat", "lng", "area", "city", "label", "phone", "street", "details", "building", "recipient_name"])
        self.assertEqual(order["payment_status_label"], "بانتظار الدفع عند الاستلام")
        part = order["seller_orders"][0]
        self.assertEqual(part["history"][0]["status_label"], "بانتظار تأكيد المتجر")
        self.assertEqual(part["step"], 0)
        self.assertTrue(part["can_cancel"])
        self.assertEqual(order["placed_at"], iso(Order.objects.get().placed_at))

    def test_the_same_idempotency_key_never_places_twice(self):
        phone = self.publish("x5", "هاتف", None, self.phones, None, {"a": (20000000, None, 5)})
        self.fill_cart({self.offer_of(phone, self.store_a).id: 1})
        first = self.checkout({}, "retry-key-123").created().json("data.number")
        self.checkout({}, "retry-key-123").ok().path("meta.created", False).path("data.number", first)
        self.assertEqual(Order.objects.count(), 1)
        self.assertEqual(reserved(), 1)
        (self.post("checkout", {"address_id": self.address.id, "payment_method": "cod"}, self.as_user(self.customer))
         .error(400, "idempotency_key_required").path("error.message", "أعد المحاولة من التطبيق (مفتاح الطلب ناقص)."))

    def test_changed_stock_or_totals_stop_the_order_without_side_effects(self):
        phone = self.publish("x5", "هاتف", None, self.phones, None, {"a": (20000000, None, 3)})
        offer = self.offer_of(phone, self.store_a)
        self.fill_cart({offer.id: 3})
        # Someone else bought two in the meantime.
        Inventory.objects.filter(seller_offer_id=offer.id).update(reserved=2)
        (self.checkout().error(409, "cart_changed")
         .path("error.details.problems.0.problem", "not_enough_stock").path("error.details.problems.0.available", 1))
        Inventory.objects.filter(seller_offer_id=offer.id).update(reserved=0)
        # The price went up after the customer saw the total.
        seen = self.get("checkout", self.as_user(self.customer)).json("data.totals.total_minor")
        offer.price_minor = 21000000
        offer.save()
        self.checkout({"expected_total_minor": seen}).error(409, "totals_changed")
        self.assertEqual(Order.objects.count(), 0)
        self.assertEqual(reserved(), 0)
        self.assertEqual(CartItem.objects.count(), 1, "the cart is kept")

    def test_coupon_limits_hold(self):
        phone = self.publish("x5", "هاتف", None, self.phones, None, {"a": (20000000, None, 9)})
        offer = self.offer_of(phone, self.store_a).id
        Coupon.objects.create(code="ONCE", type="fixed", value=500000, min_subtotal_minor=10000000)
        self.fill_cart({offer: 1})
        self.checkout({"coupon_code": "once"}).created().path("data.totals.discount_minor", 500000)
        self.assertEqual(Coupon.objects.get().used_count, 1)
        self.fill_cart({offer: 1})
        self.checkout({"coupon_code": "ONCE"}).error(422, "coupon_invalid").path("error.message", "استخدمت هذا الكود من قبل.")

    def test_a_failing_payment_provider_rolls_everything_back(self):
        phone = self.publish("x5", "هاتف", None, self.phones, None, {"a": (20000000, None, 5)})
        self.fill_cart({self.offer_of(phone, self.store_a).id: 2})

        class Failing(payments.CashOnDelivery):
            def start(self, order):
                raise DomainError("payment_failed", "تعذّر بدء الدفع.", 402)

        with mock.patch.dict(payments.KNOWN, {"cod": Failing}):
            self.checkout().error(402, "payment_failed")
        self.assertEqual(Order.objects.count(), 0)
        self.assertEqual(reserved(), 0, "no stock left held")
        self.assertEqual(CartItem.objects.count(), 1)

    def test_addresses_are_private_and_keep_one_default(self):
        h = self.as_user(self.customer)
        second = self.post("me/addresses", {"recipient_name": "سارة", "phone": "0944 111 222", "city": "حمص", "area": "الحمرا",
                                            "is_default": True}, h).created().path("data.phone", "+963944111222").json("data")
        lst = self.get("me/addresses", h).json("data")
        self.assertEqual([a["id"] for a in lst], [second["id"], self.address.id])
        self.assertEqual([a["is_default"] for a in lst], [True, False])
        other = self.as_user(self.user_with_role("customer"))
        self.patch(f"me/addresses/{second['id']}", {"city": "x"}, other).not_found()
        self.get(f"checkout?address_id={second['id']}", other).not_found()
        self.delete(f"me/addresses/{second['id']}", {}, h).assert_status(204)
        self.assertTrue(UserAddress.objects.get(pk=self.address.id).is_default, "the remaining address becomes default")

    def test_admin_manages_coupons(self):
        admin = self.as_user(self.user_with_role("admin"))
        c = self.post("admin/coupons", {"code": "summer25", "type": "percent", "value": 25}, admin).created().json("data")
        self.assertEqual(list(c), order_service.COUPON_COLUMNS)
        self.assertEqual((c["code"], c["is_active"], c["per_user_limit"], c["used_count"]), ("SUMMER25", True, 1, 0))
        self.assertRegex(c["created_at"], r"^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.000000Z$")
        self.post("admin/coupons", {"code": "BIG", "type": "percent", "value": 95}, admin).invalid("value")
        self.post("admin/coupons", {"code": "SUMMER25", "type": "fixed", "value": 5}, admin).invalid("code")
        self.post("admin/coupons", {"code": "WIN", "type": "fixed", "value": 5, "starts_at": "2027-01-10", "ends_at": "2027-01-01"}, admin).invalid("ends_at")
        self.patch(f"admin/coupons/{c['id']}", {"is_active": False}, admin).ok().path("data.is_active", False)
        self.get("admin/coupons", admin).ok().count(1)
        self.get("admin/coupons", self.as_user(self.customer)).forbidden()


# ---------------------------------------------------------------- lifecycle

class OrderLifecycleTest(OrderHelpers, MarketTestCase):
    def setUp(self):
        super().setUp()
        self.make_order_world()
        phone = self.publish("x5", "هاتف", None, self.phones, None, {"a": (20000000, None, 5)})
        pan = self.publish("pan", "طناجر", None, self.kitchen, None, {"b": (10000000, None, 4)})
        self.fill_cart({self.offer_of(phone, self.store_a).id: 2, self.offer_of(pan, self.store_b).id: 3})
        self.order = Order.objects.get(number=self.checkout().created().json("data.number"))

    def part(self, store):
        return SellerOrder.objects.get(order_id=self.order.id, store_id=store.id)

    def seller_url(self, store, suffix=""):
        return f"seller/stores/{store.id}/orders/{self.part(store).id}{suffix}"

    def test_the_store_ships_and_delivers_and_cash_is_collected(self):
        a = self.as_user(self.owner(self.store_a))
        r = (self.get(f"seller/stores/{self.store_a.id}/orders?status=pending", a).ok().count(1)
             .path("data.0.customer.phone", "+963933123456").path("data.0.next_statuses.0.value", "confirmed"))
        self.assertEqual(len(r.json("data.0.items")), 1)
        self.assertEqual(r.json("meta.counts"), {"pending": 1})

        self.post(self.seller_url(self.store_a, "/status"), {"status": "confirmed"}, a).ok()
        self.post(self.seller_url(self.store_a, "/status"), {"status": "shipped"}, a).ok()
        # Shipping takes the units out of stock for good.
        row = Inventory.objects.get(seller_offer__store_id=self.store_a.id)
        self.assertEqual((row.quantity, row.reserved), (3, 0))
        self.assertEqual(Order.objects.get(pk=self.order.pk).status, "processing", "one part shipped, the other not yet")

        self.post(self.seller_url(self.store_a, "/status"), {"status": "delivered"}, a).ok()
        b = self.as_user(self.owner(self.store_b))
        for status in ("confirmed", "processing", "shipped", "delivered"):
            self.post(self.seller_url(self.store_b, "/status"), {"status": status}, b).ok()

        order = (self.get(f"orders/{self.order.number}", self.as_user(self.customer)).ok().path("data.status", "delivered")
                 .path("data.payment_status", "paid").path("data.can_confirm_receipt", True)
                 .path("data.seller_orders.0.step", 3).json("data"))
        self.assertEqual([h["status"] for h in order["seller_orders"][0]["history"]], ["pending", "confirmed", "shipped", "delivered"])
        self.post(f"orders/{self.order.number}/confirm-receipt", {}, self.as_user(self.customer)).ok().path("data.status", "completed")
        self.get("orders", self.as_user(self.customer)).ok().count(1).path("data.0.status", "completed").path("meta.per_page", 20)

    def test_status_moves_follow_the_rules_for_each_side(self):
        a = self.as_user(self.owner(self.store_a))
        self.post(self.seller_url(self.store_a, "/status"), {"status": "delivered"}, a).error(409, "invalid_transition")
        self.post(self.seller_url(self.store_a, "/status"), {"status": "completed"}, a).assert_status(422)
        self.get(self.seller_url(self.store_a), self.as_user(self.owner(self.store_b))).not_found()
        self.get(f"seller/stores/{self.store_b.id}/orders/{self.part(self.store_a).id}", self.as_user(self.owner(self.store_b))).not_found()
        self.get(f"orders/{self.order.number}", self.as_user(self.user_with_role("customer"))).not_found()
        clerk = self.user_with_role("seller")
        StoreUser.objects.create(store_id=self.store_a.id, user_id=clerk.id, role="staff", permissions=["products.manage"])
        self.get(f"seller/stores/{self.store_a.id}/orders", self.as_user(clerk)).forbidden()

    def test_the_customer_cancels_before_preparation_and_stock_returns(self):
        b = self.as_user(self.owner(self.store_b))
        self.post(self.seller_url(self.store_b, "/status"), {"status": "confirmed"}, b).ok()
        self.post(self.seller_url(self.store_b, "/status"), {"status": "processing"}, b).ok()
        (self.post(f"orders/{self.order.number}/cancel", {"reason": "غيّرت رأيي"}, self.as_user(self.customer)).ok()
         .path("data.seller_orders.0.status", "cancelled").path("data.seller_orders.1.status", "processing")
         .path("data.status", "processing").path("data.totals.total_minor", 30000000 + 2500000))
        self.assertEqual(reserved(seller_offer__store_id=self.store_a.id), 0)
        self.post(f"orders/{self.order.number}/cancel", {}, self.as_user(self.customer)).error(409, "not_cancellable")

    def test_partial_fulfilment_shrinks_the_order(self):
        b = self.as_user(self.owner(self.store_b))
        item = OrderItem.objects.get(seller_order_id=self.part(self.store_b).id)
        (self.post(self.seller_url(self.store_b, f"/items/{item.id}/cancel"), {"quantity": 2, "reason": "تالف بالمستودع"}, b).ok()
         .path("data.items.0.cancelled_quantity", 2).path("data.history.1.note", "إلغاء 2 من «طناجر»: تالف بالمستودع"))
        part = self.part(self.store_b)
        self.assertEqual(part.subtotal_minor, 10000000)
        self.assertEqual(part.total_minor, 10000000 + 2500000)
        self.assertEqual(reserved(seller_offer__store_id=self.store_b.id), 1)
        self.assertEqual(Order.objects.get(pk=self.order.pk).total_minor, 40000000 + 1000000 + 10000000 + 2500000)
        # Cancelling the last unit cancels the part.
        self.post(self.seller_url(self.store_b, f"/items/{item.id}/cancel"), {"quantity": 1, "reason": "نفد"}, b).ok()
        self.assertEqual(self.part(self.store_b).status, "cancelled")
        self.post(self.seller_url(self.store_b, f"/items/{item.id}/cancel"), {"quantity": 1, "reason": "x x"}, b).assert_status(409)

    def test_unconfirmed_orders_expire_and_admins_see_everything(self):
        self.post(self.seller_url(self.store_b, "/status"), {"status": "confirmed"}, self.as_user(self.owner(self.store_b))).ok()
        travel(49 * 3600)
        self.assertEqual(order_service.expire_unconfirmed(), 1)
        self.assertEqual(self.part(self.store_a).status, "cancelled")
        self.assertEqual(self.part(self.store_a).cancelled_by, "system")
        self.assertTrue(OrderStatusHistory.objects.filter(actor_type="system").exists())

        admin = self.as_user(self.user_with_role("admin"))
        self.get(f"admin/orders?search={self.order.number}", admin).ok().count(1)
        (self.get(f"admin/orders/{self.order.number}", admin).ok()
         .path("data.customer.id", self.customer.id).path("data.seller_orders.0.cancelled_by", "system"))
        self.get("admin/orders", self.as_user(self.user_with_role("customer"))).forbidden()

    def test_admins_move_orders_and_delivered_ones_complete_on_their_own(self):
        admin = self.as_user(self.user_with_role("admin"))
        so = self.part(self.store_a)
        self.post(f"admin/seller-orders/{so.id}/status", {"status": "cancelled"}, admin).invalid("note")
        for s in ("confirmed", "shipped", "delivered"):
            self.post(f"admin/seller-orders/{so.id}/status", {"status": s}, admin).ok()
        travel(8 * 86400)
        self.assertEqual(order_service.auto_complete(), 1)
        self.assertEqual(self.part(self.store_a).status, "completed")


# ---------------------------------------------------------------- Teryaq Pay

class FakeResponse:
    def __init__(self, status, payload):
        self.status_code = status
        self._payload = payload
        self.text = json.dumps(payload)

    def json(self):
        return self._payload


class TeryaqPayTest(OrderHelpers, MarketTestCase):
    SECRET = "whsec_test_secret"

    def setUp(self):
        super().setUp()
        self.set_cfg("payment_methods", ["cod", "teryaq_pay"])
        bank = {"url": "https://bank.test", "api_key": "tbk_test.secret", "webhook_secret": self.SECRET, "timeout": 8, "payment_ttl_minutes": 30}
        p = mock.patch.dict(settings.TERYAQ_BANK, bank)
        p.start()
        self.addCleanup(p.stop)
        self.bank_status = 201
        self.sent = []
        q = mock.patch("market.payments.requests.post", side_effect=self.fake_bank)
        q.start()
        self.addCleanup(q.stop)
        self.make_order_world()
        phone = self.publish("x5", "هاتف", None, self.phones, None, {"a": (20000000, None, 5)})
        pan = self.publish("pan", "طناجر", None, self.kitchen, None, {"b": (10000000, None, 4)})
        self.fill_cart({self.offer_of(phone, self.store_a).id: 2, self.offer_of(pan, self.store_b).id: 3})

    def fake_bank(self, url, json=None, headers=None, timeout=None):
        self.sent.append({"url": url, "json": json, "headers": headers})
        if url.endswith("/merchant-api/payments"):
            if self.bank_status != 201:
                return FakeResponse(self.bank_status, {"error": {"code": "merchant_inactive", "message": "حساب التاجر غير فعّال."}})
            from datetime import timedelta
            return FakeResponse(201, {"data": {"id": "pi_test1", "status": "requires_payment", "amount_minor": json["amount_minor"],
                                               "expires_at": iso(now() + timedelta(minutes=30))}})
        if url.endswith("/refunds"):
            return FakeResponse(201, {"data": {"id": "re_1", "amount_minor": json["amount_minor"]}})
        if url.endswith("/cancel"):
            return FakeResponse(200, {"data": {"status": "cancelled"}})
        return FakeResponse(404, {})

    def placed(self):
        return Order.objects.get(number=self.checkout({"payment_method": "teryaq_pay"}).created().json("data.number"))

    def webhook(self, kind, data, secret=SECRET):
        body = json.dumps({"id": "evt_1", "type": kind, "data": data})
        r = APIClient().post("/api/v1/payments/teryaq-bank/webhook", body, content_type="application/json",
                             HTTP_TERYAQ_SIGNATURE=payments.sign(body, secret))
        from market.tests.base import Resp
        return Resp(self, r)

    def seller_status(self, store, order, status):
        part = SellerOrder.objects.get(order_id=order.id, store_id=store.id)
        return self.post(f"seller/stores/{store.id}/orders/{part.id}/status", {"status": status}, self.as_user(self.owner(store)))

    def test_checkout_creates_a_bank_payment_and_stores_wait_for_it(self):
        self.get(f"checkout?address_id={self.address.id}", self.as_user(self.customer)).path("data.payment_methods.1.method", "teryaq_pay")
        order = self.placed()
        call = self.sent[0]
        self.assertEqual(call["url"], "https://bank.test/api/v1/merchant-api/payments")
        self.assertEqual(call["json"]["amount_minor"], order.total_minor)
        self.assertEqual(call["json"]["reference"], order.number)
        self.assertEqual(call["headers"]["Idempotency-Key"], f"market-order-{order.id}")
        self.assertEqual(call["headers"]["Authorization"], "Bearer tbk_test.secret")
        (self.get(f"orders/{order.number}", self.as_user(self.customer)).path("data.payment_status", "pending")
         .path("data.payment_status_label", "بانتظار الدفع من ترياق بنك")
         .path("data.payment_action.qr_payload", "teryaqpay://pay/pi_test1"))
        self.seller_status(self.store_a, order, "confirmed").error(409, "awaiting_payment")

    def test_if_the_bank_refuses_no_order_is_placed(self):
        self.bank_status = 403
        (self.checkout({"payment_method": "teryaq_pay"}).error(502, "payment_provider_error")
         .path("error.message", "حساب التاجر غير فعّال.").path("error.details.provider_code", "merchant_inactive"))
        self.assertEqual(Order.objects.count(), 0)
        self.assertEqual(reserved(), 0)

    def test_only_signed_webhooks_mark_the_order_paid_and_repeats_are_harmless(self):
        order = self.placed()
        paid = {"id": "pi_test1", "amount_minor": order.total_minor, "status": "succeeded"}
        self.webhook("payment.succeeded", paid, "whsec_wrong").assert_status(400).path("error.code", "bad_signature")
        self.assertEqual(Order.objects.get(pk=order.pk).payment_status, "pending")
        self.webhook("payment.succeeded", {**paid, "amount_minor": 1}).assert_status(422)
        self.webhook("payment.succeeded", paid).ok().path("received", True)
        self.webhook("payment.succeeded", paid).ok()
        self.assertEqual(Order.objects.get(pk=order.pk).payment_status, "paid")
        self.assertEqual(Payment.objects.get().paid_minor, order.total_minor)
        self.seller_status(self.store_a, order, "confirmed").ok()

    def test_cancellations_after_payment_refund_exactly_what_is_no_longer_owed(self):
        order = self.placed()
        self.webhook("payment.succeeded", {"id": "pi_test1", "amount_minor": order.total_minor}).ok()
        paid_total = order.total_minor
        part_b = SellerOrder.objects.get(order_id=order.id, store_id=self.store_b.id)
        self.post(f"seller/stores/{self.store_b.id}/orders/{part_b.id}/cancel", {"reason": "نفد المخزون"}, self.as_user(self.owner(self.store_b))).ok()
        order = Order.objects.get(pk=order.pk)
        payment = Payment.objects.get()
        self.assertEqual(payment.refunded_minor, paid_total - order.total_minor)
        self.assertEqual(order.payment_status, "paid")
        refunds = [c for c in self.sent if "/refunds" in c["url"]]
        self.assertTrue(refunds[0]["url"].endswith("/pi_test1/refunds"))
        self.assertEqual(refunds[0]["json"]["amount_minor"], payment.refunded_minor)

        self.post(f"orders/{order.number}/cancel", {"reason": "غيّرت رأيي"}, self.as_user(self.customer)).ok()
        payment = Payment.objects.get()
        self.assertEqual((payment.refunded_minor, payment.status), (paid_total, "refunded"))
        self.assertEqual(Order.objects.get(pk=order.pk).payment_status, "refunded")
        self.assertEqual(len([c for c in self.sent if "/refunds" in c["url"]]), 2)

    def test_an_expired_payment_cancels_the_order_and_frees_the_stock(self):
        order = self.placed()
        self.assertEqual(reserved(), 5)
        self.webhook("payment.expired", {"id": "pi_test1", "amount_minor": order.total_minor}).ok()
        self.assertEqual(Order.objects.get(pk=order.pk).status, "cancelled")
        self.assertEqual(Payment.objects.get().status, "failed")
        self.assertEqual(reserved(), 0)

    def test_paid_after_the_order_was_cancelled_is_refunded_in_full(self):
        order = self.placed()
        self.post(f"orders/{order.number}/cancel", {"reason": "غيّرت رأيي"}, self.as_user(self.customer)).ok()
        self.assertEqual(Payment.objects.get().status, "cancelled")
        self.webhook("payment.succeeded", {"id": "pi_test1", "amount_minor": order.total_minor}).ok()
        payment = Payment.objects.get()
        self.assertEqual((payment.status, payment.refunded_minor), ("refunded", order.total_minor))

    def test_old_signatures_are_refused(self):
        body = "{}"
        self.assertTrue(payments.verify_signature(payments.sign(body, "s"), body, "s"))
        self.assertFalse(payments.verify_signature(payments.sign(body, "s", int(timestamp()) - 301), body, "s"))
        self.assertFalse(payments.verify_signature(None, body, "s"))
        self.assertFalse(payments.verify_signature(payments.sign(body, "s"), body, ""))


# ---------------------------------------------------------------- reports

class ReportsTest(OrderHelpers, MarketTestCase):
    def setUp(self):
        super().setUp()
        self.make_order_world()

    def test_store_and_marketplace_figures_agree(self):
        phone = self.publish("x5", "هاتف", None, self.phones, None, {"a": (20000000, None, 9)})
        pan = self.publish("pan", "طناجر", None, self.kitchen, None, {"a": (10000000, None, 9), "b": (12000000, None, 9)})
        owner = self.owner(self.store_a)
        self.fill_cart({self.offer_of(phone, self.store_a).id: 2})
        self.checkout().created()
        delivered = SellerOrder.objects.order_by("-id").first()
        for s in ("confirmed", "shipped", "delivered"):
            order_service.transition(delivered, s, "seller", owner)
        self.fill_cart({self.offer_of(pan, self.store_a).id: 1, self.offer_of(pan, self.store_b).id: 1})
        self.checkout().created()
        order_service.transition(SellerOrder.objects.get(store_id=self.store_b.id), "cancelled", "seller", self.owner(self.store_b), "نفد")

        report = self.get(f"seller/stores/{self.store_a.id}/reports?period=7d", self.as_user(owner)).ok().json("data")
        self.assertEqual(report["orders"], 2)
        self.assertEqual(report["pending"], 1)
        self.assertEqual(report["gross_sales_minor"], 50000000)
        self.assertEqual(report["revenue_minor"], 40000000, "only delivered counts as revenue")
        self.assertEqual(report["finance"]["commission_minor"], 3200000)
        self.assertEqual(report["finance"]["payable_minor"], 40000000 - 3200000 + 1000000)
        self.assertEqual(len(report["series"]), 7)
        self.assertEqual(sum(p["gross_minor"] for p in report["series"]), 50000000)
        self.assertEqual([b["units"] for b in report["best_sellers"]], [2, 1])
        self.assertEqual(report["cancellation_rate"], 0)

        market = self.get("admin/reports?period=30d", self.as_user(self.user_with_role("admin"))).ok().json("data")
        self.assertEqual(market["orders"], 3)
        self.assertEqual(market["by_status"]["cancelled"], 1)
        self.assertEqual(market["gmv_minor"], 50000000)
        self.assertEqual(market["marketplace_revenue_minor"], 3200000)
        self.assertEqual(len([s for s in market["top_stores"] if s["store_id"] == self.store_a.id]), 1)

    def test_reports_respect_store_roles_and_staff_permissions(self):
        clerk = self.user_with_role("seller")
        StoreUser.objects.create(store_id=self.store_a.id, user_id=clerk.id, role="staff", permissions=["reports.view"])
        manager = self.user_with_role("seller")
        StoreUser.objects.create(store_id=self.store_a.id, user_id=manager.id, role="manager", permissions=[])
        url = f"seller/stores/{self.store_a.id}/reports"
        self.get(url, self.as_user(clerk)).ok().path("data.finance", None)
        self.get(url, self.as_user(manager)).ok().path("data.finance", None)
        (self.get(url, self.as_user(self.owner(self.store_a))).ok().path("data.finance.commission_minor", 0)
         .path("data.by_status", []).path("data.low_stock", []))
        self.get(url, self.as_user(self.owner(self.store_b))).not_found()
        self.get("admin/reports", self.as_user(self.user_with_role("support"))).forbidden()
        q = self.get("admin/queues", self.as_user(self.user_with_role("support"))).ok().json("data")
        self.assertEqual(list(q), ["pending_sellers", "pending_products", "open_orders", "late_orders", "stores", "customers"])



