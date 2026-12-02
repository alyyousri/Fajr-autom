"""
portal_tokens.py
توكن قصير العمر بيوقّعه ووردبريس (على السيرفر) للطالب اللي عامل تسجيل دخول، وبيبعته للخدمة دي
في الهيدر X-Portal-Token. الخدمة بتعرف الطالب من كود الطالب أو الإيميل اللي جوه التوكن الموقّع بس،
ومابتقبلش أبدًا كود طالب أو إيميل جاي من المتصفح.

الشكل: base64url(json) + "." + base64url(HMAC-SHA256)
  json = {"e": email, "u": رقم مستخدم ووردبريس, "x": وقت الانتهاء (unix), "n": رقم عشوائي,
          "c": كود الطالب المحفوظ على حساب ووردبريس (اختياري، بيتحفظ من رد الخدمة نفسها بس)}
  مفتاح التوقيع = HMAC-SHA256(key=PORTAL_SECRET, msg="fajr-portal-v1")
نفس الخوارزمية مكتوبة بـ PHP في wordpress/portal-snippet.php.
"""
import hashlib
import hmac
import json
import time

from reset_tokens import _b64, _unb64

_PURPOSE = b"fajr-portal-v1"
MAX_TTL_SECONDS = 300  # بنرفض أي توكن عمره المعلن أطول من كده، حتى لو التوقيع سليم


def _key(secret):
    return hmac.new(secret.encode("utf-8"), _PURPOSE, hashlib.sha256).digest()


def _sign(secret, body):
    return _b64(hmac.new(_key(secret), body.encode("ascii"), hashlib.sha256).digest())


def create_portal_token(secret, email, wp_user_id, ttl_seconds=120, now=None, nonce="test", code=None):
    """للاختبارات وللتشخيص فقط: التوكن الحقيقي بيتعمل في ووردبريس"""
    payload = {
        "e": str(email).strip().lower(),
        "u": int(wp_user_id),
        "x": int((time.time() if now is None else now) + ttl_seconds),
        "n": nonce,
    }
    if code:
        payload["c"] = str(code).strip()
    body = _b64(json.dumps(payload, separators=(",", ":")).encode("utf-8"))
    return f"{body}.{_sign(secret, body)}"


def verify_portal_token(secret, token, now=None):
    """يرجع {'e', 'u', 'x', 'n'} (و 'c' لو موجود) لو التوقيع سليم والتوكن ساري ومش طويل العمر، وإلا None"""
    if not secret:
        return None
    try:
        body, signature = str(token).split(".")
        if not hmac.compare_digest(signature.encode("ascii"), _sign(secret, body).encode("ascii")):
            return None
        payload = json.loads(_unb64(body))
        if not (isinstance(payload, dict) and isinstance(payload.get("e"), str)
                and isinstance(payload.get("u"), int) and isinstance(payload.get("x"), int)
                and isinstance(payload.get("n"), str)):
            return None
        if "c" in payload and not (isinstance(payload["c"], str) and 0 < len(payload["c"].strip()) <= 80):
            return None
        current = time.time() if now is None else now
        if payload["x"] < current or payload["x"] > current + MAX_TTL_SECONDS:
            return None
        payload["e"] = payload["e"].strip().lower()
        if "c" in payload:
            payload["c"] = payload["c"].strip()
        return payload
    except Exception:  # أي شكل غلط = مرفوض
        return None
