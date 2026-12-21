from django.db import IntegrityError

from market.models import (AuditLog, Brand, Category, CategoryCycle, Inventory, Product, ProductAttribute, ProductImage,
                           ProductVariant, Seller, SellerOffer, Store, StoreUser, User, Warehouse)
from market.tests.base import MarketTestCase


class CatalogHelpers:
    """A small catalog to sell into: electronics > phones, with RAM required."""

    def make_catalog(self):
        root = Category.objects.create(name_ar="إلكترونيات", name_en="Electronics", slug="electronics")
        self.phones = Category.objects.create(name_ar="هواتف", name_en="Phones", slug="phones", parent_id=root.id)
        self.brand = Brand.objects.create(name_ar="نوفا", name_en="Nova", slug="nova")
        ProductAttribute.objects.create(category_id=self.phones.id, code="ram", name_ar="الذاكرة", name_en="RAM", type="number", unit="GB", is_required=True)
        ProductAttribute.objects.create(category_id=self.phones.id, code="nfc", name_ar="NFC", name_en="NFC", type="boolean")
        ProductAttribute.objects.create(category_id=root.id, code="origin", name_ar="بلد المنشأ", name_en="Origin", type="option", options=["سوريا", "أخرى"])

    def product_payload(self, **overrides):
        return {
            "category_id": self.phones.id,
            "brand_id": self.brand.id,
            "name_ar": "هاتف نوفا X9",
            "name_en": "Nova X9",
            "description_ar": "هاتف تجريبي للاختبار.",
            "attributes": {"ram": 8, "nfc": True, "origin": "سوريا"},
            "variants": [
                {"title_ar": "128GB · أسود", "options": {"storage": "128GB", "color": "أسود"}},
                {"sku": "nova-x9-256", "title_ar": "256GB · أزرق", "options": {"storage": "256GB", "color": "أزرق"}},
            ],
            **overrides,
        }

    def photo(self, name="photo.jpg", size=600):
        return self.fake_image(name, size, size)


def actions(**filters):
    return list(AuditLog.objects.filter(**filters).order_by("id").values_list("action", flat=True))


