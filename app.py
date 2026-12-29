"""
Fajr Online - Student Registration Automation
Fluent Forms (WordPress) -> Flask webhook -> Odoo + Moodle + Brevo

التسجيل التلقائي بيتم لقسم الأون لاين فقط. طلبات الأون سايت بتتجاهل
(القسم بيتواصل معاهم يدويًا).
"""
import hmac
import base64
import binascii
import html
import logging
import os
import re
import secrets
import threading
import time
from urllib.parse import quote

import requests
import sib_api_v3_sdk
from dotenv import load_dotenv
from flask import Flask, Response, jsonify, request

# ===== Odoo Integration =====
from odoo_service import (
    create_odoo_student, find_students_by_codes, find_students_for_portal, get_student_enrollments, get_student_invoices,
    get_student_results, get_student_upcoming_fees, normalize_gender,
)
import odoo_service
import payments_service
import results_service
from payments_service import PaymentInputError, PaymentRecordError, parse_payment, record_payment
from portal_tokens import answer_matches, create_link_challenge, open_link_challenge, verify_portal_token
from reset_tokens import create_token, verify_token

load_dotenv()

logging.basicConfig(
    level=os.getenv("LOG_LEVEL", "INFO").upper(),
    format="%(asctime)s %(levelname)s %(name)s: %(message)s",
)
logger = logging.getLogger("fajr")

app = Flask(__name__)
# الفورم صغيرة، بس تسجيل الأونسايت ممكن معاه صورة شخصية وصورة جواز (لحد 8 ميجا لكل ملف كـ base64)
app.config["MAX_CONTENT_LENGTH"] = 24 * 1024 * 1024


def _int_env(name, default):
    try:
        return int(os.getenv(name, default))
    except (TypeError, ValueError):
        return int(default)


MOODLE_URL = (os.getenv("MOODLE_URL") or "").strip().rstrip("/")
MOODLE_TOKEN = os.getenv("MOODLE_TOKEN")
# الدخول المباشر لـ Moodle (إضافة auth_userkey): توكن خدمتها لو منفصل، وإلا توكن الخدمة العادية (لو الدالة اتضافت لها)
MOODLE_USERKEY_TOKEN = (os.getenv("MOODLE_USERKEY_TOKEN") or "").strip()
BREVO_API_KEY = os.getenv("BREVO_API_KEY")

# مهلة لكل طلب خارجي (Moodle / Brevo) عشان الـ worker مايعلقش
REQUEST_TIMEOUT = _int_env("REQUEST_TIMEOUT", "20")

# إلزامي: الـ webhook بيرفض أي طلب مفيهوش نفس الـ secret (هيدر X-Webhook-Token)
WEBHOOK_SECRET = os.getenv("WEBHOOK_SECRET", "").strip()

# لو Odoo كان واقع/مشغول وقت التسجيل: نعيد محاولة إنشاء الطالب فيه بعد كام دقيقة
# (التسجيل في Moodle والإيميل بيتموا في كل الأحوال). ODOO_RETRY_MAX_ATTEMPTS=0 بيوقف الميزة
ODOO_RETRY_DELAY_MINUTES = _int_env("ODOO_RETRY_DELAY_MINUTES", "20")
ODOO_RETRY_MAX_ATTEMPTS = _int_env("ODOO_RETRY_MAX_ATTEMPTS", "3")

# إعدادات Moodle
MOODLE_COURSE_ID = _int_env("MOODLE_COURSE_ID", "20")   # كورس تحديد المستوى
MOODLE_STUDENT_ROLE_ID = 5
MOODLE_GROUP_MALE = _int_env("MOODLE_GROUP_MALE", "2")
MOODLE_GROUP_FEMALE = _int_env("MOODLE_GROUP_FEMALE", "1")
# يجبر الطالب على تغيير كلمة المرور عند أول دخول
FORCE_PASSWORD_CHANGE = os.getenv("FORCE_PASSWORD_CHANGE", "true").strip().lower() != "false"

# نسخة (BCC) من كل إيميل بيتبعت للطالب بتروح لإيميل الفريق عشان يتابعوا. اختياري: لو فاضي مفيش نسخة.
# بنحطه في متغير بيئة (مش في الكود) لأن الريبو عام.
TEAM_COPY_EMAIL = (os.getenv("TEAM_COPY_EMAIL") or "").strip()
# تنبيه للفريق لما طالب مايتعملش في Odoo وقت التسجيل (أو ووردبريس يبطّل يعيد المحاولة). الافتراضي = إيميل الفريق
ODOO_ALERT_EMAIL = (os.getenv("ODOO_ALERT_EMAIL") or "").strip() or TEAM_COPY_EMAIL

# رابط "نسيت كلمة المرور" في إيميل الطالب المسجل سابقًا بيفتح صفحة في الخدمة دي (مش في Moodle).
# على Render المتغير RENDER_EXTERNAL_URL بيتضبط تلقائيًا. لو مفيش عنوان، بيرجع رابط Moodle القديم.
PUBLIC_BASE_URL = (os.getenv("PUBLIC_BASE_URL") or os.getenv("RENDER_EXTERNAL_URL") or "").strip().rstrip("/")
RESET_LINK_MINUTES = _int_env("RESET_LINK_MINUTES", "60")        # صلاحية الرابط
RESET_COOLDOWN_MINUTES = _int_env("RESET_COOLDOWN_MINUTES", "10")  # أقل فترة بين إعادتي تعيين لنفس الإيميل

# بوابة الطالب: سر مشترك بين ووردبريس والخدمة دي بس (مختلف عن WEBHOOK_SECRET).
# ووردبريس بيوقّع بيه توكن قصير العمر فيه إيميل الطالب اللي عامل تسجيل دخول. لو فاضي البوابة مقفولة (503).
PORTAL_SECRET = (os.getenv("PORTAL_SECRET") or "").strip()

SENDER_EMAIL = "info@fajr.com"
SENDER_NAME = "Fajr Online"

# أسماء الحقول المقبولة من الـ WPCode (الأول هو الأساسي)
STUDY_MODE_KEYS = ("study_mode", "studyMode", "study_type")
PLACEMENT_KEYS = ("placement_slot", "placement_date", "exam_date")

EMAIL_RE = re.compile(r"^[^@\s]+@[^@\s]+\.[^@\s]+$")

_REQUIRED_ENV = {
    "MOODLE_URL": MOODLE_URL,
    "MOODLE_TOKEN": MOODLE_TOKEN,
    "BREVO_API_KEY": BREVO_API_KEY,
    "WEBHOOK_SECRET": WEBHOOK_SECRET,
    "ODOO_URL": os.getenv("ODOO_URL"),
    "ODOO_DB": os.getenv("ODOO_DB"),
    "ODOO_USERNAME": os.getenv("ODOO_USERNAME"),
    "ODOO_PASSWORD": os.getenv("ODOO_PASSWORD"),
}
_missing = [name for name, value in _REQUIRED_ENV.items() if not value]
if _missing:
    logger.error("Missing environment variables: %s", ", ".join(_missing))


# =====================================================================
# Helpers
# =====================================================================
def _s(value):
    """يحوّل القيمة لنص منظف (نص/رقم فقط)، وغير كده يرجع نص فاضي"""
    if isinstance(value, str):
        return value.strip()
    if isinstance(value, (int, float)) and not isinstance(value, bool):
        return str(value)
    return ""


def _first_value(data, keys):
    for key in keys:
        value = _s(data.get(key))
        if value:
            return value
    return ""


def _mask_email(email):
    local, _, domain = email.partition("@")
    return f"{local[:2]}***@{domain}" if domain else "***"


# ----- قسم الدراسة: أون لاين فقط -----
_ONLINE_VALUES = {"online", "أونلاين", "اونلاين", "عنبعد"}
_ONSITE_VALUES = {"onsite", "حضوري"}


def classify_study_mode(raw):
    """'online' / 'onsite' / None (فاضي أو غير مفهوم). بدون حساسية للحالة أو المسافات أو الشرطة."""
    key = re.sub(r"[\s\-_]+", "", str(raw or "").strip().lower())
    if key in _ONLINE_VALUES:
        return "online"
    if key in _ONSITE_VALUES:
        return "onsite"
    return None


# ----- الأمان -----
def _is_authorized():
    # الأفضل إرسال الـ secret في الهيدر؛ الـ ?token= مدعوم لكن بيظهر في لوج السيرفر
    supplied = request.headers.get("X-Webhook-Token") or request.args.get("token") or ""
    return hmac.compare_digest(supplied.encode("utf-8"), WEBHOOK_SECRET.encode("utf-8"))


# كلمة مرور بدون حروف متشابهة (l/I/1/O/0) عشان بتتبعت في إيميل
_LOWER = "abcdefghijkmnopqrstuvwxyz"
_UPPER = "ABCDEFGHJKLMNPQRSTUVWXYZ"
_DIGITS = "23456789"
_SYMBOLS = "@#$%*!?"


def generate_password(length=12):
    """كلمة مرور عشوائية آمنة (secrets) تحقق سياسة Moodle الافتراضية"""
    pools = (_LOWER, _UPPER, _DIGITS, _SYMBOLS)
    chars = [secrets.choice(pool) for pool in pools]
    alphabet = "".join(pools)
    chars += [secrets.choice(alphabet) for _ in range(max(length, 8) - len(chars))]
    secrets.SystemRandom().shuffle(chars)
    return "".join(chars)


# ----- Moodle -----
class MoodleError(Exception):
    pass


def moodle_call(wsfunction, params, token=None):
    """
    ينفذ دالة Moodle Web Service عبر POST (التوكن والإيميل مايظهروش في الرابط).
    بيرمي MoodleError برسالة آمنة (بدون التوكن) في أي فشل.
    """
    payload = {
        "wstoken": token or MOODLE_TOKEN,
        "wsfunction": wsfunction,
        "moodlewsrestformat": "json",
    }
    payload.update(params)

    try:
        response = requests.post(
            f"{MOODLE_URL}/webservice/rest/server.php",
            data=payload,
            timeout=REQUEST_TIMEOUT,
        )
    except requests.RequestException as exc:
        # `from None`: رسالة الاستثناء الأصلي ممكن تحتوي على عنوان الطلب
        raise MoodleError(f"{wsfunction}: request failed ({type(exc).__name__})") from None

    try:
        result = response.json()
    except ValueError:
        raise MoodleError(
            f"{wsfunction}: non-JSON response (HTTP {response.status_code})"
        ) from None

    if isinstance(result, dict) and "exception" in result:
        code = result.get("errorcode") or result.get("exception")
        raise MoodleError(f"{wsfunction}: {code}")

    return result  # بعض الدوال (enrol / group) بترجع null عند النجاح


