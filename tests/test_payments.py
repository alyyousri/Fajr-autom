"""
اختبارات تسجيل مدفوعات ووردبريس في Odoo (/payments/webhook + payments_service) - Odoo وهمي بالكامل.

التشغيل من مجلد المشروع:
    python -m unittest discover -s tests -v
"""
import copy
import os
import sys
import unittest
from unittest import mock

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from test_webhook import A, WebhookTestCase  # noqa: E402  (بيضبط البيئة الوهمية)

import odoo_service as O  # noqa: E402
import payments_service as PS  # noqa: E402

COMPANY = 1
ORDER = {
    "source": "woocommerce", "kind": "books", "order_id": "1234", "student_code": "FM-2005-NCR-001634",
    "currency": "EGP", "total": 350, "paid_at": "2026-12-02", "gateway_ref": "pi_123",
    "lines": [
        {"code": "101", "name": "Arabic Book 1", "quantity": 2, "unit_price": 150},
        {"code": "", "name": "Shipping", "quantity": 1, "unit_price": 50},
    ],
}


class FakeOdoo:
    """بيرد على execute_kw حسب (model, method) وبيسجل كل عمليات الإنشاء"""

    def __init__(self):
        self.students = [{"id": 7, "partner_id": [70, "Sara"], "branch": [253, "[BR03] NCR"],
                          O.STUDENT_CODE_FIELD: ORDER["student_code"]}]
        self.invoices = []
        self.payments = []
        self.created = []
        self.journals = {
            9: {"id": 9, "type": "sale", "company_id": [COMPANY, "NCR"]},
            1: {"id": 1, "type": "sale", "company_id": [COMPANY, "NCR"]},
            80: {"id": 80, "type": "bank", "company_id": [COMPANY, "NCR"]},
        }
        self.branches = {253: {"id": 253, "code": "BR03", "company_id": [5, "Other company"]}}
        self.products = [{"id": 501, "default_code": "101", "property_account_income_id": False, "categ_id": [12, "كتب"]}]
        self.journal_accounts = {9: False, 1: [40101, "40101 ايرادات التدريس"]}

    def execute_kw(self, db, uid, password, model, method, args, kwargs=None):
        key = (model, method)
        if key == ("account.move", "search_read"):
            return list(self.invoices)
        if key == ("op.student", "search_read"):
            field, op, value = args[0][0]
            assert field == O.STUDENT_CODE_FIELD, args
            if op == "=":
                return [s for s in self.students if s.get(O.STUDENT_CODE_FIELD, ORDER["student_code"]) == value]
            assert op == "ilike", args
            return [s for s in self.students if value in s.get(O.STUDENT_CODE_FIELD, ORDER["student_code"])]
        if key == ("account.journal", "read"):
            if kwargs.get("fields") == ["default_credit_account_id"]:
                return [{"id": i, "default_credit_account_id": self.journal_accounts.get(i, False)} for i in args[0]]
            return [self.journals[i] for i in args[0] if i in self.journals]
        if key == ("product.category", "search_read"):
            assert args[0] == [["name", "=", "كتب"]] and kwargs["context"]["force_company"] == COMPANY
            return [{"id": 12, "property_account_income_categ_id": [40601, "40601 ايرادات كتب"]}]
        if key == ("product.category", "read"):
            assert kwargs["context"]["force_company"] == COMPANY
            return [{"id": 12, "property_account_income_categ_id": [40601, "40601 ايرادات كتب"]}]
        if key == ("res.currency", "search_read"):
            return [{"id": 74}] if args[0][0][2] in ("EGP", "USD") else []
        if key == ("account.analytic.account", "read"):
            return [self.branches[i] for i in args[0] if i in self.branches]
        if key == ("account.analytic.account", "search_read"):
            return [{"id": 1}]  # BR03 جوه شركة الفاتورة
        if key == ("product.product", "search_read"):
            return [p for p in self.products if p["default_code"] in args[0][0][2]]
        if key == ("account.payment", "search_read"):
            comm = [d[2] for d in args[0] if isinstance(d, list) and d[0] == "communication"]
            return [p for p in self.payments if not comm or p.get("communication") == comm[0]]
        if key == ("account.payment.method", "search_read"):
            return [{"id": 1}]
        if method == "create":
            self.created.append((model, args[0], (kwargs or {}).get("context")))
            new_id = 900 + len(self.created)
            if model == "account.move":
                self.invoices.append({"id": new_id})
            if model == "account.payment":
                self.payments.append({"id": new_id, "communication": args[0].get("communication")})
            return new_id
        raise AssertionError(f"unexpected call {key}")

    def created_of(self, model):
        return [vals for m, vals, _ in self.created if m == model]


