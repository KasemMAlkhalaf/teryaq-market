"""A small FICTIONAL marketplace for development and demos (was DemoMarketplaceSeeder): accounts,
sellers, stores, a nested category tree with specs, fictional brands, products with variants,
competing offers and stock, and two sample orders through the real checkout.

Every person, business, brand, product and price here is invented and labelled "تجريبي".
Idempotent: re-running updates instead of duplicating. Refuses to run in production.
"""
import io
import re
import zlib

from django.conf import settings
from django.db import transaction

from . import cart as cart_service, orders as order_service
from .conf import cfg
from .models import (Brand, Category, Coupon, Inventory, Order, Product, ProductAttribute, ProductAttributeValue,
                     ProductImage, ProductVariant, Seller, SellerDocument, SellerOffer, SellerOrder, Store, StoreUser,
                     User, UserAddress, Warehouse)
from .shared.clock import now
from .shared.storage import disk

PASSWORD = "Demo12345"
TAG = "تجريبي"
NOTE = "منتج تجريبي: بيانات وهمية لأغراض التطوير والعرض فقط."


def run():
    if settings.APP_ENV == "production":
        raise RuntimeError("Demo data must never be seeded in production.")
    with transaction.atomic():
        _accounts()
        categories = _category_tree()
        _attributes(categories)
        brands = _brands()
        stores = _sellers_and_stores()
        _products(stores, categories, brands)
        _pending_product(stores, categories, brands)
        _staff_and_applicants(stores)
        _customer_and_orders()


# ---------------------------------------------------------------- accounts

def _user(phone, name, role):
    e164 = "+963" + phone[1:]
    user = User.objects.filter(phone=e164).first() or User(phone=e164)
    user.name = name
    user.set_password(PASSWORD)
    if user.phone_verified_at is None:
        user.phone_verified_at = now()
    user.save()
    user.assign_role(role)
    return user


def _accounts():
    _user("0999000001", "مدير المنصة (تجريبي)", "super_admin")
    _user("0999000002", "موظف دعم (تجريبي)", "support")
    _user("0999000021", "زبون تجريبي", "customer")


# ---------------------------------------------------------------- catalog structure

TREE = [
    ("electronics", "إلكترونيات", "Electronics", "devices", [
        ("phones", "هواتف محمولة", "Mobile phones", "smartphone"),
        ("laptops", "حواسيب محمولة", "Laptops", "laptop"),
        ("headphones", "سماعات", "Headphones", "headphones"),
        ("smartwatches", "ساعات ذكية", "Smartwatches", "watch"),
    ]),
    ("fashion", "أزياء", "Clothing", "checkroom", [
        ("men", "رجالي", "Men", "man"),
        ("women", "نسائي", "Women", "woman"),
        ("kids-fashion", "أطفال", "Kids", "child_care"),
    ]),
    ("home-kitchen", "المنزل والمطبخ", "Home & Kitchen", "kitchen", [
        ("cookware", "أدوات الطبخ", "Cookware", "skillet"),
        ("small-appliances", "أجهزة منزلية صغيرة", "Small appliances", "blender"),
    ]),
    ("beauty", "الجمال والعناية", "Beauty & Personal Care", "spa", []),
    ("sports", "رياضة", "Sports", "sports_soccer", []),
    ("kids", "الأطفال والألعاب", "Children & Toys", "toys", []),
    ("books", "كتب وقرطاسية", "Books & Stationery", "menu_book", []),
    ("automotive", "السيارات", "Automotive", "directions_car", []),
    ("supermarket", "سوبرماركت", "Supermarket", "local_grocery_store", [
        ("drinks", "مشروبات", "Drinks", "local_cafe"),
        ("pantry", "مواد غذائية", "Pantry", "kitchen"),
    ]),
    ("furniture", "أثاث", "Furniture", "chair", []),
]


def _category(slug, ar, en, icon, sort, parent):
    c = Category.objects.filter(slug=slug).first() or Category(slug=slug)
    c.parent_id = parent.id if parent else None
    c.name_ar, c.name_en, c.icon, c.sort_order, c.is_active = ar, en, icon, sort, True
    c.save()
    return c