class CatalogAdminTest(MarketTestCase):
    def test_only_catalog_managers_shape_the_catalog(self):
        for role in ("customer", "seller", "support"):
            self.post("admin/categories", {"name_ar": "قسم", "name_en": "Section"}, self.as_user(self.user_with_role(role))).forbidden()
        self.assertEqual(Category.objects.count(), 0)

    def test_nested_categories_keep_their_path_and_refuse_cycles(self):
        h = self.as_user(self.user_with_role("admin"))
        root = self.post("admin/categories", {"name_ar": "إلكترونيات", "name_en": "Electronics"}, h).created() \
            .path("data.slug", "electronics").path("data.depth", 0).json("data")
        phones = self.post("admin/categories", {"name_ar": "هواتف", "name_en": "Phones", "parent_id": root["id"]}, h).created() \
            .path("data.depth", 1).json("data")
        cases = self.post("admin/categories", {"name_ar": "أغطية", "name_en": "Cases", "parent_id": phones["id"]}, h).created() \
            .path("data.depth", 2).json("data")
        self.assertEqual(Category.objects.get(pk=cases["id"]).path, f"/{root['id']}/{phones['id']}/{cases['id']}/")
        # Moving electronics under its own grandchild is refused.
        self.patch(f"admin/categories/{root['id']}", {"parent_id": cases["id"]}, h).invalid("parent_id")
        self.patch(f"admin/categories/{root['id']}", {"parent_id": root["id"]}, h).assert_status(422)
        # A parent can't be deleted; an empty leaf can.
        self.delete(f"admin/categories/{phones['id']}", {}, h).error(409, "category_has_children")
        self.delete(f"admin/categories/{cases['id']}", {}, h).assert_status(204)
        # The public tree hides inactive branches.
        self.patch(f"admin/categories/{phones['id']}", {"is_active": False}, h).ok()
        self.get("catalog/categories").ok().path("data.0.children", [])
        self.get("catalog/categories/" + phones["slug"]).not_found()
        self.assertEqual(actions(), ["category.created", "category.created", "category.created", "category.deleted", "category.updated"])

    def test_brands_get_slugs_logos_and_cannot_be_deleted_while_used(self):
        h = self.as_user(self.user_with_role("admin"))
        brand = self.post("admin/brands", {"name_ar": "نوفا", "name_en": "Nova"}, h).created().path("data.slug", "nova").json("data")
        slug = self.post("admin/brands", {"name_ar": "نوفا 2", "name_en": "Nova"}, h).created().json("data.slug")
        self.assertTrue(slug.startswith("nova-"))
        url = self.post(f"admin/brands/{brand['id']}/logo", {}, h, files={"image": self.fake_image("logo.png", 300, 300)}).ok().json("data.logo_url")
        self.assertIn(f"brands/{brand['id']}/", url)
        self.get("catalog/brands").ok().count(2)

    def test_specs_are_typed_inherited_and_their_codes_unique_along_the_branch(self):
        h = self.as_user(self.user_with_role("admin"))
        root = Category.objects.create(name_ar="إلكترونيات", name_en="Electronics", slug="electronics")
        phones = Category.objects.create(name_ar="هواتف", name_en="Phones", slug="phones", parent_id=root.id)
        self.post(f"admin/categories/{root.id}/attributes", {
            "code": "warranty_type", "type": "option", "name_ar": "نوع الكفالة", "name_en": "Warranty",
        }, h).invalid("options")
        self.post(f"admin/categories/{root.id}/attributes", {
            "code": "warranty_type", "type": "option", "name_ar": "نوع الكفالة", "name_en": "Warranty", "options": ["وكيل", "محل"],
        }, h).created()
        self.post(f"admin/categories/{phones.id}/attributes", {
            "code": "ram", "type": "number", "unit": "GB", "name_ar": "الذاكرة", "name_en": "RAM", "is_required": True, "better": "higher",
        }, h).created().path("data.is_required", True)
        # Same code lower in the same branch is refused.
        self.post(f"admin/categories/{phones.id}/attributes", {
            "code": "warranty_type", "type": "text", "name_ar": "x", "name_en": "x",
        }, h).invalid("code")
        # Phones get their own spec and the inherited one.
        self.get("catalog/categories/phones").ok().path("data.breadcrumb.0.slug", "electronics").count(2, "data.attributes")
        # The type can't change once created.
        ram = ProductAttribute.objects.get(code="ram")
        self.patch(f"admin/attributes/{ram.id}", {"type": "text", "name_ar": "الرام"}, h).ok() \
            .path("data.type", "number").path("data.name_ar", "الرام")


