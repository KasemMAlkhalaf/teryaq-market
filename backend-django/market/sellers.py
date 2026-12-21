"""Sellers: applying to sell, review by staff, stores and their staff (was Modules/Sellers)."""
import re
import uuid
from urllib.parse import quote

from django.db import transaction
from django.db.models import Case, IntegerField, Q, Value, When
from django.http import StreamingHttpResponse

from .conf import cfg
from .identity import PHONE_PATTERN, PHONE_REGEX, SELLER_PORTAL, SELLERS_REVIEW, STORES_MANAGE, _strip_tags
from .models import Seller, SellerDocument, Store, StoreUser, User, Warehouse
from .shared import audit, images, phone, sniff
from .shared.clock import iso, now
from .shared.errors import DomainError, Forbidden, NotFound, ValidationFailed
from .shared.http import endpoint, files, get_or_404, inputs, int_id, route
from .shared.responses import Page, created, no_content, ok, paginated
from .shared.slug import ascii as to_ascii, random_lower, slug as make_slug
from .shared.storage import disk
from .shared.validation import validate

# ---------------------------------------------------------------- enums

SELLER_STATUS = {"pending": "قيد المراجعة", "approved": "مقبول", "rejected": "مرفوض", "suspended": "موقوف"}
SELLER_MOVES = {"pending": ["approved", "rejected"], "rejected": ["pending"], "approved": ["suspended"], "suspended": ["approved"]}
SELLER_TYPE = {"individual": "فرد", "company": "شركة"}
DOCUMENT_TYPE = {"commercial_register": "السجل التجاري", "id_card": "الهوية الشخصية", "tax_certificate": "شهادة ضريبية", "other": "وثيقة أخرى"}
DOCUMENT_STATUS = {"pending": "قيد المراجعة", "accepted": "مقبولة", "rejected": "مرفوضة"}
STORE_STATUS = {"inactive": "غير مفعّل", "active": "فعّال", "suspended": "موقوف"}
STORE_ROLES = {"owner": "المالك", "manager": "مدير", "staff": "موظف"}

VIEW_STORE = "store.view"
EDIT_STORE = "store.edit"
MANAGE_STAFF = "staff.manage"
MANAGE_PRODUCTS = "products.manage"
MANAGE_INVENTORY = "inventory.manage"
PROCESS_ORDERS = "orders.process"
VIEW_REPORTS = "reports.view"
VIEW_FINANCE = "finance.view"
ABILITY_LABELS = {
    VIEW_STORE: "عرض المتجر",
    EDIT_STORE: "تعديل بيانات المتجر",
    MANAGE_STAFF: "إدارة الموظفين",
    MANAGE_PRODUCTS: "إدارة المنتجات",
    MANAGE_INVENTORY: "إدارة المخزون",
    PROCESS_ORDERS: "تجهيز الطلبات",
    VIEW_REPORTS: "عرض التقارير",
    VIEW_FINANCE: "الأمور المالية والتسويات",
}
GRANTABLE = [MANAGE_PRODUCTS, MANAGE_INVENTORY, PROCESS_ORDERS, VIEW_REPORTS]


def can_become(current, nxt):
    return nxt in SELLER_MOVES.get(current, [])


def store_status_seller_can_become(current, nxt):
    return {"inactive": nxt == "active", "active": nxt == "inactive"}.get(current, False)


def role_can(role, ability, granted=()):
    """StoreRole::can: owner everything, manager all but finance, staff view + granted abilities."""
    if role == "owner":
        return True
    if role == "manager":
        return ability != VIEW_FINANCE
    return ability == VIEW_STORE or (ability in GRANTABLE and ability in list(granted or []))


def commission_rate_bp(seller):
    return seller.commission_rate_bp if seller.commission_rate_bp is not None else int(cfg("default_commission_bp"))


def is_editable(seller):
    return seller.status in ("pending", "rejected")


# ---------------------------------------------------------------- store access

def membership_of(store, user):
    m = StoreUser.objects.filter(store_id=store.id, user_id=user.id).first()
    if m is None:
        return None
    return {"role": m.role, "permissions": list(m.permissions or [])}


def authorize(user, store, ability):
    """Someone who doesn't work in the store gets 404, so store ids can't be probed."""
    m = membership_of(store, user)
    if m is None:
        raise NotFound()
    if not role_can(m["role"], ability, m["permissions"]):
        raise Forbidden()
    return m


def assert_writable(store):
    seller = Seller.all_objects.get(pk=store.seller_id)
    if seller.status != "approved":
        raise DomainError("seller_not_approved", "حساب البائع غير مفعّل حالياً، لا يمكن تعديل المتجر.", 403)
    if store.status == "suspended":
        raise DomainError("store_suspended", "المتجر موقوف من إدارة ترياق ماركت.", 403)


def visible_stores():
    """What customers may see: an active store of an approved seller."""
    return Store.objects.filter(status="active", seller__status="approved", seller__deleted_at__isnull=True)


