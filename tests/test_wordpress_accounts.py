"""
اختبارات سنيبتات ووردبريس (PHP) الخاصة بحسابات الطلاب وكود الطالب، بدوال ووردبريس وهمية:
- wpcode-snippet.php: إنشاء حساب ووردبريس بعد فورم التسجيل وحفظ الكود للطالب الجديد بس.
- portal-snippet.php: حفظ الكود اللي الخدمة رجّعته أول ما الطالب يفتح البوابة.

التشغيل من مجلد المشروع:
    python -m unittest discover -s tests -v
"""
import base64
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
function wp_list_pluck($list, $key) { return array_map(function ($x) use ($key) { return is_array($x) ? $x[$key] : $x->$key; }, $list); }
function sanitize_key($v) { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $v)); }
function delete_user_meta($id, $key) { unset($GLOBALS['meta'][$id][$key]); }
function wp_json_encode($v) { return json_encode($v); }
function home_url($p = '') { return 'https://fajr.com' . $p; }
if (!defined('HOUR_IN_SECONDS')) { define('HOUR_IN_SECONDS', 3600); define('MINUTE_IN_SECONDS', 60); }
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
function get_option($k, $d = false) { return isset($GLOBALS['opts'][$k]) ? $GLOBALS['opts'][$k] : $d; }
function get_transient($k) { return isset($GLOBALS['tr'][$k]) ? $GLOBALS['tr'][$k] : false; }
function set_transient($k, $v, $t = 0) { $GLOBALS['tr'][$k] = $v; return true; }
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
        out = self.portal_fetch((200, {"status": "ok", "student": {"code": "FM-2005-NCR-001634"},
                                       "students": [{"code": "FM-2005-NCR-001634", "name": "Sara", "branch": "ncr"}]}))
        self.assertEqual(out["meta"]["7"]["fajr_student_code"], "FM-2005-NCR-001634")
        self.assertEqual(out["meta"]["7"]["fajr_students"],
                         [{"code": "FM-2005-NCR-001634", "name": "Sara", "gender": "", "branch": "NCR"}])

    def test_portal_saves_nothing_when_not_linked_or_ambiguous(self):
        for response in ((404, {"status": "not_linked"}), (409, {"status": "ambiguous"}),
                         (200, {"status": "ok", "student": None})):
            meta = self.portal_fetch(response)["meta"]
            self.assertNotIn("fajr_student_code", meta.get("7", {}) if isinstance(meta, dict) else {}, response)

    def test_portal_keeps_the_saved_code(self):
        # الأساسي بيفضل زي ما هو طول ما هو ضمن القائمة، حتى لو الطالب المعروض دلوقتي غيره (أخ)
        out = self.portal_fetch((200, {"status": "ok", "student": {"code": "FM-2"},
                                       "students": [{"code": "FM-2", "name": "B"}, {"code": "FM-1", "name": "A"}]}), saved_code="FM-1")
        self.assertEqual(out["meta"]["7"]["fajr_student_code"], "FM-1")
        # ولو ماعادش في القائمة بيتغير لأول طالب
        out = self.portal_fetch((200, {"status": "ok", "student": {"code": "FM-2"},
                                       "students": [{"code": "FM-2", "name": "B"}]}), saved_code="OLD")
        self.assertEqual(out["meta"]["7"]["fajr_student_code"], "FM-2")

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
        self.assertIn("M40 10c-10.6", html)        # صورة البنت الظلية
        self.assertNotIn("M40 10c-10.6", out["meta"]["male"])
        self.assertIn("M24 29.5c", out["meta"]["male"])
        self.assertIn(">90<", html)  # الدرجة رقم بس لحد ما FAJR_PORTAL_GRADE_MAX يتحدد
        self.assertIn('class="fjp-pay" href="https://fajr.com/payment-form/"', html)
        self.assertNotIn("fjp-tile-link", html)  # مفيش مبلغ مستحق
        self.assertIn("Nothing due", html)

    def test_amount_due_shows_a_pay_now_link(self):
        snippet = os.path.join(ROOT, "wordpress", "portal-snippet.php")
        out = self.run_php(
            "function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }\n"
            "function esc_attr($s) { return esc_html($s); } function esc_url($s) { return esc_html($s); }\n"
            "class WP_User { public $ID = 7; public $display_name = 'x'; }\n"
            "function wp_get_current_user() { return new WP_User(); }\n"
            f"require {snippet!r};\n"
            "$GLOBALS['meta']['html'] = fajr_portal_dashboard(array('status' => 'ok', 'student' => array('name' => 'S'),"
            " 'invoices' => array(array('number' => 'I1', 'due' => 50, 'total' => 100, 'currency' => 'EGP'))));\n")
        html = out["meta"]["html"]
        self.assertIn('class="fjp-tile-link" href="https://fajr.com/payment-form/">Pay now', html)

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
            "  'classroom' => 'Female 802', 'teacher' => 'T2', 'batch' => 'BT/2'),"
            " array('course' => 'Online Level 5', 'start_date' => null, 'end_date' => null, 'timing' => '', 'classroom' => '', 'batch' => ''));\n"
            "$html = fajr_portal_dashboard(array('status' => 'ok', 'enrollments' => $e));\n"
            "$GLOBALS['meta']['classes'] = substr($html, strpos($html, 'id=\"fjp-classes\"'), strpos($html, 'id=\"fjp-studies\"') - strpos($html, 'id=\"fjp-classes\"'));\n"
        )
        classes = out["meta"]["classes"]
        self.assertIn("Level 18", classes)
        self.assertIn("Female 801", classes)
        self.assertIn("Starts 2026-12-06", classes)
        self.assertNotIn("Level 17", classes)  # خلصت امبارح
        self.assertNotIn("Online Level 5", classes)  # تسجيل أونلاين من غير مجموعة ولا تواريخ: في سجل الدراسة بس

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
        meta = self.payment_form(logged_in=True, portal_reply={"status": "ok", "student": {"code": "FM-2"},
                                                               "students": [{"code": "FM-2", "name": "Omar"}]})
        self.assertEqual(meta["errors"], [])
        self.assertEqual(meta["field"]["attributes"]["value"], "FM-2")
        self.assertEqual(meta["7"]["fajr_student_code"], "FM-2")

    def test_payment_form_refuses_an_account_that_is_not_a_student(self):
        meta = self.payment_form(logged_in=True, portal_reply={"status": "not_linked"})
        self.assertIn("not linked", meta["errors"]["student_code"]["fajr_login"])

    def test_payment_form_with_code_fields_is_open_to_visitors(self):
        # فورم 4 فيه خانات qp_code_: الزائر مايترفضش، بيكتب الكود، والتوزيع بيتحفظ بعلامة الدفع السريع
        snippet = os.path.join(ROOT, "wordpress", "portal-snippet.php")
        found = {"status": "ok", "code": "FM-2026-DOK-000456", "name": "O*** H***", "branch": "DOK"}
        out = self.run_php(
            "function wp_login_url($r) { return 'https://fajr.com/wp-login.php'; } function wp_unslash($v) { return $v; }\n"
            "function esc_url_raw($u) { return $u; }\n"
            "$GLOBALS['logged_in'] = false;\n"
            "$GLOBALS['tr']['fajr_qp_fields_4'] = 'yes';\n"
            f"$GLOBALS['tr']['fajr_qp_' . md5('000456')] = json_decode({json.dumps(json.dumps(found))}, true);\n"
            f"require {snippet!r};\n"
            "$form = (object) array('id' => 4);\n"
            "$data = array('qp_code_1' => '000456', 'amount_1' => '150', 'branch_1' => '', 'qp_code_2' => '', 'amount_2' => '');\n"
            "$GLOBALS['meta']['login'] = $fajr_ff_validate(array(), $data, $form, array());\n"
            "$GLOBALS['meta']['quick'] = $fajr_qp_validate(array(), $data, $form, array());\n"
            "$GLOBALS['meta']['stored'] = $fajr_qp_store($data, 4);\n"
            "$GLOBALS['meta']['pay_for'] = $fajr_ff_render_pay_for(array('attributes' => array('name' => 'pay_for'), 'settings' => array()), $form);\n"
            "$GLOBALS['meta']['bad'] = $fajr_qp_validate(array(), array('qp_code_1' => '', 'amount_1' => '50'), $form, array());\n"
            "$GLOBALS['meta']['email'] = $fajr_qp_render_email(array('attributes' => array('name' => 'Customer_email'), "
            "'settings' => array('container_class' => 'fajr-hidden')), $form);\n"
        )
        meta = out["meta"]
        self.assertEqual(meta["login"], [])
        self.assertEqual(meta["quick"], [])
        self.assertEqual(json.loads(meta["stored"]["fajr_allocations"]),
                         [{"student_code": "FM-2026-DOK-000456", "amount": 150, "branch": "DOK"}])
        self.assertEqual(meta["stored"]["fajr_channel"], "quick")
        self.assertIn("fajr-hidden", meta["pay_for"]["settings"]["container_class"])
        self.assertIn("student code", meta["bad"]["qp_code_1"]["fajr_qp"])
        self.assertNotIn("fajr-hidden", meta["email"]["settings"]["container_class"])  # الزائر لازم يكتب إيميله

    def test_moodle_link_only_for_online_students(self):
        snippet = os.path.join(ROOT, "wordpress", "portal-snippet.php")
        out = self.run_php(
            f"require {snippet!r};\n"
            "$GLOBALS['meta']['courses'] = fajr_portal_is_online(array('branch' => 'NCR'), array(array('id' => 3)));\n"
            "$GLOBALS['meta']['onl'] = fajr_portal_is_online(array('branch' => 'onl'), array());\n"
            "$GLOBALS['meta']['onsite'] = fajr_portal_is_online(array('branch' => 'NCR'), array());\n"
            "$GLOBALS['meta']['url'] = FAJR_MOODLE_URL;\n"
        )
        meta = out["meta"]
        self.assertEqual((meta["courses"], meta["onl"], meta["onsite"]), (True, True, False))
        self.assertEqual(meta["url"], "https://learn.fajr.com")

    def test_entry_form_8_has_two_modes_for_visitors(self):
        snippet = os.path.join(ROOT, "wordpress", "portal-snippet.php")
        found = {"status": "ok", "code": "FM-2026-NCR-000123", "name": "A*** H***", "branch": "NCR"}
        out = self.run_php(
            "function wp_login_url($r) { return 'x'; } function wp_unslash($v) { return $v; } function esc_url_raw($u) { return $u; }\n"
            "$GLOBALS['logged_in'] = false;\n"
            f"$GLOBALS['tr']['fajr_qp_' . md5('000123')] = json_decode({json.dumps(json.dumps(found))}, true);\n"
            f"require {snippet!r};\n"
            "$form = (object) array('id' => 8);\n"
            "$yes = array('qp_registered' => 'yes', 'student_code' => '000123', 'email_1' => '');\n"
            "$GLOBALS['meta']['yes'] = $fajr_entry_validate(array(), $yes, $form, array());\n"
            "$GLOBALS['meta']['stored'] = $fajr_entry_store($yes, 8);\n"
            "$GLOBALS['meta']['bad_code'] = $fajr_entry_validate(array(), array('qp_registered' => 'yes', 'student_code' => ''), $form, array());\n"
            "$GLOBALS['meta']['no'] = $fajr_entry_validate(array(), array('qp_registered' => 'no', 'names' => array('first_name' => ''), 'email_1' => ''), $form, array());\n"
            "$GLOBALS['meta']['no_ok'] = $fajr_entry_validate(array(), array('qp_registered' => 'no', 'names' => array('first_name' => 'Omar'), 'email_1' => 'o@x.com'), $form, array());\n"
            "$GLOBALS['meta']['other_form'] = $fajr_entry_validate(array(), array('qp_registered' => 'no'), (object) array('id' => 5), array());\n"
        )
        meta = out["meta"]
        self.assertEqual(meta["yes"], [])
        self.assertEqual(meta["stored"]["student_code"], "FM-2026-NCR-000123")  # المسلسل اتحول للكود الكامل
        self.assertIn("student number", meta["bad_code"]["student_code"]["fajr_entry"])
        self.assertEqual(set(meta["no"]), {"names", "email_1"})
        self.assertEqual(meta["no_ok"], [])
        self.assertEqual(meta["other_form"], [])

    def test_other_forms_do_not_require_login(self):
        meta = self.payment_form(logged_in=False, form_id=5)
        self.assertEqual(meta["errors"], [])
        self.assertNotIn("readonly", meta["field"]["attributes"])

    PORTAL_HELPERS = (
        "function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }\n"
        "function esc_attr($s) { return esc_html($s); } function esc_url($s) { return esc_html($s); }\n"
        "function remove_query_arg($k, $u = null) { return 'https://fajr.com/student-portal/'; }\n"
        "function add_query_arg($k, $v, $u) { return $u . '?' . $k . '=' . $v; }\n"
        "class WP_User { public $ID = 7; public $user_email = 'parent@example.com'; public $display_name = 'P'; }\n"
        "function wp_get_current_user() { return new WP_User(); }\n"
    )

    def test_saved_code_is_not_sent_and_wrong_links_can_be_removed(self):
        # 2026-12-06: الإيميل اتحط على الطالب الغلط في Odoo، الموقع حفظ كوده، وبعد التصحيح فضل مربوط بالحساب
        snippet = os.path.join(ROOT, "wordpress", "portal-snippet.php")
        out = self.run_php(self.PORTAL_HELPERS + f"require {snippet!r};\n"
            "$GLOBALS['meta'][7]['fajr_student_code'] = 'WRONG-1';\n"
            "$GLOBALS['meta'][7]['fajr_linked_codes'] = array('KID-1', 'KID-2');\n"
            "$GLOBALS['meta'][7]['fajr_students'] = array(array('code' => 'WRONG-1'));\n"
            "$GLOBALS['meta']['token_codes'] = fajr_portal_linked_for_token(7);\n"
            "$GLOBALS['meta']['left'] = fajr_portal_unlink_codes(7, array('KID-2'));\n"
            "$GLOBALS['meta']['after'] = array(get_user_meta(7, 'fajr_student_code', true), get_user_meta(7, 'fajr_students', true));\n"
            "fajr_portal_unlink_codes(7, array(), true);\n"
            "$GLOBALS['meta']['reset'] = get_user_meta(7, 'fajr_student_code', true);\n")
        meta = out["meta"]
        self.assertEqual(meta["token_codes"], ["KID-1", "KID-2"])  # الكود المحفوظ مش منهم
        self.assertEqual(meta["left"], ["KID-1"])
        self.assertEqual(meta["7"]["fajr_linked_codes"], ["KID-1"])
        self.assertEqual(meta["after"], ["WRONG-1", ""])  # الكاش اتمسح عشان البوابة تتحدث
        self.assertEqual(meta["reset"], "")

    def test_registration_files_are_read_from_the_uploads_folder_only(self):
        snippet = os.path.join(ROOT, "wordpress", "wpcode-snippet.php")
        with tempfile.TemporaryDirectory() as uploads:
            os.makedirs(os.path.join(uploads, "fluentform"))
            with open(os.path.join(uploads, "fluentform", "me.JPG"), "wb") as handle:
                handle.write(b"photo-bytes")
            with open(os.path.join(uploads, "..", "secret.txt"), "w") as handle:
                handle.write("x")
            out = self.run_php(
                f"function wp_upload_dir() {{ return array('baseurl' => 'https://fajr.com/wp-content/uploads', 'basedir' => {uploads!r}); }}\n"
                f"require {snippet!r};\n"
                "$GLOBALS['meta']['files'] = fajr_registration_attachments(array(\n"
                "  'personal_photo' => array('https://fajr.com/wp-content/uploads/fluentform/me.JPG'),\n"
                "  'Passport_Copy' => array('https://evil.example/x.pdf', 'https://fajr.com/wp-content/uploads/../secret.txt')));\n")
        files = out["meta"]["files"]
        self.assertEqual([f["name"] for f in files], ["Personal photo.jpg"])
        self.assertEqual(base64.b64decode(files[0]["data"]), b"photo-bytes")

    def test_chips_show_every_student_and_mark_the_active_one(self):
        snippet = os.path.join(ROOT, "wordpress", "portal-snippet.php")
        out = self.run_php(self.PORTAL_HELPERS + f"require {snippet!r};\n"
            "$GLOBALS['meta']['html'] = fajr_portal_chips(array('student' => array('code' => 'B-2'), 'students' => array("
            "array('code' => 'A-1', 'name' => 'Sara'), array('code' => 'B-2', 'name' => 'Omar'))));\n")
        html = out["meta"]["html"]
        self.assertIn('is-active" aria-current="true">Omar</span>', html)
        self.assertIn('href="https://fajr.com/student-portal/?fajr_student=A-1">Sara</a>', html)
        self.assertIn("+ Add a student", html)

    def link_post(self, post, remote, setup=""):
        snippet = os.path.join(ROOT, "wordpress", "portal-snippet.php")
        return self.run_php(
            self.PORTAL_HELPERS
            + "define('FAJR_PORTAL_SECRET', 'portal-secret-0123456789abcdefghijklmnop');\n"
            "$GLOBALS['logged_in'] = true; $_SERVER['REQUEST_METHOD'] = 'POST';\n"
            "function wp_verify_nonce($n, $a) { return $n === 'ok'; } function wp_unslash($v) { return $v; }\n"
            "function wp_remote_post($url, $args) { $GLOBALS['sent'][] = array($url, json_decode($args['body'], true)); return $GLOBALS['remote']; }\n"
            "function wp_safe_redirect($url) { $GLOBALS['meta']['redirect'] = $url;"
            " echo json_encode(array('users' => array(), 'meta' => $GLOBALS['meta'], 'mails' => isset($GLOBALS['sent']) ? $GLOBALS['sent'] : array())); }\n"
            + setup
            + f"$GLOBALS['remote'] = array('code' => {remote[0]}, 'body' => {json.dumps(json.dumps(remote[1]))});\n"
            f"$_POST = {self.php_array(post)};\n"
            f"require {snippet!r};\n"
            "fajr_portal_handle_link_post();\n"
        )

    @staticmethod
    def php_array(values):
        return "array(" + ", ".join(f"{json.dumps(k)} => {json.dumps(v)}" for k, v in values.items()) + ")"

    def test_link_start_stores_the_challenge(self):
        out = self.link_post({"fajr_link_nonce": "ok", "fajr_link_action": "start", "fajr_code": "037526"},
                             (200, {"status": "sent", "challenge": "CH.SIG", "email_hint": "la***@x.com"}))
        meta = out["meta"]
        self.assertEqual(meta["7"]["fajr_link_challenge"]["challenge"], "CH.SIG")
        self.assertEqual(meta["7"]["fajr_link_challenge"]["hint"], "la***@x.com")
        url, body = out["mails"][0]
        self.assertTrue(url.endswith("/portal/link/start"))
        self.assertEqual(body, {"code": "037526"})

    def test_link_confirm_adds_the_code_only_when_the_service_says_linked(self):
        pending = ("$GLOBALS['meta'][7]['fajr_link_challenge'] = array('challenge' => 'CH.SIG', 'hint' => 'x', "
                   "'expires' => time() + 600);\n")
        out = self.link_post({"fajr_link_nonce": "ok", "fajr_link_action": "confirm", "fajr_otp": "12 34 56"},
                             (400, {"status": "wrong_code", "tries_left": 4}), pending)
        self.assertNotIn("fajr_linked_codes", out["meta"]["7"])
        self.assertIn("Tries left: 4", out["meta"]["7"]["fajr_link_flash"]["message"])
        self.assertEqual(out["mails"][0][1], {"challenge": "CH.SIG", "otp": "12 34 56"})  # الخدمة بتوحّد الإجابة
        out = self.link_post({"fajr_link_nonce": "ok", "fajr_link_action": "confirm", "fajr_otp": "123456"},
                             (200, {"status": "linked", "code": "MA-2026-[BRO4] ONL-037526"}), pending)
        self.assertEqual(out["meta"]["7"]["fajr_linked_codes"], ["MA-2026-[BRO4] ONL-037526"])
        self.assertNotIn("fajr_link_challenge", out["meta"]["7"])
        self.assertIn("fajr_student=MA-2026-%5BBRO4%5D%20ONL-037526", out["meta"]["redirect"])

    def test_link_without_email_asks_a_detail_then_falls_back_to_approval(self):
        out = self.link_post({"fajr_link_nonce": "ok", "fajr_link_action": "start", "fajr_code": "037699"},
                             (200, {"status": "verify", "method": "mobile", "challenge": "CH.SIG"}))
        pending = out["meta"]["7"]["fajr_link_challenge"]
        self.assertEqual((pending["method"], pending["typed"]), ("mobile", "037699"))
        self.assertEqual(out["mails"][0][1], {"code": "037699"})
        out = self.link_post({"fajr_link_nonce": "ok", "fajr_link_action": "start", "fajr_code": "037699"},
                             (200, {"status": "needs_approval", "code": "FM-2026-NCR-037699", "reason": "no_details"}))
        self.assertEqual(out["meta"]["7"]["fajr_link_approval"]["code"], "FM-2026-NCR-037699")

    def test_cannot_open_the_email_asks_another_way(self):
        pending = ("$GLOBALS['meta'][7]['fajr_link_challenge'] = array('challenge' => 'CH.SIG', 'hint' => 'x', "
                   "'method' => 'email', 'typed' => '037699', 'expires' => time() + 600);\n")
        out = self.link_post({"fajr_link_nonce": "ok", "fajr_link_action": "other"},
                             (200, {"status": "verify", "method": "birth_date", "challenge": "CH2.SIG"}), pending)
        self.assertEqual(out["mails"][0][1], {"code": "037699", "mode": "other"})
        self.assertEqual(out["meta"]["7"]["fajr_link_challenge"]["method"], "birth_date")

    def test_approval_request_is_stored_once_and_approved_from_the_dashboard(self):
        snippet = os.path.join(ROOT, "wordpress", "portal-snippet.php")
        out = self.run_php(self.PORTAL_HELPERS
            + "$GLOBALS['opts'] = array();\n"
            "function update_option($k, $v, $a = null) { $GLOBALS['opts'][$k] = $v; }\n"
            "function admin_url($p = '') { return 'https://fajr.com/wp-admin/' . $p; }\n"
            "function wp_mail($to, $subject, $body) { $GLOBALS['meta']['mail'][] = array($to, $subject); return true; }\n"
            "define('FAJR_PORTAL_PAGE_URL', 'https://fajr.com/student-portal/');\n"
            f"require {snippet!r};\n"
            "$GLOBALS['opts']['admin_email'] = 'team@fajr.com';\n"
            "$u = new WP_User();\n"
            "$GLOBALS['meta']['r1'] = fajr_link_request_add($u, 'FM-2026-NCR-037699', '037699', 'Sara Ali');\n"
            "$GLOBALS['meta']['r2'] = fajr_link_request_add($u, 'FM-2026-NCR-037699', '037699', 'Sara Ali');\n"
            "$ids = array_keys(fajr_link_requests());\n"
            "$GLOBALS['meta']['ok'] = fajr_link_request_decide($ids[0], true, 1);\n"
            "$GLOBALS['meta']['again'] = fajr_link_request_decide($ids[0], false, 1);\n"
            "$GLOBALS['meta']['req'] = fajr_link_requests()[$ids[0]];\n")
        meta = out["meta"]
        self.assertEqual((meta["r1"], meta["r2"]), ("sent", "duplicate"))
        self.assertTrue(meta["ok"])
        self.assertFalse(meta["again"])  # اتحسم خلاص
        self.assertEqual(meta["req"]["status"], "approved")
        self.assertEqual(meta["7"]["fajr_linked_codes"], ["FM-2026-NCR-037699"])
        self.assertEqual([m[0] for m in meta["mail"]], ["team@fajr.com", "parent@example.com"])

    def test_link_post_needs_a_valid_nonce(self):
        snippet = os.path.join(ROOT, "wordpress", "portal-snippet.php")
        out = self.run_php(self.PORTAL_HELPERS
            + "$GLOBALS['logged_in'] = true; $_SERVER['REQUEST_METHOD'] = 'POST';\n"
            "function wp_verify_nonce($n, $a) { return false; } function wp_unslash($v) { return $v; }\n"
            "$_POST = array('fajr_link_nonce' => 'bad', 'fajr_link_action' => 'start', 'fajr_code' => 'X-1');\n"
            f"require {snippet!r};\nfajr_portal_handle_link_post();\n")
        self.assertEqual(out["meta"], [])

    def pay_for(self, body):
        snippet = os.path.join(ROOT, "wordpress", "portal-snippet.php")
        return self.run_php(self.PORTAL_HELPERS
            + "$GLOBALS['logged_in'] = true;\n"
            "$GLOBALS['meta'][7]['fajr_students'] = array(array('code' => 'A-1', 'name' => 'Sara', 'gender' => 'f', 'branch' => 'ONL'),"
            " array('code' => 'B-2', 'name' => 'Omar', 'gender' => 'm'));\n"
            "$GLOBALS['meta'][7]['fajr_students_at'] = time();\n"
            f"require {snippet!r};\n$form = (object) array('id' => 4);\n" + body)["meta"]

    def test_quick_pay_reads_up_to_12_codes(self):
        # فورم 4 بقى لحد 12 طالب: كود الطالب الـ 12 ومبلغه بيتسجلوا (قبل 1.16.1 كان بيقرا 4 بس)
        snippet = os.path.join(ROOT, "wordpress", "portal-snippet.php")
        found = {"status": "ok", "code": "FM-2026-DOK-000456", "name": "O*** H***", "branch": "DOK"}
        out = self.run_php(
            "function wp_login_url($r) { return 'https://fajr.com/wp-login.php'; } function wp_unslash($v) { return $v; }\n"
            "function esc_url_raw($u) { return $u; }\n"
            "$GLOBALS['logged_in'] = false;\n"
            "$GLOBALS['tr']['fajr_qp_fields_4'] = 'yes';\n"
            f"$GLOBALS['tr']['fajr_qp_' . md5('000456')] = json_decode({json.dumps(json.dumps(found))}, true);\n"
            f"require {snippet!r};\n"
            "$form = (object) array('id' => 4);\n"
            "$data = array('qp_code_1' => '', 'amount_1' => '', 'qp_code_12' => '000456', 'amount_12' => '75', 'branch_12' => 'DOK');\n"
            "$GLOBALS['meta']['quick'] = $fajr_qp_validate(array(), $data, $form, array());\n"
            "$GLOBALS['meta']['stored'] = $fajr_qp_store($data, 4);\n"
            "$GLOBALS['meta']['slots'] = array(FAJR_QP_SLOTS, FAJR_FF_MAX_SLOTS);\n"
        )
        meta = out["meta"]
        self.assertEqual(meta["slots"], [12, 12])
        self.assertEqual(meta["quick"], [])
        self.assertEqual(json.loads(meta["stored"]["fajr_allocations"]),
                         [{"student_code": "FM-2026-DOK-000456", "amount": 75, "branch": "DOK"}])

    def test_pay_for_capsules_become_the_account_students(self):
        meta = self.pay_for(
            "$opts = array(); for ($i = 1; $i <= 5; $i++) { $opts[] = array('label' => 'Student ' . $i, 'value' => (string) $i); }\n"
            "$GLOBALS['meta']['field'] = $fajr_ff_render_pay_for(array('attributes' => array('name' => 'pay_for'),"
            " 'settings' => array('advanced_options' => $opts)), $form);\n"
            "$GLOBALS['meta']['amount'] = $fajr_ff_render_amount(array('attributes' => array('name' => 'amount_2'),"
            " 'settings' => array('label' => 'Amount')), $form);\n")
        self.assertEqual([(o["value"], o["label"]) for o in meta["field"]["settings"]["advanced_options"]],
                         [("1", "Sara"), ("2", "Omar")])
        self.assertEqual(meta["amount"]["settings"]["label"], "Amount for Omar")

    def test_branch_dropdowns_get_the_branches(self):
        meta = self.pay_for(
            "$GLOBALS['meta']['branch'] = $fajr_ff_render_branch(array('attributes' => array('name' => 'branch_1'),"
            " 'settings' => array('label' => 'Branch', 'advanced_options' => array())), $form);\n"
            "$GLOBALS['meta']['branch2'] = $fajr_ff_render_branch(array('attributes' => array('name' => 'branch_2'),"
            " 'settings' => array('label' => 'Branch')), $form);\n"
            "$GLOBALS['meta']['other'] = $fajr_ff_render_branch(array('attributes' => array('name' => 'country'),"
            " 'settings' => array('label' => 'Country')), $form);\n")
        self.assertEqual(meta["branch"]["settings"]["label"], "Branch for Sara")
        self.assertEqual(meta["branch"]["attributes"]["value"], "ONL")  # فرعها في Odoo هو الاختيار الأول
        self.assertIn("Your branch on record: Online", meta["branch"]["settings"]["help_message"])
        self.assertNotIn("value", meta["branch2"]["attributes"])  # عمر مالوش فرع معروف: لازم يختار
        self.assertEqual([o["value"] for o in meta["branch"]["settings"]["advanced_options"]],
                         ["NCR", "HAY8", "DOK", "MAD", "ONL"])
        self.assertEqual(meta["other"]["settings"], {"label": "Country"})

    def test_pay_for_submission_maps_slots_to_codes(self):
        meta = self.pay_for(
            "$GLOBALS['meta']['ok'] = $fajr_ff_store_allocations(array('pay_for' => array('2', '1'), 'amount_1' => '100',"
            " 'amount_2' => '1,250', 'branch_1' => 'NCR', 'branch_2' => 'hay8'), 4, array());\n"
            "$GLOBALS['meta']['no_branch'] = $fajr_ff_validate_pay_for(array(), array('pay_for' => array('2'), 'amount_2' => '5'), $form, array());\n"
            "$GLOBALS['meta']['bad_branch'] = $fajr_ff_validate_pay_for(array(), array('pay_for' => array('1'), 'amount_1' => '5', 'branch_1' => 'XYZ'), $form, array());\n"
            "$GLOBALS['meta']['missing'] = $fajr_ff_validate_pay_for(array(), array('pay_for' => array('2'), 'amount_2' => ''), $form, array());\n"
            "$GLOBALS['meta']['bad_slot'] = $fajr_ff_validate_pay_for(array(), array('pay_for' => array('3'), 'amount_3' => '9'), $form, array());\n"
            "$GLOBALS['meta']['none'] = $fajr_ff_validate_pay_for(array(), array('pay_for' => array()), $form, array());\n"
            "$GLOBALS['meta']['good'] = $fajr_ff_validate_pay_for(array(), array('pay_for' => array('1'), 'amount_1' => '5', 'branch_1' => 'DOK'), $form, array());\n"
            "$GLOBALS['meta']['stray'] = $fajr_ff_validate_pay_for(array(), array('pay_for' => array('2'), 'amount_1' => '50', 'amount_2' => '5'), $form, array());\n"
            "$GLOBALS['meta']['stray12'] = $fajr_ff_validate_pay_for(array(), array('pay_for' => array('1'), 'amount_1' => '5', 'branch_1' => 'DOK',"
            " 'amount_12' => '40'), $form, array());\n")
        self.assertEqual(json.loads(meta["ok"]["fajr_allocations"]),
                         [{"student_code": "B-2", "amount": 1250, "branch": "HAY8"},
                          {"student_code": "A-1", "amount": 100, "branch": "NCR"}])
        self.assertIn("branch for Omar", meta["no_branch"]["pay_for"]["fajr_pay_for"])
        self.assertIn("branch for Sara", meta["bad_branch"]["pay_for"]["fajr_pay_for"])
        self.assertEqual(meta["ok"]["student_code"], "B-2")
        self.assertEqual(meta["ok"]["payment_details"], "B-2 - Hay El Thamen (8th District) - 1250 | A-1 - Nasr City - 100")
        self.assertIn("amount for Omar", meta["missing"]["pay_for"]["fajr_pay_for"])
        self.assertIn("choose the student", meta["bad_slot"]["pay_for"]["fajr_pay_for"])
        self.assertIn("at least one", meta["none"]["pay_for"]["fajr_pay_for"])
        self.assertEqual(meta["good"], [])
        self.assertIn("did not select", meta["stray"]["pay_for"]["fajr_pay_for"])
        self.assertIn("did not select", meta["stray12"]["pay_for"]["fajr_pay_for"])  # الخانة 12 بتتفحص كمان (كانت لحد 10)

    def direct_link(self, query, logged_in=False):
        snippet = os.path.join(ROOT, "wordpress", "portal-snippet.php")
        out = self.run_php(
            "function wp_login_url($r = '') { return 'https://fajr.com/wp-login.php?redirect_to=' . $r; }\n"
            + ("$GLOBALS['logged_in'] = true;\n" if logged_in else "")
            + f"$_GET = {self.php_array(query)};\nrequire {snippet!r};\n"
            "$GLOBALS['meta']['to'] = fajr_ff_direct_link_target();\n")
        return out["meta"]["to"]

    def test_direct_form_links_go_to_the_payment_page(self):
        # رابط Fluent Forms المباشر (Landing Page) لفورم الدفع بيتحول لصفحة الدفع اللي بتطلب الدخول
        self.assertEqual(self.direct_link({"ff_landing": "4"}), "https://fajr.com/payment-form/")
        self.assertEqual(self.direct_link({"fluent-form": "4"}, logged_in=True), "https://fajr.com/payment-form/")
        self.assertEqual(self.direct_link({"ff_landing": "7"}), "")  # فورم تاني: مالناش دعوة
        self.assertEqual(self.direct_link({}), "")
        self.assertEqual(self.direct_link({"ff_landing": "x"}), "")

    def test_payment_form_shows_a_login_box_to_visitors(self):
        snippet = os.path.join(ROOT, "wordpress", "portal-snippet.php")
        out = self.run_php(
            "function wp_login_url($r = '') { return 'https://fajr.com/wp-login.php?redirect_to=' . $r; }\n"
            "function wp_registration_url() { return 'https://fajr.com/wp-login.php?action=register'; }\n"
            "function esc_url($s) { return $s; }\n"
            f"require {snippet!r};\n"
            "$GLOBALS['meta']['card'] = fajr_ff_login_card();\n")
        card = out["meta"]["card"]
        self.assertIn("Log in to pay your fees", card)
        self.assertIn("wp-login.php?redirect_to=https://fajr.com/payment-form/", card)
        self.assertIn("action=register", card)

    def login_help(self, query):
        snippet = os.path.join(ROOT, "wordpress", "portal-snippet.php")
        out = self.run_php(
            "function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }\n"
            "function esc_url($s) { return esc_html($s); } function wp_unslash($v) { return $v; }\n"
            "function wp_registration_url() { return 'https://fajr.com/wp-login.php?action=register'; }\n"
            "function wp_login_url($r = '') { return 'https://fajr.com/wp-login.php'; }\n"
            "function wp_lostpassword_url($r = '') { return 'https://fajr.com/wp-login.php?action=lostpassword'; }\n"
            "define('FAJR_PORTAL_PAGE_URL', 'https://fajr.com/student-portal/');\n"
            f"$_GET = {self.php_array(query)}; $_REQUEST = $_GET;\n"
            f"require {snippet!r};\n"
            "$GLOBALS['meta']['html'] = fajr_portal_login_help('');\n")
        return out["meta"]["html"]

    def test_login_screens_show_the_right_help(self):
        self.assertIn("separate from your Moodle", self.login_help({}))
        self.assertIn("same email address you registered with at Fajr", self.login_help({"action": "register"}))
        self.assertIn("Spam / Junk", self.login_help({"checkemail": "registered"}))
        self.assertIn("website</strong> account", self.login_help({"action": "lostpassword"}))
        self.assertIn("Choose your password", self.login_help({"action": "rp"}))
        self.assertEqual(self.login_help({"action": "logout"}), "")
        payment = self.login_help({"redirect_to": "https://fajr.com/payment-form/"})
        self.assertIn("Log in to pay your fees", payment)
        self.assertNotIn("Log in to pay", self.login_help({"redirect_to": "https://fajr.com/student-portal/"}))

    def test_new_account_email_explains_the_next_steps(self):
        snippet = os.path.join(ROOT, "wordpress", "portal-snippet.php")
        out = self.run_php(
            "class WP_User { public $ID = 9; public $user_login = 'sara'; public $user_email = 'sara@example.com'; }\n"
            "function user_can($u, $c) { return false; }\n"
            "define('FAJR_PORTAL_PAGE_URL', 'https://fajr.com/student-portal/');\n"
            f"require {snippet!r};\n"
            "$wp = array('to' => 'sara@example.com', 'subject' => '[Fajr] Login Details', 'headers' => '',"
            " 'message' => \"Username: sara\\r\\n\\r\\nTo set your password, visit the following address:\\r\\n\\r\\n"
            "https://fajr.com/wp-login.php?action=rp&key=abc123&login=sara\\r\\n\");\n"
            "$GLOBALS['meta']['email'] = fajr_portal_new_user_email($wp, new WP_User(), 'Fajr');\n"
            "$GLOBALS['meta']['odd'] = fajr_portal_new_user_email(array('message' => 'no link'), new WP_User(), 'Fajr');\n")
        email = out["meta"]["email"]
        self.assertEqual(email["subject"], "Your Fajr Student Portal account")
        self.assertIn("https://fajr.com/wp-login.php?action=rp&key=abc123&login=sara", email["message"])
        self.assertIn("https://fajr.com/student-portal/", email["message"])
        self.assertIn("separate from your Moodle", email["message"])
        self.assertEqual(out["meta"]["odd"], {"message": "no link"})  # شكل مش متوقع: زي ما هو


if __name__ == "__main__":
    unittest.main()
