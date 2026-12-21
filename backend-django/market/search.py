"""Product search (was Modules/Search): Meilisearch for matching, typos, Arabic variants and facets;
the database for the prices and stock shown. If Meilisearch is unreachable, a simpler database
search answers instead (meta.engine says which), so the shop keeps working.
"""
import json
import logging
import math
import re
import threading
import time

import requests
from django.conf import settings
from django.db import connection
from django.db.models import F

from .shared.clock import app_tz, now

log = logging.getLogger("market")

# ---------------------------------------------------------------- Arabic normalizer

_MAP = {
    "أ": "ا", "إ": "ا", "آ": "ا", "ٱ": "ا",
    "ى": "ي", "ئ": "ي", "ؤ": "و", "ة": "ه",
    "٠": "0", "١": "1", "٢": "2", "٣": "3", "٤": "4", "٥": "5", "٦": "6", "٧": "7", "٨": "8", "٩": "9",
    "۰": "0", "۱": "1", "۲": "2", "۳": "3", "۴": "4", "۵": "5", "۶": "6", "۷": "7", "۸": "8", "۹": "9",
    "،": ",", "؛": ";", "؟": "?",
}
_TABLE = str.maketrans(_MAP)
_MARKS = re.compile("[\u064B-\u0652\u0670\u0640]")


def normalize(text):
    """"هاتِفٌ ذكيّ إلكترونيّة" -> "هاتف ذكي الكترونيه": how people actually type. Latin is lower-cased."""
    if not text:
        return ""
    text = _MARKS.sub("", text)
    text = text.translate(_TABLE).lower()
    return re.sub(r"\s+", " ", text).strip()


# ---------------------------------------------------------------- Meilisearch client

class MeiliError(RuntimeError):
    pass


def _conf():
    return settings.MEILISEARCH


def index_name(name):
    return (_conf().get("prefix") or "") + name


def _request(method, path, body=None):
    headers = {"Accept": "application/json"}
    if _conf().get("key"):
        headers["Authorization"] = "Bearer " + _conf()["key"]
    url = str(_conf()["host"]).rstrip("/") + path
    return requests.request(method, url, json=body, headers=headers, timeout=5)


def _ok(resp):
    if resp.status_code >= 400:
        raise MeiliError(f"Meilisearch {resp.status_code}: {resp.text[:300]}")
    return resp.json()


def _wait(task_uid):
    """Writes are asynchronous in Meilisearch; waiting keeps "saved, then searchable" true."""
    if task_uid is None:
        return
    deadline = time.monotonic() + 10
    while True:
        task = _ok(_request("GET", f"/tasks/{task_uid}"))
        if task.get("status") in ("succeeded", "failed", "canceled"):
            if task["status"] != "succeeded" and (task.get("error") or {}).get("code") != "index_already_exists":
                raise MeiliError("Meilisearch task failed: " + json.dumps(task.get("error") or task["status"]))
            return
        time.sleep(0.02)
        if time.monotonic() >= deadline:
            raise MeiliError(f"Meilisearch task {task_uid} did not finish in time.")


def meili_configure(index, index_settings):
    _wait(_request("POST", "/indexes", {"uid": index_name(index), "primaryKey": "id"}).json().get("taskUid"))
    _wait(_ok(_request("PATCH", f"/indexes/{index_name(index)}/settings", index_settings)).get("taskUid"))


def meili_upsert(index, documents):
    if documents:
        _wait(_ok(_request("POST", f"/indexes/{index_name(index)}/documents", documents)).get("taskUid"))


def meili_delete(index, ids):
    if ids:
        _wait(_ok(_request("POST", f"/indexes/{index_name(index)}/documents/delete-batch", list(ids))).get("taskUid"))


def meili_clear(index):
    resp = _request("DELETE", f"/indexes/{index_name(index)}/documents")
    if resp.status_code != 404:
        _wait(_ok(resp).get("taskUid"))