def is_visible(store):
    seller = Seller.objects.filter(pk=store.seller_id).first()
    return store.status == "active" and seller is not None and seller.status == "approved"


# ---------------------------------------------------------------- presenters

def present_document(d):
    return {
        "id": d.id,
        "type": d.type,
        "type_label": DOCUMENT_TYPE[d.type],
        "original_name": d.original_name,
        "mime_type": d.mime_type,
        "size_bytes": d.size_bytes,
        "status": d.status,
        "status_label": DOCUMENT_STATUS[d.status],
        "review_note": d.review_note,
        "reviewed_at": iso(d.reviewed_at),
        "created_at": iso(d.created_at),
    }


def _f(v):
    return float(v) if v is not None else None


def present_store(store, membership=None):
    data = {
        "id": store.id,
        "seller_id": store.seller_id,
        "name": store.name,
        "slug": store.slug,
        "description": store.description,
        "phone": store.phone,
        "city": store.city,
        "address": store.address,
        "lat": _f(store.lat),
        "lng": _f(store.lng),
        "return_policy": store.return_policy,
        "status": store.status,
        "status_label": STORE_STATUS[store.status],
        "suspension_reason": store.suspension_reason,
        "logo_url": images.url(store.logo_path),
        "banner_url": images.url(store.banner_path),
        "rating_avg": float(store.rating_avg),
        "rating_count": store.rating_count,
        "created_at": iso(store.created_at),
    }
    if membership is not None:
        data["my_role"] = membership.role
        data["my_role_label"] = STORE_ROLES[membership.role]
        data["my_permissions"] = list(membership.permissions or [])
    return data


def present_seller(s, owner=False, documents=False, stores=False):
    data = {
        "id": s.id,
        "type": s.type,
        "type_label": SELLER_TYPE[s.type],
        "legal_name": s.legal_name,
        "commercial_register_no": s.commercial_register_no,
        "tax_number": s.tax_number,
        "contact_phone": s.contact_phone,
        "contact_email": s.contact_email,
        "city": s.city,
        "address": s.address,
        "status": s.status,
        "status_label": SELLER_STATUS[s.status],
        "rejection_reason": s.rejection_reason,
        "suspension_reason": s.suspension_reason,
        "commission_rate_bp": commission_rate_bp(s),
        "reviewed_at": iso(s.reviewed_at),
        "created_at": iso(s.created_at),
    }
    if owner:
        o = User.objects.get(pk=s.owner_id)
        data["owner"] = {"id": o.id, "name": o.name, "phone": o.phone, "status": o.status}
    if documents:
        data["documents"] = [present_document(d) for d in SellerDocument.objects.filter(seller_id=s.id).order_by("id")]
    if stores:
        data["stores"] = [present_store(st) for st in Store.objects.filter(seller_id=s.id).order_by("id")]
    return data


def present_member(m):
    u = m.user
    return {
        "user_id": u.id,
        "name": u.name,
        "phone": u.phone,
        "role": m.role,
        "role_label": STORE_ROLES[m.role],
        "permissions": list(m.permissions or []),
        "added_at": iso(m.created_at),
    }


# ---------------------------------------------------------------- input helpers

def _text(data, *keys, always=False):
    """trim(strip_tags()) for the fields that were sent and filled; '' becomes null."""
    for k in keys:
        if k in data or always:
            v = data.get(k)
            data[k] = _strip_tags(str(v)).strip() if isinstance(v, str) and v.strip() != "" else (None if always or v in (None, "") else v)


def _upload_rule(field, types, max_kb, messages, image=False):
    """Laravel's File::types(...)->max(...) (and File::image()): judged by the file's content."""
    allowed = {"jpg": "image/jpeg", "jpeg": "image/jpeg", "png": "image/png", "webp": "image/webp", "pdf": "application/pdf"}
    mimes = {allowed[t] for t in types}

    def check(value, data):
        if not (hasattr(value, "read") and hasattr(value, "size")):
            return f"The {field} field must be a file."
        mime = sniff.of_upload(value)
        if image and mime not in sniff.IMAGES:
            return messages.get(f"{field}.image") or f"The {field} field must be an image."
        if mime not in mimes:
            return messages[f"{field}.mimes"]
        if value.size / 1024 > max_kb:
            return messages[f"{field}.max"]
        return None

    return check


def _with_files(request):
    data = inputs(request)
    for k, v in files(request).items():
        data[k] = v
    return data


def _seller_of(user):
    return Seller.objects.filter(owner_id=user.id).first()


# ---------------------------------------------------------------- onboarding (SellerOnboardingService)

SELLER_FIELDS = ["type", "legal_name", "commercial_register_no", "tax_number", "contact_phone", "contact_email", "city", "address"]
# Column order of the sellers table: Laravel lists changed fields in this order.
SELLER_COLUMNS = ["owner_id", "type", "legal_name", "commercial_register_no", "tax_number", "contact_phone", "contact_email", "city", "address"]


