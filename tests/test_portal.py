"""
اختبارات بوابة الطالب (/portal/me) والتوكن الموقّع - بمحاكاة كاملة لـ Moodle و Odoo.

التشغيل من مجلد المشروع:
    python -m unittest discover -s tests -v
"""
import json
import os
import shutil
import subprocess
import sys
import tempfile
import time
import unittest
from unittest import mock

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from test_webhook import A, FakeResponse, WebhookTestCase  # noqa: E402  (بيضبط البيئة الوهمية)

import odoo_service as O  # noqa: E402
import portal_tokens as P  # noqa: E402

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SECRET = "portal-secret-0123456789abcdefghijklmnop"
EMAIL = "student@example.com"
STUDENT = {"odoo_id": 7, "partner_id": 70, "name": "Sara Ali", "code": "FM-2005-NCR-001634", "category": "Online Group",
           "gender": "female"}
ENROLLMENTS = [{"course": "Arabic Level 1", "batch": "G-101", "start_date": "2026-10-01", "end_date": "2026-12-01",
                "study_type": "group", "timing": "9:00 - 11:00"}]
INVOICES = [{"number": "INV/2026/0001", "refund": False, "date": "2026-10-01", "due_date": "2026-10-15",
             "total": 100.0, "due": 40.0, "payment_state": "not_paid", "currency": "USD"}]
RESULTS = [{"course": "Arabic Level 1", "date": "2026-11-28", "grade": 87.5, "result": "pass", "timing": "9:00 - 11:00",
            "next_course": True}]
FEES = [{"item": "Level 2", "amount": 100.0, "date": "2026-12-01", "due_date": "2026-12-15"}]
MOODLE_USER = {"id": 41, "email": EMAIL, "username": EMAIL}
COURSES = [
    {"id": 20, "fullname": "Placement test", "progress": 33.3333, "completed": False, "visible": 1},
    {"id": 21, "fullname": "Level 1", "progress": None, "completed": True, "visible": 1},
    {"id": 22, "fullname": "Hidden draft", "progress": 0, "completed": False, "visible": 0},
]


