"""Identity: registration, sign-in, phone codes, passwords, address book, staff administration
(was Modules/Identity)."""
import re
import secrets
from datetime import timedelta

from django.conf import settings
from django.db import transaction
from django.db.models import Q

from .conf import cfg
from .models import AuditLog, PersonalAccessToken, Role, RoleUser, User, UserAddress, VerificationCode
from .shared import audit, crypto, phone, sms
from .shared.audit import client_ip
from .shared.auth import issue_token
from .shared.clock import iso, now, parse_date
from .shared.errors import DomainError, Forbidden, NotFound, ValidationFailed
from .shared.http import endpoint, get_or_404, inputs, int_id, route
from .shared.request_context import current_request
from .shared.responses import Page, created, no_content, ok, paginated
from .shared.validation import PASSWORD, PASSWORD_MESSAGES, validate

# ---------------------------------------------------------------- permissions (Identity\Permissions)

USERS_VIEW = "users.view"
USERS_MANAGE = "users.manage"
SELLERS_REVIEW = "sellers.review"
STORES_MANAGE = "stores.manage"
CATALOG_MANAGE = "catalog.manage"
PRODUCTS_MODERATE = "products.moderate"
ORDERS_VIEW_ALL = "orders.view_all"
ORDERS_MANAGE = "orders.manage"
FINANCE_VIEW = "finance.view"
SETTINGS_MANAGE = "settings.manage"
AUDIT_VIEW = "audit.view"
SUPPORT_HANDLE = "support.handle"
PROMOTIONS_MANAGE = "promotions.manage"
SELLER_PORTAL = "seller.portal"

PERMISSIONS = {
    USERS_VIEW: "عرض المستخدمين",
    USERS_MANAGE: "إدارة المستخدمين وإيقافهم",
    SELLERS_REVIEW: "مراجعة طلبات البائعين وقبولها",
    STORES_MANAGE: "إدارة المتاجر",
    CATALOG_MANAGE: "إدارة الأقسام والعلامات التجارية",
    PRODUCTS_MODERATE: "مراجعة المنتجات والتقييمات",
    ORDERS_VIEW_ALL: "عرض كل الطلبات",
    ORDERS_MANAGE: "التدخل بالطلبات والاسترجاع",
    FINANCE_VIEW: "التقارير المالية والعمولات",
    SETTINGS_MANAGE: "إعدادات المنصة",
    AUDIT_VIEW: "سجل العمليات",
    SUPPORT_HANDLE: "تذاكر الدعم",
    PROMOTIONS_MANAGE: "أكواد الخصم والعروض",
    SELLER_PORTAL: "الدخول للوحة البائع",
}

ROLES = ["customer", "seller", "support", "admin", "super_admin"]
ROLE_PERMISSIONS = {
    "customer": [],
    "seller": [SELLER_PORTAL],
    "support": [USERS_VIEW, ORDERS_VIEW_ALL, SUPPORT_HANDLE],
    "admin": [p for p in PERMISSIONS if p not in (SELLER_PORTAL, SETTINGS_MANAGE)],
    "super_admin": [],
}
ROLE_LABELS = {
    "customer": ("زبون", "Customer"),
    "seller": ("بائع", "Seller"),
    "support": ("دعم فني", "Support"),
    "admin": ("مدير", "Administrator"),
    "super_admin": ("مدير عام", "Super administrator"),
}

CODE_MESSAGES = {
    "phone_verification": "رمز تأكيد رقمك في ترياق ماركت: {code}\nصالح {minutes} دقائق. لا تشاركه مع أحد.",
    "password_reset": "رمز استعادة كلمة المرور في ترياق ماركت: {code}\nصالح {minutes} دقائق. إذا لم تطلبه فتجاهل الرسالة.",
}

CODE_INVALID = ("code_invalid", "الرمز غير صحيح أو انتهت صلاحيته.", 422)
PHONE_PATTERN = r"regex:/^\+9639\d{8}$/"


# ---------------------------------------------------------------- verification codes

def exposes_codes():
    """Return SMS codes in responses (meta.dev_code) only where no real SMS is sent."""
    return settings.APP_ENV in ("local", "testing", "demo") and not sms.sender().delivers_to_phones


def _code_hash(phone_number, purpose, code):
    return crypto.hmac(f"{phone_number}|{purpose}|{code}")


