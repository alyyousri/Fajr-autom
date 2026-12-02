"""
اختبارات سنيبتات ووردبريس (PHP) الخاصة بحسابات الطلاب وكود الطالب، بدوال ووردبريس وهمية:
- wpcode-snippet.php: إنشاء حساب ووردبريس بعد فورم التسجيل وحفظ الكود للطالب الجديد بس.
- portal-snippet.php: حفظ الكود اللي الخدمة رجّعته أول ما الطالب يفتح البوابة.

التشغيل من مجلد المشروع:
    python -m unittest discover -s tests -v
"""
import json
import os
import shutil
import subprocess
import tempfile
import unittest

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))

# دوال ووردبريس الوهمية: المستخدمين والـ meta في $GLOBALS، وكل إيميل/إنشاء بيتسجل
STUBS = r"""<?php
$GLOBALS['users'] = array(); $GLOBALS['meta'] = array(); $GLOBALS['mails'] = array(); $GLOBALS['remote'] = null;
function add_action() {} function add_shortcode() {} function add_filter() {}
function is_user_logged_in() { return !empty($GLOBALS['logged_in']); }
function get_current_user_id() { return empty($GLOBALS['logged_in']) ? 0 : 7; }
function sanitize_email($v) { return strtolower(trim($v)); }
function is_email($v) { return (bool) filter_var($v, FILTER_VALIDATE_EMAIL); }
function sanitize_text_field($v) { return trim(strip_tags((string) $v)); }
function sanitize_user($v, $strict = false) { return preg_replace('/[^a-z0-9@._-]/i', '', $v); }
function get_user_by($field, $value) {
    foreach ($GLOBALS['users'] as $u) { if ($u->user_email === $value) return $u; }
    return false;
}
function username_exists($login) {
    foreach ($GLOBALS['users'] as $u) { if ($u->user_login === $login) return $u->ID; }
    return false;
}
function wp_generate_password() { return 'x'; }
function get_option($k, $d = false) { return $d; }
function wp_insert_user($data) {
    $u = (object) array('ID' => 100 + count($GLOBALS['users']), 'user_email' => $data['user_email'],
                        'user_login' => $data['user_login'], 'role' => $data['role']);
    $GLOBALS['users'][] = $u; return $u->ID;
}
function is_wp_error($v) { return false; }
function wp_new_user_notification($id) { $GLOBALS['mails'][] = $id; }
function get_user_meta($id, $key, $single) { return isset($GLOBALS['meta'][$id][$key]) ? $GLOBALS['meta'][$id][$key] : ''; }
function update_user_meta($id, $key, $value) { $GLOBALS['meta'][$id][$key] = $value; }
function wp_remote_get($url, $args) { $GLOBALS['sent_headers'] = $args['headers']; return $GLOBALS['remote']; }
function wp_remote_retrieve_response_code($r) { return $r['code']; }
function wp_remote_retrieve_body($r) { return $r['body']; }
"""


