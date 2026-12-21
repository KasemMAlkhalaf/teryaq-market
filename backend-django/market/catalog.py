"""The catalog (was Modules/Catalog): categories, brands and specs shaped by staff; products proposed
by sellers and moderated; each store's offers and stock; what customers browse; favorites; the
storefront home, search, similar products and comparison.
"""
import json
import math
import re

from django.db import transaction
from django.db.models import BigIntegerField, F, IntegerField, Max, Prefetch, Q
from django.db.models.expressions import RawSQL

from .conf import cfg
from .identity import CATALOG_MANAGE, PRODUCTS_MODERATE, SELLER_PORTAL, _strip_tags
from .models import (Brand, Category, CategoryCycle, Favorite, Inventory, Product, ProductAttribute,
                     ProductAttributeValue, ProductImage, ProductVariant, Seller, SellerOffer, Store, Warehouse)
from . import search as search_service
from .sellers import (MANAGE_INVENTORY, MANAGE_PRODUCTS, VIEW_STORE, assert_writable, authorize, role_can,
                      visible_stores)
from .shared import audit, images, sniff
from .shared.clock import iso, now
from .shared.errors import DomainError, NotFound, ValidationFailed
from .shared.http import endpoint, files, get_or_404, inputs, int_id, route
from .shared.responses import Page, created, no_content, ok, paginated
from .shared.slug import random_lower, unique as unique_slug
from .shared.storage import disk
from .shared.validation import validate

# ---------------------------------------------------------------- enums

PRODUCT_STATUS = {"draft": "مسودة", "pending_review": "قيد المراجعة", "active": "منشور", "rejected": "مرفوض", "archived": "مؤرشف"}
PRODUCT_MOVES = {
    "draft": ["pending_review", "archived"],
    # Withdrawn by the seller, approved or rejected by staff.
    "pending_review": ["active", "rejected", "draft"],
    "rejected": ["pending_review", "archived"],
    # Edited by the seller: back to draft until reviewed again.
    "active": ["archived", "draft"],
    "archived": ["pending_review", "draft"],
}
OFFER_STATUS = {"active": "معروض", "paused": "متوقف مؤقتاً", "blocked": "محظور من الإدارة"}
OFFER_CONDITION = {"new": "جديد", "used": "مستعمل", "refurbished": "مجدَّد"}
ATTRIBUTE_TYPES = ["text", "number", "boolean", "option"]

MAX_IMAGES = 10
MAX_VARIANTS = 50
MIN_IMAGE_SIDE = 300
FEW_LEFT = 5
FAVORITES_MAX = 500
COMPARE_MAX = 4
SLUG_RE = "regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/"


def can_become(current, nxt):
    return nxt in PRODUCT_MOVES.get(current, [])


def php_round(x):
    """PHP's round(): halves go away from zero."""
    return int(math.floor(x + 0.5)) if x >= 0 else -int(math.floor(-x + 0.5))


def discount_percent(price, was):
    if not was or was <= price:
        return None
    return php_round(100 * (1 - price / was))


def _num(v):
    """A DECIMAL as PHP's float cast: 8.0000 -> 8.0 (written as 8 in JSON)."""
    return float(v) if v is not None else None


def _bool(v):
    return v in (True, 1, "1", "true", "on", "yes") if not isinstance(v, bool) else v


# ---------------------------------------------------------------- what customers may see (CatalogQuery)

VISIBLE_STORES_SQL = ("select s.id from stores s join sellers se on se.id = s.seller_id where s.deleted_at is null "
                      "and s.status = 'active' and se.status = 'approved' and se.deleted_at is null")
# Offers a customer can buy right now: active, on an active variant, in a visible store, with stock.
BUYABLE_SQL = ("from seller_offers so join product_variants pv on pv.id = so.product_variant_id "
               "where so.deleted_at is null and pv.is_active and so.status = 'active' "
               f"and so.store_id in ({VISIBLE_STORES_SQL}) "
               "and (select coalesce(sum(i.quantity - i.reserved), 0) from inventory i where i.seller_offer_id = so.id) > 0")
AVAILABLE_SQL = "(select coalesce(sum(i.quantity - i.reserved), 0) from inventory i where i.seller_offer_id = seller_offers.id)"


def buyable_product_ids():
    return RawSQL(f"select pv.product_id {BUYABLE_SQL}", [])


def buyable_rows(product_ids):
    """(product_id, store_id, price_minor, compare_at_price_minor) of every buyable offer of these products."""
    from django.db import connection

    if not product_ids:
        return []
    with connection.cursor() as c:
        c.execute(f"select pv.product_id, so.store_id, so.price_minor, so.compare_at_price_minor {BUYABLE_SQL} "
                  "and pv.product_id = any(%s)", [list(product_ids)])
        return c.fetchall()


def subtree_ids(category, active_only=False):
    qs = Category.objects.filter(path__startswith=category.path)
    if active_only:
        qs = qs.filter(is_active=True)
    return qs.values("id")


def _images_prefetch():
    return Prefetch("images", queryset=ProductImage.objects.order_by("sort_order", "id"))


def listing(category=None, prefetch_images=True):
    """Active products with min_price_minor / min_price_compare_minor / offers_count over buyable
    offers, and their brand and images."""
    qs = Product.objects.filter(status="active").annotate(
        min_price_minor=RawSQL(f"(select min(so.price_minor) {BUYABLE_SQL} and pv.product_id = products.id)", [], output_field=BigIntegerField()),
        min_price_compare_minor=RawSQL(f"(select so.compare_at_price_minor {BUYABLE_SQL} and pv.product_id = products.id "
                                       "order by so.price_minor limit 1)", [], output_field=BigIntegerField()),
        offers_count=RawSQL(f"(select count(*) {BUYABLE_SQL} and pv.product_id = products.id)", [], output_field=IntegerField()),
    ).select_related("brand")
    if category is not None:
        qs = qs.filter(category_id__in=subtree_ids(category, active_only=True))
    if prefetch_images:
        qs = qs.prefetch_related(_images_prefetch())
    return qs


def visible_offers():
    return SellerOffer.objects.filter(status="active", product_variant__is_active=True,
                                      store_id__in=visible_stores().values("id"))


def with_available(qs):
    return qs.annotate(available_quantity=RawSQL(AVAILABLE_SQL, [], output_field=IntegerField()))


def available_quantity(offer):
    if hasattr(offer, "available_quantity"):
        return int(offer.available_quantity)
    rows = Inventory.objects.filter(seller_offer_id=offer.id).values_list("quantity", "reserved")
    return int(sum(q - r for q, r in rows))


def attributes_for_category(category):
    """Its own attributes, its ancestors', and the global ones."""
    ids = category.lineage_ids() or [category.id]
    return ProductAttribute.objects.filter(Q(category_id__isnull=True) | Q(category_id__in=ids)).order_by("sort_order", "id")


# ---------------------------------------------------------------- presenters

def present_category(c, children=None):
    data = {
        "id": c.id,
        "parent_id": c.parent_id,
        "slug": c.slug,
        "name_ar": c.name_ar,
        "name_en": c.name_en,
        "icon": c.icon,
        "image_url": images.url(c.image_path),
        "depth": c.depth,
        "sort_order": c.sort_order,
        "is_active": c.is_active,
    }
    if children is not None:
        data["children"] = children
    return data


def breadcrumb(category):
    return [{"slug": c.slug, "name_ar": c.name_ar, "name_en": c.name_en} for c in category.lineage()]


def present_brand(b):
    return {
        "id": b.id,
        "slug": b.slug,
        "name_ar": b.name_ar,
        "name_en": b.name_en,
        "logo_url": images.url(b.logo_path),
        "sort_order": b.sort_order,
        "is_active": b.is_active,
    }


def present_attribute(a):
    return {
        "id": a.id,
        "category_id": a.category_id,
        "code": a.code,
        "name_ar": a.name_ar,
        "name_en": a.name_en,
        "type": a.type,
        "unit": a.unit,
        "options": a.options,
        "is_filterable": a.is_filterable,
        "is_comparable": a.is_comparable,
        "is_required": a.is_required,
        "better": a.better,
        "sort_order": a.sort_order,
    }


def spec_value(v):
    if v.value_number is not None:
        return _num(v.value_number)
    if v.value_boolean is not None:
        return v.value_boolean
    return v.value_text


def present_offer(o):
    """An offer as customers see it: no exact stock, only whether it can be bought and, when few are left, how many."""
    available = available_quantity(o)
    data = {"id": o.id, "variant_id": o.product_variant_id}
    s = o._state.fields_cache.get("store")  # only when the store was loaded with the offer
    if s is not None:
        data["store"] = {
            "id": s.id,
            "slug": s.slug,
            "name": s.name,
            "city": s.city,
            "logo_url": images.url(s.logo_path),
            "rating_avg": float(s.rating_avg),
            "rating_count": s.rating_count,
            "return_policy": s.return_policy,
        }
    data.update({
        "price_minor": o.price_minor,
        "compare_at_price_minor": o.compare_at_price_minor,
        "discount_percent": discount_percent(o.price_minor, o.compare_at_price_minor),
        "currency": o.currency,
        "condition": o.condition,
        "condition_label": OFFER_CONDITION[o.condition],
        "warranty_months": o.warranty_months,
        "warranty_note": o.warranty_note,
        "handling_days": o.handling_days,
        "in_stock": available > 0,
        "few_left": available if 0 < available <= FEW_LEFT else None,
    })
    return data


def present_variant(v, offers=None):
    return {
        "id": v.id,
        "sku": v.sku,
        "title_ar": v.title_ar,
        "title_en": v.title_en,
        "options": v.options or {},
        "barcode": v.barcode,
        "weight_grams": v.weight_grams,
        "is_default": v.is_default,
        "is_active": v.is_active,
        "offers": [present_offer(o) for o in offers] if offers is not None else None,
    }


def product_variants(product, active_only=False):
    qs = ProductVariant.objects.filter(product_id=product.id)
    if active_only:
        qs = qs.filter(is_active=True)
    return list(qs.order_by("-is_default", "id"))