def send_code(phone_number, purpose):
    c = cfg("verification")
    t = now()
    recent = list(VerificationCode.objects.filter(phone=phone_number, purpose=purpose, created_at__gt=t - timedelta(hours=1))
                  .order_by("-created_at").values_list("created_at", flat=True))
    if recent:
        wait = c["resend_seconds"] - int((t - recent[0]).total_seconds())
        if wait > 0:
            raise DomainError("code_cooldown", f"انتظر {wait} ثانية قبل طلب رمز جديد.", 429, {"retry_after": wait})
    if len(recent) >= c["max_per_hour"]:
        raise DomainError("code_limit", "طلبت رموزاً كثيرة. حاول بعد ساعة.", 429)
    code = f"{secrets.randbelow(1_000_000):06d}"
    with transaction.atomic():
        VerificationCode.objects.filter(phone=phone_number, purpose=purpose, consumed_at__isnull=True, expires_at__gt=t).update(expires_at=t)
        VerificationCode.objects.create(
            phone=phone_number, purpose=purpose, code_hash=_code_hash(phone_number, purpose, code),
            expires_at=t + timedelta(minutes=c["ttl_minutes"]), ip_address=client_ip(current_request()),
        )
    sms.sender().send(phone_number, CODE_MESSAGES[purpose].format(code=code, minutes=c["ttl_minutes"]))
    return code


def verify_code(phone_number, purpose, code):
    max_attempts = cfg("verification.max_attempts")
    with transaction.atomic():
        row = (VerificationCode.objects.select_for_update()
               .filter(phone=phone_number, purpose=purpose, consumed_at__isnull=True, expires_at__gt=now())
               .order_by("-id").first())
        if row is None:
            result = "invalid"
        elif row.attempts >= max_attempts:
            result = "locked"
        elif not crypto.equals(row.code_hash, _code_hash(phone_number, purpose, code)):
            row.attempts += 1
            row.save(update_fields=["attempts"])
            result = "locked" if row.attempts >= max_attempts else "invalid"
        else:
            row.consumed_at = now()
            row.save(update_fields=["consumed_at"])
            result = "ok"
    if result == "locked":
        raise DomainError("code_locked", "تجاوزت عدد المحاولات. اطلب رمزاً جديداً.", 429)
    if result != "ok":
        raise DomainError(*CODE_INVALID)


# ---------------------------------------------------------------- auth service

_DUMMY_HASH = None


def register(data):
    with transaction.atomic():
        user = User(name=data["name"], phone=data["phone"], email=data.get("email"), locale=data.get("locale") or "ar",
                    status=User.STATUS_ACTIVE)
        user.set_password(data["password"])
        user.save()
        user.assign_role("customer")
        return user


def attempt(phone_number, password):
    global _DUMMY_HASH
    user = User.objects.filter(phone=phone_number).first()
    if _DUMMY_HASH is None:
        _DUMMY_HASH = crypto.hash_password("teryaq-market-timing-guard")
    valid = crypto.check_password(password, user.password if user else _DUMMY_HASH)
    if user is None or not valid:
        raise DomainError("invalid_credentials", "رقم الهاتف أو كلمة المرور غير صحيحة.", 401)
    if not user.is_active():
        raise DomainError("account_suspended", "حسابك موقوف. تواصل مع الدعم.", 403)
    user.last_login_at = now()
    user.save(update_fields=["last_login_at"])
    return user


def session(request, user):
    minutes = settings.TOKEN_EXPIRATION_MINUTES
    return {
        "user": present_user(user),
        "token": issue_token(user, (request.META.get("HTTP_USER_AGENT", "") or "")[:100] or "app"),
        "token_type": "Bearer",
        "expires_in_minutes": minutes or None,
    }


# ---------------------------------------------------------------- account service

def _already_verified():
    return DomainError("phone_already_verified", "رقمك مؤكَّد مسبقاً.", 409)


def send_phone_code(user):
    if user.phone_verified_at is not None:
        raise _already_verified()
    return send_code(user.phone, "phone_verification")


def verify_phone(user, code):
    if user.phone_verified_at is not None:
        raise _already_verified()
    verify_code(user.phone, "phone_verification", code)
    user.phone_verified_at = now()
    user.save(update_fields=["phone_verified_at"])
    audit.record("auth.phone_verified", user, actor=user)


def forgot_password(phone_number):
    user = User.objects.filter(phone=phone_number).first()
    if user is None or not user.is_active():
        return None
    try:
        return send_code(phone_number, "password_reset")
    except DomainError as e:
        if e.code in ("code_cooldown", "code_limit"):
            return None
        raise