def meili_search(index, params):
    return _ok(_request("POST", f"/indexes/{index_name(index)}/search", params))


# ---------------------------------------------------------------- the products index

INDEX = "products"
SYNONYMS = {
    "موبايل": ["هاتف", "جوال", "phone", "mobile"],
    "هاتف": ["موبايل", "جوال", "phone"],
    "جوال": ["هاتف", "موبايل"],
    "phone": ["هاتف", "موبايل"],
    "لابتوب": ["حاسوب", "laptop"],
    "حاسوب": ["لابتوب", "كمبيوتر", "laptop"],
    "laptop": ["لابتوب", "حاسوب"],
    "سماعه": ["سماعات", "headphones"],
    "سماعات": ["سماعه", "headphones"],
    "headphones": ["سماعات"],
    "طنجره": ["طناجر"],
    "طناجر": ["طنجره"],
}


def configure():
    meili_configure(INDEX, {
        "searchableAttributes": ["search_name", "name_ar", "name_en", "search_brand", "search_category", "search_extra"],
        "filterableAttributes": ["category_ids", "brand_slug", "store_ids", "min_price", "in_stock"],
        "sortableAttributes": ["min_price", "published_at", "popularity"],
        "rankingRules": ["words", "typo", "proximity", "attribute", "sort", "exactness", "popularity:desc"],
        "displayedAttributes": ["id", "slug", "name_ar", "name_en"],
        "synonyms": SYNONYMS,
        # Arabic words are short: allow one typo from 4 letters.
        "typoTolerance": {"minWordSizeForTypos": {"oneTypo": 4, "twoTypos": 8}},
        "faceting": {"maxValuesPerFacet": 50},
        "pagination": {"maxTotalHits": 2000},
    })


def rebuild():
    """Clears and re-indexes every active product. Returns how many were indexed."""
    from .models import Product

    configure()
    meili_clear(INDEX)
    ids = list(Product.objects.filter(status="active").order_by("id").values_list("id", flat=True))
    return sum(sync(ids[i:i + 200]) for i in range(0, len(ids), 200))


def _php_round(x):
    return int(math.floor(x + 0.5)) if x >= 0 else -int(math.floor(-x + 0.5))


def sync(ids):
    """Re-reads the given products: active ones are (re)indexed, the rest removed."""
    from django.db.models import Prefetch
    from django.db.models.expressions import RawSQL

    from .catalog import buyable_rows, listing
    from .models import Category, ProductAttributeValue, ProductVariant

    ids = list(dict.fromkeys(int(i) for i in ids))
    if not ids:
        return 0
    products = {p.id: p for p in listing(prefetch_images=False).filter(id__in=ids)
                .select_related("category", "brand")
                .prefetch_related(Prefetch("variants", queryset=ProductVariant.objects.filter(is_active=True).order_by("-is_default", "id"), to_attr="active_variants"),
                                  Prefetch("attribute_values", queryset=ProductAttributeValue.objects.select_related("product_attribute")))
                .annotate(favorites_count=RawSQL("(select count(*) from favorites f where f.product_id = products.id)", []))}
    offers = {}
    for product_id, store_id, price, was in buyable_rows(list(products)):
        offers.setdefault(product_id, []).append({"store_id": store_id, "price_minor": price, "compare_at_price_minor": was})
    lineage_ids = {i for p in products.values() for i in p.category.lineage_ids()}
    categories = {c.id: c for c in Category.objects.filter(id__in=lineage_ids)}
    documents = []
    for p in products.values():
        rows = offers.get(p.id, [])
        lineage = p.category.lineage_ids()
        discount = max([_php_round(100 * (1 - o["price_minor"] / o["compare_at_price_minor"])) if o["compare_at_price_minor"] else 0 for o in rows], default=0)
        extra = []
        for v in p.active_variants:
            extra.append(v.sku)
        for v in p.active_variants:
            extra.append(v.title_ar)
        for v in p.active_variants:
            extra.extend((v.options or {}).values())
        extra.extend(av.value_text for av in p.attribute_values.all() if av.value_text is not None)
        extra = " ".join(dict.fromkeys(str(x) for x in extra if x))
        published = p.published_at.replace(tzinfo=app_tz()).timestamp() if p.published_at else 0
        documents.append({
            "id": p.id,
            "slug": p.slug,
            "name_ar": p.name_ar,
            "name_en": p.name_en,
            "search_name": normalize(f"{p.name_ar} {p.name_en or ''}"),
            "search_brand": normalize(f"{p.brand.name_ar} {p.brand.name_en}" if p.brand else ""),
            "search_category": normalize(" ".join(
                f"{categories[i].name_ar if i in categories else ''} {categories[i].name_en if i in categories else ''}" for i in lineage)),
            "search_extra": normalize(extra),
            "brand_slug": p.brand.slug if p.brand else None,
            "category_ids": lineage,
            "store_ids": list(dict.fromkeys(o["store_id"] for o in rows)),
            "min_price": int(p.min_price_minor) if p.min_price_minor is not None else None,
            "in_stock": p.min_price_minor is not None,
            "max_discount": discount,
            "published_at": int(published),
            # No sales yet: more stores selling it and more people saving it.
            "popularity": int(p.offers_count or 0) * 10 + int(p.favorites_count or 0),
        })
    meili_upsert(INDEX, documents)
    meili_delete(INDEX, [i for i in ids if i not in products])
    return len(documents)