def submit_application(user, data):
    with transaction.atomic():
        seller = Seller.objects.select_for_update().filter(owner_id=user.id).first()
        if seller is None:
            seller = Seller(owner_id=user.id, status="pending", **{k: data.get(k) for k in SELLER_FIELDS})
            seller.save()
            audit.record("seller.applied", seller, {"legal_name": seller.legal_name}, user)
            return seller
        if not is_editable(seller):
            raise DomainError("application_closed", f"طلبك {SELLER_STATUS[seller.status]}، ولا يمكن تعديله.", 409)
        changed = [k for k in SELLER_COLUMNS if k in data and data[k] != getattr(seller, k)]
        for k in changed:
            setattr(seller, k, data[k])
        if seller.status == "rejected":
            seller.status = "pending"
            seller.rejection_reason = None
            seller.reviewed_by = None
            seller.reviewed_at = None
            seller.save()
            audit.record("seller.resubmitted", seller, {"changed": changed}, user)
        elif changed:
            seller.save()
            audit.record("seller.application_updated", seller, {"changed": changed}, user)
        return seller


def _assert_editable(seller):
    if not is_editable(seller):
        raise DomainError("application_closed", f"طلبك {SELLER_STATUS[seller.status]}، ولا يمكن تعديل وثائقه.", 409)


def _safe_name(name, extension):
    base = name.replace("\\", "/").rsplit("/", 1)[-1]
    if "." in base:
        base = base.rsplit(".", 1)[0]
    base = re.sub(r'[\x00-\x1F\x7F<>:"/\\|?*]+', "", base).strip()
    base = (base or "document")[:120]
    return f"{base}.{extension}"


def add_document(user, seller, upload, doc_type):
    _assert_editable(seller)
    if SellerDocument.objects.filter(seller_id=seller.id).count() >= int(cfg("sellers.max_documents")):
        raise DomainError("too_many_documents", "وصلت للحد الأقصى من الوثائق. احذف وثيقة قبل رفع غيرها.", 422)
    mime = sniff.of_upload(upload)
    if mime not in sniff.DOCUMENTS:
        raise ValidationFailed.one("file", "الملف يجب أن يكون PDF أو صورة (JPG أو PNG).")
    extension = sniff.DOCUMENTS[mime]
    path = f"sellers/{seller.id}/{uuid.uuid4()}.{extension}"
    disk("private").put(path, upload)
    try:
        document = SellerDocument.objects.create(
            seller_id=seller.id, type=doc_type, disk="private", path=path,
            original_name=_safe_name(upload.name or "", extension), mime_type=mime, size_bytes=upload.size, status="pending",
        )
    except Exception:
        disk("private").delete(path)
        raise
    audit.record("seller.document_uploaded", document, {"seller_id": seller.id, "type": doc_type}, user)
    return document


def remove_document(user, seller, document):
    if document.seller_id != seller.id:
        raise NotFound()
    _assert_editable(seller)
    if document.status == "accepted":
        raise DomainError("document_accepted", "لا يمكن حذف وثيقة تمت الموافقة عليها.", 409)
    with transaction.atomic():
        doc_id = document.id
        document.delete()
        document.id = doc_id
        audit.record("seller.document_removed", document, {"seller_id": seller.id, "type": document.type}, user)
    disk(document.disk).delete(document.path)


# ---------------------------------------------------------------- review (SellerReviewService)

def _invalid(frm, to):
    return DomainError("invalid_transition", f"لا يمكن نقل الطلب من «{SELLER_STATUS[frm]}» إلى «{SELLER_STATUS[to]}».", 409,
                       {"from": frm, "to": to})


def _lock(seller):
    return Seller.objects.select_for_update().get(pk=seller.id)


def _transition(seller, to):
    if not can_become(seller.status, to):
        raise _invalid(seller.status, to)
    return seller.status


def approve(admin, seller, commission_bp=None):
    with transaction.atomic():
        seller = _lock(seller)
        frm = _transition(seller, "approved")
        if not SellerDocument.objects.filter(seller_id=seller.id).exclude(status="rejected").exists():
            raise DomainError("documents_required", "لا يمكن القبول بدون وثيقة تحقق واحدة على الأقل.", 422)
        owner = User.objects.get(pk=seller.owner_id)
        if not owner.is_active():
            raise DomainError("owner_suspended", "حساب صاحب الطلب موقوف.", 422)
        t = now()
        seller.status = "approved"
        seller.reviewed_by = admin.id
        seller.reviewed_at = t
        seller.rejection_reason = None
        if commission_bp is not None:
            seller.commission_rate_bp = commission_bp
        seller.save()
        SellerDocument.objects.filter(seller_id=seller.id, status="pending").update(status="accepted", reviewed_by=admin.id, reviewed_at=t, updated_at=t)
        owner.assign_role("seller")
        audit.record("seller.approved", seller, {"from": frm, "commission_rate_bp": commission_rate_bp(seller)}, admin)
        return seller


