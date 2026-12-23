"""
odoo_service.py
الاتصال بـ Odoo وإنشاء Student جديد (op.student) بعد التسجيل في Moodle
"""
import datetime
import http.client
import logging
import os
import re
import unicodedata
import xmlrpc.client

from dotenv import load_dotenv

import arabic_names

# تحميل المتغيرات من ملف .env
load_dotenv()

logger = logging.getLogger(__name__)


def _int_env(name, default):
    try:
        return int(os.getenv(name, default))
    except (TypeError, ValueError):
        return int(default)


# ===== إعدادات الاتصال: كلها من متغيرات البيئة، بدون قيم افتراضية داخل الكود =====
# (الريبو عام، فمانحطش هنا عنوان النظام ولا اسم القاعدة ولا اسم المستخدم)
ODOO_URL = os.getenv("ODOO_URL", "").strip().rstrip("/")
ODOO_DB = os.getenv("ODOO_DB", "").strip()
ODOO_USERNAME = os.getenv("ODOO_USERNAME", "").strip()
# ممكن تحط هنا API key بدل كلمة المرور (Odoo بيقبل الاتنين في XML-RPC)
ODOO_PASSWORD = os.getenv("ODOO_PASSWORD", "").strip()
ODOO_TIMEOUT = _int_env("ODOO_TIMEOUT", "10")  # ثواني (لكل عملية اتصال)

# ===== Defaults الثابتة (قسم الأون لاين) - ممكن تتغير من متغيرات البيئة =====
ODOO_CATEGORY_ID = _int_env("ODOO_CATEGORY_ID", "40")    # Online Group (op.category)
ODOO_PRICELIST_ID = _int_env("ODOO_PRICELIST_ID", "75")  # Group OnLine (product.pricelist)
# الفرع: "branch" في op.student بيشاور على account.analytic.account
# راجع إن الرقم ده هو فرع الـ Online فعلًا. اكتب 0 لو عايز تتجاهل الفرع.
ODOO_BRANCH_ID = _int_env("ODOO_BRANCH_ID", "548")


def _branch_ids(raw):
    """'NCR=1,HAY8=248' -> {'NCR': 1, 'HAY8': 248}"""
    found = {}
    for part in str(raw or "").split(","):
        key, _, value = part.partition("=")
        if key.strip() and value.strip().isdigit():
            found[key.strip().upper()] = int(value.strip())
    return found


# الأونسايت (قرار صاحب المشروع 2026-12-06): الطالب بيختار الفرع في فورم القبول، والطالب بيتعمل في Odoo بفرعه
# (حساب تحليلي op.student.branch) وكوده بيطلع حسب الفرع. التصنيف وقائمة الأسعار بيحددهم الموظف بعدين.
ONSITE_BRANCH_IDS = _branch_ids(os.getenv("ODOO_ONSITE_BRANCH_IDS", "NCR=1,HAY8=248,DOK=189,MAD=190"))

# اسم الحقل اللي فيه كود الطالب (زي FM-2005-NCR-001634) في op.student.
# الكود القديم كان بيقرأ name_seq، بينما التعليق القديم بيذكر gr_no.
# لو الكود الصحيح موجود في حقل تاني، غيّره من متغير البيئة ODOO_STUDENT_CODE_FIELD.
STUDENT_CODE_FIELD = os.getenv("ODOO_STUDENT_CODE_FIELD", "name_seq").strip() or "name_seq"

# صيغة التاريخ لو جاي بشكل 12/03/2005:
#   dmy = يوم/شهر/سنة (الافتراضي)   |   mdy = شهر/يوم/سنة
DATE_ORDER = os.getenv("BIRTH_DATE_ORDER", "dmy").strip().lower()


class OdooConnectionError(Exception):
    pass


def _is_transient_error(exc):
    """
    هل الفشل مؤقت (Odoo واقع / مشغول / الشبكة قطعت) فيستاهل إعادة المحاولة بعد شوية؟
    أخطاء الإعدادات (OdooConnectionError) وأخطاء البيانات (Fault) هتفشل بنفس الشكل لو أعدناها، فمش مؤقتة.
    """
    if isinstance(exc, OdooConnectionError):
        return False
    if isinstance(exc, xmlrpc.client.ProtocolError):
        return exc.errcode >= 500 or exc.errcode == 429
    return isinstance(exc, (OSError, http.client.HTTPException))  # TimeoutError, ConnectionError, DNS, SSL...


# ===== تطبيع الجنس (مشترك مع app.py عشان نفس القاعدة تتطبق في Moodle و Odoo) =====
# الكلمات بعد التطبيع: الهمزات اتشالت (أ/إ/آ -> ا) و ى -> ي، فبتغطي "أنثى" و"انثى" و"أنثي"
_MALE = {"male", "m", "ذكر"}
_FEMALE = {"female", "f", "انثي"}
_ODOO_GENDER = {"male": "m", "female": "f"}  # قيم الـ selection في op.student
_ARABIC_LETTER_FIXES = str.maketrans({"أ": "ا", "إ": "ا", "آ": "ا", "ى": "ي"})


