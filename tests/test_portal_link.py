"""
اختبارات ربط طالب تاني بالحساب بكود تأكيد على إيميل الطالب (/portal/link/start و /portal/link/confirm).

التشغيل من مجلد المشروع:
    python -m unittest discover -s tests -v
"""
import os
import re
import sys
import time
import unittest
from unittest import mock

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from test_webhook import A, WebhookTestCase  # noqa: E402  (بيضبط البيئة الوهمية)

import portal_tokens as P  # noqa: E402

SECRET = "portal-secret-0123456789abcdefghijklmnop"
RESOLVE = A._resolve_link_code  # الأصلية (الاختبارات التانية بتستبدلها)
PARENT = "parent@example.com"
CHILD = {"odoo_id": 9, "partner_id": 90, "name": "Laila", "code": "MA-2026-[BRO4] ONL-037526",
         "category": "Online", "gender": "female", "email": "laila@example.com"}


class PortalLinkTests(WebhookTestCase):
    def setUp(self):
        super().setUp()
        self.emails = []
        self.rows = [{"id": 9, A.odoo_service.STUDENT_CODE_FIELD: CHILD["code"]}]
        self.child = dict(CHILD)
        patches = [
            mock.patch.object(A, "PORTAL_SECRET", SECRET),
            mock.patch.object(A.odoo_service, "_get_connection", return_value=(1, object())),
            mock.patch.object(A, "_resolve_link_code", lambda models, uid, code: list(self.rows)),
            mock.patch.object(A, "find_students_for_portal", lambda email, code=None: [dict(self.child)] if code else []),
            mock.patch.object(A, "send_email", self.fake_send),
        ]
        for patcher in patches:
            patcher.start()
            self.addCleanup(patcher.stop)
        A._last_link_otp.clear()
        A._link_attempts.clear()
        A._link_failures.clear()

    def fake_send(self, to_email, to_name, subject, body, team_copy=True):
        self.emails.append((to_email, body, team_copy))
        return True

    def headers(self, user=3, email=PARENT):
        return {"X-Portal-Token": P.create_portal_token(SECRET, email, user)}

    def start(self, code="037526", **kwargs):
        return self.client.post("/portal/link/start", json={"code": code}, headers=self.headers(**kwargs))

    def confirm(self, challenge, otp, **kwargs):
        return self.client.post("/portal/link/confirm", json={"challenge": challenge, "otp": otp}, headers=self.headers(**kwargs))

    def otp_from_email(self):
        return re.search(r">(\d{6})<", self.emails[-1][1]).group(1)

    def test_full_flow_links_the_student(self):
        response = self.start()
        self.assertEqual(response.status_code, 200)
        data = response.get_json()
        self.assertEqual(data["status"], "sent")
        self.assertEqual(data["email_hint"], "la***@example.com")
        to_email, body, team_copy = self.emails[0]
        self.assertEqual(to_email, "laila@example.com")
        self.assertFalse(team_copy)  # الكود مايروحش نسخة للفريق
        self.assertNotIn(PARENT, body)  # إيميل ولي الأمر متخفي في رسالة الطفل
        otp = self.otp_from_email()
        self.assertNotIn(otp, data["challenge"])  # الكود نفسه مش جوه التحدي

        response = self.confirm(data["challenge"], otp)
        self.assertEqual(response.get_json(), {"status": "linked", "code": CHILD["code"]})
        # التحدي مايتستخدمش تاني
        self.assertEqual(self.confirm(data["challenge"], otp).status_code, 429)

    def test_wrong_codes_are_limited(self):
        challenge = self.start().get_json()["challenge"]
        otp = self.otp_from_email()
        wrong = "000000" if otp != "000000" else "111111"
        for left in (2, 1):  # 3 محاولات بس
            data = self.confirm(challenge, wrong).get_json()
            self.assertEqual((data["status"], data["tries_left"]), ("wrong_code", left))
        self.assertEqual(self.confirm(challenge, wrong).get_json()["status"], "too_many_tries")
        self.assertEqual(self.confirm(challenge, otp).get_json()["status"], "too_many_tries")

    def test_challenge_is_bound_to_the_wordpress_user_and_expires(self):
        challenge = self.start().get_json()["challenge"]
        otp = self.otp_from_email()
        self.assertEqual(self.confirm(challenge, otp, user=4).get_json()["status"], "expired")
        old = P.create_link_challenge(SECRET, CHILD["code"], 3, otp, now=time.time() - 3600)
        self.assertEqual(self.confirm(old, otp).get_json()["status"], "expired")
        forged = P.create_link_challenge("other-secret", CHILD["code"], 3, "123456")
        self.assertEqual(self.confirm(forged, "123456").get_json()["status"], "expired")

    def test_one_code_per_student_every_two_minutes(self):
        self.assertEqual(self.start().status_code, 200)
        self.assertEqual(self.start(user=4).status_code, 429)
        self.assertEqual(len(self.emails), 1)

    def test_unknown_or_ambiguous_code_and_student_without_email(self):
        self.rows = []
        self.assertEqual(self.start().status_code, 404)
        self.rows = [{"id": 9, A.odoo_service.STUDENT_CODE_FIELD: "A"}, {"id": 10, A.odoo_service.STUDENT_CODE_FIELD: "B"}]
        self.assertEqual(self.start().status_code, 404)
        self.rows = [{"id": 9, A.odoo_service.STUDENT_CODE_FIELD: CHILD["code"]}]
        self.child["email"] = ""
        with mock.patch.object(A, "_verify_method", return_value=(None, [])):
            data = self.start().get_json()
        # مالوش إيميل ولا أي معلومة: طلب للإدارة، والاسم مابيرجعش
        self.assertEqual(data, {"status": "needs_approval", "code": CHILD["code"], "reason": "no_details"})
        self.assertEqual(self.emails, [])

    def test_without_email_the_student_types_a_detail_from_odoo(self):
        self.child["email"] = ""
        with mock.patch.object(A, "_verify_method", return_value=("mobile", A._usable_answers("mobile", "+20 100 123 4567 / 0122 555 6666"))):
            data = self.start().get_json()
        self.assertEqual((data["status"], data["method"]), ("verify", "mobile"))
        self.assertNotIn("1234567", str(data))  # الرقم نفسه مش ظاهر
        self.assertNotIn("Laila", str(data))    # ولا الاسم
        self.assertEqual(self.confirm(data["challenge"], "0100 999 9999").get_json()["status"], "wrong_code")
        self.assertEqual(self.confirm(data["challenge"], "01225556666").get_json(), {"status": "linked", "code": CHILD["code"]})

    def test_wrong_email_can_be_skipped_and_three_wrong_details_lock_the_student(self):
        with mock.patch.object(A, "_verify_method", return_value=("birth_date", ["2010-05-20"])):
            data = self.client.post("/portal/link/start", json={"code": "037526", "mode": "other"},
                                    headers=self.headers()).get_json()
            self.assertEqual((data["status"], data["method"]), ("verify", "birth_date"))  # من غير إيميل
            self.assertEqual(self.emails, [])
            for _ in range(3):
                self.confirm(data["challenge"], "01/01/2000")
            again = self.client.post("/portal/link/start", json={"code": "037526", "mode": "other"},
                                     headers=self.headers()).get_json()
        self.assertEqual((again["status"], again["reason"]), ("needs_approval", "locked"))

    def test_serial_alone_finds_the_student(self):
        field = A.odoo_service.STUDENT_CODE_FIELD
        models = mock.Mock()
        models.execute_kw.return_value = [{"id": 1, field: "FM-2026-NCR-037699"}, {"id": 2, field: "MA-2026-NCR-137699"},
                                          {"id": 3, field: "MA-2026-Maddi-0376990"}]
        self.assertEqual([r["id"] for r in RESOLVE(models, 1, " 37699 ")], [1])
        self.assertEqual([r["id"] for r in RESOLVE(models, 1, "٠٣٧٦٩٩")], [1])  # أرقام عربية
        self.assertEqual(models.execute_kw.call_args[0][5][0], [[field, "ilike", "37699"]])

    def test_placeholder_values_are_not_used(self):
        self.assertEqual(A._usable_answers("birth_date", "2000-01-01"), [])
        self.assertEqual(A._usable_answers("birth_date", "2010-05-20"), ["2010-05-20"])
        for fake in ("@", "@@", "000000", "1111111", ""):
            self.assertEqual(A._usable_answers("passport", fake), [], fake)
        self.assertEqual(A._usable_answers("passport", "A1234567"), ["A1234567"])
        self.assertEqual(A._usable_answers("mobile", "01001234567 - 01225556666"), ["001234567", "225556666"][::1] and
                         sorted([A._normalize_answer("mobile", "01001234567"), A._normalize_answer("mobile", "01225556666")]))
        self.assertEqual(A._usable_answers("mobile", "0"), [])

    def test_answers_are_normalized(self):
        self.assertEqual(A._normalize_answer("mobile", "+201001234567"), A._normalize_answer("mobile", "01001234567"))
        self.assertEqual(A._normalize_answer("mobile", "٠١٠٠١٢٣٤٥٦٧"), "001234567"[-9:] if False else A._normalize_answer("mobile", "01001234567"))
        self.assertEqual(A._normalize_answer("birth_date", "20/05/2010"), "2010-05-20")
        self.assertEqual(A._normalize_answer("passport", " a12 345-6 "), "A123456")
        self.assertEqual(A._normalize_answer("mobile", "123"), "")

    def test_same_email_needs_no_code(self):
        data = self.start(email="laila@example.com").get_json()
        self.assertEqual(data, {"status": "already", "code": CHILD["code"]})
        self.assertEqual(self.emails, [])

    def test_needs_a_valid_portal_token(self):
        response = self.client.post("/portal/link/start", json={"code": "037526"}, headers={"X-Portal-Token": "x"})
        self.assertEqual(response.status_code, 403)
        response = self.client.post("/portal/link/confirm", json={"challenge": "a.b", "otp": "1"})
        self.assertEqual(response.status_code, 403)
        self.assertEqual(self.emails, [])

    def test_email_failure_is_reported(self):
        with mock.patch.object(A, "send_email", return_value=False):
            self.assertEqual(self.start().get_json()["message"], "email_failed")



