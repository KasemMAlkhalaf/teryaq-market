"""The Laravel suite's TestCase, in Django: seeded roles, users, tokens, JSON calls.

Tests run on a *_test database (Django creates and drops it). Files go to a local folder
(Storage::fake) that is wiped before each test.
"""
import json
import random
import shutil
from pathlib import Path

from django.conf import settings
from django.core.cache import cache
from django.db import DatabaseError, connection, transaction
from django.test import TestCase
from rest_framework.test import APIClient

from market import conf, seed
from market.models import Seller, Store, StoreUser, User
from market.shared import crypto, sms
from market.shared.auth import issue_token
from market.shared.clock import now, travel_back

_PASSWORD_HASH = None


class Resp:
    """A response with Laravel-style assertions."""

    def __init__(self, test, r):
        self.t, self.r = test, r
        self.status = r.status_code
        self.content = b"".join(r.streaming_content) if getattr(r, "streaming", False) else r.content
        self.headers = r

    def json(self, path=None):
        data = json.loads(self.content.decode() or "null")
        if path is None:
            return data
        for part in path.split("."):
            if data is None:
                return None
            data = data[int(part)] if isinstance(data, list) else data.get(part)
        return data

    def assert_status(self, status):
        self.t.assertEqual(self.status, status, self.content.decode(errors="replace")[:800])
        return self

    def ok(self):
        return self.assert_status(200)

    def created(self):
        return self.assert_status(201)

    def forbidden(self):
        return self.assert_status(403)

    def unauthorized(self):
        return self.assert_status(401)

    def not_found(self):
        return self.assert_status(404)

    def path(self, path, value):
        self.t.assertEqual(self.json(path), value, self.content.decode()[:800])
        return self

    def count(self, n, path="data"):
        self.t.assertEqual(len(self.json(path)), n, self.content.decode()[:800])
        return self

    def error(self, status, code):
        self.assert_status(status)
        return self.path("error.code", code)

    def invalid(self, *fields):
        self.assert_status(422)
        self.t.assertEqual(self.json("error.code"), "validation_failed", self.content.decode()[:800])
        for f in fields:
            self.t.assertIn(f, self.json("error.details"), self.content.decode()[:800])
        return self


class MarketTestCase(TestCase):
    @classmethod
    def setUpTestData(cls):
        seed.essentials()

    def setUp(self):
        cache.clear()
        travel_back()
        sms.sender().messages.clear()
        shutil.rmtree(Path(settings.FAKE_STORAGE), ignore_errors=True)

    def tearDown(self):
        travel_back()

    def set_cfg(self, path, value):
        """Laravel's config([...]) for one test."""
        *parents, last = path.split(".")
        node = conf.MARKET
        for part in parents:
            node = node[part]
        missing = object()
        old = node.get(last, missing)
        node[last] = value
        self.addCleanup(lambda: node.pop(last) if old is missing else node.__setitem__(last, old))

    # ---------------------------------------------------------------- users

    def make_user(self, **attrs):
        global _PASSWORD_HASH
        if _PASSWORD_HASH is None:
            _PASSWORD_HASH = crypto.hash_password("password")
        while True:
            phone = "+963999" + f"{random.randint(0, 999_999):06d}"
            if not User.objects.filter(phone=phone).exists():
                break
        password = attrs.pop("password", None)
        values = dict(name="مستخدم اختبار", phone=phone, phone_verified_at=now(), email=None,
                      password=_PASSWORD_HASH, status="active", locale="ar")
        values.update(attrs)
        u = User(**values)
        if password is not None:
            u.set_password(password)
        u.save()
        return u

    def user_with_role(self, role, **attrs):
        u = self.make_user(**attrs)
        u.assign_role(role)
        return u

    def as_user(self, user):
        return {"Authorization": "Bearer " + issue_token(user, "test")}

    def sms(self):
        return sms.sender()

    def approved_seller(self, with_store=True, name="متجر الاختبار"):
        """An approved seller business, its owner (seller role) and, unless told otherwise, an active store."""
        owner = self.user_with_role("seller")
        seller = Seller.objects.create(owner_id=owner.id, type="individual", legal_name="بائع اختبار",
                                       contact_phone=owner.phone, city="دمشق", address="عنوان اختبار", status="approved")
        store = None
        if with_store:
            store = Store.objects.create(seller_id=seller.id, name=name, slug=f"test-{seller.id}", city="دمشق", status="active")
            StoreUser.objects.create(store_id=store.id, user_id=owner.id, role="owner")
        return owner, seller, store

    # ---------------------------------------------------------------- files (UploadedFile::fake())

    @staticmethod
    def fake_image(name, width=10, height=10, pad_kb=0):
        import io

        from django.core.files.uploadedfile import SimpleUploadedFile
        from PIL import Image

        ext = name.rsplit(".", 1)[-1].lower()
        fmt = {"jpg": "JPEG", "jpeg": "JPEG", "png": "PNG", "webp": "WEBP", "gif": "GIF"}[ext]
        buf = io.BytesIO()
        Image.new("RGB", (width, height), (8, 127, 91)).save(buf, fmt)
        content = buf.getvalue() + b"\0" * (pad_kb * 1024)
        return SimpleUploadedFile(name, content, content_type={"JPEG": "image/jpeg", "PNG": "image/png", "WEBP": "image/webp", "GIF": "image/gif"}[fmt])

    @staticmethod
    def fake_file(name, content, content_type="application/octet-stream"):
        from django.core.files.uploadedfile import SimpleUploadedFile

        return SimpleUploadedFile(name, content.encode() if isinstance(content, str) else content, content_type=content_type)

    def stored(self, disk_name, path):
        from market.shared.storage import disk
        return disk(disk_name).exists(path)

    def assert_db_rejects(self, fn):
        try:
            with transaction.atomic():
                fn()
        except (DatabaseError, RuntimeError):
            return
        self.fail("The database accepted a write it should have refused.")

    def sql(self, query, params=None):
        with connection.cursor() as c:
            c.execute(query, params or [])
            if c.description is None:
                return None
            return c.fetchall()

    # ---------------------------------------------------------------- requests

    def call(self, method, url, data=None, headers=None, files=None):
        client = APIClient()
        extra = {"HTTP_" + k.upper().replace("-", "_"): v for k, v in (headers or {}).items()}
        url = "/api/v1/" + url.lstrip("/")
        fn = getattr(client, method.lower())
        if method.upper() == "GET":
            r = fn(url, data or {}, **extra)
        elif files is not None:
            r = fn(url, {**(data or {}), **files}, format="multipart", **extra)
        else:
            r = fn(url, json.dumps(data if data is not None else {}), content_type="application/json", **extra)
        return Resp(self, r)

    def get(self, url, headers=None, data=None):
        return self.call("GET", url, data, headers)

    def post(self, url, data=None, headers=None, files=None):
        return self.call("POST", url, data, headers, files)

    def patch(self, url, data=None, headers=None):
        return self.call("PATCH", url, data, headers)

    def delete(self, url, data=None, headers=None):
        return self.call("DELETE", url, data, headers)