def reset_password(phone_number, code, password):
    user = User.objects.filter(phone=phone_number).first()
    if user is None or not user.is_active():
        raise DomainError(*CODE_INVALID)
    verify_code(phone_number, "password_reset", code)
    with transaction.atomic():
        user.set_password(password)
        if user.phone_verified_at is None:
            user.phone_verified_at = now()
        user.save(update_fields=["password", "phone_verified_at"])
        user.tokens().delete()
        audit.record("auth.password_reset", user, actor=user)
    return user


def change_password(user, current, new, keep_token_id):
    if not crypto.check_password(current, user.password):
        raise ValidationFailed.one("current_password", "كلمة المرور الحالية غير صحيحة.")
    with transaction.atomic():
        user.set_password(new)
        user.save(update_fields=["password"])
        tokens = user.tokens()
        if keep_token_id:
            tokens = tokens.exclude(pk=keep_token_id)
        tokens.delete()
        audit.record("auth.password_changed", user, actor=user)


# ---------------------------------------------------------------- staff administration (UserAdminService)

ASSIGNABLE = ["support", "admin", "super_admin"]


def rank(user):
    if user.has_role("super_admin"):
        return 3
    if user.has_role("admin"):
        return 2
    if user.has_role("support"):
        return 1
    return 0


def role_rank(role):
    return {"super_admin": 3, "admin": 2, "support": 1}.get(role, 0)


def _assert_can_manage(actor, target):
    if actor.id == target.id:
        raise DomainError("cannot_target_self", "لا يمكنك تنفيذ هذا الإجراء على حسابك.", 422)
    if not actor.has_role("super_admin") and rank(actor) <= rank(target):
        raise Forbidden()


def _assert_can_assign(actor, target, role):
    if role not in ASSIGNABLE:
        raise DomainError("role_not_assignable", "هذا الدور يُمنح تلقائياً ولا يُعدَّل يدوياً.", 422)
    _assert_can_manage(actor, target)
    if not actor.has_role("super_admin") and rank(actor) <= role_rank(role):
        raise Forbidden()


def suspend_user(actor, target, reason):
    _assert_can_manage(actor, target)
    if not target.is_active():
        raise DomainError("already_suspended", "الحساب موقوف مسبقاً.", 409)
    with transaction.atomic():
        target.suspend(reason)
        audit.record("user.suspended", target, {"reason": reason}, actor)
    return target


def unsuspend_user(actor, target):
    _assert_can_manage(actor, target)
    if target.is_active():
        raise DomainError("not_suspended", "الحساب غير موقوف.", 409)
    with transaction.atomic():
        target.unsuspend()
        audit.record("user.unsuspended", target, {}, actor)
    return target


def grant_role(actor, target, role):
    _assert_can_assign(actor, target, role)
    if target.has_role(role):
        raise DomainError("role_already_granted", "لدى المستخدم هذا الدور مسبقاً.", 409)
    with transaction.atomic():
        target.assign_role(role)
        audit.record("user.role_granted", target, {"role": role}, actor)
    return target


def revoke_role(actor, target, role):
    _assert_can_assign(actor, target, role)
    if not target.has_role(role):
        raise DomainError("role_not_granted", "ليس لدى المستخدم هذا الدور.", 409)
    with transaction.atomic():
        target.remove_role(role)
        audit.record("user.role_revoked", target, {"role": role}, actor)
    return target


# ---------------------------------------------------------------- presenters

def present_user(user, with_roles=True):
    data = {
        "id": user.id,
        "name": user.name,
        "phone": user.phone,
        "phone_verified": user.phone_verified_at is not None,
        "email": user.email,
        "locale": user.locale,
    }
    if with_roles:
        data["roles"] = list(user.role_names())
    data["created_at"] = iso(user.created_at)
    return data


def present_admin_user(user):
    return {
        **present_user(user),
        "status": user.status,
        "suspended_at": iso(user.suspended_at),
        "suspension_reason": user.suspension_reason,
        "last_login_at": iso(user.last_login_at),
    }


# ---------------------------------------------------------------- input helpers

CODE_DIGITS = {"code.digits": "الرمز من 6 أرقام."}
PHONE_REGEX = {"phone.regex": "رقم الموبايل السوري غير صحيح (مثال: 0912345678)."}


def _digits(request, *fields):
    data = inputs(request)
    for f in fields:
        if f in data:
            data[f] = phone.western_digits(str(data[f] if data[f] is not None else "").strip())