def _category_tree():
    out = {}
    for i, (slug, ar, en, icon, children) in enumerate(TREE):
        parent = out[slug] = _category(slug, ar, en, icon, i, None)
        for j, (c_slug, c_ar, c_en, c_icon) in enumerate(children):
            out[c_slug] = _category(c_slug, c_ar, c_en, c_icon, j, parent)
    return out


SPECS = {
    "phones": [
        ("ram", "الذاكرة العشوائية", "RAM", "number", "GB", "higher", True),
        ("storage", "سعة التخزين", "Storage", "number", "GB", "higher", True),
        ("processor", "المعالج", "Processor", "text", None, None, False),
        ("display", "حجم الشاشة", "Display", "number", "inch", None, True),
        ("battery", "البطارية", "Battery", "number", "mAh", "higher", True),
        ("camera", "الكاميرا الخلفية", "Main camera", "number", "MP", "higher", False),
    ],
    "laptops": [
        ("ram", "الذاكرة العشوائية", "RAM", "number", "GB", "higher", True),
        ("storage", "سعة التخزين", "Storage", "number", "GB", "higher", True),
        ("processor", "المعالج", "Processor", "text", None, None, False),
        ("display", "حجم الشاشة", "Display", "number", "inch", None, True),
        ("weight", "الوزن", "Weight", "number", "kg", "lower", False),
    ],
    "headphones": [
        ("battery_hours", "عمر البطارية", "Battery life", "number", "h", "higher", False),
        ("noise_cancelling", "عزل الضجيج", "Noise cancelling", "boolean", None, None, True),
        ("connection", "نوع الاتصال", "Connection", "option", None, None, True),
    ],
}


def _attributes(categories):
    for category, specs in SPECS.items():
        cid = categories[category].id
        for i, (code, ar, en, kind, unit, better, filterable) in enumerate(specs):
            a = ProductAttribute.objects.filter(category_id=cid, code=code).first() or ProductAttribute(category_id=cid, code=code)
            a.name_ar, a.name_en, a.type, a.unit, a.better = ar, en, kind, unit, better
            a.is_filterable, a.is_comparable = filterable, True
            # Can't submit a phone or laptop without these.
            a.is_required = code in ("ram", "storage")
            a.options = ["بلوتوث", "سلكي", "بلوتوث وسلكي"] if code == "connection" else None
            a.sort_order = i
            a.save()


def _brands():
    """Invented brand names: no real trademarks in demo data."""
    out = {}
    for slug, ar, en in (("nova", "نوفا", "Nova"), ("sham-tech", "شام تك", "ShamTech"), ("qasioun", "قاسيون", "Qasioun"),
                         ("yasmin", "ياسمين", "Yasmin"), ("barada", "بردى", "Barada")):
        b = Brand.objects.filter(slug=slug).first() or Brand(slug=slug)
        b.name_ar, b.name_en, b.is_active = ar, en, True
        b.save()
        out[slug] = b
    return out


# ---------------------------------------------------------------- sellers and stores

STORE_DEFS = {
    "amal": ("0999000011", "صاحب متجر الأمل", "company", "شركة الأمل للتجارة", "متجر الأمل للإلكترونيات", "دمشق", "المزة، شارع الفيلات الغربية"),
    "noor": ("0999000012", "صاحبة متجر النور", "individual", "نور الحلبي", "النور ديجيتال", "حلب", "العزيزية"),
    "bayt": ("0999000013", "صاحب بيت الأناقة", "company", "بيت الأناقة للألبسة", "بيت الأناقة", "دمشق", "الصالحية"),
    "souq": ("0999000014", "صاحب سوق الضيعة", "individual", "سامر العلي", "سوق الضيعة", "حمص", "الحمرا"),
}


def _member(store, user, role, permissions=None, overwrite=False):
    m = StoreUser.objects.filter(store_id=store.id, user_id=user.id).first()
    if m is None:
        StoreUser.objects.create(store_id=store.id, user_id=user.id, role=role, permissions=permissions)
    elif overwrite:
        m.role, m.permissions = role, permissions
        m.save()


