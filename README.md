# Fajr-autom
# Fajr Online - Student Registration Automation

## Overview
Automated student registration for the **Online** department of Fajr Online Arabic Language Center.
Connects the WordPress admission form (Fluent Forms) → Flask webhook → Odoo + Moodle LMS + Brevo email.

**On-site submissions** create the student in Odoo only (no Moodle), in the branch chosen on the form, and email the
student code. See [On-site registration](#on-site-registration).

## Flow
1. Student fills the admission form on WordPress.
2. WPCode sends a webhook to Flask (`POST /webhook`, header `X-Webhook-Token`) – the snippet lives in [`wordpress/`](wordpress/README.md).
3. `study_mode = On-site` → Odoo only (see [On-site registration](#on-site-registration)). Missing/unknown
   `study_mode` → `400`.
4. Flask creates (or finds) the student in Odoo.
5. Flask looks the student up in Moodle:
   - already registered → sends an "already registered" email with a one-click "forgot your password" link
     (see [Password reset](#password-reset-for-returning-students));
   - new → creates the account (random password, forced change at first login),
     enrols in the placement course, adds to the Male/Female group, and sends the welcome email via Brevo.

## On-site registration

- The branch comes from the form (`branch`: `NCR` / `HAY8` / `DOK` / `MAD`). From abroad with no branch → Nasr City.
  No known branch → `skipped`, and the department registers the student by hand.
- The student is created in Odoo with that branch (the code follows the branch), the nationality, the address and the
  form's files (`ir.attachment`). The welcome email carries the student code. No Moodle account.
- **Same email, different student** (decided 2026-12-13): an on-site submission matches an existing Odoo student only
  when the email **and** the person match: the first name (and last name when both have one) or the Arabic name, and
  the birth date when both have one. Otherwise a new student with a new code is created on the same email (brothers
  and sisters on a parent's email). Their welcome email says the email is already used, and the Student Portal shows a
  button for each student on the email. Online registration still matches by email alone (one Moodle account per email).

## Webhook contract

Authentication: send `WEBHOOK_SECRET` in the header `X-Webhook-Token`
(`?token=` also works but ends up in server access logs). Without a configured secret the endpoint returns `503`.

| Field | Required | Notes |
|---|---|---|
| `study_mode` | yes | `Online` / `On-site` (case, spaces and dashes are ignored). Also accepted as `studyMode`, `study_type` |
| `email` | yes | trimmed and lower-cased; used as the Moodle username |
| `first_name`, `last_name` | yes | |
| `gender` | yes | `Male` / `Female` (any case). Anything else: student is created but **not** added to a group (`gender_unknown` warning) |
| `birth_date` | for Odoo | `YYYY-MM-DD`, or `DD/MM/YYYY` (set `BIRTH_DATE_ORDER=mdy` for `MM/DD/YYYY`) |
| `mobile` | no | |
| `arabic_name` | no | |
| `placement_slot` | no | the placement-test slot the student picked (also `placement_date`, `exam_date`); shown in the welcome email |

Responses (always JSON):

| HTTP | `status` | Meaning |
|---|---|---|
| 200 | `success` | everything done |
| 200 | `exists` | student already in Moodle |
| 200 | `partial` | account created but something failed – see `warnings` (`odoo_failed`, `enrol_failed`, `group_failed`, `gender_unknown`, `email_failed`) |
| 200 | `onsite` | on-site student created (or found) in Odoo, no Moodle |
| 200 | `skipped` | on-site submission without a known branch (`onsite_branch_missing`): handled manually |
| 400 | `error` | bad input or Moodle rejected the user (`study_mode_missing`, `study_mode_unrecognized`, `moodle_create_failed`, …) |
| 403 / 503 | | wrong secret / secret not configured |
| 502 | `error` | Moodle unreachable (nothing was created there) |

Details of failures are in the server log, never in the response.

## Environment Variables
Copy `.env.example` to `.env` and fill it. Required: `MOODLE_URL`, `MOODLE_TOKEN`, `BREVO_API_KEY`,
`ODOO_URL`, `ODOO_DB`, `ODOO_USERNAME`, `ODOO_PASSWORD`, `WEBHOOK_SECRET`.
`PORTAL_SECRET` is needed only for the student portal.
Optional settings (course/group/branch IDs, date order, timeouts) are listed in `.env.example`.

### Team copy of student emails

Set `TEAM_COPY_EMAIL` (an environment variable, not code, because this repository is public) and every email sent to a
student (welcome and "already registered") is also delivered to that address as a BCC, so the team can follow up. Leave it
empty for no copy. The copy shows the student's address in the *To* header. Note that the welcome email contains the
student's temporary password. If a copy is rejected, the student's email is still sent without it.
The password-reset email (below) is never copied to the team. The team copy of the "already registered" email does
contain that student's working reset link.

### Password reset for returning students

Moodle's own "forgot password" page only shows a generic message, so the "already registered" email links to
`/reset-password` on this service instead (the link falls back to Moodle's page if no public address is known).

1. The link carries a signed token (HMAC, derived from `WEBHOOK_SECRET`) that holds only the student's email and an
   expiry (`RESET_LINK_MINUTES`, default 60). Nothing is stored.
2. Opening it shows a confirmation page and changes nothing, so email link scanners cannot trigger a reset.
3. Pressing the button sets a new random temporary password in Moodle (change forced at next login unless
   `FORCE_PASSWORD_CHANGE=false`) and **emails** it to the student. The password is never shown on the page or logged.
4. A link works once, and the same email can be reset at most once per `RESET_COOLDOWN_MINUTES` (default 10).
5. Accounts are not touched when the email matches no account or more than one, or the account is suspended or does
   not use manual authentication: the student is told to contact `info@fajr.com`.

Setup: `PUBLIC_BASE_URL` (the public address of this service, no trailing slash) is only needed if
`RENDER_EXTERNAL_URL` is not set automatically (Render sets it). The Moodle web-service user behind `MOODLE_TOKEN`
must be allowed to call **`core_user_update_users`**: add it to the external service's function list.
Limits: the used-link list and the cooldown live in memory (per worker), so a restart forgets them; the link still
expires on its own.

### Student portal (phase 1: read-only)

A logged-in WordPress user sees their own data through the shortcode `[fajr_student_portal]`
([`wordpress/portal-snippet.php`](wordpress/README.md#student-portal-snippet)). Design notes: [`docs/student-portal-plan.md`](docs/student-portal-plan.md).

- WordPress holds no Odoo or Moodle credentials. On the server, it signs a token valid for 2 minutes with
  `PORTAL_SECRET` (a different value from `WEBHOOK_SECRET`) containing the logged-in user's email, and calls
  `GET /portal/me` with the header `X-Portal-Token`. The service identifies the student **only** from that token.
- The response contains, from Odoo: the student (`op.student`: name, code, group), studies (`op.student.course` +
  `op.batch`), results (`op.student.grade`: course, date, grade in %, passed / not passed / continuing, can move to the next
  level; only grades whose result sheet `op.student.result` is confirmed, or that have none), posted invoices with the amount still due (`account.move`) and upcoming fees
  (`op.student.fees.details` in draft); from Moodle: the visible courses with progress. On-site students usually have
  no Moodle account: they get an empty course list. Each section is limited to 50 records.
- `404 not_linked`: no Odoo student and no Moodle courses for that email. `409 ambiguous`: the email belongs to more than
  one Odoo student or Moodle account, so nothing is shown. A source or section that fails is `null` and listed in
  `unavailable`; the rest is still shown. Neither Odoo nor Moodle answering = `503`. Without `PORTAL_SECRET` the endpoint returns `503`.
- The Moodle web-service user must be allowed to call **`core_enrol_get_users_courses`** (add it to the external
  service's function list). Allowed since 2026-12-02.
- `tools/inspect_systems.py` is a read-only check of both systems (model/field names, counts, payment provider states,
  allowed Moodle functions; no student data). Run it with the service's environment variables:
  `python -I tools/inspect_systems.py`.
- **Student code**: Odoo identifies students by code. On the first portal visit the student is found by email and
  WordPress saves the code on the account (`fajr_student_code` user meta, set only from the service's answer); after
  that the token carries the code and the student is looked up by code. New students registering through the
  admission form get a WordPress account automatically (`wordpress/wpcode-snippet.php`) with the code saved when Odoo
  created them; existing students register on WordPress themselves. The `/webhook` response now includes
  `odoo.student_code`.
- **WordPress must prove the email belongs to the user**: the default WordPress registration does (the password is set
  from a link emailed to that address). A registration form that lets users choose a password without confirming the
  email would let anyone see another student's data.

#### Companies shown in the portal
Only invoices and class enrolments of the real companies are shown: `PORTAL_COMPANY_IDS` (default `1,2,3,8,9` =
Nasr City, Dokki, Maadi, Fajr Online, Hay El Thamen). The other Odoo companies exist for tax and accounting
adjustments (the association, the Quran programme, شركة الفجر, International/Turkey/Egypt/Centers) and are hidden.
Empty value = all companies.

### Payments from WordPress → Odoo (phase 3, built and tried on staging, not live yet)

Students pay on WordPress with Stripe (WooCommerce for books, Fluent Forms for registration). After a successful
payment WordPress posts the order to `POST /payments/webhook` (header `X-Webhook-Token` = `WEBHOOK_SECRET`) and the
service (`payments_service.py`) creates in Odoo, **as drafts for the accountant**: a customer invoice (`account.move`,
`out_invoice`) and an `account.payment` in the Stripe journal linked to it. Nothing is posted automatically.

- **Fee form (Fluent Forms, `kind: credit`)**: no invoice. Each student has the branch the payer chose, and the
  service creates the accountant's three draft journal entries (Stripe → `10502` transfers account → branch account
  → the student's account in the branch company). The online fee is not recorded. See `wordpress/README.md`.
- The student is found by the **student code** typed at checkout: exact match first, otherwise the same code
  ignoring spaces and letter case (searched by its final serial digits); a different serial or prefix never matches.
  Unknown or duplicated code → `422`.
- Books are matched by code (WooCommerce SKU = Odoo product *Internal Reference*); an unknown code becomes a line
  without product and is flagged in the invoice note. Shipping, fees and discounts are sent as lines.
- Company: the Stripe journal's company; the sales journal must be in the same company (`PAYMENT_*_JOURNAL_ID`).
  The branch analytic account is the student's branch (`op.student.branch`) with the same code in that company.
- The WordPress order number is stored in `invoice_origin` (`WC-1234`, `FF-77`), so sending the same order again
  creates nothing new (and completes a missing payment).
- Answers: `200 recorded/already_recorded`, `400` bad data, `422` cannot be recorded automatically (record by hand),
  `502` Odoo unavailable (WordPress retries after 15 min, 30 min, 1, 2, 4 and 8 h: about 16 hours).
- WordPress side: [`wordpress/payments-snippet.php`](wordpress/README.md#payments-snippet) (WooCommerce). Fluent Forms
  is not wired yet.
- In Odoo the accountant reviews the draft invoice, **posts the invoice first, then the payment** (posting the payment
  reconciles it with the invoice). Tried end to end on the staging database (2026-12-02).
- Every line gets an income account: the product's (or its category's); lines without a product take the sales
  journal's default account, or for books the `كتب` category account (`PAYMENT_BOOKS_CATEGORY`).

### If Odoo is down or slow

Each Odoo call waits at most `ODOO_TIMEOUT` seconds (default 10). If Odoo does not answer (timeout, network error,
502/503), registration still completes in Moodle and the welcome email is sent (without a student code), the response
carries the `odoo_failed` warning, and the student is queued for a retry: after `ODOO_RETRY_DELAY_MINUTES` (default 20)
the service tries to create the student in Odoo again, up to `ODOO_RETRY_MAX_ATTEMPTS` times (default 3, `0` disables it).
Log lines: `Odoo retry n/N scheduled`, `... succeeded`, and `Odoo retry GAVE UP ... add this student to Odoo manually`.

That in-memory queue is lost on a restart or deploy, so WordPress keeps its own durable queue (since plugin 1.12.0):

- **Alert:** when Odoo fails at registration the service emails `ODOO_ALERT_EMAIL` (default: `TEAM_COPY_EMAIL`) with the
  student's name, email, study mode and Odoo's reason.
- **WordPress queue (Fajr Portal → Odoo sync):** the entry is queued and a WordPress cron (every 10 minutes) sends the
  form entry to `POST /webhook/odoo` 90 minutes later, then after 2, 4, 8, 12 and 24 hours, 8 tries in all. On success
  the student gets an email with the student code ("Your Fajr Online student code"; on-site: the on-site welcome) and
  the code is saved on their WordPress account. Data errors (missing gender, Odoo validation) and the last failed try go
  to "Needs attention" (and the last one alerts the team again), with "Retry now" after fixing the entry.
- **Check old registrations:** the same tab queues every admission-form entry since a date (online only unless ticked).
  Students already in Odoo are left as they are and get no email; missing ones are created and emailed their code.

`POST /webhook/odoo` (same `X-Webhook-Token`, same body as `/webhook`) creates the student in Odoo only: no Moodle, no
welcome email. Answers `created` / `existed` (with `odoo.student_code` and `notified`), `pending` (the in-memory retry
is still due), `skipped` (on-site without a branch), `failed` (`retryable`, `error`) or `possible_duplicate`: no student
has this email but one with the same first and last name (and birth date when both have one) is in Odoo under another
email (staff changed it), so it is **not** created again. Flags: `notify` (email the code when created now),
`notify_existing` (also when it already existed: the original call may have created it after timing out), `final`
(alert the team if it fails).

A retry never creates a duplicate: the student is looked up by email first, then by name for `/webhook/odoo`.

Birth dates: a date Odoo cannot use is left out and the student is still created (the team completes it later):
an unreadable or impossible date, or one in the future (Odoo refuses those with "Birth Date can't be greater than
current date"). Before 2026-12-21 both made Odoo reject the whole student.

Before going live:
- the sender domain of `info@fajr.com` must be verified in Brevo (SPF/DKIM);
- if the Moodle web-service token or Brevo is restricted by IP, allow the server's IP.

## Passport reading service (`ocr/`)

A second service (`fajr-ocr`, root `ocr/`, now on the centre's server: see below) reads the machine-readable zone of a
passport photo or PDF with RapidOCR (ONNX, no system packages), checks the check digits and returns the passport number,
birth date, expiry date, sex and the name as a suggestion (`POST /read` with `X-Webhook-Token` = the same
`WEBHOOK_SECRET`; `GET /health`). It is separate because reading needs about 400 MB of memory. Images are read in memory
only and never logged or stored. A value is returned only when its check digit is right; characters of the passport
number are never guessed. Set `WEBHOOK_SECRET` on it and `FAJR_OCR_URL` in WordPress.

### On the centre's server (since 2026-12-26)

The free Render plan (512 MB) was too tight: reading peaks at about 430 MB for the whole service, and the instance was
killed for memory several times. The service now runs on the server that hosts fajr.com, listening on `127.0.0.1:8100`
only (not reachable from the internet), as the systemd unit `ocr/deploy/fajr-ocr.service`: one read at a time, 700 MB and
one CPU at most, low priority, user `fajrocr`, read-only file system. Install or update it as root:

```bash
sudo bash ocr/deploy/install.sh
```

It downloads `ocr/` from GitHub (`main`, or a branch/tag given as the first argument), installs Python 3.12 with `uv` under
`/opt/fajr-ocr` (Ubuntu 20.04's Python 3.8 is too old for the reading libraries), and checks `/health`. The secret goes in
`/etc/fajr-ocr.env` (`WEBHOOK_SECRET=` the same value as `FAJR_WEBHOOK_SECRET` in wp-config, mode 600) before the first
run. Then set `define('FAJR_OCR_URL', 'http://127.0.0.1:8100');` in wp-config; with a local address the form page no longer
wakes the service from the student's browser (plugin 1.15.5), and WordPress waits at most 45 s for it (plugin 1.15.6).
Logs: `journalctl -u fajr-ocr`. The old Render service is suspended (2026-12-26) and no longer in `render.yaml`.

## Run locally
```bash
python -m venv venv && source venv/bin/activate
pip install -r requirements.txt
cp .env.example .env      # then fill it
python app.py             # http://127.0.0.1:5003
```

## Tests
No network access needed (Moodle, Odoo and Brevo are mocked):
```bash
python -m unittest discover -s tests -v
```

## WordPress plugin
The WordPress code (`wordpress/*-snippet.php`) ships as one self-updating plugin, **Fajr Student Portal**.
`python tools/build_plugin.py` builds `dist/fajr-portal.zip`; on `main`, a version bump in
`wordpress/fajr-portal/fajr-portal.php` publishes a GitHub release that the site installs by itself.
See `wordpress/README.md`.

## Deployment
The app is a standard WSGI app: `gunicorn app:app --bind 0.0.0.0:$PORT --workers 2 --worker-class gthread --threads 8 --timeout 120` (threads keep `/health` answering while portal requests wait on Odoo and Moodle).
It needs a host that can run Python processes (a VPS, Render – see `render.yaml` – or similar);
shared web-hosting plans that only serve PHP cannot run it.
