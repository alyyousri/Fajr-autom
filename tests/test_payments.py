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
        for typed in ("FM-2005-NCR-001635", "MA-2005-NCR-001634", "001635"):
            with self.assertRaises(PS.PaymentRecordError, msg=typed):
                self.record(student_code=typed)
        self.assertEqual(self.odoo.created, [])

    def test_the_serial_alone_finds_the_student(self):
        models = mock.Mock()
        models.execute_kw.return_value = [{"id": 7, O.STUDENT_CODE_FIELD: "FM-2005-NCR-001634"},
                                          {"id": 8, O.STUDENT_CODE_FIELD: "FM-2005-NCR-0016340"}]
        self.assertEqual([r["id"] for r in PS._find_students_by_code(models, 1, " 001634 ")], [7])
        self.assertEqual(models.execute_kw.call_args[0][5][0], [[O.STUDENT_CODE_FIELD, "ilike", "1634"]])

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
    "allocations": [{"student_code": "FM-2005-NCR-001634", "amount": 150, "note": "Level 3", "branch": "NCR"},
                    {"student_code": "MA-2026-[BRO4] ONL-037526", "amount": 150, "note": "", "branch": "HAY8"}],
}
EGP, USD = 74, 2
ACCOUNTS = {(1, "50602"): 5602, (9, "50602"): 9602, (1, "10502"): 2698, (1, "10607"): 1607, (1, "10603"): 1603, (9, "10601"): 9601, (2, "10601"): 2601}


class CreditOdoo(FakeOdoo):
    """Odoo وهمي لقيود المصروفات: شركات مدينة نصر (1) والحي الثامن (9) والدقي (2)، بالجنيه، والدولار بـ 50 جنيه"""

    def __init__(self):
        super().__init__()
        self.students.append({"id": 8, "partner_id": [80, "Laila"], "branch": [4, "[BRO4] ONL"],
                              O.STUDENT_CODE_FIELD: "MA-2026-[BRO4] ONL-037526"})
        self.moves = []
        self.journals.update({80: {"id": 80, "type": "bank", "company_id": [1, "NCR"], "default_debit_account_id": [3171, "Stripe"]},
                              3: {"id": 3, "company_id": [1, "NCR"]}, 96: {"id": 96, "company_id": [9, "HAY8"]},
                              42: {"id": 42, "company_id": [2, "DOK"]}})
        self.partner_company = {70: False, 80: False}

    def execute_kw(self, db, uid, password, model, method, args, kwargs=None):
        kwargs = kwargs or {}
        key = (model, method)
        if key == ("account.journal", "read"):
            return [self.journals[i] for i in args[0] if i in self.journals]
        if key == ("res.currency", "search_read"):
            return [{"id": {"EGP": EGP, "USD": USD}[args[0][0][2]]}] if args[0][0][2] in ("EGP", "USD") else []
        if key == ("res.company", "read"):
            return [{"id": args[0][0], "currency_id": [EGP, "EGP"]}]
        if key == ("res.currency.rate", "search_read"):
            currency = args[0][0][2]
            return [{"rate": 0.02}] if currency == USD else [{"rate": 1.0}]
        if key == ("account.account", "search_read"):
            code = args[0][0][2]
            company = args[0][1][2]
            return [{"id": ACCOUNTS[(company, code)]}] if (company, code) in ACCOUNTS else []
        if key == ("res.partner", "read"):
            company = kwargs["context"]["force_company"]
            return [{"id": args[0][0], "company_id": self.partner_company[args[0][0]],
                     "property_account_receivable_id": [10000 + company, "10301 طلاب"]}]
        if key == ("account.move", "search_read"):
            ref = [d[2] for d in args[0][0:1]][0]
            journal = args[0][1][2]
            return [{"id": m["id"]} for m in self.moves if m["ref"] == ref and m["journal_id"] == journal]
        if key == ("account.move", "create"):
            self.created.append((model, args[0], kwargs.get("context")))
            vals = dict(args[0], id=900 + len(self.created))
            self.moves.append(vals)
            return vals["id"]
        return super().execute_kw(db, uid, password, model, method, args, kwargs)


