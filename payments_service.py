"""
payments_service.py - تسجيل مدفوعات ووردبريس (WooCommerce / Fluent Forms عبر Stripe) في Odoo.

قرارات صاحب المشروع (2026-12-02):
- الدفع بيتم في ووردبريس عن طريق Stripe، وكل دفعة لازم تتسجل في Odoo.
- كل حاجة بتتسجل **مسودة (draft)** والمحاسب بيراجعها ويرحّلها: فاتورة عميل + دفعة مربوطة بيها.
- الدفعة بتتسجل على الطالب بـ **كود الطالب** (op.student) اللي بيكتبه في صفحة الدفع.
- الكتب بتتسجل بكود الكتاب (product default_code).
- الفرع: الحساب التحليلي بتاع الطالب (op.student.branch) بنفس الكود جوه شركة الفاتورة.

الـ Odoo فيه أكتر من شركة، ودفتر Stripe موجود في شركة واحدة بس؛ فالفاتورة والدفعة بيتعملوا في شركة دفتر Stripe،
ودفاتر المبيعات لازم تكون من نفس الشركة (أرقام الدفاتر من متغيرات البيئة).

إعادة نفس الطلب آمنة: رقم الطلب في ووردبريس بيتحفظ في invoice_origin (زي WC-1234) ولو موجود مابيتكررش.
"""
import logging
import os
import re

import odoo_service as odoo

logger = logging.getLogger(__name__)


def _int_env(name, default):
    try:
        return int(os.getenv(name, default))
    except (TypeError, ValueError):
        return int(default)


# أرقام الدفاتر في Odoo (اتأكدت منها 2026-12-02، كلها في شركة "مركز فجر مدينة نصر")
STRIPE_JOURNAL_ID = _int_env("PAYMENT_STRIPE_JOURNAL_ID", "80")        # Stripe (bank)
SALE_JOURNALS = {
    "books": _int_env("PAYMENT_BOOKS_JOURNAL_ID", "9"),                 # مبيعات الكتب
    "registration": _int_env("PAYMENT_REGISTRATION_JOURNAL_ID", "1"),   # مطالبات الطلاب
}
# فئة الكتب في Odoo: حساب إيرادها بيتستخدم للسطور اللي من غير منتج لو دفتر الكتب مالوش حساب افتراضي
BOOKS_CATEGORY = os.getenv("PAYMENT_BOOKS_CATEGORY", "كتب").strip() or "كتب"
# بادئة رقم الطلب في invoice_origin حسب المصدر
SOURCES = {"woocommerce": "WC", "fluentforms": "FF"}
KINDS = tuple(SALE_JOURNALS) + ("credit",)
MAX_ALLOCATIONS = 12  # أقصى عدد طلاب في دفعة واحدة (زي FAJR_FF_MAX_SLOTS في البلجن)

MAX_LINES = 100
_CODE_RE = re.compile(r"^[\w\- \[\]؀-ۿ]{3,60}$")  # كود الطالب: حروف/أرقام/شرطة/مسافة وحروف عربية
_ORDER_RE = re.compile(r"^[\w\-]{1,40}$")
_CURRENCY_RE = re.compile(r"^[A-Z]{3}$")


class PaymentInputError(ValueError):
    """بيانات ناقصة أو غلط من ووردبريس (400) - الرسالة كود قصير آمن"""


class PaymentRecordError(Exception):
    """مشكلة في Odoo نفسه (طالب مش موجود، دفتر غلط، ...) - الرسالة كود قصير آمن"""


def _amount(value):
    if isinstance(value, bool):
        raise PaymentInputError("bad_amount")
    try:
        number = round(float(value), 2)
    except (TypeError, ValueError):
        raise PaymentInputError("bad_amount") from None
    if number != number or number < 0 or number > 10_000_000:  # NaN أو سالب أو مبلغ غير منطقي
        raise PaymentInputError("bad_amount")
    return number


def _price(value):
    """سعر الوحدة: ممكن يكون سالب (سطر خصم)"""
    if isinstance(value, bool):
        raise PaymentInputError("bad_lines")
    try:
        number = round(float(value or 0), 2)
    except (TypeError, ValueError):
        raise PaymentInputError("bad_lines") from None
    if number != number or abs(number) > 10_000_000:
        raise PaymentInputError("bad_lines")
    return number


def _text(value, limit=200):
    return str(value).strip()[:limit] if isinstance(value, (str, int, float)) and not isinstance(value, bool) else ""