def present_product(p, variants, offers=None, specs=True, review=False, seller=False):
    """A full product. `offers` maps variant id -> offers when they were loaded; specs/seller only when loaded."""
    category = Category.objects.get(pk=p.category_id)
    brand = Brand.objects.filter(pk=p.brand_id).first() if p.brand_id else None
    imgs = list(ProductImage.objects.filter(product_id=p.id).order_by("sort_order", "id"))
    option_names = list(dict.fromkeys(k for v in variants for k in (v.options or {}).keys()))
    data = {
        "id": p.id,
        "slug": p.slug,
        "name_ar": p.name_ar,
        "name_en": p.name_en,
        "description_ar": p.description_ar,
        "description_en": p.description_en,
        "status": p.status,
        "status_label": PRODUCT_STATUS[p.status],
        "category": {
            "id": category.id,
            "slug": category.slug,
            "name_ar": category.name_ar,
            "name_en": category.name_en,
            "breadcrumb": breadcrumb(category),
        },
        "brand": {
            "id": brand.id,
            "slug": brand.slug,
            "name_ar": brand.name_ar,
            "name_en": brand.name_en,
            "logo_url": images.url(brand.logo_path),
        } if brand else None,
        "images": [{
            "id": i.id,
            "url": disk(i.disk).url(i.path),
            "width": i.width,
            "height": i.height,
            "variant_id": i.product_variant_id,
            "alt": i.alt_ar if i.alt_ar is not None else p.name_ar,
        } for i in imgs],
        "option_names": option_names,
        "variants": [present_variant(v, offers.get(v.id, []) if offers is not None else None) for v in variants],
    }
    if specs:
        values = sorted(ProductAttributeValue.objects.filter(product_id=p.id).select_related("product_attribute"),
                        key=lambda v: (v.product_attribute.sort_order, v.product_attribute.id))
        data["specs"] = [{
            "code": v.product_attribute.code,
            "name_ar": v.product_attribute.name_ar,
            "name_en": v.product_attribute.name_en,
            "type": v.product_attribute.type,
            "unit": v.product_attribute.unit,
            "value": spec_value(v),
            "is_comparable": v.product_attribute.is_comparable,
            "better": v.product_attribute.better,
        } for v in values]
    data["published_at"] = iso(p.published_at)
    if review:
        data["rejection_reason"] = p.rejection_reason
        data["submitted_at"] = iso(p.submitted_at)
        data["reviewed_at"] = iso(p.reviewed_at)
        data["created_by_seller_id"] = p.created_by_seller_id
        if seller:
            s = Seller.all_objects.filter(pk=p.created_by_seller_id).first() if p.created_by_seller_id else None
            data["seller"] = {"id": s.id, "legal_name": s.legal_name} if s else None
        data["created_at"] = iso(p.created_at)
        data["updated_at"] = iso(p.updated_at)
    return data


def present_summary(p):
    """A product card: name, first image, brand, and the lowest price among offers customers can buy now."""
    mn = getattr(p, "min_price_minor", None)
    was = getattr(p, "min_price_compare_minor", None)
    imgs = list(p.images.all())
    b = p.brand
    data = {
        "id": p.id,
        "slug": p.slug,
        "name_ar": p.name_ar,
        "name_en": p.name_en,
        "status": p.status,
        "status_label": PRODUCT_STATUS[p.status],
        "image_url": images.url(imgs[0].path if imgs else None),
        "brand": {"slug": b.slug, "name_ar": b.name_ar, "name_en": b.name_en} if b else None,
        "category_id": p.category_id,
        "min_price_minor": int(mn) if mn is not None else None,
        "compare_at_price_minor": int(was) if was is not None and mn is not None and int(was) > int(mn) else None,
        "currency": cfg("currency"),
        "offers_count": int(getattr(p, "offers_count", None) or 0),
        "in_stock": mn is not None,
    }
    if hasattr(p, "variants_count"):
        data["variants_count"] = p.variants_count
    if p.status == "rejected":
        data["rejection_reason"] = p.rejection_reason
    return data


def present_seller_offer(o):
    """An offer as its store sees it: terms, status and exact stock."""
    stock = list(Inventory.objects.filter(seller_offer_id=o.id).order_by("id"))
    quantity = sum(r.quantity for r in stock)
    reserved = sum(r.reserved for r in stock)
    threshold = stock[0].low_stock_threshold if stock else 3
    variant = ProductVariant.objects.filter(pk=o.product_variant_id).first()
    product = Product.objects.filter(pk=variant.product_id).first() if variant else None
    first_image = ProductImage.objects.filter(product_id=product.id).order_by("sort_order", "id").first() if product else None
    return {
        "id": o.id,
        "store_id": o.store_id,
        "variant_id": o.product_variant_id,
        "seller_sku": o.seller_sku,
        "price_minor": o.price_minor,
        "compare_at_price_minor": o.compare_at_price_minor,
        "discount_percent": discount_percent(o.price_minor, o.compare_at_price_minor),
        "currency": o.currency,
        "condition": o.condition,
        "condition_label": OFFER_CONDITION[o.condition],
        "warranty_months": o.warranty_months,
        "warranty_note": o.warranty_note,
        "handling_days": o.handling_days,
        "status": o.status,
        "status_label": OFFER_STATUS[o.status],
        "stock": {
            "quantity": quantity,
            "reserved": reserved,
            "available": quantity - reserved,
            "low_stock_threshold": threshold,
            "is_low": quantity - reserved <= threshold,
        },
        "variant": {
            "id": variant.id,
            "sku": variant.sku,
            "title_ar": variant.title_ar,
            # A PHP empty array is written as [].
            "options": variant.options if variant.options else [],
            "is_active": variant.is_active,
        } if variant else None,
        "product": {
            "id": product.id,
            "slug": product.slug,
            "name_ar": product.name_ar,
            "status": product.status,
            "status_label": PRODUCT_STATUS[product.status],
            "image_url": images.url(first_image.path if first_image else None),
        } if product else None,
        "updated_at": iso(o.updated_at),
    }


# ---------------------------------------------------------------- small helpers

def _changes(obj, data, keys):
    """Eloquent's fill() + getDirty(): sets the given keys, returns the changed ones in column order."""
    changed = []
    for f in obj._meta.concrete_fields:
        name = f.attname
        if name not in keys or name not in data:
            continue
        new = data[name]
        internal = f.get_internal_type()
        if new is not None:
            if internal == "BooleanField":
                new = _bool(new)
            elif internal in ("IntegerField", "BigIntegerField", "SmallIntegerField") and not isinstance(new, bool):
                new = int(new)
        old = getattr(obj, name)
        if internal == "DecimalField":
            same = (old is None and new is None) or (old is not None and new is not None and float(old) == float(new))
        elif isinstance(old, dict) and isinstance(new, dict):
            same = list(old.items()) == list(new.items())
        else:
            same = old == new and type(old) is type(new) or (old == new and not isinstance(old, bool) and not isinstance(new, bool))
        if not same:
            changed.append(name)
        setattr(obj, name, new)
    return changed


def _text(data, *keys):
    """trim(strip_tags()) for sent fields; empty becomes null (ProductRequest::prepareForValidation)."""
    for k in keys:
        if k in data:
            v = data[k]
            data[k] = _strip_tags(v).strip() if isinstance(v, str) and v.strip() != "" else None


def _with_files(request):
    data = inputs(request)
    for k, v in files(request).items():
        data[k] = v
    return data


def _image_rule(field, max_kb, types=None, messages=None):
    """Laravel's File::image()(->types(...))->max(...), judged by the file's content."""
    messages = messages or {}
    ext_of = {"image/jpeg": ["jpg", "jpeg"], "image/png": ["png"], "image/webp": ["webp"], "image/gif": ["gif"], "image/bmp": ["bmp"]}

    def check(value, data):
        if not (hasattr(value, "read") and hasattr(value, "size")):
            return f"The {field} field must be a file."
        mime = sniff.of_upload(value)
        if mime is None or not mime.startswith("image/"):
            head = value.read(8)
            value.seek(0)
            mime = "image/gif" if head.startswith(b"GIF8") else "image/bmp" if head.startswith(b"BM") else mime
        if mime is None or not mime.startswith("image/"):
            return messages.get(f"{field}.image") or f"The {field} field must be an image."
        if types and not set(ext_of.get(mime, [])) & set(types):
            return messages.get(f"{field}.mimes") or f"The {field} field must be a file of type: {', '.join(types)}."
        if value.size / 1024 > max_kb:
            return messages.get(f"{field}.max") or f"The {field} field must not be greater than {max_kb} kilobytes."
        return None

    return check


def _store(store_id):
    return get_or_404(Store, pk=int_id(store_id))


# ---------------------------------------------------------------- staff: categories, brands, specs (CatalogAdminService)

CATEGORY_FIELDS = ["parent_id", "name_ar", "name_en", "slug", "icon", "image_path", "sort_order", "is_active"]
BRAND_FIELDS = ["name_ar", "name_en", "slug", "logo_path", "is_active"]  # sort_order is not fillable on Brand
ATTRIBUTE_FIELDS = ["category_id", "code", "name_ar", "name_en", "type", "unit", "options", "is_filterable",
                    "is_comparable", "is_required", "better", "sort_order"]


def create_category(admin, data):
    with transaction.atomic():
        c = Category()
        _changes(c, data, CATEGORY_FIELDS)
        c.slug = data.get("slug") or unique_slug(data.get("name_en") or data.get("name_ar"), Category, "category")
        c.save()
        audit.record("category.created", c, {"name_ar": c.name_ar}, admin)
        return Category.objects.get(pk=c.pk)


def update_category(admin, c, data):
    with transaction.atomic():
        changed = _changes(c, data, CATEGORY_FIELDS)
        try:
            c.save()
        except CategoryCycle:
            raise ValidationFailed.one("parent_id", "لا يمكن نقل القسم إلى داخل نفسه أو أحد أقسامه الفرعية.")
        if changed:
            audit.record("category.updated", c, {"changed": changed}, admin)
        return Category.objects.get(pk=c.pk)


