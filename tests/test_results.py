"""
اختبارات نتائج الطلاب بالكود: results_service.py و /results/* في app.py و includes/results.php في الإضافة.

التشغيل من مجلد المشروع:
    python -m unittest discover -s tests -v
"""
import json
import os
import shutil
import subprocess
import sys
import tempfile
import unittest
from unittest import mock

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, os.path.join(ROOT, "tests"))
sys.path.insert(0, ROOT)

import test_webhook  # noqa: E402,F401  (متغيرات البيئة الوهمية واستبدال sib_api_v3_sdk قبل app)
import app as A  # noqa: E402
import results_service as R  # noqa: E402

SNAPSHOT = {
    "title": "Students Results",
    "columns": ["اسم الطالب", "رقم الطالب", "كود الطالب", "المستوى", "المجموع"],
    "code_columns": ["كود الطالب", "رقم الطالب"],
    "rows": [
        ["Student A", "033078", "FM-2025-NCR-033078", "3", 148.5],
        ["Student A", "033078", "FM-2025-NCR-033078", "2", "140"],
        ["Student B", "", "MA-2026-ONL-037774", "1", "120"],
        ["Student C", "", "FM-2024-DOK-000512", "4", "99"],
        ["Student D", "", "MA-2024-MAD-000512", "4", "88"],
    ],
}