# ----- إعادة محاولة Odoo -----
# القائمة في الذاكرة بس: بتضيع لو الخدمة اتعمللها restart أو deploy قبل ما المحاولة تحصل.
# بيانات الطالب مابتتكتبش على القرص ولا في اللوج.
_retry_lock = threading.Lock()
_pending_odoo_retries = {}  # email -> Timer


def _schedule_odoo_retry(email, student, attempt):
    """يجدول المحاولة رقم attempt لإنشاء الطالب في Odoo (مرة واحدة بس لكل إيميل في نفس الوقت)"""
    if ODOO_RETRY_MAX_ATTEMPTS <= 0 or attempt > ODOO_RETRY_MAX_ATTEMPTS:
        return
    with _retry_lock:
        if email in _pending_odoo_retries:
            return
        timer = threading.Timer(
            ODOO_RETRY_DELAY_MINUTES * 60, _run_odoo_retry, args=(email, student, attempt)
        )
        timer.daemon = True
        _pending_odoo_retries[email] = timer
        timer.start()
    logger.warning(
        "Odoo retry %d/%d scheduled in %d min for %s",
        attempt, ODOO_RETRY_MAX_ATTEMPTS, ODOO_RETRY_DELAY_MINUTES, _mask_email(email),
    )


def _run_odoo_retry(email, student, attempt):
    with _retry_lock:
        _pending_odoo_retries.pop(email, None)
    try:
        result = create_odoo_student(student)
    except Exception:
        logger.exception("Odoo retry crashed")
        result = {"success": False}
    if result.get("success"):
        logger.info(
            "Odoo retry %d/%d succeeded for %s (id=%s)",
            attempt, ODOO_RETRY_MAX_ATTEMPTS, _mask_email(email), result.get("odoo_student_id"),
        )
        return
    if result.get("retryable") and attempt < ODOO_RETRY_MAX_ATTEMPTS:
        logger.warning("Odoo retry %d/%d failed for %s", attempt, ODOO_RETRY_MAX_ATTEMPTS, _mask_email(email))
        _schedule_odoo_retry(email, student, attempt + 1)
    else:
        logger.error(
            "Odoo retry GAVE UP for %s after %d attempt(s): add this student to Odoo manually",
            _mask_email(email), attempt,
        )


def _find_exact_user(found, email):
    """
    البحث في Moodle ممكن يرجع نتائج قريبة (مثلا _ في الإيميل ممكن تتعامل كـ wildcard)
    فبنتأكد من تطابق الإيميل تمامًا.
    """
    if not isinstance(found, dict):
        return None
    for user in found.get("users") or []:
        if str(user.get("email", email)).strip().lower() == email:
            return user
    return None


def _exact_matches(found, email):
    """كل حسابات Moodle اللي إيميلها يطابق تمامًا (ممكن يبقى أكتر من حساب بنفس الإيميل)"""
    if not isinstance(found, dict):
        return []
    return [
        user for user in found.get("users") or []
        if isinstance(user, dict) and str(user.get("email", "")).strip().lower() == email
    ]


# ----- Brevo -----
_EMAIL_SHAPE = re.compile(r"^[^@\s,;]+@[^@\s,;]+\.[^@\s,;]+$")


def _team_copy_address(student_email):
    """إيميل الفريق اللي هتروحله نسخة (BCC)، أو None لو مش مضبوط/غلط/هو نفس إيميل الطالب"""
    if not TEAM_COPY_EMAIL:
        return None
    if not _EMAIL_SHAPE.match(TEAM_COPY_EMAIL):
        logger.warning("TEAM_COPY_EMAIL is not a valid email address - no team copy is sent")
        return None
    if TEAM_COPY_EMAIL.lower() == str(student_email).strip().lower():
        return None
    return TEAM_COPY_EMAIL


def send_email(to_email, to_name, subject, body, team_copy=True):
    """
    يرجع True لو الإيميل اتبعت للطالب، وFalse لو فشل لأي سبب (مع تسجيل السبب).
    لو TEAM_COPY_EMAIL مضبوط بتروح نسخة BCC منه لإيميل الفريق (إلا لو team_copy=False)؛
    ولو الإرسال فشل بسببها بنعيد إرسال إيميل الطالب من غيرها عشان الطالب مايتأثرش.
    """
    team_copy = _team_copy_address(to_email) if team_copy else None
    try:
        configuration = sib_api_v3_sdk.Configuration()
        configuration.api_key["api-key"] = BREVO_API_KEY

        api_instance = sib_api_v3_sdk.TransactionalEmailsApi(
            sib_api_v3_sdk.ApiClient(configuration)
        )

        def _send(bcc):
            fields = dict(
                to=[{"email": to_email, "name": to_name}],
                sender={"email": SENDER_EMAIL, "name": SENDER_NAME},
                subject=subject,
                html_content=body,
            )
            if bcc:
                fields["bcc"] = [{"email": bcc}]
            api_instance.send_transac_email(
                sib_api_v3_sdk.SendSmtpEmail(**fields), _request_timeout=REQUEST_TIMEOUT
            )

        try:
            _send(team_copy)
        except Exception as exc:
            if not team_copy:
                raise
            logger.warning(
                "Email with team copy failed (%s) - retrying without the team copy", type(exc).__name__
            )
            _send(None)
            team_copy = None
        logger.info("Email sent to %s%s", _mask_email(to_email), " (+team copy)" if team_copy else "")
        return True
    except Exception as exc:  # ApiException و timeouts وأي خطأ شبكة
        logger.error("Email error for %s (%s): %s", _mask_email(to_email), type(exc).__name__, exc)
        return False


# ----- قوالب الإيميلات (إنجليزي لأن الطلاب دارسو عربية والفورم إنجليزي) -----
# كل قيمة جاية من المستخدم بتتعمل escape
_WRAP_OPEN = '<div style="font-family: Arial; direction: ltr; text-align: left;">'
_LTR = 'style="direction: ltr; unicode-bidi: embed;"'


def _student_code_html(student_code):
    if not student_code:
        return ""
    return f"<p><b>Student code:</b> <span {_LTR}>{html.escape(student_code)}</span></p>"


def _reset_link(email):
    """رابط إعادة تعيين كلمة المرور الموقّع، أو '' لو عنوان الخدمة العام مش مضبوط"""
    if not PUBLIC_BASE_URL or not WEBHOOK_SECRET:
        return ""
    token = create_token(WEBHOOK_SECRET, email, RESET_LINK_MINUTES * 60)
    return f"{PUBLIC_BASE_URL}/reset-password?t={token}"


def _exists_body(first_name, student_code, reset_url=""):
    if reset_url:
        forgot_html = (
            "<p>Forgot your password? "
            f'<a href="{html.escape(reset_url, quote=True)}">Click here</a> '
            f"to get a new temporary password by email (the link is valid for {RESET_LINK_MINUTES} minutes).</p>"
        )
    else:
        forgot_html = (
            '<p>Forgot your password? '
            '<a href="https://learn.fajr.com/login/forgot_password.php">Click here</a></p>'
        )
    return f"""
    {_WRAP_OPEN}
        <h2>Hello {html.escape(first_name)},</h2>
        <p>You are already registered at <b>Fajr Online</b>.</p>
        {_student_code_html(student_code)}
        <p>You can log in here:
        <a href="https://learn.fajr.com">learn.fajr.com</a></p>
        {forgot_html}
        <p>If you have any problem, contact us at info@fajr.com</p>
    </div>
    """


def _reset_password_body(first_name, username, password):
    change_note = (
        "<p>You will be asked to change your password the first time you log in.</p>" if FORCE_PASSWORD_CHANGE else ""
    )
    return f"""
    {_WRAP_OPEN}
        <h2>Hello {html.escape(first_name)},</h2>
        <p>Your <b>Fajr Online</b> password has been reset.</p>
        <p><b>Username:</b> <span {_LTR}>{html.escape(username)}</span></p>
        <p><b>New password:</b> <span {_LTR}>{html.escape(password)}</span></p>
        {change_note}
        <p><b>Login link:</b>
        <a href="https://learn.fajr.com">learn.fajr.com</a></p>
        <p>If you did not ask for this, contact us at info@fajr.com</p>
    </div>
    """


def _welcome_body(first_name, email, password, student_code, placement_slot, requested_course=""):
    if requested_course and not placement_slot:
        # جاي من فورم 8 (التسجيل في كورس): مفيش موعد اختبار، الفريق بيتواصل معاه
        placement_html = (
            f"<p>Requested course: <b><span {_LTR}>{html.escape(requested_course)}</span></b></p>"
            "<p>Our team will contact you to arrange your placement test.</p>"
        )
    elif placement_slot:
        placement_html = (
            f"<p>Your placement test time: "
            f"<b><span {_LTR}>{html.escape(placement_slot)}</span></b></p>"
        )
    else:
        placement_html = "<p>Your placement test time: as selected in the registration form.</p>"

    change_note = (
        "<p>You will be asked to change your password the first time you log in.</p>" if FORCE_PASSWORD_CHANGE else ""
    )

    return f"""
    {_WRAP_OPEN}
        <h2>Hello {html.escape(first_name)},</h2>
        <p>You have been successfully registered at <b>Fajr Online</b>!</p>
        <hr>
        {_student_code_html(student_code)}
        <h3>Your login details:</h3>
        <p><b>Username:</b> <span {_LTR}>{html.escape(email)}</span></p>
        <p><b>Password:</b> <span {_LTR}>{html.escape(password)}</span></p>
        {change_note}
        <p><b>Login link:</b>
        <a href="https://learn.fajr.com">learn.fajr.com</a></p>
        <hr>
        {placement_html}
        <p>If you have any questions, contact us at info@fajr.com</p>
    </div>
    """


def _public_odoo(odoo_result):
    """نتيجة Odoo المسموح بإرجاعها للمستدعي (بدون نصوص الأخطاء الداخلية)"""
    return {
        "success": bool(odoo_result.get("success")),
        "already_existed": bool(odoo_result.get("already_existed")),
        "odoo_student_id": odoo_result.get("odoo_student_id"),
        # كود الطالب: ووردبريس بيحفظه على حساب الطالب الجديد (كل التعاملات بالكود)
        "student_code": odoo_result.get("gr_no") or "",
    }


ONSITE_BRANCH_NAMES = {"NCR": "Nasr City", "HAY8": "Hay El Thamen (8th District)", "DOK": "Dokki", "MAD": "Maadi"}


def _onsite_body(first_name, student_code, branch, shared_email=False):
    return f"""
    {_WRAP_OPEN}
        <h2>Hello {html.escape(first_name)},</h2>
        <p>Thank you for registering at <b>Fajr Center for Arabic Language</b>,
        {html.escape(ONSITE_BRANCH_NAMES.get(branch, branch))} branch.</p>
        {_student_code_html(student_code)}
        <p>Our team at the branch will contact you soon to complete your registration
        (placement test, class schedule and fees).</p>
        {_onsite_account_html(shared_email)}
        <p>If you have any questions, contact us at info@fajr.com</p>
    </div>
    """