def parse_payment(data):
    """
    يتحقق من البيانات اللي ووردبريس بعتها ويرجع dict نضيف. المتوقع:
      source: woocommerce | fluentforms     kind: books | registration
      order_id, student_code, currency (EGP/USD...), total, paid_at (YYYY-MM-DD), gateway_ref (رقم عملية Stripe)
      lines: [{code, name, quantity, unit_price}]   (الشحن/الخصم يتبعتوا كسطور برضه)
    """
    if not isinstance(data, dict):
        raise PaymentInputError("bad_json")
    source = _text(data.get("source")).lower()
    if source not in SOURCES:
        raise PaymentInputError("bad_source")
    kind = _text(data.get("kind")).lower() or ("books" if source == "woocommerce" else "registration")
    if kind not in KINDS:
        raise PaymentInputError("bad_kind")
    order_id = _text(data.get("order_id"), 40)
    if not _ORDER_RE.match(order_id):
        raise PaymentInputError("bad_order_id")
    if kind == "credit":
        return _parse_credit(data, source, order_id)
    student_code = re.sub(r"\s+", " ", _text(data.get("student_code"), 80))
    if not _CODE_RE.match(student_code):
        raise PaymentInputError("bad_student_code")
    currency = _text(data.get("currency"), 10).upper()
    if not _CURRENCY_RE.match(currency):
        raise PaymentInputError("bad_currency")
    paid_at = _text(data.get("paid_at"), 10)
    if not re.match(r"^\d{4}-\d{2}-\d{2}$", paid_at):
        raise PaymentInputError("bad_paid_at")
    total = _amount(data.get("total"))
    if total <= 0:
        raise PaymentInputError("bad_amount")

    raw_lines = data.get("lines")
    if not isinstance(raw_lines, list) or not raw_lines or len(raw_lines) > MAX_LINES:
        raise PaymentInputError("bad_lines")
    lines = []
    for raw in raw_lines:
        if not isinstance(raw, dict):
            raise PaymentInputError("bad_lines")
        quantity = _amount(raw.get("quantity", 1))
        if quantity <= 0:
            raise PaymentInputError("bad_lines")
        lines.append({
            "code": _text(raw.get("code"), 60),
            "name": _text(raw.get("name"), 200) or _text(raw.get("code"), 60) or "Item",
            "quantity": quantity,
            "unit_price": _price(raw.get("unit_price", 0)),
        })
    lines_total = round(sum(line["quantity"] * line["unit_price"] for line in lines), 2)
    return {
        "source": source,
        "kind": kind,
        "origin": f"{SOURCES[source]}-{order_id}",
        "student_code": student_code,
        "currency": currency,
        "total": total,
        "paid_at": paid_at,
        "gateway_ref": _text(data.get("gateway_ref"), 100),
        "lines": lines,
        "lines_total": lines_total,
    }


def _common_fields(data):
    currency = _text(data.get("currency"), 10).upper()
    if not _CURRENCY_RE.match(currency):
        raise PaymentInputError("bad_currency")
    paid_at = _text(data.get("paid_at"), 10)
    if not re.match(r"^\d{4}-\d{2}-\d{2}$", paid_at):
        raise PaymentInputError("bad_paid_at")
    total = _amount(data.get("total"))
    if total <= 0:
        raise PaymentInputError("bad_amount")
    return currency, paid_at, total


def _parse_credit(data, source, order_id):
    """
    دفعة مصروفات لطالب واحد أو أكتر في نفس الدفعة (قيود زي المحاسب، شوف record_credit):
      allocations: [{student_code, amount, note, branch}]   branch: NCR / MAD / DOK / ONL / HAY8 (بيختاره الدافع)
      fee: رسوم الدفع الأونلاين (Stripe بيخصمها، مابتتسجلش)
    """
    currency, paid_at, total = _common_fields(data)
    raw = data.get("allocations")
    if not isinstance(raw, list) or not raw or len(raw) > MAX_ALLOCATIONS:
        raise PaymentInputError("bad_allocations")
    allocations, seen = [], set()
    for item in raw:
        if not isinstance(item, dict):
            raise PaymentInputError("bad_allocations")
        code = re.sub(r"\s+", " ", _text(item.get("student_code"), 80))
        if not _CODE_RE.match(code):
            raise PaymentInputError("bad_student_code")
        amount = _amount(item.get("amount"))
        if amount <= 0 or code.upper() in seen:
            raise PaymentInputError("bad_allocations")
        seen.add(code.upper())
        branch = _text(item.get("branch"), 10).upper()
        if branch and branch not in BRANCHES:
            raise PaymentInputError("bad_branch")
        allocations.append({"student_code": code, "amount": amount, "note": _text(item.get("note"), 120),
                            "branch": branch})
    fee = _amount(data.get("fee", 0))
    return {
        "source": source,
        "kind": "credit",
        "origin": f"{SOURCES[source]}-{order_id}",
        "currency": currency,
        "total": total,
        "paid_at": paid_at,
        "gateway_ref": _text(data.get("gateway_ref"), 100),
        "allocations": allocations,
        "fee": fee,
        "allocations_total": round(sum(a["amount"] for a in allocations) + fee, 2),
        # quick = الدفع السريع من غير تسجيل دخول (فورم 9): كل طالب بيوصله إيصال على إيميله في Odoo
        "channel": "quick" if _text(data.get("channel"), 20).lower() == "quick" else "",
    }


def _call(models, uid, model, method, args, kwargs=None):
    return models.execute_kw(odoo.ODOO_DB, uid, odoo.ODOO_PASSWORD, model, method, args, kwargs or {})


def _one_id(value):
    return value[0] if isinstance(value, (list, tuple)) and value else None