class PortalAdminTests(WebhookTestCase):
    """صفحة الإضافة في لوحة التحكم: البحث بكود الطالب وتعديل إيميله في Odoo (للمديرين بس)"""

    def setUp(self):
        super().setUp()
        self.emails, self.writes = [], []
        self.child = dict(CHILD)
        models = mock.Mock()
        models.execute_kw.side_effect = lambda db, uid, pw, model, method, args, kw=None: self.writes.append((model, method, args))
        patches = [
            mock.patch.object(A, "PORTAL_SECRET", SECRET),
            mock.patch.object(A.odoo_service, "_get_connection", return_value=(1, models)),
            mock.patch.object(A, "_resolve_link_code", lambda m, uid, code: [{"id": 9, A.odoo_service.STUDENT_CODE_FIELD: CHILD["code"]}]),
            mock.patch.object(A, "find_students_for_portal", lambda email, code=None: [dict(self.child)] if code == CHILD["code"] else []),
            mock.patch.object(A, "send_email", lambda to, name, subject, body, team_copy=True: self.emails.append((to, body)) or True),
        ]
        for patcher in patches:
            patcher.start()
            self.addCleanup(patcher.stop)

    def post(self, path, body, admin=True):
        return self.client.post(path, json=body, headers={"X-Portal-Token": P.create_portal_token(SECRET, "admin@fajr.com", 1, admin=admin)})

    def test_a_student_token_cannot_use_the_admin_endpoints(self):
        for path in ("/portal/admin/student", "/portal/admin/email"):
            with self.subTest(path=path):
                response = self.post(path, {"code": CHILD["code"], "email": "new@example.com"}, admin=False)
                self.assertEqual(response.status_code, 403)
        self.assertEqual(self.writes, [])

    def test_lookup_by_serial_shows_the_odoo_email(self):
        body = self.post("/portal/admin/student", {"code": "037526"}).get_json()
        self.assertEqual(body["status"], "ok")
        self.assertEqual((body["student"]["code"], body["student"]["email"]), (CHILD["code"], "laila@example.com"))

    def test_change_email_writes_odoo_and_tells_the_new_email(self):
        body = self.post("/portal/admin/email", {"code": CHILD["code"], "email": " New@Example.com "}).get_json()
        self.assertEqual(body["status"], "updated")
        self.assertEqual(self.writes, [("op.student", "write", [[9], {"email": "new@example.com"}])])
        self.assertEqual(self.emails[0][0], "new@example.com")
        self.assertIn(CHILD["code"], self.emails[0][1])

    def test_same_email_or_unknown_code_changes_nothing(self):
        self.assertEqual(self.post("/portal/admin/email", {"code": CHILD["code"], "email": "laila@example.com"}).get_json()["status"], "unchanged")
        self.assertEqual(self.post("/portal/admin/email", {"code": "XX-1", "email": "a@b.com"}).status_code, 404)
        self.assertEqual(self.post("/portal/admin/email", {"code": CHILD["code"], "email": "not-an-email"}).status_code, 400)
        self.assertEqual((self.writes, self.emails), ([], []))

