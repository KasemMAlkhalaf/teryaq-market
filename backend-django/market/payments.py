"""How orders are paid (was Modules/Payments): cash on delivery, and Teryaq Pay, a payment request
at Teryaq Bank (a separate service; the market is a merchant there) confirmed by signed webhooks.
Only provider references are kept, never card details.
"""
import hashlib
import hmac
import json
import logging
import re
from datetime import datetime

import requests
from django.conf import settings
from django.db import transaction
from django.http import JsonResponse

from .conf import cfg
from .models import Order, Payment
from .shared import audit
from .shared.clock import app_tz, now, timestamp
from .shared.errors import DomainError
from .shared.http import endpoint

log = logging.getLogger(__name__)


# ---------------------------------------------------------------- Teryaq Bank merchant API

class TeryaqBankClient:
    def create_payment(self, amount_minor, reference, description, idempotency_key):
        return self._send("merchant-api/payments", {
            "amount_minor": amount_minor,
            "reference": reference,
            "description": description[:140],
            "expires_in_minutes": int(settings.TERYAQ_BANK["payment_ttl_minutes"]),
        }, idempotency_key)

    def refund(self, payment_id, amount_minor, reason, idempotency_key):
        return self._send(f"merchant-api/payments/{payment_id}/refunds", {
            "amount_minor": amount_minor,
            "reason": reason[:255],
        }, idempotency_key)

    def cancel(self, payment_id):
        self._send(f"merchant-api/payments/{payment_id}/cancel", [])

    def _send(self, path, body, idempotency_key=None):
        c = settings.TERYAQ_BANK
        headers = {"Accept": "application/json", "Authorization": f"Bearer {c['api_key'] or ''}"}
        if idempotency_key:
            headers["Idempotency-Key"] = idempotency_key
        url = (c["url"] or "").rstrip("/") + "/api/v1/" + path
        try:
            response = requests.post(url, json=body, headers=headers, timeout=int(c["timeout"]))
        except (requests.ConnectionError, requests.Timeout):
            raise DomainError("payment_provider_unavailable",
                              "تعذّر الوصول إلى ترياق بنك. حاول بعد قليل أو اختر الدفع عند الاستلام.", 503)
        try:
            payload = response.json()
        except ValueError:
            payload = None
        if not 200 <= response.status_code < 300:
            log.error("Teryaq Bank %s: HTTP %s %s", path, response.status_code, response.text)
            err = payload.get("error") if isinstance(payload, dict) and isinstance(payload.get("error"), dict) else {}
            raise DomainError("payment_provider_error", err.get("message") or "رفض ترياق بنك العملية.", 502,
                              {"provider_code": err.get("code")})
        return payload.get("data") if isinstance(payload, dict) else None


def bank():
    return TeryaqBankClient()


_SIGNATURE = re.compile(r"t=(\d+),v1=([0-9a-f]{64})")


def verify_signature(header, body, secret, tolerance_seconds=300):
    """`Teryaq-Signature: t={unix},v1={hex}` = HMAC-SHA256(secret, "{t}.{body}"), at most 5 minutes old."""
    if header is None or not secret:
        return False
    m = _SIGNATURE.fullmatch(header)
    if not m:
        return False
    if abs(int(timestamp()) - int(m.group(1))) > tolerance_seconds:
        return False
    body = body if isinstance(body, bytes) else body.encode()
    expected = hmac.new(secret.encode(), m.group(1).encode() + b"." + body, hashlib.sha256).hexdigest()
    return hmac.compare_digest(expected, m.group(2))


def sign(body, secret, t=None):
    """The header the bank would send (tests)."""
    t = int(timestamp()) if t is None else t
    body = body if isinstance(body, bytes) else body.encode()
    return f"t={t},v1=" + hmac.new(secret.encode(), str(t).encode() + b"." + body, hashlib.sha256).hexdigest()


# ---------------------------------------------------------------- providers

def _parse_remote_time(value):
    """Carbon::parse of the bank's ISO time, kept as naive app time."""
    dt = datetime.fromisoformat(str(value).replace("Z", "+00:00"))
    if dt.tzinfo is not None:
        dt = dt.astimezone(app_tz()).replace(tzinfo=None)
    return dt.replace(microsecond=0)


class CashOnDelivery:
    method = "cod"
    label = "الدفع نقداً عند الاستلام"

    def start(self, order):
        return Payment.objects.create(order_id=order.id, method="cod", provider="cash_on_delivery", status="pending",
                                      amount_minor=order.total_minor, currency=order.currency)


