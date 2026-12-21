from urllib.parse import urlencode

from django.conf import settings

from market import search
from market.models import (Brand, Category, Inventory, Product, ProductAttribute, ProductAttributeValue, ProductVariant,
                           SearchQuery, SellerOffer, Warehouse)
from market.shared.clock import now
from market.tests.base import MarketTestCase


class CustomerHelpers:
    """A small shop: electronics > phones and kitchen, two brands, two stores, published products with stock."""

    def make_shop(self):
        self.electronics = Category.objects.create(name_ar="إلكترونيات", name_en="Electronics", slug="electronics")
        self.phones = Category.objects.create(name_ar="هواتف", name_en="Phones", slug="phones", parent_id=self.electronics.id)
        self.kitchen = Category.objects.create(name_ar="المطبخ", name_en="Kitchen", slug="kitchen")
        Brand.objects.create(name_ar="نوفا", name_en="Nova", slug="nova")
        Brand.objects.create(name_ar="قاسيون", name_en="Qasioun", slug="qasioun")
        ProductAttribute.objects.create(category_id=self.phones.id, code="ram", name_ar="الذاكرة", name_en="RAM", type="number", unit="GB", better="higher")
        ProductAttribute.objects.create(category_id=self.phones.id, code="battery", name_ar="البطارية", name_en="Battery", type="number", unit="mAh", better="higher")
        ProductAttribute.objects.create(category_id=self.phones.id, code="processor", name_ar="المعالج", name_en="CPU", type="text")
        _, _, self.store_a = self.approved_seller(name="متجر الأمل")
        _, _, self.store_b = self.approved_seller(name="متجر النور")
        for store in (self.store_a, self.store_b):
            Warehouse.objects.create(store_id=store.id, code=f"W{store.id}", name="رئيسي", city="دمشق")

    def publish(self, slug, name_ar, name_en, category, brand, offers, specs=None):
        """offers: {"a"|"b": (price, was, stock)}"""
        product = Product.objects.create(
            category_id=category.id, brand_id=Brand.objects.get(slug=brand).id if brand else None, name_ar=name_ar,
            name_en=name_en, slug=slug, description_ar="وصف", status="active", published_at=now())
        variant = ProductVariant.objects.create(product_id=product.id, sku=slug.upper(), title_ar="أساسي", is_default=True)
        for code, value in (specs or {}).items():
            attribute = ProductAttribute.objects.get(code=code)
            numeric = isinstance(value, (int, float))
            ProductAttributeValue.objects.create(product_id=product.id, product_attribute_id=attribute.id,
                                                 value_number=value if numeric else None, value_text=None if numeric else value)
        for key, (price, was, stock) in offers.items():
            store = self.store_a if key == "a" else self.store_b
            offer = SellerOffer.objects.create(store_id=store.id, product_variant_id=variant.id, price_minor=price,
                                               compare_at_price_minor=was, warranty_months=12, status="active")
            Inventory.objects.create(seller_offer_id=offer.id, warehouse_id=Warehouse.objects.filter(store_id=store.id).first().id, quantity=stock)
        return product

    def offer_of(self, product, store):
        return SellerOffer.objects.get(store_id=store.id, product_variant__product_id=product.id)