def _onsite_account_html(shared_email):
    if shared_email:
        # طالب تاني على نفس الإيميل (أخ مثلا): الحساب على الموقع موجود، والطالب الجديد بيظهر فيه بزر باسمه
        return ("<p>This email address is already used by another student at Fajr. Log in to your account on "
                "<a href=\"https://fajr.com/student-portal/\">fajr.com</a> with this email: each student has their own "
                "button at the top of the Student Portal. No account yet? You will receive an email to set its password.</p>")
    return ("<p>You will also receive an email to set the password of your account on "
            "<a href=\"https://fajr.com/student-portal/\">fajr.com</a>: there you can follow your classes, results and invoices.</p>")


_ATTACHMENT_NAME_RE = re.compile(r"^[\w .()\-]{1,80}\.(jpe?g|png|webp|gif|pdf|heic)$", re.I)


def _clean_attachments(raw):
    """ملفات فورم القبول (صورة شخصية، جواز...): لحد 4 ملفات، اسم وامتداد معروف، وbase64 سليم لحد 8 ميجا"""
    files = []
    for item in (raw if isinstance(raw, list) else [])[:4]:
        if not isinstance(item, dict):
            continue
        name, data_b64 = _s(item.get("name"))[:90], str(item.get("data") or "")
        if not _ATTACHMENT_NAME_RE.match(name) or not data_b64 or len(data_b64) > 11_200_000:
            logger.warning("Registration: an attachment was skipped (name or size not accepted)")
            continue
        try:
            base64.b64decode(data_b64, validate=True)
        except (ValueError, binascii.Error):
            logger.warning("Registration: an attachment was skipped (bad data)")
            continue
        files.append({"name": name, "data": data_b64})
    return files


def _register_onsite(data, first_name, last_name, arabic_name, mobile, email, birth_date, gender):
    """
    تسجيل أونسايت: الطالب بيتعمل في Odoo بس، في الفرع اللي اختاره في فورم القبول (والكود بيطلع حسب الفرع)،
    وإيميل ترحيب فيه الكود. من غير Moodle. فرع ناقص أو مش معروف = مايتسجلش (القسم يسجله يدويًا زي الأول).
    """
    branch, student = _onsite_student(data, first_name, last_name, arabic_name, mobile, email, birth_date, gender)
    if not student:
        logger.warning("Skipped: on-site submission without a valid branch (value=%r) - handled manually", branch[:20])
        return jsonify({"status": "skipped", "reason": "onsite_branch_missing"}), 200
    warnings = []
    try:
        odoo_result = create_odoo_student(student)
    except Exception:
        logger.exception("Odoo call crashed")
        odoo_result = {"success": False}
    if odoo_result.get("success"):
        logger.info("Odoo: on-site student %s (id=%s, branch %s)",
                    "already existed" if odoo_result.get("already_existed") else "created",
                    odoo_result.get("odoo_student_id"), branch)
    else:
        logger.error("Odoo failed (on-site, branch %s): %s", branch, odoo_result.get("error"))
        warnings.append("odoo_failed")
        if odoo_result.get("retryable"):
            _schedule_odoo_retry(email, student, 1)
        _alert_odoo_failure(student, "On-site (" + ONSITE_BRANCH_NAMES.get(branch, branch) + ")", odoo_result)
    code = odoo_result.get("gr_no") or ""
    if odoo_result.get("success") and not odoo_result.get("already_existed"):
        if not send_email(email, first_name, "Welcome to Fajr Center - your registration", _onsite_body(first_name, code, branch, odoo_result.get("shared_email"))):
            warnings.append("email_failed")
    status = "onsite" if odoo_result.get("success") else "partial"
    return _response(status, warnings, None, odoo_result)


def _passport_fields(data):
    """رقم الجواز وتاريخ انتهائه من الفورم (الطالب أكّدهم بعد القراءة من صورة الجواز)"""
    return {"passport_no": _s(data.get("passport_no"))[:30], "passport_expiry": _s(data.get("passport_expiry"))[:30]}


def _online_student(first_name, last_name, arabic_name, mobile, email, birth_date, gender, nationality):
    return {
        "first_name": first_name,
        "last_name": last_name,
        "arabic_name": arabic_name,
        "mobile": mobile,
        "email": email,
        "birth_date": birth_date,
        "gender": gender,
        "nationality": nationality,
    }


def _onsite_student(data, first_name, last_name, arabic_name, mobile, email, birth_date, gender):
    """(الفرع، بيانات الطالب لـ Odoo). فرع ناقص أو مش معروف = (القيمة اللي وصلت، None)"""
    branch = _s(data.get("branch")).upper()
    if not branch and _s(data.get("in_egypt")).lower().startswith("no"):
        branch = "NCR"  # تسجيل مبدئي من بلده: مفيش فرع مختار، فبيتسجل على مدينة نصر (الموظفين يغيّروه بعدين)
    if branch not in odoo_service.ONSITE_BRANCH_IDS:
        return branch, None
    address = data.get("address") if isinstance(data.get("address"), dict) else {}
    return branch, {"first_name": first_name, "last_name": last_name, "arabic_name": arabic_name, "mobile": mobile,
                    "email": email, "birth_date": birth_date, "gender": gender, "onsite_branch": branch,
                    "nationality": _s(data.get("nationality"))[:60],
                    "address": {k: _s(address.get(k))[:120] for k in ("street", "street2", "city", "state", "zip") if _s(address.get(k))},
                    "attachments": _clean_attachments(data.get("attachments")), **_passport_fields(data)}


def _alert_body(student, mode, odoo_result, note):
    if odoo_result.get("retryable"):
        reason = "Odoo was slow or unavailable at that moment."
    else:
        reason = "Odoo refused the data."
    detail = str(odoo_result.get("error") or "")[:400]
    rows = [("Name", f"{student.get('first_name', '')} {student.get('last_name', '')}".strip()),
            ("Email", student.get("email", "")), ("Mobile", student.get("mobile", "")), ("Study mode", mode),
            ("Reason", reason)]
    if detail:
        rows.append(("Odoo message", detail))
    table = "".join(f"<tr><td style='padding:4px 10px 4px 0'><b>{html.escape(k)}</b></td>"
                    f"<td {_LTR}>{html.escape(str(v))}</td></tr>" for k, v in rows)
    return f"""
    {_WRAP_OPEN}
        <h3>A registered student was not created in Odoo</h3>
        <table>{table}</table>
        <p>{html.escape(note)}</p>
        <p>WordPress: Fajr Portal &rarr; Odoo sync shows every waiting student, with a "Retry now" button.</p>
    </div>
    """


def _alert_odoo_failure(student, mode, odoo_result, note=None):
    """إيميل للفريق (في الخلفية عشان الرد على ووردبريس مايتأخرش). من غير إيميل مضبوط: لوج بس"""
    if not ODOO_ALERT_EMAIL:
        logger.warning("Odoo failure alert not sent: ODOO_ALERT_EMAIL / TEAM_COPY_EMAIL is not set")
        return
    if note is None:
        note = ("The registration itself went through (the student got the welcome email, without a student code). "
                "WordPress retries automatically and emails the student code once the student is in Odoo.")
    body = _alert_body(student, mode, odoo_result, note)
    threading.Thread(target=send_email, args=(ODOO_ALERT_EMAIL, "Fajr team", "Odoo: student not created", body),
                     kwargs={"team_copy": False}, daemon=True).start()


def _code_body(first_name, student_code):
    return f"""
    {_WRAP_OPEN}
        <h2>Hello {html.escape(first_name)},</h2>
        <p>Your registration at <b>Fajr Online</b> is complete. Here is your student code:</p>
        {_student_code_html(student_code)}
        <p>Please keep it: you need it for payments and when you contact us.</p>
        <p>You can see your schedule, grades, payments and requests in the Student Portal:
        <a href="https://fajr.com/student-portal/">fajr.com/student-portal</a></p>
        <p>If you have any questions, contact us at info@fajr.com</p>
    </div>
    """


def _response(status, warnings, user_id, odoo_result):
    body = {"status": status, "user_id": user_id, "odoo": _public_odoo(odoo_result)}
    if warnings:
        body["warnings"] = warnings
    return jsonify(body)


# ----- إعادة تعيين كلمة المرور (الرابط اللي في إيميل الطالب المسجل سابقًا) -----
# الحالة في الذاكرة بس (كل worker له نسخته): الرابط موقّع ومؤقت، والـ nonce والـ cooldown
# طبقة إضافية ضد تكرار الاستخدام. كلمة المرور الجديدة بتتبعت بالإيميل لصاحب الحساب بس
# ومابتتعرضش في الصفحة ولا بتتسجل في اللوج.
_reset_lock = threading.Lock()
_used_reset_nonces = {}  # nonce -> وقت انتهاء الرابط
_last_reset = {}         # email -> وقت آخر إعادة تعيين


def _purge_reset_state(now):
    for nonce, expires in list(_used_reset_nonces.items()):
        if expires < now:
            del _used_reset_nonces[nonce]
    for email, stamp in list(_last_reset.items()):
        if now - stamp > RESET_COOLDOWN_MINUTES * 60:
            del _last_reset[email]


def _reset_password_for(email):
    """
    ينفذ إعادة التعيين فعليًا. بيرجع واحدة من:
    ok | contact (مينفعش أوتوماتيك) | unavailable (Moodle مش شغال) | email_failed
    """
    try:
        found = moodle_call("core_user_get_users", {
            "criteria[0][key]": "email",
            "criteria[0][value]": email,
        })
    except MoodleError as exc:
        logger.error("Password reset: Moodle lookup failed: %s", exc)
        return "unavailable"

    matches = _exact_matches(found, email)
    if len(matches) != 1:
        # صفر حسابات، أو أكتر من حساب بنفس الإيميل: مانخمنش أنهي حساب نغير باسورده
        logger.warning("Password reset refused: %d Moodle account(s) match the email", len(matches))
        return "contact"

    user = matches[0]
    user_id = user.get("id")
    if user_id is None or user.get("suspended") or user.get("auth", "manual") != "manual":
        logger.warning("Password reset refused for user id=%s (suspended or not a manual account)", user_id)
        return "contact"

    password = generate_password()
    params = {"users[0][id]": user_id, "users[0][password]": password}
    if FORCE_PASSWORD_CHANGE:
        params["users[0][preferences][0][type]"] = "auth_forcepasswordchange"
        params["users[0][preferences][0][value]"] = "1"
    try:
        moodle_call("core_user_update_users", params)
    except MoodleError as exc:
        logger.error("Password reset: Moodle update failed (user id=%s): %s", user_id, exc)
        return "unavailable"
    logger.info("Password reset: Moodle password changed (user id=%s)", user_id)

    first_name = _s(user.get("firstname")) or "there"
    body = _reset_password_body(first_name, _s(user.get("username")) or email, password)
    # بدون نسخة للفريق: الإيميل ده فيه كلمة المرور
    for _attempt in (1, 2):
        if send_email(email, first_name, "Your Fajr Online password has been reset", body, team_copy=False):
            return "ok"
    logger.error(
        "Password reset: the email could not be sent (user id=%s) - the Moodle password WAS changed", user_id
    )
    return "email_failed"


