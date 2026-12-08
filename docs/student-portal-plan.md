# Student portal – working notes

Status: **phase 1 built** (read-only): profile, studies (with the group's time slot), results, invoices and upcoming
fees from Odoo, online courses from Moodle. Inspection round 2 done (2026-12-01). Moodle functions fixed and the whole
portal tested end to end on 2026-12-02.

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
- It signs a token: `base64url(json{e: email, u: wp user id, x: expiry, n: nonce, c: saved student code (optional)})`
  + HMAC-SHA256 with a key derived
  from `PORTAL_SECRET` (`portal_tokens.py`, same algorithm in PHP; a test checks they match). Valid 120 s; the server
  rejects any token whose expiry is more than 300 s ahead.
- `GET /portal/me` with `X-Portal-Token`: the student code / email come only from the verified token. With a code the
  service looks the student up by code (falls back to the email if that code no longer exists); Moodle is looked up
  with the Odoo student's email.
- The browser never calls the service, so no CORS and no token in the page.
- Phase 2 (writes) must add a single-use nonce check (tokens are replayable for 2 minutes, acceptable for reads only).

## Decisions (answers from the owner)
1. **Accounts and the student code** (updated 2026-12-02): Odoo identifies students by their **student code**, and
   every transaction must be tied to it.
   - **Existing students** register on WordPress themselves with their email (no bulk account creation). On their
     first portal visit the service finds the student by email; if found (exactly one), WordPress saves the code on
     the account (user meta `fajr_student_code`, written only from the service's answer, never from user input).
     From then on the portal and the WooCommerce checkout use that code. Email not found → "not linked" message;
     email on several students → nothing shown.
   - **New students** (admission form; online now, an on-site copy of the form later): the registration snippet
     creates the WordPress account with their email and sends WordPress's "set your password" link. If Odoo created
     the student in that same request, the code is saved on the account at once; otherwise (on-site, Odoo down,
     student already in Odoo) it is linked on the first portal visit.
   - This relies on WordPress proving the email: accounts get their password only through the emailed link.
     A registration form that lets someone pick a password without confirming the email must not be used.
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

## Inspection round 2 (2026-12-01, run from the cloud environment with `python -I tools/inspect_systems.py`)
- **Odoo database name**: the `ODOO_DB` value in the cloud environment does not exist on the server
  (`database ... does not exist`). The script now lists the server's databases in that case; round 2 ran against the
  production database. → Fixed: `ODOO_DB` now points to the production database in the cloud environment and on Render
  (confirmed by the owner, 2026-12-01).
- **Results = `op.student.grade`** (90 667 records; 51 for the 200 most recent students). Fields: `student_id`,
  `course_id`, `date`, `grade` (float), `state` (pass 72 827 / fail 17 755 / continuous 85), `timing_id` → op.timing,
  `next_course` (bool: may move to the next level), `register_id`, `result_id` → `op.student.result`.
  `op.student.result` (9 993 result sheets: `batch_id`, `course_id`, `state` draft/confirmed/review) groups the grades:
  87 995 grades are on confirmed sheets, 1 107 on sheets under review, 0 on drafts, ~1 565 have no sheet.
  → The portal shows grades whose sheet is confirmed or that have no sheet; grades under review stay hidden
  (confirmed by the owner). The owner said `grade` is a percentage, but real 2026 grades are mostly 100–200
  (lowest pass 114; a handful of outliers such as 3461) → shown as a plain number until the maximum is confirmed
  (`FAJR_PORTAL_GRADE_MAX`).
- `student.evaluation` has only 11 records (placement/exam dates with expiry; 0 for recent students) → not used.
- **Timetable**: `op.timing` = a named time slot (`name`, `hour`, `minute`, `am_pm`, `duration`). The group's slot is
  already shown in "studies" (`op.batch.timing_id`). `op.batch.line` (453 records: `batch_id`, `date`, `day`, `hours`,
  `timing_id`) is a per-day schedule used for very few groups → not shown for now. Attendance is still empty.
- **Payments**: `payment.acquirer` → **Stripe is installed but `disabled`**; only Wire Transfer is enabled;
  `payment.transaction` = 0. Paying through Odoo's invoice page needs Stripe enabled with keys first.
- **Moodle** – two problems:
  1. Cloudflare in front of Moodle answers **HTTP 403 with error 1010** to Python's default `Python-urllib`
     User-Agent (that was the round-1 failure). The script now sends its own User-Agent. The service uses `requests`,
     whose User-Agent passes.
  2. With the token, `core_webservice_get_site_info` returns **`accessexception`** (function not in the token's
     external service). Probing each function: `core_user_get_users` allowed; **`core_enrol_get_users_courses`,
     `gradereport_overview_get_course_grades`, `gradereport_user_get_grade_items`,
     `core_completion_get_course_completion_status`, `core_calendar_get_action_events_by_timesort` not allowed**;
     `mod_attendance_get_sessions` answers (plugin present).
  → Until `core_enrol_get_users_courses` is added in *Site administration → Server → Web services → External services
  → (the token's service) → Functions*, every student with a Moodle account gets `moodle_courses: null` and
  `unavailable: ["moodle"]`. Adding `core_webservice_get_site_info` lets the script list the allowed functions.

## Moodle re-check (2026-12-02, after the owner fixed the token's external service)
- Moodle **4.5.16+**. The token's service now allows 9 functions: `core_course_get_categories`,
  `core_course_get_courses`, `core_enrol_get_users_courses`, `core_group_add_group_members`,
  `core_group_get_course_groups`, `core_user_create_users`, `core_user_get_users`, `core_webservice_get_site_info`,
  `enrol_manual_enrol_users`.
- `core_user_update_users` was missing (password reset broken since 17 Nov); the owner added it the same day →
  10 functions, and every Moodle function the service calls is allowed (checked without changing any account).
- End-to-end test of `/portal/me` (production Odoo + Moodle, 5 recent online students, only counts printed): all
  `200 ok`, Moodle courses shown (0–13 per student), results 1–14, nothing `unavailable`.

## Phase 1 – what `/portal/me` returns now
| Item | Source | Status |
|---|---|---|
| Name, student code, group | Odoo `op.student` (by email, exact, case-insensitive) | built |
| Studies (course, group, dates, time) | Odoo `op.student.course` + `op.batch` | built |
| Invoices (total, still due, payment status) | Odoo `account.move` posted, by `student_id` or partner | built |
| Upcoming fees | Odoo `op.student.fees.details` state=draft | built |
| Online courses + progress | Moodle `core_user_get_users` → `core_enrol_get_users_courses` | built, works (2026-12-02) |
| Results (course, date, grade, pass/fail/continuing, next level) | Odoo `op.student.grade`, confirmed sheets or none | built |
| Group time slot | Odoo `op.batch.timing_id` → `op.timing` (in "studies") | built |
| **Timetable "My classes"** (replaces the Classes page) | Odoo `op.batch`: current/upcoming groups with time, `classroom_id`, `faculty_id` (all 187 running groups have them, 2026-12-02) | built |
| Moodle grades | `gradereport_*` functions | blocked: not allowed for the token |

Rules: email shared by several Odoo students or Moodle accounts → `409 ambiguous`, nothing shown.
Nothing found anywhere → `404 not_linked`. A source or section that fails is `null` and listed in `unavailable`;
the rest is still shown. Up to 50 records per section.

## Phase 3 – payments (owner's decisions, 2026-12-02)
- **Payments are taken on WordPress with Stripe** and every payment must be **recorded in Odoo**:
  books → **WooCommerce**; registration fees → **Fluent Forms** payment forms; other items later.
- **Everything is recorded as a draft** for the accountant to review and post.
- **The payer is identified by the student code** (`op.student.name_seq`): the code saved on the WordPress account,
  or typed at checkout by someone who has none (e.g. a parent buying for a student).
- **Books are recorded by their code** (WooCommerce SKU = Odoo product `default_code`; all 179 books have one).
- **Branches**: each branch has a code in Odoo. The student's branch is `op.student.branch` → analytic account
  (`BR01` DOK, `BR02` MAD, `BR03` NCR, `BRO4` ONL); the same codes exist once per company, so the invoice gets the
  analytic account with the student's branch code inside the invoice's company. The code also appears inside the
  student code (`FM-2005-NCR-001634`).
- Odoo facts (read-only, 2026-12-02): 12 companies. The **Stripe journal (id 80) exists only in company
  "مركز فجر مدينة نصر"** (EGP), together with sales journals "مبيعات الكتب" (id 9) and "مطالبات الطلاب" (id 1); the
  registration journal "التسجيل" (id 45) is in another company (Maddi), so it cannot be used with the Stripe journal.
  2 student codes are duplicated in Odoo (rejected as ambiguous). The books sales journal (id 9) has **no default
  income account**: lines without a product (shipping, unknown code) take the income account of the `كتب` category
  (40601 ايرادات كتب وشرائط); books take their product/category account.

### Built (branch `claude/wonderful-cori-hp41o1`, not deployed; tried on staging 2026-12-02)
- `POST /payments/webhook` (`app.py`) + `payments_service.py`: draft `account.move` (`out_invoice`, `student_id`,
  branch analytic, lines by product code, Stripe reference and checks in the note) + draft `account.payment` in the
  Stripe journal linked through `invoice_ids`. Idempotent by `invoice_origin` (`WC-<order>` / `FF-<entry>`).
  Journal IDs from `PAYMENT_STRIPE_JOURNAL_ID` (80), `PAYMENT_BOOKS_JOURNAL_ID` (9),
  `PAYMENT_REGISTRATION_JOURNAL_ID` (1); the code refuses journals from different companies.
- `wordpress/payments-snippet.php`: WooCommerce student-code field (classic checkout), sends Stripe orders after
  `woocommerce_payment_complete`, order notes, 5 retries.
- Tests: `tests/test_payments.py` (fake Odoo).

### Staging test (stage_db, 2026-12-02, owner's OK)
- Test order `WC-TEST-20261202` (2 books + shipping = 550 EGP, Stripe ref `pi_TEST_claude`) for a BR03 student:
  draft invoice 458915 (books journal, branch `[BR03] NCR`, both lines on 40601) and draft payment 205130 (Stripe
  journal, method Manual, linked). Sending it again created nothing. Accountant steps done on staging: invoice posted,
  then payment posted → invoice **paid**, residual 0. The records are left on staging for the accountant to look at.
- First try failed: the shipping line had no account (books journal without default account) → fixed, see above.
- Staging's company currency is EUR (production: EGP), so staging converted the amounts; production will not.
- The payment method *Manual* is accepted on the Stripe journal although its incoming methods list is empty.

### First live payment (2026-12-02)
- Fluent Forms entry 10704 (form 4) reached `/payments/webhook` at 18:04 UTC → the Fluent Forms Pro paid event works.
  Rejected `422 student_not_found`: the code in the entry did not match Odoo exactly (the owner's test account code
  does). → Codes typed by hand are now also matched ignoring spaces and letter case (checked read-only on production).

- Entry 10704's code was the serial only (`037526`, one student in Odoo). Owner's decision: **payments require a
  logged-in, linked student account** (form 4), so the code always comes from the account, never typed.

### Owner's decisions (2026-12-03): parents and credit
- One email may belong to several students (children), and a parent may pay for children on other emails.
- **Several students per account**: all students on the verified email appear as capsules; children on other emails
  are added with **a confirmation code emailed to the child's Odoo email** (owner's choice over staff linking in
  `op.parent`).
- **Form payments are recorded as credit** on each student's account (draft `account.payment` per student, no fees
  invoice) so that staff invoices are not duplicated; the 2.5 % online fee is a small invoice paid from the first
  student's payment. The fee form can pay for several students at once (`pay_for` + `amount_1..5`).

### Credit flow tried on staging (stage_db, 2026-12-03)
- Payload `FF-TEST-CREDIT-1`: two real students (BR03), 150 + 150 USD + 7.5 USD fee; the second code typed in
  lowercase without spaces. → fee invoice 7.5 USD (student-claims journal) + draft payment 157.5 USD linked to it for
  the first student + draft payment 150 USD (no invoice) for the second, both with the branch analytic. Repeat = no-op.
- Accountant steps: posting the fee invoice and both payments → fee invoice **paid**, 150 USD left as **credit** on
  each student.
- A staff invoice of 2,000 **EGP** for the second student then showed that credit under *Outstanding credits*
  (converted by Odoo); *Add* paid the invoice in full. So the USD credit settles EGP staff invoices.
- Odoo was unreachable (503, then no answer) from ~04:30 to ~05:30 UTC on 2026-12-03; no registration came in meanwhile.

### Still to decide / do
1. Deploy (merge to `main`) and install `wordpress/payments-snippet.php`; first real orders: check the drafts.
2. Company: all Stripe payments are recorded in the Stripe journal's company ("مركز فجر مدينة نصر"), with the
   student's branch as analytic account (owner: payments go through Stripe).
3. Currency (owner): EGP and USD. The Stripe journal has no own currency (company EGP); USD payments are recorded in
   USD on it (tried on staging).
4. Fluent Forms fee payment form (form 4) – **built** (2026-12-02): fields `student_code`, `input_text` (course),
   `custom-payment-amount` (studying fees), `custom-payment-amount_1` (2.5 % online fee, recorded as its own line).
   Hook `fluentform/after_payment_status_change` → paid + Stripe. Tried on stage_db in USD: draft invoice in the
   student-claims journal (branch `[BRO4] ONL`, both lines on 40101) + linked USD payment, repeat = no-op, posting
   both → paid. Open: should a payment also close the matching draft `op.student.fees.details` line?
5. Refunds in WooCommerce/Stripe: credit note in Odoo or by hand (now: by hand).
6. WooCommerce checkout type (classic vs block) on the live site.

## Stripe net amount (2026-12-08, owner)
- The 2.5 % surcharge rarely equals Stripe's real fee (150 $ paid -> 148 $ net). Entry 1 now debits Stripe with the
  net from Stripe's balance transaction (restricted read key on Render), credits each student their full amount, and
  puts the difference on 50602 in the same entry. Replaces the month-end adjustment. Stripe balance is in USD.
- Tried on stage_db with a simulated 148 $ net: balanced entry, 2 $ on 50602.

## Adding a student by number, without email (2026-12-07, owner)
- 79 % of students registered since 2025 have no valid email (4,718 of 5,970). Among them the confirmation detail is
  the mobile number for 97 % (475 fields hold two numbers: either is accepted), the date of birth for 2 %, and 39
  need the team's approval. Placeholders are ignored (birth date 2000-01-01, passport "@", "000000"...).
- 3 tries per confirmation; 3 wrong answers for a student in 24 h send the payer to an approval request.
- Tried on stage_db: serial -> mobile -> linked; 3 wrong answers -> request for approval.

## On-site registration (2026-12-06, owner)
- Admission form: branch dropdown (`branch`: NCR / HAY8 / DOK / MAD). On-site = Odoo only, in the chosen branch; the
  code follows the branch. No category/price list (staff set them). Welcome email with the code; no Moodle.
- Tried on stage_db: dummy students in each branch got `MA-2026-NCR-…`, `MA-2026-فجر الحي الثامن-…`,
  `MA-2026-Dokki branch-…`, `MA-2026-Maddi-…`.
- Later: pre-select the branch in the payment form from Odoo (branch `claude/wonderful-cori-hp41o1`, commit 4c98c12),
  once on-site students are registered in their real branch.

## Real companies only (2026-12-05, owner)
- Some Odoo companies are not real (tax/accounting adjustments). The portal shows invoices and enrolments only from
  companies 1, 2, 3, 8, 9 (`PORTAL_COMPANY_IDS`). Before the change, 3,522 invoices of جمعية فجر للغة العربية and 30 of
  برنامج تحفيظ القرآن could appear to students. Grades and upcoming fees have no company in Odoo.

## Fee payments by branch (2026-12-05, owner's decisions)
- The payer chooses a **branch for each student** (the code is not reliable: students change branch).
- Odoo entries follow the accountant's manual process, all drafts: Stripe → `10502 وسيط للتحويلات` (Nasr City);
  `10502` → branch account in Nasr City (`10602` Maadi, `10603` Dokki, `10604` Online, `10607` Hay El Thamen;
  Nasr City students → their account directly); in the branch company `10601 مدينة نصر` → the student's account.
- The 2.5 % online fee is not recorded (Stripe deducts it). No earlier form payments needed migrating.
- Tried on stage_db (FF-TEST-BRANCH-1, USD, Hay El Thamen + Nasr City students): 4 draft entries, balanced, repeat = no-op.
- Assumed branch companies: Dokki 2, Maadi 3, Online 8 (Fajr Online), Hay El Thamen 9; general journals 42, 46, 36, 96
  (Nasr City: 3 عام). To confirm with the accountant.

## WordPress plugin (2026-12-04, owner: "convert the snippets to a plugin")
- The three snippets are packaged as one plugin, **Fajr Student Portal** (`wordpress/fajr-portal/`), built by
  `tools/build_plugin.py` (snippets copied in unchanged) and published as a GitHub release by
  `.github/workflows/plugin-release.yml` when the version in `fajr-portal.php` changes on `main`.
- The site updates itself from those releases (WordPress auto-updates, or "البحث عن تحديث الآن"), so the many
  small changes expected next month no longer need copy-paste into Code Snippets.
- Safe switch: the plugin stays off while any old snippet is active, then takes over once they are deactivated.
- Every future change to `wordpress/*-snippet.php` must bump the plugin version in the same PR.

## Known facts
- Odoo: https://sys.fajr.com, **version 13.0** (OpenEduCat, `op.student`). The database name `Fajr` noted earlier does
  not exist on the server (round 2); `ODOO_DB` now holds the production database's name (cloud environment and Render).
  Odoo 13 has no API keys: the integration user authenticates with its password.
- Moodle: https://learn.fajr.com.
- Cloud environment `fajr-autom` allows only sys.fajr.com and learn.fajr.com, plus api.render.com through a saved
  Render API key (2026-12-02): services, deploys and logs are readable; environment variables are not (403).
- Render check (2026-12-02): the live deploy is still commit `9f55775` (17 Nov), so the portal is **not deployed** yet.
  Odoo works from Render (students created on 28 Nov and 1 Dec). On 27 Nov Odoo timed out for about an hour and one
  registration gave up after 3 retries (log: `Odoo retry GAVE UP`): that student must be added to Odoo by hand.

## Next steps
1. Moodle: nothing required now. Later `gradereport_overview_get_course_grades` if online grades should come from Moodle.
2. Deploy: set `PORTAL_SECRET` on Render and `FAJR_PORTAL_SECRET` in `wp-config.php`; add the shortcode page.
3. Phase 3: see "Still to decide / do" above (staging test first, then Fluent Forms).

## Still open
- Service list, which have fees, Helpdesk/Approvals module or not (phase 2).
- Phase 3 questions: see "Phase 3 – payments".
- Same site or subdomain? Arabic + English? (labels are English for now, in `fajr_portal_text()`).