def _normalize_phone(request):
    data = inputs(request)
    data["phone"] = phone.normalize(data.get("phone")) or data.get("phone")


def _unique_phone(value, data):
    return "هذا الرقم مسجّل مسبقاً." if User.objects.filter(phone=value).exists() else None


def _unique_email(ignore_id=None):
    def check(value, data):
        qs = User.objects.filter(email=value)
        if ignore_id:
            qs = qs.exclude(pk=ignore_id)
        return "هذا البريد مسجّل مسبقاً." if qs.exists() else None
    return check


def _code_sent(message, code, status=200):
    meta = {"dev_code": code} if code is not None and exposes_codes() else None
    return ok({"message": message}, meta, status)


# ---------------------------------------------------------------- views: auth

@endpoint("POST", auth=False, throttle="auth")
def register_view(request):
    data = inputs(request)
    _normalize_phone(request)
    data["email"] = str(data["email"]).strip().lower() if data.get("email") else None
    data["name"] = str(data.get("name") or "").strip()
    clean = validate(data, {
        "name": "required|string|min:2|max:100",
        "phone": ["required", "string", PHONE_PATTERN, _unique_phone],
        "email": ["nullable", "email", "max:255", _unique_email()],
        "password": PASSWORD,
        "locale": "nullable|in:ar,en",
    }, {**PHONE_REGEX, **PASSWORD_MESSAGES})
    user = register(clean)
    return created(session(request, user))


@endpoint("POST", auth=False, throttle="auth")
def login_view(request):
    _normalize_phone(request)
    data = validate(inputs(request), {"phone": "required|string|max:30", "password": "required|string|max:72"})
    user = attempt(data["phone"], data["password"])
    return ok(session(request, user))


@endpoint("POST", auth=False, throttle="auth")
def forgot_password_view(request):
    _normalize_phone(request)
    data = validate(inputs(request), {"phone": ["required", "string", PHONE_PATTERN]}, PHONE_REGEX)
    code = forgot_password(data["phone"])
    return _code_sent("إذا كان الرقم مسجّلاً فسيصله رمز لاستعادة كلمة المرور.", code, 202)


@endpoint("POST", auth=False, throttle="auth")
def reset_password_view(request):
    _normalize_phone(request)
    _digits(request, "code")
    data = validate(inputs(request), {
        "phone": ["required", "string", PHONE_PATTERN],
        "code": "required|string|digits:6",
        "password": PASSWORD,
    }, {**PHONE_REGEX, **CODE_DIGITS, **PASSWORD_MESSAGES})
    user = reset_password(data["phone"], data["code"], data["password"])
    return ok(session(request, user))


@endpoint("GET")
def me_view(request):
    return ok(present_user(request.user))


@endpoint("PATCH")
def update_profile_view(request):
    user = request.user
    data = inputs(request)
    if "code" in data:
        data["code"] = phone.western_digits(str(data["code"] or "").strip())
    if "name" in data:
        data["name"] = str(data["name"] if data["name"] is not None else "").strip()
    if "email" in data:
        data["email"] = str(data["email"]).strip().lower() if data["email"] else None
    clean = validate(data, {
        "name": "sometimes|string|min:2|max:100",
        "email": ["sometimes", "nullable", "email", "max:255", _unique_email(user.id)],
        "locale": "sometimes|in:ar,en",
    })
    for field, value in clean.items():
        if field == "email" and value != user.email:
            user.email_verified_at = None
        setattr(user, field, value)
    user.save()
    return ok(present_user(user))


@endpoint("POST")
def logout_view(request):
    if request.user.current_token is not None:
        PersonalAccessToken.objects.filter(pk=request.user.current_token.pk).delete()
    return no_content()


@endpoint("POST")
def logout_all_view(request):
    request.user.tokens().delete()
    return no_content()


@endpoint("POST")
def change_password_view(request):
    data = validate(inputs(request), {
        "current_password": "required|string|max:72",
        "password": PASSWORD + "|different:current_password",
    }, {**PASSWORD_MESSAGES, "password.different": "اختر كلمة مرور مختلفة عن الحالية."})
    token = request.user.current_token
    change_password(request.user, data["current_password"], data["password"], token.pk if token else None)
    return ok({"message": "تم تغيير كلمة المرور، وسُجّل خروجك من باقي الأجهزة."})


@endpoint("POST", throttle="otp_send")
def send_phone_code_view(request):
    code = send_phone_code(request.user)
    return _code_sent("أرسلنا رمز التأكيد إلى رقمك.", code)