def delete_category(admin, c):
    """Only empty leaves can be deleted; anything else is deactivated instead."""
    if Category.objects.filter(parent_id=c.id).exists():
        raise DomainError("category_has_children", "القسم فيه أقسام فرعية. انقلها أو احذفها أولاً، أو أوقف القسم بدل حذفه.", 409)
    if Product.all_objects.filter(category_id=c.id).exists():
        raise DomainError("category_has_products", "القسم فيه منتجات. أوقف القسم بدل حذفه.", 409)
    with transaction.atomic():
        pk = c.pk
        c.delete()
        c.pk = c.id = pk
        audit.record("category.deleted", c, {"name_ar": c.name_ar}, admin)
    images.delete(c.image_path)


def set_category_image(admin, c, upload):
    stored = images.store(upload, f"categories/{c.id}")
    old = c.image_path
    c.image_path = stored["path"]
    c.save()
    images.delete(old)
    audit.record("category.image_updated", c, {}, admin)
    return c


def create_brand(admin, data):
    b = Brand()
    _changes(b, data, BRAND_FIELDS)
    b.slug = data.get("slug") or unique_slug(data.get("name_en") or data.get("name_ar"), Brand, "brand")
    b.save()
    audit.record("brand.created", b, {"name_ar": b.name_ar}, admin)
    return Brand.objects.get(pk=b.pk)


def update_brand(admin, b, data):
    changed = _changes(b, data, BRAND_FIELDS)
    b.save()
    if changed:
        audit.record("brand.updated", b, {"changed": changed}, admin)
    return b


def delete_brand(admin, b):
    if Product.all_objects.filter(brand_id=b.id).exists():
        raise DomainError("brand_has_products", "للعلامة منتجات. أوقفها بدل حذفها.", 409)
    pk = b.pk
    b.delete()
    b.pk = b.id = pk
    images.delete(b.logo_path)
    audit.record("brand.deleted", b, {"name_ar": b.name_ar}, admin)


def set_brand_logo(admin, b, upload):
    stored = images.store(upload, f"brands/{b.id}")
    old = b.logo_path
    b.logo_path = stored["path"]
    b.save()
    images.delete(old)
    audit.record("brand.logo_updated", b, {}, admin)
    return b


def _assert_code_free(category, code):
    """Codes are unique along the category's line (ancestors, itself, descendants, global)."""
    ancestors = category.lineage_ids()
    descendants = list(Category.objects.filter(path__startswith=category.path).values_list("id", flat=True))
    ids = list(dict.fromkeys(ancestors + descendants))
    if ProductAttribute.objects.filter(code=code).filter(Q(category_id__isnull=True) | Q(category_id__in=ids)).exists():
        raise ValidationFailed.one("code", "هذا الرمز مستخدم لمواصفة في نفس القسم أو أحد أقسامه.")


def create_attribute(admin, category, data):
    _assert_code_free(category, data["code"])
    a = ProductAttribute(category_id=category.id)
    _changes(a, data, ATTRIBUTE_FIELDS)
    a.category_id = category.id
    a.save()
    audit.record("attribute.created", a, {"category_id": category.id, "code": a.code}, admin)
    return ProductAttribute.objects.get(pk=a.pk)


def update_attribute(admin, a, data):
    """The type and code are fixed once created: existing product values were stored for them."""
    data = {k: v for k, v in data.items() if k not in ("code", "type")}
    changed = _changes(a, data, ATTRIBUTE_FIELDS)
    a.save()
    if changed:
        audit.record("attribute.updated", a, {"changed": changed}, admin)
    return a


def delete_attribute(admin, a):
    if ProductAttributeValue.objects.filter(product_attribute_id=a.id).exists():
        raise DomainError("attribute_in_use", "لهذه المواصفة قيم في منتجات موجودة، ولا يمكن حذفها.", 409)
    pk = a.pk
    a.delete()
    a.pk = a.id = pk
    audit.record("attribute.deleted", a, {"code": a.code}, admin)


# ---------------------------------------------------------------- specs (SpecService)

def _is_numeric(v):
    if isinstance(v, bool):
        return False
    if isinstance(v, (int, float)):
        return True
    return isinstance(v, str) and bool(re.fullmatch(r"[ \t\n\r\v\f]*[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?[ \t\n\r\v\f]*", v))


def _filter_bool(v):
    """filter_var(..., FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)."""
    if isinstance(v, bool):
        return v
    if isinstance(v, (int, float)):
        v = str(int(v)) if float(v).is_integer() else str(v)
    if not isinstance(v, str):
        return None
    s = v.strip().lower()
    if s in ("1", "true", "on", "yes"):
        return True
    if s in ("0", "false", "off", "no", ""):
        return False
    return None


def _php_str(v):
    if isinstance(v, bool):
        return "1" if v else ""
    if isinstance(v, float) and v.is_integer():
        return str(int(v))
    return str(v)


def _cast_spec(attribute, value):
    row = {"value_text": None, "value_number": None, "value_boolean": None}
    t = attribute.type
    if t == "number":
        if not _is_numeric(value) or abs(float(value)) >= 1e12:
            return None
        row["value_number"] = value if isinstance(value, (int, float)) else (int(value) if re.fullmatch(r"\s*[+-]?\d+\s*", value) else float(value))
    elif t == "boolean":
        b = _filter_bool(value)
        if b is None:
            return None
        row["value_boolean"] = b
    elif t == "option":
        if isinstance(value, (dict, list)) or value is None or _php_str(value) not in [_php_str(o) for o in (attribute.options or [])]:
            return None
        row["value_text"] = _php_str(value)
    elif t == "text":
        if isinstance(value, (dict, list)) or value is None:
            return None
        text = _strip_tags(_php_str(value)).strip()
        if text == "" or len(text) > 500:
            return None
        row["value_text"] = text
    return row


def _spec_message(a):
    return {
        "number": f"«{a.name_ar}» يجب أن يكون رقماً.",
        "boolean": f"«{a.name_ar}» يجب أن يكون نعم أو لا.",
        "option": f"«{a.name_ar}» يجب أن يكون أحد: " + "، ".join(a.options or []),
        "text": f"«{a.name_ar}» نص حتى 500 حرف.",
    }[a.type]


def attributes_for(product):
    category = Category.objects.get(pk=product.category_id)
    out = {}
    for a in attributes_for_category(category):
        out[a.code] = a
    return out


def sync_specs(product, values, prune=False):
    """Sets the given values ({"code": value}); null or "" removes one. With prune, values for
    attributes that no longer apply (after a category change) are dropped."""
    attributes = attributes_for(product)
    errors, rows = {}, {}
    items = values.items() if isinstance(values, dict) else enumerate(values or [])
    for code, value in items:
        code = str(code)
        a = attributes.get(code)
        if a is None:
            errors[f"attributes.{code}"] = ["هذه المواصفة غير معرّفة لقسم المنتج."]
            continue
        if value is None or value == "":
            rows[a.id] = None
            continue
        stored = _cast_spec(a, value)
        if stored is None:
            errors[f"attributes.{code}"] = [_spec_message(a)]
            continue
        rows[a.id] = stored
    if errors:
        raise ValidationFailed(errors)
    for attribute_id, stored in rows.items():
        if stored is None:
            ProductAttributeValue.objects.filter(product_id=product.id, product_attribute_id=attribute_id).delete()
        else:
            v = ProductAttributeValue.objects.filter(product_id=product.id, product_attribute_id=attribute_id).first() \
                or ProductAttributeValue(product_id=product.id, product_attribute_id=attribute_id)
            for k, val in stored.items():
                setattr(v, k, val)
            v.save()
    if prune:
        ProductAttributeValue.objects.filter(product_id=product.id).exclude(
            product_attribute_id__in=[a.id for a in attributes.values()]).delete()


def missing_required(product):
    have = set(ProductAttributeValue.objects.filter(product_id=product.id).values_list("product_attribute_id", flat=True))
    return [a for a in attributes_for(product).values() if a.is_required and a.id not in have]


# ---------------------------------------------------------------- sellers' products (ProductService)

PRODUCT_DETAILS = ["category_id", "brand_id", "name_ar", "name_en", "description_ar", "description_en"]
VARIANT_FIELDS = ["title_ar", "title_en", "options", "barcode", "weight_grams"]


def _invalid(frm, to):
    return DomainError("invalid_transition", f"لا يمكن نقل المنتج من «{PRODUCT_STATUS[frm]}» إلى «{PRODUCT_STATUS[to]}».",
                       409, {"from": frm, "to": to})


def owned_product(store, product):
    """The product, if the store's seller created it; 404 otherwise (no probing)."""
    if product.created_by_seller_id != store.seller_id:
        raise NotFound()
    return product


def _guard(user, store, product=None):
    authorize(user, store, MANAGE_PRODUCTS)
    assert_writable(store)
    if product is not None:
        owned_product(store, product)


def _prepare_for_edit(user, product):
    """Published/archived products go back to draft when changed; products in review are locked."""
    product.refresh_from_db()
    if product.status == "pending_review":
        raise DomainError("product_in_review", "المنتج قيد المراجعة. اسحبه من المراجعة لتعديله.", 409)
    if product.status in ("active", "archived"):
        frm = product.status
        product.status = "draft"
        product.save()
        audit.record("product.reopened", product, {"from": frm}, user)


def _store_variant(product, data, default):
    v = ProductVariant(product_id=product.id)
    for k in VARIANT_FIELDS:
        if k in data:
            setattr(v, k, data[k] if not (k == "options" and data[k] is None) else {})
    sku = data.get("sku")
    v.sku = str(sku).upper() if sku not in (None, "") else f"TM{product.id}-" + random_lower(6).upper()
    v.is_default = default
    v.is_active = True
    if ProductVariant.objects.filter(sku=v.sku).exists():
        raise ValidationFailed.one("sku", f"رمز SKU «{v.sku}» مستخدم مسبقاً.")
    v.save()
    return v


def _assert_usable_category(category_id):
    if not Category.objects.filter(pk=int(category_id), is_active=True).exists():
        raise ValidationFailed.one("category_id", "القسم غير موجود أو غير مفعّل.")