def reject(admin, seller, reason):
    with transaction.atomic():
        seller = _lock(seller)
        _transition(seller, "rejected")
        seller.status = "rejected"
        seller.rejection_reason = reason
        seller.reviewed_by = admin.id
        seller.reviewed_at = now()
        seller.save()
        audit.record("seller.rejected", seller, {"reason": reason}, admin)
        return seller


def suspend_seller(admin, seller, reason):
    with transaction.atomic():
        seller = _lock(seller)
        _transition(seller, "suspended")
        seller.status = "suspended"
        seller.suspension_reason = reason
        seller.save()
        audit.record("seller.suspended", seller, {"reason": reason}, admin)
        return seller


def reinstate_seller(admin, seller):
    with transaction.atomic():
        seller = _lock(seller)
        if seller.status != "suspended":
            raise _invalid(seller.status, "approved")
        seller.status = "approved"
        seller.suspension_reason = None
        seller.save()
        audit.record("seller.reinstated", seller, {}, admin)
        return seller


def set_commission(admin, seller, bp):
    frm = seller.commission_rate_bp
    seller.commission_rate_bp = bp
    seller.save()
    audit.record("seller.commission_changed", seller, {"from_bp": frm, "to_bp": bp}, admin)
    return seller


def review_document(admin, seller, document, status, note):
    if document.seller_id != seller.id:
        raise NotFound()
    document.status = status
    document.review_note = note
    document.reviewed_by = admin.id
    document.reviewed_at = now()
    document.save()
    audit.record("seller.document_reviewed", document, {"seller_id": seller.id, "status": status, "note": note}, admin)
    return document


def _disposition(name):
    """Symfony's HeaderUtils::makeDisposition('attachment', name, ascii fallback)."""
    fallback = to_ascii(name).replace("%", "").replace("/", "").replace("\\", "")

    def q(s):
        return s if re.fullmatch(r"[a-z0-9!#$%&'*.^_`|~-]+", s, re.I) else '"' + s.replace("\\", "\\\\").replace('"', '\\"') + '"'

    out = f"attachment; filename={q(fallback)}"
    if fallback != name:
        out += "; filename*=utf-8''" + quote(name, safe="")
    return out


def download(admin, seller, document):
    if document.seller_id != seller.id:
        raise NotFound()
    audit.record("seller.document_viewed", document, {"seller_id": seller.id}, admin)
    stream = disk(document.disk).read_stream(document.path)

    def chunks():
        if stream is None:
            return
        try:
            while True:
                part = stream.read(64 * 1024)
                if not part:
                    break
                yield part
        finally:
            stream.close()

    resp = StreamingHttpResponse(chunks(), content_type=document.mime_type)
    resp["Content-Disposition"] = _disposition(document.original_name)
    resp["Cache-Control"] = "private, no-store"
    resp["X-Content-Type-Options"] = "nosniff"
    resp["Content-Security-Policy"] = "default-src 'none'; sandbox"
    return resp


# ---------------------------------------------------------------- stores (StoreService)

STORE_FIELDS = ["name", "description", "phone", "city", "address", "lat", "lng", "return_policy"]
STORE_COLUMNS = ["name", "description", "phone", "city", "address", "lat", "lng", "return_policy"]  # table order


def _unique_store_slug(name):
    base = make_slug(name)[:60] or "store"
    s = base
    while Store.all_objects.filter(slug=s).exists():
        s = base + "-" + random_lower(5)
    return s


def create_store(user, data):
    with transaction.atomic():
        seller = Seller.objects.select_for_update().filter(owner_id=user.id).first()
        if seller is None or seller.status != "approved":
            raise DomainError("seller_not_approved", "يجب أن يُقبل طلبك كبائع قبل إنشاء متجر.", 403)
        mx = int(cfg("sellers.max_stores"))
        if Store.objects.filter(seller_id=seller.id).count() >= mx:
            raise DomainError("store_limit", f"الحد الأقصى {mx} متاجر لكل بائع.", 422)
        store = Store(seller_id=seller.id, status="active", slug=_unique_store_slug(data["name"]),
                      **{k: data[k] for k in STORE_FIELDS if k in data})
        store.save()
        StoreUser.objects.create(store_id=store.id, user_id=user.id, role="owner")
        Warehouse.objects.create(store_id=store.id, code=f"ST{store.id}-MAIN", name="المستودع الرئيسي", city=store.city, address=store.address)
        audit.record("store.created", store, {"seller_id": seller.id, "name": store.name}, user)
        return store


def _same(old, new):
    if old is None or new is None:
        return old is None and new is None
    try:
        from decimal import Decimal
        if isinstance(old, Decimal) or isinstance(new, (int, float)) and not isinstance(new, bool):
            return float(old) == float(new)
    except (TypeError, ValueError):
        pass
    return old == new


