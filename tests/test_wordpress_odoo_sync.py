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


def php(value):
    """قيمة بايثون -> تعبير PHP"""
    return f"json_decode({json.dumps(json.dumps(value))}, true)"


if __name__ == "__main__":
    unittest.main()
