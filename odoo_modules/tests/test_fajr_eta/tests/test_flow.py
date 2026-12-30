import io, json, os, base64, zipfile
from datetime import datetime, timedelta
from unittest.mock import patch
from odoo.tests import tagged
from odoo.exceptions import UserError
from odoo.addons.l10n_eg_edi_eta.tests.common import TestEGEdiCommon
from odoo.addons.l10n_eg_edi_eta.models.account_edi_format import AccountEdiFormat

SRC = os.environ['FAJR_SRC']
U = 'U' * 26; S = 'S' * 26; U2 = 'V' * 26


class Platform:
    """منصة وهمية: تحفظ المستندات وتعدّ مرات الإرسال."""
    def __init__(self):
        self.docs, self.posts, self.puts = [], 0, 0
        self.down = self.submission_lag = self.post_timeout = self.html = self.ignore_filter = False
        self.search_urls = []

    def __call__(self, fmt, data, url, method, is_access_token_req=False, production_enviroment=False):
        ok = lambda d: {'response': 'x', 'ok': True, 'content': b'', 'data': d}
        if is_access_token_req:
            return ok({'access_token': 't'})
        if self.down:
            return {'error': 'Read timed out', 'blocking_level': 'error'}
        if '/documents/search' in url:
            self.search_urls.append(url)
            if self.html:
                return ok({})
            name = url.split('internalID=')[1].split('&')[0].replace('%2F', '/')
            r = [d for d in self.docs if self.ignore_filter or d['internalId'] == name]
            return ok({'result': r, 'metadata': {'continuationToken': 'EndofResultSet'}})
        if method == 'POST':
            self.posts += 1
            req = json.loads(data['body'])['documents'][0]
            self.docs.append({'uuid': U, 'submissionUUID': S, 'internalId': req['internalID'], 'status': 'Valid'})
            if self.post_timeout:
                return {'error': 'Read timed out', 'blocking_level': 'error'}
            return ok({'submissionId': S, 'acceptedDocuments': [{'uuid': U, 'longId': 'L', 'internalId': req['internalID'], 'hashKey': 'h'}]})
        if method == 'PUT':
            self.puts += 1
            return ok(True)
        sub = url.rsplit('/', 1)[1]
        if self.submission_lag:
            return ok({})
        return ok({'documentSummary': [{'uuid': d['uuid'], 'status': d['status']} for d in self.docs if d['submissionUUID'] == sub]})