def _assert_usable_brand(brand_id):
    if brand_id is not None and not Brand.objects.filter(pk=int(brand_id), is_active=True).exists():
        raise ValidationFailed.one("brand_id", "العلامة التجارية غير موجودة أو غير مفعّلة.")


def create_product(user, store, data):
    _guard(user, store)
    _assert_usable_category(data["category_id"])
    _assert_usable_brand(data.get("brand_id"))
    with transaction.atomic():
        p = Product()
        _changes(p, data, PRODUCT_DETAILS)
        p.slug = unique_slug(data.get("name_en") or data["name_ar"], Product, "product")
        p.created_by_seller_id = store.seller_id
        p.status = "draft"
        p.save()
        for i, variant in enumerate(data["variants"]):
            _store_variant(p, variant or {}, i == 0)
        sync_specs(p, data.get("attributes") or {})
        audit.record("product.created", p, {"store_id": store.id, "name_ar": p.name_ar}, user)
        return p


def update_product(user, store, p, data):
    _guard(user, store, p)
    if data.get("category_id") is not None:
        _assert_usable_category(data["category_id"])
    if "brand_id" in data:
        _assert_usable_brand(data["brand_id"])
    with transaction.atomic():
        _prepare_for_edit(user, p)
        old_category = p.category_id
        changed = _changes(p, data, PRODUCT_DETAILS)
        category_changed = p.category_id != old_category
        p.save()
        if data.get("attributes") is not None or category_changed:
            sync_specs(p, data.get("attributes") or {}, prune=category_changed)
            if data.get("attributes") is not None:
                changed.append("attributes")
        if changed:
            audit.record("product.updated", p, {"changed": changed}, user)
        return p


def add_variant(user, store, p, data):
    _guard(user, store, p)
    if ProductVariant.objects.filter(product_id=p.id).count() >= MAX_VARIANTS:
        raise DomainError("too_many_variants", "وصلت للحد الأقصى من الأنواع لهذا المنتج.", 422)
    with transaction.atomic():
        _prepare_for_edit(user, p)
        v = _store_variant(p, data, False)
        audit.record("product.variant_added", p, {"variant_id": v.id, "sku": v.sku}, user)
        return v


def _assert_variant_of(p, v):
    if v.product_id != p.id:
        raise NotFound()


def update_variant(user, store, p, v, data):
    _guard(user, store, p)
    _assert_variant_of(p, v)
    with transaction.atomic():
        _prepare_for_edit(user, p)
        if data.get("is_default") is True and not v.is_default:
            ProductVariant.objects.filter(product_id=p.id, is_default=True).update(is_default=False)
        if data.get("is_active", True) is False and (data["is_default"] if "is_default" in data and data["is_default"] is not None else v.is_default):
            raise ValidationFailed.one("is_active", "لا يمكن إيقاف النوع الأساسي. اختر نوعاً أساسياً آخر أولاً.")
        if "options" in data and data["options"] is None:
            data = {**data, "options": {}}
        changed = _changes(v, data, VARIANT_FIELDS + ["is_default", "is_active"])
        v.save()
        if changed:
            audit.record("product.variant_updated", p, {"variant_id": v.id, "changed": changed}, user)
        return v


def delete_variant(user, store, p, v):
    _guard(user, store, p)
    _assert_variant_of(p, v)
    if v.is_default:
        raise DomainError("default_variant", "لا يمكن حذف النوع الأساسي.", 409)
    if SellerOffer.all_objects.filter(product_variant_id=v.id).exists():
        raise DomainError("variant_has_offers", "لهذا النوع عروض من متاجر. أوقفه بدل حذفه.", 409)
    with transaction.atomic():
        _prepare_for_edit(user, p)
        vid, sku = v.id, v.sku
        v.delete()
        audit.record("product.variant_deleted", p, {"variant_id": vid, "sku": sku}, user)


def add_image(user, store, p, upload, variant_id=None, alt=None):
    _guard(user, store, p)
    if variant_id is not None and not ProductVariant.objects.filter(product_id=p.id, pk=variant_id).exists():
        raise ValidationFailed.one("product_variant_id", "هذا النوع لا يتبع المنتج.")
    if ProductImage.objects.filter(product_id=p.id).count() >= MAX_IMAGES:
        raise DomainError("too_many_images", f"الحد الأقصى {MAX_IMAGES} صور للمنتج.", 422)
    stored = images.store(upload, f"products/{p.id}", "image", MIN_IMAGE_SIDE)
    try:
        with transaction.atomic():
            _prepare_for_edit(user, p)
            top = max([s or 0 for s in ProductImage.objects.filter(product_id=p.id).values_list("sort_order", flat=True)], default=0)
            image = ProductImage.objects.create(
                product_id=p.id, product_variant_id=variant_id, disk=images.DISK, path=stored["path"],
                width=stored["width"], height=stored["height"], alt_ar=alt, sort_order=int(top) + 1,
            )
            audit.record("product.image_added", p, {"image_id": image.id}, user)
            return image
    except Exception:
        images.delete(stored["path"])
        raise


def delete_image(user, store, p, image):
    _guard(user, store, p)
    if image.product_id != p.id:
        raise NotFound()
    with transaction.atomic():
        _prepare_for_edit(user, p)
        image_id = image.id
        image.delete()
        audit.record("product.image_removed", p, {"image_id": image_id}, user)
    images.delete(image.path)


def reorder_images(user, store, p, ids):
    _guard(user, store, p)
    current = sorted(ProductImage.objects.filter(product_id=p.id).values_list("id", flat=True))
    given = sorted(int(i) for i in ids)
    if current != given:
        raise ValidationFailed.one("ids", "أرسل كل صور المنتج مرة واحدة بالترتيب الجديد.")
    # Order doesn't change what customers are told, so no re-review.
    with transaction.atomic():
        for i, image_id in enumerate(ids):
            ProductImage.objects.filter(product_id=p.id, pk=int(image_id)).update(sort_order=i, updated_at=now())


def submit_product(user, store, p):
    """Draft/rejected (or archived) -> pending review, once the product is complete."""
    _guard(user, store, p)
    if not can_become(p.status, "pending_review") or p.status == "active":
        raise _invalid(p.status, "pending_review")
    problems = {}
    if not ProductImage.objects.filter(product_id=p.id).exists():
        problems["images"] = "أضف صورة واحدة على الأقل."
    if not ProductVariant.objects.filter(product_id=p.id, is_active=True).exists():
        problems["variants"] = "يجب أن يكون للمنتج نوع واحد فعّال على الأقل."
    if not p.description_ar:
        problems["description_ar"] = "أضف وصفاً بالعربية."
    for a in missing_required(p):
        problems[f"attributes.{a.code}"] = f"مواصفة «{a.name_ar}» مطلوبة."
    if problems:
        raise DomainError("product_incomplete", "المنتج غير مكتمل بعد.", 422, problems)
    frm = p.status
    p.status = "pending_review"
    p.submitted_at = now()
    p.save()
    audit.record("product.submitted", p, {"from": frm}, user)
    return p


def withdraw_product(user, store, p):
    _guard(user, store, p)
    if p.status != "pending_review":
        raise _invalid(p.status, "draft")
    p.status = "draft"
    p.submitted_at = None
    p.save()
    audit.record("product.withdrawn", p, {}, user)
    return p


def archive_product(user, store, p):
    _guard(user, store, p)
    if not can_become(p.status, "archived"):
        raise _invalid(p.status, "archived")
    frm = p.status
    p.status = "archived"
    p.save()
    audit.record("product.archived", p, {"from": frm}, user)
    return p


# ---------------------------------------------------------------- moderation (ProductReviewService)

def _assert_reviewable(p, to):
    if p.status != "pending_review" or not can_become(p.status, to):
        raise _invalid(p.status, to)


def approve_product(admin, product):
    with transaction.atomic():
        p = get_or_404(Product.objects.select_for_update(), pk=product.pk)
        _assert_reviewable(p, "active")
        p.status = "active"
        p.rejection_reason = None
        p.reviewed_by = admin.id
        p.reviewed_at = now()
        p.published_at = p.published_at or now()
        p.save()
        audit.record("product.approved", p, {}, admin)
        return p


def reject_product(admin, product, reason):
    with transaction.atomic():
        p = get_or_404(Product.objects.select_for_update(), pk=product.pk)
        _assert_reviewable(p, "rejected")
        p.status = "rejected"
        p.rejection_reason = reason
        p.reviewed_by = admin.id
        p.reviewed_at = now()
        p.save()
        audit.record("product.rejected", p, {"reason": reason}, admin)
        return p


def take_down_product(admin, p, reason):
    """Takes a product off the marketplace (e.g. a complaint), whatever its state."""
    if p.status == "archived":
        raise DomainError("invalid_transition", "المنتج مؤرشف مسبقاً.", 409)
    frm = p.status
    p.status = "archived"
    p.rejection_reason = reason
    p.save()
    audit.record("product.taken_down", p, {"from": frm, "reason": reason}, admin)
    return p


def block_offer(admin, offer, reason):
    """A blocked offer can't be reactivated by its seller."""
    if offer.status == "blocked":
        raise DomainError("already_blocked", "العرض محظور مسبقاً.", 409)
    frm = offer.status
    offer.status = "blocked"
    offer.save()
    audit.record("offer.blocked", offer, {"from": frm, "reason": reason}, admin)
    return offer


def unblock_offer(admin, offer):
    """Back to paused: the seller decides when to show it again."""
    if offer.status != "blocked":
        raise DomainError("not_blocked", "العرض غير محظور.", 409)
    offer.status = "paused"
    offer.save()
    audit.record("offer.unblocked", offer, {}, admin)
    return offer


# ---------------------------------------------------------------- offers and stock (OfferService)

OFFER_TERMS = ["seller_sku", "price_minor", "compare_at_price_minor", "condition", "warranty_months", "warranty_note", "handling_days"]


def owned_offer(store, offer):
    if offer.store_id != store.id:
        raise NotFound()
    return offer