class PortalTokenTests(unittest.TestCase):
    def test_roundtrip_normalizes_the_email(self):
        token = P.create_portal_token(SECRET, "  Student@Example.COM ", 5)
        claims = P.verify_portal_token(SECRET, token)
        self.assertEqual(claims["e"], EMAIL)
        self.assertEqual(claims["u"], 5)

    def test_wrong_secret_expired_or_tampered_tokens_are_rejected(self):
        token = P.create_portal_token(SECRET, EMAIL, 5)
        self.assertIsNone(P.verify_portal_token("other-secret", token))
        self.assertIsNone(P.verify_portal_token("", token))
        self.assertIsNone(P.verify_portal_token(SECRET, P.create_portal_token(SECRET, EMAIL, 5, now=time.time() - 600)))
        body, signature = token.split(".")
        forged = P.create_portal_token(SECRET, "victim@example.com", 5).split(".")[0]
        self.assertIsNone(P.verify_portal_token(SECRET, f"{forged}.{signature}"))
        for garbage in ("", "abc", "a.b.c", None, "....", f"{body}."):
            self.assertIsNone(P.verify_portal_token(SECRET, garbage))

    def test_linked_codes_travel_in_the_signed_token(self):
        claims = P.verify_portal_token(SECRET, P.create_portal_token(SECRET, EMAIL, 5, linked=[" A-1 ", "A-1", "B-2"]))
        self.assertEqual(claims["l"], ["A-1", "B-2"])
        self.assertEqual(P.verify_portal_token(SECRET, P.create_portal_token(SECRET, EMAIL, 5))["l"], [])
        for bad in ("A-1", [5], [""], ["x"] * 21, ["y" * 81]):
            body = P._b64(json.dumps({"e": EMAIL, "u": 5, "x": int(time.time()) + 60, "n": "t", "l": bad}).encode())
            self.assertIsNone(P.verify_portal_token(SECRET, f"{body}.{P._sign(SECRET, body)}"), bad)

    def test_student_code_travels_in_the_signed_token(self):
        claims = P.verify_portal_token(SECRET, P.create_portal_token(SECRET, EMAIL, 5, code=" FM-1 "))
        self.assertEqual(claims["c"], "FM-1")
        self.assertNotIn("c", P.verify_portal_token(SECRET, P.create_portal_token(SECRET, EMAIL, 5)))
        # كود بنوع غلط أو طويل جدًا = التوكن كله مرفوض حتى لو التوقيع سليم
        for bad in (5, "", " ", "x" * 81):
            body = P._b64(json.dumps({"e": EMAIL, "u": 5, "x": int(time.time()) + 60, "n": "t", "c": bad}).encode())
            self.assertIsNone(P.verify_portal_token(SECRET, f"{body}.{P._sign(SECRET, body)}"), bad)

    def test_long_lived_tokens_are_rejected_even_when_signed(self):
        self.assertIsNone(P.verify_portal_token(SECRET, P.create_portal_token(SECRET, EMAIL, 5, ttl_seconds=3600)))
        self.assertIsNotNone(P.verify_portal_token(SECRET, P.create_portal_token(SECRET, EMAIL, 5, ttl_seconds=300)))

    def test_reset_tokens_are_not_portal_tokens(self):
        from reset_tokens import create_token
        self.assertIsNone(P.verify_portal_token(SECRET, create_token(SECRET, EMAIL, 60)))

    @unittest.skipUnless(shutil.which("php"), "php is not installed")
    def test_token_signed_by_the_wordpress_snippet_is_accepted(self):
        snippet = os.path.join(ROOT, "wordpress", "portal-snippet.php")
        script = (
            "<?php function add_shortcode($a, $b) {} function add_filter() {} function add_action() {}\n"
            f"require {snippet!r};\n"
            "echo fajr_portal_token($argv[1], $argv[2], 12, 120), \"\\n\", fajr_portal_token($argv[1], $argv[2], 12, 120, null, 'FM-2005-NCR-001634');\n"
        )
        with tempfile.TemporaryDirectory() as tmp:
            path = os.path.join(tmp, "sign.php")
            with open(path, "w", encoding="utf-8") as handle:
                handle.write(script)
            token, coded = subprocess.run(
                ["php", path, SECRET, " Student@Example.com"], capture_output=True, text=True, check=True,
            ).stdout.split()
        claims = P.verify_portal_token(SECRET, token)
        self.assertIsNotNone(claims, token)
        self.assertEqual((claims["e"], claims["u"]), (EMAIL, 12))
        self.assertNotIn("c", claims)
        self.assertEqual(P.verify_portal_token(SECRET, coded)["c"], "FM-2005-NCR-001634")