def _gender_tokens(raw_gender):
    """
    يحوّل نص الجنس لكلمات مطبّعة: بيشيل الحروف الخفية (علامات الاتجاه RTL/LTR، المسافات الصفرية،
    NBSP) اللي بتتضاف أحيانًا في المواقع العربية، وبيوحّد الحالة والهمزات.
    فـ "Male" و "‏Male" و "Male (ذكر)" كلها بتتحول لكلمات نقدر نطابقها.
    """
    text = unicodedata.normalize("NFKC", str(raw_gender or ""))
    text = "".join(ch for ch in text if unicodedata.category(ch) != "Cf")
    text = text.casefold().translate(_ARABIC_LETTER_FIXES)
    return [token for token in re.split(r"[\W_]+", text) if token]


def normalize_gender(raw_gender):
    """
    يرجع 'male' أو 'female' أو None لو القيمة مش مفهومة.
    بيتجاهل حالة الأحرف والحروف الخفية، وبيقبل نص مركّب زي "Male (ذكر)".
    لو النص فيه الاتنين مع بعض (Male/Female) أو مفيهوش أي منهم يرجع None.
    """
    tokens = _gender_tokens(raw_gender)
    is_male = any(token in _MALE for token in tokens)
    is_female = any(token in _FEMALE for token in tokens)
    if is_male and not is_female:
        return "male"
    if is_female and not is_male:
        return "female"
    return None


def _normalize_gender(raw_gender):
    return _ODOO_GENDER.get(normalize_gender(raw_gender), False)


# ===== تطبيع التاريخ =====
# \d بتقبل الأرقام العربية كمان (٢٥/١٢/٢٠٠٥)
_ISO_DATE = re.compile(r"^(\d{4})[-/.](\d{1,2})[-/.](\d{1,2})(?:[ T].*)?$")
_LOCAL_DATE = re.compile(r"^(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})(?:[ T].*)?$")


def _normalize_date(raw_date):
    """
    Odoo بياخد التاريخ بصيغة YYYY-MM-DD. بيرجع False لو التاريخ مش مفهوم أو غير صحيح
    (مثلا 31/02/2005) بدل ما يبعت تاريخ غلط بصمت.
    """
    if not raw_date:
        return False
    text = str(raw_date).strip()

    match = _ISO_DATE.match(text)
    if match:
        year, month, day = (int(x) for x in match.groups())
    else:
        match = _LOCAL_DATE.match(text)
        if not match:
            logger.warning("Birth date ignored: unrecognized format")
            return False
        first, second, year = (int(x) for x in match.groups())
        day, month = (second, first) if DATE_ORDER == "mdy" else (first, second)

    try:
        return datetime.date(year, month, day).isoformat()
    except ValueError:
        logger.warning("Birth date ignored: not a valid calendar date")
        return False


# ===== الاتصال =====
class _TimeoutTransport(xmlrpc.client.Transport):
    def __init__(self, timeout=ODOO_TIMEOUT, **kwargs):
        super().__init__(**kwargs)
        self._timeout = timeout

    def make_connection(self, host):
        conn = super().make_connection(host)
        conn.timeout = self._timeout
        return conn


class _TimeoutSafeTransport(xmlrpc.client.SafeTransport):
    def __init__(self, timeout=ODOO_TIMEOUT, **kwargs):
        super().__init__(**kwargs)
        self._timeout = timeout

    def make_connection(self, host):
        conn = super().make_connection(host)
        conn.timeout = self._timeout
        return conn


def is_configured():
    return all([ODOO_URL, ODOO_DB, ODOO_USERNAME, ODOO_PASSWORD])


def _proxy(path):
    """ServerProxy مع timeout عشان الـ worker مايفضلش معلق"""
    transport = (
        _TimeoutSafeTransport() if ODOO_URL.lower().startswith("https")
        else _TimeoutTransport()
    )
    return xmlrpc.client.ServerProxy(f"{ODOO_URL}{path}", transport=transport)


_uid_cache = None


def _get_connection():
    """
    يرجع (uid, models_proxy) — بيعمل authenticate مرة ويكاش الـ uid
    """
    global _uid_cache

    if not is_configured():
        raise OdooConnectionError(
            "Odoo settings are incomplete (ODOO_URL / ODOO_DB / ODOO_USERNAME / ODOO_PASSWORD)"
        )

    common = _proxy("/xmlrpc/2/common")
    if _uid_cache is None:
        _uid_cache = common.authenticate(ODOO_DB, ODOO_USERNAME, ODOO_PASSWORD, {})
        if not _uid_cache:
            _uid_cache = None
            raise OdooConnectionError("Odoo authentication failed - check ODOO_USERNAME / ODOO_PASSWORD")

    models = _proxy("/xmlrpc/2/object")
    return _uid_cache, models


