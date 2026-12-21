"""Teryaq Market API (Django). Same API, schema and data as the Laravel version it replaces.

Every value comes from the environment, with names kept from the Laravel .env so the
deployment needs no renaming (APP_KEY, DB_*, REDIS_*, AWS_*, MEILISEARCH_*, MARKET_*...).
"""
import os
import sys
from pathlib import Path

import dj_database_url

BASE_DIR = Path(__file__).resolve().parent.parent
env = os.environ.get
TESTING = "test" in sys.argv


def env_bool(name, default=False):
    return str(env(name, default)).lower() in ("1", "true", "yes", "on")


APP_ENV = env("APP_ENV", "testing" if TESTING else "local")
DEBUG = env_bool("APP_DEBUG", APP_ENV == "local")
# APP_KEY is shared with the Laravel version: it keys the HMACs (codes, ID numbers, API
# secrets) and the encrypted columns, so existing rows stay readable.
APP_KEY = env("APP_KEY") or ("base64:" + "dGVzdC1rZXktdGVzdC1rZXktdGVzdC1rZXktMTIzNDU=" if APP_ENV in ("local", "testing") else "")
if not APP_KEY:
    raise RuntimeError("APP_KEY is required.")
SECRET_KEY = env("DJANGO_SECRET_KEY") or APP_KEY
ALLOWED_HOSTS = [h.strip() for h in env("ALLOWED_HOSTS", "*").split(",") if h.strip()]

# Laravel stored naive timestamps in APP_TIMEZONE (Asia/Damascus on the live server, UTC in
# development). Keep doing exactly that, so old and new rows mean the same thing.
APP_TIMEZONE = env("APP_TIMEZONE", "UTC")
USE_TZ = False
TIME_ZONE = APP_TIMEZONE

INSTALLED_APPS = [
    "django.contrib.contenttypes",
    "corsheaders",
    "rest_framework",
    "market",
]
MIDDLEWARE = [
    "corsheaders.middleware.CorsMiddleware",
    "django.middleware.common.CommonMiddleware",
    "market.shared.middleware.TerminateMiddleware",
]
ROOT_URLCONF = "config.urls"
WSGI_APPLICATION = "config.wsgi.application"
APPEND_SLASH = False

if env("DATABASE_URL"):
    _db = dj_database_url.parse(env("DATABASE_URL"))
else:
    _db = {
        "ENGINE": "django.db.backends.postgresql",
        "HOST": env("DB_HOST", "127.0.0.1"),
        "PORT": env("DB_PORT", "5432"),
        "NAME": env("DB_DATABASE", "teryaq_market"),
        "USER": env("DB_USERNAME", "teryaq_market"),
        "PASSWORD": env("DB_PASSWORD", ""),
    }
_db["TEST"] = {"NAME": _db["NAME"] + "_test" if not _db["NAME"].endswith("_test") else _db["NAME"]}
_db["CONN_MAX_AGE"] = 60
DATABASES = {"default": _db}
DEFAULT_AUTO_FIELD = "django.db.models.BigAutoField"

if env("REDIS_HOST") and not TESTING:
    CACHES = {
        "default": {
            "BACKEND": "django.core.cache.backends.redis.RedisCache",
            "LOCATION": f"redis://{env('REDIS_HOST')}:{env('REDIS_PORT', '6379')}/1",
            "KEY_PREFIX": env("CACHE_PREFIX", "market_"),
        }
    }
else:
    CACHES = {"default": {"BACKEND": "django.core.cache.backends.locmem.LocMemCache"}}

REST_FRAMEWORK = {
    "DEFAULT_AUTHENTICATION_CLASSES": ["market.shared.auth.TokenAuthentication"],
    "DEFAULT_PERMISSION_CLASSES": [],
    "DEFAULT_RENDERER_CLASSES": ["market.shared.responses.JSONRenderer"],
    "DEFAULT_PARSER_CLASSES": [
        "rest_framework.parsers.JSONParser",
        "rest_framework.parsers.FormParser",
        "rest_framework.parsers.MultiPartParser",
    ],
    "EXCEPTION_HANDLER": "market.shared.errors.exception_handler",
    "UNAUTHENTICATED_USER": None,
    "UNAUTHENTICATED_TOKEN": None,
}

CORS_ALLOWED_ORIGINS = [o.strip() for o in env("CORS_ALLOWED_ORIGINS", "http://localhost:3000,http://localhost:3001,http://localhost:3002,http://localhost:8081").split(",") if o.strip()]
CORS_ALLOW_HEADERS = ["accept", "authorization", "content-type", "idempotency-key", "x-requested-with"]
if env("TRUSTED_PROXIES"):
    USE_X_FORWARDED_HOST = True
TRUST_PROXY = bool(env("TRUSTED_PROXIES"))

# Sanctum-compatible tokens: minutes until a token expires (SANCTUM_TOKEN_EXPIRATION).
TOKEN_EXPIRATION_MINUTES = int(env("SANCTUM_TOKEN_EXPIRATION", "43200") or 0)
SMS_DRIVER = env("SMS_DRIVER", "array" if TESTING else "log")
# Files (Laravel's media and private disks): S3-compatible storage (SeaweedFS on the server).
# In tests a local folder stands in (Storage::fake).
S3 = {
    "key": env("AWS_ACCESS_KEY_ID"),
    "secret": env("AWS_SECRET_ACCESS_KEY"),
    "region": env("AWS_DEFAULT_REGION") or "us-east-1",
    "endpoint": env("AWS_ENDPOINT"),
    "url": env("AWS_URL"),
    "path_style": env_bool("AWS_USE_PATH_STYLE_ENDPOINT", True),
    "media_bucket": env("MEDIA_BUCKET", "market-public"),
    "private_bucket": env("PRIVATE_BUCKET", "market-private"),
}
FAKE_STORAGE = env("FAKE_STORAGE") or (str(BASE_DIR / "storage" / "fake") if TESTING else None)

MEILISEARCH = {
    "host": env("MEILISEARCH_HOST", "http://127.0.0.1:7700"),
    "key": env("MEILISEARCH_KEY"),
    "prefix": env("MEILISEARCH_PREFIX", "test_market_" if TESTING else "market_"),
    # Re-index changed products after each request (off in tests unless a test turns it on).
    "sync": env_bool("MEILISEARCH_SYNC", not TESTING),
}

TERYAQ_BANK = {
    "url": env("TERYAQ_BANK_URL", "http://host.docker.internal:8200"),
    "api_key": env("TERYAQ_BANK_API_KEY"),
    "webhook_secret": env("TERYAQ_BANK_WEBHOOK_SECRET"),
    "timeout": int(env("TERYAQ_BANK_TIMEOUT", "8")),
    "payment_ttl_minutes": int(env("TERYAQ_BANK_PAYMENT_TTL", "30")),
}

LOGGING = {
    "version": 1,
    "disable_existing_loggers": False,
    "handlers": {"console": {"class": "logging.StreamHandler"}},
    "root": {"handlers": ["console"], "level": env("LOG_LEVEL", "INFO").upper()},
    # Tests provoke 4xx/5xx on purpose; keep their output readable.
    "loggers": {
        "django.request": {"level": "CRITICAL" if TESTING and not env("TEST_LOGS") else "WARNING"},
        "market": {"level": "CRITICAL" if TESTING and not env("TEST_LOGS") else env("LOG_LEVEL", "INFO").upper()},
    },
}