class PortalEndpointTests(WebhookTestCase):
    def setUp(self):
        super().setUp()
        self.moodle.users = [MOODLE_USER]
        self.moodle.overrides["core_enrol_get_users_courses"] = COURSES
        self.find_students = mock.Mock(return_value=[dict(STUDENT)])
        self.find_by_codes = mock.Mock(return_value=[])
        self.enrollments = mock.Mock(return_value=ENROLLMENTS)
        self.invoices = mock.Mock(return_value=INVOICES)
        self.fees = mock.Mock(return_value=FEES)
        self.results = mock.Mock(return_value=RESULTS)
        self.credit = mock.Mock(return_value=[{"currency": "EGP", "amount": 2000.0}])
        for patcher in (
            mock.patch.object(A.odoo_service, "get_student_credit", self.credit),
            mock.patch.object(A, "PORTAL_SECRET", SECRET),
            mock.patch.object(A, "find_students_for_portal", self.find_students),
            mock.patch.object(A, "find_students_by_codes", self.find_by_codes),
            mock.patch.object(A, "get_student_enrollments", self.enrollments),
            mock.patch.object(A, "get_student_invoices", self.invoices),
            mock.patch.object(A, "get_student_upcoming_fees", self.fees),
            mock.patch.object(A, "get_student_results", self.results),
        ):
            patcher.start()
            self.addCleanup(patcher.stop)

    def get(self, token=None, email=EMAIL, headers=None):
        if headers is None:
            headers = {"X-Portal-Token": token or P.create_portal_token(SECRET, email, 3)}
        return self.client.get("/portal/me", headers=headers)

    def test_returns_the_odoo_profile_and_visible_moodle_courses(self):
        response = self.get()
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.headers["Cache-Control"], "no-store")
        data = response.get_json()
        self.assertEqual(data["status"], "ok")
        self.assertEqual(data["student"], {"name": "Sara Ali", "code": "FM-2005-NCR-001634", "category": "Online Group",
                                           "gender": "female", "branch": data["student"]["branch"]})
        self.assertEqual(data["enrollments"], ENROLLMENTS)
        self.assertEqual(data["invoices"], INVOICES)
        self.assertEqual(data["upcoming_fees"], FEES)
        self.assertEqual(data["credit"], [{"currency": "EGP", "amount": 2000.0}])
        self.credit.assert_called_once_with(STUDENT["partner_id"])
        self.assertEqual(data["results"], RESULTS)
        self.results.assert_called_once_with(7)
        self.invoices.assert_called_once_with(7, 70)
        self.enrollments.assert_called_once_with(7)
        self.assertNotIn("odoo_id", data["student"])
        self.assertEqual(data["moodle_courses"], [
            {"id": 20, "name": "Placement test", "progress": 33, "completed": False},
            {"id": 21, "name": "Level 1", "progress": None, "completed": True},
        ])
        self.assertEqual(data["unavailable"], [])
        self.find_students.assert_called_once_with(EMAIL)
        self.assertEqual(self.moodle.call("core_enrol_get_users_courses")["userid"], 41)

    def test_siblings_on_one_email_are_all_listed_and_c_picks_one(self):
        brother = dict(STUDENT, odoo_id=8, partner_id=80, name="Omar Ali", code="FM-2007-NCR-001700", gender="male")
        self.find_students.return_value = [dict(STUDENT), brother]
        data = self.get().get_json()
        self.assertEqual(data["status"], "ok")
        self.assertEqual([s["code"] for s in data["students"]], ["FM-2005-NCR-001634", "FM-2007-NCR-001700"])
        self.assertEqual(data["student"]["code"], "FM-2005-NCR-001634")  # الأول افتراضيًا
        data = self.get(token=P.create_portal_token(SECRET, EMAIL, 3, code="FM-2007-NCR-001700")).get_json()
        self.assertEqual(data["student"]["name"], "Omar Ali")
        self.invoices.assert_called_with(8, 80)

    def test_linked_codes_add_children_on_other_emails(self):
        child = dict(STUDENT, odoo_id=9, partner_id=90, name="Laila", code="MA-2026-[BRO4] ONL-037526", email="kid@x.com")
        self.find_by_codes.return_value = [child]
        token = P.create_portal_token(SECRET, EMAIL, 3, code=child["code"], linked=[child["code"]])
        data = self.get(token=token).get_json()
        self.find_by_codes.assert_called_once_with([child["code"]])
        self.assertEqual(len(data["students"]), 2)
        self.assertEqual(data["student"]["name"], "Laila")
        self.assertEqual(self.moodle.call("core_user_get_users")["criteria[0][value]"], "kid@x.com")

    def test_a_requested_code_alone_gives_no_access(self):
        data = self.get(token=P.create_portal_token(SECRET, EMAIL, 3, code="VICTIM-CODE")).get_json()
        self.find_by_codes.assert_not_called()
        self.assertEqual(data["student"]["code"], "FM-2005-NCR-001634")
        self.assertNotIn("VICTIM-CODE", [s["code"] for s in data["students"]])

    def test_several_moodle_accounts_hide_only_the_courses(self):
        self.moodle.users = [MOODLE_USER, dict(MOODLE_USER, id=42)]
        response = self.get()
        self.assertEqual(response.status_code, 200)
        data = response.get_json()
        self.assertIsNone(data["moodle_courses"])
        self.assertEqual(data["unavailable"], [])
        self.assertEqual(data["invoices"], INVOICES)

    def test_moodle_account_is_chosen_by_idnumber_among_siblings(self):
        self.moodle.users = [dict(MOODLE_USER, idnumber="OTHER"), dict(MOODLE_USER, id=42, idnumber="FM-2005-NCR-001634")]
        data = self.get().get_json()
        self.assertEqual(len(data["moodle_courses"]), 2)
        self.assertEqual(self.moodle.call("core_enrol_get_users_courses")["userid"], 42)

    def test_the_student_comes_only_from_the_signed_token(self):
        response = self.client.get(
            "/portal/me?email=victim@example.com",
            headers={"X-Portal-Token": P.create_portal_token(SECRET, EMAIL, 3), "X-Student-Email": "victim@example.com"},
        )
        self.assertEqual(response.status_code, 200)
        self.find_students.assert_called_once_with(EMAIL)

    def test_missing_invalid_or_expired_token_is_forbidden_without_lookups(self):
        for headers in (
            {},
            {"X-Portal-Token": "nope"},
            {"X-Portal-Token": P.create_portal_token("wrong", EMAIL, 3)},
            {"X-Portal-Token": P.create_portal_token(SECRET, EMAIL, 3, now=time.time() - 600)},
            {"X-Portal-Token": P.create_portal_token(SECRET, "not-an-email", 3)},
        ):
            response = self.get(headers=headers)
            self.assertEqual(response.status_code, 403, headers)
        self.find_students.assert_not_called()
        self.assertEqual(self.moodle.calls, [])

    def test_portal_is_closed_without_a_secret(self):
        with mock.patch.object(A, "PORTAL_SECRET", ""):
            self.assertEqual(self.get().status_code, 503)

    def test_webhook_secret_does_not_open_the_portal(self):
        response = self.get(token=P.create_portal_token("s3cret", EMAIL, 3))
        self.assertEqual(response.status_code, 403)

    def test_onsite_student_with_odoo_record_only(self):
        self.moodle.users = []
        data = self.get().get_json()
        self.assertEqual(data["status"], "ok")
        self.assertEqual(data["moodle_courses"], [])
        self.assertNotIn("core_enrol_get_users_courses", self.moodle.functions())

    def test_unknown_email_is_not_linked(self):
        self.moodle.users = []
        self.find_students.return_value = []
        response = self.get()
        self.assertEqual(response.status_code, 404)
        self.assertEqual(response.get_json(), {"status": "not_linked"})

    def test_odoo_down_still_shows_courses(self):
        self.find_students.side_effect = OSError("timed out")
        data = self.get().get_json()
        self.assertEqual(data["status"], "ok")
        self.assertIsNone(data["student"])
        self.assertEqual(len(data["moodle_courses"]), 2)
        self.assertIsNone(data["invoices"])
        self.assertIsNone(data["results"])
        self.assertEqual(data["unavailable"], ["odoo"])

    def test_moodle_down_still_shows_the_profile(self):
        self.moodle.overrides["core_enrol_get_users_courses"] = FakeResponse(status_code=502, bad_json=True)
        data = self.get().get_json()
        self.assertEqual(data["status"], "ok")
        self.assertIsNone(data["moodle_courses"])
        self.assertEqual(data["invoices"], INVOICES)
        self.assertEqual(data["unavailable"], ["moodle"])

    def test_one_failing_odoo_section_does_not_hide_the_others(self):
        self.invoices.side_effect = OSError("timed out")
        data = self.get().get_json()
        self.assertEqual(data["status"], "ok")
        self.assertIsNone(data["invoices"])
        self.assertEqual(data["enrollments"], ENROLLMENTS)
        self.assertEqual(data["upcoming_fees"], FEES)
        self.assertEqual(data["unavailable"], ["odoo"])

    def test_failing_results_do_not_hide_the_rest(self):
        self.results.side_effect = OSError("timed out")
        data = self.get().get_json()
        self.assertEqual(data["status"], "ok")
        self.assertIsNone(data["results"])
        self.assertEqual(data["invoices"], INVOICES)
        self.assertEqual(data["unavailable"], ["odoo"])

    def test_moodle_only_student_gets_empty_odoo_sections(self):
        self.find_students.return_value = []
        data = self.get().get_json()
        self.assertEqual(data["status"], "ok")
        self.assertEqual(data["results"], [])
        self.results.assert_not_called()

    def test_profile_is_still_shown_when_moodle_and_an_odoo_section_fail(self):
        self.invoices.side_effect = OSError("timed out")
        self.moodle.overrides["core_user_get_users"] = A.requests.ConnectionError("down")
        response = self.get()
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.get_json()["unavailable"], ["odoo", "moodle"])

    def test_both_down_is_503(self):
        self.find_students.side_effect = OSError("timed out")
        self.moodle.overrides["core_user_get_users"] = A.requests.ConnectionError("down")
        self.assertEqual(self.get().status_code, 503)

    def test_no_email_or_token_in_logs(self):
        token = P.create_portal_token(SECRET, EMAIL, 3)
        with self.assertLogs("fajr", level="INFO") as logs:
            self.get(token=token)
        text = "\n".join(logs.output)
        self.assertNotIn(EMAIL, text)
        self.assertNotIn(token, text)