def product_ids_for_stores(store_ids):
    """Products touched by a change to these stores' offers (store or seller suspended...)."""
    from .models import SellerOffer

    return list(SellerOffer.all_objects.filter(store_id__in=list(store_ids))
                .values_list("product_variant__product_id", flat=True).distinct())


# ---------------------------------------------------------------- after-response sync (PendingSearchSync)

_pending = threading.local()


def _state():
    if not hasattr(_pending, "products"):
        _pending.products, _pending.stores, _pending.scheduled = set(), set(), False
    return _pending


def mark_product(product_id):
    if product_id:
        _state().products.add(int(product_id))
        _schedule()


def mark_store(store_id):
    if store_id:
        _state().stores.add(int(store_id))
        _schedule()


def _schedule():
    from .shared.request_context import after_response, current_request

    st = _state()
    if not st.scheduled and current_request() is not None:
        st.scheduled = True
        after_response(flush)


def flush():
    """Re-indexes what changed, once. Search being down never breaks a write: it is logged,
    and `manage.py search_reindex` rebuilds everything."""
    st = _state()
    products, stores = set(st.products), set(st.stores)
    st.products, st.stores, st.scheduled = set(), set(), False
    if not (products or stores) or not _conf().get("sync"):
        return
    ids = list(products)
    if stores:
        ids += product_ids_for_stores(stores)
    ids = list(dict.fromkeys(ids))
    try:
        for i in range(0, len(ids), 200):
            sync(ids[i:i + 200])
    except Exception as e:
        log.warning("[search] index sync failed; run manage.py search_reindex", extra={"error": str(e), "products": len(ids)})


def _variant_product(variant_id):
    from .models import ProductVariant
    return ProductVariant.objects.filter(pk=variant_id).values_list("product_id", flat=True).first() if variant_id else None