def update_store(user, store, data):
    authorize(user, store, EDIT_STORE)
    assert_writable(store)
    changed = [k for k in STORE_COLUMNS if k in data and not _same(getattr(store, k), data[k])]
    if changed:
        for k in changed:
            setattr(store, k, data[k])
        store.save()
        audit.record("store.updated", store, {"changed": changed}, user)
    return store


def set_store_status(user, store, nxt):
    authorize(user, store, EDIT_STORE)
    assert_writable(store)
    if not store_status_seller_can_become(store.status, nxt):
        raise DomainError("invalid_transition", f"حالة المتجر هي «{STORE_STATUS[store.status]}» مسبقاً.", 409)
    frm = store.status
    store.status = nxt
    store.save()
    audit.record("store.status_changed", store, {"from": frm, "to": nxt}, user)
    return store


def set_store_image(user, store, kind, upload):
    authorize(user, store, EDIT_STORE)
    assert_writable(store)
    column = f"{kind}_path"
    old = getattr(store, column)
    mime = sniff.of_upload(upload)
    if mime not in sniff.IMAGES:
        raise ValidationFailed.one("image", "الصورة يجب أن تكون JPG أو PNG أو WEBP.")
    path = f"stores/{store.id}/{kind}-{uuid.uuid4()}.{sniff.IMAGES[mime]}"
    disk("media").put(path, upload, public=True)
    setattr(store, column, path)
    store.save()
    if old:
        disk("media").delete(old)
    audit.record(f"store.{kind}_updated", store, {}, user)
    return store


def suspend_store(admin, store, reason):
    if store.status == "suspended":
        raise DomainError("already_suspended", "المتجر موقوف مسبقاً.", 409)
    frm = store.status
    store.status = "suspended"
    store.suspension_reason = reason
    store.save()
    audit.record("store.suspended", store, {"from": frm, "reason": reason}, admin)
    return store


def reinstate_store(admin, store):
    if store.status != "suspended":
        raise DomainError("not_suspended", "المتجر غير موقوف.", 409)
    store.status = "active"
    store.suspension_reason = None
    store.save()
    audit.record("store.reinstated", store, {}, admin)
    return store


# ---------------------------------------------------------------- staff (StoreStaffService)

def _assert_may_assign(actor_role, role):
    if role == "owner":
        raise DomainError("invalid_role", "لا يمكن إضافة مالك ثانٍ للمتجر.", 422)
    if role == "manager" and actor_role != "owner":
        raise Forbidden()


def _unique(items):
    out = []
    for i in items:
        if i not in out:
            out.append(i)
    return out


def add_member(actor, store, phone_number, role, permissions):
    m = authorize(actor, store, MANAGE_STAFF)
    assert_writable(store)
    _assert_may_assign(m["role"], role)
    target = User.objects.filter(phone=phone_number).first()
    if target is None:
        raise DomainError("user_not_found", "لا يوجد حساب بهذا الرقم. اطلب من الشخص التسجيل في ترياق ماركت أولاً.", 404)
    if not target.is_active():
        raise DomainError("user_suspended", "هذا الحساب موقوف.", 422)
    if membership_of(store, target) is not None:
        raise DomainError("already_member", "هذا الشخص يعمل في المتجر مسبقاً.", 409)
    permissions = _unique(permissions) if role == "staff" else []
    with transaction.atomic():
        StoreUser.objects.create(store_id=store.id, user_id=target.id, role=role, permissions=permissions)
        target.assign_role("seller")
        audit.record("store.member_added", store, {"user_id": target.id, "role": role, "permissions": permissions}, actor)
    return target


def _target_membership(actor, store, target):
    if actor.id == target.id:
        raise DomainError("cannot_target_self", "لا يمكنك تعديل عضويتك بنفسك.", 422)
    current = membership_of(store, target)
    if current is None:
        raise NotFound()
    if current["role"] == "owner":
        raise DomainError("cannot_change_owner", "لا يمكن تعديل مالك المتجر.", 403)
    return current


def update_member(actor, store, target, role, permissions):
    m = authorize(actor, store, MANAGE_STAFF)
    assert_writable(store)
    current = _target_membership(actor, store, target)
    _assert_may_assign(m["role"], current["role"])
    _assert_may_assign(m["role"], role)
    permissions = _unique(permissions) if role == "staff" else []
    with transaction.atomic():
        row = StoreUser.objects.get(store_id=store.id, user_id=target.id)
        row.role = role
        row.permissions = permissions
        row.save()
        audit.record("store.member_updated", store, {
            "user_id": target.id,
            "from": {"role": current["role"], "permissions": current["permissions"]},
            "to": {"role": role, "permissions": permissions},
        }, actor)


def remove_member(actor, store, target):
    m = authorize(actor, store, MANAGE_STAFF)
    current = _target_membership(actor, store, target)
    _assert_may_assign(m["role"], current["role"])
    with transaction.atomic():
        StoreUser.objects.filter(store_id=store.id, user_id=target.id).delete()
        works_somewhere = StoreUser.objects.filter(user_id=target.id, store__deleted_at__isnull=True).exists()
        if not works_somewhere and not Seller.objects.filter(owner_id=target.id).exists():
            target.remove_role("seller")
        audit.record("store.member_removed", store, {"user_id": target.id, "role": current["role"]}, actor)


