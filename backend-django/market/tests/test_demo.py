from django.db.models import Count
from django.test import override_settings

from market import demo
from market.models import (Category, Inventory, Order, Product, ProductImage, ProductVariant, Seller, SellerDocument,
                           SellerOffer, Store, StoreUser, User)
from market.shared.storage import disk
from market.tests.base import MarketTestCase


class DemoDataTest(MarketTestCase):
    def counts(self):
        return [User.objects.count(), Seller.objects.count(), Store.objects.count(), Product.objects.count(),
                SellerOffer.objects.count(), Inventory.objects.count(), Category.objects.count(),
                SellerDocument.objects.count(), Order.objects.count()]

    def test_demo_marketplace_is_complete_labelled_and_idempotent(self):
        demo.run()
        first = self.counts()

        # Two sample orders through the real checkout: one completed, one waiting.
        self.assertCountEqual(Order.objects.values_list("status", flat=True), ["completed", "placed"])
        self.assertEqual(Order.objects.get(status="completed").payment_status, "paid")
        self.assertEqual(Order.objects.get(status="placed").coupon_code, "DEMO10")

        demo.run()
        self.assertEqual(self.counts(), first, "re-seeding updates, never duplicates")

        for s in Seller.objects.all():
            self.assertIn(demo.TAG, s.legal_name)
        for p in Product.objects.all():
            self.assertIn("تجريبي", p.description_ar)

        self.assertTrue(Category.objects.filter(depth=1).exists())
        for p in Product.objects.all():
            self.assertEqual(ProductVariant.objects.filter(product_id=p.id, is_default=True).count(), 1, p.slug)
        multi = SellerOffer.objects.values("product_variant_id").annotate(n=Count("store_id", distinct=True)).filter(n__gt=1)
        self.assertTrue(multi.exists())

        pending = Seller.objects.get(status="pending")
        self.assertFalse(User.objects.get(pk=pending.owner_id).has_role("seller"))
        doc = SellerDocument.objects.get(seller_id=pending.id)
        self.assertTrue(disk("private").exists(doc.path))
        self.assertTrue(disk("private").get(doc.path).startswith(b"%PDF-"))

        amal = Store.objects.get(slug="demo-amal")
        self.assertCountEqual(StoreUser.objects.filter(store_id=amal.id).values_list("role", flat=True), ["owner", "manager", "staff"])

        for p in Product.objects.all():
            self.assertEqual(ProductImage.objects.filter(product_id=p.id).count(), 2, p.slug)
        self.assertTrue(disk("media").exists(ProductImage.objects.order_by("id").first().path))
        self.assertEqual(Product.objects.filter(status="pending_review").count(), 1)
        self.assertEqual(Product.objects.filter(status="active", created_by_seller_id__isnull=True).count(), 0)

        # The demo admin can sign in with the documented password.
        (self.post("auth/login", {"phone": "0999000001", "password": demo.PASSWORD}).ok()
         .path("data.user.roles", ["super_admin"]))

    @override_settings(APP_ENV="production")
    def test_demo_data_refuses_production(self):
        with self.assertRaises(RuntimeError):
            demo.run()