def _offer_guard(user, store, offer, ability):
    authorize(user, store, ability)
    assert_writable(store)
    owned_offer(store, offer)


def _assert_prices(price, was):
    if was is not None and price is not None and int(was) <= int(price):
        raise ValidationFailed.one("compare_at_price_minor", "السعر قبل الخصم يجب أن يكون أعلى من السعر الحالي.")


def _stock_row(store, offer, lock=False):
    """The offer's stock row in the store's main (first active) warehouse, created if needed."""
    warehouse = Warehouse.objects.filter(store_id=store.id, is_active=True).order_by("id").first() or Warehouse.objects.create(
        store_id=store.id, code=f"ST{store.id}-MAIN", name="المستودع الرئيسي", city=store.city, address=store.address)
    qs = Inventory.objects.filter(seller_offer_id=offer.id, warehouse_id=warehouse.id)
    row = (qs.select_for_update() if lock else qs).first()
    return row or Inventory.objects.create(seller_offer_id=offer.id, warehouse_id=warehouse.id, quantity=0)


def create_offer(user, store, data):
    membership = authorize(user, store, MANAGE_PRODUCTS)
    assert_writable(store)
    if data.get("quantity") is not None and not role_can(membership["role"], MANAGE_INVENTORY, membership["permissions"]):
        raise DomainError("inventory_not_allowed", "ليس لديك صلاحية تعديل المخزون.", 403)
    variant = get_or_404(ProductVariant, pk=int(data["product_variant_id"]))
    product = Product.all_objects.get(pk=variant.product_id)
    own_draft = product.created_by_seller_id == store.seller_id and product.status != "archived"
    if not variant.is_active or not (product.status == "active" or own_draft):
        raise ValidationFailed.one("product_variant_id", "هذا المنتج غير متاح لإضافة عروض عليه.")
    _assert_prices(data.get("price_minor"), data.get("compare_at_price_minor"))
    with transaction.atomic():
        offer = SellerOffer.all_objects.select_for_update().filter(store_id=store.id, product_variant_id=variant.id).first()
        if offer is not None and not offer.trashed:
            raise DomainError("offer_exists", "لمتجرك عرض على هذا النوع مسبقاً. عدّله بدل إضافة عرض جديد.", 409, {"offer_id": offer.id})
        offer = offer or SellerOffer()
        _changes(offer, data, OFFER_TERMS)
        offer.product_variant_id = variant.id
        offer.currency = cfg("currency")
        offer.store_id = store.id
        offer.status = "active"
        offer.deleted_at = None
        offer.save()
        row = _stock_row(store, offer, lock=True)
        row.quantity = int(data.get("quantity") or 0)
        row.low_stock_threshold = int(data["low_stock_threshold"]) if data.get("low_stock_threshold") is not None else 3
        row.save()
        audit.record("offer.created", offer, {
            "store_id": store.id,
            "variant_id": variant.id,
            "price_minor": offer.price_minor,
            "quantity": int(data.get("quantity") or 0),
        }, user)
        return offer


def update_offer(user, store, offer, data):
    _offer_guard(user, store, offer, MANAGE_PRODUCTS)
    _assert_prices(data["price_minor"] if data.get("price_minor") is not None else offer.price_minor,
                   data["compare_at_price_minor"] if "compare_at_price_minor" in data else offer.compare_at_price_minor)
    before = {"price_minor": offer.price_minor, "compare_at_price_minor": offer.compare_at_price_minor}
    changed = _changes(offer, data, OFFER_TERMS)
    offer.save()
    if changed:
        props = {"changed": changed}
        if set(changed) & {"price_minor", "compare_at_price_minor"}:
            props["from"] = before
            props["to"] = {"price_minor": offer.price_minor, "compare_at_price_minor": offer.compare_at_price_minor}
        audit.record("offer.updated", offer, props, user)
    return offer


def set_offer_status(user, store, offer, status):
    _offer_guard(user, store, offer, MANAGE_PRODUCTS)
    if offer.status == "blocked":
        raise DomainError("offer_blocked", "العرض محظور من إدارة ترياق ماركت.", 403)
    if status == "blocked" or offer.status == status:
        raise DomainError("invalid_transition", f"حالة العرض هي «{OFFER_STATUS[offer.status]}» مسبقاً.", 409)
    frm = offer.status
    offer.status = status
    offer.save()
    audit.record("offer.status_changed", offer, {"from": frm, "to": status}, user)
    return offer


def set_stock(user, store, offer, quantity, threshold=None):
    """Sets the units on hand; never below what orders in progress already hold."""
    _offer_guard(user, store, offer, MANAGE_INVENTORY)
    with transaction.atomic():
        row = _stock_row(store, offer, lock=True)
        if quantity < row.reserved:
            raise ValidationFailed.one("quantity", f"لا يمكن أن تكون الكمية أقل من المحجوز لطلبات قائمة ({row.reserved}).")
        frm = row.quantity
        row.quantity = quantity
        if threshold is not None:
            row.low_stock_threshold = threshold
        row.save()
        audit.record("inventory.adjusted", offer, {"warehouse_id": row.warehouse_id, "from": frm, "to": quantity}, user)
        return row


def delete_offer(user, store, offer):
    _offer_guard(user, store, offer, MANAGE_PRODUCTS)
    if Inventory.objects.filter(seller_offer_id=offer.id, reserved__gt=0).exists():
        raise DomainError("offer_has_reservations", "على هذا العرض طلبات قيد التنفيذ. أوقفه مؤقتاً بدل حذفه.", 409)
    with transaction.atomic():
        offer.delete()
        audit.record("offer.deleted", offer, {}, user)


# ---------------------------------------------------------------- storefront (StorefrontService)

def _in_stock_listing():
    return listing().filter(id__in=buyable_product_ids())


def _popular_stores():
    rows = (visible_stores().annotate(offers_count=RawSQL(
        "(select count(*) from seller_offers o where o.store_id = stores.id and o.status = 'active' and o.deleted_at is null)",
        [], output_field=IntegerField())).order_by("-offers_count", "-rating_avg")[:8])
    return [{
        "id": s.id,
        "slug": s.slug,
        "name": s.name,
        "city": s.city,
        "logo_url": images.url(s.logo_path),
        "rating_avg": float(s.rating_avg),
        "offers_count": s.offers_count,
    } for s in rows]


def _recommended(user):
    """From the categories the customer saved things in; otherwise what most stores sell."""
    qs = _in_stock_listing()
    if user is not None:
        saved = list(Favorite.objects.filter(user_id=user.id).values_list("product_id", flat=True))
        categories = list(dict.fromkeys(Product.objects.filter(id__in=saved).values_list("category_id", flat=True)))
        if categories:
            picked = list(qs.filter(category_id__in=categories).exclude(id__in=saved).order_by("-offers_count")[:10])
            if len(picked) >= 4:
                return picked
    return list(qs.order_by("-offers_count", "-published_at")[:10])


def home(user):
    best = RawSQL(f"(select max(round(100 * (1 - so.price_minor::numeric / so.compare_at_price_minor))) {BUYABLE_SQL} "
                  "and pv.product_id = products.id and so.compare_at_price_minor is not null)", [], output_field=IntegerField())
    discounted = list(_in_stock_listing().annotate(best_discount=best)
                      .filter(id__in=RawSQL(f"select pv.product_id {BUYABLE_SQL} and so.compare_at_price_minor is not null", []))
                      .order_by(F("best_discount").desc(nulls_first=True))[:10])
    return {
        "banners": cfg("home.banners"),
        "categories": [{"id": c.id, "slug": c.slug, "name_ar": c.name_ar, "name_en": c.name_en, "icon": c.icon,
                        "image_url": images.url(c.image_path)}
                       for c in Category.objects.filter(is_active=True, parent_id__isnull=True).order_by("sort_order")],
        "daily_offers": discounted,
        "featured": list(_in_stock_listing().order_by("-published_at", "-id")[:10]),
        "popular_stores": _popular_stores(),
        "recommended": _recommended(user),
    }


def similar(product, limit=8):
    """Same category (then its parent's), closest in price."""
    category = Category.objects.get(pk=product.category_id)
    scope = Category.objects.get(pk=category.parent_id) if category.parent_id else category
    first = listing().filter(id=product.id).first()
    price = first.min_price_minor if first else None
    qs = listing(scope).exclude(id=product.id)
    order = []
    if price:
        order = [RawSQL("products.category_id = %s", [category.id]).desc(),
                 RawSQL("abs(coalesce((select min(so.price_minor) from seller_offers so join product_variants v on v.id = so.product_variant_id "
                        "where v.product_id = products.id and so.deleted_at is null), 0) - %s)", [price]).asc()]
    return list(qs.order_by(*order, F("published_at").desc(nulls_first=True))[:limit])


def _row(key, label, unit, values, better=None, type_="text", group="general"):
    present = {i: v for i, v in enumerate(values) if v is not None}
    best = []
    if better and len(present) > 1 and all(_is_numeric(v) for v in present.values()):
        target = max(present.values()) if better == "higher" else min(present.values())
        if len({_php_str(v) for v in present.values()}) > 1:
            best = [i for i, v in enumerate(values) if v is not None and float(v) == float(target)]
    from .shared.responses import dumps
    return {
        "key": key,
        "label_ar": label,
        "unit": unit,
        "type": type_,
        "group": group,
        "values": values,
        "best": best,
        "differs": len({dumps(v) for v in values}) > 1,
    }