_RESET_CSS = (
    "body{font-family:Arial,sans-serif;background:#f4f6f8;margin:0;padding:24px;color:#222}"
    ".card{max-width:460px;margin:40px auto;background:#fff;border-radius:10px;padding:28px;"
    "box-shadow:0 2px 8px rgba(0,0,0,.08)}"
    "h1{font-size:20px;margin:0 0 12px}p{line-height:1.5}"
    "button{background:#1a7f5a;color:#fff;border:0;border-radius:6px;padding:12px 20px;"
    "font-size:16px;cursor:pointer}"
)


def _reset_page(title, message, status=200, token=None):
    """صفحة بسيطة بالإنجليزي. الـ token (لو موجود) بيتحط في فورم POST بزرار تأكيد"""
    form = ""
    if token:
        form = (
            '<form method="post" action="/reset-password">'
            f'<input type="hidden" name="t" value="{html.escape(token, quote=True)}">'
            '<button type="submit">Send me a new password</button></form>'
        )
    page = (
        '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        '<meta name="viewport" content="width=device-width, initial-scale=1">'
        '<meta name="robots" content="noindex">'
        f"<title>{html.escape(title)}</title><style>{_RESET_CSS}</style></head>"
        f'<body><div class="card"><h1>{html.escape(title)}</h1><p>{message}</p>{form}</div></body></html>'
    )
    response = Response(page, status=status, mimetype="text/html")
    response.headers["Cache-Control"] = "no-store"
    response.headers["Referrer-Policy"] = "no-referrer"
    response.headers["X-Content-Type-Options"] = "nosniff"
    response.headers["X-Frame-Options"] = "DENY"
    response.headers["Content-Security-Policy"] = (
        "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'"
    )
    return response


# =====================================================================
# Routes
# =====================================================================
@app.route("/health", methods=["GET"])
def health():
    return jsonify({"status": "ok"}), 200


@app.route("/webhook", methods=["POST"])
def webhook():
    # ---- 1) الحماية (إلزامية) ----
    if not WEBHOOK_SECRET:
        logger.error("WEBHOOK_SECRET is not configured - rejecting request")
        return jsonify({"status": "error", "message": "server_not_configured"}), 503
    if not _is_authorized():
        # بنسجل الرفض (بدون القيمة المرسلة) عشان نعرف لو الـ secret في WordPress مختلف عن Render
        logger.warning("Rejected: missing or invalid webhook token (compare WEBHOOK_SECRET in WordPress and Render)")
        return jsonify({"status": "forbidden"}), 403

    # ---- 2) قراءة البيانات ----
    data = request.get_json(silent=True)
    if not isinstance(data, dict):
        data = request.form.to_dict()
    # بنسجل أسماء الحقول فقط (بدون بيانات الطالب)
    # الحقل الفاضي بيوصل كمفتاح بدون قيمة، فنفصله عشان مايبانش كأنه اتبعت
    filled = sorted(k for k, v in data.items() if v not in ("", None, [], {}))
    empty = sorted(k for k in data if k not in filled)
    logger.info("Webhook received, fields: %s, empty: %s", filled, empty)

    # ---- 3) نوع الدراسة: أونلاين (Odoo + Moodle) أو أونسايت (Odoo بس، في الفرع اللي اختاره) ----
    raw_mode = _first_value(data, STUDY_MODE_KEYS)
    study_mode = classify_study_mode(raw_mode)
    if study_mode is None:
        reason = "study_mode_unrecognized" if raw_mode else "study_mode_missing"
        logger.error("Rejected: %s (value=%r)", reason, raw_mode[:40])
        return jsonify({"status": "error", "message": reason}), 400

    # ---- 4) تنظيف البيانات ----
    first_name = _s(data.get("first_name"))
    last_name = _s(data.get("last_name"))
    email = _s(data.get("email")).lower()
    gender = _s(data.get("gender"))
    arabic_name = _s(data.get("arabic_name"))
    mobile = _s(data.get("mobile"))
    birth_date = _s(data.get("birth_date")) or _s(data.get("date_of_birth"))
    placement_slot = _first_value(data, PLACEMENT_KEYS)

    if not EMAIL_RE.match(email):
        logger.error("Rejected: missing or invalid email")
        return jsonify({"status": "error", "message": "a valid email is required"}), 400

    if study_mode == "onsite":
        return _register_onsite(data, first_name, last_name, arabic_name, mobile, email, birth_date, gender)
    nationality = _s(data.get("nationality"))[:60]

    warnings = []

    # ---- 5) Odoo: إنشاء/تأكيد الطالب ----
    # بيحصل بغض النظر عن حالة الطالب في Moodle (وجوده في Moodle مش معناه إنه في Odoo)
    # خطأ Odoo مايوقفش التسجيل في Moodle، بس بيظهر في warnings واللوج
    odoo_student = _online_student(first_name, last_name, arabic_name, mobile, email, birth_date, gender, nationality)
    odoo_student.update(_passport_fields(data))
    try:
        odoo_result = create_odoo_student(odoo_student)
    except Exception:
        logger.exception("Odoo call crashed")
        odoo_result = {"success": False}

    if odoo_result.get("success"):
        if odoo_result.get("already_existed"):
            logger.info("Odoo: student already existed (id=%s)", odoo_result.get("odoo_student_id"))
        else:
            logger.info("Odoo: student created (id=%s)", odoo_result.get("odoo_student_id"))
    else:
        logger.error("Odoo failed: %s", odoo_result.get("error"))
        warnings.append("odoo_failed")
        if odoo_result.get("retryable"):  # Odoo واقع/مشغول: هنعيد المحاولة بعد شوية
            _schedule_odoo_retry(email, odoo_student, 1)
        # ووردبريس كمان بيحط الطالب في طابور إعادة المحاولة (بيفضل محفوظ لو الخدمة اتعمل لها restart)
        _alert_odoo_failure(odoo_student, "Online", odoo_result)

    student_code = odoo_result.get("gr_no") or ""

    # ---- 6) Moodle: هل الطالب موجود؟ ----
    # لو البحث نفسه فشل مانكملش (مانفترضش إن الطالب مش موجود)
    try:
        found = moodle_call("core_user_get_users", {
            "criteria[0][key]": "email",
            "criteria[0][value]": email,
        })
    except MoodleError as exc:
        logger.error("Moodle lookup failed: %s", exc)
        return jsonify({"status": "error", "message": "moodle_unavailable"}), 502

    existing_user = _find_exact_user(found, email)
    if existing_user:
        user_id = existing_user["id"]
        logger.info("Moodle: user already exists (id=%s)", user_id)
        if not send_email(email, first_name, "You are already registered at Fajr Online",
                          _exists_body(first_name, student_code, _reset_link(email))):
            warnings.append("email_failed")
        return _response("exists", warnings, user_id, odoo_result)

    # ---- 7) Moodle: إنشاء مستخدم جديد ----
    password = generate_password()
    user_payload = {
        "users[0][firstname]": first_name,
        # Moodle بيرفض اسم عائلة فاضي (فورم 8 فيها اسم واحد ساعات)
        "users[0][lastname]": last_name or "-",
        "users[0][email]": email,
        "users[0][username]": email,
        "users[0][password]": password,
    }
    if FORCE_PASSWORD_CHANGE:
        user_payload["users[0][preferences][0][type]"] = "auth_forcepasswordchange"
        user_payload["users[0][preferences][0][value]"] = "1"

    try:
        created = moodle_call("core_user_create_users", user_payload)
    except MoodleError as exc:
        logger.error("Moodle user creation failed: %s", exc)
        return jsonify({"status": "error", "message": "moodle_create_failed"}), 400

    if not isinstance(created, list) or not created:
        logger.error("Moodle user creation returned an unexpected response")
        return jsonify({"status": "error", "message": "moodle_create_failed"}), 400

    user_id = created[0]["id"]
    logger.info("Moodle: new user created (id=%s)", user_id)

    # ---- 8) التسجيل في كورس تحديد المستوى ----
    try:
        moodle_call("enrol_manual_enrol_users", {
            "enrolments[0][roleid]": MOODLE_STUDENT_ROLE_ID,
            "enrolments[0][userid]": user_id,
            "enrolments[0][courseid]": MOODLE_COURSE_ID,
        })
        logger.info("Moodle: enrolled in the placement course")
    except MoodleError as exc:
        logger.error("Moodle enrolment failed (user id=%s): %s", user_id, exc)
        warnings.append("enrol_failed")

    # ---- 9) الإضافة للـ Group حسب الجنس ----
    group_id = {
        "male": MOODLE_GROUP_MALE,
        "female": MOODLE_GROUP_FEMALE,
    }.get(normalize_gender(gender))

    if group_id is None:
        # مانحطش الطالب في مجموعة غلط: أحسن من مجموعة الإناث بالافتراض
        # بنسجل القيمة بصيغة ascii عشان الحروف الخفية (زي علامة RTL) تبان، ومقصوصة لـ 40 حرف
        logger.error(
            "Unrecognized gender value %s - user id=%s was NOT added to any group",
            ascii(gender[:40]), user_id,
        )
        warnings.append("gender_unknown")
    else:
        try:
            moodle_call("core_group_add_group_members", {
                "members[0][groupid]": group_id,
                "members[0][userid]": user_id,
            })
            logger.info("Moodle: added to group %s", group_id)
        except MoodleError as exc:
            logger.error("Moodle group assignment failed (user id=%s): %s", user_id, exc)
            warnings.append("group_failed")

    # ---- 10) إيميل الترحيب ----
    if not send_email(email, first_name, "Welcome to Fajr Online 🎉",
                      _welcome_body(first_name, email, password, student_code, placement_slot,
                                    _s(data.get("requested_course"))[:120])):
        # كلمة المرور مش متخزنة في أي مكان: لازم يعمل "نسيت كلمة المرور" أو يتم إعادة تعيينها
        warnings.append("email_failed")

    return _response("success" if not warnings else "partial", warnings, user_id, odoo_result)


