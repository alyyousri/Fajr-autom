"""
اختبارات جزء Fluent Forms في wordpress/payments-snippet.php (فورم دفع المصروفات) بدوال ووردبريس وهمية،
والتأكد إن الخدمة (payments_service.parse_payment) بتقبل اللي السنيبت بيبعته.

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

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

import payments_service as PS  # noqa: E402

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))

STUBS = r"""<?php
$GLOBALS['options'] = array(); $GLOBALS['posts'] = array(); $GLOBALS['logs'] = array(); $GLOBALS['events'] = array();
$GLOBALS['reply'] = array('code' => 200, 'body' => '{"status":"recorded","invoice_id":901,"payment_id":902,"warnings":[]}');
function add_action() {} function add_filter() {}
function sanitize_text_field($v) { return trim(strip_tags((string) $v)); }
function wp_unslash($v) { return $v; }
function get_user_meta() { return ''; }
function current_time($f) { return '2026-12-02'; }
function get_option($k, $d = false) { return isset($GLOBALS['options'][$k]) ? $GLOBALS['options'][$k] : $d; }
function update_option($k, $v, $a = null) { $GLOBALS['options'][$k] = $v; return true; }
function delete_option($k) { unset($GLOBALS['options'][$k]); return true; }
function wp_json_encode($v) { return json_encode($v); }
function wp_remote_post($url, $args) { $GLOBALS['posts'][] = json_decode($args['body'], true); return $GLOBALS['reply']; }
function is_wp_error($v) { return false; }
function wp_remote_retrieve_response_code($r) { return $r['code']; }
function wp_remote_retrieve_body($r) { return $r['body']; }
function wp_schedule_single_event($t, $hook, $args) { $GLOBALS['events'][] = array($hook, $args); }
function do_action($hook, $log) { $GLOBALS['logs'][] = array($hook, $log['status'], $log['title']); }
define('MINUTE_IN_SECONDS', 60);
if (!defined('HOUR_IN_SECONDS')) { define('HOUR_IN_SECONDS', 3600); }
define('FAJR_WEBHOOK_SECRET', 's3cret');
class FakeWpdb {
    public $prefix = 'wp_'; public $sub; public $list;
    function prepare($q) { $a = func_get_args(); array_shift($a); return vsprintf(str_replace(array('%d', '%s'), array('%d', "'%s'"), $q), $a); }
    function get_row($q) { return $this->sub; }
    function get_results($q) { $GLOBALS['queries'][] = $q; return isset($this->list) ? $this->list : array($this->sub); }
    function get_var($q) { return strpos($q, 'SHOW TABLES') === 0 ? 'wp_fluentform_transactions' : 'pi_3Qxyz'; }
}
$GLOBALS['wpdb'] = new FakeWpdb();
$GLOBALS['wpdb']->sub = (object) array(
    'id' => 812, 'form_id' => 4, 'payment_status' => 'paid', 'payment_method' => 'stripe', 'currency' => 'usd',
    'payment_total' => 15375,
    'response' => json_encode(array('student_code' => 'MA-2026-[BRO4] ONL-037519', 'input_text' => 'Arabic Level 3',
                                    'custom-payment-amount' => '150', 'custom-payment-amount_1' => '3.75')),
);
"""


@unittest.skipUnless(shutil.which("php"), "php is not installed")
class FluentFormsPaymentTests(unittest.TestCase):
    def run_php(self, body):
        snippet = os.path.join(ROOT, "wordpress", "payments-snippet.php")
        with tempfile.TemporaryDirectory() as tmp:
            path = os.path.join(tmp, "case.php")
            with open(path, "w", encoding="utf-8") as handle:
                handle.write(STUBS + f"require {snippet!r};\n" + body + "\necho json_encode(array("
                             "'posts' => $GLOBALS['posts'], 'options' => $GLOBALS['options'], "
                             "'logs' => $GLOBALS['logs'], 'events' => $GLOBALS['events']));\n")
            result = subprocess.run(["php", path], capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        return json.loads(result.stdout.strip().splitlines()[-1])

    def test_paid_entry_is_sent_once_with_fees_and_online_fee_lines(self):
        out = self.run_php("$fajr_ff_paid('paid', $GLOBALS['wpdb']->sub); fajr_ff_send_payment(812);")
        self.assertEqual(len(out["posts"]), 1)  # المرة التانية اتجاهلت (done)
        payload = out["posts"][0]
        self.assertEqual(payload["source"], "fluentforms")
        self.assertEqual(payload["kind"], "credit")  # رصيد، من غير فاتورة مصروفات
        self.assertEqual(payload["order_id"], "812")
        self.assertEqual(payload["currency"], "USD")
        self.assertEqual(payload["total"], 153.75)
        self.assertEqual(payload["gateway_ref"], "pi_3Qxyz")
        self.assertEqual(payload["fee"], 3.75)
        self.assertEqual(payload["allocations"], [
            {"student_code": "MA-2026-[BRO4] ONL-037519", "amount": 150, "note": "Arabic Level 3", "branch": ""}])
        self.assertEqual(out["options"]["fajr_ff_odoo_812"], "done")
        self.assertEqual(out["logs"][0][1:], ["success", "Recorded in Odoo"])

        # الخدمة بتقبل نفس الشكل، والمجموع مطابق
        parsed = PS.parse_payment(payload)
        self.assertEqual(parsed["origin"], "FF-812")
        self.assertEqual(parsed["allocations_total"], parsed["total"])

    def test_other_statuses_forms_and_methods_are_ignored(self):
        cases = (
            "$fajr_ff_paid('pending', $GLOBALS['wpdb']->sub);",
            "$GLOBALS['wpdb']->sub->form_id = 5; fajr_ff_send_payment(812);",
            "$GLOBALS['wpdb']->sub->payment_method = 'paypal'; fajr_ff_send_payment(812);",
            "$GLOBALS['wpdb']->sub->payment_status = 'pending'; fajr_ff_send_payment(812);",
        )
        for case in cases:
            self.assertEqual(self.run_php(case)["posts"], [], case)

    def test_rejected_payment_is_marked_for_manual_recording(self):
        out = self.run_php("$GLOBALS['reply'] = array('code' => 422, 'body' => '{\"status\":\"rejected\",\"message\":\"student_not_found\"}');"
                           "fajr_ff_send_payment(812); fajr_ff_send_payment(812);")
        self.assertEqual(len(out["posts"]), 1)
        self.assertEqual(out["options"]["fajr_ff_odoo_812"], "manual")
        self.assertEqual(out["logs"][0][1:], ["failed", "NOT recorded in Odoo"])
        self.assertEqual(out["events"], [])

    def test_odoo_down_is_retried_later(self):
        out = self.run_php("$GLOBALS['reply'] = array('code' => 502, 'body' => '{}'); fajr_ff_send_payment(812);")
        self.assertEqual(out["events"], [["fajr_ff_pay_retry", [812]]])
        self.assertNotIn("fajr_ff_odoo_812", out["options"])
        self.assertEqual(out["options"]["fajr_ff_odoo_tries_812"], 1)

    def test_retries_spread_over_a_whole_night_then_manual(self):
        # Odoo بيقف بالليل ساعات: 15 د، 30 د، 1، 2، 4، 8 ساعات (~16 ساعة) قبل "تسجيل يدوي"
        out = self.run_php("$GLOBALS['reply'] = array('code' => 503, 'body' => '{}');"
                           "for ($i = 0; $i < 7; $i++) { fajr_ff_send_payment(812); }"
                           "$GLOBALS['options']['delays'] = array_map('fajr_pay_retry_delay', range(1, 7));")
        delays = out["options"]["delays"]
        self.assertEqual(delays, [900, 1800, 3600, 7200, 14400, 28800, 28800])
        self.assertEqual(round(sum(delays[:6]) / 3600, 2), 15.75)
        self.assertEqual(len(out["events"]), 6)
        self.assertEqual(out["options"]["fajr_ff_odoo_812"], "manual")
        self.assertEqual(out["options"]["fajr_ff_odoo_tries_812"], 7)
        titles = [log[1:] for log in out["logs"] if log[0] == "fluentform/log_data"]
        self.assertEqual(titles, [["info", "Odoo not reached"]] * 6 + [["failed", "NOT recorded in Odoo"]])
        self.assertEqual(round(sum(delays[:6]) / 3600, 2), 15.75)

    def test_without_separate_amounts_the_total_is_the_credit(self):
        out = self.run_php("$GLOBALS['wpdb']->sub->response = json_encode(array('student_code' => 'C-1'));"
                           "fajr_ff_send_payment(812);")
        self.assertEqual(out["posts"][0]["allocations"], [{"student_code": "C-1", "amount": 153.75, "note": "", "branch": ""}])

    def test_form_9_student_id_field_is_sent(self):
        out = self.run_php("$GLOBALS['wpdb']->sub->form_id = 9;"
                           "$GLOBALS['wpdb']->sub->response = json_encode(array('student' => ' 037526 ', 'custom-payment-amount' => '150',"
                           " 'custom-payment-amount_1' => '3.75'));"
                           "fajr_ff_send_payment(812);")
        self.assertEqual(out["posts"][0]["allocations"],
                         [{"student_code": "037526", "amount": 150, "note": "", "branch": ""}])
        self.assertEqual(out["posts"][0]["fee"], 3.75)

    def test_single_student_form_sends_its_branch(self):
        out = self.run_php("$GLOBALS['wpdb']->sub->response = json_encode(array('student_code' => 'C-1', 'branch_1' => 'hay8'));"
                           "fajr_ff_send_payment(812);")
        self.assertEqual(out["posts"][0]["allocations"][0]["branch"], "HAY8")

    def test_several_students_from_the_stored_allocations(self):
        out = self.run_php(
            "$GLOBALS['wpdb']->sub->payment_total = 30750;"
            "$GLOBALS['wpdb']->sub->response = json_encode(array('student_code' => 'A-1', 'input_text' => 'Level 3',"
            " 'pay_for' => array('1', '2'), 'amount_1' => '150', 'amount_2' => '150', 'custom-payment-amount_1' => '7.5',"
            " 'fajr_allocations' => json_encode(array(array('student_code' => 'A-1', 'amount' => 150, 'branch' => 'NCR'),"
            "                                         array('student_code' => 'B-2', 'amount' => 150, 'branch' => 'DOK')))));"
            "fajr_ff_send_payment(812);")
        payload = out["posts"][0]
        self.assertEqual([(a["student_code"], a["amount"], a["branch"]) for a in payload["allocations"]],
                         [("A-1", 150, "NCR"), ("B-2", 150, "DOK")])
        self.assertEqual((payload["fee"], payload["total"]), (7.5, 307.5))
        self.assertEqual(PS.parse_payment(payload)["allocations_total"], 307.5)


if __name__ == "__main__":
    unittest.main()


@unittest.skipUnless(shutil.which("php"), "php is not installed")
class UnrecordedPaymentsTests(unittest.TestCase):
    run_php = FluentFormsPaymentTests.run_php

    LIST = ("$s = $GLOBALS['wpdb']->sub; $rows = array();"
            " foreach (array(812, 813, 814, 815) as $id) { $r = clone $s; $r->id = $id; $r->created_at = '2026-12-20 10:00:00'; $rows[] = $r; }"
            " $GLOBALS['wpdb']->list = $rows;"
            " update_option('fajr_ff_odoo_812', 'done'); update_option('fajr_ff_odoo_813', 'manual');"
            " update_option('fajr_ff_odoo_note_813', 'student_not_found'); update_option('fajr_ff_odoo_tries_814', 2);")

    def test_lists_paid_stripe_payments_not_in_odoo(self):
        out = self.run_php(self.LIST + " $GLOBALS['options']['list'] = fajr_pay_unrecorded('2026-12-01');")
        items = out["options"]["list"]
        self.assertEqual([i["id"] for i in items], [813, 814, 815])  # 812 اتسجلت
        self.assertEqual([i["status"] for i in items], ["not recorded", "retrying", "not sent"])
        self.assertEqual(items[0]["why"], "student_not_found")
        self.assertEqual(items[1]["why"], "Odoo not reached, try 2/7")
        self.assertEqual(items[0]["codes"], ["MA-2026-[BRO4] ONL-037519"])
        self.assertEqual((items[0]["amount"], items[0]["currency"], items[0]["date"]), (153.75, "USD", "2026-12-20 10:00"))
        self.assertEqual(out["posts"], [])  # العرض مابيبعتش حاجة

    def test_bad_date_falls_back_to_last_60_days(self):
        out = self.run_php("$GLOBALS['options']['since'] = array(fajr_pay_list_since('x'), fajr_pay_list_since('2026-12-10'),"
                           " fajr_pay_list_since('2026-11-01'));")
        bad, good, early = out["options"]["since"]
        self.assertRegex(bad, r"^\d{4}-\d{2}-\d{2}$")
        self.assertGreaterEqual(bad, "2026-12-05")
        self.assertEqual(good, "2026-12-10")
        self.assertEqual(early, "2026-12-05")  # قبلها كانت بتتسجل باليد

    def test_send_again_resets_and_records(self):
        out = self.run_php(self.LIST + " $GLOBALS['options']['msg'] = fajr_pay_resend('ff', 813);")
        self.assertEqual(len(out["posts"]), 1)
        self.assertEqual(out["posts"][0]["order_id"], "812")  # FakeWpdb بيرجّع نفس الإدخال
        self.assertEqual(out["options"]["fajr_ff_odoo_813"], "done")
        self.assertNotIn("fajr_ff_odoo_note_813", out["options"])
        self.assertIn("recorded in Odoo", out["options"]["msg"])

    def test_send_again_rejected_keeps_the_reason(self):
        out = self.run_php(self.LIST + " $GLOBALS['reply'] = array('code' => 422, 'body' => '{\"message\":\"student_not_found\"}');"
                           " $GLOBALS['options']['msg'] = fajr_pay_resend('ff', 813);")
        self.assertEqual(out["options"]["fajr_ff_odoo_813"], "manual")
        self.assertEqual(out["options"]["fajr_ff_odoo_note_813"], "student_not_found")
        self.assertIn("NOT recorded (student_not_found)", out["options"]["msg"])
