"""
اختبارات بوابة الطالب (/portal/me) والتوكن الموقّع - بمحاكاة كاملة لـ Moodle و Odoo.

التشغيل من مجلد المشروع:
    python -m unittest discover -s tests -v
"""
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
STUDENT = {"odoo_id": 7, "name": "Sara Ali", "code": "FM-2005-NCR-001634", "category": "Online Group"}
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
            "<?php function add_shortcode($a, $b) {}\n"
            f"require {snippet!r};\n"
            "echo fajr_portal_token($argv[1], $argv[2], 12, 120);\n"
        )
        with tempfile.TemporaryDirectory() as tmp:
            path = os.path.join(tmp, "sign.php")
            with open(path, "w", encoding="utf-8") as handle:
                handle.write(script)
            token = subprocess.run(
                ["php", path, SECRET, " Student@Example.com"], capture_output=True, text=True, check=True,
            ).stdout.strip()
        claims = P.verify_portal_token(SECRET, token)
        self.assertIsNotNone(claims, token)
        self.assertEqual((claims["e"], claims["u"]), (EMAIL, 12))


class PortalEndpointTests(WebhookTestCase):
    def setUp(self):
        super().setUp()
        self.moodle.users = [MOODLE_USER]
        self.moodle.overrides["core_enrol_get_users_courses"] = COURSES
        self.find_students = mock.Mock(return_value=[dict(STUDENT)])
        for patcher in (
            mock.patch.object(A, "PORTAL_SECRET", SECRET),
            mock.patch.object(A, "find_students_for_portal", self.find_students),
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
        self.assertEqual(data["student"], {"name": "Sara Ali", "code": "FM-2005-NCR-001634", "category": "Online Group"})
        self.assertEqual(data["courses"], [
            {"id": 20, "name": "Placement test", "progress": 33, "completed": False},
            {"id": 21, "name": "Level 1", "progress": None, "completed": True},
        ])
        self.assertEqual(data["unavailable"], [])
        self.find_students.assert_called_once_with(EMAIL)
        self.assertEqual(self.moodle.call("core_enrol_get_users_courses")["userid"], 41)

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
        self.assertEqual(data["courses"], [])
        self.assertNotIn("core_enrol_get_users_courses", self.moodle.functions())

    def test_unknown_email_is_not_linked(self):
        self.moodle.users = []
        self.find_students.return_value = []
        response = self.get()
        self.assertEqual(response.status_code, 404)
        self.assertEqual(response.get_json(), {"status": "not_linked"})

    def test_shared_email_shows_nothing(self):
        self.find_students.return_value = [dict(STUDENT), dict(STUDENT, odoo_id=8)]
        self.assertEqual(self.get().get_json(), {"status": "ambiguous"})
        self.find_students.return_value = [dict(STUDENT)]
        self.moodle.users = [MOODLE_USER, dict(MOODLE_USER, id=42)]
        response = self.get()
        self.assertEqual(response.status_code, 409)
        self.assertEqual(response.get_json(), {"status": "ambiguous"})

    def test_odoo_down_still_shows_courses(self):
        self.find_students.side_effect = OSError("timed out")
        data = self.get().get_json()
        self.assertEqual(data["status"], "ok")
        self.assertIsNone(data["student"])
        self.assertEqual(len(data["courses"]), 2)
        self.assertEqual(data["unavailable"], ["odoo"])

    def test_moodle_down_still_shows_the_profile(self):
        self.moodle.overrides["core_enrol_get_users_courses"] = FakeResponse(status_code=502, bad_json=True)
        data = self.get().get_json()
        self.assertEqual(data["status"], "ok")
        self.assertIsNone(data["courses"])
        self.assertEqual(data["unavailable"], ["moodle"])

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
             O.STUDENT_CODE_FIELD: "FM-1"},
            {"id": 9, "name": "Other", "email": "saraxali@example.com", "category_id": False, O.STUDENT_CODE_FIELD: False},
        ]
        result = O.find_students_for_portal(" sara_ali@example.com ")
        self.assertEqual(result, [{"odoo_id": 7, "name": "Sara", "code": "FM-1", "category": "Online Group"}])
        domain = self.models.execute_kw.call_args[0][5][0]
        self.assertEqual(domain, [["email", "=ilike", "sara\\_ali@example.com"]])

    def test_empty_email_does_not_query(self):
        self.assertEqual(O.find_students_for_portal("  "), [])
        self.models.execute_kw.assert_not_called()


if __name__ == "__main__":
    unittest.main()
