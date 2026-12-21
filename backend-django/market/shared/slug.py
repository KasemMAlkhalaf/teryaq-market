"""Laravel's Str::slug (language "en", voku/portable-ascii transliteration) and Slug::unique.

Arabic is transliterated: "هاتف نوفا" -> "hatf-nofa". The character table in data/ascii.json was
exported from the Laravel app, so slugs come out exactly as they did there.
"""
import json
import re
import secrets
import string
from functools import lru_cache
from pathlib import Path


@lru_cache(maxsize=1)
def _table():
    raw = json.loads((Path(__file__).resolve().parent.parent / "data" / "ascii.json").read_text(encoding="utf-8"))
    return {int(k): v for k, v in raw.items()}


def ascii(value):
    t = _table()
    return "".join(t.get(ord(ch), ch) for ch in value)


def slug(title, separator="-"):
    title = ascii(title or "")
    flip = "_" if separator == "-" else "-"
    title = re.sub("[" + re.escape(flip) + "]+", separator, title)
    title = title.replace("@", separator + "at" + separator)
    title = re.sub(r"[^" + re.escape(separator) + r"\w\s]+|_", "", title.lower()) if separator != "_" else \
        re.sub(r"[^_\w\s]+", "", title.lower())
    title = re.sub("[" + re.escape(separator) + r"\s]+", separator, title)
    return title.strip(separator)


def random_lower(n):
    alphabet = string.ascii_letters + string.digits
    return "".join(secrets.choice(alphabet) for _ in range(n)).lower()


def unique(source, model, fallback="item", max_len=80):
    """A slug not used yet by [model] (soft-deleted rows count as used)."""
    base = slug(source)[:max_len] or fallback
    manager = getattr(model, "all_objects", model.objects)
    s = base
    while manager.filter(slug=s).exists():
        s = base + "-" + random_lower(5)
    return s