@endpoint("POST", throttle="otp_verify")
def verify_phone_view(request):
    _digits(request, "code")
    data = validate(inputs(request), {"code": "required|string|digits:6"}, CODE_DIGITS)
    verify_phone(request.user, data["code"])
    return ok(present_user(request.user))


# ---------------------------------------------------------------- views: address book

MAX_ADDRESSES = 10
ADDRESS_FIELDS = ["label", "recipient_name", "phone", "city", "area", "street", "building", "details", "lat", "lng"]
_TAG = re.compile(r"<[^>]*>?")


def _strip_tags(value):
    return _TAG.sub("", value)


def address_snapshot(a):
    """What an order stores: the address as it was when ordering."""
    return {
        "label": a.label,
        "recipient_name": a.recipient_name,
        "phone": a.phone,
        "city": a.city,
        "area": a.area,
        "street": a.street,
        "building": a.building,
        "details": a.details,
        "lat": float(a.lat) if a.lat is not None else None,
        "lng": float(a.lng) if a.lng is not None else None,
    }


def address_one_line(a):
    return "، ".join(p for p in (a.city, a.area, a.street, a.building) if p)


def present_address(a):
    return {"id": a.id, **address_snapshot(a), "is_default": bool(a.is_default), "one_line": address_one_line(a)}


def _address_input(request, create):
    data = inputs(request)
    if data.get("phone") not in (None, ""):
        data["phone"] = phone.normalize(str(data["phone"])) or data["phone"]
    for k in ("label", "recipient_name", "city", "area", "street", "building", "details"):
        if k in data and data[k] not in (None, ""):
            data[k] = _strip_tags(str(data[k])).strip()
    req = "required" if create else "sometimes"
    return validate(data, {
        "label": "sometimes|nullable|string|max:40",
        "recipient_name": f"{req}|string|min:2|max:100",
        "phone": [req, "string", PHONE_PATTERN],
        "city": f"{req}|string|max:100",
        "area": f"{req}|string|max:120",
        "street": "sometimes|nullable|string|max:200",
        "building": "sometimes|nullable|string|max:120",
        "details": "sometimes|nullable|string|max:300",
        "lat": "sometimes|nullable|numeric|between:32.0,37.5|required_with:lng",
        "lng": "sometimes|nullable|numeric|between:35.5,42.5|required_with:lat",
        "is_default": "sometimes|boolean",
    }, {**PHONE_REGEX, "lat.between": "الموقع يجب أن يكون داخل سوريا."})


def _truthy(v):
    return v in (True, 1, "1", "true")


@endpoint("GET")
def addresses_index_view(request):
    rows = UserAddress.objects.filter(user_id=request.user.id).order_by("-is_default", "-id")
    return ok([present_address(a) for a in rows])


@endpoint("POST")
def addresses_store_view(request):
    data = _address_input(request, True)
    user = request.user
    if UserAddress.objects.filter(user_id=user.id).count() >= MAX_ADDRESSES:
        raise DomainError("too_many_addresses", f"الحد الأقصى {MAX_ADDRESSES} عناوين.", 422)
    with transaction.atomic():
        address = UserAddress(user_id=user.id, is_default=False, **{k: v for k, v in data.items() if k in ADDRESS_FIELDS})
        first = not UserAddress.objects.filter(user_id=user.id).exists()
        if _truthy(data.get("is_default")) or first:
            UserAddress.objects.filter(user_id=user.id).update(is_default=False)
            address.is_default = True
        address.save()
    return created(present_address(UserAddress.objects.get(pk=address.pk)))


def _own_address(request, address):
    a = get_or_404(UserAddress, pk=int_id(address))
    if a.user_id != request.user.id:
        raise NotFound()
    return a


@endpoint("PATCH")
def addresses_update_view(request, address):
    a = _own_address(request, address)
    data = _address_input(request, False)
    with transaction.atomic():
        for k, v in data.items():
            if k in ADDRESS_FIELDS:
                setattr(a, k, v)
        if _truthy(data.get("is_default")) and not a.is_default:
            UserAddress.objects.filter(user_id=a.user_id).update(is_default=False)
            a.is_default = True
        a.save()
    return ok(present_address(UserAddress.objects.get(pk=a.pk)))


@endpoint("DELETE")
def addresses_destroy_view(request, address):
    a = _own_address(request, address)
    with transaction.atomic():
        was_default = a.is_default
        a.delete()
        if was_default:
            nxt = UserAddress.objects.filter(user_id=a.user_id).order_by("-id").first()
            if nxt is not None:
                nxt.is_default = True
                nxt.save()
    return no_content()


