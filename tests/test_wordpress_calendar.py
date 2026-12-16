"""
اختبارات التقويم الأكاديمي في إضافة فجر (wordpress/fajr-portal/includes/calendar.php):
البيانات الافتراضية، الشورت كود، التعايش مع سنيبت التقويم القديم، وحفظ تاب Calendar في الإدارة.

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
CALENDAR = os.path.join(ROOT, "wordpress", "fajr-portal", "includes", "calendar.php")

STUBS = r"""<?php
define('ABSPATH', '/');
$GLOBALS['hooks'] = array(); $GLOBALS['shortcodes'] = array(); $GLOBALS['options'] = array();
$GLOBALS['filters'] = array(); $GLOBALS['redirect'] = null;
function add_action($h, $cb, $p = 10, $n = 1) { $GLOBALS['hooks'][$h][] = $cb; }
function do_action($h) { foreach ($GLOBALS['hooks'][$h] ?? array() as $cb) { $cb(); } }
function add_filter($h, $cb, $p = 10, $n = 1) { $GLOBALS['filters'][$h][] = $cb; }
function apply_filters($h, $v, ...$args) { foreach ($GLOBALS['filters'][$h] ?? array() as $cb) { $v = $cb($v, ...$args); } return $v; }
function add_shortcode($tag, $cb) { $GLOBALS['shortcodes'][$tag] = $cb; }
function get_option($k, $d = false) { return array_key_exists($k, $GLOBALS['options']) ? $GLOBALS['options'][$k] : $d; }
function update_option($k, $v, $a = null) { $GLOBALS['options'][$k] = $v; return true; }
function home_url($p = '') { return 'https://fajr.com' . $p; }
function admin_url($p = '') { return 'https://fajr.com/wp-admin/' . $p; }
function current_time($f) { return '2027-05-01'; }
function wp_json_encode($v) { return json_encode($v); }
function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES); }
function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES); }
function esc_url($v) { return (string) $v; }
function esc_url_raw($v) { return (string) $v; }
function esc_textarea($v) { return htmlspecialchars((string) $v, ENT_QUOTES); }
function wp_unslash($v) { return $v; }
function sanitize_text_field($v) { return trim(strip_tags((string) $v)); }
function sanitize_textarea_field($v) { return trim(strip_tags((string) $v)); }
function sanitize_title($v) { return strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', (string) $v), '-')); }
function shortcode_atts($d, $a, $t = '') { return array_merge($d, (array) $a); }
function current_user_can($c) { return true; }
function check_admin_referer($a) { return true; }
function wp_nonce_field($a) { echo '<input type="hidden" name="_wpnonce" value="x">'; }
function wp_safe_redirect($u) { $GLOBALS['redirect'] = $u; throw new Exception('redirect'); }
function wp_die($m) { throw new Exception($m); }
function out($v) { echo json_encode($v, JSON_UNESCAPED_UNICODE), "\n"; }
"""


@unittest.skipUnless(shutil.which("php"), "php is not installed")
class CalendarTests(unittest.TestCase):
    def run_php(self, body, prelude=""):
        with tempfile.TemporaryDirectory() as tmp:
            case = os.path.join(tmp, "case.php")
            with open(case, "w", encoding="utf-8") as handle:
                handle.write(STUBS + prelude + f"\nrequire {CALENDAR!r};\n" + body + "\n")
            result = subprocess.run(["php", case], capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        return [json.loads(line) for line in result.stdout.strip().splitlines()]

    def test_defaults_are_the_snippet_dates(self):
        out = self.run_php("$e = fajr_pcal_events(); out(count($e)); out($e[0]);"
                           " out(fajr_pcal_course_dates('', 'ibn-hisham')); out(fajr_pcal_course_dates('x', 'nope'));")
        # 13 cycles + 11 activity days + 3 Thursdays + 2 holidays + 6 intensive courses
        self.assertEqual(out[0], 35)
        self.assertEqual(out[1]["title"], "Level Cycle 381")
        self.assertEqual(out[1]["url"], "https://fajr.com/classical-arabic-foss-ha-adults/")
        self.assertEqual(out[2], "December 18, 2027 – January 12, 2028")
        self.assertEqual(out[3], "x")

    def test_shortcodes_come_from_the_plugin_when_the_snippet_is_off(self):
        out = self.run_php("do_action('init'); out(array_keys($GLOBALS['shortcodes']));"
                           " out(apply_filters('fajr_course_dates', '', 'sibawih-1'));"
                           " $html = $GLOBALS['shortcodes']['fajr_calendar'](); out(strpos($html, 'Level Cycle 381') !== false);"
                           " $up = $GLOBALS['shortcodes']['fajr_upcoming'](array('count' => 2)); out(substr_count($up, 'fu-card '));")
        self.assertEqual(out[0], ["fajr_calendar", "fajr_upcoming"])
        self.assertEqual(out[1], "July 17 – 28, 2027")
        self.assertTrue(out[2])
        self.assertEqual(out[3], 2)

    def test_the_old_snippet_keeps_its_shortcodes_until_it_is_turned_off(self):
        out = self.run_php("do_action('init'); out(array_keys($GLOBALS['shortcodes'])); out(fajr_pcal_snippet_active());"
                           " ob_start(); fajr_pcal_admin_tab(); out(strpos(ob_get_clean(), 'Copy the dates from the snippet') !== false);"
                           " $_POST = array('import' => '1');"
                           " try { fajr_pcal_save(); } catch (Throwable $e) {}"
                           " out($GLOBALS['options']['fajr_calendar']['events']); out(count($GLOBALS['options']['fajr_calendar']['cycles']));",
                           prelude="function fajr_calendar_data() { return array('cycles' => array(array(1, '2027-01-01', '2027-01-20', '', array())),"
                                   " 'events' => array(array('Trip', '2027-02-01', '2027-02-01', '/trip/', 'Note'))); }\n")
        self.assertEqual(out[0], [])
        self.assertTrue(out[1])
        self.assertTrue(out[2])
        self.assertEqual(out[3], [["Trip", "2027-02-01", "2027-02-01", "/trip/", "Note"]])
        self.assertEqual(out[4], 1)

    def test_saving_the_admin_form(self):
        post = {
            "events": {
                "0": {"title": "Trip to Alexandria", "s": "2027-08-06", "e": "", "url": "trip-to-alexandria/", "note": "Day trip."},
                "1": {"title": "Bad dates", "s": "2027-08-10", "e": "2027-08-01", "url": "", "note": ""},
                "1005": {"title": "", "s": "2027-08-10", "e": "", "url": "", "note": ""},
                "1006": {"title": "Open day", "s": "2027-06-01", "e": "2027-06-02", "url": "javascript:alert(1)", "note": ""},
            },
            "cycles": {
                "0": {"n": "394", "s": "2028-01-10", "e": "2028-02-01", "a": "2028-01-28", "none": "1", "w": "2028-01-13 ,2028-01-20 x"},
            },
            "breaks": {"0": {"title": "Eid", "s": "2027-05-15", "e": "2027-05-19"}},
            "programs": {
                "0": {"slug": "Sibawih 1", "title": "Sibawih I", "levels": "2 levels",
                      "p": "2027-07-31 2027-08-11\n2027-07-17 → 2027-07-28\n", "url": "/sibawih/"},
                "1": {"slug": "x", "title": "No dates", "levels": "", "p": "", "url": ""},
            },
            "links": {"cycle": "/fus-ha/", "activity": ""},
        }
        out = self.run_php(f"$_POST = json_decode({json.dumps(json.dumps(post))}, true);"
                           " try { fajr_pcal_save(); } catch (Throwable $e) {}"
                           " $d = $GLOBALS['options']['fajr_calendar']; out($d); out(urldecode($GLOBALS['redirect']));")
        data, redirect = out
        self.assertEqual(data["events"], [
            ["Open day", "2027-06-01", "2027-06-02", "", ""],
            ["Trip to Alexandria", "2027-08-06", "2027-08-06", "/trip-to-alexandria/", "Day trip."],
        ])
        self.assertEqual(data["cycles"], [[394, "2028-01-10", "2028-02-01", "none", ["2028-01-13", "2028-01-20"]]])
        self.assertEqual(data["breaks"], [["Eid", "2027-05-15", "2027-05-19"]])
        self.assertEqual(data["programs"], [["sibawih-1", "Sibawih I", "2 levels",
                                             [["2027-07-17", "2027-07-28"], ["2027-07-31", "2027-08-11"]], "/sibawih/"]])
        self.assertEqual(data["links"], {"cycle": "/fus-ha/", "activity": ""})
        self.assertIn("Calendar saved.", redirect)
        self.assertIn('Event "Bad dates": the end date is before the start date.', redirect)
        self.assertIn('Intensive course "No dates": add at least one level', redirect)
        self.assertTrue(redirect.startswith("https://fajr.com/wp-admin/admin.php?page=fajr-portal&tab=calendar"))

    def test_saved_calendar_is_what_the_site_shows(self):
        out = self.run_php("$GLOBALS['options']['fajr_calendar'] = array('cycles' => array(), 'breaks' => array(), 'programs' => array(),"
                           " 'events' => array(array('Trip', '2027-08-06', '2027-08-06', 'https://maps.example/x', '')),"
                           " 'links' => array('cycle' => '', 'activity' => ''));"
                           " out(fajr_pcal_events());"
                           " $GLOBALS['options']['fajr_calendar']['events'] = array(); out(fajr_pcal_shortcode());")
        self.assertEqual(out[0], [{"t": "event", "title": "Trip", "s": "2027-08-06", "e": "2027-08-06", "note": "",
                                   "url": "https://maps.example/x"}])
        self.assertIn("published soon", out[1])

    def test_admin_tab_lists_the_rows(self):
        out = self.run_php("ob_start(); fajr_pcal_admin_tab(); $h = ob_get_clean();"
                           " out(array(substr_count($h, 'name=\"cycles['), strpos($h, 'Copy the dates') !== false,"
                           " strpos($h, 'value=\"394\"') !== false, strpos($h, 'fajr-pcal-past') !== false));")
        cycles_inputs, import_box, next_cycle, past = out[0]
        self.assertEqual(cycles_inputs, (13 + 1) * 6)  # 13 cycles + the "add" template, 6 fields each
        self.assertFalse(import_box)
        self.assertTrue(next_cycle)
        self.assertTrue(past)


if __name__ == "__main__":
    unittest.main()