class StorefrontTest(CustomerHelpers, MarketTestCase):
    def setUp(self):
        super().setUp()
        self.make_shop()

    def test_comparison_highlights_the_best_value_and_differences(self):
        self.publish("x5", "نوفا X5", None, self.phones, "nova", {"a": (195000000, None, 5), "b": (189000000, None, 1)}, {"ram": 8, "battery": 5000, "processor": "N8"})
        self.publish("x3", "نوفا X3", None, self.phones, "nova", {"b": (99000000, None, 5)}, {"ram": 4, "battery": 5000, "processor": "N5"})
        result = self.get("catalog/compare?products=x5,x3").ok().json("data")
        rows = {r["key"]: r for r in result["rows"]}
        self.assertEqual([p["slug"] for p in result["products"]], ["x5", "x3"])
        self.assertEqual(rows["price"]["best"], [1], "cheaper wins")
        self.assertEqual(rows["spec.ram"]["best"], [0], "more RAM wins")
        self.assertTrue(rows["spec.ram"]["differs"])
        self.assertFalse(rows["spec.battery"]["differs"])
        self.assertEqual(rows["spec.battery"]["best"], [], "a tie has no winner")
        self.assertEqual(rows["spec.battery"]["values"], [5000, 5000])
        self.assertFalse(rows["brand"]["differs"])
        self.assertEqual(rows["stores"]["best"], [0])
        self.assertEqual(rows["spec.processor"]["group"], "specs")
        self.get("catalog/compare?products=x5").assert_status(422)
        self.get("catalog/compare?products=a,b,c,d,e").assert_status(422)

    def test_favorites_are_personal_and_shown_on_the_product_page(self):
        phone = self.publish("x5", "نوفا X5", None, self.phones, "nova", {"a": (195000000, None, 5)})
        user = self.user_with_role("customer")
        h = self.as_user(user)
        self.call("PUT", f"me/favorites/{phone.id}", {}, h).ok().path("data.is_favorite", True)
        self.call("PUT", f"me/favorites/{phone.id}", {}, h).ok()  # idempotent
        self.get("me/favorites/ids", h).path("data", [phone.id])
        self.get("me/favorites", h).path("data.0.slug", "x5").path("data.0.min_price_minor", 195000000)
        self.get("catalog/products/x5", h).path("data.is_favorite", True)
        self.get("catalog/products/x5").path("data.is_favorite", False)
        self.get("me/favorites/ids", self.as_user(self.user_with_role("customer"))).path("data", [])
        self.delete(f"me/favorites/{phone.id}", {}, h).ok().path("data.is_favorite", False)
        self.get("me/favorites", h).path("data", [])
        # Unpublished products can't be saved.
        draft = self.publish("draft", "مسودة", None, self.phones, None, {})
        draft.status = "draft"
        draft.save()
        self.call("PUT", f"me/favorites/{draft.id}", {}, h).not_found()

    def test_home_page_sections(self):
        self.publish("x5", "نوفا X5", None, self.phones, "nova", {"a": (195000000, 215000000, 5)})
        self.publish("pan", "طناجر", None, self.kitchen, None, {"b": (49900000, 99800000, 3)})
        self.publish("gone", "نفد", None, self.kitchen, None, {"b": (100, 200, 0)})
        home = self.get("catalog/home").ok().json("data")
        self.assertTrue(home["banners"])
        self.assertEqual([c["slug"] for c in home["categories"]], ["electronics", "kitchen"])
        # Biggest discount first; nothing that can't be bought.
        self.assertEqual([p["slug"] for p in home["daily_offers"]], ["pan", "x5"])
        self.assertNotIn("gone", [p["slug"] for p in home["featured"]])
        self.assertEqual(len(home["popular_stores"]), 2)
        self.assertEqual(len(home["recommended"]), 2)

    def test_product_page_extras_similar_products_and_return_policy(self):
        self.store_a.return_policy = "إرجاع خلال 7 أيام"
        self.store_a.save()
        self.publish("x5", "نوفا X5", None, self.phones, "nova", {"a": (195000000, None, 5)})
        self.publish("x3", "نوفا X3", None, self.phones, "nova", {"a": (99000000, None, 5)})
        self.publish("pan", "طناجر", None, self.kitchen, None, {"a": (49900000, None, 3)})
        self.get("catalog/products/x5").path("data.variants.0.offers.0.store.return_policy", "إرجاع خلال 7 أيام")
        self.get("catalog/products/x5/similar").ok().path("data.0.slug", "x3").count(1)
        self.assertEqual(Product.objects.count(), 3)


