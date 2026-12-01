# Student portal – working notes

Status: **phase 1 skeleton built** (read-only: profile + Moodle courses). Fees, results and timetable wait for
inspecting Odoo and Moodle with read-only credentials.

## Goal
A student portal on the WordPress site. The student logs in on WordPress and sees their own data
(courses studied, payments, results, timetable, …), requests services and pays online; everything is
recorded in Odoo against their student number.

## Architecture
- WordPress = UI + login only. No Odoo/Moodle credentials inside WordPress.
- The existing Flask service is the portal API: it is the only component that talks to Odoo and Moodle.
- The server derives the student from the logged-in session, never from a student ID sent by the browser.
- Phases: 1) read-only views → 2) service requests → 3) online payments.

### How WordPress and the service talk (built)
- Shortcode `[fajr_student_portal]` (`wordpress/portal-snippet.php`) runs on the WordPress server for the logged-in user.
- It signs a token: `base64url(json{e: email, u: wp user id, x: expiry, n: nonce})` + HMAC-SHA256 with a key derived
  from `PORTAL_SECRET` (`portal_tokens.py`, same algorithm in PHP; a test checks they match). Valid 120 s; the server
  rejects any token whose expiry is more than 300 s ahead.
- `GET /portal/me` with `X-Portal-Token`: the email comes only from the verified token.
- The browser never calls the service, so no CORS and no token in the page.
- Phase 2 (writes) must add a single-use nonce check (tokens are replayable for 2 minutes, acceptable for reads only).

## Decisions (answers from the owner)
1. **Accounts**: students create their WordPress account themselves; they are linked to Odoo/Moodle by **email**.
   This relies on WordPress proving the email (default registration: password set from an emailed link).
2. **Sources**:
   - Online students: finance from **Odoo**, study (courses, results) from **Moodle**.
   - On-site students: **Odoo only**.
   - Moodle may later be changed so that all data is recorded in Odoo.
   - The owner asked Claude to inspect the systems to confirm the models.
3. **Fees in Odoo 13**: unknown, to be found by inspection (`account.move`, `op.student.fees.details`, `sale.order`).

## Phase 1 – what `/portal/me` returns now
| Item | Source | Status |
|---|---|---|
| Name, student code, group | Odoo `op.student` (by email, exact, case-insensitive) | built |
| Courses + progress | Moodle `core_user_get_users` → `core_enrol_get_users_courses` | built (WS function must be allowed) |
| Fees / payments | Odoo (model unknown) | waiting for inspection |
| Results / grades | Moodle (online) / Odoo (on-site) | waiting for inspection |
| Timetable | ? | waiting for inspection |

Rules: email shared by several Odoo students or Moodle accounts → `409 ambiguous`, nothing shown.
Nothing found anywhere → `404 not_linked`. One system down → the other is still shown (`unavailable`).

## Known facts
- Odoo: https://sys.fajr.com, database `Fajr`, **version 13.0** (OpenEduCat, `op.student`).
  Odoo 13 has no API keys: the integration user authenticates with its password.
- Moodle: https://learn.fajr.com.
- Cloud environment `fajr-autom` allows only sys.fajr.com and learn.fajr.com.

## Next steps
1. Add read-only credentials in the `fajr-autom` environment settings (never in chat or in this repo):
   `ODOO_USERNAME`, `ODOO_PASSWORD`, `MOODLE_TOKEN` (a separate read-only web service).
2. Inspect: which fee model is used, where on-site courses/results live in OpenEduCat
   (`op.student.course`, `op.batch`, `op.marksheet.line`, `op.session`…), and which Moodle grade functions are allowed.
3. Add fees, results and timetable to `/portal/me` (or separate endpoints) and to the shortcode.
4. Deploy: set `PORTAL_SECRET` on Render and `FAJR_PORTAL_SECRET` in `wp-config.php`; allow
   `core_enrol_get_users_courses` for the Moodle token; add the shortcode page.

## Still open
- Service list, which have fees, Helpdesk/Approvals module or not (phase 2).
- Payment gateway, currencies, pay existing invoices only or buy new items too (phase 3).
- WooCommerce? Same site or subdomain? Arabic + English? (labels are English for now, in `fajr_portal_text()`).