def connect_signals():
    """Wires model saves and deletes to the collector (was PendingSearchSync::listen)."""
    from django.db.models.signals import post_delete, post_save

    from .models import (Brand, Category, Favorite, Inventory, Product, ProductAttributeValue, ProductVariant, Seller,
                         SellerOffer, Store)

    def on(model, fn, events=(post_save, post_delete)):
        for signal in events:
            signal.connect(lambda sender, instance, **kw: fn(instance), sender=model, weak=False,
                           dispatch_uid=f"search-{model.__name__}-{id(signal)}")

    on(Product, lambda p: mark_product(p.id))
    on(ProductVariant, lambda v: mark_product(v.product_id))
    on(ProductAttributeValue, lambda v: mark_product(v.product_id))
    on(SellerOffer, lambda o: mark_product(_variant_product(o.product_variant_id)))
    on(Inventory, lambda i: mark_product(_variant_product(
        SellerOffer.all_objects.filter(pk=i.seller_offer_id).values_list("product_variant_id", flat=True).first())))
    on(Favorite, lambda f: mark_product(f.product_id))
    on(Store, lambda s: mark_store(s.id), (post_save,))

    def seller_saved(s):
        for sid in Store.all_objects.filter(seller_id=s.id).values_list("id", flat=True):
            mark_store(sid)

    on(Seller, seller_saved, (post_save,))
    on(Brand, lambda b: [mark_product(i) for i in Product.all_objects.filter(brand_id=b.id).values_list("id", flat=True)], (post_save,))
    on(Category, lambda c: [mark_product(i) for i in Product.all_objects.filter(
        category__path__startswith=c.path).values_list("id", flat=True)] if c.path and c.path != "/" else None, (post_save,))


# ---------------------------------------------------------------- searching (SearchService)

SORTS = ["relevance", "price_asc", "price_desc", "newest", "popular", "discount"]


def search(params):
    from .models import Category

    q = normalize(params.get("q") or "")
    page = max(1, int(params.get("page") or 1))
    per_page = min(60, max(1, int(params.get("per_page") or 20)))
    category = Category.objects.filter(slug=params["category"], is_active=True).first() if params.get("category") else None
    try:
        result = _meili_search(q, params, category, page, per_page)
    except Exception as e:
        log.warning("[search] Meilisearch unavailable, using the database", extra={"error": str(e)})
        result = _database_search(q, params, category, page, per_page)
    if q != "" and len(q) >= 2 and page == 1:
        _remember(q, result["total"])
    return {**result, "page": page, "per_page": per_page}


def autocomplete(query):
    from .models import Brand, Category, Product

    q = normalize(query)
    if len(q) < 2:
        return {"products": [], "categories": [], "brands": []}
    try:
        hits = meili_search(INDEX, {"q": q, "limit": 6, "attributesToRetrieve": ["slug", "name_ar"]})["hits"]
        products = [{"slug": h["slug"], "name_ar": h["name_ar"]} for h in hits]
    except Exception:
        products = [{"slug": p.slug, "name_ar": p.name_ar}
                    for p in _like_name(Product.objects.filter(status="active"), query)[:6]]

    def match(model):
        out = []
        for row in model.objects.filter(is_active=True).order_by("id"):
            if q in normalize(f"{row.name_ar} {row.name_en}"):
                out.append({"slug": row.slug, "name_ar": row.name_ar})
                if len(out) == 4:
                    break
        return out

    return {"products": products, "categories": match(Category), "brands": match(Brand)}


def popular(limit=10):
    """What people searched most in the last 30 days (searches that found something)."""
    from datetime import timedelta

    from .models import SearchQuery

    return list(SearchQuery.objects.filter(last_searched_at__gte=now() - timedelta(days=30), last_results__gt=0)
                .order_by("-hits").values_list("query", flat=True)[:limit])


