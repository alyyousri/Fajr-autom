"""
اختبارات إضافة ووردبريس Fajr Student Portal: البناء (tools/build_plugin.py)، تحميل الوحدات، الإيقاف لو السنيبتات
القديمة شغالة، والتحديث التلقائي من إصدارات GitHub.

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
import zipfile

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, os.path.join(ROOT, "tools"))

import build_plugin  # noqa: E402

STUBS = r"""<?php
define('ABSPATH', '/');
define('HOUR_IN_SECONDS', 3600);
$GLOBALS['hooks'] = array(); $GLOBALS['shortcodes'] = array(); $GLOBALS['transients'] = array();
$GLOBALS['http'] = array(); $GLOBALS['reply'] = null;
function plugin_basename($f) { return 'fajr-portal/fajr-portal.php'; }
function add_action($h, $cb, $p = 10, $n = 1) { $GLOBALS['hooks'][] = array($h, $p); }
function add_filter($h, $cb, $p = 10, $n = 1) { $GLOBALS['hooks'][] = array($h, $p); }
function add_shortcode($tag, $cb) { $GLOBALS['shortcodes'][] = $tag; }
function get_site_transient($k) { return isset($GLOBALS['transients'][$k]) ? $GLOBALS['transients'][$k][0] : false; }
function set_site_transient($k, $v, $ttl) { $GLOBALS['transients'][$k] = array($v, $ttl); return true; }
function wp_remote_get($url, $args) { $GLOBALS['http'][] = $url; return $GLOBALS['reply']; }
function is_wp_error($v) { return $v === null; }
function wp_remote_retrieve_response_code($r) { return $r['code']; }
function wp_remote_retrieve_body($r) { return $r['body']; }
function out($v) { echo json_encode($v), "\n"; }
"""

ASSET = "https://github.com/alyyousri/Fajr-autom/releases/download/v1.2.0/fajr-portal.zip"


def release(**changes):
    data = {"tag_name": "v1.2.0", "draft": False, "prerelease": False, "body": "Portal fixes",
            "html_url": "https://github.com/alyyousri/Fajr-autom/releases/tag/v1.2.0",
            "published_at": "2026-12-04T10:00:00Z",
            "assets": [{"name": "fajr-portal.zip", "browser_download_url": ASSET}]}
    data.update(changes)
    return data


class BuildTests(unittest.TestCase):
    def test_zip_has_the_plugin_and_the_three_snippets_unchanged(self):
        with tempfile.TemporaryDirectory() as tmp:
            path, version = build_plugin.build(tmp)
            self.assertEqual(os.path.basename(path), "fajr-portal.zip")
            with zipfile.ZipFile(path) as archive:
                names = set(archive.namelist())
                self.assertEqual(names, {
                    "fajr-portal/fajr-portal.php", "fajr-portal/includes/updater.php", "fajr-portal/includes/calendar.php",
                    "fajr-portal/includes/registration.php", "fajr-portal/includes/portal.php",
                    "fajr-portal/includes/payments.php", "fajr-portal/includes/results.php"})
                for target, source in build_plugin.MODULES.items():
                    with open(os.path.join(ROOT, source), encoding="utf-8") as handle:
                        self.assertEqual(archive.read("fajr-portal/" + target).decode("utf-8"), handle.read())
        self.assertEqual(version, build_plugin.plugin_version())

    def test_version_header_must_match_the_constant(self):
        good = " * Version:           1.4.0\n define('FAJR_PORTAL_VERSION', '1.4.0');"
        self.assertEqual(build_plugin.plugin_version(good), "1.4.0")
        with self.assertRaises(ValueError):
            build_plugin.plugin_version(" * Version: 1.4.0\n define('FAJR_PORTAL_VERSION', '1.3.0');")
        with self.assertRaises(ValueError):
            build_plugin.plugin_version(" * Version: 1.4.0\n")

    def test_print_version(self):
        result = subprocess.run([sys.executable, os.path.join(ROOT, "tools", "build_plugin.py"), "--print-version"],
                                capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stdout.strip(), build_plugin.plugin_version())


@unittest.skipUnless(shutil.which("php"), "php is not installed")
class PluginPhpTests(unittest.TestCase):
    def run_php(self, body, prelude=""):
        with tempfile.TemporaryDirectory() as tmp:
            path, _version = build_plugin.build(tmp)
            with zipfile.ZipFile(path) as archive:
                archive.extractall(tmp)
            main = os.path.join(tmp, "fajr-portal", "fajr-portal.php")
            case = os.path.join(tmp, "case.php")
            with open(case, "w", encoding="utf-8") as handle:
                handle.write(STUBS + prelude + f"\nrequire {main!r};\n" + body + "\n")
            result = subprocess.run(["php", case], capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        return [json.loads(line) for line in result.stdout.strip().splitlines()]

    def test_boot_loads_all_three_modules(self):
        out = self.run_php("out(fajr_plugin_boot()); out(array(function_exists('fajr_send_to_webhook'),"
                           " function_exists('fajr_portal_shortcode'), function_exists('fajr_pay_send_order')));"
                           " out($GLOBALS['shortcodes']); out(fajr_plugin_missing_secrets());")
        self.assertEqual(out[0], True)
        self.assertEqual(out[1], [True, True, True])
        self.assertIn("fajr_student_portal", out[2])
        self.assertIn("fajr_portal_button", out[2])
        # السنيبتات بتعرّف الأسرار فاضية لو مش في wp-config، والإضافة بتنبه عليها
        self.assertEqual(out[3], ["FAJR_WEBHOOK_SECRET", "FAJR_PORTAL_SECRET"])

    def test_boot_runs_after_the_snippet_plugins(self):
        out = self.run_php("out($GLOBALS['hooks']);")
        self.assertIn(["plugins_loaded", 100], out[0])

    def test_stays_off_while_an_old_snippet_is_active(self):
        out = self.run_php("out(fajr_plugin_boot()); out(function_exists('fajr_send_to_webhook'));"
                           " out($GLOBALS['fajr_plugin_blocked_by']); out($GLOBALS['shortcodes']);",
                           prelude="function fajr_portal_shortcode() { return 'old snippet'; }")
        self.assertEqual(out[0], False)
        self.assertEqual(out[1], False)  # ولا وحدة اتحملت، فمفيش دوال متكررة
        self.assertEqual(out[2], ["بوابة الطالب"])
        # بحث النتائج (includes/results.php) مالوش سنيبت قديم، فبيشتغل دايمًا
        self.assertEqual(out[3], ["fajr_results"])

    def test_secrets_from_wp_config_are_enough(self):
        out = self.run_php("fajr_plugin_boot(); out(fajr_plugin_missing_secrets());",
                           prelude="define('FAJR_WEBHOOK_SECRET', 'a'); define('FAJR_PORTAL_SECRET', 'b');")
        self.assertEqual(out[0], [])

    def test_release_is_read_only_from_this_repository(self):
        cases = {
            "good": release(),
            "foreign": release(assets=[{"name": "fajr-portal.zip",
                                        "browser_download_url": "https://evil.example/fajr-portal.zip"}]),
            "other_repo": release(assets=[{"name": "fajr-portal.zip", "browser_download_url":
                                           "https://github.com/someone/Fajr-autom/releases/download/v1/fajr-portal.zip"}]),
            "prerelease": release(prerelease=True),
            "bad_tag": release(tag_name="latest"),
            "no_asset": release(assets=[]),
        }
        out = self.run_php(f"foreach (json_decode({json.dumps(json.dumps(cases))}, true) as $k => $r) "
                           "{ out(array($k, fajr_plugin_release_from_github($r))); }")
        results = dict(out)
        self.assertEqual(results["good"]["version"], "1.2.0")
        self.assertEqual(results["good"]["package"], ASSET)
        self.assertEqual(results["good"]["changelog"], "Portal fixes")
        for key in ("foreign", "other_repo", "prerelease", "bad_tag", "no_asset"):
            self.assertIsNone(results[key], key)

    def test_update_check_offers_the_release_and_caches_it(self):
        body = json.dumps(json.dumps(release()))
        out = self.run_php(
            f"$GLOBALS['reply'] = array('code' => 200, 'body' => {body});"
            "out(fajr_plugin_update_check(false, array(), 'fajr-portal/fajr-portal.php'));"
            "out(fajr_plugin_update_check(false, array(), 'fajr-portal/fajr-portal.php')['version']);"
            "out(fajr_plugin_update_check('kept', array(), 'other/other.php'));"
            "out(count($GLOBALS['http'])); out($GLOBALS['transients']['fajr_plugin_release'][1]);")
        self.assertEqual(out[0]["version"], "1.2.0")
        self.assertEqual(out[0]["package"], ASSET)
        self.assertEqual(out[0]["slug"], "fajr-portal")
        self.assertEqual(out[1], "1.2.0")
        self.assertEqual(out[2], "kept")  # إضافات تانية على github.com مالناش دعوة بيها
        self.assertEqual(out[3], 1)  # المرة التانية من الكاش
        self.assertEqual(out[4], 6 * 3600)

    def test_github_down_means_no_update_and_a_short_wait(self):
        out = self.run_php(
            "$GLOBALS['reply'] = array('code' => 403, 'body' => '{}');"
            "out(fajr_plugin_update_check(false, array(), 'fajr-portal/fajr-portal.php'));"
            "out(fajr_plugin_update_check(false, array(), 'fajr-portal/fajr-portal.php'));"
            "out(count($GLOBALS['http'])); out($GLOBALS['transients']['fajr_plugin_release'][1]);")
        self.assertEqual(out[0], False)
        self.assertEqual(out[1], False)
        self.assertEqual(out[2], 1)
        self.assertEqual(out[3], 3600)


if __name__ == "__main__":
    unittest.main()
