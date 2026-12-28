"""
اختبارات طابور "Odoo sync" في wordpress/wpcode-snippet.php (بدوال ووردبريس وهمية):
الطالب اللي Odoo فشل معاه وقت التسجيل بيتحط في الطابور، والكرون بيبعته لـ /webhook/odoo لحد ما يتعمل، واستكمال
التسجيلات القديمة من تاريخ معين.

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
SNIPPET = os.path.join(ROOT, "wordpress", "wpcode-snippet.php")

STUBS = r"""<?php
define('MINUTE_IN_SECONDS', 60); define('HOUR_IN_SECONDS', 3600);
define('FAJR_WEBHOOK_SECRET', 's3cret');
$GLOBALS['options'] = array(); $GLOBALS['transients'] = array(); $GLOBALS['posts'] = array(); $GLOBALS['replies'] = array();
$GLOBALS['users'] = array(); $GLOBALS['meta'] = array(); $GLOBALS['entries'] = array(); $GLOBALS['scheduled'] = false;
function add_action() {} function add_filter() {} function add_shortcode() {}
ini_set('error_log', '/dev/null'); ini_set('display_errors', 'stderr');
function get_option($k, $d = false) { return array_key_exists($k, $GLOBALS['options']) ? $GLOBALS['options'][$k] : $d; }
function update_option($k, $v, $a = null) { $GLOBALS['options'][$k] = $v; return true; }
function get_transient($k) { return isset($GLOBALS['transients'][$k]) ? $GLOBALS['transients'][$k] : false; }
function set_transient($k, $v, $t) { $GLOBALS['transients'][$k] = $v; }
function delete_transient($k) { unset($GLOBALS['transients'][$k]); }
function wp_next_scheduled($h) { return $GLOBALS['scheduled']; }
function wp_schedule_event($t, $r, $h) { $GLOBALS['scheduled'] = $t; }
function sanitize_email($v) { return strtolower(trim($v)); }
function is_email($v) { return (bool) filter_var($v, FILTER_VALIDATE_EMAIL); }
function sanitize_text_field($v) { return trim(strip_tags((string) $v)); }
function wp_json_encode($v) { return json_encode($v); }
class WP_Error { public function get_error_message() { return 'timed out'; } }
function is_wp_error($v) { return $v instanceof WP_Error; }
function wp_remote_post($url, $args) {
    $GLOBALS['posts'][] = array('url' => $url, 'body' => json_decode($args['body'], true));
    $r = array_shift($GLOBALS['replies']);
    return $r === null ? new WP_Error() : array('code' => $r[0], 'body' => json_encode($r[1]));
}
function wp_remote_retrieve_response_code($r) { return $r['code']; }
function wp_remote_retrieve_body($r) { return $r['body']; }
function get_user_by($f, $v) { foreach ($GLOBALS['users'] as $u) { if ($u->user_email === $v) return $u; } return false; }
function get_user_meta($id, $k, $single = false) { return isset($GLOBALS['meta'][$id][$k]) ? $GLOBALS['meta'][$id][$k] : ''; }
function update_user_meta($id, $k, $v) { $GLOBALS['meta'][$id][$k] = $v; }
class FakeDb {
    public $prefix = 'wp_';
    public function prepare($sql, ...$args) { $this->args = $args; return $sql; }
    public function get_row($sql) {
        $id = $this->args[0];
        if (!isset($GLOBALS['entries'][$id])) return null;
        $e = $GLOBALS['entries'][$id];
        return (object) array('id' => $id, 'form_id' => $e[0], 'response' => json_encode($e[1]), 'created_at' => $e[2]);
    }
    public function get_results($sql) {
        $out = array();
        foreach ($GLOBALS['entries'] as $id => $e) { if ($e[2] >= $this->args[0]) $out[] = (object) array('id' => $id, 'form_id' => $e[0]); }
        return $out;
    }
}
$GLOBALS['wpdb'] = new FakeDb();
function out($v) { echo json_encode($v, JSON_UNESCAPED_UNICODE), "\n"; }
"""

ONLINE = {"first_name": "Sara", "last_name": "Ali", "email": "sara@example.com", "mobile": "+201000000000",
          "input_radio": "Female", "datetime_1": "2001-02-03", "input_radio_1": "Online"}
ONSITE = dict(ONLINE, email="mona@example.com", input_radio_1="On-site", dropdown="DOK")


@unittest.skipUnless(shutil.which("php"), "php is not installed")
class OdooSyncQueueTests(unittest.TestCase):
    def run_php(self, body):
        with tempfile.TemporaryDirectory() as tmp:
            case = os.path.join(tmp, "case.php")
            with open(case, "w", encoding="utf-8") as handle:
                handle.write(STUBS + f"require {SNIPPET!r};\n"
                             f"$GLOBALS['entries'][55] = array(5, {php(ONLINE)}, '2026-12-06 10:00:00');\n"
                             f"$GLOBALS['entries'][56] = array(5, {php(ONSITE)}, '2026-12-07 10:00:00');\n"
                             + body + "\n")
            result = subprocess.run(["php", case], capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        return [json.loads(line) for line in result.stdout.strip().splitlines()]

    def test_registration_with_odoo_failure_is_queued_for_later(self):
        out = self.run_php(
            "$GLOBALS['replies'][] = array(200, array('status' => 'partial', 'warnings' => array('odoo_failed'),"
            " 'odoo' => array('success' => false)));"
            f" fajr_send_to_webhook(55, {php(ONLINE)}, (object) array('id' => 5));"
            " $q = fajr_odoo_queue(); out($q[55]['state']); out($q[55]['reason']); out($q[55]['next'] - $q[55]['added']);"
            " out((bool) $GLOBALS['scheduled']);"
            # Odoo اشتغل: مفيش طابور
            " $GLOBALS['options'] = array(); $GLOBALS['replies'][] = array(200, array('status' => 'success',"
            " 'odoo' => array('success' => true, 'student_code' => 'X')));"
            f" fajr_send_to_webhook(55, {php(ONLINE)}, (object) array('id' => 5)); out(fajr_odoo_queue());"
            # الخدمة مارديتش خالص
            " $GLOBALS['replies'][] = null;"
            f" fajr_send_to_webhook(55, {php(ONLINE)}, (object) array('id' => 5)); out(fajr_odoo_queue()[55]['reason']);")
        self.assertEqual(out[0], "waiting")
        self.assertEqual(out[1], "odoo_failed")
        self.assertEqual(out[2], 90 * 60)
        self.assertTrue(out[3])
        self.assertEqual(out[4], [])
        self.assertEqual(out[5], "no_response")

    def test_retry_creates_the_student_and_saves_the_code_on_the_wordpress_account(self):
        out = self.run_php(
            "$GLOBALS['users'][] = (object) array('ID' => 7, 'user_email' => 'sara@example.com');"
            " fajr_odoo_queue_add(55, 5, 'odoo_failed'); $q = fajr_odoo_queue(); $q[55]['next'] = 0; fajr_odoo_queue_save($q);"
            " $GLOBALS['replies'][] = array(200, array('status' => 'created', 'notified' => true,"
            " 'odoo' => array('success' => true, 'student_code' => 'FM-2026-ONL-000009')));"
            " out(fajr_odoo_queue_run()); out($GLOBALS['posts'][0]); out(fajr_odoo_queue()[55]); out($GLOBALS['meta']);")
        self.assertEqual(out[0], 1)
        post = out[1]
        self.assertTrue(post["url"].endswith("/webhook/odoo"))
        self.assertEqual(post["body"]["email"], "sara@example.com")
        self.assertEqual((post["body"]["notify"], post["body"]["notify_existing"], post["body"]["final"]), (1, 1, 0))
        self.assertEqual(out[2]["state"], "done")
        self.assertEqual(out[2]["code"], "FM-2026-ONL-000009")
        self.assertIn("student code emailed", out[2]["note"])
        self.assertEqual(out[3], {"7": {"fajr_student_code": "FM-2026-ONL-000009"}})

    def test_not_due_yet_is_not_sent(self):
        out = self.run_php("fajr_odoo_queue_add(55, 5, 'odoo_failed'); out(fajr_odoo_queue_run()); out($GLOBALS['posts']);")
        self.assertEqual(out, [0, []])

    def test_failures_back_off_then_need_attention(self):
        out = self.run_php(
            "fajr_odoo_queue_add(55, 5, 'odoo_failed');"
            " for ($i = 0; $i < 8; $i++) { $q = fajr_odoo_queue(); $q[55]['next'] = 0; fajr_odoo_queue_save($q);"
            "   $GLOBALS['replies'][] = array(200, array('status' => 'failed', 'retryable' => true, 'error' => 'odoo_unavailable'));"
            "   $before = time(); fajr_odoo_queue_run(); $item = fajr_odoo_queue()[55];"
            "   out(array($item['state'], $item['tries'], $item['state'] === 'waiting' ? round(($item['next'] - $before) / 3600) : null)); }"
            " out(end($GLOBALS['posts'])['body']['final']);")
        self.assertEqual(out[0], ["waiting", 1, 2])
        self.assertEqual(out[1], ["waiting", 2, 4])
        self.assertEqual(out[4], ["waiting", 5, 24])
        self.assertEqual(out[7], ["attention", 8, None])
        self.assertEqual(out[8], 1)

    def test_refused_data_and_possible_duplicate_need_attention_at_once(self):
        out = self.run_php(
            "fajr_odoo_queue_add(55, 5, 'odoo_failed'); fajr_odoo_queue_add(56, 5, 'odoo_failed');"
            " $q = fajr_odoo_queue(); $q[55]['next'] = 0; $q[56]['next'] = 0; fajr_odoo_queue_save($q);"
            " $GLOBALS['replies'][] = array(200, array('status' => 'failed', 'retryable' => false, 'error' => 'gender missing'));"
            " $GLOBALS['replies'][] = array(200, array('status' => 'possible_duplicate', 'student_code' => 'FM-5'));"
            " fajr_odoo_queue_run(); $q = fajr_odoo_queue(); out($q[55]); out($q[56]);")
        self.assertEqual(out[0]["state"], "attention")
        self.assertIn("gender missing", out[0]["note"])
        self.assertEqual(out[1]["state"], "attention")
        self.assertEqual(out[1]["code"], "FM-5")
        self.assertIn("another email", out[1]["note"])

    def test_backfill_checks_online_entries_since_the_date_and_skips_on_site(self):
        out = self.run_php(
            "$GLOBALS['users'][] = (object) array('ID' => 7, 'user_email' => 'sara@example.com');"
            " out(fajr_odoo_backfill('2026-12-07')); out(array_keys(fajr_odoo_queue()));"
            " out(fajr_odoo_backfill('2026-12-01')); out(fajr_odoo_backfill('2026-12-01'));"
            " $GLOBALS['replies'][] = array(200, array('status' => 'existed', 'notified' => false,"
            " 'odoo' => array('success' => true, 'student_code' => 'FM-OLD')));"
            " out(fajr_odoo_queue_run()); $q = fajr_odoo_queue(); out($q[55]); out($q[56]); out(count($GLOBALS['posts']));"
            " out($GLOBALS['posts'][0]['body']['notify_existing']); out($GLOBALS['meta']);")
        self.assertEqual(out[0], 1)              # 56 بس من 7 ديسمبر
        self.assertEqual(out[1], [56])
        self.assertEqual(out[2], 1)              # 55 اتضاف، و56 موجود
        self.assertEqual(out[3], 0)              # تاني مرة: ولا حاجة
        self.assertEqual(out[4], 2)
        self.assertEqual(out[5]["state"], "done")
        self.assertEqual(out[5]["note"], "Already in Odoo")
        self.assertEqual(out[6]["state"], "done")
        self.assertIn("On-site registration: not checked", out[6]["note"])
        self.assertEqual(out[7], 1)              # الأونسايت ماتبعتش
        self.assertEqual(out[8], 0)              # استكمال: الطالب الموجود مايتبعتلوش إيميل
        self.assertEqual(out[9], [])             # ولا الكود يتحفظ على الحساب


ENTRY = {"qp_registered": "no", "names": {"first_name": "Ahmed", "last_name": ""}, "phone": "+917700000000",
         "email_1": "ahmed@example.com", "dropdown": "Classical Arabic (Foss-ha) - Kids", "dropdown_1": "Online",
         "input_radio": "Male", "description": ""}


@unittest.skipUnless(shutil.which("php"), "php is not installed")
class EntryFormTests(unittest.TestCase):
    run_php = OdooSyncQueueTests.run_php

    def test_new_online_visitor_on_form_8_registers_like_the_admission_form(self):
        out = self.run_php(
            "$GLOBALS['users'][] = (object) array('ID' => 9, 'user_email' => 'ahmed@example.com');"
            " $GLOBALS['replies'][] = array(200, array('status' => 'success', 'odoo' => array('success' => true,"
            " 'already_existed' => false, 'student_code' => 'FM-2026-ONL-000777')));"
            f" fajr_entry_register_online(70, {php(ENTRY)}, (object) array('id' => 8));"
            " out($GLOBALS['posts']); out($GLOBALS['meta']); out(fajr_odoo_queue());")
        self.assertEqual(len(out[0]), 1)
        post = out[0][0]
        self.assertTrue(post["url"].endswith("/webhook"))
        body = post["body"]
        self.assertEqual(body["study_mode"], "Online")
        self.assertEqual(body["email"], "ahmed@example.com")
        self.assertEqual((body["first_name"], body["last_name"]), ("Ahmed", ""))
        self.assertEqual(body["gender"], "Male")
        self.assertEqual(body["mobile"], "+917700000000")
        self.assertEqual(body["requested_course"], "Classical Arabic (Foss-ha) - Kids")
        self.assertEqual(body["branch"], "")  # الكورس مايتبعتش كفرع
        self.assertEqual(out[1], {"9": {"fajr_student_code": "FM-2026-ONL-000777"}})
        self.assertEqual(out[2], [])

    def test_full_name_in_one_box_is_split(self):
        out = self.run_php(f"out(fajr_entry_registration_data({php(dict(ENTRY, names='Ahmed Ali Khan'))}));")
        self.assertEqual((out[0]["first_name"], out[0]["last_name"]), ("Ahmed", "Ali Khan"))

    def test_existing_students_on_site_and_other_forms_are_left_alone(self):
        out = self.run_php(
            f"out(fajr_entry_registration_data({php(dict(ENTRY, qp_registered='yes'))}));"
            f" out(fajr_entry_registration_data({php(dict(ENTRY, dropdown_1='Somewhere'))}));"
            f" out(fajr_entry_registration_data({php(dict(ENTRY, email_1=''))}));"
            f" fajr_entry_register_online(71, {php(ENTRY)}, (object) array('id' => 9)); out($GLOBALS['posts']);"
            f" out(fajr_registration_form_data(4, {php(ENTRY)}));")
        self.assertEqual(out, [None, None, None, [], None])

    def test_new_on_site_visitor_goes_to_odoo_in_the_chosen_branch_with_the_admission_fields(self):
        data = dict(ENTRY, dropdown_1="DOK", names={"first_name": "Omar", "last_name": "Said"}, datetime_1="2012-04-05",
                    arabic_name="عمر سعيد", **{"country-list_1": "IN"})
        out = self.run_php(
            "$GLOBALS['users'][] = (object) array('ID' => 9, 'user_email' => 'ahmed@example.com');"
            f" out(fajr_entry_registration_data({php(data)})['branch']);"
            f" out(fajr_entry_registration_data({php(dict(data, dropdown_1='Nasr City Branch'))})['branch']);"
            f" out(fajr_entry_registration_data({php(dict(data, dropdown_1='المعادي'))})['branch']);"
            " $GLOBALS['replies'][] = array(200, array('status' => 'onsite', 'odoo' => array('success' => true,"
            " 'already_existed' => false, 'student_code' => 'FM-2026-DOK-000001')));"
            f" fajr_entry_register_online(72, {php(data)}, (object) array('id' => 8)); out($GLOBALS['posts'][0]['body']);")
        self.assertEqual(out[:3], ["DOK", "NCR", "MAD"])
        body = out[3]
        self.assertEqual((body["study_mode"], body["branch"]), ("On-site", "DOK"))
        self.assertEqual((body["first_name"], body["last_name"], body["arabic_name"]), ("Omar", "Said", "عمر سعيد"))
        self.assertEqual((body["birth_date"], body["nationality"], body["gender"]), ("2012-04-05", "IN", "Male"))

    def test_queue_retry_maps_a_form_8_entry(self):
        out = self.run_php(
            f"$GLOBALS['entries'][70] = array(8, {php(ENTRY)}, '2026-12-21 10:00:00');"
            " fajr_odoo_queue_add(70, 8, 'odoo_failed'); $q = fajr_odoo_queue(); $q[70]['next'] = 0; fajr_odoo_queue_save($q);"
            " $GLOBALS['replies'][] = array(200, array('status' => 'created', 'notified' => true,"
            " 'odoo' => array('success' => true, 'student_code' => 'FM-9')));"
            " fajr_odoo_queue_run(); out($GLOBALS['posts'][0]['body']['study_mode']); out(fajr_odoo_queue()[70]['state']);"
            " out(fajr_odoo_backfill('2026-12-01'));")
        self.assertEqual(out, ["Online", "done", 2])  # الاستكمال: 55 و56 (فورم 5)، و70 خلص قبل كده


def php(value):
    """قيمة بايثون -> تعبير PHP"""
    return f"json_decode({json.dumps(json.dumps(value))}, true)"


if __name__ == "__main__":
    unittest.main()


@unittest.skipUnless(shutil.which("php"), "php is not installed")
class PassportReadTests(unittest.TestCase):
    """تعبئة البيانات من صورة الجواز: ووردبريس بيوصّل الصورة لخدمة القراءة ويرجع الحقول المسموحة بس"""

    def run_php(self, body, ocr="https://ocr.test"):
        prelude = (f"define('FAJR_OCR_URL', '{ocr}');\n"
                   "function check_ajax_referer($a, $k) { return true; }\n"
                   "function sanitize_file_name($v) { return preg_replace('/[^A-Za-z0-9._-]/', '', $v); }\n"
                   "function wp_unslash($v) { return $v; }\n"
                   "class Sent extends Exception {}\n"
                   "function wp_send_json($v) { $GLOBALS['sent'] = $v; throw new Sent(); }\n"
                   "function call() { try { fajr_passport_ajax(); } catch (Sent $e) {} return $GLOBALS['sent']; }\n")
        with tempfile.TemporaryDirectory() as tmp:
            case = os.path.join(tmp, "case.php")
            with open(case, "w", encoding="utf-8") as handle:
                handle.write(STUBS + prelude + f"require {SNIPPET!r};\n" + body + "\n")
            result = subprocess.run(["php", case], capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        return [json.loads(line) for line in result.stdout.strip().splitlines()]

    def test_forwards_the_image_and_returns_only_the_read_fields(self):
        out = self.run_php(
            "$_SERVER['REMOTE_ADDR'] = '1.2.3.4'; $_POST = array('data' => 'data:image/jpeg;base64,' . base64_encode('img'), 'name' => 'p.jpg');"
            " $GLOBALS['replies'][] = array(200, array('status' => 'ok', 'number' => 'L898902C3', 'birth_date' => '1974-08-12',"
            " 'expiry_date' => '2012-04-15', 'sex' => 'Female', 'surname' => 'Eriksson', 'given_names' => 'Anna Maria', 'extra' => 'x'));"
            " out(call()); out($GLOBALS['posts'][0]);")
        self.assertEqual(out[0], {"status": "ok", "number": "L898902C3", "birth_date": "1974-08-12", "expiry_date": "2012-04-15",
                                  "sex": "Female", "surname": "Eriksson", "given_names": "Anna Maria"})
        self.assertEqual(out[1]["url"], "https://ocr.test/read")
        self.assertEqual(out[1]["body"], {"data": "aW1n", "name": "p.jpg"})

    def test_wordpress_waits_45_seconds_for_the_local_service(self):
        with open(SNIPPET, encoding="utf-8") as handle:
            text = handle.read()
        call = text[text.index("FAJR_OCR_URL, '/') . '/read'"):]
        self.assertIn("'timeout' => 45,", call[:300])               # كانت 75 لإيقاظ Render

    def test_render_no_longer_runs_the_reader(self):
        with open(os.path.join(ROOT, "render.yaml"), encoding="utf-8") as handle:
            self.assertNotIn("name: fajr-ocr", handle.read())

    def test_local_service_is_not_woken_from_the_browser(self):
        script = ("function admin_url($p = '') { return $p; } function wp_create_nonce($a) { return 'n'; }"
                  " $GLOBALS['fajr_passport_on_page'] = true; ob_start(); fajr_passport_script(); out(ob_get_clean());")
        local = self.run_php(script, ocr="http://127.0.0.1:8100")[0]
        self.assertIn('"ocr":""', local)                  # متصفح الطالب لا يرى عنوان الخدمة المحلية
        self.assertIn("if(C.ocr){", local)
        remote = self.run_php(script, ocr="https://fajr-ocr.onrender.com")[0]
        self.assertIn('"ocr":"https:\\/\\/fajr-ocr.onrender.com"', remote)

    def test_unreadable_limit_and_off(self):
        out = self.run_php(
            "$_SERVER['REMOTE_ADDR'] = '1.2.3.4'; $_POST = array('data' => base64_encode('img'), 'name' => 'p.jpg');"
            " $GLOBALS['replies'][] = array(200, array('status' => 'unreadable')); out(call());"
            " $GLOBALS['transients']['fajr_pp_' . md5('1.2.3.4')] = 10; out(call()); out(count($GLOBALS['posts']));")
        self.assertEqual(out, [{"status": "unreadable"}, {"status": "limit"}, 1])
        self.assertEqual(self.run_php("$_POST = array('data' => 'x'); out(call());", ocr=""), [{"status": "off"}])


PASSPORT_DOM = r"""
const vm = require('vm');
function El(tag, attrs) { this.tag = tag; this.attrs = attrs || {}; this.children = []; this.parentNode = null;
  this.style = {}; this.value = ''; this.className = this.attrs['class'] || ''; this.textContent = '';
  this.name = this.attrs.name || ''; this.type = this.attrs.type || ''; }