@app.route("/webhook/odoo", methods=["POST"])
def webhook_odoo():
    """
    إعادة محاولة إنشاء طالب في Odoo بس (من غير Moodle ولا إيميل الترحيب). ووردبريس بيبعت نفس بيانات الفورم من طابور
    "Odoo sync" (الطالب اللي Odoo فشل معاه وقت التسجيل، أو استكمال التسجيلات القديمة). آمنة للتكرار: طالب موجود
    بنفس الإيميل = existed. طالب بنفس الاسم وتاريخ الميلاد بإيميل تاني (الإدارة غيرت إيميله) = possible_duplicate
    ومابيتعملش طالب جديد.
      notify=1          إيميل بكود الطالب لو اتعمل دلوقتي
      notify_existing=1 كمان لو كان موجود (الطلب الأصلي ممكن يكون عمله بعد مهلة الانتظار والطالب ماخدش الكود)
      final=1           آخر محاولة من ووردبريس: لو فشلت يتبعت تنبيه للفريق
    """
    if not WEBHOOK_SECRET:
        return jsonify({"status": "error", "message": "server_not_configured"}), 503
    if not _is_authorized():
        logger.warning("Rejected Odoo retry: missing or invalid webhook token")
        return jsonify({"status": "forbidden"}), 403
    data = request.get_json(silent=True)
    if not isinstance(data, dict):
        return jsonify({"status": "error", "message": "json_required"}), 400
    study_mode = classify_study_mode(_first_value(data, STUDY_MODE_KEYS))
    if study_mode is None:
        return jsonify({"status": "error", "message": "study_mode_unrecognized"}), 400
    first_name, last_name = _s(data.get("first_name")), _s(data.get("last_name"))
    email = _s(data.get("email")).lower()
    if not EMAIL_RE.match(email):
        return jsonify({"status": "error", "message": "a valid email is required"}), 400
    args = (first_name, last_name, _s(data.get("arabic_name")), _s(data.get("mobile")), email,
            _s(data.get("birth_date")) or _s(data.get("date_of_birth")), _s(data.get("gender")))
    if study_mode == "onsite":
        branch, student = _onsite_student(data, *args)
        if not student:
            return jsonify({"status": "skipped", "reason": "onsite_branch_missing"}), 200
        mode = "On-site (" + ONSITE_BRANCH_NAMES.get(branch, branch) + ")"
    else:
        branch, student = "", _online_student(*args, _s(data.get("nationality"))[:60])
        student.update(_passport_fields(data))
        mode = "Online"

    with _retry_lock:
        if email in _pending_odoo_retries:  # إعادة المحاولة اللي في الذاكرة لسه هتشتغل: مانعملش اتنين في نفس الوقت
            return jsonify({"status": "pending"}), 200
    try:
        renamed = odoo_service.find_renamed_student(student)
    except Exception as exc:
        logger.error("Odoo retry: duplicate check failed (%s)", type(exc).__name__)
        return jsonify({"status": "failed", "retryable": True, "error": "odoo_unavailable"}), 200
    if renamed:
        logger.warning("Odoo retry: same person already in Odoo under another email (id=%s) - not created", renamed["id"])
        return jsonify({"status": "possible_duplicate", "student_code": renamed.get("code") or ""}), 200

    try:
        odoo_result = create_odoo_student(student)
    except Exception:
        logger.exception("Odoo call crashed (retry)")
        odoo_result = {"success": False, "retryable": True}
    if not odoo_result.get("success"):
        logger.error("Odoo retry failed for %s: %s", _mask_email(email), odoo_result.get("error"))
        if data.get("final"):
            _alert_odoo_failure(student, mode, odoo_result,
                                note="WordPress stopped retrying this student. Please create the student in Odoo by hand, "
                                     "or fix the data and press Retry now.")
        error = "odoo_unavailable" if odoo_result.get("retryable") else str(odoo_result.get("error") or "odoo_error")[:300]
        return jsonify({"status": "failed", "retryable": bool(odoo_result.get("retryable")), "error": error}), 200

    created = not odoo_result.get("already_existed")
    code = odoo_result.get("gr_no") or ""
    notified = False
    if code and data.get("notify") and (created or data.get("notify_existing")):
        if study_mode == "onsite":
            notified = send_email(email, first_name, "Welcome to Fajr Center - your registration",
                                  _onsite_body(first_name, code, branch, odoo_result.get("shared_email")))
        else:
            notified = send_email(email, first_name, "Your Fajr Online student code", _code_body(first_name, code))
    logger.info("Odoo retry: student %s for %s (id=%s)%s", "created" if created else "already existed",
                _mask_email(email), odoo_result.get("odoo_student_id"), " - code emailed" if notified else "")
    return jsonify({"status": "created" if created else "existed", "odoo": _public_odoo(odoo_result),
                    "notified": notified}), 200


@app.route("/reset-password", methods=["GET", "POST"])
def reset_password():
    """
    GET: صفحة تأكيد بس (مفيهاش أي تغيير) عشان برامج فحص الروابط في الإيميل ماتشغلش إعادة التعيين.
    POST: بينفذ إعادة التعيين ويبعت كلمة المرور الجديدة بالإيميل لصاحب الحساب.
    """
    if not WEBHOOK_SECRET:
        return _reset_page("Service unavailable", "Please contact us at info@fajr.com.", 503)

    token = request.form.get("t", "") if request.method == "POST" else request.args.get("t", "")
    payload = verify_token(WEBHOOK_SECRET, token)
    invalid = (
        "This link is invalid, has expired, or has already been used. "
        "Please contact us at info@fajr.com and we will help you."
    )
    if payload is None:
        return _reset_page("Link not valid", invalid, 400)

    email, nonce = payload["e"], payload["n"]

    if request.method == "GET":
        with _reset_lock:
            if nonce in _used_reset_nonces:
                return _reset_page("Link not valid", invalid, 400)
        return _reset_page(
            "Reset your password",
            "Click the button below and we will email you a new temporary password. "
            "Your current password will stop working.",
            token=token,
        )

    # ---- POST ----
    now = time.time()
    with _reset_lock:
        _purge_reset_state(now)
        if nonce in _used_reset_nonces:
            return _reset_page("Link not valid", invalid, 400)
        if now - _last_reset.get(email, 0) < RESET_COOLDOWN_MINUTES * 60:
            logger.info("Password reset skipped: cooldown is active")
            return _reset_page(
                "Please check your email",
                "A new password was requested a moment ago. Check your inbox (and spam folder), "
                f"or try again in {RESET_COOLDOWN_MINUTES} minutes.",
                429,
            )
        _used_reset_nonces[nonce] = payload["x"]
        _last_reset[email] = now

    outcome = _reset_password_for(email)

    if outcome in ("unavailable", "email_failed"):
        # نسمح بمحاولة تانية بنفس الرابط (لسه صالح لحد انتهاء مدته)
        with _reset_lock:
            _used_reset_nonces.pop(nonce, None)
            _last_reset.pop(email, None)
        if outcome == "unavailable":
            return _reset_page(
                "Please try again later",
                "We could not reach the learning platform. Please try again in a few minutes "
                "or contact us at info@fajr.com.",
                503,
            )
        return _reset_page(
            "We could not send the email",
            "Please try again in a few minutes or contact us at info@fajr.com.",
            503,
        )
    if outcome == "contact":
        return _reset_page(
            "We could not reset this account automatically",
            "Please contact us at info@fajr.com and we will help you.",
            409,
        )
    return _reset_page(
        "Check your email",
        "We have sent a new temporary password to the email address of your account. "
        'Then log in at <a href="https://learn.fajr.com">learn.fajr.com</a>.',
    )


# =====================================================================
# بوابة الطالب - المرحلة 1 (عرض فقط)
# =====================================================================
def _portal_json(payload, status=200):
    response = jsonify(payload)
    response.status_code = status
    response.headers["Cache-Control"] = "no-store"
    return response


def _portal_courses(email, student_code=""):
    """
    كورسات Moodle بتاعة الطالب. بيرجع (courses, problem):
    courses = لستة (فاضية لو مفيش حساب Moodle، زي طلاب الأون سايت)، problem = None | "unavailable" | "ambiguous"
    لو كذا حساب Moodle على نفس الإيميل (إخوات): بنختار اللي idnumber بتاعه = كود الطالب، وإلا "ambiguous".
    """
    try:
        found = moodle_call("core_user_get_users", {
            "criteria[0][key]": "email",
            "criteria[0][value]": email,
        })
        matches = _exact_matches(found, email)
        if len(matches) > 1 and student_code:
            matches = [m for m in matches if _s(m.get("idnumber")) == student_code] or matches
        if len(matches) > 1:
            return None, "ambiguous"
        if not matches or matches[0].get("id") is None:
            return [], None
        enrolled = moodle_call("core_enrol_get_users_courses", {"userid": matches[0]["id"]})
    except MoodleError as exc:
        logger.error("Portal: Moodle lookup failed: %s", exc)
        return None, "unavailable"

    courses = []
    for course in enrolled if isinstance(enrolled, list) else []:
        if not isinstance(course, dict) or course.get("visible") in (0, False):
            continue
        progress = course.get("progress")
        courses.append({
            "id": course.get("id"),
            "name": _s(course.get("fullname")) or _s(course.get("shortname")),
            "progress": round(progress) if isinstance(progress, (int, float)) and not isinstance(progress, bool) else None,
            "completed": bool(course.get("completed")),
        })
    return courses, None