@tagged('post_install', '-at_install', 'fajr')
class TestFlow(TestEGEdiCommon):
    @classmethod
    def setUpClass(cls):
        super().setUpClass()
        buf = io.BytesIO()
        with zipfile.ZipFile(buf, 'w') as z:
            for r, _d, fs in os.walk(SRC):
                for f in fs:
                    p = os.path.join(r, f)
                    z.write(p, os.path.join('fajr_eta_helper', os.path.relpath(p, SRC)))
        with patch.object(type(cls.env['ir.module.module']), '_register_hook', lambda s: None, create=True):
            cls.env['ir.module.module'].with_user(cls.env.ref('base.user_admin'))._import_zipfile(buf)
        cls.process = cls.env.ref('fajr_eta_helper.action_process')
        cls.resend = cls.env.ref('fajr_eta_helper.action_resend')

    def setUp(self):
        super().setUp()
        self.p = Platform()
        p = self.p
        c = patch.object(AccountEdiFormat, '_l10n_eg_eta_connect_to_server', lambda *a, **k: p(*a, **k)); c.start(); self.addCleanup(c.stop)
        c = patch.object(self.env.cr, 'commit', lambda: None); c.start(); self.addCleanup(c.stop)

    def make(self, signed=True, error='<p>Read timed out</p>', old=True):
        m = self.create_invoice(invoice_line_ids=[{'product_id': self.product_a.id, 'price_unit': 100.0, 'quantity': 1, 'tax_ids': [(6, 0, [])]}])
        m.action_post()
        if signed:
            req = {'internalID': m.name, 'x': 'هدى "q" }', 'signatures': [{'value': 's'}]}
            self.env['ir.attachment'].create({'name': 'd', 'res_id': m.id, 'res_model': 'account.move', 'res_field': 'l10n_eg_eta_json_doc_file',
                'type': 'binary', 'raw': json.dumps({'request': req})})
            m.invalidate_recordset()
            m.write({'l10n_eg_is_signed': True, 'l10n_eg_signing_time': datetime.utcnow()})
        d = m.edi_document_ids
        d.write({'error': error, 'blocking_level': 'error' if error else False})
        self.env.flush_all()
        if old:
            self.env.cr.execute("update account_edi_document set write_date=%s where id in %s", (datetime.utcnow() - timedelta(minutes=30), tuple(d.ids)))
        self.env.invalidate_all()
        return m

    def go(self, act, m):
        r = act.with_context(active_model='account.move', active_ids=m.ids, active_id=m.ids[0]).run()
        self.env.invalidate_all()
        return r['params']['message']

    def doc(self, m, **k):
        d = {'uuid': U, 'submissionUUID': S, 'internalId': m.name, 'status': 'Valid', 'total': m.amount_total_signed, **k}
        self.p.docs.append(d); return d

    def test_found(self):
        m = self.make(); before = json.loads(base64.b64decode(m.l10n_eg_eta_json_doc_file))['request']
        self.assertIn('معالجة', m.x_eta_advice)
        self.doc(m); print(self.go(self.process, m), self.p.search_urls)
        self.assertEqual((m.edi_state, m.l10n_eg_uuid, m.l10n_eg_submission_number, self.p.posts), ('sent', U, S, 0))
        self.assertEqual(json.loads(base64.b64decode(m.l10n_eg_eta_json_doc_file))['request'], before)
        self.assertFalse(m.x_eta_advice)

    def test_lag_uses_search(self):
        m = self.make(); self.doc(m); self.p.submission_lag = True
        self.go(self.process, m); self.assertEqual((m.edi_state, self.p.posts), ('sent', 0))

    def test_saved_ids_lag_then_unknown(self):
        m = self.make(); d = self.doc(m, status='Submitted'); self.p.submission_lag = True
        print(self.go(self.process, m)); self.assertEqual((m.edi_state, m.l10n_eg_uuid, self.p.posts), ('to_send', U, 0))
        self.assertIn('ينتظر', m.x_eta_advice)
        d['status'] = 'Valid'; self.go(self.process, m); self.assertEqual((m.edi_state, self.p.posts), ('sent', 0))

    def test_absent_then_resend(self):
        m = self.make(); print(self.go(self.process, m)); self.assertEqual((m.x_eta_result, self.p.posts), ('absent', 0))
        print(self.go(self.resend, m)); self.assertEqual((m.edi_state, self.p.posts), ('sent', 1))

    def test_resend_too_soon(self):
        m = self.make(old=False); print(self.go(self.resend, m)); self.assertEqual(self.p.posts, 0)

    def test_resend_found(self):
        m = self.make(); self.doc(m); print(self.go(self.resend, m)); self.assertEqual((m.edi_state, self.p.posts), ('sent', 0))

    def test_resend_timeout_recovers(self):
        m = self.make(); self.p.post_timeout = True; print(self.go(self.resend, m)); self.assertEqual((m.edi_state, self.p.posts), ('to_send', 1))
        self.assertIn('معالجة', m.x_eta_advice)
        self.go(self.process, m); self.assertEqual((m.edi_state, self.p.posts), ('sent', 1))

    def test_down_and_bad_reply(self):
        for flag in ('down', 'html'):
            m = self.make(); setattr(self.p, flag, True)
            for a in (self.process, self.resend):
                print(self.go(a, m)); self.assertEqual((m.x_eta_result, self.p.posts, m.edi_state), (False, 0, 'to_send'))
            setattr(self.p, flag, False)

    def test_duplicate_mismatch_refused(self):
        m = self.make(); self.doc(m); self.doc(m, uuid=U2)
        for a in (self.process, self.resend): print(self.go(a, m)); self.assertEqual((m.x_eta_result, self.p.posts), ('duplicate', 0))
        self.p.docs = []; self.doc(m, total=5); self.go(self.resend, m); self.assertEqual((m.x_eta_result, self.p.posts), ('mismatch', 0))
        self.p.docs = []; self.doc(m, status='Invalid'); self.go(self.resend, m); self.assertEqual((m.x_eta_result, self.p.posts), ('refused', 0))
        self.p.docs = []; self.p.ignore_filter = True; self.doc(m, internalId='OTHER'); self.go(self.process, m); self.assertEqual(m.x_eta_result, 'absent')

    def test_unsigned_and_sent(self):
        m = self.make(signed=False, error=False); print(self.go(self.process, m), self.go(self.resend, m)); self.assertEqual(self.p.posts, 0)
        m2 = self.make(); self.doc(m2); self.go(self.process, m2)
        with self.assertRaises(UserError): self.go(self.process, m2)

    def test_cancel(self):
        m = self.make(); self.doc(m); self.go(self.process, m)
        m.button_cancel_posted_moves(); self.assertEqual(m.edi_state, 'to_cancel'); self.assertIn('الإلغاء', m.x_eta_advice)
        print(self.go(self.process, m)); self.assertEqual((m.edi_state, m.state, self.p.puts), ('cancelled', 'cancel', 1))

    def test_as_billing_user_and_views(self):
        user = self.env['res.users'].create({'name': 'b', 'login': 'bill', 'group_ids': [(6, 0, [self.env.ref('account.group_account_invoice').id])],
            'company_ids': [(6, 0, self.env.company.ids)], 'company_id': self.env.company.id})
        m = self.make(); self.doc(m)
        self.go(self.process.with_user(user), m); self.assertEqual(m.edi_state, 'sent')
        act = self.env.ref('fajr_eta_helper.action_problem_invoices')
        from odoo.tools.safe_eval import safe_eval
        a, b, c = self.make(), self.make(error=False), self.make(signed=False, error=False)
        dom = safe_eval(act.domain); got = self.env['account.move'].with_user(user).search(dom)
        self.assertEqual(got & (a | b | c | m), a | b | c)
        arch = act.search_view_id.arch
        from lxml import etree
        for f, want in (('problem', a), ('unsent', b), ('unsigned', c)):
            d = safe_eval(etree.fromstring(arch).find(f".//filter[@name='{f}']").get('domain'))
            self.assertEqual(self.env['account.move'].search(dom + d) & (a | b | c | m), want, f)
        self.env['account.move'].with_user(user).get_views([(v.view_id.id, v.view_mode) for v in act.view_ids] + [(act.search_view_id.id, 'search')])
