# Student portal – working notes

Status: **phase 1 built** (read-only): profile, studies, invoices and upcoming fees from Odoo, online courses from
Moodle. Results and timetable wait for a second inspection round.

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

## Inspection round 1 (Odoo 13.0-20221005, run in Render Shell with `tools/inspect_systems.py`)
- OpenEduCat modules installed: core, admission, fees, exam, attendance, timetable, assignment, parent, …
  Also `payment_stripe`, `payment_transfer`, `website_payment`, `website_sale`, `portal`, `point_of_sale`.
  No Helpdesk / Approvals / CRM / Project.
- Counts: op.student 34 209 · op.student.course 94 202 · op.batch 10 581 · op.student.fees.details 156 092 ·
  account.move 390 054 · account.payment 150 963 · sale.order 0.
- **Fees**: invoices are `account.move` (`out_invoice`), linked by `student_id` (field added on account.move) and by
  partner; `op.student.fees.details` holds fee lines (`state` draft/invoice/cancel, `invoice_id`). Sale orders unused.
- **Studies**: `op.student.course` → `op.course` + `op.batch` (dates, `study_type` group/semi-private/private,
  `timing_id` → op.timing). This covers on-site and online students.
- **Results**: OpenEduCat exam/marksheet models are empty. Candidates: `op.student.grade` and `student.evaluation`
  (custom, linked from op.student) – to inspect.
- **Timetable**: `op.session` has 4 records (unused); the batch time slot (`op.timing`, 75 records) is the schedule.
- **Attendance**: `op.attendance.line` empty.
- Moodle check failed with an HTTP error from the Render Shell (cause unknown; the script now prints the code).

## Phase 1 – what `/portal/me` returns now
| Item | Source | Status |
|---|---|---|
| Name, student code, group | Odoo `op.student` (by email, exact, case-insensitive) | built |
| Studies (course, group, dates, time) | Odoo `op.student.course` + `op.batch` | built |
| Invoices (total, still due, payment status) | Odoo `account.move` posted, by `student_id` or partner | built |
| Upcoming fees | Odoo `op.student.fees.details` state=draft | built |
| Online courses + progress | Moodle `core_user_get_users` → `core_enrol_get_users_courses` | built (WS function must be allowed) |
| Results / grades | `op.student.grade` / `student.evaluation` (Odoo) or Moodle grades | round 2 |

Rules: email shared by several Odoo students or Moodle accounts → `409 ambiguous`, nothing shown.
Nothing found anywhere → `404 not_linked`. A source or section that fails is `null` and listed in `unavailable`;
the rest is still shown. Up to 50 records per section.

## Phase 3 idea (payments)
Odoo already has Stripe (`payment_stripe`) and the customer portal (`account.move.access_token`). Paying an invoice
could reuse Odoo's own invoice payment page instead of a WordPress gateway, if sys.fajr.com is reachable by students
and Stripe is active (round 2 prints the payment providers' state).

## Known facts
- Odoo: https://sys.fajr.com, database `Fajr`, **version 13.0** (OpenEduCat, `op.student`).
  Odoo 13 has no API keys: the integration user authenticates with its password.
- Moodle: https://learn.fajr.com.
- Cloud environment `fajr-autom` allows only sys.fajr.com and learn.fajr.com.

## Next steps
1. Round 2 of `tools/inspect_systems.py` in Render Shell: results models, time slots, payment providers, Moodle error.
2. Add results to the portal from what round 2 shows.
3. Deploy: set `PORTAL_SECRET` on Render and `FAJR_PORTAL_SECRET` in `wp-config.php`; allow
   `core_enrol_get_users_courses` for the Moodle token; add the shortcode page.

## Still open
- Service list, which have fees, Helpdesk/Approvals module or not (phase 2).
- Payment gateway, currencies, pay existing invoices only or buy new items too (phase 3).
- WooCommerce? Same site or subdomain? Arabic + English? (labels are English for now, in `fajr_portal_text()`).