@app.route("/portal/me", methods=["GET"])
def portal_me():
    """
    بيانات الطالب اللي عامل تسجيل دخول على ووردبريس. ووردبريس بيستدعيها من السيرفر (مش من المتصفح)
    ومعاها X-Portal-Token. الطالب بيتحدد من الإيميل اللي في التوكن الموقّع فقط.
    """
    if not PORTAL_SECRET:
        logger.error("PORTAL_SECRET is not configured - the student portal is disabled")
        return _portal_json({"status": "error", "message": "server_not_configured"}, 503)
    claims = verify_portal_token(PORTAL_SECRET, request.headers.get("X-Portal-Token", ""))
    if claims is None or not EMAIL_RE.match(claims["e"]):
        logger.warning("Portal: rejected an invalid or expired token (compare PORTAL_SECRET in WordPress and the server)")
        return _portal_json({"status": "forbidden"}, 403)

    email = claims["e"]
    wanted = claims.get("c") or ""
    linked = claims.get("l") or []
    unavailable = []

    # الطلاب اللي الحساب يقدر يشوفهم: كل طلاب الإيميل نفسه (إخوات على إيميل واحد) + الأكواد المربوطة بكود تأكيد.
    # "c" بيختار واحد منهم بس، ومايدّيش صلاحية على كود مش في القائمة.
    try:
        students = find_students_for_portal(email)
        if linked:
            known = {item["odoo_id"] for item in students}
            students += [item for item in find_students_by_codes(linked) if item["odoo_id"] not in known]
    except Exception as exc:  # Odoo واقع أو مش مضبوط: بنعرض الباقي
        logger.error("Portal: Odoo lookup failed (%s)", type(exc).__name__)
        students = None
        unavailable.append("odoo")

    record = None
    if students:
        record = next((item for item in students if item["code"] and item["code"] == wanted), students[0])
    student = {key: record.get(key) for key in ("name", "code", "category", "gender", "branch")} if record else None
    odoo_sections = {"enrollments": None, "results": None, "invoices": None, "upcoming_fees": None, "credit": None}
    if record:
        loaders = {
            "enrollments": lambda: get_student_enrollments(record["odoo_id"]),
            "results": lambda: get_student_results(record["odoo_id"]),
            "invoices": lambda: get_student_invoices(record["odoo_id"], record.get("partner_id")),
            "upcoming_fees": lambda: get_student_upcoming_fees(record["odoo_id"]),
            "credit": lambda: odoo_service.get_student_credit(record.get("partner_id")),
        }
        for name, load in loaders.items():
            try:
                odoo_sections[name] = load()
            except Exception as exc:  # قسم واحد فشل: الباقي بيتعرض، والقسم ده null
                logger.error("Portal: Odoo %s failed (%s)", name, type(exc).__name__)
                if "odoo" not in unavailable:
                    unavailable.append("odoo")
    elif students is not None:
        odoo_sections = {"enrollments": [], "results": [], "invoices": [], "upcoming_fees": [], "credit": []}

    # Moodle مافيهوش كود الطالب: بندور بإيميل الطالب في Odoo (اللي اتعمل بيه حساب Moodle)، وإلا بإيميل ووردبريس
    moodle_email = (record.get("email") if record else "") or email
    courses, problem = _portal_courses(moodle_email, record["code"] if record else "")
    if problem == "ambiguous":  # كذا حساب Moodle على الإيميل ومش عارفين أنهي: مابنعرضش القسم
        logger.info("Portal: several Moodle accounts share the email %s", _mask_email(moodle_email))
        courses = None
    if problem == "unavailable":
        unavailable.append("moodle")

    if students is None and problem == "unavailable":  # مفيش أي مصدر رد
        return _portal_json({"status": "error", "message": "unavailable"}, 503)
    if not unavailable and student is None and not courses:
        logger.info("Portal: no Odoo student and no Moodle courses for %s", _mask_email(email))
        return _portal_json({"status": "not_linked"}, 404)

    logger.info("Portal: served %s (wp user %s, %d student(s))", _mask_email(email), claims["u"], len(students or []))
    return _portal_json({
        "status": "ok",
        # كل الطلاب اللي الحساب يقدر يشوفهم (للكبسولات)، والمختار منهم في "student"
        "students": [{key: item.get(key) for key in ("name", "code", "category", "gender", "branch")} for item in students or []],
        "student": student,
        **odoo_sections,
        "moodle_courses": courses,
        "unavailable": unavailable,
    })


# =====================================================================
# ربط طالب تاني بالحساب (ولي أمر لطفل بإيميل مختلف) بكود تأكيد على إيميل الطالب في Odoo
# =====================================================================
LINK_COOLDOWN_SECONDS = _int_env("LINK_COOLDOWN_SECONDS", "120")  # أقل فترة بين كودين لنفس الطالب
LINK_MAX_TRIES = _int_env("LINK_MAX_TRIES", "3")                    # محاولات لكل تحدي، ولكل طالب في 24 ساعة
# معلومات من حساب الطالب في Odoo للتأكيد لو مالوش إيميل (أو إيميله غلط)، بالترتيب. اللي مش موجود في Odoo بيتساب.
# الطالب بيكتب القيمة، والنظام مابيعرضهاش. الجنسية مش منهم (سهل تخمينها).
LINK_VERIFY_FIELDS = [f.strip() for f in os.getenv("LINK_VERIFY_FIELDS", "mobile,birth_date,passport_no,passport,passport_number").split(",")
                      if f.strip()]
_link_lock = threading.Lock()
_last_link_otp = {}    # كود الطالب -> وقت آخر إرسال
_link_attempts = {}    # nonce التحدي -> عدد المحاولات الغلط


def _portal_claims():
    if not PORTAL_SECRET:
        return None, _portal_json({"status": "error", "message": "server_not_configured"}, 503)
    claims = verify_portal_token(PORTAL_SECRET, request.headers.get("X-Portal-Token", ""))
    if claims is None or not EMAIL_RE.match(claims["e"]):
        return None, _portal_json({"status": "forbidden"}, 403)
    return claims, None


def _link_otp_body(otp, account_email):
    return f"""{_WRAP_OPEN}
        <h2>Fajr Student Portal</h2>
        <p>Your verification code is:</p>
        <p style="font-size: 28px; font-weight: bold; letter-spacing: 6px;"><span {_LTR}>{html.escape(otp)}</span></p>
        <p>Someone signed in as <b><span {_LTR}>{html.escape(_mask_email(account_email))}</span></b> asked to see this
        student's data in the Fajr Student Portal (for example a parent). Give them this code only if you agree.
        It is valid for 15 minutes.</p>
        <p>If you did not expect this, you can ignore this email. Questions: info@fajr.com</p>
    </div>"""


_link_failures = {}  # كود الطالب -> أوقات المحاولات الغلط (آخر 24 ساعة)
_student_fields = None
_ARABIC_DIGITS = str.maketrans("٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹", "01234567890123456789")


def _normalize_answer(method, value):
    """توحيد الإجابة والقيمة اللي في Odoo بنفس الطريقة قبل المقارنة"""
    text = str(value or "").translate(_ARABIC_DIGITS).strip()
    if method in ("email", "otp"):
        return re.sub(r"\D", "", text)
    if method == "mobile":
        digits = re.sub(r"\D", "", text)
        return digits[-9:] if len(digits) >= 7 else ""  # من غير كود الدولة والصفر الأول
    if method == "birth_date":
        return odoo_service._normalize_date(text) or ""
    return re.sub(r"[^0-9A-Za-z]", "", text).upper()


_PLACEHOLDER_DATES = {"2000-01-01", "1900-01-01", "1970-01-01"}


def _usable_answers(method, raw):
    """
    القيم المقبولة من خانة في Odoo (بعد التوحيد)، من غير القيم الوهمية: خانة الموبايل ممكن فيها رقمين، وتاريخ
    الميلاد 2000-01-01 قيمة افتراضية، والجواز ساعات "@" أو "000000".
    """
    text = str(raw or "").translate(_ARABIC_DIGITS)
    if method == "mobile":
        found = set()
        for piece in re.split(r"[/,;|\\]|\s[-–]\s|\bor\b|\sو\s", text):  # الفواصل بين رقمين
            digits = re.sub(r"\D", "", piece)
            if 8 <= len(digits) <= 13:
                found.add(digits)
            elif len(digits) > 13:  # رقمين لازقين في بعض (22 أو 23 رقم)
                for cut in range(10, 14):
                    if 10 <= len(digits) - cut <= 13:
                        found.update((digits[:cut], digits[cut:]))
        return sorted({_normalize_answer("mobile", n) for n in found} - {""})
    value = _normalize_answer(method, text)
    if method == "birth_date":
        return [value] if value and value not in _PLACEHOLDER_DATES else []
    if len(value) < 5 or len(set(value)) < 3:  # جواز: قصير أو كله نفس الرقم = مش حقيقي
        return []
    return [value]


def _verify_method(models, uid, student_id):
    """أول معلومة موجودة فعلًا في حساب الطالب من LINK_VERIFY_FIELDS: (طريقة التأكيد، القيم المقبولة) أو (None, [])"""
    global _student_fields
    if _student_fields is None:  # أسماء حقول op.student (مرة واحدة لكل عملية)
        _student_fields = set(models.execute_kw(odoo_service.ODOO_DB, uid, odoo_service.ODOO_PASSWORD, "op.student",
                                                "fields_get", [], {"attributes": ["type"]}))
    wanted = [f for f in LINK_VERIFY_FIELDS if f in _student_fields]
    if not wanted:
        return None, []
    row = models.execute_kw(odoo_service.ODOO_DB, uid, odoo_service.ODOO_PASSWORD, "op.student", "read",
                            [[student_id]], {"fields": wanted})
    row = row[0] if row else {}
    for field in wanted:
        method = "mobile" if field == "mobile" else ("birth_date" if field == "birth_date" else "passport")
        values = _usable_answers(method, row.get(field))
        if values:
            return method, values
    return None, []


def _resolve_link_code(models, uid, typed):
    """كود الطالب الكامل، أو المسلسل بس (الأرقام اللي في آخر الكود، زي 37699 أو 037699). بيرجع صفوف op.student"""
    serial = re.sub(r"\s+", "", typed).translate(_ARABIC_DIGITS)
    if re.fullmatch(r"\d{3,8}", serial):
        rows = models.execute_kw(odoo_service.ODOO_DB, uid, odoo_service.ODOO_PASSWORD, "op.student", "search_read",
                                 [[[odoo_service.STUDENT_CODE_FIELD, "ilike", serial.lstrip("0") or "0"]]],
                                 {"fields": ["id", odoo_service.STUDENT_CODE_FIELD], "limit": 50})
        matches = []
        for row in rows:
            tail = re.search(r"(\d+)\s*$", row.get(odoo_service.STUDENT_CODE_FIELD) or "")
            if tail and int(tail.group(1)) == int(serial):
                matches.append(row)
        return matches
    return payments_service._find_students_by_code(models, uid, typed)


def _link_locked(code, now):
    """3 محاولات غلط لنفس الطالب في 24 ساعة = لازم موافقة الإدارة"""
    with _link_lock:
        recent = [t for t in _link_failures.get(code, []) if now - t < 86400]
        _link_failures[code] = recent
        return len(recent) >= LINK_MAX_TRIES


def _link_failed(code, now):
    with _link_lock:
        _link_failures.setdefault(code, []).append(now)