class OdooPortalLookupTests(unittest.TestCase):
    def setUp(self):
        self.models = mock.Mock()
        patcher = mock.patch.object(O, "_get_connection", return_value=(1, self.models))
        patcher.start()
        self.addCleanup(patcher.stop)

    def test_exact_case_insensitive_match_without_wildcards(self):
        self.models.execute_kw.return_value = [
            {"id": 7, "name": "Sara", "email": "Sara_Ali@Example.com", "category_id": [40, "Online Group"],
             "gender": "f", "branch": [248, "فجر الحي الثامن"], O.STUDENT_CODE_FIELD: "FM-1"},
            {"id": 9, "name": "Other", "email": "saraxali@example.com", "category_id": False, O.STUDENT_CODE_FIELD: False},
        ]
        result = O.find_students_for_portal(" sara_ali@example.com ")
        self.assertEqual(result, [{"odoo_id": 7, "partner_id": None, "name": "Sara", "code": "FM-1", "category": "Online Group",
                                   "email": "sara_ali@example.com", "gender": "female", "branch": "HAY8"}])
        domain = self.models.execute_kw.call_args[0][5][0]
        self.assertEqual(domain, [["email", "=ilike", "sara\\_ali@example.com"]])

    def test_invoices_cover_the_student_or_its_partner_and_only_posted_ones(self):
        self.models.execute_kw.return_value = [{
            "id": 3, "name": "INV/1", "type": "out_invoice", "invoice_date": "2026-10-01", "invoice_date_due": False,
            "amount_total": 100, "amount_residual": 40, "invoice_payment_state": "not_paid", "currency_id": [2, "USD"],
        }]
        result = O.get_student_invoices(7, 70)
        self.assertEqual(result, [{"number": "INV/1", "refund": False, "date": "2026-10-01", "due_date": None,
                                   "total": 100.0, "due": 40.0, "payment_state": "not_paid", "currency": "USD"}])
        args = self.models.execute_kw.call_args[0]
        self.assertEqual(args[3:5], ("account.move", "search_read"))
        self.assertEqual(args[5][0], [["type", "in", ["out_invoice", "out_refund"]], ["state", "=", "posted"],
                                      "|", ["company_id", "=", False], ["company_id", "in", [1, 2, 3, 8, 9]],
                                      "|", ["student_id", "=", 7], ["partner_id", "=", 70]])

    def test_exchange_rate_leftovers_show_as_paid(self):
        base = {"id": 3, "type": "out_invoice", "invoice_date": "2023-05-10", "invoice_date_due": False,
                "amount_total": 110, "invoice_payment_state": "not_paid", "currency_id": [2, "USD"]}
        self.models.execute_kw.return_value = [
            dict(base, name="FX", amount_residual=20.19, amount_residual_signed=0.0),     # متسددة بالجنيه، فرق سعر بالدولار
            dict(base, name="ROUND", amount_residual=0.01, amount_residual_signed=0.5),   # فرق تقريب
            dict(base, name="DUE", amount_residual=14.1, amount_residual_signed=714.9),   # متبقي فعلي
        ]
        rows = {row["number"]: (row["due"], row["payment_state"]) for row in O.get_student_invoices(7, 70)}
        self.assertEqual(rows, {"FX": (0.0, "paid"), "ROUND": (0.0, "paid"), "DUE": (14.1, "not_paid")})

    def test_branch_of_the_student_from_odoo_or_the_code(self):
        cases = {"[BR03] NCR": "NCR", "[BRO4] ONL": "ONL", "Dokki branch": "DOK", "[BR01] DOK": "DOK", "Maddi": "MAD",
                 "[BR02] MAD": "MAD", "فجر الحي الثامن": "HAY8", "Something else": None}
        for name, key in cases.items():
            self.assertEqual(O.branch_key([1, name]), key, name)
        self.assertIsNone(O.branch_key(False))
        self.assertEqual(O._code_branch("MA-2026-[BRO4] ONL-037519"), "ONL")
        self.assertEqual(O._code_branch("FM-2005-NCR-001634"), "NCR")
        self.models.execute_kw.return_value = [{"id": 7, "name": "S", "email": "s@x.com", "category_id": False,
                                                "branch": False, O.STUDENT_CODE_FIELD: "MA-2026-[BRO4] ONL-1"}]
        self.assertEqual(O.find_students_for_portal("s@x.com")[0]["branch"], "ONL")  # من الكود
        self.models.execute_kw.return_value = [{"id": 7, "name": "S", "email": "s@x.com", "category_id": False,
                                                "branch": [4, "[BRO4] ONL"], O.STUDENT_CODE_FIELD: "FM-2026-NCR-037699"}]
        self.assertEqual(O.find_students_for_portal("s@x.com")[0]["branch"], "NCR")  # الكود قبل فرع Odoo
        self.models.execute_kw.return_value = [{"id": 7, "name": "S", "email": "s@x.com", "category_id": False,
                                                "branch": [248, "فجر الحي الثامن"], O.STUDENT_CODE_FIELD: "X-1"}]
        self.assertEqual(O.find_students_for_portal("s@x.com")[0]["branch"], "HAY8")  # الكود مافيهوش فرع: من Odoo

    def test_only_the_real_companies_show_in_the_portal(self):
        self.assertEqual(O.PORTAL_COMPANY_IDS, [1, 2, 3, 8, 9])  # مدينة نصر، الدقي، المعادي، أونلاين، الحي الثامن
        self.models.execute_kw.side_effect = [[], []]
        O.get_student_enrollments(7)
        self.assertEqual(self.models.execute_kw.call_args_list[0][0][5][0],
                         [["student_id", "=", 7], "|", ["company_id", "=", False], ["company_id", "in", [1, 2, 3, 8, 9]]])
        self.assertEqual(O._company_ids(" 1, x,9 ,"), [1, 9])
        with mock.patch.object(O, "PORTAL_COMPANY_IDS", []):
            self.assertEqual(O._portal_companies(), [])

    def test_enrollments_join_the_batch(self):
        self.models.execute_kw.side_effect = [
            [{"id": 1, "course_id": [5, "Arabic Level 1"], "batch_id": [9, "G-101"]},
             {"id": 2, "course_id": [6, "Quran"], "batch_id": False}],
            [{"id": 9, "name": "G-101", "start_date": "2026-10-01", "end_date": False, "study_type": "group",
              "timing_id": [3, "9:00 - 11:00"], "classroom_id": [12, "Male 101"], "faculty_id": [4, "Ahmed"]}],
        ]
        self.assertEqual(O.get_student_enrollments(7), [
            {"course": "Arabic Level 1", "batch": "G-101", "start_date": "2026-10-01", "end_date": None,
             "study_type": "group", "timing": "9:00 - 11:00", "classroom": "Male 101", "teacher": "Ahmed"},
            {"course": "Quran", "batch": "", "start_date": None, "end_date": None, "study_type": None, "timing": "",
             "classroom": "", "teacher": ""},
        ])

    def test_credit_sums_unapplied_receivable_credits_per_currency(self):
        rows = [{"amount_residual": -2000.0, "amount_residual_currency": 0.0, "currency_id": False, "company_currency_id": [1, "EGP"]},
                {"amount_residual": -500.5, "amount_residual_currency": 0.0, "currency_id": False, "company_currency_id": [1, "EGP"]},
                {"amount_residual": -5400.0, "amount_residual_currency": -100.0, "currency_id": [2, "USD"], "company_currency_id": [1, "EGP"]}]
        models = mock.Mock()
        models.execute_kw.return_value = rows
        with mock.patch.object(O, "_get_connection", return_value=(1, models)):
            self.assertEqual(O.get_student_credit(90), [{"currency": "EGP", "amount": 2500.5}, {"currency": "USD", "amount": 100.0}])
            self.assertEqual(O.get_student_credit(None), [])
        domain = models.execute_kw.call_args[0][5][0]
        self.assertIn(["reconciled", "=", False], domain)
        self.assertIn(["parent_state", "=", "posted"], domain)

    def test_upcoming_fees_are_the_draft_fee_lines(self):
        self.models.execute_kw.return_value = [{"id": 1, "product_id": [4, "Level 2"], "amount": 100, "date": "2026-12-01",
                                                "due_date": False}]
        self.assertEqual(O.get_student_upcoming_fees(7),
                         [{"item": "Level 2", "amount": 100.0, "date": "2026-12-01", "due_date": None}])
        domain = self.models.execute_kw.call_args[0][5][0]
        self.assertEqual(domain, [["student_id", "=", 7], ["state", "=", "draft"]])

    def test_results_show_only_confirmed_or_unattached_grades(self):
        self.models.execute_kw.return_value = [
            {"id": 1, "course_id": [5, "Arabic Level 1"], "date": "2026-11-28", "grade": 87.456, "state": "pass",
             "timing_id": [3, "9:00 - 11:00"], "next_course": True},
            {"id": 2, "course_id": False, "date": False, "grade": False, "state": "weird", "timing_id": False,
             "next_course": False},
        ]
        self.assertEqual(O.get_student_results(7), [
            {"course": "Arabic Level 1", "date": "2026-11-28", "grade": 87.46, "result": "pass",
             "timing": "9:00 - 11:00", "next_course": True},
            {"course": "", "date": None, "grade": None, "result": None, "timing": "", "next_course": False},
        ])
        args = self.models.execute_kw.call_args[0]
        self.assertEqual(args[3:5], ("op.student.grade", "search_read"))
        self.assertEqual(args[5][0], [["student_id", "=", 7],
                                      "|", ["result_id", "=", False], ["result_id.state", "=", "confirmed"]])

    def test_lookup_by_student_code_is_exact(self):
        self.models.execute_kw.return_value = [
            {"id": 7, "name": "Sara", "email": False, "category_id": False, "partner_id": [70, "Sara"],
             O.STUDENT_CODE_FIELD: "FM-1"},
        ]
        result = O.find_students_for_portal("other@example.com", code=" FM-1 ")
        self.assertEqual([r["odoo_id"] for r in result], [7])
        self.assertEqual(self.models.execute_kw.call_args[0][5][0], [[O.STUDENT_CODE_FIELD, "=", "FM-1"]])

    def test_linked_codes_skip_codes_shared_by_two_students(self):
        row = {"id": 7, "name": "A", "email": "a@x.com", "category_id": False, "partner_id": [70, "A"], "gender": "f"}
        self.models.execute_kw.side_effect = [
            [dict(row, **{O.STUDENT_CODE_FIELD: "C-1"})],
            [dict(row, id=8, **{O.STUDENT_CODE_FIELD: "C-2"}), dict(row, id=9, **{O.STUDENT_CODE_FIELD: "C-2"})],
        ]
        self.assertEqual([s["odoo_id"] for s in O.find_students_by_codes(["C-1", "C-2", " "])], [7])

    def test_empty_email_does_not_query(self):
        self.assertEqual(O.find_students_for_portal("  "), [])
        self.models.execute_kw.assert_not_called()


if __name__ == "__main__":
    unittest.main()