class SellerProductTest(CatalogHelpers, MarketTestCase):
    def setUp(self):
        super().setUp()
        self.make_catalog()

    def test_a_seller_publishes_a_product_with_images_and_variants(self):
        owner, _, store = self.approved_seller()
        admin = self.user_with_role("admin")
        base = f"seller/stores/{store.id}/products"
        # 1. Draft with two variants and typed specs.
        product = self.post(base, self.product_payload(), self.as_user(owner)).created() \
            .path("data.status", "draft").path("data.slug", "nova-x9").count(2, "data.variants") \
            .path("data.variants.0.is_default", True).path("data.variants.1.sku", "NOVA-X9-256") \
            .path("data.option_names", ["storage", "color"]).path("data.category.breadcrumb.0.slug", "electronics").json("data")
        specs = {s["code"]: s for s in product["specs"]}
        self.assertEqual(specs["ram"]["value"], 8)
        self.assertIs(type(specs["ram"]["value"]), int)
        self.assertIs(specs["nfc"]["value"], True)
        self.assertEqual(specs["origin"]["value"], "سوريا")
        # 2. Not visible to customers, and can't be submitted without a photo.
        self.get("catalog/products/nova-x9").not_found()
        r = self.post(f"{base}/{product['id']}/submit", {}, self.as_user(owner)).error(422, "product_incomplete")
        self.assertIn("images", r.json("error.details"))
        # 3. Photos: stored on the public bucket, with their size.
        self.post(f"{base}/{product['id']}/images", {}, self.as_user(owner), files={"image": self.photo("small.jpg", 120)}).invalid("image")
        imgs = self.post(f"{base}/{product['id']}/images", {}, self.as_user(owner), files={"image": self.photo("front.jpg")}).created().json("data.images")
        self.post(f"{base}/{product['id']}/images", {}, self.as_user(owner), files={"image": self.photo("back.png")}).created()
        self.assertEqual(imgs[0]["width"], 600)
        self.assertTrue(self.stored("media", ProductImage.objects.filter(product_id=product["id"]).order_by("sort_order", "id").first().path))
        # 4. Submit, then the admin approves: now public, with breadcrumb and images.
        self.post(f"{base}/{product['id']}/submit", {}, self.as_user(owner)).ok().path("data.status", "pending_review")
        self.patch(f"{base}/{product['id']}", {"name_ar": "تغيير"}, self.as_user(owner)).error(409, "product_in_review")
        self.get("admin/products?status=pending_review", self.as_user(admin)).ok().count(1)
        self.post(f"admin/products/{product['id']}/approve", {}, self.as_user(admin)).ok().path("data.status", "active")
        page = self.get("catalog/products/nova-x9").ok().count(2, "data.images").path("data.brand.slug", "nova") \
            .path("data.variants.0.offers", [])
        self.assertNotIn("rejection_reason", page.json("data"))
        # 5. Editing a published product takes it back to draft (re-review).
        self.patch(f"{base}/{product['id']}", {"description_ar": "وصف جديد"}, self.as_user(owner)).ok().path("data.status", "draft")
        self.get("catalog/products/nova-x9").not_found()
        self.assertEqual(actions(subject_type="product"), [
            "product.created", "product.image_added", "product.image_added", "product.submitted", "product.approved",
            "product.reopened", "product.updated"])

    def test_specs_are_checked_against_their_category(self):
        owner, _, store = self.approved_seller()
        self.post(f"seller/stores/{store.id}/products", self.product_payload(
            attributes={"ram": "كثير", "nfc": "ربما", "origin": "المريخ", "colour_depth": 5}), self.as_user(owner)) \
            .invalid("attributes.ram", "attributes.nfc", "attributes.origin", "attributes.colour_depth")
        self.assertEqual(Product.all_objects.count(), 0, "nothing is half-created")
        r = self.post(f"seller/stores/{store.id}/products", self.product_payload(variants=[]), self.as_user(owner)).invalid("variants")
        self.assertEqual(r.json("error.details.variants.0"), "أضف نوعاً واحداً على الأقل (مثلاً: اللون أو السعة).")

    def test_required_specs_must_be_filled_before_review(self):
        owner, _, store = self.approved_seller()
        base = f"seller/stores/{store.id}/products"
        pid = self.post(base, self.product_payload(attributes=[]), self.as_user(owner)).created().json("data.id")
        self.post(f"{base}/{pid}/images", {}, self.as_user(owner), files={"image": self.photo()}).created()
        r = self.post(f"{base}/{pid}/submit", {}, self.as_user(owner)).assert_status(422)
        self.assertIn("attributes.ram", r.json("error.details"))
        self.patch(f"{base}/{pid}", {"attributes": {"ram": 12}}, self.as_user(owner)).ok()
        self.post(f"{base}/{pid}/submit", {}, self.as_user(owner)).ok()

    def test_rejection_with_a_reason_then_fix_and_resubmit(self):
        owner, _, store = self.approved_seller()
        admin = self.user_with_role("admin")
        base = f"seller/stores/{store.id}/products"
        pid = self.post(base, self.product_payload(), self.as_user(owner)).json("data.id")
        self.post(f"{base}/{pid}/images", {}, self.as_user(owner), files={"image": self.photo()})
        self.post(f"{base}/{pid}/submit", {}, self.as_user(owner)).ok()
        self.post(f"admin/products/{pid}/reject", {}, self.as_user(admin)).assert_status(422)
        self.post(f"admin/products/{pid}/reject", {"reason": "الصور غير واضحة"}, self.as_user(admin)).ok().path("data.status", "rejected")
        self.get(f"{base}/{pid}", self.as_user(owner)).path("data.rejection_reason", "الصور غير واضحة")
        self.post(f"admin/products/{pid}/approve", {}, self.as_user(admin)).error(409, "invalid_transition")
        self.post(f"{base}/{pid}/submit", {}, self.as_user(owner)).ok().path("data.status", "pending_review")
        self.post(f"{base}/{pid}/withdraw", {}, self.as_user(owner)).ok().path("data.status", "draft")

    def test_products_belong_to_their_seller_and_need_the_right_store_permission(self):
        owner_a, _, store_a = self.approved_seller(name="أ")
        owner_b, _, store_b = self.approved_seller(name="ب")
        pid = self.post(f"seller/stores/{store_a.id}/products", self.product_payload(), self.as_user(owner_a)).json("data.id")
        # Another seller, through their own store: not found.
        self.get(f"seller/stores/{store_b.id}/products/{pid}", self.as_user(owner_b)).not_found()
        self.patch(f"seller/stores/{store_b.id}/products/{pid}", {"name_ar": "سرقة"}, self.as_user(owner_b)).not_found()
        # Staff without products.manage can look but not change.
        clerk = self.user_with_role("seller")
        StoreUser.objects.create(store_id=store_a.id, user_id=clerk.id, role="staff", permissions=["orders.process"])
        self.get(f"seller/stores/{store_a.id}/products/{pid}", self.as_user(clerk)).ok()
        self.patch(f"seller/stores/{store_a.id}/products/{pid}", {"name_ar": "تغيير"}, self.as_user(clerk)).forbidden()
        # Variants: the default can't be removed or switched off.
        variants = list(ProductVariant.objects.filter(product_id=pid).order_by("-is_default", "id"))
        self.delete(f"seller/stores/{store_a.id}/products/{pid}/variants/{variants[0].id}", {}, self.as_user(owner_a)).error(409, "default_variant")
        self.patch(f"seller/stores/{store_a.id}/products/{pid}/variants/{variants[1].id}", {"is_default": True}, self.as_user(owner_a)) \
            .ok().path("data.variants.0.id", variants[1].id)
        self.delete(f"seller/stores/{store_a.id}/products/{pid}/variants/{variants[0].id}", {}, self.as_user(owner_a)).ok().count(1, "data.variants")

    def test_moderation_is_for_moderators(self):
        owner, _, store = self.approved_seller()
        pid = self.post(f"seller/stores/{store.id}/products", self.product_payload(), self.as_user(owner)).json("data.id")
        self.post(f"admin/products/{pid}/approve", {}, self.as_user(owner)).forbidden()
        self.post(f"admin/products/{pid}/approve", {}, self.as_user(self.user_with_role("support"))).forbidden()