def _sellers_and_stores():
    admin = User.objects.get(phone="+963999000001")
    stores = {}
    for key, (phone, owner_name, kind, legal, store_name, city, address) in STORE_DEFS.items():
        owner = _user(phone, f"{owner_name} ({TAG})", "seller")
        seller = Seller.all_objects.filter(owner_id=owner.id).first() or Seller(owner_id=owner.id)
        seller.type, seller.legal_name, seller.contact_phone = kind, f"{legal} ({TAG})", owner.phone
        seller.city, seller.address = city, address
        seller.status, seller.reviewed_by = "approved", admin.id
        seller.reviewed_at = seller.reviewed_at or now()
        seller.save()

        store = Store.all_objects.filter(slug=f"demo-{key}").first() or Store(slug=f"demo-{key}")
        store.name = store_name
        store.description = f"متجر {TAG} لأغراض التطوير، ليس متجراً حقيقياً."
        store.city, store.address, store.phone = city, address, owner.phone
        store.return_policy = "إرجاع خلال 7 أيام بحالة المنتج الأصلية (سياسة تجريبية)."
        store.seller_id = seller.id
        store.status = "active"
        store.save()
        _member(store, owner, "owner", overwrite=True)

        w = Warehouse.objects.filter(code=f"DEMO-{key.upper()}").first() or Warehouse(code=f"DEMO-{key.upper()}")
        w.store_id, w.name, w.city, w.address = store.id, f"مستودع {store_name}", city, address
        w.save()
        stores[key] = store
    return stores


def _staff_and_applicants(stores):
    """A manager and a staff member in متجر الأمل, and one application waiting for review."""
    manager = _user("0999000016", f"مديرة متجر الأمل ({TAG})", "seller")
    staff = _user("0999000017", f"موظف متجر الأمل ({TAG})", "seller")
    _member(stores["amal"], manager, "manager", [], overwrite=True)
    _member(stores["amal"], staff, "staff", ["orders.process", "inventory.manage"], overwrite=True)

    # An applicant, not yet a seller: still only a customer.
    applicant = _user("0999000015", f"متقدّم للبيع ({TAG})", "customer")
    seller = Seller.all_objects.filter(owner_id=applicant.id).first() or Seller(owner_id=applicant.id)
    seller.type, seller.legal_name = "company", f"شركة الياسمين للعطور ({TAG})"
    seller.commercial_register_no, seller.contact_phone = "DEMO-CR-0015", applicant.phone
    seller.city, seller.address = "اللاذقية", f"شارع بغداد (عنوان {TAG})"
    seller.status = "pending"
    seller.save()

    if not SellerDocument.objects.filter(seller_id=seller.id).exists():
        path = f"sellers/{seller.id}/demo-commercial-register.pdf"
        pdf = demo_pdf("DEMO - fictional commercial register")
        disk("private").put(path, pdf)
        SellerDocument.objects.create(seller_id=seller.id, type="commercial_register", disk="private", path=path,
                                      original_name="سجل تجاري تجريبي.pdf", mime_type="application/pdf",
                                      size_bytes=len(pdf), status="pending")


def demo_pdf(text):
    """A tiny valid one-page PDF with one line of text."""
    stream = f"BT /F1 18 Tf 50 750 Td ({text}) Tj ET"
    objects = [
        "<< /Type /Catalog /Pages 2 0 R >>",
        "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
        "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>",
        f"<< /Length {len(stream)} >>\nstream\n{stream}\nendstream",
        "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
    ]
    pdf = "%PDF-1.4\n"
    offsets = []
    for i, obj in enumerate(objects):
        offsets.append(len(pdf))
        pdf += f"{i + 1} 0 obj\n{obj}\nendobj\n"
    xref = len(pdf)
    pdf += f"xref\n0 {len(objects) + 1}\n0000000000 65535 f \n"
    for off in offsets:
        pdf += f"{off:010d} 00000 n \n"
    return (pdf + f"trailer << /Size {len(objects) + 1} /Root 1 0 R >>\nstartxref\n{xref}\n%%EOF\n").encode()


# ---------------------------------------------------------------- products