@app.route("/portal/link/start", methods=["POST"])
def portal_link_start():
    """
    الحساب عايز يضيف طالب بكوده. بنبعت كود تأكيد من 6 أرقام لإيميل الطالب في Odoo، ونرجع تحدي موقّع لووردبريس.
    الطالب مابيتربطش إلا لما صاحب الحساب يدخل الكود (/portal/link/confirm).
    """
    claims, error = _portal_claims()
    if error:
        return error
    data = request.get_json(silent=True) or {}
    typed = re.sub(r"\s+", " ", _s(data.get("code")))[:80]
    mode = "other" if _s(data.get("mode")) == "other" else "email"  # other = الإيميل مش متاح: نتأكد بمعلومة تانية
    if len(typed) < 3:
        return _portal_json({"status": "error", "message": "bad_code"}, 400)
    try:
        uid, models = odoo_service._get_connection()
        rows = _resolve_link_code(models, uid, typed)
        matches = find_students_for_portal("", code=rows[0][odoo_service.STUDENT_CODE_FIELD]) if len(rows) == 1 else []
    except Exception as exc:
        logger.error("Portal link: Odoo lookup failed (%s)", type(exc).__name__)
        return _portal_json({"status": "error", "message": "unavailable"}, 503)
    if len(matches) != 1:
        return _portal_json({"status": "not_found"}, 404)
    student = matches[0]
    if student["email"] and student["email"] == claims["e"]:
        return _portal_json({"status": "already", "code": student["code"]})  # نفس الإيميل: ظاهر أصلًا
    now = time.time()
    if _link_locked(student["code"], now):
        logger.info("Portal link: student locked after wrong tries, wp user %s needs approval", claims["u"])
        return _portal_json({"status": "needs_approval", "code": student["code"], "reason": "locked"})

    if mode == "email" and EMAIL_RE.match(student["email"] or ""):
        with _link_lock:
            if now - _last_link_otp.get(student["code"], 0) < LINK_COOLDOWN_SECONDS:
                return _portal_json({"status": "cooldown"}, 429)
            _last_link_otp[student["code"]] = now
            for key in [k for k, t in _last_link_otp.items() if now - t > 3600]:
                del _last_link_otp[key]
        otp = f"{secrets.randbelow(1_000_000):06d}"
        if not send_email(student["email"], student["name"], "Your Fajr Student Portal verification code",
                          _link_otp_body(otp, claims["e"]), team_copy=False):
            return _portal_json({"status": "error", "message": "email_failed"}, 502)
        logger.info("Portal link: code sent to %s for wp user %s", _mask_email(student["email"]), claims["u"])
        return _portal_json({
            "status": "sent",
            "challenge": create_link_challenge(PORTAL_SECRET, student["code"], claims["u"], otp),
            "email_hint": _mask_email(student["email"]),
        })

    # مالوش إيميل صالح (أو الإيميل مش متاح): معلومة من حسابه في Odoo يكتبها، وإلا موافقة الإدارة
    try:
        method, expected = _verify_method(models, uid, student["odoo_id"])
    except Exception as exc:
        logger.error("Portal link: Odoo lookup failed (%s)", type(exc).__name__)
        return _portal_json({"status": "error", "message": "unavailable"}, 503)
    if not method or not expected:
        logger.info("Portal link: no email or details on the student, wp user %s needs approval", claims["u"])
        return _portal_json({"status": "needs_approval", "code": student["code"], "reason": "no_details"})
    logger.info("Portal link: asking wp user %s for the student's %s", claims["u"], method)
    return _portal_json({
        "status": "verify",
        "method": method,
        "challenge": create_link_challenge(PORTAL_SECRET, student["code"], claims["u"], expected, method=method),
    })


@app.route("/portal/link/confirm", methods=["POST"])
def portal_link_confirm():
    """ووردبريس بيبعت التحدي + الكود اللي الشخص كتبه. لو صح بنرجع كود الطالب، وووردبريس يضيفه لأكواد الحساب"""
    claims, error = _portal_claims()
    if error:
        return error
    data = request.get_json(silent=True) or {}
    payload = open_link_challenge(PORTAL_SECRET, _s(data.get("challenge")), claims["u"])
    if payload is None:
        return _portal_json({"status": "expired"}, 400)
    with _link_lock:
        if _link_attempts.get(payload["n"], 0) >= LINK_MAX_TRIES:
            return _portal_json({"status": "too_many_tries"}, 429)
        method = payload.get("m", "email")
        answer = _normalize_answer(method, data.get("otp"))
        if not answer_matches(PORTAL_SECRET, payload, answer):
            _link_attempts[payload["n"]] = _link_attempts.get(payload["n"], 0) + 1
            if method != "email":
                _link_failures.setdefault(payload["c"], []).append(time.time())
            left = LINK_MAX_TRIES - _link_attempts[payload["n"]]
            if left <= 0:
                return _portal_json({"status": "too_many_tries", "method": method}, 429)
            return _portal_json({"status": "wrong_code", "tries_left": left, "method": method}, 400)
        _link_attempts[payload["n"]] = LINK_MAX_TRIES  # التحدي مايتستخدمش تاني
    logger.info("Portal link: wp user %s linked a student", claims["u"])
    return _portal_json({"status": "linked", "code": payload["c"]})


# =====================================================================
# مدفوعات ووردبريس -> Odoo (مسودات للمحاسب)
# =====================================================================
# ===== صفحة الإضافة في لوحة تحكم ووردبريس (للمديرين بس): البحث بكود الطالب وتعديل إيميله في Odoo =====
def _admin_claims():
    """توكن البوابة + علامة المدير "a" (ووردبريس بيحطها لمستخدمي edit_users بس)"""
    claims, error = _portal_claims()
    if error:
        return None, error
    if claims.get("a") not in (1, True):
        logger.warning("Portal admin: a token without the admin flag was refused (wp user %s)", claims["u"])
        return None, _portal_json({"status": "forbidden"}, 403)
    return claims, None


def _admin_student(code):
    """طالب واحد بكوده الكامل بالظبط، أو None"""
    matches = find_students_for_portal("", code=code)
    return matches[0] if len(matches) == 1 else None


def _email_changed_body(name, code, new_email):
    return f"""{_WRAP_OPEN}
        <h2>Fajr Student Portal</h2>
        <p>The email address of <b>{html.escape(name)}</b> at Fajr Center for Arabic Language was changed to
        <b>{html.escape(new_email)}</b>.</p>
        {_student_code_html(code)}
        <p>Log in to the <a href="https://fajr.com/student-portal/">Student Portal</a> with this email to see the student's
        classes, results and invoices. No account yet? You will receive an email to set its password.</p>
        <p>If you did not ask for this change, contact us at info@fajr.com</p>
    </div>
    """


@app.route("/portal/admin/student", methods=["POST"])
def portal_admin_student():
    """البحث بكود الطالب (أو المسلسل بس): الاسم والإيميل في Odoo والفرع. أكتر من طالب = قايمة يختار منها المدير"""
    claims, error = _admin_claims()
    if error:
        return error
    typed = re.sub(r"\s+", " ", _s((request.get_json(silent=True) or {}).get("code")))[:80]
    if len(typed) < 3:
        return _portal_json({"status": "error", "message": "bad_code"}, 400)
    try:
        uid, models = odoo_service._get_connection()
        rows = _resolve_link_code(models, uid, typed)
        codes = [row[odoo_service.STUDENT_CODE_FIELD] for row in rows if row.get(odoo_service.STUDENT_CODE_FIELD)][:10]
        students = [item for c in codes for item in find_students_for_portal("", code=c)]
    except Exception as exc:
        logger.error("Portal admin: Odoo lookup failed (%s)", type(exc).__name__)
        return _portal_json({"status": "error", "message": "unavailable"}, 503)
    if not students:
        return _portal_json({"status": "not_found"})
    found = [{key: item.get(key) or "" for key in ("code", "name", "email", "branch")} for item in students[:10]]
    if len(found) > 1:
        return _portal_json({"status": "several", "students": found})
    return _portal_json({"status": "ok", "student": found[0]})


@app.route("/portal/admin/email", methods=["POST"])
def portal_admin_email():
    """
    تعديل إيميل الطالب في Odoo (op.student، ومعاه الـ partner بتاعه). Moodle مابيتغيرش (قرار صاحب المشروع 2026-12-13).
    الإيميل الجديد بيوصله إشعار فيه الكود.
    """
    claims, error = _admin_claims()
    if error:
        return error
    data = request.get_json(silent=True) or {}
    code, new_email = _s(data.get("code"))[:80], _s(data.get("email")).lower()[:120]
    if not code or not EMAIL_RE.match(new_email):
        return _portal_json({"status": "error", "message": "bad_input"}, 400)
    try:
        student = _admin_student(code)
        if not student:
            return _portal_json({"status": "not_found"}, 404)
        if student["email"] == new_email:
            return _portal_json({"status": "unchanged"})
        uid, models = odoo_service._get_connection()
        models.execute_kw(odoo_service.ODOO_DB, uid, odoo_service.ODOO_PASSWORD, "op.student", "write",
                          [[student["odoo_id"]], {"email": new_email}])
    except Exception as exc:
        logger.error("Portal admin: Odoo email update failed (%s)", type(exc).__name__)
        return _portal_json({"status": "error", "message": "unavailable"}, 503)
    logger.info("Portal admin: wp admin %s changed the email of Odoo student %s (%s -> %s)",
                claims["u"], student["odoo_id"], _mask_email(student["email"]), _mask_email(new_email))
    warnings = []
    if not send_email(new_email, student["name"], "Fajr Student Portal: your email was updated",
                      _email_changed_body(student["name"], student["code"], new_email)):
        warnings.append("email_failed")
    body = {"status": "updated", "code": student["code"], "name": student["name"]}
    if warnings:
        body["warnings"] = warnings
    return _portal_json(body)


# ===== الدخول المباشر لـ Moodle من البوابة (قرار صاحب المشروع 2026-12-15) =====
# الطالب اللي بيدخل Moodle من زر البوابة مابيعرفش كلمة المرور المؤقتة (أو ضاع إيميلها)، فصفحة "غيّر كلمة المرور"
# اللي Moodle بيفرضها أول مرة بتقفله (بتطلب كلمة المرور الحالية). فبنشيل الإلزام ده قبل ما يدخل (قرار صاحب المشروع
# 2026-12-21). مرة واحدة لكل إيميل في كل عملية، وأي فشل مايوقفش الدخول.
_password_change_cleared = set()


def _clear_forced_password_change(email):
    email = str(email or "").strip().lower()
    if not email or email in _password_change_cleared:
        return
    try:
        user = _find_exact_user(moodle_call("core_user_get_users", {
            "criteria[0][key]": "email", "criteria[0][value]": email}), email)
        if user:
            moodle_call("core_user_update_users", {
                "users[0][id]": user["id"],
                "users[0][preferences][0][type]": "auth_forcepasswordchange",
                "users[0][preferences][0][value]": "0",
            })
        _password_change_cleared.add(email)
    except MoodleError as exc:
        logger.warning("Moodle login: forced password change not cleared (%s)", exc)