def record_payment(payment):
    """
    بيسجل الدفعة في Odoo كمسودة. بيرجع dict:
      {"invoice_id", "payment_id", "already_recorded", "warnings": [...]}
    بيرمي PaymentRecordError لو مش هينفع يتسجل (والطلب يتراجع يدويًا)، وأي استثناء تاني = Odoo مش متاح.
    """
    if payment.get("kind") == "credit":
        return record_credit(payment)
    uid, models = odoo._get_connection()
    warnings = []

    # ---- 1) مسجلة قبل كده؟ ----
    existing = _call(models, uid, "account.move", "search_read",
                     [[["invoice_origin", "=", payment["origin"]], ["type", "=", "out_invoice"],
                       ["state", "!=", "cancel"]]],
                     {"fields": ["id", "partner_id", "currency_id", "company_id"], "limit": 1})

    # ---- 2) الطالب بالكود (مطابقة تامة، وإلا من غير مسافات وحالة الحروف) ----
    students = _find_students_by_code(models, uid, payment["student_code"])
    if not students:
        raise PaymentRecordError("student_not_found")
    if len(students) > 1:
        raise PaymentRecordError("student_code_ambiguous")
    student = students[0]
    partner_id = _one_id(student.get("partner_id"))
    if not partner_id:
        raise PaymentRecordError("student_has_no_partner")

    # ---- 3) الدفاتر والشركة ----
    sale_journal_id = SALE_JOURNALS[payment["kind"]]
    journals = {j["id"]: j for j in _call(models, uid, "account.journal", "read",
                                           [[sale_journal_id, STRIPE_JOURNAL_ID]],
                                           {"fields": ["type", "company_id"]})}
    sale_journal, bank_journal = journals.get(sale_journal_id), journals.get(STRIPE_JOURNAL_ID)
    if not sale_journal or sale_journal.get("type") != "sale" or not bank_journal or bank_journal.get("type") != "bank":
        raise PaymentRecordError("journal_misconfigured")
    company_id = _one_id(bank_journal.get("company_id"))
    if _one_id(sale_journal.get("company_id")) != company_id:
        raise PaymentRecordError("journals_in_different_companies")

    currencies = _call(models, uid, "res.currency", "search_read",
                       [[["name", "=", payment["currency"]]]], {"fields": ["id"], "limit": 1})
    if not currencies:
        raise PaymentRecordError("currency_not_in_odoo")
    currency_id = currencies[0]["id"]

    if existing:
        invoice_id = existing[0]["id"]
        already = True
    else:
        invoice_id = _create_invoice(models, uid, payment, student, partner_id, sale_journal_id, company_id,
                                     currency_id, warnings)
        already = False

    # ---- 4) الدفعة (مسودة، مربوطة بالفاتورة). لو كانت اتعملت قبل كده مانكررهاش ----
    payments = _call(models, uid, "account.payment", "search_read",
                     [[["communication", "=", _communication(payment)], ["state", "!=", "cancelled"]]],
                     {"fields": ["id"], "limit": 1})
    if payments:
        payment_id = payments[0]["id"]
    else:
        payment_id = _create_payment(models, uid, payment, partner_id, invoice_id, company_id, currency_id)
    return {"invoice_id": invoice_id, "payment_id": payment_id, "already_recorded": already and bool(payments),
            "warnings": warnings}


def _normalize_code(code):
    """الكود من غير أي مسافات وبحروف كبيرة: 'ma-2026-[bro4]onl-037519' = 'MA-2026-[BRO4] ONL-037519'"""
    return re.sub(r"\s+", "", str(code or "")).upper()


def _find_students_by_code(models, uid, code):
    """
    مطابقة تامة الأول. لو مفيش، الطالب بيكون كتب الكود بإيده بمسافة زيادة/ناقصة أو حروف صغيرة: بندور بالأرقام اللي في آخر
    الكود (مسلسل الطالب) ونقارن بعد شيل المسافات وتوحيد الحروف. أي رقم مختلف = مش هو. أكتر من طالب = مرفوض (ambiguous).
    """
    fields = {"fields": ["id", "partner_id", "branch", odoo.STUDENT_CODE_FIELD], "limit": 2}
    digits = re.sub(r"\s+", "", str(code or "")).translate(str.maketrans("٠١٢٣٤٥٦٧٨٩", "0123456789"))
    if re.fullmatch(r"\d{3,8}", digits):
        # المسلسل بس (زي 037699): الطالب اللي آخر رقم في كوده بيساويه
        rows = _call(models, uid, "op.student", "search_read",
                     [[[odoo.STUDENT_CODE_FIELD, "ilike", digits.lstrip("0") or "0"]]], {"fields": fields["fields"], "limit": 50})
        matches = [r for r in rows if (m := re.search(r"(\d+)\s*$", r.get(odoo.STUDENT_CODE_FIELD) or "")) and int(m.group(1)) == int(digits)]
        return matches[:2]
    students = _call(models, uid, "op.student", "search_read", [[[odoo.STUDENT_CODE_FIELD, "=", code]]], fields)
    if students:
        return students
    serial = re.search(r"(\d{4,})\s*$", code)
    if not serial:
        return []
    wanted = _normalize_code(code)
    candidates = _call(models, uid, "op.student", "search_read",
                       [[[odoo.STUDENT_CODE_FIELD, "ilike", serial.group(1)]]],
                       {"fields": fields["fields"], "limit": 50})
    matches = [row for row in candidates if _normalize_code(row.get(odoo.STUDENT_CODE_FIELD)) == wanted]
    if matches:
        logger.info("Payments: student code matched after ignoring spaces/case")
    return matches[:2]


