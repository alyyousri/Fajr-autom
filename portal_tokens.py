"""
portal_tokens.py
توكن قصير العمر بيوقّعه ووردبريس (على السيرفر) للطالب اللي عامل تسجيل دخول، وبيبعته للخدمة دي
في الهيدر X-Portal-Token. الخدمة بتعرف الطالب من كود الطالب أو الإيميل اللي جوه التوكن الموقّع بس،
ومابتقبلش أبدًا كود طالب أو إيميل جاي من المتصفح.

الشكل: base64url(json) + "." + base64url(HMAC-SHA256)
  json = {"e": email, "u": رقم مستخدم ووردبريس, "x": وقت الانتهاء (unix), "n": رقم عشوائي,
          "c": كود الطالب اللي عايز يشوفه (اختياري)،
          "l": أكواد طلاب اتربطت بالحساب بكود تأكيد على الإيميل أو حفظتها الخدمة نفسها (اختياري)}
الخدمة بتعرض بس طلاب الإيميل نفسه + الأكواد اللي في "l". "c" لوحده مابيدّيش أي صلاحية.
  مفتاح التوقيع = HMAC-SHA256(key=PORTAL_SECRET, msg="fajr-portal-v1")
نفس الخوارزمية مكتوبة بـ PHP في wordpress/portal-snippet.php.
"""
import hashlib
import os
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


MAX_LINKED = 20


def create_portal_token(secret, email, wp_user_id, ttl_seconds=120, now=None, nonce="test", code=None, linked=None, admin=False,
                        quick=False):
    """للاختبارات وللتشخيص فقط: التوكن الحقيقي بيتعمل في ووردبريس"""
    payload = {
        "e": str(email).strip().lower(),
        "u": int(wp_user_id),
        "x": int((time.time() if now is None else now) + ttl_seconds),
        "n": nonce,
    }
    if code:
        payload["c"] = str(code).strip()
    if linked:
        payload["l"] = [str(item).strip() for item in linked]
    if admin:
        payload["a"] = 1
    if quick:
        payload["q"] = 1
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
        if "l" in payload and not (isinstance(payload["l"], list) and len(payload["l"]) <= MAX_LINKED and all(
                isinstance(item, str) and 0 < len(item.strip()) <= 80 for item in payload["l"])):
            return None
        if "a" in payload and payload["a"] is not True and payload["a"] != 1:
            return None  # "a" = توكن مدير (صفحة الإضافة في لوحة التحكم): 1 بس
        if "q" in payload and payload["q"] is not True and payload["q"] != 1:
            return None  # "q" = الدفع السريع من غير تسجيل دخول: بيقدر يسأل عن كود بس
        current = time.time() if now is None else now
        if payload["x"] < current or payload["x"] > current + MAX_TTL_SECONDS:
            return None
        payload["e"] = payload["e"].strip().lower()
        if "c" in payload:
            payload["c"] = payload["c"].strip()
        payload["l"] = list(dict.fromkeys(item.strip() for item in payload.get("l", [])))
        return payload
    except Exception:  # أي شكل غلط = مرفوض
        return None


# ===== ربط طالب بالحساب بكود تأكيد على إيميل الطالب =====
# التحدي بيتوقّع ويرجع لووردبريس ويتحفظ عندها، والخدمة مابتحفظش حاجة (تفضل شغالة لو Render عمل restart).
# جواه: كود الطالب، رقم مستخدم ووردبريس (مايتنفعش لحساب تاني)، الانتهاء، وبصمة كود التأكيد (مش الكود نفسه).
_LINK_PURPOSE = b"fajr-link-v1"


def _link_key(secret):
    return hmac.new(secret.encode("utf-8"), _LINK_PURPOSE, hashlib.sha256).digest()


def _otp_hash(secret, nonce, otp):
    return _b64(hmac.new(_link_key(secret), f"{nonce}:{otp}".encode("utf-8"), hashlib.sha256).digest())


def create_link_challenge(secret, student_code, wp_user_id, otp, ttl_seconds=900, now=None, nonce=None, method="email"):
    """
    تحدي ربط طالب موقّع. method: email (كود من 6 أرقام اتبعت للإيميل) أو معلومة من حساب الطالب في Odoo
    (mobile / birth_date / passport...): otp هنا القيمة الصحيحة بعد التوحيد، ومتخزنة كـ hash بس (ووردبريس مايشوفهاش).
    """
    nonce = nonce or _b64(os.urandom(12))
    values = otp if isinstance(otp, (list, tuple)) else [otp]  # أكتر من إجابة صحيحة (زي رقمين موبايل في نفس الخانة)
    hashes = [_otp_hash(secret, nonce, str(v)) for v in values]
    payload = {"c": str(student_code), "u": int(wp_user_id), "x": int((time.time() if now is None else now) + ttl_seconds),
               "n": nonce, "h": hashes[0] if len(hashes) == 1 else hashes, "m": str(method)}
    body = _b64(json.dumps(payload, separators=(",", ":")).encode("utf-8"))
    signature = _b64(hmac.new(_link_key(secret), body.encode("ascii"), hashlib.sha256).digest())
    return f"{body}.{signature}"


def open_link_challenge(secret, challenge, wp_user_id, now=None):
    """يرجع محتوى التحدي لو التوقيع سليم، ولسه ساري، ولنفس مستخدم ووردبريس. وإلا None"""
    if not secret:
        return None
    try:
        body, signature = str(challenge).split(".")
        expected = _b64(hmac.new(_link_key(secret), body.encode("ascii"), hashlib.sha256).digest())
        if not hmac.compare_digest(signature.encode("ascii"), expected.encode("ascii")):
            return None
        payload = json.loads(_unb64(body))
        if payload.get("u") != int(wp_user_id) or payload.get("x", 0) < (time.time() if now is None else now):
            return None
        return payload
    except Exception:
        return None


def answer_matches(secret, payload, answer):
    """الإجابة (بعد التوحيد بنفس طريقة القيمة الصحيحة) مطابقة للي في التحدي؟"""
    answer = str(answer or "")
    if not answer:
        return False
    given = _otp_hash(secret, payload["n"], answer).encode("ascii")
    stored = payload.get("h", "")
    return any(hmac.compare_digest(given, str(h).encode("ascii")) for h in (stored if isinstance(stored, list) else [stored]))


def otp_matches(secret, payload, otp):
    otp = "".join(ch for ch in str(otp or "") if ch.isdigit())
    return bool(otp) and hmac.compare_digest(_otp_hash(secret, payload["n"], otp).encode("ascii"),
                                             str(payload.get("h", "")).encode("ascii"))