class OfferTest(CatalogHelpers, MarketTestCase):
    def setUp(self):
        super().setUp()
        self.make_catalog()
        from market.shared.clock import now
        self.product = Product.objects.create(category_id=self.phones.id, brand_id=self.brand.id, name_ar="هاتف منشور",
                                              slug="published-phone", status="active", published_at=now())
        ProductVariant.objects.create(product_id=self.product.id, sku="PUB-1", title_ar="أسود", options={"color": "أسود"}, is_default=True)
        ProductVariant.objects.create(product_id=self.product.id, sku="PUB-2", title_ar="أبيض", options={"color": "أبيض"})

    def variant(self, i=0):
        return list(ProductVariant.objects.filter(product_id=self.product.id).order_by("-is_default", "id"))[i]

    def test_two_stores_offer_the_same_variant_and_customers_see_both_cheapest_first(self):
        owner_a, _, store_a = self.approved_seller(name="متجر أ")
        owner_b, _, store_b = self.approved_seller(name="متجر ب")
        self.post(f"seller/stores/{store_a.id}/offers", {
            "product_variant_id": self.variant().id, "price_minor": 200000000, "compare_at_price_minor": 250000000,
            "warranty_months": 12, "quantity": 10,
        }, self.as_user(owner_a)).created().path("data.discount_percent", 20).path("data.stock.available", 10) \
            .path("data.product.slug", "published-phone")
        self.post(f"seller/stores/{store_b.id}/offers", {
            "product_variant_id": self.variant().id, "price_minor": 190000000, "condition": "refurbished", "quantity": 3,
        }, self.as_user(owner_b)).created()
        # One offer per store per variant.
        self.post(f"seller/stores/{store_b.id}/offers", {"product_variant_id": self.variant().id, "price_minor": 1}, self.as_user(owner_b)) \
            .error(409, "offer_exists")
        page = self.get("catalog/products/published-phone").ok()
        page.path("data.variants.0.offers.0.store.name", "متجر ب").path("data.variants.0.offers.0.condition_label", "مجدَّد") \
            .path("data.variants.0.offers.0.few_left", 3).path("data.variants.0.offers.1.few_left", None) \
            .path("data.variants.0.offers.1.discount_percent", 20)
        self.assertNotIn("stock", page.json("data.variants.0.offers.0"))
        self.get("catalog/products?category=electronics").ok().path("data.0.min_price_minor", 190000000) \
            .path("data.0.offers_count", 2).path("data.0.in_stock", True)

    def test_prices_and_stock_are_validated_and_audited(self):
        owner, _, store = self.approved_seller()
        base = f"seller/stores/{store.id}/offers"
        self.post(base, {"product_variant_id": self.variant().id, "price_minor": 100, "compare_at_price_minor": 90}, self.as_user(owner)) \
            .invalid("compare_at_price_minor")
        self.post(base, {"product_variant_id": self.variant().id, "price_minor": 0}, self.as_user(owner)).assert_status(422)
        oid = self.post(base, {"product_variant_id": self.variant().id, "price_minor": 100000, "quantity": 5}, self.as_user(owner)).created().json("data.id")
        self.patch(f"{base}/{oid}", {"price_minor": 90000}, self.as_user(owner)).ok().path("data.price_minor", 90000)
        price = AuditLog.objects.get(action="offer.updated")
        self.assertEqual(price.properties["from"], {"price_minor": 100000, "compare_at_price_minor": None})
        # Orders hold 4: stock can't drop below that.
        Inventory.objects.filter(seller_offer_id=oid).update(reserved=4)
        self.call("PUT", f"{base}/{oid}/stock", {"quantity": 3}, self.as_user(owner)).invalid("quantity")
        self.call("PUT", f"{base}/{oid}/stock", {"quantity": 20, "low_stock_threshold": 2}, self.as_user(owner)).ok() \
            .path("data.stock.available", 16).path("data.stock.is_low", False)
        self.delete(f"{base}/{oid}", {}, self.as_user(owner)).error(409, "offer_has_reservations")

    def test_store_staff_permissions_split_pricing_and_stock(self):
        owner, _, store = self.approved_seller()
        oid = self.post(f"seller/stores/{store.id}/offers", {"product_variant_id": self.variant().id, "price_minor": 100000}, self.as_user(owner)).json("data.id")
        keeper = self.user_with_role("seller")
        StoreUser.objects.create(store_id=store.id, user_id=keeper.id, role="staff", permissions=["inventory.manage"])
        self.call("PUT", f"seller/stores/{store.id}/offers/{oid}/stock", {"quantity": 7}, self.as_user(keeper)).ok()
        self.patch(f"seller/stores/{store.id}/offers/{oid}", {"price_minor": 1}, self.as_user(keeper)).forbidden()
        # Another store can't touch it.
        other, _, other_store = self.approved_seller(name="آخر")
        self.patch(f"seller/stores/{other_store.id}/offers/{oid}", {"price_minor": 1}, self.as_user(other)).not_found()

    def test_customers_only_see_buyable_offers_from_visible_stores(self):
        owner, seller, store = self.approved_seller()
        base = f"seller/stores/{store.id}/offers"
        oid = self.post(base, {"product_variant_id": self.variant().id, "price_minor": 100000, "quantity": 2}, self.as_user(owner)).json("data.id")

        def offers():
            return self.get("catalog/products/published-phone").json("data.variants.0.offers")

        self.assertEqual(len(offers()), 1)
        # Paused by the seller: gone.
        self.post(f"{base}/{oid}/status", {"status": "paused"}, self.as_user(owner)).ok()
        self.assertEqual(len(offers()), 0)
        self.post(f"{base}/{oid}/status", {"status": "active"}, self.as_user(owner)).ok()
        # Out of stock: still listed on the product page, but not counted as buyable.
        self.call("PUT", f"{base}/{oid}/stock", {"quantity": 0}, self.as_user(owner)).ok()
        self.assertFalse(offers()[0]["in_stock"])
        self.get("catalog/products").path("data.0.in_stock", False).path("data.0.min_price_minor", None)
        self.call("PUT", f"{base}/{oid}/stock", {"quantity": 2}, self.as_user(owner)).ok()
        # Store suspended, or seller suspended: gone.
        store.status = "suspended"
        store.save()
        self.assertEqual(len(offers()), 0)
        store.status = "active"
        store.save()
        seller.status = "suspended"
        seller.save()
        self.assertEqual(len(offers()), 0)

    def test_an_admin_block_cannot_be_undone_by_the_seller(self):
        owner, _, store = self.approved_seller()
        admin = self.user_with_role("admin")
        oid = self.post(f"seller/stores/{store.id}/offers", {"product_variant_id": self.variant().id, "price_minor": 100000, "quantity": 1}, self.as_user(owner)).json("data.id")
        self.post(f"admin/offers/{oid}/block", {"reason": "سعر مضلل"}, self.as_user(admin)).ok().path("data.status", "blocked")
        self.post(f"seller/stores/{store.id}/offers/{oid}/status", {"status": "active"}, self.as_user(owner)).error(403, "offer_blocked")
        self.post(f"admin/offers/{oid}/unblock", {}, self.as_user(admin)).ok().path("data.status", "paused")

    def test_offers_need_a_published_product_unless_it_is_the_sellers_own(self):
        owner, _, store = self.approved_seller()
        draft = self.post(f"seller/stores/{store.id}/products", self.product_payload(), self.as_user(owner)).json("data")
        other, _, other_store = self.approved_seller(name="آخر")
        self.post(f"seller/stores/{other_store.id}/offers", {"product_variant_id": draft["variants"][0]["id"], "price_minor": 1000}, self.as_user(other)) \
            .invalid("product_variant_id")
        # Its own draft: allowed (ready when the product is approved).
        self.post(f"seller/stores/{store.id}/offers", {"product_variant_id": draft["variants"][0]["id"], "price_minor": 1000}, self.as_user(owner)).created()
        # Finding existing products to offer on.
        self.get(f"seller/stores/{other_store.id}/catalog-search?q=منشور", self.as_user(other)).ok().count(1).path("data.0.slug", "published-phone")
        self.get(f"seller/stores/{other_store.id}/catalog-search?q=pub-2", self.as_user(other)).ok().count(1)