class SearchTest(CustomerHelpers, MarketTestCase):
    """Runs against a real Meilisearch (MEILISEARCH_HOST), on its own test_market_ indexes."""

    def setUp(self):
        super().setUp()
        old = dict(settings.MEILISEARCH)
        self.addCleanup(lambda: settings.MEILISEARCH.update(old))
        settings.MEILISEARCH["sync"] = True
        self.make_shop()
        self.publish("nova-x5", "هاتف نوفا X5", "Nova X5 phone", self.phones, "nova", {"a": (195000000, 215000000, 5), "b": (189000000, None, 2)}, {"ram": 8})
        self.publish("nova-x3", "هاتف نوفا X3", "Nova X3 phone", self.phones, "nova", {"b": (99000000, None, 10)}, {"ram": 4})
        self.publish("qasioun-pan", "طقم طناجر قاسيون", "Qasioun pan set", self.kitchen, "qasioun", {"a": (49900000, 56000000, 3)})
        self.publish("ghost-phone", "هاتف بدون مخزون", "Out of stock phone", self.phones, None, {"a": (50000000, None, 0)})
        search.flush()
        search.rebuild()

    def search(self, query):
        return self.get("catalog/search?" + urlencode(query, doseq=True)).ok().json()

    def slugs(self, query):
        return [p["slug"] for p in self.search(query)["data"]]

    def test_arabic_spelling_variants_synonyms_and_english_all_match(self):
        self.assertEqual(self.search({"q": "نوفا"})["meta"]["engine"], "meilisearch")
        self.assertCountEqual(self.slugs({"q": "نوفا"}), ["nova-x5", "nova-x3"])
        self.assertCountEqual(self.slugs({"q": "nova"}), ["nova-x5", "nova-x3"])
        # Ta marbuta for alef, Arabic-Indic digits, a synonym, a category name without hamza.
        self.assertIn("nova-x5", self.slugs({"q": "نوفة"}))
        self.assertEqual(self.slugs({"q": "نوفا X٥"})[0], "nova-x5")
        self.assertIn("nova-x3", self.slugs({"q": "موبايل"}))
        self.assertIn("nova-x3", self.slugs({"q": "الكترونيات"}))
        self.assertEqual(self.slugs({"q": "طنجرة"}), ["qasioun-pan"])
        self.assertEqual(self.slugs({"q": "ثلاجة"}), [])

    def test_filters_sorting_and_facets(self):
        result = self.search({"category": "electronics", "in_stock": 1, "sort": "price_asc"})
        self.assertEqual([p["slug"] for p in result["data"]], ["nova-x3", "nova-x5"])
        self.assertEqual(result["data"][1]["min_price_minor"], 189000000, "live lowest price from the database")
        self.assertEqual(result["meta"]["facets"]["categories"], [{"slug": "phones", "name_ar": "هواتف", "count": 2}])
        self.assertEqual(self.slugs({"min_price": 100000000}), ["nova-x5"])
        self.assertEqual(self.slugs({"brands[]": ["qasioun"]}), ["qasioun-pan"])
        self.assertCountEqual(self.slugs({"stores[]": [self.store_b.id]}), ["nova-x5", "nova-x3"])
        facets = self.search({"q": "هاتف"})["meta"]["facets"]
        self.assertEqual(next(b for b in facets["brands"] if b["slug"] == "nova")["count"], 2)
        self.assertEqual(sorted(s["name"] for s in facets["stores"]), ["متجر الأمل", "متجر النور"])

    def test_the_index_follows_price_stock_and_store_changes(self):
        def cheapest():
            data = self.search({"q": "nova x5"})["data"]
            return data[0]["min_price_minor"] if data else None

        # Store B (cheapest) is suspended: only store A's offer counts.
        self.store_b.status = "suspended"
        self.store_b.save()
        search.flush()
        self.assertEqual(cheapest(), 195000000)
        self.assertEqual(self.slugs({"stores[]": [self.store_b.id]}), [])
        # Store A runs out too: out of stock, filtered by in_stock.
        Inventory.objects.update(quantity=0)
        self.offer_of(Product.objects.get(slug="nova-x5"), self.store_a).save()
        search.flush()
        self.assertEqual(self.slugs({"q": "nova", "in_stock": 1}), [])

    def test_search_keeps_working_when_meilisearch_is_down(self):
        settings.MEILISEARCH["host"] = "http://127.0.0.1:1"
        result = self.search({"q": "نوفا", "sort": "price_asc"})
        self.assertEqual(result["meta"]["engine"], "database")
        self.assertEqual([p["slug"] for p in result["data"]], ["nova-x3", "nova-x5"])

    def test_autocomplete_and_popular_searches(self):
        r = self.get("catalog/autocomplete?" + urlencode({"q": "هوات"})).ok().path("data.categories.0.slug", "phones")
        self.assertIn("nova-x5", [p["slug"] for p in r.json("data.products")])
        for q in ("نوفا", "نوفا", "طناجر", "ثلاجة"):
            self.search({"q": q})
        # Counted in normalized form; searches that found nothing are left out.
        self.get("catalog/popular-searches").ok().path("data", ["نوفا", "طناجر"])
        self.assertTrue(SearchQuery.objects.filter(query="ثلاجه", last_results=0).exists())