def _communication(payment):
    return f"{payment['origin']} Stripe {payment['gateway_ref']}".strip()


def _branch_analytic(models, uid, student, company_id, warnings):
    """الحساب التحليلي للفرع بنفس كود فرع الطالب جوه شركة الفاتورة (الحسابات متكررة لكل شركة)"""
    branch_id = _one_id(student.get("branch"))
    if not branch_id:
        warnings.append("student_has_no_branch")
        return False
    branch = _call(models, uid, "account.analytic.account", "read", [[branch_id]], {"fields": ["code", "company_id"]})
    if not branch:
        warnings.append("branch_not_found")
        return False
    if _one_id(branch[0].get("company_id")) in (None, company_id):
        return branch_id
    code = branch[0].get("code")
    if code:
        same = _call(models, uid, "account.analytic.account", "search_read",
                     [[["code", "=", code], ["company_id", "in", [company_id, False]]]], {"fields": ["id"], "limit": 1})
        if same:
            return same[0]["id"]
    warnings.append("branch_not_in_company")
    return False


def _create_invoice(models, uid, payment, student, partner_id, journal_id, company_id, currency_id, warnings):
    analytic_id = _branch_analytic(models, uid, student, company_id, warnings)

    codes = sorted({line["code"] for line in payment["lines"] if line["code"]})
    company_ctx = {"force_company": company_id, "allowed_company_ids": [company_id]}
    products = {}  # code -> (product id, income account id)
    if codes:
        found = _call(models, uid, "product.product", "search_read",
                      [[["default_code", "in", codes], ["company_id", "in", [company_id, False]]]],
                      {"fields": ["id", "default_code", "property_account_income_id", "categ_id"],
                       "context": company_ctx})
        category_ids = sorted({_one_id(p.get("categ_id")) for p in found if _one_id(p.get("categ_id"))})
        category_accounts = {}
        if category_ids:
            for category in _call(models, uid, "product.category", "read", [category_ids],
                                  {"fields": ["property_account_income_categ_id"], "context": company_ctx}):
                category_accounts[category["id"]] = _one_id(category.get("property_account_income_categ_id"))
        for product in found:
            account = (_one_id(product.get("property_account_income_id"))
                       or category_accounts.get(_one_id(product.get("categ_id"))))
            products.setdefault(product["default_code"], (product["id"], account))
    missing = [code for code in codes if code not in products]
    if missing:
        warnings.append("product_code_not_found:" + ",".join(missing[:10]))

    # حساب الإيراد للسطور اللي من غير منتج (شحن/رسوم/كود مش موجود): حساب الدفتر الافتراضي،
    # ولو الدفتر مالوش (زي دفتر مبيعات الكتب) نفس حساب أول منتج في الفاتورة. Odoo بيرفض سطر من غير حساب.
    journal = _call(models, uid, "account.journal", "read", [[journal_id]], {"fields": ["default_credit_account_id"]})
    fallback_account = _one_id(journal[0].get("default_credit_account_id")) if journal else None
    if not fallback_account:
        fallback_account = next((acc for _, acc in products.values() if acc), None)
    if not fallback_account and payment["kind"] == "books":
        categories = _call(models, uid, "product.category", "search_read", [[["name", "=", BOOKS_CATEGORY]]],
                           {"fields": ["property_account_income_categ_id"], "limit": 1, "context": company_ctx})
        if categories:
            fallback_account = _one_id(categories[0].get("property_account_income_categ_id"))

    invoice_lines = []
    for line in payment["lines"]:
        vals = {"name": line["name"], "quantity": line["quantity"], "price_unit": line["unit_price"]}
        product_id, account = products.get(line["code"], (None, None))
        if product_id:
            vals["product_id"] = product_id
        account = account or fallback_account
        if not account:
            raise PaymentRecordError("no_income_account")
        vals["account_id"] = account
        if analytic_id:
            vals["analytic_account_id"] = analytic_id
        invoice_lines.append((0, 0, vals))

    if abs(payment["lines_total"] - payment["total"]) > 0.01:
        warnings.append(f"lines_total_differs:{payment['lines_total']}!={payment['total']}")

    note = [f"Paid online by Stripe on WordPress ({payment['source']}), order {payment['origin']}.",
            f"Stripe reference: {payment['gateway_ref'] or '-'}. Amount paid: {payment['total']} {payment['currency']}.",
            "Created automatically as a draft: review, then post the invoice before the payment."]
    if warnings:
        note.append("Check: " + "; ".join(warnings))

    vals = {
        "type": "out_invoice",
        "partner_id": partner_id,
        "student_id": student["id"],
        "journal_id": journal_id,
        "company_id": company_id,
        "currency_id": currency_id,
        "invoice_date": payment["paid_at"],
        "invoice_origin": payment["origin"],
        "ref": payment["gateway_ref"] or payment["origin"],
        "narration": "\n".join(note),
        "invoice_line_ids": invoice_lines,
    }
    if analytic_id:
        vals["analytic_account_id"] = analytic_id
    return _call(models, uid, "account.move", "create", [vals],
                 {"context": {"default_type": "out_invoice", "allowed_company_ids": [company_id]}})