def compare(slugs):
    """Side by side: general rows and the comparable specs, with the best column(s) and whether they differ."""
    slugs = list(dict.fromkeys(slugs))
    found = {p.slug: p for p in listing().filter(slug__in=slugs).select_related("category")}
    products = [found[s] for s in slugs if s in found]
    if len(products) < 2:
        raise ValidationFailed.one("products", "اختر منتجين منشورين على الأقل للمقارنة.")
    warranty = {}
    for row in (visible_offers().filter(product_variant__product_id__in=[p.id for p in products])
                .values("product_variant__product_id").annotate(months=Max("warranty_months"))):
        warranty[row["product_variant__product_id"]] = row["months"]
    rows = [
        _row("price", "السعر", None, [int(p.min_price_minor) if p.min_price_minor is not None else None for p in products], "lower", "money"),
        _row("brand", "العلامة التجارية", None, [p.brand.name_ar if p.brand else None for p in products]),
        _row("warranty", "أطول كفالة", "شهر", [int(warranty[p.id]) if warranty.get(p.id) is not None else None for p in products], "higher", "number"),
        _row("stores", "عدد المتاجر", None, [int(p.offers_count or 0) for p in products], "higher", "number"),
        _row("in_stock", "التوفر", None, [p.min_price_minor is not None for p in products], None, "boolean"),
    ]
    values_by_product = {p.id: {v.product_attribute.code: v for v in ProductAttributeValue.objects.filter(product_id=p.id)
                                .select_related("product_attribute").order_by("id")} for p in products}
    seen, attributes = set(), []
    for p in products:
        for a in attributes_for_category(p.category).filter(is_comparable=True):
            if a.code not in seen:
                seen.add(a.code)
                attributes.append(a)
    attributes.sort(key=lambda a: a.sort_order)
    for a in attributes:
        values = [spec_value(values_by_product[p.id][a.code]) if a.code in values_by_product[p.id] else None for p in products]
        if all(v is None for v in values):
            continue
        rows.append(_row("spec." + a.code, a.name_ar, a.unit, values, a.better, a.type, "specs"))
    return {"products": products, "rows": rows}


# ================================================================ views: public catalog

@endpoint("GET", auth=False)
def categories_view(request):
    """The whole active category tree, roots first. A child of an inactive parent is hidden with it."""
    rows = list(Category.objects.filter(is_active=True).order_by("depth", "sort_order", "id"))
    by_parent = {}
    for c in rows:
        by_parent.setdefault(c.parent_id or 0, []).append(c)

    def build(c):
        return present_category(c, [build(ch) for ch in by_parent.get(c.id, [])])

    return ok([build(c) for c in by_parent.get(0, [])])


@endpoint("GET", auth=False)
def category_view(request, slug):
    c = get_or_404(Category, slug=slug)
    lineage = c.lineage()
    if not c.is_active or not all(x.is_active for x in lineage):
        raise NotFound()
    children = [present_category(ch) for ch in Category.objects.filter(parent_id=c.id, is_active=True).order_by("sort_order", "id")]
    return ok({
        **present_category(c, children),
        "breadcrumb": [{"slug": x.slug, "name_ar": x.name_ar, "name_en": x.name_en} for x in lineage],
        "attributes": [present_attribute(a) for a in attributes_for_category(c)],
    })


@endpoint("GET", auth=False)
def brands_view(request):
    return ok([present_brand(b) for b in Brand.objects.filter(is_active=True).order_by("sort_order", "name_ar")])


@endpoint("GET", auth=False)
def products_view(request):
    f = validate(inputs(request), {
        "category": "nullable|string|max:140",
        "brand": "nullable|string|max:140",
        "per_page": "nullable|integer|min:1|max:60",
    })
    category = None
    if f.get("category"):
        category = get_or_404(Category, slug=f["category"], is_active=True)
    qs = listing(category)
    if f.get("brand"):
        qs = qs.filter(brand__slug=f["brand"])
    qs = qs.order_by(F("published_at").desc(nulls_first=True), "-id")
    return paginated(Page(qs, request, f.get("per_page") or 20), present_summary)


def _product_page(p, user):
    variants = product_variants(p, active_only=True)
    offers = {}
    rows = (with_available(visible_offers().filter(product_variant_id__in=[v.id for v in variants]))
            .select_related("store").order_by("price_minor"))
    for o in rows:
        offers.setdefault(o.product_variant_id, []).append(o)
    data = present_product(p, variants, offers=offers)
    data["is_favorite"] = Favorite.objects.filter(product_id=p.id, user_id=user.id).exists() if user is not None else False
    return data


@endpoint("GET", auth=False)
def product_view(request, slug):
    p = get_or_404(Product, slug=slug)
    if p.status != "active":
        raise NotFound()
    return ok(_product_page(p, request.user))


# ---------------------------------------------------------------- views: storefront

@endpoint("GET", auth=False)
def home_view(request):
    h = home(request.user)
    return ok({
        **h,
        "daily_offers": [present_summary(p) for p in h["daily_offers"]],
        "featured": [present_summary(p) for p in h["featured"]],
        "recommended": [present_summary(p) for p in h["recommended"]],
        "popular_searches": search_service.popular(8),
    })


@endpoint("GET", auth=False)
def search_view(request):
    params = validate(inputs(request), {
        "q": "nullable|string|max:100",
        "category": "nullable|string|max:140",
        "brands": "nullable|array|max:20",
        "brands.*": "string|max:140",
        "stores": "nullable|array|max:20",
        "stores.*": "integer",
        "min_price": "nullable|integer|min:0",
        "max_price": "nullable|integer|min:0",
        "in_stock": "nullable|boolean",
        "sort": "nullable|in:" + ",".join(search_service.SORTS),
        "page": "nullable|integer|min:1|max:100",
        "per_page": "nullable|integer|min:1|max:60",
    })
    params["in_stock"] = _bool(params.get("in_stock")) if params.get("in_stock") is not None else False
    result = search_service.search(params)
    return ok([present_summary(p) for p in result["products"]], {
        "page": result["page"],
        "per_page": result["per_page"],
        "total": result["total"],
        "last_page": max(1, math.ceil(result["total"] / result["per_page"])),
        "facets": result["facets"],
        "engine": result["engine"],
    })


@endpoint("GET", auth=False, throttle="search")
def autocomplete_view(request):
    data = validate(inputs(request), {"q": "required|string|max:100"})
    return ok(search_service.autocomplete(data["q"]))


@endpoint("GET", auth=False)
def popular_searches_view(request):
    return ok(search_service.popular())


@endpoint("GET", auth=False)
def similar_view(request, slug):
    p = get_or_404(Product, slug=slug)
    if p.status != "active":
        raise NotFound()
    return ok([present_summary(x) for x in similar(p)])


@endpoint("GET", auth=False)
def compare_view(request):
    data = validate(inputs(request), {"products": "required|string|max:600"})
    slugs = [s.strip() for s in str(data["products"]).split(",") if s.strip()]
    if len(slugs) > COMPARE_MAX:
        raise DomainError("http_error", "قارن حتى 4 منتجات.", 422)
    result = compare(slugs)
    return ok({"products": [present_summary(p) for p in result["products"]], "rows": result["rows"]})


# ---------------------------------------------------------------- views: favorites

@endpoint("GET")
def favorites_index_view(request):
    try:
        per_page = int(inputs(request).get("per_page") or 30)
    except (TypeError, ValueError):
        per_page = 30
    per_page = min(60, per_page)
    if per_page <= 0:
        per_page = 15
    qs = listing().filter(favorite__user_id=request.user.id).order_by("-favorite__created_at")
    return paginated(Page(qs, request, per_page), present_summary)


@endpoint("GET")
def favorites_ids_view(request):
    return ok(list(Favorite.objects.filter(user_id=request.user.id).order_by("id").values_list("product_id", flat=True)))


@endpoint("PUT")
def favorites_add_view(request, product):
    p = get_or_404(Product, pk=int_id(product))
    if p.status != "active":
        raise NotFound()
    if Favorite.objects.filter(user_id=request.user.id).count() >= FAVORITES_MAX:
        raise DomainError("http_error", "وصلت للحد الأقصى من المفضلة.", 422)
    if not Favorite.objects.filter(user_id=request.user.id, product_id=p.id).exists():
        Favorite.objects.create(user_id=request.user.id, product_id=p.id)
    return ok({"product_id": p.id, "is_favorite": True})


@endpoint("DELETE")
def favorites_remove_view(request, product):
    p = get_or_404(Product, pk=int_id(product))
    for f in Favorite.objects.filter(user_id=request.user.id, product_id=p.id):
        f.delete()
    return ok({"product_id": p.id, "is_favorite": False})


favorites_item_view = route(PUT=favorites_add_view, DELETE=favorites_remove_view)


# ---------------------------------------------------------------- views: seller products

def _product(product_id):
    return get_or_404(Product, pk=int_id(product_id))


def _full(p):
    p.refresh_from_db()
    return present_product(p, product_variants(p), specs=True, review=True)


def _variant_rules(prefix="", patch=False):
    s = ["sometimes"] if patch else []
    return {
        prefix + "sku": s + ["nullable", "string", "max:64", "regex:/^[A-Za-z0-9._-]+$/"],
        prefix + "title_ar": s + ["nullable", "string", "max:150"],
        prefix + "title_en": s + ["nullable", "string", "max:150"],
        prefix + "options": s + ["nullable", "array", "max:5"],
        prefix + "options.*": ["string", "max:60"],
        prefix + "barcode": s + ["nullable", "string", "max:64", "regex:/^[0-9A-Za-z-]+$/"],
        prefix + "weight_grams": s + ["nullable", "integer", "min:1", "max:1000000"],
    }


def _product_input(request, create):
    data = inputs(request)
    _text(data, "name_ar", "name_en", "description_ar", "description_en")
    req = "required" if create else "sometimes"
    rules = {
        "category_id": [req, "integer"],
        "brand_id": ["sometimes", "nullable", "integer"],
        "name_ar": [req, "string", "min:2", "max:255"],
        "name_en": ["sometimes", "nullable", "string", "max:255"],
        "description_ar": ["sometimes", "nullable", "string", "max:10000"],
        "description_en": ["sometimes", "nullable", "string", "max:10000"],
        "attributes": ["sometimes", "array", "max:100"],
    }
    if create:
        rules["variants"] = ["required", "array", "min:1", "max:50"]
        rules.update(_variant_rules("variants.*."))
    return validate(data, rules, {"variants.required": "أضف نوعاً واحداً على الأقل (مثلاً: اللون أو السعة)."})


