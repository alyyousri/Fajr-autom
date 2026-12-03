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
MAX_ALLOCATIONS = 10  # أقصى عدد طلاب في دفعة واحدة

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
    دفعة مصروفات = رصيد على حساب الطالب (من غير فاتورة)، لطالب واحد أو أكتر في نفس الدفعة:
      allocations: [{student_code, amount, note}]   fee: رسوم الدفع الأونلاين (إيراد للمركز، مش رصيد للطالب)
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
        allocations.append({"student_code": code, "amount": amount, "note": _text(item.get("note"), 120)})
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


def record_credit(payment):
    """
    دفعة مصروفات من ووردبريس = **رصيد** على حساب كل طالب (دفعة مسودة لكل طالب في دفتر Stripe، من غير فاتورة).
    لما الموظف يرحّل فاتورة الطالب بعدين، Odoo بيعرض الرصيد جنبها (Outstanding credits) ويتسدد بضغطة.
    رسوم الدفع الأونلاين إيراد للمركز: فاتورة صغيرة بيها على أول طالب، ودفعته بتغطيها والباقي يفضل رصيد.
    إعادة نفس الدفعة مابتكررش حاجة (رقم الإدخال في invoice_origin والـ communication).
    """
    uid, models = odoo._get_connection()
    warnings = []

    fee_journal_id = SALE_JOURNALS["registration"]
    journals = {j["id"]: j for j in _call(models, uid, "account.journal", "read",
                                           [[fee_journal_id, STRIPE_JOURNAL_ID]],
                                           {"fields": ["type", "company_id"]})}
    fee_journal, bank_journal = journals.get(fee_journal_id), journals.get(STRIPE_JOURNAL_ID)
    if not fee_journal or fee_journal.get("type") != "sale" or not bank_journal or bank_journal.get("type") != "bank":
        raise PaymentRecordError("journal_misconfigured")
    company_id = _one_id(bank_journal.get("company_id"))
    if _one_id(fee_journal.get("company_id")) != company_id:
        raise PaymentRecordError("journals_in_different_companies")
    currencies = _call(models, uid, "res.currency", "search_read",
                       [[["name", "=", payment["currency"]]]], {"fields": ["id"], "limit": 1})
    if not currencies:
        raise PaymentRecordError("currency_not_in_odoo")
    currency_id = currencies[0]["id"]

    # كل الطلاب لازم يتلقوا قبل ما نكتب أي حاجة (مافيش تسجيل نص دفعة)
    resolved = []
    for allocation in payment["allocations"]:
        students = _find_students_by_code(models, uid, allocation["student_code"])
        if len(students) != 1:
            raise PaymentRecordError("student_not_found" if not students else "student_code_ambiguous")
        partner_id = _one_id(students[0].get("partner_id"))
        if not partner_id:
            raise PaymentRecordError("student_has_no_partner")
        code = students[0].get(odoo.STUDENT_CODE_FIELD) or allocation["student_code"]
        resolved.append((allocation, students[0], partner_id, code))
    if abs(payment["allocations_total"] - payment["total"]) > 0.01:
        warnings.append(f"amounts_differ:{payment['allocations_total']}!={payment['total']}")

    # رسوم الدفع الأونلاين: فاتورة على أول طالب
    fee_invoice_id = None
    if payment["fee"] > 0:
        first_student, first_partner = resolved[0][1], resolved[0][2]
        existing = _call(models, uid, "account.move", "search_read",
                         [[["invoice_origin", "=", payment["origin"]], ["type", "=", "out_invoice"],
                           ["state", "!=", "cancel"]]], {"fields": ["id"], "limit": 1})
        if existing:
            fee_invoice_id = existing[0]["id"]
        else:
            fee_only = dict(payment, kind="registration", total=payment["fee"], lines_total=payment["fee"],
                            lines=[{"code": "", "name": "Online payment fee", "quantity": 1, "unit_price": payment["fee"]}])
            fee_invoice_id = _create_invoice(models, uid, fee_only, first_student, first_partner, fee_journal_id,
                                             company_id, currency_id, warnings)

    payment_ids, created = [], 0
    for index, (allocation, student, partner_id, code) in enumerate(resolved):
        communication = f"{payment['origin']} Stripe {payment['gateway_ref']} {code}".replace("  ", " ").strip()
        if allocation["note"]:
            communication += f" - {allocation['note']}"
        found = _call(models, uid, "account.payment", "search_read",
                      [[["communication", "=", communication], ["state", "!=", "cancelled"]]], {"fields": ["id"], "limit": 1})
        if found:
            payment_ids.append(found[0]["id"])
            continue
        with_fee = index == 0 and fee_invoice_id
        analytic_id = _branch_analytic(models, uid, student, company_id, warnings)
        payment_ids.append(_create_payment(
            models, uid, payment, partner_id, fee_invoice_id if with_fee else None, company_id, currency_id,
            amount=round(allocation["amount"] + (payment["fee"] if with_fee else 0), 2),
            communication=communication, analytic_id=analytic_id or None))
        created += 1
    return {"invoice_id": fee_invoice_id, "payment_id": payment_ids[0], "payment_ids": payment_ids,
            "already_recorded": created == 0, "warnings": sorted(set(warnings))}