def _meili_search(q, params, category, page, per_page):
    filters = []
    if category:
        filters.append(f"category_ids = {category.id}")
    if params.get("brands"):
        filters.append("brand_slug IN [" + ", ".join(json.dumps(str(b), ensure_ascii=False) for b in params["brands"]) + "]")
    if params.get("stores"):
        filters.append("store_ids IN [" + ", ".join(str(int(s)) for s in params["stores"]) + "]")
    if params.get("min_price") is not None:
        filters.append(f"min_price >= {int(params['min_price'])}")
    if params.get("max_price") is not None:
        filters.append(f"min_price <= {int(params['max_price'])}")
    if params.get("in_stock"):
        filters.append("in_stock = true")
    sort = {
        "price_asc": ["min_price:asc"],
        "price_desc": ["min_price:desc"],
        "newest": ["published_at:desc"],
        "popular": ["popularity:desc"],
    }.get(params.get("sort") or "relevance", ["popularity:desc", "published_at:desc"] if q == "" else [])
    body = {"q": q, "page": page, "hitsPerPage": per_page,
            "facets": ["brand_slug", "store_ids", "category_ids", "in_stock"], "attributesToRetrieve": ["id"]}
    if filters:
        body["filter"] = filters
    if sort:
        body["sort"] = sort
    response = meili_search(INDEX, body)
    ids = [h["id"] for h in response["hits"]]
    return {
        "products": _hydrate(ids),
        "total": int(response.get("totalHits", len(ids))),
        "facets": _facets(response.get("facetDistribution") or {}, category),
        "engine": "meilisearch",
    }


def _database_search(q, params, category, page, per_page):
    """Fallback: name contains the words; category, brand and stock filters; no typo tolerance or facets."""
    from .catalog import buyable_product_ids, listing

    qs = listing(category)
    if q != "":
        qs = _like_name(qs, params.get("q") or "")
    if params.get("brands"):
        qs = qs.filter(brand__slug__in=list(params["brands"]))
    if params.get("in_stock"):
        qs = qs.filter(id__in=buyable_product_ids())
    sort = params.get("sort") or "relevance"
    if sort == "price_asc":
        qs = qs.order_by(F("min_price_minor").asc(nulls_last=True))
    elif sort == "price_desc":
        qs = qs.order_by(F("min_price_minor").desc(nulls_last=True))
    else:
        qs = qs.order_by("-published_at")
    total = qs.count()
    start = (page - 1) * per_page
    return {"products": list(qs[start:start + per_page]), "total": total, "facets": [], "engine": "database"}


def _like_name(qs, text):
    from django.db.models import Q

    for word in [w for w in re.split(r"\s+", text.strip()) if w]:
        qs = qs.filter(Q(name_ar__icontains=word) | Q(name_en__icontains=word))
    return qs


def _hydrate(ids):
    """Products in the given order, with live prices from the database."""
    from .catalog import listing

    if not ids:
        return []
    found = {p.id: p for p in listing().filter(id__in=ids)}
    return [found[i] for i in ids if i in found]


def _facets(distribution, category):
    from .models import Brand, Category
    from .sellers import visible_stores

    brands = distribution.get("brand_slug") or {}
    stores = distribution.get("store_ids") or {}
    categories = distribution.get("category_ids") or {}
    children = Category.objects.filter(is_active=True, parent_id=category.id if category else None).order_by("sort_order") \
        if category else Category.objects.filter(is_active=True, parent_id__isnull=True).order_by("sort_order")
    return {
        "brands": [{"slug": b.slug, "name_ar": b.name_ar, "count": brands[b.slug]}
                   for b in Brand.objects.filter(slug__in=list(brands)).order_by("name_ar")],
        "stores": [{"id": s.id, "name": s.name, "count": stores[str(s.id)]}
                   for s in visible_stores().filter(id__in=[int(k) for k in stores]).order_by("name")],
        "categories": [{"slug": c.slug, "name_ar": c.name_ar, "count": categories[str(c.id)]}
                       for c in children if str(c.id) in categories],
        "in_stock": int((distribution.get("in_stock") or {}).get("true", 0)),
    }


def _remember(q, results):
    t = now()
    with connection.cursor() as c:
        c.execute(
            "insert into search_queries (query, hits, last_results, last_searched_at, created_at, updated_at) "
            "values (%s, 1, %s, %s, %s, %s) on conflict (query) do update set hits = search_queries.hits + 1, "
            "last_results = excluded.last_results, last_searched_at = excluded.last_searched_at, updated_at = excluded.updated_at",
            [q[:100], results, t, t, t])