def find_student_by_email(email):
    """
    يدور على طالب موجود بالفعل بنفس الإيميل في Odoo عشان نتجنب تكرار
    """
    uid, models = _get_connection()
    existing = models.execute_kw(
        ODOO_DB, uid, ODOO_PASSWORD,
        "op.student", "search_read",
        [[["email", "=", email]]],
        {"fields": ["id", "name", "email", STUDENT_CODE_FIELD], "limit": 1},
    )
    return existing[0] if existing else None


def _norm_name(value):
    return " ".join(str(value or "").lower().split())


def _same_person(row, form_data):
    """
    هل سجل Odoo ده هو نفس الطالب اللي في الفورم؟ (قرار صاحب المشروع 2026-12-13: نفس الإيميل ببيانات مختلفة
    = طالب جديد، زي إخوات بإيميل ولي الأمر). الاسم الأول (والأخير لو موجود في الاتنين) أو الاسم العربي لازم يطابق،
    وتاريخ الميلاد لو موجود في الاتنين لازم يطابق كمان.
    """
    first, last = _norm_name(form_data.get("first_name")), _norm_name(form_data.get("last_name"))
    arabic = _norm_name(form_data.get("arabic_name"))
    row_last = _norm_name(row.get("last_name"))
    same_name = bool(first) and first == _norm_name(row.get("first_name")) and (not last or not row_last or last == row_last)
    if arabic and arabic == _norm_name(row.get("arabic_name")):
        same_name = True
    birth, row_birth = _normalize_date(form_data.get("birth_date")), row.get("birth_date") or False
    if birth and row_birth:
        return same_name and str(row_birth)[:10] == birth
    return same_name


def find_same_student(email, form_data):
    """
    أونسايت: طلاب الإيميل ده في Odoo، وأنهي واحد فيهم هو نفس طالب الفورم.
    بيرجع (السجل المطابق أو None، عدد طلاب الإيميل)
    """
    uid, models = _get_connection()
    rows = models.execute_kw(
        ODOO_DB, uid, ODOO_PASSWORD,
        "op.student", "search_read",
        [[["email", "=ilike", _ilike_exact(email)]]],
        {"fields": ["id", "first_name", "last_name", "arabic_name", "birth_date", "email", STUDENT_CODE_FIELD], "limit": 20},
    )
    rows = [row for row in rows if str(row.get("email") or "").strip().lower() == email]
    match = next((row for row in rows if _same_person(row, form_data)), None)
    return match, len(rows)


def find_renamed_student(form_data):
    """
    إعادة محاولة التسجيل: هل الطالب ده موجود في Odoo بإيميل تاني؟ (الإدارة ممكن تكون غيرت إيميله بعد ما Odoo
    عمله، فإعادة إرسال الفورم القديمة بالإيميل القديم كانت هتعمل نسخة تانية منه). لو فيه طالب بنفس الإيميل: None
    (create_odoo_student بيتعامل معاه). غير كده: طالب بنفس الاسم الأول والأخير (وتاريخ الميلاد لو موجود في الاتنين).
    بيرجع {"id", "code"} أو None.
    """
    email = str(form_data.get("email") or "").strip().lower()
    first, last = str(form_data.get("first_name") or "").strip(), str(form_data.get("last_name") or "").strip()
    if not first:
        return None
    uid, models = _get_connection()
    fields = ["id", "first_name", "last_name", "arabic_name", "birth_date", "email", STUDENT_CODE_FIELD]
    if email and models.execute_kw(ODOO_DB, uid, ODOO_PASSWORD, "op.student", "search_count",
                                   [[["email", "=ilike", _ilike_exact(email)]]]):
        return None
    domain = [["first_name", "=ilike", _ilike_exact(first)]]
    if last:
        domain.append(["last_name", "=ilike", _ilike_exact(last)])
    rows = models.execute_kw(ODOO_DB, uid, ODOO_PASSWORD, "op.student", "search_read", [domain],
                             {"fields": fields, "limit": 20})
    birth = _normalize_date(form_data.get("birth_date"))
    for row in rows:
        if str(row.get("email") or "").strip().lower() == email:
            continue
        row_birth = str(row.get("birth_date") or "")[:10]
        if birth and row_birth and birth != row_birth:
            continue
        if _same_person(row, form_data):
            return {"id": row["id"], "code": row.get(STUDENT_CODE_FIELD) or ""}
    return None


# سطر الاستثناء داخل الـ traceback اللي Odoo بيرجعه، زي: psycopg2.IntegrityError: ... أو TypeError: ... (من غير اسم موديول)
_EXCEPTION_LINE = re.compile(r"^(?:[A-Za-z_]\w*\.)*[A-Z]\w*(?:Error|Exception|Fault|Warning)\b.*$")


