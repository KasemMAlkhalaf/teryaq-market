import json

from django.test import override_settings

from market import identity, seed
from market.models import AuditLog, Role, User, VerificationCode
from market.shared.clock import travel
from market.tests.base import MarketTestCase

ARABIC = str.maketrans("0123456789", "٠١٢٣٤٥٦٧٨٩")


class AuthTest(MarketTestCase):
    def test_register_normalizes_the_phone_gives_customer_role_and_a_token(self):
        r = self.post("auth/register", {"name": "سارة", "phone": "٠٩٣٣ ١٢٣ ٤٥٦", "password": "secret123"})
        r.created().path("data.user.phone", "+963933123456").path("data.user.roles", ["customer"]).path("data.token_type", "Bearer")
        self.assertNotIn("password", r.json("data.user"))
        self.get("auth/me", {"Authorization": "Bearer " + r.json("data.token")}).ok().path("data.name", "سارة")

    def test_register_errors_use_the_standard_shape(self):
        self.make_user(phone="+963933123456")
        r = self.post("auth/register", {"name": "x", "phone": "0933123456", "password": "short"}).invalid("name", "phone", "password")
        r.path("error.details.phone.0", "هذا الرقم مسجّل مسبقاً.")

    def test_login_gives_one_answer_for_unknown_number_and_wrong_password(self):
        self.make_user(phone="+963933123456", password="secret123")
        wrong = self.post("auth/login", {"phone": "0933123456", "password": "nope12345"})
        unknown = self.post("auth/login", {"phone": "0944000000", "password": "nope12345"})
        wrong.error(401, "invalid_credentials")
        self.assertEqual(wrong.json(), unknown.json())
        r = self.post("auth/login", {"phone": "+963 933 123 456", "password": "secret123"}).ok()
        for k in ("token", "user", "expires_in_minutes"):
            self.assertIn(k, r.json("data"))
        self.assertIn("roles", r.json("data.user"))

    def test_logout_revokes_only_this_token_and_logout_all_revokes_every_token(self):
        user = self.make_user()
        phone = self.as_user(user)
        laptop = self.as_user(user)
        self.post("auth/logout", {}, phone).assert_status(204)
        self.assertEqual(user.tokens().count(), 1)
        self.post("auth/logout-all", {}, laptop).assert_status(204)
        self.assertEqual(user.tokens().count(), 0)

    def test_tokens_expire(self):
        user = self.make_user(password="secret123")
        token = self.post("auth/login", {"phone": user.phone, "password": "secret123"}).json("data.token")
        from django.conf import settings
        travel((settings.TOKEN_EXPIRATION_MINUTES + 1) * 60)
        self.get("auth/me", {"Authorization": f"Bearer {token}"}).error(401, "unauthenticated")

    def test_a_suspended_account_is_locked_out_at_once(self):
        user = self.user_with_role("customer", password="secret123")
        headers = self.as_user(user)
        user.status = User.STATUS_SUSPENDED
        user.save()
        self.get("auth/me", headers).error(403, "account_suspended")
        self.post("auth/login", {"phone": user.phone, "password": "secret123"}).forbidden()
        user.unsuspend()
        self.as_user(user)
        user.suspend("اختبار")
        self.assertEqual(user.tokens().count(), 0)

    def test_login_is_rate_limited_per_phone(self):
        user = self.make_user(password="secret123")
        for _ in range(5):
            self.post("auth/login", {"phone": user.phone, "password": "wrong1234"})
        self.post("auth/login", {"phone": user.phone, "password": "secret123"}).error(429, "too_many_requests")