def _variant_input(request, patch):
    rules = _variant_rules("", patch)
    if patch:
        rules["is_default"] = ["sometimes", "boolean"]
        rules["is_active"] = ["sometimes", "boolean"]
    data = validate(inputs(request), rules, {"sku.regex": "رمز SKU يقبل أحرفاً إنجليزية وأرقاماً و . _ - فقط."})
    for k in ("is_default", "is_active"):
        if data.get(k) is not None:
            data[k] = _bool(data[k])
    return data


@endpoint("GET", permission=SELLER_PORTAL)
def seller_products_index_view(request, store):
    s = _store(store)
    authorize(request.user, s, VIEW_STORE)
    f = validate(inputs(request), {
        "status": "nullable|in:" + ",".join(PRODUCT_STATUS),
        "search": "nullable|string|max:100",
        "per_page": "nullable|integer|min:1|max:100",
    })
    qs = _summaries(Product.objects.filter(created_by_seller_id=s.seller_id))
    if f.get("status"):
        qs = qs.filter(status=f["status"])
    if f.get("search"):
        qs = qs.filter(name_ar__icontains=f["search"])
    return paginated(Page(qs.order_by("-updated_at"), request, f.get("per_page") or 25), present_summary)


def _summaries(qs):
    return (qs.select_related("brand").prefetch_related(_images_prefetch())
            .annotate(variants_count=RawSQL("(select count(*) from product_variants v where v.product_id = products.id)", [], output_field=IntegerField())))


def _name_or_code(qs, text):
    variant_match = ProductVariant.objects.filter(Q(sku=text.upper()) | Q(barcode=text)).values("product_id")
    return qs.filter(Q(name_ar__icontains=text) | Q(name_en__icontains=text) | Q(id__in=variant_match))


@endpoint("GET", permission=SELLER_PORTAL)
def catalog_search_view(request, store):
    """Active products from the whole catalog to put an offer on, so sellers don't duplicate products."""
    s = _store(store)
    authorize(request.user, s, MANAGE_PRODUCTS)
    data = validate(inputs(request), {"q": "required|string|min:2|max:100"})
    products = _name_or_code(Product.objects.filter(status="active"), data["q"]).order_by("id")[:20]
    return ok([present_product(p, product_variants(p, active_only=True), specs=False) for p in products])


@endpoint("POST", permission=SELLER_PORTAL)
def seller_products_store_view(request, store):
    s = _store(store)
    data = _product_input(request, True)
    return created(_full(create_product(request.user, s, data)))


@endpoint("GET", permission=SELLER_PORTAL)
def seller_products_show_view(request, store, product):
    s = _store(store)
    p = _product(product)
    authorize(request.user, s, VIEW_STORE)
    return ok(_full(owned_product(s, p)))


@endpoint("PATCH", permission=SELLER_PORTAL)
def seller_products_update_view(request, store, product):
    s = _store(store)
    p = _product(product)
    data = _product_input(request, False)
    return ok(_full(update_product(request.user, s, p, data)))


@endpoint("POST", permission=SELLER_PORTAL)
def seller_variants_store_view(request, store, product):
    s = _store(store)
    p = _product(product)
    data = _variant_input(request, False)
    add_variant(request.user, s, p, data)
    return created(_full(p))


def _variant(variant_id):
    return get_or_404(ProductVariant, pk=int_id(variant_id))


@endpoint("PATCH", permission=SELLER_PORTAL)
def seller_variants_update_view(request, store, product, variant):
    s, p, v = _store(store), _product(product), _variant(variant)
    data = _variant_input(request, True)
    update_variant(request.user, s, p, v, data)
    return ok(_full(p))


@endpoint("DELETE", permission=SELLER_PORTAL)
def seller_variants_destroy_view(request, store, product, variant):
    s, p, v = _store(store), _product(product), _variant(variant)
    delete_variant(request.user, s, p, v)
    return ok(_full(p))


@endpoint("POST", permission=SELLER_PORTAL)
def seller_images_store_view(request, store, product):
    """multipart: image (JPG/PNG/WEBP, min 300px side), optional product_variant_id, alt."""
    s, p = _store(store), _product(product)
    data = validate(_with_files(request), {
        "image": ["required", _image_rule("image", cfg("uploads.image_max_kb"), cfg("uploads.image_mimes"),
                                          {"image.max": "حجم الصورة أكبر من المسموح (5 ميغابايت)."})],
        "product_variant_id": "nullable|integer",
        "alt": "nullable|string|max:255",
    }, {"image.max": "حجم الصورة أكبر من المسموح (5 ميغابايت)."})
    vid = data.get("product_variant_id")
    add_image(request.user, s, p, data["image"], int(vid) if vid is not None else None, data.get("alt"))
    return created(_full(p))


@endpoint("DELETE", permission=SELLER_PORTAL)
def seller_images_destroy_view(request, store, product, image):
    s, p = _store(store), _product(product)
    img = get_or_404(ProductImage, pk=int_id(image))
    delete_image(request.user, s, p, img)
    return ok(_full(p))


@endpoint("PUT", permission=SELLER_PORTAL)
def seller_images_order_view(request, store, product):
    s, p = _store(store), _product(product)
    data = validate(inputs(request), {"ids": "required|array|max:20", "ids.*": "integer"})
    reorder_images(request.user, s, p, data["ids"])
    return ok(_full(p))


def _transition_view(fn):
    @endpoint("POST", permission=SELLER_PORTAL)
    def view(request, store, product):
        s, p = _store(store), _product(product)
        return ok(_full(fn(request.user, s, p)))

    return view


seller_products_submit_view = _transition_view(submit_product)
seller_products_withdraw_view = _transition_view(withdraw_product)
seller_products_archive_view = _transition_view(archive_product)


# ---------------------------------------------------------------- views: seller offers

def _offer(offer_id):
    return get_or_404(SellerOffer, pk=int_id(offer_id))


def _offer_full(offer):
    return present_seller_offer(SellerOffer.all_objects.get(pk=offer.pk))


def _offer_input(request, create):
    req = "required" if create else "sometimes"
    data = validate(inputs(request), {
        "product_variant_id": ["required" if create else "prohibited", "integer"],
        "price_minor": [req, "integer", "min:1", "max:1000000000000"],
        "compare_at_price_minor": ["sometimes", "nullable", "integer", "min:1", "max:1000000000000"],
        "condition": ["sometimes", "in:" + ",".join(OFFER_CONDITION)],
        "warranty_months": ["sometimes", "nullable", "integer", "min:0", "max:120"],
        "warranty_note": ["sometimes", "nullable", "string", "max:300"],
        "handling_days": ["sometimes", "integer", "min:0", "max:60"],
        "seller_sku": ["sometimes", "nullable", "string", "max:64"],
        # Create only: starting stock in the main warehouse.
        "quantity": ["sometimes" if create else "prohibited", "integer", "min:0", "max:1000000"],
        "low_stock_threshold": ["sometimes" if create else "prohibited", "integer", "min:0", "max:100000"],
    }, {"price_minor.min": "السعر يجب أن يكون أكبر من صفر."})
    for k in ("product_variant_id", "price_minor", "compare_at_price_minor", "warranty_months", "handling_days", "quantity", "low_stock_threshold"):
        if data.get(k) is not None:
            data[k] = int(data[k])
    return data


@endpoint("GET", permission=SELLER_PORTAL)
def seller_offers_index_view(request, store):
    s = _store(store)
    authorize(request.user, s, VIEW_STORE)
    f = validate(inputs(request), {
        "status": "nullable|in:" + ",".join(OFFER_STATUS),
        "low_stock": "nullable|boolean",
        "per_page": "nullable|integer|min:1|max:100",
    })
    qs = SellerOffer.objects.filter(store_id=s.id)
    if f.get("status"):
        qs = qs.filter(status=f["status"])
    if f.get("low_stock") not in (None, False, 0, "0", ""):
        qs = qs.filter(id__in=Inventory.objects.filter(quantity__lte=F("reserved") + F("low_stock_threshold")).values("seller_offer_id"))
    return paginated(Page(qs.order_by("-updated_at"), request, f.get("per_page") or 25), present_seller_offer)


@endpoint("POST", permission=SELLER_PORTAL)
def seller_offers_store_view(request, store):
    s = _store(store)
    data = _offer_input(request, True)
    return created(_offer_full(create_offer(request.user, s, data)))


@endpoint("GET", permission=SELLER_PORTAL)
def seller_offers_show_view(request, store, offer):
    s, o = _store(store), _offer(offer)
    authorize(request.user, s, VIEW_STORE)
    return ok(_offer_full(owned_offer(s, o)))


@endpoint("PATCH", permission=SELLER_PORTAL)
def seller_offers_update_view(request, store, offer):
    s, o = _store(store), _offer(offer)
    data = _offer_input(request, False)
    return ok(_offer_full(update_offer(request.user, s, o, data)))


@endpoint("POST", permission=SELLER_PORTAL)
def seller_offers_status_view(request, store, offer):
    s, o = _store(store), _offer(offer)
    data = validate(inputs(request), {"status": "required|in:active,paused"})
    return ok(_offer_full(set_offer_status(request.user, s, o, data["status"])))


@endpoint("PUT", permission=SELLER_PORTAL)
def seller_offers_stock_view(request, store, offer):
    s, o = _store(store), _offer(offer)
    data = validate(inputs(request), {
        "quantity": "required|integer|min:0|max:1000000",
        "low_stock_threshold": "nullable|integer|min:0|max:100000",
    })
    threshold = data.get("low_stock_threshold")
    set_stock(request.user, s, o, int(data["quantity"]), int(threshold) if threshold is not None else None)
    return ok(_offer_full(o))


@endpoint("DELETE", permission=SELLER_PORTAL)
def seller_offers_destroy_view(request, store, offer):
    s, o = _store(store), _offer(offer)
    delete_offer(request.user, s, o)
    return no_content()


# ---------------------------------------------------------------- views: staff catalog

def _category(category_id):
    return get_or_404(Category, pk=int_id(category_id))


