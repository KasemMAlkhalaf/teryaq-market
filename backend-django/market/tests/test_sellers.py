import re

from market import sellers
from market.models import AuditLog, Seller, SellerDocument, Store, StoreUser, User, Warehouse
from market.shared.storage import disk
from market.tests.base import MarketTestCase

APPLICATION = {
    "type": "company",
    "legal_name": "شركة الاختبار",
    "commercial_register_no": "CR-12345",
    "contact_phone": "0933 123 456",
    "city": "دمشق",
    "address": "المزة",
}


def actions():
    return list(AuditLog.objects.order_by("id").values_list("action", flat=True))


class SellerOnboardingTest(MarketTestCase):
    def put_app(self, user, **changes):
        return self.call("PUT", "seller/application", {**APPLICATION, **changes}, self.as_user(user))

    def upload(self, user, doc_type, f):
        return self.post("seller/application/documents", {"type": doc_type}, self.as_user(user), files={"file": f})

    def test_an_unconfirmed_phone_cannot_apply(self):
        user = self.user_with_role("customer", phone_verified_at=None)
        self.put_app(user).error(403, "phone_not_verified")

    def test_application_validation_needs_a_register_number_for_companies(self):
        user = self.user_with_role("customer")
        self.put_app(user, commercial_register_no="").assert_status(422) \
            .path("error.details.commercial_register_no.0", "رقم السجل التجاري مطلوب للشركات.")
        self.put_app(user, type="individual", commercial_register_no="").created()

    def test_the_full_onboarding_flow_from_application_to_first_store(self):
        applicant = self.user_with_role("customer")
        admin = self.user_with_role("admin")
        self.get("seller/application", self.as_user(applicant)).ok().path("data", None)
        self.put_app(applicant, legal_name="<b>شركة الاختبار</b>").created().path("data.status", "pending") \
            .path("data.legal_name", "شركة الاختبار").path("data.contact_phone", "+963933123456").path("data.commission_rate_bp", 800)
        seller = Seller.objects.get()
        self.get("seller/stores", self.as_user(applicant)).forbidden()
        self.post(f"admin/sellers/{seller.id}/approve", {}, self.as_user(admin)).error(422, "documents_required")
        up = self.upload(applicant, "commercial_register", self.fake_file("../../سجلي.pdf", "%PDF-1.4\n%fake test pdf\n")) \
            .created().path("data.status", "pending").path("data.original_name", "سجلي.pdf")
        self.assertNotIn("path", up.json("data"))
        self.assertNotIn("disk", up.json("data"))
        document = SellerDocument.objects.get(pk=up.json("data.id"))
        self.assertRegex(document.path, rf"^sellers/{seller.id}/[0-9a-f-]{{36}}\.pdf$")
        self.assertTrue(self.stored("private", document.path))
        self.assertFalse(self.stored("media", document.path))
        self.post(f"admin/sellers/{seller.id}/reject", {"reason": "السجل غير واضح"}, self.as_user(admin)).ok() \
            .path("data.status", "rejected").path("data.rejection_reason", "السجل غير واضح")
        self.put_app(applicant, address="المزة، بناء 5").ok().path("data.status", "pending").path("data.rejection_reason", None)
        self.post(f"admin/sellers/{seller.id}/approve", {"commission_rate_bp": 650}, self.as_user(admin)).ok() \
            .path("data.status", "approved").path("data.commission_rate_bp", 650).path("data.documents.0.status", "accepted")
        self.assertTrue(User.objects.get(pk=applicant.pk).has_role("seller"))
        self.put_app(applicant).error(409, "application_closed")
        self.post("seller/stores", {"name": "متجر الاختبار", "city": "دمشق"}, self.as_user(applicant)).created() \
            .path("data.status", "active").path("data.my_role", "owner")
        self.assertEqual(actions(), ["seller.applied", "seller.document_uploaded", "seller.rejected", "seller.resubmitted",
                                     "seller.approved", "store.created"])

    def test_uploads_are_checked_by_content_not_by_name(self):
        applicant = self.user_with_role("customer")
        self.put_app(applicant).created()
        r = self.upload(applicant, "id_card", self.fake_file("id.pdf", '<?php echo "hi"; ?>')).assert_status(422)
        self.assertIn("file", r.json("error.details"))
        r = self.upload(applicant, "passport", self.fake_image("id.jpg")).assert_status(422)
        self.assertIn("type", r.json("error.details"))
        self.upload(applicant, "id_card", self.fake_image("id.png", pad_kb=11 * 1024)).assert_status(422)
        self.upload(applicant, "id_card", self.fake_image("id.png")).created().path("data.mime_type", "image/png")

    def test_private_documents_are_only_streamed_to_reviewers_and_every_view_is_logged(self):
        applicant = self.user_with_role("customer")
        self.put_app(applicant).created()
        doc_id = self.upload(applicant, "commercial_register", self.fake_file("cr.pdf", "%PDF-1.4\nsecret content\n")).json("data.id")
        seller = Seller.objects.get()
        url = f"admin/sellers/{seller.id}/documents/{doc_id}/file"
        self.get(url, self.as_user(applicant)).forbidden()
        self.get(url, self.as_user(self.user_with_role("support"))).forbidden()
        admin = self.user_with_role("admin")
        r = self.get(url, self.as_user(admin)).ok()
        self.assertEqual(r.content, b"%PDF-1.4\nsecret content\n")
        self.assertIn("no-store", r.headers["Cache-Control"])
        self.assertEqual(r.headers["X-Content-Type-Options"], "nosniff")
        self.assertEqual(r.headers["Content-Disposition"], "attachment; filename=cr.pdf")
        self.assertEqual(AuditLog.objects.get(action="seller.document_viewed").actor_id, admin.id)
        _, other, _ = self.approved_seller(with_store=False)
        self.get(f"admin/sellers/{other.id}/documents/{doc_id}/file", self.as_user(admin)).not_found()

    def test_applicants_manage_only_their_own_documents_while_editable(self):
        applicant = self.user_with_role("customer")
        other = self.user_with_role("customer")
        self.put_app(applicant).created()
        self.put_app(other, legal_name="آخر").created()
        doc_id = self.upload(applicant, "id_card", self.fake_image("id.jpg")).json("data.id")
        path = SellerDocument.objects.get(pk=doc_id).path
        self.delete(f"seller/application/documents/{doc_id}", {}, self.as_user(other)).not_found()
        self.delete(f"seller/application/documents/{doc_id}", {}, self.as_user(applicant)).assert_status(204)
        self.assertFalse(self.stored("private", path))

    def test_review_transitions_are_enforced(self):
        _, seller, _ = self.approved_seller(with_store=False)
        admin = self.as_user(self.user_with_role("admin"))
        self.post(f"admin/sellers/{seller.id}/approve", {}, admin).error(409, "invalid_transition").path("error.details.from", "approved")
        self.post(f"admin/sellers/{seller.id}/reject", {"reason": "لا"}, admin).assert_status(422)
        self.post(f"admin/sellers/{seller.id}/reinstate", {}, admin).assert_status(409)
        self.post(f"admin/sellers/{seller.id}/suspend", {"reason": "شكاوى متكررة"}, admin).ok().path("data.status", "suspended")
        self.post(f"admin/sellers/{seller.id}/reinstate", {}, admin).ok().path("data.status", "approved")
        self.patch(f"admin/sellers/{seller.id}/commission", {"commission_rate_bp": 10001}, admin).assert_status(422)
        self.patch(f"admin/sellers/{seller.id}/commission", {"commission_rate_bp": 500}, admin).ok().path("data.commission_rate_bp", 500)
        self.patch(f"admin/sellers/{seller.id}/commission", {"commission_rate_bp": None}, admin).ok().path("data.commission_rate_bp", 800)
        self.patch(f"admin/sellers/{seller.id}/commission", {}, admin).invalid("commission_rate_bp")

    def test_the_review_queue_is_for_reviewers_only(self):
        applicant = self.user_with_role("customer")
        self.put_app(applicant).created()
        self.approved_seller(with_store=False)
        for role in ("customer", "seller", "support"):
            self.get("admin/sellers", self.as_user(self.user_with_role(role))).forbidden()
        self.get("admin/sellers?status=pending", self.as_user(self.user_with_role("admin"))).ok().count(1) \
            .path("data.0.legal_name", "شركة الاختبار").path("data.0.owner.id", applicant.id)