El.prototype.appendChild = function (c) { if (c.parentNode) c.parentNode.removeChild(c); c.parentNode = this; this.children.push(c); return c; };
El.prototype.removeChild = function (c) { this.children = this.children.filter(x => x !== c); c.parentNode = null; return c; };
El.prototype.matches = function (sel) {
  return sel.split(',').some(one => { one = one.trim();
    if (one[0] === '.') return (' ' + this.className + ' ').includes(' ' + one.slice(1) + ' ');
    const m = one.match(/^\[([\w-]+)="(.*)"\]$/); if (m) return m[1] === 'name' ? this.name === m[2] : this.attrs[m[1]] === m[2];
    return this.tag === one; }); };
El.prototype.closest = function (sel) { for (let e = this; e && e.matches; e = e.parentNode) if (e.matches(sel)) return e; return null; };
El.prototype.querySelector = function (sel) { for (const c of this.children) { if (c.matches(sel)) return c; const f = c.querySelector(sel); if (f) return f; } return null; };
El.prototype.querySelectorAll = function () { return []; };
El.prototype.dispatchEvent = function () {};
const body = new El('body'), listeners = [];
const document = { body, createElement: t => new El(t), addEventListener: (t, f) => listeners.push(f),
  contains: e => { for (; e; e = e.parentNode) if (e === body) return true; return false; } };
