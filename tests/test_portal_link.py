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
            mock.patch.object(A.payments_service, "_find_students_by_code", lambda models, uid, code: list(self.rows)),
            mock.patch.object(A, "find_students_for_portal", lambda email, code=None: [dict(self.child)] if code else []),
            mock.patch.object(A, "send_email", self.fake_send),
        ]
        for patcher in patches:
            patcher.start()
            self.addCleanup(patcher.stop)
        A._last_link_otp.clear()
        A._link_attempts.clear()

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
        for left in range(4, -1, -1):
            data = self.confirm(challenge, wrong).get_json()
            self.assertEqual((data["status"], data["tries_left"]), ("wrong_code", left))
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
        self.assertEqual(self.start().get_json()["status"], "no_email")
        self.assertEqual(self.emails, [])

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


if __name__ == "__main__":
    unittest.main()