class StoreManagementTest(MarketTestCase):
    def test_an_approved_seller_creates_a_store_with_a_main_warehouse(self):
        owner, _, _ = self.approved_seller(with_store=False)
        r = self.post("seller/stores", {"name": "متجر الياسمين", "city": "حمص", "phone": "0944 555 666",
                                        "description": "<script>alert(1)</script>عطور وهدايا", "lat": 34.73, "lng": 36.71},
                      self.as_user(owner)).created()
        r.path("data.status", "active").path("data.phone", "+963944555666").path("data.description", "alert(1)عطور وهدايا") \
            .path("data.my_role", "owner").path("data.lat", 34.73).path("data.rating_avg", 0.0)
        self.assertRegex(r.json("data.slug"), r"^[a-z0-9-]+$")
        self.assertTrue(Warehouse.objects.filter(store_id=r.json("data.id")).exists())
        self.post("seller/stores", {"name": "ثاني", "city": "حمص", "lat": 48.85, "lng": 2.35}, self.as_user(owner)).assert_status(422)

    def test_only_approved_sellers_open_stores_and_within_the_limit(self):
        owner, seller, _ = self.approved_seller(with_store=False)
        self.set_cfg("sellers.max_stores", 2)
        self.post("seller/stores", {"name": "أول", "city": "دمشق"}, self.as_user(owner)).created()
        self.post("seller/stores", {"name": "أول", "city": "دمشق"}, self.as_user(owner)).created()
        self.post("seller/stores", {"name": "ثالث", "city": "دمشق"}, self.as_user(owner)).error(422, "store_limit")
        self.assertEqual(Store.objects.values("slug").distinct().count(), 2)
        seller.status = "suspended"
        seller.save()
        self.set_cfg("sellers.max_stores", 5)
        self.post("seller/stores", {"name": "رابع", "city": "دمشق"}, self.as_user(owner)).error(403, "seller_not_approved")

    def test_sellers_cannot_see_or_touch_each_others_stores(self):
        owner_a, _, store_a = self.approved_seller(name="متجر أ")
        _, _, store_b = self.approved_seller(name="متجر ب")
        a = self.as_user(owner_a)
        self.get("seller/stores", a).ok().count(1).path("data.0.id", store_a.id)
        self.get(f"seller/stores/{store_b.id}", a).not_found()
        self.patch(f"seller/stores/{store_b.id}", {"name": "مخترق"}, a).not_found()
        self.get(f"seller/stores/{store_b.id}/members", a).not_found()
        self.post(f"seller/stores/{store_b.id}/members", {"phone": owner_a.phone, "role": "manager"}, a).not_found()
        self.assertEqual(store_b.fresh().name, "متجر ب")

    def test_owners_edit_and_close_their_store_and_staff_suspension_wins(self):
        owner, _, store = self.approved_seller()
        o = self.as_user(owner)
        admin = self.as_user(self.user_with_role("admin"))
        self.patch(f"seller/stores/{store.id}", {"return_policy": "إرجاع خلال 14 يوماً"}, o).ok().path("data.return_policy", "إرجاع خلال 14 يوماً")
        self.post(f"seller/stores/{store.id}/status", {"status": "inactive"}, o).ok().path("data.status", "inactive")
        self.post(f"seller/stores/{store.id}/status", {"status": "inactive"}, o).assert_status(409)
        self.post(f"seller/stores/{store.id}/status", {"status": "suspended"}, o).assert_status(422)
        self.post(f"admin/stores/{store.id}/suspend", {"reason": "منتجات مخالفة"}, admin).ok().path("data.status", "suspended")
        self.patch(f"seller/stores/{store.id}", {"name": "جديد"}, o).error(403, "store_suspended")
        self.post(f"seller/stores/{store.id}/status", {"status": "active"}, o).forbidden()
        self.get(f"seller/stores/{store.id}", o).ok().path("data.suspension_reason", "منتجات مخالفة")
        self.post(f"admin/stores/{store.id}/reinstate", {}, admin).ok().path("data.status", "active")
        self.assertEqual(actions(), ["store.updated", "store.status_changed", "store.suspended", "store.reinstated"])

    def test_customers_only_see_active_stores_of_approved_sellers(self):
        _, seller, store = self.approved_seller()
        self.assertTrue(sellers.visible_stores().filter(pk=store.id).exists())
        seller.status = "suspended"
        seller.save()
        self.assertFalse(sellers.visible_stores().filter(pk=store.id).exists())
        self.assertEqual(store.fresh().status, "active", "the store keeps its own status")

    def test_logo_upload_goes_to_the_public_bucket_and_replaces_the_old_one(self):
        owner, _, store = self.approved_seller()
        h = self.as_user(owner)
        first = self.post(f"seller/stores/{store.id}/logo", {}, h, files={"image": self.fake_image("logo.png", 400, 400)}).ok().json("data.logo_url")
        first_path = store.fresh().logo_path
        self.assertTrue(self.stored("media", first_path))
        self.assertIn(first_path, first)
        self.post(f"seller/stores/{store.id}/logo", {}, h, files={"image": self.fake_image("logo2.webp")}).ok()
        self.assertFalse(self.stored("media", first_path))
        self.post(f"seller/stores/{store.id}/logo", {}, h, files={"image": self.fake_file("logo.pdf", b"\0" * 10240, "application/pdf")}).assert_status(422)

    def test_admins_list_stores_with_the_right_permission(self):
        self.approved_seller(name="متجر أ")
        self.get("admin/stores", self.as_user(self.user_with_role("support"))).forbidden()
        self.get("admin/stores", self.as_user(self.user_with_role("admin")), {"search": "متجر"}).ok().count(1)