# ---------------------------------------------------------------- views: application

APPLICATION_MESSAGES = {
    "commercial_register_no.required_if": "رقم السجل التجاري مطلوب للشركات.",
    "contact_phone.regex": "رقم الموبايل السوري غير صحيح (مثال: 0912345678).",
}


@endpoint("GET")
def application_show_view(request):
    seller = _seller_of(request.user)
    return ok(present_seller(seller, documents=True, stores=True) if seller else None)


@endpoint("PUT", verified=True)
def application_submit_view(request):
    data = inputs(request)
    _text(data, "legal_name", "commercial_register_no", "tax_number", "city", "address", always=True)
    data["contact_phone"] = phone.normalize(data.get("contact_phone")) or data.get("contact_phone")
    data["contact_email"] = str(data["contact_email"]).strip().lower() if data.get("contact_email") not in (None, "") else None
    clean = validate(data, {
        "type": "required|in:individual,company",
        "legal_name": "required|string|min:2|max:200",
        "commercial_register_no": "nullable|required_if:type,company|string|max:50",
        "tax_number": "nullable|string|max:50",
        "contact_phone": ["required", "string", "regex:/^\\+9639\\d{8}$/"],
        "contact_email": "nullable|email|max:255",
        "city": "required|string|max:100",
        "address": "required|string|max:300",
    }, APPLICATION_MESSAGES)
    is_new = not Seller.objects.filter(owner_id=request.user.id).exists()
    seller = submit_application(request.user, {k: clean.get(k) for k in SELLER_FIELDS})
    body = present_seller(seller, documents=True)
    return created(body) if is_new else ok(body)


def _own_seller(user):
    seller = _seller_of(user)
    if seller is None:
        raise DomainError("no_application", "قدّم طلب البيع أولاً.", 404)
    return seller


DOCUMENT_MESSAGES = {
    "file.mimes": "الملف يجب أن يكون PDF أو صورة (JPG أو PNG).",
    "file.max": "حجم الملف أكبر من المسموح (10 ميغابايت).",
}


@endpoint("POST", verified=True)
def application_upload_view(request):
    data = _with_files(request)
    clean = validate(data, {
        "type": "required|in:" + ",".join(DOCUMENT_TYPE),
        "file": ["required", _upload_rule("file", cfg("uploads.document_mimes"), cfg("uploads.document_max_kb"), DOCUMENT_MESSAGES)],
    }, DOCUMENT_MESSAGES)
    document = add_document(request.user, _own_seller(request.user), clean["file"], clean["type"])
    return created(present_document(document))


@endpoint("DELETE", verified=True)
def application_delete_document_view(request, document):
    doc = get_or_404(SellerDocument, pk=int_id(document))
    remove_document(request.user, _own_seller(request.user), doc)
    return no_content()


application_view = route(GET=application_show_view, PUT=application_submit_view)


# ---------------------------------------------------------------- views: seller stores

STORE_MESSAGES = {
    "phone.regex": "رقم الموبايل السوري غير صحيح (مثال: 0912345678).",
    "lat.between": "الموقع يجب أن يكون داخل سوريا.",
    "lng.between": "الموقع يجب أن يكون داخل سوريا.",
}


def _store_input(request, create):
    data = inputs(request)
    for k in ("name", "description", "city", "address", "return_policy"):
        if k in data:
            v = data[k]
            data[k] = _strip_tags(v.strip()).strip() if isinstance(v, str) and v.strip() != "" else None
    if data.get("phone") not in (None, ""):
        data["phone"] = phone.normalize(str(data["phone"])) or data["phone"]
    req = "required" if create else "sometimes"
    return validate(data, {
        "name": f"{req}|string|min:2|max:150",
        "description": "sometimes|nullable|string|max:2000",
        "phone": ["sometimes", "nullable", "string", "regex:/^\\+9639\\d{8}$/"],
        "city": f"{req}|string|max:100",
        "address": "sometimes|nullable|string|max:300",
        "lat": "sometimes|nullable|numeric|between:32.0,37.5|required_with:lng",
        "lng": "sometimes|nullable|numeric|between:35.5,42.5|required_with:lat",
        "return_policy": "sometimes|nullable|string|max:2000",
    }, STORE_MESSAGES)


def _store(store_id):
    return get_or_404(Store, pk=int_id(store_id))


def _with_membership(user, store):
    m = StoreUser.objects.filter(user_id=user.id, store_id=store.id, store__deleted_at__isnull=True).first()
    if m is None:
        raise NotFound()
    return present_store(Store.objects.get(pk=store.id), m)