def _create_payment(models, uid, payment, partner_id, invoice_id, company_id, currency_id,
                    amount=None, communication=None, analytic_id=None):
    methods = _call(models, uid, "account.payment.method", "search_read",
                    [[["code", "=", "manual"], ["payment_type", "=", "inbound"]]], {"fields": ["id"], "limit": 1})
    if not methods:
        raise PaymentRecordError("no_inbound_payment_method")
    vals = {
        "payment_type": "inbound",
        "partner_type": "customer",
        "partner_id": partner_id,
        "amount": payment["total"] if amount is None else amount,
        "currency_id": currency_id,
        "journal_id": STRIPE_JOURNAL_ID,
        "payment_method_id": methods[0]["id"],
        "payment_date": payment["paid_at"],
        "communication": communication or _communication(payment),
    }
    if invoice_id:
        vals["invoice_ids"] = [(6, 0, [invoice_id])]
    if analytic_id:
        vals["analytic_account_id"] = analytic_id
    return _call(models, uid, "account.payment", "create", [vals],
                 {"context": {"allowed_company_ids": [company_id]}})


# ===== مدفوعات المصروفات: نفس قيود المحاسب (2026-12-05) =====
# 1) دفتر Stripe (مدينة نصر): من Stripe إلى وسيط للتحويلات.
# 2) مدينة نصر: من وسيط للتحويلات إلى حساب الفرع اللي اختاره الدافع (لطالب مدينة نصر: إلى حساب الطالب مباشرة).
# 3) دفتر الفرع (شركة الفرع): من حساب "مدينة نصر" إلى حساب الطالب في الفرع.
# الفرع بيختاره الدافع لكل طالب (الطالب ممكن يغير فرعه، فكود الطالب مش مرجع). رسوم الدفع الأونلاين مابتتسجلش:
# Stripe بيخصمها ومابتوصلش البنك. كل القيود مسودات والمحاسب بيراجع ويرحّل.
TRANSIT_ACCOUNT = os.getenv("PAYMENT_TRANSIT_ACCOUNT", "10502").strip() or "10502"        # وسيط للتحويلات
HOME_ACCOUNT_IN_BRANCH = os.getenv("PAYMENT_HOME_ACCOUNT", "10601").strip() or "10601"   # "مدينة نصر" في دفاتر الفروع
# الفرع: (الاسم، شركة الفرع في Odoo، حساب الفرع في مدينة نصر، دفتر القيود العامة في شركة الفرع)
BRANCHES = {
    "NCR": ("مدينة نصر", 1, None, _int_env("PAYMENT_JOURNAL_NCR", "3")),
    "MAD": ("المعادي", _int_env("PAYMENT_COMPANY_MAD", "3"), "10602", _int_env("PAYMENT_JOURNAL_MAD", "46")),
    "DOK": ("الدقي", _int_env("PAYMENT_COMPANY_DOK", "2"), "10603", _int_env("PAYMENT_JOURNAL_DOK", "42")),
    "ONL": ("أونلاين", _int_env("PAYMENT_COMPANY_ONL", "8"), "10604", _int_env("PAYMENT_JOURNAL_ONL", "36")),
    "HAY8": ("الحي الثامن", _int_env("PAYMENT_COMPANY_HAY8", "9"), "10607", _int_env("PAYMENT_JOURNAL_HAY8", "96")),
}


def _account_id(models, uid, code, company_id):
    found = _call(models, uid, "account.account", "search_read",
                  [[["code", "=", code], ["company_id", "=", company_id]]], {"fields": ["id"], "limit": 1})
    if not found:
        raise PaymentRecordError(f"account_{code}_missing_in_company_{company_id}")
    return found[0]["id"]


def _receivable_id(models, uid, partner_id, company_id):
    """حساب الطالب (العملاء) جوه شركة معينة"""
    ctx = {"force_company": company_id, "allowed_company_ids": [company_id]}
    rows = _call(models, uid, "res.partner", "read", [[partner_id]],
                 {"fields": ["property_account_receivable_id", "company_id"], "context": ctx})
    if not rows:
        raise PaymentRecordError("student_has_no_partner")
    owner = _one_id(rows[0].get("company_id"))
    if owner not in (None, company_id):
        raise PaymentRecordError(f"student_partner_in_company_{owner}")
    account = _one_id(rows[0].get("property_account_receivable_id"))
    if not account:
        raise PaymentRecordError(f"no_receivable_in_company_{company_id}")
    return account


