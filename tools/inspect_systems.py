"""
inspect_systems.py - فحص قراءة فقط لـ Odoo و Moodle عشان نصمم بوابة الطالب.

بيطبع أسماء الموديلات والحقول والموديولات المتثبتة وأعداد السجلات وأسماء دوال Moodle المسموحة بس،
ومابيطبعش أي بيانات طالب (لا أسماء ولا إيميلات ولا مبالغ). مابيكتبش أي حاجة في Odoo أو Moodle.

بيقرا نفس متغيرات البيئة بتاعة الخدمة: ODOO_URL, ODOO_DB, ODOO_USERNAME, ODOO_PASSWORD, MOODLE_URL, MOODLE_TOKEN.
مكتفي بنفسه (مكتبة بايثون القياسية بس)، فينفع يتشغل في Render Shell:
    curl -s <raw url> | python -
"""
import json
import os
import urllib.error
import urllib.parse
import urllib.request
import xmlrpc.client

ODOO_URL = os.getenv("ODOO_URL", "").strip().rstrip("/")
ODOO_DB = os.getenv("ODOO_DB", "").strip()
ODOO_USERNAME = os.getenv("ODOO_USERNAME", "").strip()
ODOO_PASSWORD = os.getenv("ODOO_PASSWORD", "").strip()
MOODLE_URL = os.getenv("MOODLE_URL", "").strip().rstrip("/")
MOODLE_TOKEN = os.getenv("MOODLE_TOKEN", "").strip()

# موديلات ممكن تكون فيها بيانات البوابة (OpenEduCat + المحاسبة + المبيعات + الخدمات)
CANDIDATE_MODELS = [
    "op.student", "op.course", "op.batch", "op.student.course", "op.category", "op.subject",
    "op.student.fees.details", "op.fees.terms", "op.fees.terms.line",
    "account.move", "account.move.line", "account.payment", "sale.order", "product.pricelist",
    "op.exam", "op.exam.session", "op.exam.attendees", "op.marksheet.register", "op.marksheet.line",
    "op.result.line", "op.result.template",
    "op.session", "op.timing", "op.attendance.sheet", "op.attendance.line",
    "op.admission", "op.admission.register",
    "helpdesk.ticket", "approval.request", "project.task", "crm.lead",
    "op.student.grade", "student.evaluation", "op.batch.line", "payment.acquirer", "payment.transaction",
]
# الموديلات اللي نطبع حقولها (أسماء وأنواع بس). الجولة الأولى شملت op.student و account.move وغيرهم
FIELDS_OF = [
    "op.student.grade", "student.evaluation", "op.timing", "op.batch.line", "op.course", "payment.acquirer",
]
INTERESTING_MODULES = (
    "openeducat", "op_", "account", "sale", "payment", "website", "helpdesk", "approval",
    "portal", "fees", "exam", "timetable", "attendance", "branch",
)


def section(title):
    print(f"\n===== {title} =====")


def short_error(exc):
    text = str(getattr(exc, "faultString", "") or exc).strip().splitlines()
    return (text[-1] if text else type(exc).__name__)[:160]