class ResultsTestCase(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.mkdtemp()
        self.file = mock.patch.object(R, "RESULTS_FILE", os.path.join(self.tmp, "results.json"))
        self.file.start()
        R._states.clear()
        A._results_hits.clear()

    def tearDown(self):
        self.file.stop()
        shutil.rmtree(self.tmp, ignore_errors=True)


class ResultsServiceTests(ResultsTestCase):
    def test_lookup_by_full_code_number_and_arabic_digits(self):
        R.save_snapshot(R.parse_snapshot(SNAPSHOT))
        full = R.lookup(" fm-2025-ncr-033078 ")
        self.assertEqual(full["status"], "ok")
        self.assertEqual(len(full["rows"]), 2)
        self.assertEqual(full["rows"][0][4], "148.5")
        self.assertEqual(R.lookup("33078")["rows"], full["rows"])
        self.assertEqual(R.lookup("٠٣٣٠٧٨")["rows"], full["rows"])
        self.assertEqual(R.lookup("037774")["rows"][0][0], "Student B")  # من الكود الكامل بس (مفيش خانة رقم)

    def test_full_code_in_another_format_falls_back_to_its_number(self):
        # الكود في الجدول مكتوب بشكل غير Odoo: الطالب بيكتب كوده من Odoo فبيلاقي نتيجته بالرقم
        R.save_snapshot(R.parse_snapshot(SNAPSHOT))
        self.assertEqual(R.lookup("MA-2025-[BRO4] NCR-033078")["rows"], R.lookup("033078")["rows"])
        self.assertEqual(R.lookup("XX-000512")["status"], "several")  # الرقم لطالبين: لازم الكود زي الجدول
        self.assertEqual(R.lookup("FM-2025-NCR-099999")["status"], "not_found")

    def test_shared_number_needs_the_full_code(self):
        R.save_snapshot(R.parse_snapshot(SNAPSHOT))
        self.assertEqual(R.lookup("512")["status"], "several")
        self.assertEqual(R.lookup("MA-2024-MAD-000512")["rows"][0][0], "Student D")
        self.assertEqual(R.lookup("999999")["status"], "not_found")
        self.assertEqual(R.lookup("ab")["status"], "not_found")

    def test_no_snapshot_is_unavailable_and_asks_wordpress_once(self):
        with mock.patch.object(R.requests, "get", side_effect=R.requests.RequestException("down")) as get:
            self.assertEqual(R.lookup("033078", "s3cret")["status"], "unavailable")
            self.assertEqual(R.lookup("033078", "s3cret")["status"], "unavailable")
        self.assertEqual(get.call_count, 1)  # مرة كل 5 دقايق بالكتير
        self.assertEqual(get.call_args.kwargs["headers"], {"X-Webhook-Token": "s3cret"})

    def test_pull_from_wordpress_after_restart(self):
        reply = mock.Mock(status_code=200, json=mock.Mock(return_value=SNAPSHOT))
        with mock.patch.object(R.requests, "get", return_value=reply):
            self.assertEqual(R.lookup("037774", "s3cret")["status"], "ok")
        self.assertTrue(os.path.exists(R.RESULTS_FILE))

    def test_other_worker_sees_a_new_copy(self):
        R.save_snapshot(R.parse_snapshot(SNAPSHOT))
        self.assertEqual(R.lookup("037774")["status"], "ok")
        changed = dict(SNAPSHOT, rows=SNAPSHOT["rows"][:2])
        data = R.parse_snapshot(changed)
        with open(R.RESULTS_FILE, "w", encoding="utf-8") as handle:  # worker تاني كتب نسخة جديدة
            json.dump(data, handle)
        os.utime(R.RESULTS_FILE, (1, 2_000_000_000))
        self.assertEqual(R.lookup("037774")["status"], "not_found")

    def test_tables_are_kept_apart(self):
        # جدول أماكن المجموعات (classes) في ملف لوحده، ومايلخبطش النتائج
        classes = {"title": "Classes", "columns": ["المستوى", "رقم الطالب", "الاسم", "الفصل", "الموعد"],
                   "code_columns": ["كود الطالب", "رقم الطالب"], "rows": [["3", "37774", "Student B", "Room 4", "9:00"]]}
        R.save_snapshot(R.parse_snapshot(SNAPSHOT))
        R.save_snapshot(R.parse_snapshot(classes), "classes")
        self.assertEqual(R.lookup("037774", name="classes")["rows"], [["3", "37774", "Student B", "Room 4", "9:00"]])
        self.assertEqual(R.lookup("033078", name="classes")["status"], "not_found")
        self.assertEqual(R.lookup("037774")["rows"][0][0], "Student B")  # النتائج زي ما هي
        self.assertTrue(os.path.exists(os.path.join(self.tmp, "fajr-classes.json")))
        self.assertEqual(R.lookup("037774", name="../x")["status"], "not_found")

    def test_bad_snapshots_are_rejected(self):
        for change in ({"columns": []}, {"code_columns": ["X"]}, {"rows": [["a"]]}, {"rows": "x"}):
            with self.assertRaises(R.ResultsInputError, msg=change):
                R.parse_snapshot(dict(SNAPSHOT, **change))
        self.assertRaises(R.ResultsInputError, R.parse_snapshot, None)


class ResultsEndpointTests(ResultsTestCase):
    def setUp(self):
        super().setUp()
        self.client = A.app.test_client()

    def test_publish_needs_the_secret_then_lookup_works_from_the_site(self):
        self.assertEqual(self.client.post("/results/publish", json=SNAPSHOT).status_code, 403)
        published = self.client.post("/results/publish", json=SNAPSHOT, headers={"X-Webhook-Token": "s3cret"})
        self.assertEqual(published.status_code, 200)
        self.assertEqual(published.get_json(), {"status": "ok", "rows": 5, "codes": 5,
                                                "published_at": published.get_json()["published_at"]})
        found = self.client.get("/results/lookup?code=033078", headers={"Origin": "https://fajr.com"})
        self.assertEqual(found.get_json()["status"], "ok")
        self.assertEqual(found.headers["Access-Control-Allow-Origin"], "https://fajr.com")
        other = self.client.get("/results/lookup?code=033078", headers={"Origin": "https://evil.example"})
        self.assertNotIn("Access-Control-Allow-Origin", other.headers)

    def test_classes_table_has_its_own_lookup(self):
        classes = dict(SNAPSHOT, set="classes", rows=SNAPSHOT["rows"][2:3])
        self.assertEqual(self.client.post("/results/publish", json=classes, headers={"X-Webhook-Token": "s3cret"}).status_code, 200)
        self.assertEqual(self.client.get("/results/lookup?set=classes&code=037774").get_json()["status"], "ok")
        self.assertEqual(self.client.get("/results/lookup?set=classes&code=033078").get_json()["status"], "not_found")
        bad = self.client.post("/results/publish", json=dict(SNAPSHOT, set="../x"), headers={"X-Webhook-Token": "s3cret"})
        self.assertEqual(bad.status_code, 400)

    def test_bad_snapshot_is_400(self):
        reply = self.client.post("/results/publish", json={"columns": []}, headers={"X-Webhook-Token": "s3cret"})
        self.assertEqual(reply.status_code, 400)

    def test_too_many_lookups_from_one_ip(self):
        R.save_snapshot(R.parse_snapshot(SNAPSHOT))
        codes = [self.client.get("/results/lookup?code=1", environ_base={"REMOTE_ADDR": "1.2.3.4"}).status_code
                 for _ in range(A.RESULTS_MAX_LOOKUPS + 1)]
        self.assertEqual(codes[-1], 429)
        self.assertEqual(set(codes[:-1]), {200})
        other = self.client.get("/results/lookup?code=1", environ_base={"REMOTE_ADDR": "5.6.7.8"})
        self.assertEqual(other.status_code, 200)

    def test_no_copy_yet_is_503(self):
        with mock.patch.object(R.requests, "get", side_effect=R.requests.RequestException("down")):
            self.assertEqual(self.client.get("/results/lookup?code=033078").status_code, 503)


PHP_STUBS = r"""<?php
define('ABSPATH', '/'); define('ARRAY_N', 'ARRAY_N'); define('HOUR_IN_SECONDS', 3600); define('MINUTE_IN_SECONDS', 60);
define('FAJR_WEBHOOK_SECRET', 's3cret');
$GLOBALS['options'] = array(); $GLOBALS['posts'] = array(); $GLOBALS['reply'] = array('code' => 200, 'body' => '{"status":"ok","rows":3,"codes":2}');
function add_action() {} function add_filter() {} function add_shortcode() {}
function get_option($k, $d = false) { return isset($GLOBALS['options'][$k]) ? $GLOBALS['options'][$k] : $d; }
function update_option($k, $v, $a = null) { $GLOBALS['options'][$k] = $v; }
function wp_json_encode($v) { return json_encode($v, JSON_UNESCAPED_UNICODE); }
function wp_remote_post($url, $args) { $GLOBALS['posts'][] = array($url, json_decode($args['body'], true), $args['headers']); return $GLOBALS['reply']; }
function is_wp_error($v) { return false; }
function wp_remote_retrieve_response_code($r) { return $r['code']; }
function wp_remote_retrieve_body($r) { return $r['body']; }
function shortcode_atts($d, $a) { return array_merge($d, (array) $a); }
function esc_html($v) { return htmlspecialchars((string) $v); } function esc_attr($v) { return htmlspecialchars((string) $v); }
class FakeWpdb {
    public $prefix = 'wp_'; public $queries = array();
    function prepare($q) { $a = func_get_args(); array_shift($a); return vsprintf(str_replace('%d', '%d', $q), $a); }
    function get_row($q) { return (object) array('title' => 'Students Results', 'mysql_table_name' => 'wp_wpdatatable_33'); }
    function get_results($q, $mode = null) {
        $this->queries[] = $q;
        if (strpos($q, 'wpdatatables_columns') !== false) {
            return array(
                (object) array('orig_header' => 'wdt_ID', 'display_header' => 'wdt_ID', 'visible' => '0'),
                (object) array('orig_header' => 'name', 'display_header' => 'اسم الطالب', 'visible' => '1'),
                (object) array('orig_header' => 'secret', 'display_header' => 'Notes', 'visible' => '0'),
                (object) array('orig_header' => 'code', 'display_header' => 'كود الطالب', 'visible' => '0'),
                (object) array('orig_header' => 'total', 'display_header' => 'المجموع', 'visible' => '1'),
            );
        }
        return array(array('A', 'FM-2025-NCR-033078', '148'), array('B', 'MA-2026-ONL-037774', '120'), array('C', 'X-3', '1'));
    }
}
$GLOBALS['wpdb'] = new FakeWpdb();
function fajr_portal_service_url($path) { return 'https://fajr-autom.onrender.com' . $path; }
"""


@unittest.skipUnless(shutil.which("php"), "php is not installed")
class ResultsPluginTests(unittest.TestCase):
    def run_php(self, body):
        module = os.path.join(ROOT, "wordpress", "fajr-portal", "includes", "results.php")
        with tempfile.TemporaryDirectory() as tmp:
            path = os.path.join(tmp, "case.php")
            with open(path, "w", encoding="utf-8") as handle:
                handle.write(PHP_STUBS + f"require {module!r};\n" + body + "\n")
            result = subprocess.run(["php", path], capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        return json.loads(result.stdout.strip().splitlines()[-1])

    def test_snapshot_skips_hidden_and_wdt_columns_but_keeps_the_code(self):
        out = self.run_php("echo json_encode(array(fajr_results_snapshot(), $GLOBALS['wpdb']->queries), JSON_UNESCAPED_UNICODE);")
        snap, queries = out
        self.assertEqual(snap["columns"], ["اسم الطالب", "كود الطالب", "المجموع"])  # الكود مخفي في الجدول بس لازم
        self.assertEqual(snap["code_columns"], ["كود الطالب", "رقم الطالب"])
        self.assertIn("SELECT `name`, `code`, `total` FROM `wp_wpdatatable_33`", queries[-1])
        # الخدمة بتقبل النسخة زي ما هي
        self.assertEqual(R.parse_snapshot(snap)["code_index"], [1])

    def test_publish_sends_once_until_the_table_changes(self):
        out = self.run_php("$a = fajr_results_publish(); $b = fajr_results_publish(); $c = fajr_results_publish(true);"
                           " echo json_encode(array($a, $b, $c, count($GLOBALS['posts']), $GLOBALS['posts'][0][0],"
                           " $GLOBALS['posts'][0][2]['X-Webhook-Token'], $GLOBALS['options']['fajr_results_state']['rows']));")
        self.assertEqual(out[0], [True, "3 result rows sent (2 student codes)."])
        self.assertEqual(out[1], [True, "No change since the last copy."])
        self.assertEqual(out[3], 2)
        self.assertEqual(out[4], "https://fajr-autom.onrender.com/results/publish")
        self.assertEqual(out[5], "s3cret")
        self.assertEqual(out[6], 3)

    def test_rejected_copy_is_reported(self):
        out = self.run_php("$GLOBALS['reply'] = array('code' => 400, 'body' => '{\"message\":\"bad_rows\"}');"
                           " echo json_encode(array(fajr_results_publish(), $GLOBALS['options']['fajr_results_state']['error']));")
        self.assertEqual(out[0], [False, "The results service did not take the copy (bad_rows)."])
        self.assertEqual(out[1], "bad_rows")

    def test_classes_box_and_publishing_every_table(self):
        out = self.run_php("$box = fajr_results_shortcode(array('set' => 'classes', 'placeholder' => 'Student number - رقم الطالب'));"
                           " $all = fajr_results_publish_all(true);"
                           " echo json_encode(array($box, $all, array_map(function ($p) { return $p[1]['set']; }, $GLOBALS['posts']),"
                           " array_keys($GLOBALS['options'])), JSON_UNESCAPED_UNICODE);")
        box, published, sets, options = out
        self.assertIn('onrender.com\\/results\\/lookup?set=classes"', box)
        self.assertIn("Student number - رقم الطالب", box)
        self.assertIn("Nothing found for this code", box)
        self.assertNotIn("<h3>", box)
        self.assertTrue(published[0])
        self.assertEqual(sets, ["results", "classes"])
        self.assertEqual(sorted(options), ["fajr_results_state", "fajr_results_state_classes"])

    def test_search_box_is_static_and_asks_the_service(self):
        out = self.run_php("echo json_encode(fajr_results_shortcode());")
        self.assertIn('"https:\\/\\/fajr-autom.onrender.com\\/results\\/lookup"', out)
        self.assertNotIn("nonce", out)  # الصفحة بتتخزن في الكاش
        self.assertNotIn("admin-ajax", out)  # البحث مابيعديش على PHP
        self.assertIn('placeholder="Student code - كود الطالب"', out)
        self.assertNotIn("number", out.split("<script>")[0])