def _fault_summary(fault, limit=400):
    """
    Odoo بيرجع traceback كامل، وأخطاء قاعدة البيانات فيه بتحتوي سطر DETAIL بيعرض
    الصف كله (اسم الطالب وبياناته). فبنطلّع بس سطور نوع الخطأ والحقل، من غير سطر DETAIL.
    """
    text = str(getattr(fault, "faultString", "") or fault)
    lines = [line.strip() for line in text.splitlines() if _EXCEPTION_LINE.match(line.strip())]
    if not lines:
        # شكل مش متوقع: الأسلم مانطبعش النص الخام لأنه ممكن يحتوي بيانات الطالب
        return f"Odoo fault (code {getattr(fault, 'faultCode', '?')}, details withheld)"
    return " | ".join(line[:200] for line in lines[:2])[:limit]


def create_odoo_student(form_data):
    """
    form_data المتوقع فيها (من الفورم):
        first_name, last_name, arabic_name (اختياري), mobile,
        email, birth_date, gender

    بترجع dict فيها success / odoo_student_id / gr_no / already_existed / error
    (الـ error للّوج فقط - مايتبعتش للي بيستدعي الـ webhook)
    """
    try:
        first_name = str(form_data.get("first_name") or "").strip()
        last_name = str(form_data.get("last_name") or "").strip()
        email = str(form_data.get("email") or "").strip().lower()
        mobile = str(form_data.get("mobile") or "").strip()
        arabic_name = str(form_data.get("arabic_name") or "").strip()
        birth_date_raw = form_data.get("birth_date")
        gender_raw = form_data.get("gender")

        if not email or not first_name:
            return {"success": False, "error": "email أو first_name مفقودين"}

        onsite_branch = str(form_data.get("onsite_branch") or "").strip().upper()
        if onsite_branch and onsite_branch not in ONSITE_BRANCH_IDS:
            return {"success": False, "error": "unknown on-site branch"}

        # تجنب تكرار الطالب لو موجود بالفعل. أونلاين: بالإيميل (حساب Moodle واحد لكل إيميل).
        # أونسايت: بالإيميل + نفس البيانات، فطالب تاني على نفس الإيميل (أخ مثلا) بيتعمل طالب جديد بكود جديد
        siblings = 0
        if onsite_branch:
            existing, siblings = find_same_student(email, form_data)
        else:
            existing = find_student_by_email(email)
        if existing:
            logger.info("Odoo: student already exists id=%s", existing["id"])
            return {
                "success": True,
                "odoo_student_id": existing["id"],
                "gr_no": existing.get(STUDENT_CODE_FIELD) or "",
                "already_existed": True,
            }
        if siblings:
            logger.info("Odoo: %s other student(s) already use this email - creating a new student", siblings)

        # الجنس إلزامي في op.student (NOT NULL). لو ناقص أو مش مفهوم، Odoo هيرفض الإنشاء
        # وبيكتب بيانات الطالب في رسالة الخطأ، فبنوقف هنا برسالة واضحة بدل ما نحاول
        odoo_gender = _normalize_gender(gender_raw)
        if not odoo_gender:
            logger.error(
                "Odoo: student NOT created - gender is missing or unrecognized (Odoo requires it). "
                "Check that the gender field name is mapped in the WordPress snippet"
            )
            return {"success": False, "error": "gender missing or unrecognized"}

        # الاسم الأساسي في Odoo بالحروف الإنجليزية (زي اللي الموظفين بيسجلوه)، والعربي في حقله (arabic_name).
        # قبل 2026-12-23 العربي كان بياخد مكان الاسم الأساسي لو الطالب كتبه
        full_name = f"{first_name} {last_name}".strip() or arabic_name
        # الاسم العربي: اللي الطالب كتبه، وإلا بيتكتب تلقائي من الإنجليزي (الطالب ممكن مايكونش عنده كيبورد عربي)
        if not arabic_name and full_name:
            arabic_name = arabic_names.to_arabic(first_name, last_name)

        student_vals = {
            "first_name": first_name,
            "last_name": last_name,
            "name": full_name,
            "arabic_name": arabic_name or False,
            "mobile": mobile,
            "email": email,
            "birth_date": _normalize_date(birth_date_raw),
            "gender": odoo_gender,
            "category_id": ODOO_CATEGORY_ID,
            "price_list": ODOO_PRICELIST_ID,
        }

        if student_vals["birth_date"] and student_vals["birth_date"] > datetime.date.today().isoformat():
            # تاريخ في المستقبل (الطالب اختار تاريخ النهارده أو السنة غلط): Odoo بيرفض الطالب كله
            # ("Birth Date can't be greater than current date")، فبنعمله من غير تاريخ والفريق يكمّله
            logger.warning("Birth date ignored: it is in the future (student created without it)")
            student_vals["birth_date"] = False
        if not student_vals["birth_date"]:
            # من غير تاريخ ميلاد (فورم 8 مافيهاش، أو التاريخ مش مفهوم): مانبعتش الحقل خالص.
            # False بيوقع قيد في Odoo بيقارن التاريخ بالنهارده (TypeError) والطالب مايتعملش
            del student_vals["birth_date"]

        if onsite_branch:
            # أونسايت: فرعه اللي اختاره، ومن غير تصنيف/قائمة أسعار (الموظف بيحددهم عند المراجعة)
            student_vals["branch"] = ONSITE_BRANCH_IDS[onsite_branch]
            del student_vals["category_id"], student_vals["price_list"]
        elif ODOO_BRANCH_ID:
            # أونلاين: نضيف الفرع بس لو الـ ID متحدد فعلا (عشان منبعتش False غلط)
            student_vals["branch"] = ODOO_BRANCH_ID

        uid, models = _get_connection()
        student_vals.update(_extra_student_vals(models, uid, form_data))
        student_id = models.execute_kw(
            ODOO_DB, uid, ODOO_PASSWORD,
            "op.student", "create",
            [student_vals],
        )
        _attach_files(models, uid, student_id, form_data.get("attachments"))

        # كود الطالب بيتحدد تلقائي بواسطة الـ sequence في Odoo وقت الـ create
        # فبنعمل read تاني بعد الإنشاء عشان نجيبه
        gr_no = ""
        try:
            created = models.execute_kw(
                ODOO_DB, uid, ODOO_PASSWORD,
                "op.student", "read",
                [[student_id]],
                {"fields": [STUDENT_CODE_FIELD]},
            )
            if created:
                gr_no = created[0].get(STUDENT_CODE_FIELD) or ""
        except xmlrpc.client.Fault as e:
            logger.warning("Could not read student code after creation: %s", _fault_summary(e))

        logger.info("Odoo: student created id=%s", student_id)
        return {
            "success": True,
            "odoo_student_id": student_id,
            "gr_no": gr_no,
            "already_existed": False,
            "shared_email": bool(siblings),
        }

    except xmlrpc.client.Fault as e:
        summary = _fault_summary(e)
        logger.error("Odoo XML-RPC fault: %s", summary)
        return {"success": False, "error": summary}
    except Exception as e:
        logger.error("Odoo unexpected error (%s): %s", type(e).__name__, e)
        return {"success": False, "error": str(e), "retryable": _is_transient_error(e)}


