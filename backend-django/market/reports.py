"""Dashboard numbers (was Modules/Analytics), computed from seller orders, the unit stores are paid by.

- orders: seller orders placed in the period (any status).
- gross sales (GMV): subtotals of non-cancelled seller orders.
- revenue (a store's "sales"): subtotals of delivered and completed ones.
- discounts: coupon amounts on non-cancelled ones (paid by the marketplace).
- marketplace revenue: commission on delivered/completed minus their discounts.
- seller payables: what delivered/completed seller orders owe their stores.

Refunds are 0 until returns exist. Days are counted in Damascus time.
"""
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo

from django.db import connection

from .identity import FINANCE_VIEW, SELLER_PORTAL, USERS_VIEW
from .models import Product, RoleUser, Seller, SellerOrder, Store, User
from .orders import SELLER_STATUSES
from .sellers import VIEW_FINANCE, VIEW_REPORTS, authorize, role_can, visible_stores
from .shared import images
from .shared.clock import now, timestamp
from .shared.http import endpoint, get_or_404, inputs, int_id
from .shared.responses import ok
from .shared.validation import validate

PERIODS = {"7d": 7, "30d": 30, "90d": 90}
TZ = "Asia/Damascus"
DONE = ("delivered", "completed")
ACTIVE = tuple(s for s in SELLER_STATUSES if s != "cancelled")


def _range(period):
    """Midnight in Damascus, days-1 days back, as UTC (what Laravel compared created_at with)."""
    days = PERIODS.get(period, 30)
    local = datetime.fromtimestamp(timestamp(), ZoneInfo(TZ)).replace(hour=0, minute=0, second=0, microsecond=0)
    start = local - timedelta(days=days - 1)
    return start.astimezone(ZoneInfo("UTC")), days


def _rows(sql, params):
    with connection.cursor() as c:
        c.execute(sql, params)
        cols = [d[0] for d in c.description]
        return [dict(zip(cols, r)) for r in c.fetchall()]


def _where(store_id, from_utc):
    sql = "created_at >= %s"
    params = [from_utc.replace(tzinfo=None)]
    if store_id is not None:
        sql = "store_id = %s and " + sql
        params.insert(0, store_id)
    return sql, params


def _totals(store_id, from_utc):
    w, p = _where(store_id, from_utc)
    rows = _rows(
        "select status, count(*) as n, sum(subtotal_minor) as subtotal, sum(discount_minor) as discount, "
        "sum(shipping_minor) as shipping, sum(commission_minor) as commission, sum(seller_payable_minor) as payable "
        f"from seller_orders where {w} group by status", p)
    by = {r["status"]: r for r in rows}

    def total(col, statuses):
        return int(sum(int(r[col] or 0) for s, r in by.items() if s in statuses))

    return {
        "orders": int(sum(r["n"] for r in rows)),
        "orders_active": total("n", ACTIVE),
        "by_status": {s: int(r["n"]) for s, r in by.items()},
        "gross": total("subtotal", ACTIVE),
        "revenue": total("subtotal", DONE),
        "discounts": total("discount", ACTIVE),
        "done_discounts": total("discount", DONE),
        "shipping": total("shipping", ACTIVE),
        "commission": total("commission", DONE),
        "payable": total("payable", DONE),
    }


def _series(store_id, from_utc, days):
    """One point per day (Damascus calendar): orders and gross sales."""
    w, p = _where(store_id, from_utc)
    day = f"to_char(created_at at time zone 'UTC' at time zone '{TZ}', 'YYYY-MM-DD')"
    rows = _rows(f"select {day} as day, count(*) as orders, sum(case when status <> 'cancelled' then subtotal_minor else 0 end) as gross "
                 f"from seller_orders where {w} group by day", p)
    by = {r["day"]: r for r in rows}
    start = from_utc.astimezone(ZoneInfo(TZ))
    out = []
    for i in range(days):
        d = (start + timedelta(days=i)).date().isoformat()
        r = by.get(d)
        out.append({"date": d, "orders": int(r["orders"]) if r else 0, "gross_minor": int(r["gross"] or 0) if r else 0})
    return out


def _best_sellers(store_id, from_utc):
    """Top 5 products by units sold (not cancelled) since from."""
    sql = ("select order_items.product_id, max(order_items.name_ar) as name_ar, max(order_items.image_path) as image_path, "
           "sum(order_items.quantity - order_items.cancelled_quantity) as units, "
           "sum((order_items.quantity - order_items.cancelled_quantity) * order_items.unit_price_minor) as gross "
           "from order_items inner join seller_orders on seller_orders.id = order_items.seller_order_id "
           "where seller_orders.created_at >= %s and seller_orders.status != 'cancelled'")
    params = [from_utc.replace(tzinfo=None)]
    if store_id is not None:
        sql += " and seller_orders.store_id = %s"
        params.append(store_id)
    sql += " group by order_items.product_id order by units desc limit 5"
    return [{"product_id": r["product_id"], "name_ar": r["name_ar"], "image_url": images.url(r["image_path"]),
             "units": int(r["units"]), "gross_minor": int(r["gross"])} for r in _rows(sql, params)]