class RecordPaymentTests(unittest.TestCase):
    def setUp(self):
        self.odoo = FakeOdoo()
        patcher = mock.patch.object(O, "_get_connection", return_value=(1, self.odoo))
        patcher.start()
        self.addCleanup(patcher.stop)

    def record(self, **changes):
        data = copy.deepcopy(ORDER)
        data.update(changes)
        return PS.record_payment(PS.parse_payment(data))

    def test_creates_a_draft_invoice_and_a_linked_draft_payment(self):
        result = self.record()
        self.assertFalse(result["already_recorded"])
        [invoice] = self.odoo.created_of("account.move")
        self.assertEqual(invoice["type"], "out_invoice")
        self.assertNotIn("state", invoice)  # بيتعمل draft (الافتراضي) ومابنرحّلش
        self.assertEqual((invoice["partner_id"], invoice["student_id"], invoice["journal_id"], invoice["company_id"]),
                         (70, 7, 9, COMPANY))
        self.assertEqual(invoice["invoice_origin"], "WC-1234")
        self.assertEqual(invoice["currency_id"], 74)
        self.assertEqual(invoice["analytic_account_id"], 1)  # فرع الطالب بنفس الكود جوه شركة الفاتورة
        lines = [vals for _, _, vals in invoice["invoice_line_ids"]]
        self.assertEqual(lines[0], {"name": "Arabic Book 1", "quantity": 2.0, "price_unit": 150.0, "product_id": 501,
                                    "account_id": 40601, "analytic_account_id": 1})
        # الشحن من غير منتج: دفتر الكتب مالوش حساب افتراضي، فبياخد حساب إيراد الكتب
        self.assertNotIn("product_id", lines[1])
        self.assertEqual(lines[1]["account_id"], 40601)
        [payment] = self.odoo.created_of("account.payment")
        self.assertEqual((payment["amount"], payment["journal_id"], payment["partner_id"]), (350.0, 80, 70))
        self.assertEqual(payment["invoice_ids"], [(6, 0, [result["invoice_id"]])])
        self.assertEqual(payment["communication"], "WC-1234 Stripe pi_123")
        self.assertNotIn("state", payment)
        # كل الإنشاء في شركة دفتر Stripe؛ وأي ترحيل (action_post / post) كان هيرمي في FakeOdoo
        for _, _, context in self.odoo.created:
            self.assertEqual(context["allowed_company_ids"], [COMPANY])
        self.assertEqual(result["warnings"], [])

    def test_repeating_the_same_order_creates_nothing_new(self):
        first = self.record()
        count = len(self.odoo.created)
        second = self.record()
        self.assertTrue(second["already_recorded"])
        self.assertEqual(second["invoice_id"], first["invoice_id"])
        self.assertEqual(len(self.odoo.created), count)

    def test_missing_payment_is_completed_on_retry(self):
        self.record()
        self.odoo.payments.clear()  # الفاتورة اتعملت لكن الدفعة فشلت المرة اللي فاتت
        result = self.record()
        self.assertFalse(result["already_recorded"])
        self.assertEqual(len(self.odoo.created_of("account.move")), 1)
        self.assertEqual(len(self.odoo.created_of("account.payment")), 2)

    def test_unknown_student_code_is_rejected_without_writing(self):
        self.odoo.students = []
        with self.assertRaises(PS.PaymentRecordError) as ctx:
            self.record()
        self.assertEqual(str(ctx.exception), "student_not_found")
        self.assertEqual(self.odoo.created, [])

    def test_typed_code_with_other_spaces_or_case_is_matched(self):
        for typed in ("fm-2005-ncr-001634", "FM-2005- NCR-001634", " fm-2005-NCR -001634 "):
            self.odoo.created.clear(); self.odoo.invoices.clear(); self.odoo.payments.clear()
            self.record(student_code=typed)
            [invoice] = self.odoo.created_of("account.move")
            self.assertEqual(invoice["student_id"], 7, typed)

    def test_a_different_serial_or_prefix_is_not_matched(self):
        for typed in ("FM-2005-NCR-001635", "MA-2005-NCR-001634", "001634"):
            with self.assertRaises(PS.PaymentRecordError, msg=typed):
                self.record(student_code=typed)
        self.assertEqual(self.odoo.created, [])

    def test_shared_student_code_is_rejected(self):
        self.odoo.students = self.odoo.students * 2
        with self.assertRaises(PS.PaymentRecordError):
            self.record()
        self.assertEqual(self.odoo.created, [])

    def test_journals_must_be_in_the_same_company(self):
        self.odoo.journals[9] = {"id": 9, "type": "sale", "company_id": [6, "Dokki"]}
        with self.assertRaises(PS.PaymentRecordError) as ctx:
            self.record()
        self.assertEqual(str(ctx.exception), "journals_in_different_companies")
        self.assertEqual(self.odoo.created, [])

    def test_unknown_currency_is_rejected(self):
        with self.assertRaises(PS.PaymentRecordError):
            self.record(currency="JPY")

    def test_unknown_book_code_and_total_mismatch_are_flagged_for_the_accountant(self):
        result = self.record(total=400, lines=[{"code": "999", "name": "Old book", "quantity": 1, "unit_price": 350}])
        self.assertIn("product_code_not_found:999", result["warnings"])
        self.assertIn("lines_total_differs:350.0!=400.0", result["warnings"])
        [invoice] = self.odoo.created_of("account.move")
        self.assertIn("product_code_not_found:999", invoice["narration"])
        self.assertNotIn("product_id", invoice["invoice_line_ids"][0][2])
        self.assertEqual(invoice["invoice_line_ids"][0][2]["account_id"], 40601)  # حساب فئة الكتب

    def test_registration_goes_to_the_student_claims_journal(self):
        self.record(source="fluentforms", kind="", order_id="77",
                    lines=[{"code": "", "name": "Registration", "quantity": 1, "unit_price": 350}])
        [invoice] = self.odoo.created_of("account.move")
        self.assertEqual((invoice["journal_id"], invoice["invoice_origin"]), (1, "FF-77"))
        self.assertEqual(invoice["invoice_line_ids"][0][2]["account_id"], 40101)  # حساب الدفتر الافتراضي

    def test_line_without_any_income_account_is_rejected(self):
        self.odoo.journal_accounts[1] = False
        with self.assertRaises(PS.PaymentRecordError) as ctx:
            self.record(source="fluentforms", kind="registration", order_id="78",
                        lines=[{"code": "", "name": "Registration", "quantity": 1, "unit_price": 350}])
        self.assertEqual(str(ctx.exception), "no_income_account")
        self.assertEqual(self.odoo.created, [])