def _country_id(models, uid, value):
    """الدولة من كود (EG) أو اسم (Egypt)"""
    value = str(value or "").strip()
    if not value:
        return False
    domain = [["code", "=", value.upper()]] if len(value) == 2 else [["name", "=ilike", value]]
    rows = models.execute_kw(ODOO_DB, uid, ODOO_PASSWORD, "res.country", "search_read", [domain], {"fields": ["id"], "limit": 1})
    return rows[0]["id"] if rows else False


def _extra_student_vals(models, uid, form_data):
    """الجنسية والعنوان من فورم القبول. أي مشكلة هنا مابتوقفش التسجيل"""
    vals = {}
    # رقم الجواز وتاريخ انتهائه (الطالب أكّدهم في الفورم بعد ما اتقروا من صورة الجواز، أو كتبهم بنفسه)
    passport = re.sub(r"[^A-Z0-9]", "", str(form_data.get("passport_no") or "").upper())[:20]
    if passport:
        vals["passport_no"] = passport
        expiry = _normalize_date(form_data.get("passport_expiry"))
        if expiry:
            vals["passport_expiry_date"] = expiry
    try:
        nationality = _country_id(models, uid, form_data.get("nationality"))
        if nationality:
            vals["nationality"] = nationality
        address = form_data.get("address") or {}
        for key in ("street", "street2", "city", "zip"):
            if address.get(key):
                vals[key] = str(address[key])[:120]
        if form_data.get("onsite_branch") and address:
            egypt = _country_id(models, uid, "EG")
            if egypt:
                vals["country_id"] = egypt
                if address.get("state"):
                    states = models.execute_kw(ODOO_DB, uid, ODOO_PASSWORD, "res.country.state", "search_read",
                                               [[["country_id", "=", egypt], ["name", "=ilike", str(address["state"]).strip()]]],
                                               {"fields": ["id"], "limit": 1})
                    if states:
                        vals["state_id"] = states[0]["id"]
                    elif not vals.get("city"):
                        vals["city"] = str(address["state"])[:120]
    except Exception as exc:
        logger.warning("Odoo: nationality/address not set (%s)", type(exc).__name__)
    return vals


def _attach_files(models, uid, student_id, attachments):
    """الصورة الشخصية وصورة الجواز مرفقات على الطالب (ir.attachment). فشل مرفق مايوقفش التسجيل"""
    for item in attachments or []:
        try:
            models.execute_kw(ODOO_DB, uid, ODOO_PASSWORD, "ir.attachment", "create", [{
                "name": item["name"], "datas": item["data"], "res_model": "op.student", "res_id": student_id,
            }])
        except Exception as exc:
            logger.warning("Odoo: attachment not saved on student %s (%s)", student_id, type(exc).__name__)
    if attachments:
        logger.info("Odoo: %d attachment(s) saved on student %s", len(attachments), student_id)
    _fill_photo_fields(models, uid, student_id, attachments)