addresses_view = route(GET=addresses_index_view, POST=addresses_store_view)
address_view = route(PATCH=addresses_update_view, DELETE=addresses_destroy_view)


# ---------------------------------------------------------------- views: staff

@endpoint("GET", permission=USERS_VIEW)
def roles_view(request):
    out = []
    for role in Role.objects.order_by("id"):
        perms = list(role.permissionrole_set.select_related("permission").order_by("permission_id").values_list("permission__name", flat=True))
        out.append({"name": role.name, "label_ar": role.label_ar, "label_en": role.label_en, "permissions": perms})
    return ok(out)


@endpoint("GET", permission=USERS_VIEW)
def users_index_view(request):
    f = validate(inputs(request), {
        "search": "nullable|string|max:100",
        "role": "nullable|in:" + ",".join(ROLES),
        "status": "nullable|in:active,suspended",
        "per_page": "nullable|integer|min:1|max:100",
    })
    qs = User.objects.all()
    if f.get("search"):
        s = f["search"]
        q = Q(name__icontains=s) | Q(email__icontains=s)
        p = phone.normalize(s)
        if p:
            q |= Q(phone=p)
        qs = qs.filter(q)
    if f.get("role"):
        qs = qs.filter(id__in=RoleUser.objects.filter(role__name=f["role"]).values("user_id"))
    if f.get("status"):
        qs = qs.filter(status=f["status"])
    page = Page(qs.order_by("-id"), request, f.get("per_page") or 25)
    return paginated(page, present_admin_user)


def _target(user_id):
    return get_or_404(User, pk=int_id(user_id))


@endpoint("GET", permission=USERS_VIEW)
def user_show_view(request, user):
    return ok(present_admin_user(_target(user)))


@endpoint("POST", permission=USERS_MANAGE)
def user_suspend_view(request, user):
    target = _target(user)
    data = validate(inputs(request), {"reason": "required|string|min:3|max:500"})
    return ok(present_admin_user(suspend_user(request.user, target, data["reason"])))


@endpoint("POST", permission=USERS_MANAGE)
def user_unsuspend_view(request, user):
    return ok(present_admin_user(unsuspend_user(request.user, _target(user))))


@endpoint("POST", permission=USERS_MANAGE)
def user_grant_role_view(request, user):
    target = _target(user)
    data = validate(inputs(request), {"role": "required|in:" + ",".join(ROLES)})
    return ok(present_admin_user(grant_role(request.user, target, data["role"])))


@endpoint("DELETE", permission=USERS_MANAGE)
def user_revoke_role_view(request, user, role):
    target = _target(user)
    if role not in ROLES:
        raise NotFound()
    return ok(present_admin_user(revoke_role(request.user, target, role)))


def present_audit(log):
    actor = log.actor
    return {
        "id": log.id,
        "action": log.action,
        "actor": {"id": actor.id, "name": actor.name, "phone": actor.phone} if actor else None,
        "subject_type": log.subject_type,
        "subject_id": log.subject_id,
        "properties": log.properties if log.properties is not None else {},
        "ip_address": log.ip_address,
        "user_agent": log.user_agent,
        "created_at": iso(log.created_at),
    }


@endpoint("GET", permission=AUDIT_VIEW)
def audit_logs_view(request):
    f = validate(inputs(request), {
        "action": "nullable|string|max:80",
        "actor_id": "nullable|integer",
        "subject_type": "nullable|string|max:60",
        "subject_id": "nullable|integer",
        "from": "nullable|date",
        "to": "nullable|date",
        "per_page": "nullable|integer|min:1|max:100",
    })
    qs = AuditLog.objects.select_related("actor")
    if f.get("action"):
        a = f["action"]
        qs = qs.filter(action__startswith=a) if a.endswith(".") else qs.filter(action=a)
    if f.get("actor_id"):
        qs = qs.filter(actor_id=int(f["actor_id"]))
    if f.get("subject_type"):
        qs = qs.filter(subject_type=f["subject_type"])
    if f.get("subject_id"):
        qs = qs.filter(subject_id=int(f["subject_id"]))
    if f.get("from"):
        qs = qs.filter(created_at__gte=parse_date(f["from"]))
    if f.get("to"):
        qs = qs.filter(created_at__lte=parse_date(f["to"]))
    page = Page(qs.order_by("-id"), request, f.get("per_page") or 50)
    return paginated(page, present_audit)