class PasswordTest(MarketTestCase):
    def test_forgot_password_answers_the_same_for_unknown_numbers(self):
        self.make_user(phone="+963933123456")
        known = self.post("auth/password/forgot", {"phone": "0933123456"}).assert_status(202)
        unknown = self.post("auth/password/forgot", {"phone": "0944000000"}).assert_status(202)
        self.assertEqual(known.json("data"), unknown.json("data"))
        self.assertEqual(len(self.sms().messages), 1, "only the real account gets an SMS")
        self.assertEqual(self.sms().messages[0]["to"], "+963933123456")
        self.post("auth/password/forgot", {"phone": "0933123456"}).assert_status(202).path("data", unknown.json("data"))

    def test_reset_sets_the_password_and_signs_out_every_device(self):
        user = self.make_user(phone="+963933123456", password="oldpass123", phone_verified_at=None)
        old = self.as_user(user)
        self.post("auth/password/forgot", {"phone": "0933123456"}).assert_status(202)
        code = self.sms().last_code_for("+963933123456")
        reset = self.post("auth/password/reset", {"phone": "0933 123 456", "code": code, "password": "newpass123"}).ok()
        self.assertIn("token", reset.json("data"))
        self.assertIn("user", reset.json("data"))
        self.get("auth/me", old).unauthorized()
        self.get("auth/me", {"Authorization": "Bearer " + reset.json("data.token")}).ok()
        self.post("auth/login", {"phone": "0933123456", "password": "oldpass123"}).assert_status(401)
        self.post("auth/login", {"phone": "0933123456", "password": "newpass123"}).ok()
        self.assertIsNotNone(user.fresh().phone_verified_at)
        entry = AuditLog.objects.get(action="auth.password_reset")
        self.assertNotIn("newpass123", json.dumps(entry.properties))
        self.post("auth/password/reset", {"phone": "0933123456", "code": code, "password": "another123"}).error(422, "code_invalid")

    def test_a_code_only_works_for_its_own_purpose(self):
        user = self.make_user(phone="+963933123456", phone_verified_at=None)
        code = identity.send_code(user.phone, "phone_verification")
        self.post("auth/password/reset", {"phone": "0933123456", "code": code, "password": "newpass123"}).error(422, "code_invalid")

    def test_reset_for_an_unknown_number_looks_like_a_wrong_code(self):
        self.post("auth/password/reset", {"phone": "0944000000", "code": "123456", "password": "newpass123"}).error(422, "code_invalid")

    def test_change_password_checks_the_current_one_and_keeps_only_this_device(self):
        user = self.make_user(password="oldpass123")
        other = self.as_user(user)
        headers = self.as_user(user)
        self.post("auth/password/change", {"current_password": "wrong12345", "password": "newpass123"}, headers) \
            .assert_status(422).path("error.details.current_password.0", "كلمة المرور الحالية غير صحيحة.")
        self.post("auth/password/change", {"current_password": "oldpass123", "password": "oldpass123"}, headers).invalid("password")
        self.post("auth/password/change", {"current_password": "oldpass123", "password": "newpass123"}, headers).ok()
        self.get("auth/me", headers).ok()
        self.get("auth/me", other).unauthorized()
        self.assertTrue(AuditLog.objects.filter(action="auth.password_changed").exists())

    def test_profile_update_changes_only_safe_fields(self):
        user = self.make_user(name="قديم")
        self.patch("auth/me", {"name": "  اسم جديد ", "email": "New@Example.com", "locale": "en",
                               "phone": "+963944111222", "status": "suspended"}, self.as_user(user)) \
            .ok().path("data.name", "اسم جديد").path("data.email", "new@example.com").path("data.locale", "en").path("data.phone", user.phone)
        self.assertTrue(user.fresh().is_active())


class PhoneVerificationTest(MarketTestCase):
    def test_a_code_is_sent_through_the_sms_adapter_and_confirms_the_number(self):
        user = self.make_user(phone_verified_at=None)
        headers = self.as_user(user)
        sent = self.post("auth/phone/send-code", {}, headers).ok()
        code = self.sms().last_code_for(user.phone)
        self.assertIsNotNone(code)
        self.assertIn("ترياق ماركت", self.sms().messages[0]["message"])
        sent.path("meta.dev_code", code)
        row = VerificationCode.objects.first()
        self.assertNotEqual(row.code_hash, code)
        self.assertEqual(len(row.code_hash), 64)
        self.post("auth/phone/verify", {"code": code.translate(ARABIC)}, headers).ok().path("data.phone_verified", True)
        self.assertIsNotNone(user.fresh().phone_verified_at)
        self.assertTrue(AuditLog.objects.filter(action="auth.phone_verified", subject_id=user.id).exists())
        self.post("auth/phone/send-code", {}, headers).error(409, "phone_already_verified")

    def test_wrong_guesses_are_counted_and_lock_the_code(self):
        user = self.make_user(phone_verified_at=None)
        headers = self.as_user(user)
        self.post("auth/phone/send-code", {}, headers).ok()
        code = self.sms().last_code_for(user.phone)
        wrong = "111111" if code == "000000" else "000000"
        for _ in range(4):
            self.post("auth/phone/verify", {"code": wrong}, headers).error(422, "code_invalid")
        self.assertEqual(VerificationCode.objects.first().attempts, 4, "failed requests still count")
        self.post("auth/phone/verify", {"code": wrong}, headers).error(429, "code_locked")
        self.post("auth/phone/verify", {"code": code}, headers).error(429, "code_locked")
        self.assertIsNone(user.fresh().phone_verified_at)

    def test_codes_expire_and_resending_has_a_cooldown(self):
        user = self.make_user(phone_verified_at=None)
        headers = self.as_user(user)
        self.post("auth/phone/send-code", {}, headers).ok()
        r = self.post("auth/phone/send-code", {}, headers).error(429, "code_cooldown")
        self.assertIn("retry_after", r.json("error.details"))
        old = self.sms().last_code_for(user.phone)
        travel(11 * 60)
        self.post("auth/phone/verify", {"code": old}, headers).error(422, "code_invalid")
        self.post("auth/phone/send-code", {}, headers).ok()
        first = self.sms().last_code_for(user.phone)
        travel(11 * 60 + 61)
        self.post("auth/phone/send-code", {}, headers).ok()
        second = self.sms().last_code_for(user.phone)
        if first != second:
            self.post("auth/phone/verify", {"code": first}, headers).assert_status(422)
        self.post("auth/phone/verify", {"code": second}, headers).ok()

    @override_settings(APP_ENV="production")
    def test_codes_are_never_returned_outside_local_development(self):
        user = self.make_user(phone_verified_at=None)
        r = self.post("auth/phone/send-code", {}, self.as_user(user)).ok()
        self.assertNotIn("meta", r.json())

    def test_sending_a_code_needs_a_signed_in_user(self):
        self.post("auth/phone/send-code").unauthorized()
        self.assertEqual(self.sms().messages, [])