# (slug, category, brand, ar, en, specs, variants: [(sku, title, options, variant specs, {store: (price, was, stock)})])
CATALOG = [
    ("nova-x5", "phones", "nova", "هاتف نوفا X5", "Nova X5 phone",
     {"ram": 8, "processor": "نوفا N8 ثماني النواة", "display": 6.6, "battery": 5000, "camera": 50},
     [("NOVA-X5-128-BLK", "128GB · أسود", {"storage": "128GB", "color": "أسود"}, {"storage": 128},
       {"amal": (1950000, 2150000, 12), "noor": (1890000, None, 4)}),
      ("NOVA-X5-256-BLU", "256GB · أزرق", {"storage": "256GB", "color": "أزرق"}, {"storage": 256},
       {"amal": (2250000, None, 6)})]),
    ("nova-x3", "phones", "nova", "هاتف نوفا X3", "Nova X3 phone",
     {"ram": 4, "storage": 64, "processor": "نوفا N5", "display": 6.5, "battery": 4500, "camera": 13},
     [("NOVA-X3-64", "64GB", {"storage": "64GB"}, {}, {"noor": (990000, 1100000, 20)})]),
    ("shamtech-s12", "phones", "sham-tech", "هاتف شام تك S12", "ShamTech S12 phone",
     {"ram": 12, "storage": 256, "processor": "شام تك سريع 9", "display": 6.8, "battery": 5500, "camera": 108},
     [("ST-S12-256", "256GB", {"storage": "256GB"}, {}, {"amal": (3490000, 3790000, 3)})]),
    ("qasioun-book-14", "laptops", "qasioun", "حاسوب قاسيون بوك 14", "Qasioun Book 14",
     {"ram": 16, "storage": 512, "processor": "قاسيون K7", "display": 14, "weight": 1.4},
     [("QB14-16-512", "16GB / 512GB", {"ram": "16GB"}, {}, {"amal": (6200000, None, 2), "noor": (6150000, 6500000, 1)})]),
    ("barada-buds", "headphones", "barada", "سماعات بردى اللاسلكية", "Barada wireless headphones",
     {"battery_hours": 30, "noise_cancelling": True, "connection": "بلوتوث"},
     [("BRD-BUDS-BLK", "أسود", {"color": "أسود"}, {}, {"amal": (149000, 199000, 25), "noor": (155000, None, 10)})]),
    ("yasmin-shirt", "men", "yasmin", "قميص قطني رجالي ياسمين", "Yasmin men's cotton shirt", {},
     [("YSM-SHIRT-M-WHT", "M · أبيض", {"size": "M", "color": "أبيض"}, {}, {"bayt": (89000, None, 15)}),
      ("YSM-SHIRT-L-WHT", "L · أبيض", {"size": "L", "color": "أبيض"}, {}, {"bayt": (89000, None, 9)}),
      ("YSM-SHIRT-L-BLU", "L · أزرق", {"size": "L", "color": "أزرق"}, {}, {"bayt": (92000, None, 0)})]),
    ("qasioun-pan", "cookware", "qasioun", "طقم طناجر قاسيون 10 قطع", "Qasioun 10-piece cookware set", {},
     [("QSN-PAN-10", None, {}, {}, {"souq": (499000, 560000, 5)})]),
    ("souq-olive-oil", "pantry", None, "زيت زيتون بلدي 1 لتر", "Local olive oil 1L", {},
     [("SOUQ-OIL-1L", None, {}, {}, {"souq": (65000, None, 40)})]),
]


def _spec(product, category_id, code, value):
    attribute = ProductAttribute.objects.filter(category_id=category_id, code=code).first()
    if attribute is None:
        raise RuntimeError(f"Demo spec [{code}] isn't defined for {product.slug}'s category.")
    v = ProductAttributeValue.objects.filter(product_id=product.id, product_attribute_id=attribute.id).first() \
        or ProductAttributeValue(product_id=product.id, product_attribute_id=attribute.id)
    v.value_text = value if isinstance(value, str) else None
    v.value_number = value if isinstance(value, (int, float)) and not isinstance(value, bool) else None
    v.value_boolean = value if isinstance(value, bool) else None
    v.save()


def _variant(product, sku, title, options, is_default):
    v = ProductVariant.objects.filter(product_id=product.id, sku=sku).first() or ProductVariant(product_id=product.id, sku=sku)
    v.title_ar, v.options, v.is_default, v.is_active = title, options, is_default, True
    v.save()
    return v