CREDIT = {
    "source": "fluentforms", "kind": "credit", "order_id": "812", "currency": "USD", "total": 307.5,
    "paid_at": "2026-12-03", "gateway_ref": "pi_9", "fee": 7.5,
    "allocations": [{"student_code": "FM-2005-NCR-001634", "amount": 150, "note": "Level 3"},
                    {"student_code": "MA-2026-[BRO4] ONL-037526", "amount": 150, "note": ""}],
}


class RecordCreditTests(unittest.TestCase):
    def setUp(self):
        self.odoo = FakeOdoo()
        self.odoo.students.append({"id": 8, "partner_id": [80, "Laila"], "branch": [4, "[BRO4] ONL"],
                                   O.STUDENT_CODE_FIELD: "MA-2026-[BRO4] ONL-037526"})
        self.odoo.branches[4] = {"id": 4, "code": "BRO4", "company_id": False}
        patcher = mock.patch.object(O, "_get_connection", return_value=(1, self.odoo))
        patcher.start()
        self.addCleanup(patcher.stop)

    def record(self, **changes):
        data = copy.deepcopy(CREDIT)
        data.update(changes)
        return PS.record_payment(PS.parse_payment(data))

    def test_one_payment_per_student_and_a_fee_invoice_no_fees_invoice(self):
        result = self.record()
        [fee_invoice] = self.odoo.created_of("account.move")
        lines = [vals for _, _, vals in fee_invoice["invoice_line_ids"]]
        self.assertEqual([(l["name"], l["price_unit"]) for l in lines], [("Online payment fee", 7.5)])
        self.assertEqual((fee_invoice["partner_id"], fee_invoice["journal_id"], fee_invoice["invoice_origin"]), (70, 1, "FF-812"))
        first, second = self.odoo.created_of("account.payment")
        # الأول: مصروفاته + الرسوم، مربوط بفاتورة الرسوم (الباقي رصيد). التاني: رصيد بس
        self.assertEqual((first["partner_id"], first["amount"], first["invoice_ids"]), (70, 157.5, [(6, 0, [result["invoice_id"]])]))
        self.assertEqual((second["partner_id"], second["amount"]), (80, 150.0))
        self.assertNotIn("invoice_ids", second)
        self.assertEqual(second["analytic_account_id"], 4)
        self.assertEqual(first["communication"], "FF-812 Stripe pi_9 FM-2005-NCR-001634 - Level 3")
        self.assertEqual(result["payment_ids"], [p["id"] for p in self.odoo.payments])
        self.assertEqual(result["warnings"], [])
        self.assertFalse(result["already_recorded"])

    def test_repeat_creates_nothing(self):
        self.record()
        count = len(self.odoo.created)
        self.assertTrue(self.record()["already_recorded"])
        self.assertEqual(len(self.odoo.created), count)

    def test_without_fee_no_invoice_at_all(self):
        result = self.record(fee=0, total=150, allocations=[CREDIT["allocations"][1]])
        self.assertIsNone(result["invoice_id"])
        self.assertEqual(self.odoo.created_of("account.move"), [])
        [payment] = self.odoo.created_of("account.payment")
        self.assertNotIn("invoice_ids", payment)

    def test_any_unknown_student_writes_nothing(self):
        bad = copy.deepcopy(CREDIT["allocations"])
        bad[1]["student_code"] = "MA-2026-[BRO4] ONL-099999"
        with self.assertRaises(PS.PaymentRecordError):
            self.record(allocations=bad)
        self.assertEqual(self.odoo.created, [])

    def test_bad_credit_payloads(self):
        for change in ({"allocations": []}, {"allocations": [{"student_code": "C-123", "amount": 0}]},
                       {"allocations": [CREDIT["allocations"][0], CREDIT["allocations"][0]]},
                       {"allocations": [{"student_code": "", "amount": 5}]}):
            data = copy.deepcopy(CREDIT)
            data.update(change)
            with self.assertRaises(PS.PaymentInputError, msg=change):
                PS.parse_payment(data)