_PROFILE_IMAGE_EXTS = (".jpg", ".jpeg", ".png", ".gif")  # Odoo بيقبل دول في خانة الصورة (PDF و HEIC لأ)


def student_photo_fields(attachments):
    """
    المرفقات -> خانات ملف الطالب (2026-12-23): الصورة الشخصية = صورة الطالب (image_1920)، وصورة الجواز = خانة
    Passport Attachment. المرفقات نفسها بتفضل زي ما هي.
    """
    vals = {}
    for item in attachments or []:
        name = str(item.get("name") or "").lower()
        if "passport" in name and "passport_attachment" not in vals:
            vals["passport_attachment"] = item["data"]
        elif "photo" in name and name.endswith(_PROFILE_IMAGE_EXTS) and "image_1920" not in vals:
            vals["image_1920"] = item["data"]
    return vals


def _fill_photo_fields(models, uid, student_id, attachments):
    vals = student_photo_fields(attachments)
    if not vals:
        return
    try:
        models.execute_kw(ODOO_DB, uid, ODOO_PASSWORD, "op.student", "write", [[student_id], vals])
        logger.info("Odoo: %s set on student %s", " and ".join(sorted(vals)), student_id)
    except Exception as exc:  # صورة مش مقبولة في خانة الصورة مثلا: المرفقات اتحفظت، فمانوقفش حاجة
        logger.warning("Odoo: photo fields not set on student %s (%s)", student_id, type(exc).__name__)


# ===== بوابة الطالب (قراءة فقط) =====
def _ilike_exact(value):
    """=ilike من غير wildcards: بنهرّب % و _ و \\ عشان الإيميل مايطابقش إيميلات تانية"""
    return value.replace("\\", "\\\\").replace("%", "\\%").replace("_", "\\_")


def _m2o_name(value):
    """many2one بيرجع [id, "الاسم"] أو False"""
    return value[1] if isinstance(value, (list, tuple)) and len(value) > 1 else ""


def _money(value):
    return round(float(value), 2) if isinstance(value, (int, float)) and not isinstance(value, bool) else None


# فرع الطالب الحالي في Odoo (op.student.branch = حساب تحليلي) -> كود الفرع اللي فورم الدفع والمدفوعات بيفهموه.
# أسماء الفروع في Odoo مش موحدة ("[BR03] NCR"، "Dokki branch"، "Maddi"، "فجر الحي الثامن"...)، فبندور على علامات.
_BRANCH_MARKS = (
    ("HAY8", ("الحي الثامن", "HAY", "8TH")),
    ("ONL", ("BRO4", "ONL")),
    ("DOK", ("BR01", "DOK")),
    ("MAD", ("BR02", "MAD")),
    ("NCR", ("BR03", "NCR", "مدينة نصر", "NASR")),
)


def branch_key(value):
    """'[BRO4] ONL' -> 'ONL'، 'فجر الحي الثامن' -> 'HAY8'، مش معروف -> None"""
    text = _m2o_name(value).upper() if isinstance(value, (list, tuple)) else str(value or "").upper()
    for key, marks in _BRANCH_MARKS:
        if any(mark.upper() in text for mark in marks):
            return key
    return None


def _code_branch(code):
    """الفرع من كود الطالب: 'MA-2026-[BRO4] ONL-037519' -> 'ONL'، 'FM-2005-NCR-001634' -> 'NCR'"""
    return branch_key(code)


def find_students_for_portal(email, code=None):
    """
    سجلات op.student للبوابة. بالكود (code) لو متبعت: مطابقة تامة لكود الطالب. وإلا بالإيميل: مطابقة تامة
    بدون حساسية للحالة. بيرجع لستة (عادة عنصر واحد). أكتر من عنصر = نفس الإيميل/الكود على أكتر من طالب،
    والبوابة مابتخمنش. بيرمي استثناء لو Odoo مش متاح أو مش مضبوط.
    """
    email = str(email or "").strip().lower()
    code = str(code or "").strip()
    if code:
        domain = [[STUDENT_CODE_FIELD, "=", code]]
    elif email:
        domain = [["email", "=ilike", _ilike_exact(email)]]
    else:
        return []
    uid, models = _get_connection()
    rows = models.execute_kw(
        ODOO_DB, uid, ODOO_PASSWORD,
        "op.student", "search_read",
        [domain],
        {"fields": ["id", "name", "email", "category_id", "partner_id", "gender", "branch", STUDENT_CODE_FIELD], "limit": 10},
    )
    students = []
    for row in rows:
        row_email = str(row.get("email") or "").strip().lower()
        if code:
            if (row.get(STUDENT_CODE_FIELD) or "") != code:
                continue
        elif row_email != email:
            continue
        category = row.get("category_id")
        partner = row.get("partner_id")
        students.append({
            "odoo_id": row["id"],
            "partner_id": partner[0] if isinstance(partner, (list, tuple)) and partner else None,
            "name": row.get("name") or "",
            "code": row.get(STUDENT_CODE_FIELD) or "",
            "category": _m2o_name(category),
            "email": row_email,
            # m/f في op.student -> male/female (للصورة الرمزية في البوابة)
            "gender": {"m": "male", "f": "female"}.get(row.get("gender")),
            # الفرع اللي في كود الطالب (الاختيار الأول في فورم الدفع، قرار صاحب المشروع 2026-12-07)،
            # وإلا فرعه في Odoo لو الكود مافيهوش فرع واضح
            "branch": _code_branch(row.get(STUDENT_CODE_FIELD)) or branch_key(row.get("branch")),
        })
    return students