const form = body.appendChild(new El('form'));
let group = form.appendChild(new El('div', {'class': 'ff-el-group', 'data-name': 'Passport_Copy'}));
const input = group.appendChild(new El('input', {type: 'file', name: 'Passport_Copy[]'}));
input.files = [{type: 'application/pdf', size: 10}];
const number = form.appendChild(new El('input', {name: 'passport_no'}));
let answer, afterChange;
const sent = [];
const sandbox = { document, console, Event: function () {}, FormData: function () { this.append = (k, v, n) => sent.push([k, typeof v === 'object' ? 'blob' : v, n || null]); },
  FileReader: function () { this.readAsDataURL = () => { this.result = 'data:application/pdf;base64,eA=='; this.onload(); }; },
  fetch: (url) => url.includes('/health') ? Promise.resolve() : Promise.resolve({json: () => answer}) };
vm.runInNewContext(SCRIPT, sandbox);
function run(res, change) {
  answer = res; afterChange = change; group.appendChild(input);
  listeners.forEach(f => f({target: input}));
  const before = (group.querySelector('.fajr-pp-note') || {}).textContent;
  afterChange();
  return new Promise(r => setTimeout(r, 20)).then(() => {
    const n = form.querySelector('.fajr-pp-note'); return {before, text: n && n.textContent, color: n && n.style.color,
      inPage: !!n && document.contains(n), number: number.value}; });
}
(async () => {
  const out = [];
  out.push(await run({status: 'ok', number: 'L898902C3'}, () => group.removeChild(input)));   // Fluent Forms يفصل حقل الملف
  number.value = ''; form.querySelector('.fajr-pp-note').parentNode.removeChild(form.querySelector('.fajr-pp-note'));
  out.push(await run({status: 'unreadable'}, () => group.removeChild(input)));
  out.push(await run({status: 'ok', number: 'X1'}, () => {                               // استبدال المجموعة كلها
    form.removeChild(group); group = form.appendChild(new El('div', {'class': 'ff-el-group', 'data-name': 'Passport_Copy'})); }));
  out.push(sent.filter(x => x[0] !== 'nonce'));
  console.log(JSON.stringify(out));
})();
"""


@unittest.skipUnless(shutil.which("node"), "node is not installed")
class PassportNoteTests(unittest.TestCase):
    """رسالة النجاح أو الفشل تظهر تحت حقل الجواز حتى لو استبدل Fluent Forms حقل الملف بعد رفعه"""

    def test_note_survives_the_file_input_being_detached(self):
        with open(SNIPPET, encoding="utf-8") as handle:
            text = handle.read()
        start = text.index("<script>\n(function(){\nvar C=")
        script = text[start + len("<script>"):text.index("</script>", start)]
        config = json.dumps({"ajax": "/wp-admin/admin-ajax.php", "nonce": "n", "ocr": "https://ocr.test", "field": "Passport_Copy"})
        script = script.replace("<?php echo wp_json_encode($config); ?>", config)
        self.assertNotIn("<?php", script)
        result = subprocess.run(["node", "-e", "const SCRIPT = " + json.dumps(script) + ";\n" + PASSPORT_DOM],
                                capture_output=True, text=True, timeout=30)
        self.assertEqual(result.returncode, 0, result.stderr)
        filled, failed, regrouped, sent = json.loads(result.stdout)
        # الصورة تُرسل ملفاً (multipart) لا نصاً base64: ModSecurity يرفض الطلب النصي فوق 1 ميجا
        self.assertEqual(sent[:2], [["action", "fajr_passport_read", None], ["file", "blob", "passport.pdf"]])
        self.assertNotIn("data", [k for k, _v, _n in sent])
        self.assertTrue(filled["before"].startswith("Reading your passport"))
        self.assertTrue(filled["text"].startswith("✔ We filled 1 field(s)"), filled)
        self.assertEqual((filled["color"], filled["inPage"], filled["number"]), ("#1e7d32", True, "L898902C3"))
        self.assertTrue(failed["text"].startswith("We could not read the passport"), failed)
        self.assertEqual((failed["color"], failed["inPage"]), ("#b32d2e", True))
        self.assertTrue(regrouped["text"].startswith("✔ We filled 1 field(s)"), regrouped)
        self.assertTrue(regrouped["inPage"])


@unittest.skipUnless(shutil.which("php"), "php is not installed")
class ArabicNameTests(unittest.TestCase):
    run_php = OdooSyncQueueTests.run_php

    def test_arabic_letters_only(self):
        out = self.run_php(
            "out(array_map('fajr_is_arabic_name', array('أحمد حسن', 'عبد الله محمد-علي', 'Ahmed', 'أحمد Hassan', '', '123', '  ')));"
            " $form = (object) array('id' => 5);"
            " out($fajr_arabic_validate(array(), array('arabic_name' => 'Ahmed Hassan'), $form));"
            " out($fajr_arabic_validate(array(), array('arabic_name' => 'أحمد حسن'), $form));"
            " out($fajr_arabic_validate(array(), array('arabic_name' => 'Ahmed'), (object) array('id' => 4)));")
        self.assertEqual(out[0], [True, True, False, False, False, False, False])
        self.assertIn("Arabic letters", out[1]["arabic_name"]["fajr_arabic"])
        self.assertEqual(out[2], [])
        self.assertEqual(out[3], [])  # فورم تاني: مالناش دعوة


@unittest.skipUnless(shutil.which("php"), "php is not installed")
class CameraButtonTests(unittest.TestCase):
    run_php = OdooSyncQueueTests.run_php

    def test_hidden_camera_input_is_outside_the_form(self):
        # جوه الفورم Fluent Forms كان بيقع (max_file_count) ويوقف إظهار خانات On-site (1.15.0)
        out = self.run_php("function admin_url($p = '') { return $p; } function wp_create_nonce($a) { return 'n'; }"
                           " $GLOBALS['fajr_passport_on_page'] = true; ob_start(); fajr_camera_script(); out(ob_get_clean());")
        self.assertIn("document.body.appendChild(cam)", out[0])
        self.assertNotIn("group.appendChild(cam)", out[0])

    def test_passport_and_personal_photo_have_camera_buttons(self):
        out = self.run_php("$GLOBALS['fajr_passport_on_page'] = true; ob_start(); fajr_camera_script(); out(ob_get_clean());")
        self.assertIn('"Passport_Copy":"environment"', out[0])
        self.assertIn('"personal_photo":"user"', out[0])


SHRINK_PAGE = r"""
const { chromium } = require('playwright');
(async () => {
  const b = await chromium.launch(); const p = await b.newPage();
  await p.setContent('<form><div class="ff-el-group"><input type="file" name="personal_photo[]"></div>'
    + '<div class="ff-el-group"><input type="file" name="other"></div></form>');
  await p.evaluate(() => { window.got = []; document.querySelectorAll('input[type=file]').forEach(i =>
    i.addEventListener('change', () => window.got.push([i.name, i.files[0] ? i.files[0].type : '', i.files[0] ? i.files[0].size : 0]))); });
  await p.addScriptTag({content: SCRIPT});
  const run = (name, make) => p.evaluate(async ([name, make]) => {
    window.got = []; const input = document.querySelector('[name="' + name + '"]');
    const file = await (new Function('return (' + make + ')()'))();
    const dt = new DataTransfer(); dt.items.add(file); input.files = dt.files;
    input.dispatchEvent(new Event('change', {bubbles: true}));
    await new Promise(r => setTimeout(r, 3000));
    const note = input.closest('.ff-el-group').querySelector('.fajr-size-note');
    return {got: window.got, note: note ? note.textContent : '', left: input.files.length, size: file.size};
  }, [name, make.toString()]);
  const noise = async () => { const c = document.createElement('canvas'); c.width = c.height = 2600;
    const x = c.getContext('2d'), d = x.createImageData(2600, 2600);
    for (let i = 0; i < d.data.length; i++) d.data[i] = (i % 4 === 3) ? 255 : Math.random() * 255;
    x.putImageData(d, 0, 0); const blob = await new Promise(r => c.toBlob(r, 'image/png'));
    return new File([blob], 'camera.png', {type: 'image/png'}); };
  const out = {
    big: await run('personal_photo[]', noise),
    pdf: await run('personal_photo[]', async () => new File([new Uint8Array(3 * 1048576)], 'scan.pdf', {type: 'application/pdf'})),
    small: await run('personal_photo[]', async () => new File([new Uint8Array(1000)], 'small.jpg', {type: 'image/jpeg'})),
    other: await run('other', noise),
  };
  console.log(JSON.stringify(out)); await b.close();
})();
"""


def _has_playwright():
    if not shutil.which("node"):
        return False
    return subprocess.run(["node", "-e", "require('playwright')"], capture_output=True).returncode == 0


@unittest.skipUnless(_has_playwright(), "node with playwright is not installed")
class ShrinkUploadTests(unittest.TestCase):
    """الصورة الأكبر من حد الرفع في الخادم تُصغَّر في المتصفح قبل أن يرفعها Fluent Forms"""

    def test_large_photo_is_shrunk_and_unshrinkable_file_is_refused(self):
        with open(SNIPPET, encoding="utf-8") as handle:
            text = handle.read()
        start = text.index("<script>", text.index("function fajr_shrink_script"))
        script = text[start + len("<script>"):text.index("</script>", start)]
        limit = 2 * 1024 * 1024
        script = script.replace("<?php echo wp_json_encode($config); ?>",
                                json.dumps({"fields": ["personal_photo", "Passport_Copy"], "limit": limit}))
        self.assertNotIn("<?php", script)
        result = subprocess.run(["node", "-e", "const SCRIPT = " + json.dumps(script) + ";\n" + SHRINK_PAGE],
                                capture_output=True, text=True, timeout=120)
        self.assertEqual(result.returncode, 0, result.stderr)
        out = json.loads(result.stdout.strip().splitlines()[-1])
        big = out["big"]
        self.assertGreater(big["size"], limit)
        self.assertEqual(len(big["got"]), 1, big)                      # يصل حدث واحد فقط، بالملف المصغَّر
        name, kind, size = big["got"][0]
        self.assertEqual((name, kind), ("personal_photo[]", "image/jpeg"))
        self.assertLessEqual(size, limit * 0.9)
        self.assertEqual(big["note"], "")
        self.assertEqual(out["pdf"]["got"], [])                         # لا يصل إلى Fluent Forms
        self.assertEqual(out["pdf"]["left"], 0)
        self.assertIn("3.0 MB", out["pdf"]["note"])
        self.assertIn("2.0 MB", out["pdf"]["note"])
        self.assertEqual(out["small"]["got"], [["personal_photo[]", "image/jpeg", 1000]])
        self.assertEqual(out["other"]["got"][0][1], "image/png")        # خانة غير مدرجة: لا تُمس


@unittest.skipUnless(shutil.which("php") and shutil.which("curl"), "php or curl is not installed")
class PassportUploadTests(unittest.TestCase):
    """الصورة المرسلة ملفاً مرفوعاً (multipart) تصل إلى خدمة القراءة نصاً base64، كما كان الحقل data القديم"""

    def test_uploaded_file_is_forwarded(self):
        import socket
        import time
        prelude = ("define('FAJR_OCR_URL', 'https://ocr.test');\n"
                   "function check_ajax_referer($a, $k) { return true; }\n"
                   "function sanitize_file_name($v) { return preg_replace('/[^A-Za-z0-9._-]/', '', $v); }\n"
                   "function wp_unslash($v) { return $v; }\n"
                   "function wp_send_json($v) { echo json_encode(array('answer' => $v, 'posts' => $GLOBALS['posts'])); exit; }\n"
                   "$GLOBALS['replies'][] = array(200, array('status' => 'ok', 'number' => 'L898902C3'));\n")
        with tempfile.TemporaryDirectory() as tmp:
            router = os.path.join(tmp, "router.php")
            with open(router, "w", encoding="utf-8") as handle:
                handle.write(STUBS + prelude + f"require {SNIPPET!r};\n$_SERVER['REMOTE_ADDR'] = '1.2.3.4'; fajr_passport_ajax();\n")
            image = os.path.join(tmp, "p.jpg")
            with open(image, "wb") as handle:
                handle.write(b"\xff\xd8jpeg-bytes" * 100)
            with socket.socket() as sock:
                sock.bind(("127.0.0.1", 0))
                port = sock.getsockname()[1]
            server = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", router], cwd=tmp,
                                      stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            try:
                for _ in range(50):
                    try:
                        socket.create_connection(("127.0.0.1", port), timeout=0.2).close()
                        break
                    except OSError:
                        time.sleep(0.1)
                result = subprocess.run(["curl", "-s", "--noproxy", "*", "-F", "action=fajr_passport_read", "-F", "nonce=n",
                                         "-F", f"file=@{image};filename=passport.jpg;type=image/jpeg", f"http://127.0.0.1:{port}/"],
                                        capture_output=True, text=True, timeout=30)
            finally:
                server.terminate()
                server.wait(timeout=10)
        out = json.loads(result.stdout)
        self.assertEqual(out["answer"]["status"], "ok")
        import base64
        self.assertEqual(out["posts"][0]["body"], {"data": base64.b64encode(b"\xff\xd8jpeg-bytes" * 100).decode(), "name": "passport.jpg"})


class OcrDeployFilesTests(unittest.TestCase):
    """ملفات تثبيت خدمة قراءة الجواز على سيرفر المركز: محلية فقط، وبحدود الذاكرة والمعالج"""

    def test_service_is_local_and_limited(self):
        with open(os.path.join(ROOT, "ocr", "deploy", "fajr-ocr.service"), encoding="utf-8") as handle:
            unit = handle.read()
        self.assertIn("--bind 127.0.0.1:8100 --workers 1", unit)
        for line in ("MemoryMax=700M", "MemoryLimit=700M", "CPUQuota=100%", "User=fajrocr", "ProtectSystem=strict",
                     "EnvironmentFile=/etc/fajr-ocr.env"):
            self.assertIn(line, unit)

    @unittest.skipUnless(shutil.which("bash"), "bash is not installed")
    def test_install_script_parses_and_keeps_the_secret_out(self):
        path = os.path.join(ROOT, "ocr", "deploy", "install.sh")
        self.assertEqual(subprocess.run(["bash", "-n", path]).returncode, 0)
        with open(path, encoding="utf-8") as handle:
            text = handle.read()
        self.assertIn('chmod 600 "$ENV_FILE"', text)
        self.assertNotIn("echo $WEBHOOK_SECRET", text)
        self.assertIn("http://127.0.0.1:$PORT/health", text)