class ParsePaymentTests(unittest.TestCase):
    def test_rejects_bad_input(self):
        cases = {
            "bad_source": {"source": "paypal"},
            "bad_kind": {"kind": "food"},
            "bad_order_id": {"order_id": "12/34"},
            "bad_student_code": {"student_code": ""},
            "bad_currency": {"currency": "egp1"},
            "bad_paid_at": {"paid_at": "02/12/2026"},
            "bad_amount": {"total": -5},
            "bad_lines": {"lines": []},
        }
        for code, change in cases.items():
            data = copy.deepcopy(ORDER)
            data.update(change)
            with self.assertRaises(PS.PaymentInputError, msg=code) as ctx:
                PS.parse_payment(data)
            self.assertEqual(str(ctx.exception), code)
        for bad_line in ({"quantity": 0}, {"unit_price": "abc"}, {"quantity": True}):
            data = copy.deepcopy(ORDER)
            data["lines"][0].update(bad_line)
            with self.assertRaises(PS.PaymentInputError):
                PS.parse_payment(data)
        self.assertRaises(PS.PaymentInputError, PS.parse_payment, None)

    def test_discount_lines_may_be_negative(self):
        data = copy.deepcopy(ORDER)
        data["lines"].append({"name": "Coupon", "quantity": 1, "unit_price": -50})
        data["total"] = 300
        self.assertEqual(PS.parse_payment(data)["lines_total"], 300.0)


class PaymentsEndpointTests(WebhookTestCase):
    def setUp(self):
        super().setUp()
        self.record = mock.Mock(return_value={"invoice_id": 901, "payment_id": 902, "already_recorded": False,
                                              "warnings": []})
        patcher = mock.patch.object(A, "record_payment", self.record)
        patcher.start()
        self.addCleanup(patcher.stop)

    def post(self, body=None, token="s3cret"):
        headers = {"X-Webhook-Token": token} if token else {}
        return self.client.post("/payments/webhook", json=ORDER if body is None else body, headers=headers)

    def test_records_the_payment(self):
        response = self.post()
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.get_json()["status"], "recorded")
        self.assertEqual(self.record.call_args[0][0]["origin"], "WC-1234")

    def test_needs_the_webhook_secret(self):
        for token in (None, "wrong"):
            self.assertEqual(self.post(token=token).status_code, 403)
        with mock.patch.object(A, "WEBHOOK_SECRET", ""):
            self.assertEqual(self.post().status_code, 503)
        self.record.assert_not_called()

    def test_bad_payload_is_400(self):
        response = self.post(body={"source": "woocommerce"})
        self.assertEqual(response.status_code, 400)
        self.record.assert_not_called()

    def test_record_problems_are_422_and_odoo_down_is_502(self):
        self.record.side_effect = PS.PaymentRecordError("student_not_found")
        self.assertEqual(self.post().status_code, 422)
        self.assertEqual(self.post().get_json()["message"], "student_not_found")
        self.record.side_effect = OSError("timed out")
        self.assertEqual(self.post().status_code, 502)

    def test_no_student_code_in_logs(self):
        with self.assertLogs("fajr", level="INFO") as logs:
            self.post()
        self.assertNotIn(ORDER["student_code"], "\n".join(logs.output))


if __name__ == "__main__":
    unittest.main()