class RbacTest(MarketTestCase):
    def test_admin_endpoints_need_a_token(self):
        self.get("admin/roles").error(401, "unauthenticated")

    def test_permissions_are_enforced_on_the_server(self):
        for role in ("customer", "seller"):
            self.get("admin/roles", self.as_user(self.user_with_role(role))).error(403, "forbidden")
        for role in ("support", "admin", "super_admin"):
            r = self.get("admin/roles", self.as_user(self.user_with_role(role))).ok()
            self.assertIn("seller", [x["name"] for x in r.json("data")])

    def test_role_permissions_follow_the_catalogue(self):
        admin = self.user_with_role("admin")
        support = self.user_with_role("support")
        sup = self.user_with_role("super_admin")
        self.assertTrue(admin.has_permission(identity.SELLERS_REVIEW))
        self.assertFalse(admin.has_permission(identity.SETTINGS_MANAGE))
        self.assertFalse(support.has_permission(identity.SELLERS_REVIEW))
        self.assertTrue(sup.has_permission(identity.SETTINGS_MANAGE))
        self.assertTrue(sup.has_permission("anything.at.all"))

    def test_the_permission_seeder_is_idempotent(self):
        def snapshot():
            return {r.name: sorted(r.permissionrole_set.values_list("permission__name", flat=True)) for r in Role.objects.all()}
        before = snapshot()
        seed.essentials()
        self.assertEqual(before, snapshot())
        self.assertEqual(Role.objects.count(), len(identity.ROLES))


class AdminUsersTest(MarketTestCase):
    def test_staff_can_search_users_by_any_phone_format(self):
        support = self.user_with_role("support")
        self.user_with_role("customer", name="سارة", phone="+963933123456")
        self.user_with_role("customer", name="خالد")
        self.get("admin/users?search=0933123456", self.as_user(support)).ok().count(1).path("data.0.name", "سارة").path("meta.total", 1)
        self.get("admin/users", self.as_user(support), {"search": "خالد", "role": "customer"}).ok().count(1)
        target = User.objects.get(name="سارة")
        self.post(f"admin/users/{target.id}/suspend", {"reason": "اختبار"}, self.as_user(support)).forbidden()

    def test_an_admin_suspends_a_customer_who_is_signed_out_everywhere(self):
        admin = self.user_with_role("admin")
        customer = self.user_with_role("customer")
        token = self.as_user(customer)
        self.post(f"admin/users/{customer.id}/suspend", {"reason": "احتيال مشتبه"}, self.as_user(admin)).ok().path("data.status", "suspended")
        self.get("auth/me", token).unauthorized()
        entry = AuditLog.objects.get(action="user.suspended")
        self.assertEqual(entry.actor_id, admin.id)
        self.assertEqual(entry.subject_id, customer.id)
        self.assertEqual(entry.properties["reason"], "احتيال مشتبه")
        self.post(f"admin/users/{customer.id}/unsuspend", {}, self.as_user(admin)).ok().path("data.status", "active")

    def test_staff_only_act_on_people_below_them_and_never_on_themselves(self):
        admin = self.user_with_role("admin")
        other = self.user_with_role("admin")
        sup = self.user_with_role("super_admin")
        self.post(f"admin/users/{other.id}/suspend", {"reason": "خلاف"}, self.as_user(admin)).forbidden()
        self.post(f"admin/users/{sup.id}/suspend", {"reason": "خلاف"}, self.as_user(admin)).forbidden()
        self.post(f"admin/users/{admin.id}/suspend", {"reason": "خطأ"}, self.as_user(admin)).error(422, "cannot_target_self")
        self.post(f"admin/users/{other.id}/suspend", {"reason": "قرار الإدارة"}, self.as_user(sup)).ok()

    def test_role_grants_follow_rank_and_system_roles_stay_automatic(self):
        admin = self.user_with_role("admin")
        sup = self.user_with_role("super_admin")
        user = self.user_with_role("customer")
        self.post(f"admin/users/{user.id}/roles", {"role": "support"}, self.as_user(admin)).ok().path("data.roles", ["customer", "support"])
        self.post(f"admin/users/{user.id}/roles", {"role": "admin"}, self.as_user(admin)).forbidden()
        self.post(f"admin/users/{user.id}/roles", {"role": "seller"}, self.as_user(sup)).error(422, "role_not_assignable")
        self.post(f"admin/users/{user.id}/roles", {"role": "admin"}, self.as_user(sup)).ok()
        self.delete(f"admin/users/{user.id}/roles/support", {}, self.as_user(admin)).forbidden()
        self.delete(f"admin/users/{user.id}/roles/admin", {}, self.as_user(sup)).ok()
        self.assertEqual(list(AuditLog.objects.order_by("id").values_list("action", flat=True)),
                         ["user.role_granted", "user.role_granted", "user.role_revoked"])