@app.route("/portal/moodle/login", methods=["POST"])
def portal_moodle_login():
    """
    رابط دخول لـ Moodle لمرة واحدة (إضافة auth_userkey، بينتهي في دقيقة)، لطالب الحساب يقدر يشوفه في البوابة
    (طلاب إيميله + الأكواد المربوطة بكود تأكيد). course_id = يفتح على الكورس. أي مشكلة = status غير ok،
    ووردبريس بيفتح Moodle العادي (صفحة الدخول) بدلها.
    """
    claims, error = _portal_claims()
    if error:
        return error
    data = request.get_json(silent=True) or {}
    wanted = _s(data.get("code"))[:80] or claims.get("c") or ""
    course_id = data.get("course_id")
    try:
        students = find_students_for_portal(claims["e"])
        if claims.get("l"):
            known = {item["odoo_id"] for item in students}
            students += [item for item in find_students_by_codes(claims["l"]) if item["odoo_id"] not in known]
    except Exception as exc:
        logger.error("Moodle login: Odoo lookup failed (%s)", type(exc).__name__)
        return _portal_json({"status": "unavailable"}, 503)
    record = next((item for item in students if wanted and item["code"] == wanted), students[0] if students else None)
    # إيميل الطالب في Odoo (حسابه في Moodle بنفس الإيميل)، وإلا إيميل الحساب (طالب أونلاين قديم مش في Odoo)
    email = (record.get("email") if record else "") or claims["e"]
    try:
        result = moodle_call("auth_userkey_request_login_url", {"user[email]": email}, token=MOODLE_USERKEY_TOKEN or None)
    except MoodleError as exc:
        logger.warning("Moodle login: no one-time link (%s)", exc)
        return _portal_json({"status": "unavailable"})
    url = result.get("loginurl") if isinstance(result, dict) else None
    if not isinstance(url, str) or not url.startswith(MOODLE_URL + "/"):
        logger.warning("Moodle login: unexpected answer from auth_userkey")
        return _portal_json({"status": "unavailable"})
    _clear_forced_password_change(email)
    target = f"{MOODLE_URL}/course/view.php?id={int(course_id)}" if str(course_id or "").isdigit() else f"{MOODLE_URL}/my/"
    logger.info("Moodle login: one-time link for wp user %s", claims["u"])
    return _portal_json({"status": "ok", "url": url + ("&" if "?" in url else "?") + "wantsurl=" + quote(target, safe="")})


# ===== الدفع السريع من غير تسجيل دخول (قرار صاحب المشروع 2026-12-14) =====
def _mask_name(name):
    """Amira Hassan -> A*** H***: كفاية الدافع يتأكد إن الكود صح، من غير ما الاسم يبان لأي حد يجرب أكواد"""
    words = [word for word in str(name or "").split() if word][:3]
    return " ".join(word[0] + "***" for word in words) or "***"


# =====================================================================
# نتائج الطلاب بالكود (results_service.py): المتصفح بيسأل هنا مباشرة من صفحة النتائج في ووردبريس
# =====================================================================
RESULTS_ORIGINS = {o.strip().rstrip("/") for o in os.getenv(
    "RESULTS_ALLOWED_ORIGINS", "https://fajr.com,https://www.fajr.com").split(",") if o.strip()}
RESULTS_MAX_LOOKUPS = int(os.getenv("RESULTS_MAX_LOOKUPS", "30"))  # لكل IP في 10 دقايق (لكل worker)
_results_hits = {}
_results_lock = threading.Lock()


def _client_ip():
    forwarded = request.headers.get("X-Forwarded-For", "")
    return (forwarded.split(",")[0].strip() if forwarded else request.remote_addr) or "?"


def _results_limited(ip, now):
    with _results_lock:
        if len(_results_hits) > 20000:  # تنضيف
            for key in [k for k, v in _results_hits.items() if not v or now - v[-1] > 600]:
                _results_hits.pop(key, None)
        recent = [t for t in _results_hits.get(ip, []) if now - t < 600]
        if len(recent) >= RESULTS_MAX_LOOKUPS:
            _results_hits[ip] = recent
            return True
        recent.append(now)
        _results_hits[ip] = recent
        return False


def _results_json(body, status=200):
    response = jsonify(body)
    response.status_code = status
    origin = (request.headers.get("Origin") or "").rstrip("/")
    if origin in RESULTS_ORIGINS:
        response.headers["Access-Control-Allow-Origin"] = origin
        response.headers["Vary"] = "Origin"
    response.headers["Cache-Control"] = "no-store"
    return response


@app.route("/results/lookup", methods=["GET", "OPTIONS"])
def results_lookup():
    """صفحة النتائج (ثابتة في ووردبريس) بتسأل هنا من المتصفح: ?code=كود الطالب أو رقمه"""
    if request.method == "OPTIONS":
        return _results_json({})
    if _results_limited(_client_ip(), time.time()):
        return _results_json({"status": "too_many"}, 429)
    result = results_service.lookup(request.args.get("code", ""), WEBHOOK_SECRET,
                                    request.args.get("set") or results_service.DEFAULT_SET)
    return _results_json(result, 503 if result["status"] == "unavailable" else 200)


@app.route("/results/publish", methods=["POST"])
def results_publish():
    """ووردبريس بيبعت نسخة جدول النتائج (بـ X-Webhook-Token). بيرجع عدد الصفوف والأكواد"""
    if not WEBHOOK_SECRET or not _is_authorized():
        return jsonify({"status": "forbidden"}), 403
    payload = request.get_json(silent=True)
    name = (payload.get("set") if isinstance(payload, dict) else None) or results_service.DEFAULT_SET
    if not results_service.valid_set(name):
        return jsonify({"status": "rejected", "message": "bad_set"}), 400
    try:
        snapshot = results_service.parse_snapshot(payload)
    except results_service.ResultsInputError as exc:
        return jsonify({"status": "rejected", "message": str(exc)}), 400
    results_service.save_snapshot(snapshot, name)
    logger.info("Results: published %d rows of %s", len(snapshot["rows"]), name)
    return jsonify(results_service.summary(name))


@app.route("/results/status", methods=["GET"])
def results_status():
    if not WEBHOOK_SECRET or not _is_authorized():
        return jsonify({"status": "forbidden"}), 403
    name = request.args.get("set") or results_service.DEFAULT_SET
    if not results_service.valid_set(name):
        return jsonify({"status": "rejected", "message": "bad_set"}), 400
    return jsonify(results_service.summary(name))


@app.route("/portal/quick/lookup", methods=["POST"])
def portal_quick_lookup():
    """
    ووردبريس بيسأل (من السيرفر، بتوكن عليه علامة الدفع السريع "q") عن كود طالب كتبه الدافع.
    بيرجع الكود الكامل + الاسم مخفي + الفرع اللي في الكود. المسلسل بس مقبول لو طالب واحد بس بالرقم ده.
    """
    claims, error = _portal_claims()
    if error:
        return error
    if claims.get("q") not in (1, True) and claims.get("a") not in (1, True):
        return _portal_json({"status": "forbidden"}, 403)
    typed = re.sub(r"\s+", " ", _s((request.get_json(silent=True) or {}).get("code")))[:80]
    if len(typed) < 3:
        return _portal_json({"status": "not_found"})
    try:
        uid, models = odoo_service._get_connection()
        rows = _resolve_link_code(models, uid, typed)
        if len(rows) > 1:
            return _portal_json({"status": "several"})  # نفس الرقم لأكتر من طالب: الكود كامل
        students = find_students_for_portal("", code=rows[0][odoo_service.STUDENT_CODE_FIELD]) if rows else []
    except Exception as exc:
        logger.error("Quick pay: Odoo lookup failed (%s)", type(exc).__name__)
        return _portal_json({"status": "error", "message": "unavailable"}, 503)
    if len(students) != 1:
        return _portal_json({"status": "not_found"})
    student = students[0]
    return _portal_json({"status": "ok", "code": student["code"], "name": _mask_name(student["name"]),
                         "branch": student.get("branch") or ""})


def _receipt_body(name, code, amount, currency, branch):
    branch_name = dict(ONSITE_BRANCH_NAMES, ONL="Online").get(branch, "")
    return f"""{_WRAP_OPEN}
        <h2>Payment received</h2>
        <p>Dear {html.escape(name)}, we received a payment of <b>{amount:,.2f} {html.escape(currency)}</b> for your fees at
        Fajr Center for Arabic Language{(" (" + html.escape(branch_name) + ")") if branch_name else ""}.</p>
        {_student_code_html(code)}
        <p>See your invoices in the <a href="https://fajr.com/student-portal/">Student Portal</a>.</p>
        <p>You did not make or expect this payment? Contact us at info@fajr.com</p>
    </div>
    """


def _send_quick_receipts(payment):
    """إيصال لإيميل كل طالب اتدفع له في Odoo: لو حد دفع على كود غلط، صاحب الكود بيعرف على طول"""
    for allocation in payment["allocations"]:
        try:
            students = find_students_for_portal("", code=allocation["student_code"])
        except Exception as exc:
            logger.warning("Quick pay: receipt skipped, Odoo lookup failed (%s)", type(exc).__name__)
            continue
        if len(students) == 1 and EMAIL_RE.match(students[0].get("email") or ""):
            student = students[0]
            if not send_email(student["email"], student["name"], "Fajr Center: payment received",
                              _receipt_body(student["name"], student["code"], allocation["amount"], payment["currency"],
                                            allocation.get("branch") or "")):
                logger.warning("Quick pay: receipt email failed for %s", _mask_email(student["email"]))


@app.route("/payments/webhook", methods=["POST"])
def payments_webhook():
    """
    ووردبريس (WooCommerce / Fluent Forms) بيبعت هنا بعد نجاح الدفع بـ Stripe، بنفس X-Webhook-Token بتاع /webhook.
    بيتعمل في Odoo فاتورة + دفعة **مسودة** على الطالب بكود الطالب. نفس الطلب لو اتبعت تاني مابيتكررش.
      200 recorded / already_recorded   400 بيانات غلط   422 مش هينفع يتسجل تلقائي (يتسجل يدويًا)   502 Odoo مش متاح (أعد لاحقًا)
    """
    if not WEBHOOK_SECRET:
        logger.error("WEBHOOK_SECRET is not configured - rejecting payment")
        return jsonify({"status": "error", "message": "server_not_configured"}), 503
    if not _is_authorized():
        logger.warning("Payments: rejected a request with a missing or invalid webhook token")
        return jsonify({"status": "forbidden"}), 403
    try:
        payment = parse_payment(request.get_json(silent=True))
    except PaymentInputError as exc:
        logger.warning("Payments: invalid payload (%s)", exc)
        return jsonify({"status": "error", "message": str(exc)}), 400
    try:
        result = record_payment(payment)
    except PaymentRecordError as exc:
        logger.error("Payments: %s NOT recorded in Odoo (%s): record it by hand", payment["origin"], exc)
        return jsonify({"status": "rejected", "message": str(exc)}), 422
    except Exception as exc:  # Odoo واقع أو بطيء: ووردبريس يعيد المحاولة
        logger.error("Payments: Odoo failed for %s (%s)", payment["origin"], type(exc).__name__)
        return jsonify({"status": "error", "message": "odoo_unavailable"}), 502
    status = "already_recorded" if result["already_recorded"] else "recorded"
    if status == "recorded" and payment.get("channel") == "quick":
        _send_quick_receipts(payment)
    logger.info("Payments: %s %s (invoice %s, payment %s)%s", payment["origin"], status, result["invoice_id"],
                result["payment_id"], f" warnings: {result['warnings']}" if result["warnings"] else "")
    return jsonify({"status": status, **result}), 200


if __name__ == '__main__':
    # للتشغيل المحلي فقط - على السيرفر بيشتغل gunicorn
    debug = os.getenv('FLASK_DEBUG', 'false').lower() == 'true'
    app.run(debug=debug, host='127.0.0.1', port=int(os.getenv('PORT', 5003)))