def _category_rules(create, category=None):
    req = "required" if create else "sometimes"

    def parent_exists(v, d):
        if not re.fullmatch(r"[+-]?\d+", str(v)) or not Category.objects.filter(pk=int(v)).exists():
            return "The selected parent id is invalid."
        return None

    def not_self(v, d):
        return "The selected parent id is invalid." if category is not None and str(v) == str(category.id) else None

    def slug_free(v, d):
        qs = Category.objects.filter(slug=v)
        if category is not None:
            qs = qs.exclude(pk=category.id)
        return "The slug has already been taken." if qs.exists() else None

    return {
        "parent_id": ["sometimes", "nullable", "integer", parent_exists] + ([not_self] if category is not None else []),
        "name_ar": [req, "string", "max:120"],
        "name_en": [req, "string", "max:120"],
        "slug": ["sometimes", "string", "max:140", SLUG_RE, slug_free],
        "icon": ["sometimes", "nullable", "string", "max:60"],
        "sort_order": ["sometimes", "integer", "min:-1000", "max:100000"],
        "is_active": ["sometimes", "boolean"],
    }


def _brand_rules(create, brand=None):
    req = "required" if create else "sometimes"

    def slug_free(v, d):
        qs = Brand.objects.filter(slug=v)
        if brand is not None:
            qs = qs.exclude(pk=brand.id)
        return "The slug has already been taken." if qs.exists() else None

    return {
        "name_ar": [req, "string", "max:120"],
        "name_en": [req, "string", "max:120"],
        "slug": ["sometimes", "string", "max:140", SLUG_RE, slug_free],
        "sort_order": ["sometimes", "integer", "min:-1000", "max:100000"],
        "is_active": ["sometimes", "boolean"],
    }


def _attribute_rules():
    return {
        "name_ar": ["required", "string", "max:120"],
        "name_en": ["required", "string", "max:120"],
        "unit": ["nullable", "string", "max:20"],
        "options.*": ["string", "max:100"],
        "is_filterable": ["boolean"],
        "is_comparable": ["boolean"],
        "is_required": ["boolean"],
        "better": ["nullable", "in:higher,lower"],
        "sort_order": ["integer", "min:-1000", "max:100000"],
    }


@endpoint("GET", permission=CATALOG_MANAGE)
def admin_categories_index_view(request):
    """Every category, inactive ones too, in tree order (by path)."""
    rows = sorted(Category.objects.order_by("path"), key=lambda c: (c.sort_order if c.depth == 0 else 0, c.path))
    return ok([present_category(c) for c in rows])


@endpoint("POST", permission=CATALOG_MANAGE)
def admin_categories_store_view(request):
    data = validate(inputs(request), _category_rules(True))
    return created(present_category(create_category(request.user, data)))


@endpoint("PATCH", permission=CATALOG_MANAGE)
def admin_categories_update_view(request, category):
    c = _category(category)
    data = validate(inputs(request), _category_rules(False, c))
    return ok(present_category(update_category(request.user, c, data)))


@endpoint("DELETE", permission=CATALOG_MANAGE)
def admin_categories_destroy_view(request, category):
    delete_category(request.user, _category(category))
    return no_content()


@endpoint("POST", permission=CATALOG_MANAGE)
def admin_categories_image_view(request, category):
    c = _category(category)
    data = validate(_with_files(request), {"image": ["required", _image_rule("image", cfg("uploads.image_max_kb"))]})
    return ok(present_category(set_category_image(request.user, c, data["image"])))


@endpoint("GET", permission=CATALOG_MANAGE)
def admin_attributes_index_view(request, category):
    return ok([present_attribute(a) for a in attributes_for_category(_category(category))])


@endpoint("POST", permission=CATALOG_MANAGE)
def admin_attributes_store_view(request, category):
    c = _category(category)
    data = validate(inputs(request), {
        "code": ["required", "string", "max:60", "regex:/^[a-z][a-z0-9_]*$/"],
        "type": ["required", "in:" + ",".join(ATTRIBUTE_TYPES)],
        **_attribute_rules(),
        "options": ["nullable", "required_if:type,option", "array", "min:1", "max:100"],
    }, {"code.regex": "الرمز بالإنجليزية الصغيرة والأرقام و _ فقط (مثال: battery_mah)."})
    return created(present_attribute(create_attribute(request.user, c, data)))


def _attribute(attribute_id):
    return get_or_404(ProductAttribute, pk=int_id(attribute_id))


@endpoint("PATCH", permission=CATALOG_MANAGE)
def admin_attributes_update_view(request, attribute):
    a = _attribute(attribute)
    rules = {k: (v if k == "options.*" else ["sometimes"] + v) for k, v in _attribute_rules().items()}
    rules["options"] = ["sometimes", "nullable", "array", "max:100"]
    data = validate(inputs(request), rules)
    return ok(present_attribute(update_attribute(request.user, a, data)))


@endpoint("DELETE", permission=CATALOG_MANAGE)
def admin_attributes_destroy_view(request, attribute):
    delete_attribute(request.user, _attribute(attribute))
    return no_content()


def _brand(brand_id):
    return get_or_404(Brand, pk=int_id(brand_id))


@endpoint("GET", permission=CATALOG_MANAGE)
def admin_brands_index_view(request):
    return ok([present_brand(b) for b in Brand.objects.order_by("sort_order", "name_ar")])


@endpoint("POST", permission=CATALOG_MANAGE)
def admin_brands_store_view(request):
    data = validate(inputs(request), _brand_rules(True))
    return created(present_brand(create_brand(request.user, data)))


@endpoint("PATCH", permission=CATALOG_MANAGE)
def admin_brands_update_view(request, brand):
    b = _brand(brand)
    data = validate(inputs(request), _brand_rules(False, b))
    return ok(present_brand(update_brand(request.user, b, data)))


@endpoint("DELETE", permission=CATALOG_MANAGE)
def admin_brands_destroy_view(request, brand):
    delete_brand(request.user, _brand(brand))
    return no_content()


@endpoint("POST", permission=CATALOG_MANAGE)
def admin_brands_logo_view(request, brand):
    b = _brand(brand)
    data = validate(_with_files(request), {"image": ["required", _image_rule("image", cfg("uploads.image_max_kb"))]})
    return ok(present_brand(set_brand_logo(request.user, b, data["image"])))


# ---------------------------------------------------------------- views: moderation

def _admin_full(p):
    p = Product.all_objects.get(pk=p.pk)
    return ok(present_product(p, product_variants(p), specs=True, review=True, seller=True))


@endpoint("GET", permission=PRODUCTS_MODERATE)
def admin_products_index_view(request):
    """With status=pending_review: the review queue, oldest submission first."""
    f = validate(inputs(request), {
        "status": "nullable|in:" + ",".join(PRODUCT_STATUS),
        "seller_id": "nullable|integer",
        "category_id": "nullable|integer",
        "search": "nullable|string|max:100",
        "per_page": "nullable|integer|min:1|max:100",
    })
    qs = _summaries(Product.objects.all())
    if f.get("status"):
        qs = qs.filter(status=f["status"])
    if f.get("seller_id"):
        qs = qs.filter(created_by_seller_id=int(f["seller_id"]))
    if f.get("category_id"):
        qs = qs.filter(category_id=int(f["category_id"]))
    if f.get("search"):
        qs = _name_or_code(qs, f["search"])
    qs = qs.order_by(F("submitted_at").asc(nulls_last=True)) if f.get("status") == "pending_review" else qs.order_by("-id")
    return paginated(Page(qs, request, f.get("per_page") or 25), present_summary)


@endpoint("GET", permission=PRODUCTS_MODERATE)
def admin_products_show_view(request, product):
    return _admin_full(_product(product))


@endpoint("POST", permission=PRODUCTS_MODERATE)
def admin_products_approve_view(request, product):
    return _admin_full(approve_product(request.user, _product(product)))


@endpoint("POST", permission=PRODUCTS_MODERATE)
def admin_products_reject_view(request, product):
    p = _product(product)
    data = validate(inputs(request), {"reason": "required|string|min:3|max:1000"},
                    {"reason.required": "اكتب سبب الرفض ليعرف البائع ماذا يصحّح."})
    return _admin_full(reject_product(request.user, p, data["reason"]))


@endpoint("POST", permission=PRODUCTS_MODERATE)
def admin_products_take_down_view(request, product):
    p = _product(product)
    data = validate(inputs(request), {"reason": "required|string|min:3|max:1000"})
    return _admin_full(take_down_product(request.user, p, data["reason"]))


@endpoint("POST", permission=PRODUCTS_MODERATE)
def admin_offers_block_view(request, offer):
    o = _offer(offer)
    data = validate(inputs(request), {"reason": "required|string|min:3|max:1000"})
    return ok(present_seller_offer(block_offer(request.user, o, data["reason"])))


@endpoint("POST", permission=PRODUCTS_MODERATE)
def admin_offers_unblock_view(request, offer):
    return ok(present_seller_offer(unblock_offer(request.user, _offer(offer))))


# ---------------------------------------------------------------- multi-method routes

seller_products_view = route(GET=seller_products_index_view, POST=seller_products_store_view)
seller_product_view = route(GET=seller_products_show_view, PATCH=seller_products_update_view)
seller_variant_view = route(PATCH=seller_variants_update_view, DELETE=seller_variants_destroy_view)
seller_offers_view = route(GET=seller_offers_index_view, POST=seller_offers_store_view)
seller_offer_view = route(GET=seller_offers_show_view, PATCH=seller_offers_update_view, DELETE=seller_offers_destroy_view)
admin_categories_view = route(GET=admin_categories_index_view, POST=admin_categories_store_view)
admin_category_view = route(PATCH=admin_categories_update_view, DELETE=admin_categories_destroy_view)
admin_attributes_view = route(GET=admin_attributes_index_view, POST=admin_attributes_store_view)
admin_attribute_view = route(PATCH=admin_attributes_update_view, DELETE=admin_attributes_destroy_view)
admin_brands_view = route(GET=admin_brands_index_view, POST=admin_brands_store_view)
admin_brand_view = route(PATCH=admin_brands_update_view, DELETE=admin_brands_destroy_view)