@endpoint("GET", permission=SELLER_PORTAL)
def stores_index_view(request):
    rows = (StoreUser.objects.select_related("store").filter(user_id=request.user.id, store__deleted_at__isnull=True)
            .order_by("store_id"))
    return ok([present_store(m.store, m) for m in rows])


@endpoint("POST", permission=SELLER_PORTAL)
def stores_store_view(request):
    data = _store_input(request, True)
    store = create_store(request.user, data)
    return created(_with_membership(request.user, store))


@endpoint("GET", permission=SELLER_PORTAL)
def stores_show_view(request, store):
    s = _store(store)
    authorize(request.user, s, VIEW_STORE)
    return ok(_with_membership(request.user, s))


@endpoint("PATCH", permission=SELLER_PORTAL)
def stores_update_view(request, store):
    s = _store(store)
    data = _store_input(request, False)
    update_store(request.user, s, data)
    return ok(_with_membership(request.user, s))


@endpoint("POST", permission=SELLER_PORTAL)
def stores_status_view(request, store):
    s = _store(store)
    data = validate(inputs(request), {"status": "required|in:active,inactive"})
    set_store_status(request.user, s, data["status"])
    return ok(_with_membership(request.user, s))


IMAGE_MESSAGES = {
    "image.image": "الملف يجب أن يكون صورة.",
    "image.mimes": "الصورة يجب أن تكون JPG أو PNG أو WEBP.",
    "image.max": "حجم الصورة أكبر من المسموح (5 ميغابايت).",
}


def _image_view(kind):
    @endpoint("POST", permission=SELLER_PORTAL)
    def view(request, store):
        s = _store(store)
        data = _with_files(request)
        clean = validate(data, {"image": ["required", _upload_rule("image", cfg("uploads.image_mimes"), cfg("uploads.image_max_kb"), IMAGE_MESSAGES, image=True)]},
                         IMAGE_MESSAGES)
        set_store_image(request.user, s, kind, clean["image"])
        return ok(_with_membership(request.user, s))
    return view


stores_logo_view = _image_view("logo")
stores_banner_view = _image_view("banner")


def _members(store):
    return (StoreUser.objects.select_related("user").filter(store_id=store.id)
            .annotate(rank=Case(When(role="owner", then=Value(0)), When(role="manager", then=Value(1)), default=Value(2), output_field=IntegerField()))
            .order_by("rank", "user__name"))


@endpoint("GET", permission=SELLER_PORTAL)
def members_index_view(request, store):
    s = _store(store)
    authorize(request.user, s, VIEW_STORE)
    return ok([present_member(m) for m in _members(s)], {
        "roles": [{"value": r, "label": label} for r, label in STORE_ROLES.items()],
        "grantable_permissions": [{"value": a, "label": ABILITY_LABELS[a]} for a in GRANTABLE],
    })


MEMBER_MESSAGES = {
    "phone.regex": "رقم الموبايل السوري غير صحيح (مثال: 0912345678).",
    "role.in": "الدور يجب أن يكون مدير أو موظف.",
    "permissions.*.in": "صلاحية غير معروفة.",
}


def _member_input(request, create):
    data = inputs(request)
    if "phone" in data:
        data["phone"] = phone.normalize(data["phone"]) or data["phone"]
    return validate(data, {
        "phone": ["required" if create else "prohibited", "string", "regex:/^\\+9639\\d{8}$/"],
        "role": "required|in:manager,staff",
        "permissions": "sometimes|array|max:10",
        "permissions.*": "string|in:" + ",".join(GRANTABLE),
    }, MEMBER_MESSAGES)


@endpoint("POST", permission=SELLER_PORTAL)
def members_store_view(request, store):
    s = _store(store)
    data = _member_input(request, True)
    user = add_member(request.user, s, data["phone"], data["role"], data.get("permissions") or [])
    return created(present_member(_members(s).get(user_id=user.id)))


@endpoint("PATCH", permission=SELLER_PORTAL)
def members_update_view(request, store, user):
    s = _store(store)
    target = get_or_404(User, pk=int_id(user))
    data = _member_input(request, False)
    update_member(request.user, s, target, data["role"], data.get("permissions") or [])
    m = _members(s).filter(user_id=target.id).first()
    if m is None:
        raise NotFound()
    return ok(present_member(m))


@endpoint("DELETE", permission=SELLER_PORTAL)
def members_destroy_view(request, store, user):
    s = _store(store)
    target = get_or_404(User, pk=int_id(user))
    remove_member(request.user, s, target)
    return no_content()


stores_view = route(GET=stores_index_view, POST=stores_store_view)
store_view = route(GET=stores_show_view, PATCH=stores_update_view)
members_view = route(GET=members_index_view, POST=members_store_view)
member_view = route(PATCH=members_update_view, DELETE=members_destroy_view)


# ---------------------------------------------------------------- views: admin sellers

def _seller(seller_id):
    return get_or_404(Seller, pk=int_id(seller_id))