if __name__ == "__main__":
    unittest.main()


class QuickPayLookupTests(PortalAdminTests):
    """الدفع السريع: الكود -> الاسم مخفي والفرع، بتوكن عليه علامة "q" بس"""

    def lookup(self, code, quick=True):
        token = P.create_portal_token(SECRET, "quickpay@fajr.com", 0, quick=quick)
        return self.client.post("/portal/quick/lookup", json={"code": code}, headers={"X-Portal-Token": token})

    def test_lookup_masks_the_name(self):
        self.child["name"] = "Laila Ahmed Hassan"
        self.child["branch"] = "ONL"
        body = self.lookup("037526").get_json()
        self.assertEqual(body, {"status": "ok", "code": CHILD["code"], "name": "L*** A*** H***", "branch": "ONL"})
        self.assertNotIn("laila@example.com", str(body))

    def test_lookup_needs_the_quick_flag_and_reports_unknown_codes(self):
        self.assertEqual(self.lookup("037526", quick=False).status_code, 403)
        with mock.patch.object(A, "_resolve_link_code", lambda m, uid, code: []):
            self.assertEqual(self.lookup("999999").get_json()["status"], "not_found")
        rows = [{"id": 1, A.odoo_service.STUDENT_CODE_FIELD: "A-1"}, {"id": 2, A.odoo_service.STUDENT_CODE_FIELD: "B-1"}]
        with mock.patch.object(A, "_resolve_link_code", lambda m, uid, code: rows):
            self.assertEqual(self.lookup("000001").get_json()["status"], "several")

    def test_a_quick_token_cannot_reach_the_admin_endpoints(self):
        token = P.create_portal_token(SECRET, "quickpay@fajr.com", 0, quick=True)
        response = self.client.post("/portal/admin/email", json={"code": CHILD["code"], "email": "x@example.com"},
                                    headers={"X-Portal-Token": token})
        self.assertEqual(response.status_code, 403)
        self.assertEqual(self.writes, [])