@unittest.skipUnless(shutil.which("php"), "php is not installed")
class WordPressAccountTests(unittest.TestCase):
    def run_php(self, body):
        with tempfile.TemporaryDirectory() as tmp:
            path = os.path.join(tmp, "case.php")
            with open(path, "w", encoding="utf-8") as handle:
                handle.write(STUBS + body + "\necho json_encode(array('users' => $GLOBALS['users'], "
                             "'meta' => $GLOBALS['meta'], 'mails' => $GLOBALS['mails']));\n")
            result = subprocess.run(["php", path], capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        return json.loads(result.stdout.strip().splitlines()[-1])

    def registration(self, odoo, existing_user=False, form_id=5):
        snippet = os.path.join(ROOT, "wordpress", "wpcode-snippet.php")
        setup = ""
        if existing_user:
            setup = ("$GLOBALS['users'][] = (object) array('ID' => 7, 'user_email' => 'sara@example.com', "
                     "'user_login' => 'sara', 'role' => 'subscriber');\n")
        return self.run_php(
            f"require {snippet!r};\n{setup}"
            f"$GLOBALS['fajr_registration_results'][55] = json_decode({json.dumps(json.dumps({'odoo': odoo}))}, true);\n"
            f"fajr_create_wp_account(55, array('email' => 'Sara@Example.com', 'first_name' => 'Sara', "
            f"'last_name' => 'Ali'), (object) array('id' => {form_id}));\n"
        )

    def test_new_student_gets_an_account_a_password_link_and_the_code(self):
        out = self.registration({"success": True, "already_existed": False, "student_code": "FM-2026-ONL-000001"})
        self.assertEqual(len(out["users"]), 1)
        user = out["users"][0]
        self.assertEqual(user["user_email"], "sara@example.com")
        self.assertEqual(out["mails"], [user["ID"]])  # رابط تعيين كلمة المرور
        self.assertEqual(out["meta"][str(user["ID"])]["fajr_student_code"], "FM-2026-ONL-000001")

    def test_student_already_in_odoo_is_linked_later_by_the_portal(self):
        out = self.registration({"success": True, "already_existed": True, "student_code": "FM-2005-NCR-001634"})
        self.assertEqual(len(out["users"]), 1)
        self.assertEqual(out["meta"], [])

    def test_onsite_or_failed_odoo_still_creates_the_account_without_a_code(self):
        for odoo in ({}, {"success": False, "student_code": ""}):
            out = self.registration(odoo)
            self.assertEqual(len(out["users"]), 1)
            self.assertEqual(out["meta"], [])

    def test_existing_wordpress_account_gets_no_new_account_or_email(self):
        out = self.registration({"success": True, "already_existed": False, "student_code": "FM-2026-ONL-000001"},
                                existing_user=True)
        self.assertEqual(len(out["users"]), 1)
        self.assertEqual(out["mails"], [])
        self.assertEqual(out["meta"]["7"]["fajr_student_code"], "FM-2026-ONL-000001")

    def test_other_forms_are_ignored(self):
        out = self.registration({"success": True, "already_existed": False, "student_code": "X-1"}, form_id=8)
        self.assertEqual(out["users"], [])

    def portal_fetch(self, response, saved_code=""):
        snippet = os.path.join(ROOT, "wordpress", "portal-snippet.php")
        save = f"$GLOBALS['meta'][7]['fajr_student_code'] = {json.dumps(saved_code)};\n" if saved_code else ""
        return self.run_php(
            "class WP_User { public $ID = 7; public $user_email = 'sara@example.com'; }\n"
            "define('FAJR_PORTAL_SECRET', 'portal-secret-0123456789abcdefghijklmnop');\n"
            f"require {snippet!r};\n{save}"
            f"$GLOBALS['remote'] = array('code' => {response[0]}, 'body' => {json.dumps(json.dumps(response[1]))});\n"
            "fajr_portal_fetch(new WP_User());\n"
        )

    def test_portal_saves_the_code_found_by_email(self):
        out = self.portal_fetch((200, {"status": "ok", "student": {"code": "FM-2005-NCR-001634"}}))
        self.assertEqual(out["meta"]["7"]["fajr_student_code"], "FM-2005-NCR-001634")

    def test_portal_saves_nothing_when_not_linked_or_ambiguous(self):
        for response in ((404, {"status": "not_linked"}), (409, {"status": "ambiguous"}),
                         (200, {"status": "ok", "student": None})):
            self.assertEqual(self.portal_fetch(response)["meta"], [], response)

    def test_portal_keeps_the_saved_code(self):
        out = self.portal_fetch((200, {"status": "ok", "student": {"code": "FM-1"}}), saved_code="FM-1")
        self.assertEqual(out["meta"]["7"]["fajr_student_code"], "FM-1")

    def fluent_forms(self, logged_in, saved_code):
        snippet = os.path.join(ROOT, "wordpress", "portal-snippet.php")
        setup = f"$GLOBALS['logged_in'] = {'true' if logged_in else 'false'};\n"
        if saved_code:
            setup += f"$GLOBALS['meta'][7]['fajr_student_code'] = {json.dumps(saved_code)};\n"
        out = self.run_php(
            f"require {snippet!r};\n{setup}"
            "$GLOBALS['meta']['smartcode'] = $fajr_ff_value('', null);\n"
            "$GLOBALS['meta']['submitted'] = $fajr_ff_enforce(array('student_code' => 'SOMEONE-ELSE', 'name' => 'x'), 5, array());\n"
            "$GLOBALS['meta']['editor'] = $fajr_ff_smartcodes(array(array('shortcodes' => array())));\n"
            "$GLOBALS['meta']['field'] = $fajr_ff_render(array('attributes' => array('name' => 'student_code', 'value' => '',"
            " 'readonly' => 'readonly')), null);\n"
            "$GLOBALS['meta']['other'] = $fajr_ff_render(array('attributes' => array('name' => 'email', 'value' => 'a')), null);\n"
        )
        return out["meta"]

    def test_fluent_forms_fill_and_enforce_the_saved_code(self):
        meta = self.fluent_forms(True, "FM-2005-NCR-001634")
        self.assertEqual(meta["smartcode"], "FM-2005-NCR-001634")
        self.assertEqual(meta["submitted"], {"student_code": "FM-2005-NCR-001634", "name": "x"})
        self.assertIn("{fajr_student_code}", meta["editor"][0]["shortcodes"])
        self.assertEqual(meta["field"]["attributes"], {"name": "student_code", "value": "FM-2005-NCR-001634",
                                                       "readonly": "readonly"})
        self.assertEqual(meta["other"]["attributes"], {"name": "email", "value": "a"})

    def test_fluent_forms_leave_the_typed_code_without_a_saved_one(self):
        for logged_in in (False, True):
            meta = self.fluent_forms(logged_in, "")
            self.assertEqual(meta["smartcode"], "")
            self.assertEqual(meta["submitted"]["student_code"], "SOMEONE-ELSE")
            # فاضية وقابلة للكتابة حتى لو اتعلّمت Read only في المحرر بالغلط
            self.assertEqual(meta["field"]["attributes"], {"name": "student_code", "value": ""})

    def test_dashboard_escapes_data_and_picks_the_avatar_by_gender(self):
        snippet = os.path.join(ROOT, "wordpress", "portal-snippet.php")
        out = self.run_php(
            "function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }\n"
            "function esc_attr($s) { return esc_html($s); } function esc_url($s) { return esc_html($s); }\n"
            "class WP_User { public $ID = 7; public $display_name = 'x'; }\n"
            "function wp_get_current_user() { return new WP_User(); }\n"
            f"require {snippet!r};\n"
            "$d = array('status' => 'ok', 'student' => array('name' => '<script>x</script>', 'code' => 'C-1', 'gender' => 'female'),"
            " 'results' => array(array('course' => 'L1', 'grade' => 90, 'result' => 'pass')), 'invoices' => array());\n"
            "$GLOBALS['meta']['html'] = fajr_portal_dashboard($d);\n"
            "$d['student']['gender'] = 'male'; $GLOBALS['meta']['male'] = fajr_portal_dashboard($d);\n"
        )
        html = out["meta"]["html"]
        self.assertNotIn("<script>", html)
        self.assertIn("&lt;script&gt;", html)
        self.assertIn("M40 14c-12", html)          # الصورة الرمادية للبنت
        self.assertNotIn("M40 14c-12", out["meta"]["male"])
        self.assertIn(">90<", html)  # الدرجة رقم بس لحد ما FAJR_PORTAL_GRADE_MAX يتحدد
        self.assertIn("Nothing due", html)

    def test_timetable_shows_current_and_upcoming_classes_only(self):
        snippet = os.path.join(ROOT, "wordpress", "portal-snippet.php")
        out = self.run_php(
            "function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }\n"
            "function esc_attr($s) { return esc_html($s); } function esc_url($s) { return esc_html($s); }\n"
            "function current_time($f) { return '2026-12-02'; }\n"
            "class WP_User { public $ID = 7; public $display_name = 'x'; }\n"
            "function wp_get_current_user() { return new WP_User(); }\n"
            f"require {snippet!r};\n"
            "$e = array("
            " array('course' => 'Level 18', 'start_date' => '2026-12-06', 'end_date' => '2026-12-30', 'timing' => '2.00- 4.30',"
            "  'classroom' => 'Female 801', 'teacher' => 'T1', 'batch' => 'BT/1'),"
            " array('course' => 'Level 17', 'start_date' => '2026-11-07', 'end_date' => '2026-12-01', 'timing' => '2.00- 4.30',"
            "  'classroom' => 'Female 802', 'teacher' => 'T2', 'batch' => 'BT/2'));\n"
            "$html = fajr_portal_dashboard(array('status' => 'ok', 'enrollments' => $e));\n"
            "$GLOBALS['meta']['classes'] = substr($html, strpos($html, 'id=\"fjp-classes\"'), strpos($html, 'id=\"fjp-studies\"') - strpos($html, 'id=\"fjp-classes\"'));\n"
        )
        classes = out["meta"]["classes"]
        self.assertIn("Level 18", classes)
        self.assertIn("Female 801", classes)
        self.assertIn("Starts 2026-12-06", classes)
        self.assertNotIn("Level 17", classes)  # خلصت امبارح

    def test_portal_button_links_to_the_portal_page(self):
        snippet = os.path.join(ROOT, "wordpress", "portal-snippet.php")
        out = self.run_php(
            "function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }\n"
            "function esc_url($s) { return esc_html($s); }\n"
            "function shortcode_atts($d, $a) { return array_merge($d, (array) $a); }\n"
            "define('FAJR_PORTAL_PAGE_URL', 'https://fajr.com/student-portal/');\n"
            f"require {snippet!r};\n"
            "$GLOBALS['meta']['button'] = fajr_portal_button_shortcode();\n"
            "$GLOBALS['meta']['label'] = fajr_portal_button_shortcode(array('label' => 'بوابة الطالب'));\n"
        )
        self.assertIn('href="https://fajr.com/student-portal/"', out["meta"]["button"])
        self.assertIn(">Student Portal</a>", out["meta"]["button"])
        self.assertIn(">بوابة الطالب</a>", out["meta"]["label"])

    def payment_form(self, logged_in, saved_code="", portal_reply=None, form_id=4):
        snippet = os.path.join(ROOT, "wordpress", "portal-snippet.php")
        setup = (
            "function wp_login_url($r) { return 'https://fajr.com/wp-login.php?redirect_to=' . $r; }\n"
            "function home_url($p = '') { return 'https://fajr.com' . $p; }\n"
            "function esc_url_raw($u) { return $u; } function wp_unslash($v) { return $v; }\n"
            "class WP_User { public $ID = 7; public $user_email = 'sara@example.com'; }\n"
            "function wp_get_current_user() { return new WP_User(); }\n"
        )
        if portal_reply is not None:
            setup += ("define('FAJR_PORTAL_SECRET', 'portal-secret-0123456789abcdefghijklmnop');\n"
                      f"$GLOBALS['remote'] = array('code' => 200, 'body' => {json.dumps(json.dumps(portal_reply))});\n")
        setup += f"$GLOBALS['logged_in'] = {'true' if logged_in else 'false'};\n"
        if saved_code:
            setup += f"$GLOBALS['meta'][7]['fajr_student_code'] = {json.dumps(saved_code)};\n"
        out = self.run_php(
            setup + f"require {snippet!r};\n"
            f"$form = (object) array('id' => {form_id});\n"
            "$GLOBALS['meta']['errors'] = $fajr_ff_validate(array(), array('student_code' => 'X'), $form, array());\n"
            "$GLOBALS['meta']['field'] = $fajr_ff_render(array('attributes' => array('name' => 'student_code', 'value' => '')), $form);\n"
        )
        return out["meta"]

    def test_payment_form_refuses_visitors_before_paying(self):
        meta = self.payment_form(logged_in=False)
        self.assertIn("Please log in", meta["errors"]["student_code"]["fajr_login"])
        self.assertEqual(meta["field"]["attributes"]["readonly"], "readonly")
        self.assertEqual(meta["field"]["attributes"]["value"], "")

    def test_payment_form_accepts_a_linked_student(self):
        meta = self.payment_form(logged_in=True, saved_code="FM-1")
        self.assertEqual(meta["errors"], [])
        self.assertEqual(meta["field"]["attributes"]["value"], "FM-1")

    def test_payment_form_links_the_account_on_the_spot(self):
        meta = self.payment_form(logged_in=True, portal_reply={"status": "ok", "student": {"code": "FM-2"}})
        self.assertEqual(meta["errors"], [])
        self.assertEqual(meta["field"]["attributes"]["value"], "FM-2")
        self.assertEqual(meta["7"]["fajr_student_code"], "FM-2")

    def test_payment_form_refuses_an_account_that_is_not_a_student(self):
        meta = self.payment_form(logged_in=True, portal_reply={"status": "not_linked"})
        self.assertIn("not linked", meta["errors"]["student_code"]["fajr_login"])

    def test_other_forms_do_not_require_login(self):
        meta = self.payment_form(logged_in=False, form_id=5)
        self.assertEqual(meta["errors"], [])
        self.assertNotIn("readonly", meta["field"]["attributes"])


if __name__ == "__main__":
    unittest.main()
