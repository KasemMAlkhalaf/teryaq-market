from unittest import mock

from market.models import AuditLog
from market.shared import audit
from market.tests.base import MarketTestCase


class _Resp:
    def __init__(self, status):
        self.status_code = status

    def raise_for_status(self):
        if self.status_code >= 400:
            import requests
            raise requests.HTTPError("boom: internal host meili-7")


class HealthTest(MarketTestCase):
    def test_everything_up(self):
        with mock.patch("requests.get", return_value=_Resp(200)):
            r = self.get("health").ok()
        r.path("data.status", "ok").path("data.service", "teryaq-market-api")
        for name in ("database", "redis", "search", "storage"):
            r.path(f"data.checks.{name}.status", "up")

    def test_a_dependency_down_gives_503_without_leaking_details(self):
        with mock.patch("requests.get", return_value=_Resp(500)):
            r = self.get("health").assert_status(503)
        r.path("data.status", "degraded").path("data.checks.search.status", "down")
        self.assertNotIn("meili-7", r.content.decode())


class AuditLogTest(MarketTestCase):
    def test_entries_are_append_only_even_for_raw_sql(self):
        user = self.user_with_role("customer")
        entry = audit.record("test.action", user, {"x": 1}, user)
        self.assert_db_rejects(lambda: self.sql("update audit_logs set action = 'forged' where id = %s", [entry.id]))
        self.assert_db_rejects(lambda: self.sql("delete from audit_logs where id = %s", [entry.id]))
        self.assertEqual(AuditLog.objects.get(pk=entry.id).action, "test.action")
        with self.assertRaises(RuntimeError):
            entry.action = "forged"
            entry.save()

    def test_secrets_are_redacted_before_writing(self):
        entry = audit.record("test.action", None, {"password": "secret123", "nested": {"token": "abc", "code": "123456", "kept": "ok"}})
        self.assertEqual(entry.properties["password"], "[محذوف]")
        self.assertEqual(entry.properties["nested"]["token"], "[محذوف]")
        self.assertEqual(entry.properties["nested"]["code"], "[محذوف]")
        self.assertEqual(entry.properties["nested"]["kept"], "ok")
        self.assertNotIn("secret123", self.sql("select properties::text from audit_logs")[0][0])

    def test_the_audit_log_is_readable_with_audit_view_and_filterable(self):
        admin = self.user_with_role("admin")
        audit.record("seller.approved", None, {}, admin)
        audit.record("seller.rejected", None, {}, admin)
        audit.record("store.created", None, {}, admin)
        self.get("admin/audit-logs", self.as_user(self.user_with_role("support"))).forbidden()
        self.get("admin/audit-logs?action=seller.", self.as_user(admin)).ok().count(2) \
            .path("data.0.action", "seller.rejected").path("data.0.actor.id", admin.id)
        self.get("admin/audit-logs?action=store.created", self.as_user(admin)).ok().count(1)