def find_students_by_codes(codes):
    """طلاب بأكواد محددة بالظبط (الأكواد اللي اتربطت بحساب ووردبريس). نفس شكل find_students_for_portal"""
    codes = [str(c).strip() for c in codes or [] if str(c or "").strip()][:20]
    found = []
    for code in codes:
        matches = find_students_for_portal("", code=code)
        if len(matches) == 1:  # كود مكرر على أكتر من طالب مابيتربطش
            found.extend(matches)
    return found


PORTAL_LIMIT = 50  # أقصى عدد سجلات لكل قسم في البوابة


def _company_ids(raw):
    ids = []
    for part in str(raw or "").split(","):
        part = part.strip()
        if part.isdigit():
            ids.append(int(part))
    return ids


# الشركات الحقيقية بس هي اللي بياناتها بتظهر للطالب (قرار صاحب المشروع 2026-12-05): مدينة نصر 1، الدقي 2،
# المعادي 3، Fajr Online 8، الحي الثامن 9. باقي الشركات (الجمعية، التحفيظ، شركة الفجر، International/Turkey/
# Egypt/Centers) معمولة لتسويات وضرايب، ففواتيرها ومجموعاتها مابتظهرش. فاضي = كل الشركات.
PORTAL_COMPANY_IDS = _company_ids(os.getenv("PORTAL_COMPANY_IDS", "1,2,3,8,9"))


def _portal_companies(field="company_id"):
    """شرط Odoo: السجل تبع شركة حقيقية (أو مالوش شركة)"""
    if not PORTAL_COMPANY_IDS:
        return []
    return ["|", [field, "=", False], [field, "in", PORTAL_COMPANY_IDS]]


def get_student_enrollments(student_id):
    """الكورسات والمجموعات (op.student.course + op.batch)، الأحدث الأول"""
    uid, models = _get_connection()
    rows = models.execute_kw(
        ODOO_DB, uid, ODOO_PASSWORD,
        "op.student.course", "search_read",
        [[["student_id", "=", student_id]] + _portal_companies()],
        {"fields": ["course_id", "batch_id"], "order": "id desc", "limit": PORTAL_LIMIT},
    )
    batch_ids = sorted({r["batch_id"][0] for r in rows if isinstance(r.get("batch_id"), (list, tuple))})
    batches = {}
    if batch_ids:
        for batch in models.execute_kw(
            ODOO_DB, uid, ODOO_PASSWORD, "op.batch", "read", [batch_ids],
            {"fields": ["name", "start_date", "end_date", "study_type", "timing_id", "classroom_id", "faculty_id"]},
        ):
            batches[batch["id"]] = batch
    enrollments = []
    for row in rows:
        batch_ref = row.get("batch_id")
        batch = batches.get(batch_ref[0], {}) if isinstance(batch_ref, (list, tuple)) else {}
        enrollments.append({
            "course": _m2o_name(row.get("course_id")),
            "batch": batch.get("name") or _m2o_name(batch_ref),
            "start_date": batch.get("start_date") or None,
            "end_date": batch.get("end_date") or None,
            "study_type": batch.get("study_type") or None,
            "timing": _m2o_name(batch.get("timing_id")),
            # جدول الحصص في البوابة (بدل صفحة Classes): الفصل والمدرس
            "classroom": _m2o_name(batch.get("classroom_id")),
            "teacher": _m2o_name(batch.get("faculty_id")),
        })
    return enrollments


def get_student_invoices(student_id, partner_id):
    """
    فواتير الطالب المرحّلة (account.move): بالطالب نفسه أو بالـ partner بتاعه (الفواتير القديمة ممكن
    تكون من غير student_id). المسودات والملغية مابتظهرش.
    """
    uid, models = _get_connection()
    owner = [["student_id", "=", student_id]]
    if partner_id:
        owner = ["|", ["student_id", "=", student_id], ["partner_id", "=", partner_id]]
    rows = models.execute_kw(
        ODOO_DB, uid, ODOO_PASSWORD,
        "account.move", "search_read",
        [[["type", "in", ["out_invoice", "out_refund"]], ["state", "=", "posted"]] + _portal_companies() + owner],
        {"fields": ["name", "type", "invoice_date", "invoice_date_due", "amount_total", "amount_residual",
                    "amount_residual_signed", "invoice_payment_state", "currency_id"],
         "order": "invoice_date desc, id desc", "limit": PORTAL_LIMIT},
    )
    return [_invoice_row(row) for row in rows]


