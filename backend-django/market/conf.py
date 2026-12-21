"""Marketplace settings (was config/market.php). Money is in integer minor units."""
import os

env = os.environ.get


def _int(name, default):
    return int(env(name, default))


MARKET = {
    "currency": env("MARKET_CURRENCY", "SYP"),
    "currency_minor_units": 2,
    "default_commission_bp": _int("MARKET_DEFAULT_COMMISSION_BP", 800),
    "verification": {"ttl_minutes": 10, "max_attempts": 5, "resend_seconds": 60, "max_per_hour": 5},
    "sellers": {"max_stores": _int("MARKET_MAX_STORES_PER_SELLER", 3), "max_documents": 10},
    "delivery": {
        "same_city_minor": _int("MARKET_DELIVERY_SAME_CITY_MINOR", 1_000_000),
        "other_city_minor": _int("MARKET_DELIVERY_OTHER_CITY_MINOR", 2_500_000),
        "free_over_minor": _int("MARKET_DELIVERY_FREE_OVER_MINOR", 50_000_000),
        "same_city_days": 1,
        "other_city_days": 3,
    },
    "payment_methods": [m.strip() for m in env("MARKET_PAYMENT_METHODS", "cod").split(",") if m.strip()],
    "orders": {"confirm_within_hours": 48, "auto_complete_after_days": 7},
    "home": {
        "banners": [
            {"id": "phones", "title_ar": "موبايلات من عدة متاجر", "subtitle_ar": "قارن الأسعار واختر الأنسب", "category_slug": "phones", "color": "#087F5B"},
            {"id": "kitchen", "title_ar": "كل ما يلزم مطبخك", "subtitle_ar": "أدوات وأجهزة منزلية", "category_slug": "home-kitchen", "color": "#064E3B"},
            {"id": "fashion", "title_ar": "أزياء لكل العائلة", "subtitle_ar": "رجالي، نسائي، أطفال", "category_slug": "fashion", "color": "#10B981"},
        ],
    },
    "uploads": {
        "image_max_kb": 5120,
        "document_max_kb": 10240,
        "image_mimes": ["jpg", "jpeg", "png", "webp"],
        "document_mimes": ["pdf", "jpg", "jpeg", "png"],
    },
}


def cfg(path, default=None):
    """cfg('verification.ttl_minutes') reads MARKET['verification']['ttl_minutes']."""
    node = MARKET
    for part in path.split("."):
        if isinstance(node, dict) and part in node:
            node = node[part]
        else:
            return default
    return node