class StoreStaffTest(MarketTestCase):
    def test_owner_adds_a_manager_who_adds_staff_with_specific_permissions(self):
        owner, _, store = self.approved_seller()
        manager = self.user_with_role("customer")
        clerk = self.user_with_role("customer")
        self.post(f"seller/stores/{store.id}/members", {"phone": manager.phone, "role": "manager"}, self.as_user(owner)).created().path("data.role", "manager")
        self.assertTrue(User.objects.get(pk=manager.pk).has_role("seller"))
        self.post(f"seller/stores/{store.id}/members", {"phone": "0" + clerk.phone[4:], "role": "staff",
                                                        "permissions": ["orders.process", "orders.process"]}, self.as_user(manager)) \
            .created().path("data.permissions", ["orders.process"])
        self.get(f"seller/stores/{store.id}/members", self.as_user(clerk)).ok().count(3).path("data.0.role", "owner") \
            .path("meta.grantable_permissions.0.value", "products.manage")
        self.assertEqual(actions(), ["store.member_added", "store.member_added"])

    def test_the_role_hierarchy_inside_a_store(self):
        owner, _, store = self.approved_seller()
        manager = self.user_with_role("seller")
        clerk = self.user_with_role("seller")
        outsider = self.user_with_role("customer")
        StoreUser.objects.create(store_id=store.id, user_id=manager.id, role="manager", permissions=[])
        StoreUser.objects.create(store_id=store.id, user_id=clerk.id, role="staff", permissions=["products.manage"])
        m, c, o = self.as_user(manager), self.as_user(clerk), self.as_user(owner)
        base = f"seller/stores/{store.id}"
        self.post(f"{base}/members", {"phone": outsider.phone, "role": "manager"}, m).forbidden()
        self.patch(f"{base}/members/{clerk.id}", {"role": "manager"}, m).forbidden()
        self.post(f"{base}/members", {"phone": outsider.phone, "role": "staff"}, c).forbidden()
        self.patch(base, {"name": "x y"}, c).forbidden()
        self.get(base, c).ok().path("data.my_permissions", ["products.manage"])
        self.delete(f"{base}/members/{owner.id}", {}, m).error(403, "cannot_change_owner")
        self.delete(f"{base}/members/{manager.id}", {}, m).error(422, "cannot_target_self")
        self.post(f"{base}/members", {"phone": outsider.phone, "role": "owner"}, o).assert_status(422)
        self.patch(f"{base}/members/{clerk.id}", {"role": "staff", "permissions": ["inventory.manage"]}, m).ok().path("data.permissions", ["inventory.manage"])
        self.patch(f"{base}/members/{clerk.id}", {"role": "staff", "permissions": ["finance.view"]}, m).assert_status(422)
        self.delete(f"{base}/members/{manager.id}", {}, o).assert_status(204)
        self.assertFalse(User.objects.get(pk=manager.pk).has_role("seller"))
        self.get(base, m).forbidden()

    def test_adding_someone_needs_an_existing_active_account(self):
        owner, _, store = self.approved_seller()
        suspended = self.user_with_role("customer")
        suspended.suspend("test")
        o = self.as_user(owner)
        self.post(f"seller/stores/{store.id}/members", {"phone": "0944000000", "role": "staff"}, o).error(404, "user_not_found")
        self.post(f"seller/stores/{store.id}/members", {"phone": suspended.phone, "role": "staff"}, o).error(422, "user_suspended")
        self.post(f"seller/stores/{store.id}/members", {"phone": owner.phone, "role": "staff"}, o).error(409, "already_member")

    def test_store_role_abilities(self):
        self.assertTrue(sellers.role_can("owner", sellers.VIEW_FINANCE))
        self.assertFalse(sellers.role_can("manager", sellers.VIEW_FINANCE))
        self.assertTrue(sellers.role_can("manager", sellers.MANAGE_STAFF))
        self.assertTrue(sellers.role_can("staff", sellers.VIEW_STORE))
        self.assertFalse(sellers.role_can("staff", sellers.PROCESS_ORDERS))
        self.assertTrue(sellers.role_can("staff", sellers.PROCESS_ORDERS, ["orders.process"]))
        self.assertFalse(sellers.role_can("staff", sellers.MANAGE_STAFF, ["staff.manage"]))