def _php_round3(x):
    from decimal import ROUND_HALF_UP, Decimal
    return float(Decimal(repr(x)).quantize(Decimal("0.001"), rounding=ROUND_HALF_UP))


def store_report(store, period, with_finance):
    from_utc, days = _range(period)
    t = _totals(store.id, from_utc)
    low_stock = _rows(
        "select seller_offers.id as offer_id, products.name_ar, product_variants.title_ar as variant, "
        "inventory.quantity - inventory.reserved as available, inventory.low_stock_threshold as threshold "
        "from inventory inner join seller_offers on seller_offers.id = inventory.seller_offer_id "
        "inner join product_variants on product_variants.id = seller_offers.product_variant_id "
        "inner join products on products.id = product_variants.product_id "
        "where seller_offers.store_id = %s and seller_offers.deleted_at is null and seller_offers.status = 'active' "
        "and inventory.quantity - inventory.reserved <= inventory.low_stock_threshold "
        "order by inventory.quantity - inventory.reserved limit 10", [store.id])
    by = t["by_status"]
    return {
        "period": period,
        "from": from_utc.date().isoformat(),
        "orders": t["orders"],
        "by_status": by or [],
        "pending": int(by.get("pending", 0)),
        "gross_sales_minor": t["gross"],
        "revenue_minor": t["revenue"],
        "average_order_minor": t["gross"] // t["orders_active"] if t["orders_active"] > 0 else 0,
        "cancellation_rate": _php_round3(by.get("cancelled", 0) / t["orders"]) if t["orders"] > 0 else 0.0,
        "finance": {"commission_minor": t["commission"], "payable_minor": t["payable"]} if with_finance else None,
        "series": _series(store.id, from_utc, days),
        "best_sellers": _best_sellers(store.id, from_utc),
        "low_stock": low_stock,
    }


def _customers():
    return User.objects.filter(id__in=RoleUser.objects.filter(role__name="customer").values("user_id"))


def marketplace_report(period):
    from_utc, days = _range(period)
    t = _totals(None, from_utc)
    top = _rows("select store_id, count(*) as orders, sum(subtotal_minor) as gross from seller_orders "
                "where created_at >= %s and status != 'cancelled' group by store_id order by gross desc limit 5",
                [from_utc.replace(tzinfo=None)])
    names = dict(Store.all_objects.filter(id__in=[r["store_id"] for r in top]).values_list("id", "name"))
    return {
        "period": period,
        "from": from_utc.date().isoformat(),
        "orders": t["orders"],
        "by_status": t["by_status"] or [],
        "gmv_minor": t["gross"],
        "delivered_sales_minor": t["revenue"],
        "discounts_minor": t["discounts"],
        "shipping_minor": t["shipping"],
        "refunds_minor": 0,
        "commission_minor": t["commission"],
        "marketplace_revenue_minor": t["commission"] - t["done_discounts"],
        "seller_payables_minor": t["payable"],
        "new_customers": _customers().filter(created_at__gte=from_utc.replace(tzinfo=None)).count(),
        "series": _series(None, from_utc, days),
        "top_stores": [{"store_id": r["store_id"], "name": names.get(r["store_id"]), "orders": int(r["orders"]),
                        "gross_minor": int(r["gross"])} for r in top],
        "best_sellers": _best_sellers(None, from_utc),
    }


def queues():
    """What staff should look at now (badges on the admin home page)."""
    return {
        "pending_sellers": Seller.objects.filter(status="pending").count(),
        "pending_products": Product.objects.filter(status="pending_review").count(),
        "open_orders": SellerOrder.objects.filter(status__in=["pending", "confirmed", "processing"]).count(),
        "late_orders": SellerOrder.objects.filter(status="pending", created_at__lt=now() - timedelta(hours=24)).count(),
        "stores": visible_stores().count(),
        "customers": _customers().count(),
    }


def _period(request):
    data = validate(inputs(request), {"period": "nullable|in:" + ",".join(PERIODS)})
    return data.get("period") or "30d"


@endpoint("GET", permission=SELLER_PORTAL)
def store_view(request, store):
    s = get_or_404(Store, pk=int_id(store))
    m = authorize(request.user, s, VIEW_REPORTS)
    return ok(store_report(s, _period(request), role_can(m["role"], VIEW_FINANCE, m["permissions"])))


@endpoint("GET", permission=FINANCE_VIEW)
def marketplace_view(request):
    return ok(marketplace_report(_period(request)))


@endpoint("GET", permission=USERS_VIEW)
def queues_view(request):
    return ok(queues())