class RecordCreditTests(unittest.TestCase):
    def setUp(self):
        self.odoo = CreditOdoo()
        patcher = mock.patch.object(O, "_get_connection", return_value=(1, self.odoo))
        patcher.start()
        self.addCleanup(patcher.stop)

    def record(self, **changes):
        data = copy.deepcopy(CREDIT)
        data.update(changes)
        return PS.record_payment(PS.parse_payment(data))

    @staticmethod
    def lines(move):
        return [(l["account_id"], l.get("partner_id"), l["debit"], l["credit"], l.get("amount_currency")) for _, _, l in move["line_ids"]]

    def test_the_accountants_entries_stripe_transfers_branch_student(self):
        result = self.record()
        stripe, ncr, hay_home, hay_branch = self.odoo.moves
        # 1) Stripe -> وسيط للتحويلات، سطر لكل طالب (الرسوم مابتتسجلش)
        self.assertEqual((stripe["journal_id"], stripe["ref"], stripe["type"], stripe["date"]), (80, "FF-812 Stripe pi_9", "entry", "2026-12-03"))
        self.assertEqual(self.lines(stripe), [(3171, None, 15000.0, 0.0, 300), (2698, 70, 0.0, 7500.0, -150), (2698, 80, 0.0, 7500.0, -150)])
        self.assertEqual(stripe["line_ids"][1][2]["name"], "FM-2005-NCR-001634 - مدينة نصر - Level 3")
        # 2) طالب مدينة نصر: من الوسيط لحساب الطالب مباشرة
        self.assertEqual(ncr["journal_id"], 3)
        self.assertEqual(self.lines(ncr), [(2698, 70, 7500.0, 0.0, 150), (10001, 70, 0.0, 7500.0, -150)])
        # 2) طالب الحي الثامن: من الوسيط لحساب الفرع في مدينة نصر، 3) ثم في دفتر الفرع لحساب الطالب
        self.assertEqual((hay_home["journal_id"], hay_home["ref"]), (3, "FF-812 MA-2026-[BRO4] ONL-037526 الحي الثامن"))
        self.assertEqual(self.lines(hay_home), [(2698, 80, 7500.0, 0.0, 150), (1607, 80, 0.0, 7500.0, -150)])
        self.assertEqual(hay_branch["journal_id"], 96)
        self.assertEqual(self.lines(hay_branch), [(9601, 80, 7500.0, 0.0, 150), (10009, 80, 0.0, 7500.0, -150)])
        self.assertEqual(self.odoo.created[3][2]["allowed_company_ids"], [9])
        self.assertEqual(result["move_ids"], [m["id"] for m in self.odoo.moves])
        self.assertEqual((result["warnings"], result["already_recorded"], result["invoice_id"]), ([], False, None))
        self.assertEqual(self.odoo.created_of("account.payment"), [])

    def test_stripe_fee_difference_is_borne_by_each_students_branch(self):
        # طالبين 150 + 150 دولار، Stripe نزّل 296: فرق 4 دولار، 2 على مدينة نصر و 2 على الحي الثامن (الدولار = 50)
        with mock.patch.object(PS, "stripe_net", return_value=(296.0, "USD")):
            self.record()
        stripe, ncr, hay_home, hay_branch = self.odoo.moves
        self.assertEqual(self.lines(stripe), [(3171, None, 14800.0, 0.0, 296.0), (2698, 70, 0.0, 7400.0, -148.0),
                                              (2698, 80, 0.0, 7400.0, -148.0)])
        # طالب مدينة نصر: الصافي من الوسيط + الفرق على 50602 في مدينة نصر = مبلغه كامل
        self.assertEqual(self.lines(ncr), [(2698, 70, 7400.0, 0.0, 148.0), (5602, 70, 100.0, 0.0, 2.0),
                                           (10001, 70, 0.0, 7500.0, -150)])
        # الحي الثامن: مدينة نصر بتحوّل الصافي بس، والفرع بيتحمل الفرق على 50602 عنده
        self.assertEqual(self.lines(hay_home), [(2698, 80, 7400.0, 0.0, 148.0), (1607, 80, 0.0, 7400.0, -148.0)])
        self.assertEqual(self.lines(hay_branch), [(9601, 80, 7400.0, 0.0, 148.0), (9602, 80, 100.0, 0.0, 2.0),
                                                  (10009, 80, 0.0, 7500.0, -150)])
        for move in self.odoo.moves:
            self.assertAlmostEqual(sum(l[2] for l in self.lines(move)), sum(l[3] for l in self.lines(move)))

    def test_stripe_took_less_gives_the_branch_a_small_gain(self):
        with mock.patch.object(PS, "stripe_net", return_value=(301.0, "USD")):  # الصافي أكبر من مبلغ الطلاب
            self.record()
        self.assertIn((9602, 80, 0.0, 25.0, -0.5), self.lines(self.odoo.moves[3]))

    def test_without_stripe_the_full_amount_is_recorded_with_a_warning(self):
        with mock.patch.object(PS, "STRIPE_API_KEY", "rk_test"), mock.patch.object(PS, "stripe_net", return_value=None):
            result = self.record()
        self.assertEqual(self.lines(self.odoo.moves[0])[0][2], 15000.0)
        self.assertIn("stripe_net_unavailable", result["warnings"])

    def test_stripe_net_reads_the_balance_transaction(self):
        reply = mock.Mock(status_code=200)
        reply.json.return_value = {"latest_charge": {"balance_transaction": {"net": 14800, "fee": 575, "currency": "usd"}}}
        with mock.patch.object(PS, "STRIPE_API_KEY", "rk_test"), mock.patch("requests.get", return_value=reply) as get:
            self.assertEqual(PS.stripe_net("pi_3Abc"), (148.0, "USD"))
        self.assertEqual(get.call_args[0][0], "https://api.stripe.com/v1/payment_intents/pi_3Abc")
        self.assertEqual(get.call_args[1]["auth"], ("rk_test", ""))
        with mock.patch.object(PS, "STRIPE_API_KEY", ""):
            self.assertIsNone(PS.stripe_net("pi_3Abc"))  # من غير مفتاح: زي الأول
        with mock.patch.object(PS, "STRIPE_API_KEY", "rk_test"):
            self.assertIsNone(PS.stripe_net("../evil"))

    def test_repeat_creates_nothing(self):
        first = self.record()
        count = len(self.odoo.created)
        again = self.record()
        self.assertTrue(again["already_recorded"])
        self.assertEqual(again["move_ids"], first["move_ids"])
        self.assertEqual(len(self.odoo.created), count)

    def test_egp_payment_has_no_foreign_currency(self):
        self.record(currency="EGP", total=150, fee=0, allocations=[CREDIT["allocations"][0]])
        stripe = self.odoo.moves[0]
        self.assertEqual(self.lines(stripe), [(3171, None, 150.0, 0.0, None), (2698, 70, 0.0, 150.0, None)])
        self.assertNotIn("currency_id", stripe["line_ids"][0][2])

    def test_form_without_a_branch_uses_the_branch_in_the_code(self):
        self.odoo.journals[36] = {"id": 36, "company_id": [8, "ONL"]}
        ACCOUNTS.update({(1, "10604"): 1604, (8, "10601"): 8601})
        allocation = dict(CREDIT["allocations"][1], branch="")  # فورم 9: مفيش خانة فرع، والكود [BRO4] ONL
        result = self.record(total=150, fee=0, allocations=[allocation])
        self.assertEqual(len(self.odoo.moves), 3)
        self.assertEqual(self.odoo.moves[2]["journal_id"], 36)  # دفتر Fajr Online
        self.assertEqual(result["warnings"], ["branch_from_code:MA-2026-[BRO4] ONL-037526"])

    def test_without_a_branch_only_the_stripe_entry_is_made(self):
        allocation = dict(CREDIT["allocations"][1], branch="")
        with mock.patch.object(O, "branch_key", return_value=None):  # كود مافيهوش فرع معروف
            result = self.record(total=150, fee=0, allocations=[allocation])
        self.assertEqual(len(self.odoo.moves), 1)
        self.assertEqual(result["warnings"], ["no_branch:MA-2026-[BRO4] ONL-037526"])
        self.assertIn("الفرع غير محدد", self.odoo.moves[0]["line_ids"][1][2]["name"])

    def test_missing_account_or_unknown_student_writes_nothing(self):
        del ACCOUNTS[(9, "10601")]
        try:
            with self.assertRaises(PS.PaymentRecordError) as ctx:
                self.record()
            self.assertEqual(str(ctx.exception), "account_10601_missing_in_company_9")
        finally:
            ACCOUNTS[(9, "10601")] = 9601
        bad = copy.deepcopy(CREDIT["allocations"])
        bad[1]["student_code"] = "MA-2026-[BRO4] ONL-099999"
        with self.assertRaises(PS.PaymentRecordError):
            self.record(allocations=bad)
        self.assertEqual(self.odoo.created, [])

    def test_partner_owned_by_another_company_is_rejected(self):
        self.odoo.partner_company[80] = [1, "NCR"]
        with self.assertRaises(PS.PaymentRecordError) as ctx:
            self.record()
        self.assertEqual(str(ctx.exception), "student_partner_in_company_1")
        self.assertEqual(self.odoo.created, [])

    def test_up_to_12_students_in_one_payment(self):
        # فورم الدفع بقى لحد 12 طالب (FAJR_FF_MAX_SLOTS في البلجن)
        def payload(count):
            data = copy.deepcopy(CREDIT)
            data["allocations"] = [{"student_code": f"FM-2026-NCR-{i:06d}", "amount": 10, "branch": "NCR"} for i in range(1, count + 1)]
            data["total"], data["fee"] = 10 * count, 0
            return data
        self.assertEqual(len(PS.parse_payment(payload(12))["allocations"]), 12)
        with self.assertRaises(PS.PaymentInputError):
            PS.parse_payment(payload(13))

    def test_bad_credit_payloads(self):
        for change in ({"allocations": []}, {"allocations": [{"student_code": "C-123", "amount": 0}]},
                       {"allocations": [CREDIT["allocations"][0], CREDIT["allocations"][0]]},
                       {"allocations": [{"student_code": "", "amount": 5}]},
                       {"allocations": [{"student_code": "C-123", "amount": 5, "branch": "PARIS"}]}):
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


    def credit(self, channel):
        return {"source": "fluentforms", "kind": "credit", "order_id": "77", "currency": "USD", "total": 307.5,
                "paid_at": "2026-12-14", "fee": 7.5, "channel": channel,
                "allocations": [{"student_code": "FM-2026-NCR-000123", "amount": 150, "branch": "NCR"},
                                {"student_code": "FM-2026-DOK-000456", "amount": 150, "branch": "DOK"}]}

    def test_quick_payments_email_a_receipt_to_each_student(self):
        sent = []
        people = {"FM-2026-NCR-000123": "amira@example.com", "FM-2026-DOK-000456": "omar@example.com"}
        with mock.patch.object(A, "find_students_for_portal", lambda email, code=None: [
                {"name": "Student", "code": code, "email": people[code]}]), \
                mock.patch.object(A, "send_email", lambda to, name, subject, body, team_copy=True: sent.append((to, body)) or True):
            self.assertEqual(self.post(body=self.credit("quick")).get_json()["status"], "recorded")
            self.assertEqual([to for to, _ in sent], ["amira@example.com", "omar@example.com"])
            self.assertIn("150.00 USD", sent[0][1])
            self.assertIn("Dokki", sent[1][1])
            sent.clear()
            self.post(body=self.credit(""))  # الدفع بتسجيل الدخول: من غير إيصال
            self.record.return_value = dict(self.record.return_value, already_recorded=True)
            self.post(body=self.credit("quick"))  # نفس الدفعة تاني: مفيش إيصال تاني
        self.assertEqual(sent, [])
        self.assertEqual(PS.parse_payment(self.credit("Quick"))["channel"], "quick")
        self.assertEqual(PS.parse_payment(self.credit("other"))["channel"], "")


if __name__ == "__main__":
    unittest.main()