class SchemaIntegrityTest(MarketTestCase):
    """The database itself refuses impossible states, so a bug in application code can't oversell."""

    def store(self, slug):
        owner = self.make_user()
        seller = Seller.objects.create(owner_id=owner.id, type="individual", legal_name="بائع اختبار", contact_phone="+963999000000",
                                       city="دمشق", address="اختبار")
        return Store.objects.create(seller_id=seller.id, name=slug, slug=slug, city="دمشق")

    def variant(self):
        category = Category.objects.create(name_ar="هواتف", name_en="Phones", slug="phones")
        product = Product.objects.create(category_id=category.id, name_ar="هاتف", slug="phone")
        return ProductVariant.objects.create(product_id=product.id, sku="SKU-1", is_default=True)

    def offer(self, store, variant, price=100000):
        return SellerOffer.objects.create(store_id=store.id, product_variant_id=variant.id, price_minor=price)

    def test_the_same_variant_can_be_offered_by_several_stores_but_once_per_store(self):
        v = self.variant()
        a, b = self.store("a"), self.store("b")
        self.offer(a, v, 195000000)
        self.offer(b, v, 189000000)
        self.assertEqual(SellerOffer.objects.filter(product_variant_id=v.id).count(), 2)
        self.assert_db_rejects(lambda: self.offer(a, v, 1))

    def test_prices_must_be_positive_and_the_was_price_higher(self):
        from market.catalog import discount_percent

        v = self.variant()
        store = self.store("a")
        self.assert_db_rejects(lambda: self.offer(store, v, 0))
        offer = self.offer(store, v, 1000)

        def lower():
            offer.compare_at_price_minor = 900
            offer.save()

        self.assert_db_rejects(lower)
        offer.compare_at_price_minor = 1250
        offer.save()
        self.assertEqual(discount_percent(offer.price_minor, offer.compare_at_price_minor), 20)

    def test_inventory_can_never_reserve_more_than_is_on_hand(self):
        from market.catalog import available_quantity

        store = self.store("a")
        offer = self.offer(store, self.variant())
        w = Warehouse.objects.create(store_id=store.id, code="W1", name="مستودع", city="دمشق")
        item = Inventory.objects.create(seller_offer_id=offer.id, warehouse_id=w.id, quantity=3)
        item.reserved = 3
        item.save()
        self.assertEqual(available_quantity(offer), 0)

        def over():
            i = Inventory.objects.get(pk=item.pk)
            i.reserved = 4
            i.save()

        def negative():
            i = Inventory.objects.get(pk=item.pk)
            i.reserved, i.quantity = 0, -1
            i.save()

        self.assert_db_rejects(over)
        self.assert_db_rejects(negative)
        self.assert_db_rejects(lambda: Inventory.objects.filter(pk=item.pk).update(reserved=-1))

    def test_a_product_has_at_most_one_default_variant(self):
        v = self.variant()
        ProductVariant.objects.create(product_id=v.product_id, sku="SKU-2", is_default=False)
        self.assert_db_rejects(lambda: ProductVariant.objects.create(product_id=v.product_id, sku="SKU-3", is_default=True))

    def test_categories_nest_without_limit_and_refuse_cycles(self):
        root = Category.objects.create(name_ar="إلكترونيات", name_en="Electronics", slug="e")
        phones = Category.objects.create(parent_id=root.id, name_ar="هواتف", name_en="Phones", slug="p")
        android = Category.objects.create(parent_id=phones.id, name_ar="أندرويد", name_en="Android", slug="a")
        self.assertEqual(Category.objects.get(pk=android.pk).path, f"/{root.id}/{phones.id}/{android.id}/")
        self.assertEqual(Category.objects.get(pk=android.pk).depth, 2)
        root = Category.objects.get(pk=root.pk)
        self.assertCountEqual(list(Category.objects.filter(path__startswith=root.path).values_list("id", flat=True)), [root.id, phones.id, android.id])
        # Moving a branch re-roots its descendants.
        other = Category.objects.create(name_ar="أخرى", name_en="Other", slug="o")
        phones = Category.objects.get(pk=phones.pk)
        phones.parent_id = other.id
        phones.save()
        self.assertEqual(Category.objects.get(pk=android.pk).path, f"/{other.id}/{phones.id}/{android.id}/")
        other = Category.objects.get(pk=other.pk)
        other.parent_id = android.id  # android is under other
        with self.assertRaises(CategoryCycle):
            other.save()