def _invoice_row(row):
    """
    فاتورة للبوابة. فاتورة بالدولار اتسددت بالكامل بالجنيه (عملة الشركة) بس فاضل فيها فرق سعر صرف صغير بالدولار
    (أو فرق تقريب 0.01) بتتعرض مدفوعة: الدفاتر بالجنيه متقفلة، والفرق مش فلوس على الطالب (قرار 2026-12-16).
    """
    due = _money(row.get("amount_residual"))
    state = row.get("invoice_payment_state") or None
    company_due = row.get("amount_residual_signed")
    settled = isinstance(company_due, (int, float)) and not isinstance(company_due, bool) and abs(company_due) < 0.01
    if state not in ("paid", "in_payment") and (settled or (due is not None and abs(due) < 0.02)):
        due, state = 0.0, "paid"
    return {
        "number": row.get("name") or "",
        "refund": row.get("type") == "out_refund",
        "date": row.get("invoice_date") or None,
        "due_date": row.get("invoice_date_due") or None,
        "total": _money(row.get("amount_total")),
        "due": due,
        "payment_state": state,
        "currency": _m2o_name(row.get("currency_id")),
    }


def get_student_credit(partner_id):
    """
    فلوس على حساب الطالب لسه ماتسددتش بيها فاتورة: سطور الذمم (receivable) المرحّلة اللي لسه مافيش تسوية ليها
    والرصيد فيها دائن (دفعة أو مرتجع). بالعملة: الأجنبية لو السطر بيها، وإلا عملة الشركة. المسودات مابتتحسبش.
    """
    if not partner_id:
        return []
    uid, models = _get_connection()
    rows = models.execute_kw(
        ODOO_DB, uid, ODOO_PASSWORD,
        "account.move.line", "search_read",
        [[["partner_id", "=", partner_id], ["account_id.internal_type", "=", "receivable"], ["reconciled", "=", False],
          ["parent_state", "=", "posted"], ["amount_residual", "<", 0]] + _portal_companies()],
        {"fields": ["amount_residual", "amount_residual_currency", "currency_id", "company_currency_id"], "limit": 200},
    )
    totals = {}
    for row in rows:
        if row.get("currency_id") and row.get("amount_residual_currency"):
            currency, amount = _m2o_name(row["currency_id"]), -float(row["amount_residual_currency"])
        else:
            currency, amount = _m2o_name(row.get("company_currency_id")), -float(row.get("amount_residual") or 0)
        if currency and amount > 0:
            totals[currency] = totals.get(currency, 0.0) + amount
    return [{"currency": currency, "amount": _money(amount)} for currency, amount in sorted(totals.items())
            if round(amount, 2) > 0]


def get_student_upcoming_fees(student_id):
    """أقساط/مصروفات متسجلة على الطالب لسه ماتعملهاش فاتورة (op.student.fees.details state=draft)"""
    uid, models = _get_connection()
    rows = models.execute_kw(
        ODOO_DB, uid, ODOO_PASSWORD,
        "op.student.fees.details", "search_read",
        [[["student_id", "=", student_id], ["state", "=", "draft"]]],
        {"fields": ["product_id", "amount", "date", "due_date"], "order": "date asc, id asc", "limit": PORTAL_LIMIT},
    )
    return [{
        "item": _m2o_name(row.get("product_id")),
        "amount": _money(row.get("amount")),
        "date": row.get("date") or None,
        "due_date": row.get("due_date") or None,
    } for row in rows]


# حالات op.student.grade في Odoo: ناجح / راسب / مستمر (لسه بيكمل نفس المستوى)
_GRADE_STATES = {"pass", "fail", "continuous"}


def get_student_results(student_id):
    """
    نتائج الطالب (op.student.grade)، الأحدث الأول. كل درجة غالبًا تابعة لكشف نتيجة (op.student.result)
    حالته draft/review/confirmed: بنعرض بس الدرجات اللي كشفها اتعمد (confirmed) أو اللي مالهاش كشف أصلًا
    (سجلات قديمة)، عشان الطالب مايشوفش درجة لسه بتتراجع.
    """
    uid, models = _get_connection()
    rows = models.execute_kw(
        ODOO_DB, uid, ODOO_PASSWORD,
        "op.student.grade", "search_read",
        [[["student_id", "=", student_id],
          "|", ["result_id", "=", False], ["result_id.state", "=", "confirmed"]]],
        {"fields": ["course_id", "date", "grade", "state", "timing_id", "next_course"],
         "order": "date desc, id desc", "limit": PORTAL_LIMIT},
    )
    return [{
        "course": _m2o_name(row.get("course_id")),
        "date": row.get("date") or None,
        "grade": _money(row.get("grade")),
        "result": row.get("state") if row.get("state") in _GRADE_STATES else None,
        "timing": _m2o_name(row.get("timing_id")),
        "next_course": bool(row.get("next_course")),
    } for row in rows]