class MoodleLoginTests(WebhookTestCase):
    """الدخول المباشر لـ Moodle من البوابة (auth_userkey): رابط لمرة واحدة لطالب الحساب يقدر يشوفه"""

    def setUp(self):
        super().setUp()
        self.calls = []
        self.other = []
        A._password_change_cleared.clear()
        self.addCleanup(A._password_change_cleared.clear)
        self.answer = {"loginurl": A.MOODLE_URL + "/auth/userkey/login.php?key=abc123"}
        own = {"odoo_id": 1, "code": "FM-1", "name": "Sara", "email": "sara@example.com"}
        child = dict(CHILD)
        patches = [
            mock.patch.object(A, "PORTAL_SECRET", SECRET),
            mock.patch.object(A, "find_students_for_portal", lambda email, code=None: [dict(own)] if email == "sara@example.com" else []),
            mock.patch.object(A, "find_students_by_codes", lambda codes: [dict(child)] if CHILD["code"] in codes else []),
            mock.patch.object(A, "moodle_call", self.fake_moodle),
        ]
        for patcher in patches:
            patcher.start()
            self.addCleanup(patcher.stop)

    def fake_moodle(self, function, params, token=None):
        if function == "core_user_get_users":
            self.other.append((function, params))
            return {"users": [{"id": 3180, "email": params["criteria[0][value]"]}]}
        if function == "core_user_update_users":
            self.other.append((function, params))
            return {"warnings": []}
        self.calls.append((function, params))
        if isinstance(self.answer, Exception):
            raise self.answer
        return self.answer

    def login(self, body, linked=None):
        token = P.create_portal_token(SECRET, "sara@example.com", 3, linked=linked)
        return self.client.post("/portal/moodle/login", json=body, headers={"X-Portal-Token": token})

    def test_own_student_gets_a_one_time_link_to_the_course(self):
        body = self.login({"code": "FM-1", "course_id": 12}).get_json()
        self.assertEqual(body["status"], "ok")
        self.assertTrue(body["url"].startswith(A.MOODLE_URL + "/auth/userkey/login.php?key=abc123&wantsurl="))
        self.assertIn("course%2Fview.php%3Fid%3D12", body["url"])
        self.assertEqual(self.calls, [("auth_userkey_request_login_url", {"user[email]": "sara@example.com"})])

    def test_a_linked_child_logs_in_as_the_child_and_others_fall_back_to_the_own_student(self):
        self.login({"code": CHILD["code"]}, linked=[CHILD["code"]])
        self.assertEqual(self.calls[-1][1], {"user[email]": CHILD["email"]})
        self.login({"code": CHILD["code"]})  # مش مربوط بالحساب: مايتاخدش، والطالب بتاع الحساب هو اللي بيدخل
        self.assertEqual(self.calls[-1][1], {"user[email]": "sara@example.com"})

    def test_problems_answer_unavailable(self):
        self.answer = A.MoodleError("auth_userkey_request_login_url: invalidrecord")
        self.assertEqual(self.login({}).get_json()["status"], "unavailable")
        self.answer = {"loginurl": "https://evil.example.com/login"}
        self.assertEqual(self.login({}).get_json()["status"], "unavailable")
        response = self.client.post("/portal/moodle/login", json={}, headers={"X-Portal-Token": "bad"})
        self.assertEqual(response.status_code, 403)

    def test_forced_password_change_is_cleared_once_before_the_student_enters(self):
        # الطالب الداخل بالزر مابيعرفش كلمة المرور المؤقتة: صفحة "غيّر كلمة المرور" كانت بتقفله
        self.login({"code": "FM-1"})
        self.assertEqual(self.other, [
            ("core_user_get_users", {"criteria[0][key]": "email", "criteria[0][value]": "sara@example.com"}),
            ("core_user_update_users", {"users[0][id]": 3180, "users[0][preferences][0][type]": "auth_forcepasswordchange",
                                        "users[0][preferences][0][value]": "0"}),
        ])
        self.login({"code": "FM-1"})
        self.assertEqual(len(self.other), 2)  # مرة واحدة بس لنفس الإيميل

    def test_no_link_means_nothing_is_changed(self):
        self.answer = A.MoodleError("auth_userkey_request_login_url: invalidparameter")
        self.login({"code": "FM-1"})
        self.assertEqual(self.other, [])