def _products(stores, categories, brands):
    for slug, category_slug, brand_slug, ar, en, specs, variants in CATALOG:
        category = categories[category_slug]
        product = Product.all_objects.filter(slug=f"demo-{slug}").first() or Product(slug=f"demo-{slug}")
        product.category_id = category.id
        product.brand_id = brands[brand_slug].id if brand_slug else None
        product.name_ar, product.name_en = ar, en
        product.description_ar, product.description_en = NOTE, "Fictional demo product for development only."
        # Attributed to the seller of the first store that offers it.
        product.status = "active"
        product.created_by_seller_id = stores[next(iter(variants[0][4]))].seller_id
        product.published_at = product.published_at or now()
        product.save()
        _demo_images(product, category_slug)

        for code, value in specs.items():
            _spec(product, category.id, code, value)

        for i, (sku, title, options, variant_specs, offers) in enumerate(variants):
            variant = _variant(product, f"DEMO-{sku}", title, options, i == 0)
            # Specs that differ per variant (storage) are recorded for the default variant only.
            if i == 0:
                for code, value in variant_specs.items():
                    _spec(product, category.id, code, value)
            for store_key, (price, was, stock) in offers.items():
                store = stores[store_key]
                offer = SellerOffer.all_objects.filter(store_id=store.id, product_variant_id=variant.id).first() \
                    or SellerOffer(store_id=store.id, product_variant_id=variant.id)
                # Seeds give whole pounds; the database holds minor units.
                offer.price_minor = price * 100
                offer.compare_at_price_minor = was * 100 if was else None
                offer.currency = cfg("currency")
                offer.condition = "new"
                offer.warranty_months = 12 if category_slug in ("phones", "laptops", "headphones") else None
                offer.handling_days = 1
                offer.status = "active"
                offer.deleted_at = None
                offer.save()
                warehouse = Warehouse.objects.filter(store_id=store.id).first()
                row = Inventory.objects.filter(seller_offer_id=offer.id, warehouse_id=warehouse.id).first() \
                    or Inventory(seller_offer_id=offer.id, warehouse_id=warehouse.id)
                row.quantity = stock
                row.save()


def _pending_product(stores, categories, brands):
    """A product proposed by النور ديجيتال and waiting for review."""
    product = Product.all_objects.filter(slug="demo-nova-watch-2").first() or Product(slug="demo-nova-watch-2")
    product.category_id = categories["smartwatches"].id
    product.brand_id = brands["nova"].id
    product.name_ar, product.name_en = "ساعة نوفا الذكية 2", "Nova Watch 2"
    product.description_ar = NOTE + " ينتظر مراجعة الإدارة."
    product.description_en = "Fictional demo product waiting for review."
    product.status = "pending_review"
    product.created_by_seller_id = stores["noor"].seller_id
    product.submitted_at = product.submitted_at or now()
    product.save()
    _variant(product, "DEMO-NOVA-W2-BLK", "أسود", {"color": "أسود"}, True)
    _demo_images(product, "smartwatches")


PALETTE = [(8, 127, 91), (16, 185, 129), (6, 78, 59), (37, 99, 235), (217, 119, 6), (190, 24, 93)]


def _demo_images(product, category_slug):
    """Two generated placeholder pictures per product (labelled DEMO), on the public bucket."""
    color = PALETTE[zlib.crc32(product.slug.encode()) % len(PALETTE)]
    shape = {"phones": "phone", "laptops": "laptop", "smartwatches": "watch"}.get(category_slug, "round")
    for i in (0, 1):
        path = f"products/{product.id}/demo-{i}.png"
        if not ProductImage.objects.filter(product_id=product.id, path=path).exists():
            disk("media").put(path, demo_picture(product.name_en or product.slug, color, shape, i == 1), public=True)
            ProductImage.objects.create(product_id=product.id, disk="media", path=path, width=800, height=800,
                                        alt_ar=product.name_ar, sort_order=i)