class _Money:
    """المبلغ بعملة الدفع + المقابل بعملة الشركة (Odoo مابيحسبش التحويل لوحده في القيود اليدوية من الـ API)"""

    def __init__(self, models, uid, currency, paid_at):
        self.models, self.uid, self.paid_at = models, uid, paid_at
        rows = _call(models, uid, "res.currency", "search_read", [[["name", "=", currency]]], {"fields": ["id"], "limit": 1})
        if not rows:
            raise PaymentRecordError("currency_not_in_odoo")
        self.currency_id = rows[0]["id"]
        self._rates, self._companies = {}, {}

    def company_currency(self, company_id):
        if company_id not in self._companies:
            rows = _call(self.models, self.uid, "res.company", "read", [[company_id]], {"fields": ["currency_id"]})
            self._companies[company_id] = _one_id(rows[0].get("currency_id")) if rows else None
        return self._companies[company_id]

    def _rate(self, currency_id, company_id):
        if currency_id not in self._rates:
            self._rates[currency_id] = {}
        cache = self._rates[currency_id]
        if company_id not in cache:
            rates = _call(self.models, self.uid, "res.currency.rate", "search_read",
                          [[["currency_id", "=", currency_id], ["company_id", "in", [company_id, False]],
                            ["name", "<=", self.paid_at]]], {"fields": ["rate"], "order": "name desc", "limit": 1})
            cache[company_id] = rates[0]["rate"] if rates and rates[0].get("rate") else None
        return cache[company_id]

    def currency(self, name):
        rows = _call(self.models, self.uid, "res.currency", "search_read", [[["name", "=", name]]], {"fields": ["id"], "limit": 1})
        if not rows:
            raise PaymentRecordError("currency_not_in_odoo")
        return rows[0]["id"]

    def line(self, company_id, amount, debit, currency_id=None):
        """قيم سطر القيد: debit/credit بعملة الشركة، و amount_currency لو العملة مختلفة (افتراضيًا عملة الدفع)"""
        currency_id = currency_id or self.currency_id
        company_currency = self.company_currency(company_id)
        vals = {"debit": 0.0, "credit": 0.0}
        if company_currency == currency_id:
            local = round(amount, 2)
        else:
            foreign = self._rate(currency_id, company_id)
            if not foreign:
                raise PaymentRecordError("no_currency_rate")
            local = round(amount * (self._rate(company_currency, company_id) or 1.0) / foreign, 2)
            vals.update({"currency_id": currency_id, "amount_currency": amount if debit else -amount})
        vals["debit" if debit else "credit"] = local
        return vals


# صافي الدفعة الفعلي في Stripe (بعد رسومه) -> دفتر Stripe يطابق المنصة، والفرق مصروف على المركز
STRIPE_API_KEY = os.getenv("STRIPE_API_KEY", "").strip()           # مفتاح قراءة بس (Restricted key)
FEE_DIFF_ACCOUNT = os.getenv("PAYMENT_FEE_ACCOUNT", "50602").strip() or "50602"  # مصروفات بنكيه - on line transfer
_ZERO_DECIMAL = {"BIF", "CLP", "DJF", "GNF", "JPY", "KMF", "KRW", "MGA", "PYG", "RWF", "UGX", "VND", "VUV", "XAF", "XOF", "XPF"}


def stripe_net(gateway_ref):
    """
    (الصافي، العملة) من Stripe للدفعة دي، بعملة رصيد Stripe (balance transaction). None لو مفيش مفتاح أو Stripe
    مارد، وساعتها القيد بيتسجل بالمبلغ الكامل زي الأول ومعاه تنبيه للمحاسب.
    """
    ref = str(gateway_ref or "").strip()
    if not STRIPE_API_KEY or not re.match(r"^(pi|ch)_[A-Za-z0-9]+$", ref):
        return None
    import requests
    try:
        if ref.startswith("pi_"):
            url = f"https://api.stripe.com/v1/payment_intents/{ref}"
            params = {"expand[]": "latest_charge.balance_transaction"}
        else:
            url = f"https://api.stripe.com/v1/charges/{ref}"
            params = {"expand[]": "balance_transaction"}
        response = requests.get(url, params=params, auth=(STRIPE_API_KEY, ""), timeout=10)
        if response.status_code != 200:
            logger.warning("Payments: Stripe lookup failed (HTTP %s)", response.status_code)
            return None
        data = response.json()
        charge = data.get("latest_charge") if ref.startswith("pi_") else data
        bt = charge.get("balance_transaction") if isinstance(charge, dict) else None
        if not isinstance(bt, dict) or not isinstance(bt.get("net"), int):
            logger.warning("Payments: Stripe has no balance transaction for this payment yet")
            return None
        currency = str(bt.get("currency") or "").upper()
        net = bt["net"] if currency in _ZERO_DECIMAL else bt["net"] / 100
        return round(net, 2), currency
    except Exception as exc:
        logger.warning("Payments: Stripe lookup failed (%s)", type(exc).__name__)
        return None