def inspect_odoo():
    section("Odoo")
    if not all([ODOO_URL, ODOO_DB, ODOO_USERNAME, ODOO_PASSWORD]):
        print("Odoo variables are incomplete - skipped")
        return
    common = xmlrpc.client.ServerProxy(f"{ODOO_URL}/xmlrpc/2/common")
    try:
        print("version:", common.version().get("server_version"))
        uid = common.authenticate(ODOO_DB, ODOO_USERNAME, ODOO_PASSWORD, {})
    except Exception as exc:
        print("connection failed:", short_error(exc))
        if "does not exist" in str(exc):
            try:  # أسماء قواعد البيانات بس (مش بيانات طلاب) عشان نصلح ODOO_DB
                print("databases on this server:", xmlrpc.client.ServerProxy(f"{ODOO_URL}/xmlrpc/2/db").list())
            except Exception as list_exc:
                print("cannot list databases:", short_error(list_exc))
        return
    if not uid:
        print("authentication failed")
        return
    models = xmlrpc.client.ServerProxy(f"{ODOO_URL}/xmlrpc/2/object", allow_none=True)

    def call(model, method, args, kwargs=None):
        return models.execute_kw(ODOO_DB, uid, ODOO_PASSWORD, model, method, args, kwargs or {})

    section("Installed modules (relevant)")
    try:
        rows = call("ir.module.module", "search_read", [[["state", "=", "installed"]]], {"fields": ["name"]})
        names = sorted(r["name"] for r in rows)
        print(", ".join(n for n in names if any(k in n for k in INTERESTING_MODULES)))
        print(f"(total installed: {len(names)})")
    except Exception as exc:
        print("no access:", short_error(exc))

    section("Models: exists / record count")
    try:
        existing = {r["model"] for r in call("ir.model", "search_read",
                                             [[["model", "in", CANDIDATE_MODELS]]], {"fields": ["model"]})}
    except Exception as exc:
        print("cannot read ir.model:", short_error(exc))
        existing = set(CANDIDATE_MODELS)
    for model in CANDIDATE_MODELS:
        if model not in existing:
            print(f"  {model:28} -")
            continue
        try:
            print(f"  {model:28} {call(model, 'search_count', [[]])}")
        except Exception as exc:
            print(f"  {model:28} exists, no access ({short_error(exc)})")

    section("Student categories (op.category names)")
    try:
        for row in call("op.category", "search_read", [[]], {"fields": ["name"], "limit": 50}):
            print(f"  {row['id']}: {row['name']}")
    except Exception as exc:
        print("no access:", short_error(exc))

    section("Where are students' fees? (counts over 200 recent students)")
    try:
        students = call("op.student", "search_read", [[]],
                        {"fields": ["partner_id"], "limit": 200, "order": "id desc"})
        student_ids = [s["id"] for s in students]
        partner_ids = [s["partner_id"][0] for s in students if s.get("partner_id")]
        print(f"  sample: {len(student_ids)} students, {len(partner_ids)} with a partner")
        checks = [
            ("op.student.fees.details", [["student_id", "in", student_ids]]),
            ("account.move (customer invoices)", [["partner_id", "in", partner_ids], ["type", "=", "out_invoice"]]),
            ("account.move (posted invoices)", [["partner_id", "in", partner_ids], ["type", "=", "out_invoice"],
                                                ["state", "=", "posted"]]),
            ("account.payment", [["partner_id", "in", partner_ids]]),
            ("sale.order", [["partner_id", "in", partner_ids]]),
            ("op.student.course", [["student_id", "in", student_ids]]),
            ("op.marksheet.line", [["student_id", "in", student_ids]]),
            ("op.attendance.line", [["student_id", "in", student_ids]]),
            ("op.student.grade", [["student_id", "in", student_ids]]),
            ("student.evaluation", [["student_id", "in", student_ids]]),
            ("account.move (with student_id)", [["student_id", "in", student_ids], ["type", "=", "out_invoice"]]),
        ]
        for label, domain in checks:
            model = label.split(" ")[0]
            try:
                print(f"  {label:34} {call(model, 'search_count', [domain])}")
            except Exception as exc:
                print(f"  {label:34} n/a ({short_error(exc)})")
    except Exception as exc:
        print("no access:", short_error(exc))

    section("Online payment providers (payment.acquirer: name / provider / state only)")
    try:
        for row in call("payment.acquirer", "search_read", [[]], {"fields": ["name", "provider", "state"]}):
            print(f"  {row['name']}: {row['provider']} / {row['state']}")
    except Exception as exc:
        print("no access:", short_error(exc))

    section("Fields (name: type -> relation)")
    for model in FIELDS_OF:
        if model not in existing:
            continue
        try:
            fields = call(model, "fields_get", [], {"attributes": ["type", "relation", "selection", "store"]})
        except Exception as exc:
            print(f"\n[{model}] no access ({short_error(exc)})")
            continue
        print(f"\n[{model}]")
        for name in sorted(fields):
            info = fields[name]
            if name.startswith(("message_", "activity_", "website_message")) or name in (
                    "__last_update", "create_uid", "write_uid", "display_name"):
                continue
            extra = f" -> {info['relation']}" if info.get("relation") else ""
            if info.get("type") == "selection" and isinstance(info.get("selection"), list):
                extra = " [" + ", ".join(str(v[0]) for v in info["selection"][:12]) + "]"
            stored = "" if info.get("store", True) else " (computed)"
            print(f"  {name}: {info.get('type')}{extra}{stored}")