@endpoint("GET", permission=SELLERS_REVIEW)
def admin_sellers_index_view(request):
    f = validate(inputs(request), {
        "status": "nullable|in:" + ",".join(SELLER_STATUS),
        "search": "nullable|string|max:100",
        "per_page": "nullable|integer|min:1|max:100",
    })
    qs = Seller.objects.all()
    if f.get("status"):
        qs = qs.filter(status=f["status"])
    if f.get("search"):
        s = f["search"]
        q = Q(legal_name__icontains=s) | Q(commercial_register_no__icontains=s)
        p = phone.normalize(s)
        if p:
            q |= Q(contact_phone=p)
        qs = qs.filter(q)
    qs = qs.order_by("id" if f.get("status") == "pending" else "-id")
    page = Page(qs, request, f.get("per_page") or 25)
    return paginated(page, lambda s: present_seller(s, owner=True))


@endpoint("GET", permission=SELLERS_REVIEW)
def admin_seller_show_view(request, seller):
    return ok(present_seller(_seller(seller), owner=True, documents=True, stores=True))


def _fresh(seller):
    return ok(present_seller(Seller.all_objects.get(pk=seller.pk), owner=True, documents=True, stores=True))


@endpoint("GET", permission=SELLERS_REVIEW)
def admin_document_file_view(request, seller, document):
    s = _seller(seller)
    d = get_or_404(SellerDocument, pk=int_id(document))
    return download(request.user, s, d)


@endpoint("POST", permission=SELLERS_REVIEW)
def admin_document_review_view(request, seller, document):
    s = _seller(seller)
    d = get_or_404(SellerDocument, pk=int_id(document))
    data = validate(inputs(request), {
        "status": "required|in:accepted,rejected",
        "note": "nullable|required_if:status,rejected|string|max:500",
    }, {"note.required_if": "اكتب سبب رفض الوثيقة ليعرف البائع ماذا يصحّح."})
    return ok(present_document(review_document(request.user, s, d, data["status"], data.get("note"))))


@endpoint("POST", permission=SELLERS_REVIEW)
def admin_seller_approve_view(request, seller):
    s = _seller(seller)
    data = validate(inputs(request), {"commission_rate_bp": "nullable|integer|min:0|max:10000"})
    bp = data.get("commission_rate_bp")
    return _fresh(approve(request.user, s, int(bp) if bp is not None else None))


@endpoint("POST", permission=SELLERS_REVIEW)
def admin_seller_reject_view(request, seller):
    s = _seller(seller)
    data = validate(inputs(request), {"reason": "required|string|min:3|max:1000"},
                    {"reason.required": "اكتب سبب الرفض ليعرف المتقدّم ماذا يصحّح."})
    return _fresh(reject(request.user, s, data["reason"]))


@endpoint("POST", permission=SELLERS_REVIEW)
def admin_seller_suspend_view(request, seller):
    s = _seller(seller)
    data = validate(inputs(request), {"reason": "required|string|min:3|max:1000"})
    return _fresh(suspend_seller(request.user, s, data["reason"]))


@endpoint("POST", permission=SELLERS_REVIEW)
def admin_seller_reinstate_view(request, seller):
    return _fresh(reinstate_seller(request.user, _seller(seller)))


@endpoint("PATCH", permission=SELLERS_REVIEW)
def admin_seller_commission_view(request, seller):
    s = _seller(seller)
    data = validate(inputs(request), {"commission_rate_bp": "present|nullable|integer|min:0|max:10000"})
    bp = data.get("commission_rate_bp")
    return _fresh(set_commission(request.user, s, int(bp) if bp is not None else None))


# ---------------------------------------------------------------- views: admin stores

@endpoint("GET", permission=STORES_MANAGE)
def admin_stores_index_view(request):
    f = validate(inputs(request), {
        "status": "nullable|in:" + ",".join(STORE_STATUS),
        "seller_id": "nullable|integer",
        "search": "nullable|string|max:100",
        "per_page": "nullable|integer|min:1|max:100",
    })
    qs = Store.objects.all()
    if f.get("status"):
        qs = qs.filter(status=f["status"])
    if f.get("seller_id"):
        qs = qs.filter(seller_id=int(f["seller_id"]))
    if f.get("search"):
        qs = qs.filter(name__icontains=f["search"])
    page = Page(qs.order_by("-id"), request, f.get("per_page") or 25)
    return paginated(page, present_store)


@endpoint("GET", permission=STORES_MANAGE)
def admin_store_show_view(request, store):
    return ok(present_store(_store(store)))


@endpoint("POST", permission=STORES_MANAGE)
def admin_store_suspend_view(request, store):
    s = _store(store)
    data = validate(inputs(request), {"reason": "required|string|min:3|max:1000"})
    return ok(present_store(suspend_store(request.user, s, data["reason"])))


@endpoint("POST", permission=STORES_MANAGE)
def admin_store_reinstate_view(request, store):
    return ok(present_store(reinstate_store(request.user, _store(store))))