class TeryaqPay:
    method = "teryaq_pay"
    label = "الدفع بمحفظة ترياق بنك"

    def start(self, order):
        remote = bank().create_payment(order.total_minor, order.number, f"طلب {order.number} من ترياق ماركت",
                                       f"market-order-{order.id}")
        return Payment.objects.create(order_id=order.id, method="teryaq_pay", provider="teryaq_bank", status="pending",
                                      amount_minor=order.total_minor, currency=order.currency,
                                      reference=remote["id"], expires_at=_parse_remote_time(remote["expires_at"]))

    @staticmethod
    def payload(reference):
        return "teryaqpay://pay/" + reference


KNOWN = {"cod": CashOnDelivery, "teryaq_pay": TeryaqPay}


def provider(method):
    if method not in cfg("payment_methods") or method not in KNOWN:
        raise DomainError("payment_method_unavailable", "طريقة الدفع هذه غير متاحة.", 422)
    return KNOWN[method]()


def available_methods():
    return [{"method": m, "label": provider(m).label} for m in cfg("payment_methods") if m in KNOWN]


# ---------------------------------------------------------------- online payments

def paid(reference, amount_minor):
    """The bank says the customer paid: the order is paid and the stores may start."""
    from .orders import refresh_from_parts
    with transaction.atomic():
        payment = Payment.objects.select_for_update().filter(provider="teryaq_bank", reference=reference).first()
        if payment is None:
            return None
        # 'cancelled' here means the order was cancelled while the customer was already paying:
        # record the payment, and the reconcile below refunds it in full.
        if payment.status not in ("pending", "cancelled"):
            return payment  # a repeated webhook
        if amount_minor != payment.amount_minor:
            raise DomainError("amount_mismatch", "المبلغ المدفوع لا يطابق الطلب.", 422)
        payment.status = "paid"
        payment.paid_minor = amount_minor
        payment.paid_at = now()
        payment.save()
        order = Order.objects.get(pk=payment.order_id)
        audit.record("payment.paid", order, {"reference": reference, "amount_minor": amount_minor})
        refresh_from_parts(order)
        return payment


def failed(reference, why):
    """The request expired or was cancelled unpaid: the order is cancelled and its stock released."""
    from .models import SellerOrder
    from .orders import transition
    with transaction.atomic():
        payment = Payment.objects.select_for_update().filter(provider="teryaq_bank", reference=reference).first()
        if payment is None or payment.status != "pending":
            return payment
        payment.status = "failed"
        payment.save()
        order = Order.objects.get(pk=payment.order_id)
        for so in SellerOrder.objects.filter(order_id=order.id, status="pending").order_by("id"):
            transition(so, "cancelled", "system", None, why)
        audit.record("payment.failed", order, {"reference": reference, "why": why})
        return payment


def reconcile(order, payment, order_cancelled):
    """After any cancellation, what is no longer owed goes back as a refund. Refund keys follow the
    running total, so retries never refund twice."""
    if payment.status == "pending" and order_cancelled:
        payment.status = "cancelled"
        payment.save()
        try:
            bank().cancel(payment.reference)
        except DomainError as e:
            log.warning("Teryaq Bank cancel failed: %s", e)  # it expires at the bank anyway
        return
    if payment.status not in ("paid", "refunded"):
        return
    still_owed = 0 if order_cancelled else order.total_minor
    due = payment.paid_minor - payment.refunded_minor - still_owed
    if due <= 0:
        return
    refunded_after = payment.refunded_minor + due
    # Raises if the bank refuses: the cancellation that caused it rolls back.
    bank().refund(payment.reference, due, f"استرداد من الطلب {order.number}", f"market-refund-{payment.id}-{refunded_after}")
    payment.refunded_minor = refunded_after
    payment.status = "refunded" if refunded_after >= payment.paid_minor else "paid"
    payment.save()
    audit.record("payment.refunded", order, {"amount_minor": due, "reference": payment.reference})


# ---------------------------------------------------------------- webhook

_COMPACT = {"separators": (",", ":")}  # like Laravel's response()->json()

@endpoint("POST", auth=False, api_limit=False)
def webhook_view(request):
    raw = request._request
    body = raw.body
    if not verify_signature(raw.headers.get("Teryaq-Signature"), body, str(settings.TERYAQ_BANK["webhook_secret"] or "")):
        return JsonResponse({"error": {"code": "bad_signature", "message": "Invalid signature."}}, status=400, json_dumps_params=_COMPACT)
    try:
        event = json.loads(body)
    except ValueError:
        event = None
    event = event if isinstance(event, dict) else {}
    data = event.get("data") or {}
    kind = event.get("type")
    if kind == "payment.succeeded":
        paid(str(data["id"]), int(data["amount_minor"]))
    elif kind == "payment.expired":
        failed(str(data["id"]), "انتهت مهلة الدفع بترياق بنك")
    elif kind == "payment.cancelled":
        failed(str(data["id"]), "أُلغي طلب الدفع")
    # refund.succeeded etc.: we started those ourselves
    return JsonResponse({"received": True}, json_dumps_params=_COMPACT)