def _entry(models, uid, journal_id, company_id, date, ref, lines):
    """قيد يومية مسودة. لو نفس المرجع موجود في نفس الدفتر (ومش ملغي) بنرجعه من غير ما نكرره"""
    found = _call(models, uid, "account.move", "search_read",
                  [[["ref", "=", ref], ["journal_id", "=", journal_id], ["state", "!=", "cancel"]]],
                  {"fields": ["id"], "limit": 1})
    if found:
        return found[0]["id"], False
    vals = {"type": "entry", "journal_id": journal_id, "date": date, "ref": ref,
            "line_ids": [(0, 0, line) for line in lines]}
    return _call(models, uid, "account.move", "create", [vals],
                 {"context": {"allowed_company_ids": [company_id], "default_type": "entry"}}), True


def record_credit(payment):
    """
    دفعة مصروفات من ووردبريس (طالب أو أكتر، ولكل طالب فرع اختاره الدافع) = قيود مسودة زي ما المحاسب بيعملها بإيده:
      1) دفتر Stripe: مدين Stripe / دائن وسيط للتحويلات (سطر لكل طالب عليه اسمه وكوده والفرع).
      2) مدينة نصر: مدين وسيط للتحويلات / دائن حساب الفرع (طالب مدينة نصر: دائن حساب الطالب مباشرة).
      3) دفتر الفرع: مدين "مدينة نصر" / دائن حساب الطالب في الفرع.
    طالب من غير فرع (إصدار قديم من الفورم): القيد الأول بس، والمحاسب يكمّل زي الأول.
    كل الطلاب والحسابات بتتأكد قبل ما يتكتب أي قيد، وإعادة نفس الدفعة مابتكررش حاجة (المرجع فيه رقم الإدخال).
    """
    uid, models = odoo._get_connection()
    warnings = []
    bank = _call(models, uid, "account.journal", "read", [[STRIPE_JOURNAL_ID]],
                 {"fields": ["type", "company_id", "default_debit_account_id"]})
    if not bank or bank[0].get("type") != "bank" or not _one_id(bank[0].get("default_debit_account_id")):
        raise PaymentRecordError("journal_misconfigured")
    home = _one_id(bank[0].get("company_id"))
    stripe_account = _one_id(bank[0].get("default_debit_account_id"))
    money = _Money(models, uid, payment["currency"], payment["paid_at"])
    transit = _account_id(models, uid, TRANSIT_ACCOUNT, home)

    # ---- كل حاجة تتأكد الأول: الطلاب، الحسابات، الدفاتر ----
    resolved = []
    for allocation in payment["allocations"]:
        students = _find_students_by_code(models, uid, allocation["student_code"])
        if len(students) != 1:
            raise PaymentRecordError("student_not_found" if not students else "student_code_ambiguous")
        partner_id = _one_id(students[0].get("partner_id"))
        if not partner_id:
            raise PaymentRecordError("student_has_no_partner")
        code = students[0].get(odoo.STUDENT_CODE_FIELD) or allocation["student_code"]
        branch = allocation.get("branch") or ""
        if not branch:
            # فورم مافيهاش خانة فرع (زي فورم 9): الفرع اللي في كود الطالب، والمحاسب يراجع
            branch = odoo.branch_key(code) or ""
            if branch:
                warnings.append(f"branch_from_code:{code}")
        plan = None
        if branch:
            label, company_id, branch_account, journal_id = BRANCHES[branch]
            if branch_account is None:  # مدينة نصر نفسها
                plan = {"label": label, "step2": (journal_id, _receivable_id(models, uid, partner_id, home))}
            else:
                plan = {"label": label,
                        "step2": (BRANCHES["NCR"][3], _account_id(models, uid, branch_account, home)),
                        "step3": (journal_id, company_id, _account_id(models, uid, HOME_ACCOUNT_IN_BRANCH, company_id),
                                  _receivable_id(models, uid, partner_id, company_id))}
            for jid, cid in [(plan["step2"][0], home)] + ([(journal_id, company_id)] if "step3" in plan else []):
                journal = _call(models, uid, "account.journal", "read", [[jid]], {"fields": ["company_id"]})
                if not journal or _one_id(journal[0].get("company_id")) != cid:
                    raise PaymentRecordError(f"journal_{jid}_not_in_company_{cid}")
        else:
            warnings.append(f"no_branch:{code}")
        resolved.append((allocation, partner_id, code, plan))

    paid = round(sum(a["amount"] for a in payment["allocations"]), 2)
    if abs(round(paid + payment["fee"], 2) - payment["total"]) > 0.01:
        warnings.append(f"amounts_differ:{round(paid + payment['fee'], 2)}!={payment['total']}")

    def describe(code, plan, allocation):
        text = f"{code} - {plan['label']}" if plan else f"{code} - الفرع غير محدد"
        return f"{text} - {allocation['note']}" if allocation["note"] else text

    # ---- فرق رسوم Stripe: نصيب كل طالب بنسبة مبلغه، وبيتحمله فرعه (قرار صاحب المشروع 2026-12-08) ----
    # الصافي اللي نزل Stripe فعلًا (بعملة رصيد Stripe). مدينة نصر بتحوّل للفرع الصافي بس، والفرع بيتحمل الفرق على
    # 50602 عنده، والطالب بياخد مبلغه كامل. من غير Stripe: الفرق صفر (زي الأول).
    net = stripe_net(payment["gateway_ref"])
    shares = [0.0] * len(resolved)
    if net:
        net_in_payment = net[0]
        if net[1] != payment["currency"]:
            rate_net = money._rate(money.currency(net[1]), home)
            rate_pay = money._rate(money.currency_id, home)
            if not rate_net or not rate_pay:
                raise PaymentRecordError("no_currency_rate")
            net_in_payment = round(net[0] * rate_pay / rate_net, 2)
        diff = round(paid - net_in_payment, 2)
        for i, (allocation, _p, _c, _plan) in enumerate(resolved):
            shares[i] = round(diff * allocation["amount"] / paid, 2) if paid else 0.0
        shares[-1] = round(diff - sum(shares[:-1]), 2)  # التقريب على آخر طالب
    elif STRIPE_API_KEY:
        warnings.append("stripe_net_unavailable")

    def fee_lines(company_id, amount, share, name, partner_id, credit_account, net_account):
        """مدين net_account بالصافي + مدين 50602 بالنصيب / دائن credit_account بالمبلغ كامل (متوازن بعملة الشركة)"""
        full = dict(money.line(company_id, amount, False), account_id=credit_account, partner_id=partner_id, name=name)
        part = dict(money.line(company_id, round(amount - share, 2), True), account_id=net_account, partner_id=partner_id, name=name)
        lines = [part, full]
        rest = round(full["credit"] - part["debit"], 2)
        if abs(rest) >= 0.01:
            fee = {"account_id": _account_id(models, uid, FEE_DIFF_ACCOUNT, company_id), "partner_id": partner_id,
                   "name": f"{name} - Stripe fee difference", "debit": max(rest, 0.0), "credit": max(-rest, 0.0)}
            if "currency_id" in full:
                fee.update({"currency_id": full["currency_id"], "amount_currency": share})
            lines.insert(1, fee)
        return lines

    # ---- 1) Stripe -> وسيط للتحويلات: الصافي لكل طالب (الطالب من غير فرع: كامل، والفرق على مدينة نصر) ----
    ref = f"{payment['origin']} Stripe {payment['gateway_ref']}".strip()
    lines = []
    for i, (allocation, partner_id, code, plan) in enumerate(resolved):
        name = describe(code, plan, allocation)
        if plan:
            lines.append(dict(money.line(home, round(allocation["amount"] - shares[i], 2), False), account_id=transit,
                              partner_id=partner_id, name=name))
        else:
            full = dict(money.line(home, allocation["amount"], False), account_id=transit, partner_id=partner_id, name=name)
            lines.append(full)
            if abs(shares[i]) >= 0.01:
                fee = dict(money.line(home, abs(shares[i]), shares[i] > 0), account_id=_account_id(models, uid, FEE_DIFF_ACCOUNT, home),
                           name=f"{name} - Stripe fee difference")
                lines.append(fee)
    credited = round(sum(l["credit"] - l["debit"] for l in lines), 2)
    if net:
        debit = dict(money.line(home, net[0], True, currency_id=money.currency(net[1])), account_id=stripe_account,
                     name=f"{payment['origin']} Stripe (net)")
    else:
        debit = dict(money.line(home, paid, True), account_id=stripe_account, name=f"{payment['origin']} Stripe")
    debit["debit"] = credited  # التقريب مايكسرش توازن القيد
    move_ids, created = [], 0
    move_id, new = _entry(models, uid, STRIPE_JOURNAL_ID, home, payment["paid_at"], ref, [debit] + lines)
    move_ids.append(move_id)
    created += new

    # ---- 2 و 3) لكل طالب: الصافي للفرع، والفرع بيكمّل للطالب مبلغه والفرق على 50602 عنده ----
    for i, (allocation, partner_id, code, plan) in enumerate(resolved):
        if not plan:
            continue
        amount, share, name = allocation["amount"], shares[i], describe(code, plan, allocation)
        net_amount = round(amount - share, 2)
        step_ref = f"{payment['origin']} {code} {plan['label']}"
        journal_id, target = plan["step2"]
        if "step3" in plan:
            step2 = [dict(money.line(home, net_amount, True), account_id=transit, partner_id=partner_id, name=name),
                     dict(money.line(home, net_amount, False), account_id=target, partner_id=partner_id, name=name)]
        else:  # طالب مدينة نصر: الفرق على مدينة نصر نفسها
            step2 = fee_lines(home, amount, share, name, partner_id, target, transit)
        move_id, new = _entry(models, uid, journal_id, home, payment["paid_at"], step_ref, step2)
        move_ids.append(move_id)
        created += new
        if "step3" in plan:
            journal_id, company_id, home_account, receivable = plan["step3"]
            move_id, new = _entry(models, uid, journal_id, company_id, payment["paid_at"], step_ref,
                                  fee_lines(company_id, amount, share, name, partner_id, receivable, home_account))
            move_ids.append(move_id)
            created += new
    return {"invoice_id": None, "payment_id": move_ids[0], "payment_ids": move_ids, "move_ids": move_ids,
            "already_recorded": created == 0, "warnings": sorted(set(warnings))}