MOODLE_WANTED = [
    "core_user_get_users", "core_enrol_get_users_courses", "gradereport_overview_get_course_grades",
    "gradereport_user_get_grade_items", "core_completion_get_course_completion_status",
    "core_calendar_get_action_events_by_timesort", "mod_attendance_get_sessions",
]


def moodle_post(wsfunction, params=None):
    """يرجع (HTTP code, JSON أو None). User-Agent صريح لأن Cloudflare بيرفض Python-urllib (error 1010)."""
    payload = {"wstoken": MOODLE_TOKEN, "wsfunction": wsfunction, "moodlewsrestformat": "json"}
    payload.update(params or {})
    req = urllib.request.Request(f"{MOODLE_URL}/webservice/rest/server.php",
                                 data=urllib.parse.urlencode(payload).encode(),
                                 headers={"User-Agent": "fajr-portal-inspect/1.0"})
    try:
        with urllib.request.urlopen(req, timeout=20) as resp:
            return resp.status, json.load(resp)
    except urllib.error.HTTPError as exc:
        body = exc.read(2000).decode("utf-8", "replace")
        cf = " (Cloudflare error 1010: User-Agent blocked)" if "1010" in body else ""
        return exc.code, {"exception": "http", "errorcode": f"HTTP {exc.code}{cf}"}


def inspect_moodle():
    section("Moodle")
    if not (MOODLE_URL and MOODLE_TOKEN):
        print("Moodle variables are incomplete - skipped")
        return
    try:
        _, info = moodle_post("core_webservice_get_site_info")
    except Exception as exc:
        print("request failed:", type(exc).__name__, str(getattr(exc, "reason", ""))[:120])
        return
    if isinstance(info, dict) and "exception" not in info:
        print("release:", info.get("release"))
        functions = sorted(f["name"] for f in info.get("functions", []))
        print(f"allowed functions ({len(functions)}):")
        for name in functions:
            print("  " + name)
        print("useful for the portal but NOT allowed:",
              ", ".join(w for w in MOODLE_WANTED if w not in functions) or "none")
        return
    print("core_webservice_get_site_info:", info.get("errorcode"))
    # من غير site_info مانقدرش نعرف القائمة، فنجرب كل دالة بمعاملات فاضية (userid=0 / إيميل وهمي)
    print("probing each function (accessexception = not added to the token's service):")
    probe = {"core_user_get_users": {"criteria[0][key]": "email",
                                     "criteria[0][value]": "nobody@example.invalid"}}
    for name in MOODLE_WANTED:
        _, result = moodle_post(name, probe.get(name, {"userid": 0, "courseid": 0}))
        if isinstance(result, dict) and "exception" in result:
            code = result.get("errorcode")
            state = "NOT allowed" if code == "accessexception" else f"allowed? ({code})"
        else:
            state = "allowed"
        print(f"  {name:46} {state}")


if __name__ == "__main__":
    inspect_odoo()
    inspect_moodle()
    print("\nDone. This output contains no student data; paste it back into the chat.")