def demo_picture(label, rgb, shape, alternate):
    from PIL import Image, ImageDraw, ImageFont

    size = 800
    img = Image.new("RGB", (size, size), (248, 250, 252))
    d = ImageDraw.Draw(img)
    main = rgb
    soft = tuple(int(255 - (255 - c) * 0.18) for c in rgb)
    white, dark = (255, 255, 255), (17, 24, 39)

    def ellipse(cx, cy, w, h, fill):
        d.ellipse((cx - w / 2, cy - h / 2, cx + w / 2, cy + h / 2), fill=fill)

    ellipse(400, 360, 560, 560, soft)
    tilt = 40 if alternate else 0
    if shape == "phone":
        d.rectangle((290 + tilt, 130, 510 + tilt, 590), fill=main)
        d.rectangle((305 + tilt, 160, 495 + tilt, 560), fill=white)
    elif shape == "laptop":
        d.rectangle((200, 200 + tilt, 600, 460 + tilt), fill=main)
        d.rectangle((220, 220 + tilt, 580, 440 + tilt), fill=white)
        d.rectangle((150, 470 + tilt, 650, 500 + tilt), fill=main)
    elif shape == "watch":
        d.rectangle((350, 120, 450, 600), fill=main)
        ellipse(400, 360, 230 - tilt, 230 - tilt, main)
        ellipse(400, 360, 180 - tilt, 180 - tilt, white)
    else:
        ellipse(400 + tilt, 360, 300, 300, main)
        ellipse(400 + tilt, 360, 140, 140, white)

    # "DEMO - <name>" with the built-in font, scaled up for legibility.
    text = ("DEMO - " + re.sub(r"[^\x20-\x7E]", "", label))[:40]
    strip = Image.new("RGB", (8 * len(text) + 8, 20), dark)
    ImageDraw.Draw(strip).text((4, 4), text, fill=white, font=ImageFont.load_default())
    d.rectangle((0, 680, size, 760), fill=dark)
    width = min(size - 40, strip.width * 3)
    img.paste(strip.resize((width, 60)), ((size - width) // 2, 690))
    buf = io.BytesIO()
    img.save(buf, "PNG")
    return buf.getvalue()


# ---------------------------------------------------------------- customer and orders

def _customer_and_orders():
    """An address, a fictional coupon, and two sample orders through the real checkout (first run only)."""
    c = Coupon.objects.filter(code="DEMO10").first() or Coupon(code="DEMO10")
    c.description_ar = f"خصم 10٪ (كود {TAG})"
    c.type, c.value, c.max_discount_minor, c.min_subtotal_minor, c.per_user_limit = "percent", 10, 5_000_000, 10_000_000, 100
    c.save()

    customer = User.objects.get(phone="+963999000021")
    if Order.objects.filter(user_id=customer.id).exists():
        return
    address = UserAddress.objects.create(user_id=customer.id, label="البيت", recipient_name="زبون تجريبي", phone=customer.phone,
                                         city="دمشق", area="المزة", street="شارع تجريبي", details=f"عنوان {TAG}", is_default=True)

    def offer(sku, store):
        return SellerOffer.objects.get(product_variant__sku=f"DEMO-{sku}", store__slug=f"demo-{store}").id

    def owner_of(store_id):
        return User.objects.get(pk=Seller.all_objects.get(pk=Store.all_objects.get(pk=store_id).seller_id).owner_id)

    # 1. Delivered and completed.
    cart_service.add(customer, offer("BRD-BUDS-BLK", "amal"), 1)
    cart_service.add(customer, offer("SOUQ-OIL-1L", "souq"), 2)
    done, _ = order_service.place(customer, {"address_id": address.id, "payment_method": "cod"}, "demo-order-1")
    for part in SellerOrder.objects.filter(order_id=done.id).order_by("id"):
        owner = owner_of(part.store_id)
        for status in ("confirmed", "shipped", "delivered"):
            order_service.transition(part, status, "seller", owner)
        order_service.transition(part, "completed", "customer", customer)

    # 2. Just placed, with the demo coupon: waiting for the stores.
    cart_service.add(customer, offer("NOVA-X5-128-BLK", "noor"), 1)
    cart_service.add(customer, offer("YSM-SHIRT-M-WHT", "bayt"), 2)
    order_service.place(customer, {"address_id": address.id, "payment_method": "cod", "coupon_code": "DEMO10"}, "demo-order-2")
