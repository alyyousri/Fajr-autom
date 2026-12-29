# WordPress side

All the WordPress code is now one plugin, **Fajr Student Portal** (`fajr-portal/`), which updates itself
from GitHub releases. The three `*-snippet.php` files stay the source of truth: `tools/build_plugin.py` copies them
into the plugin (`wpcode-snippet.php` → `includes/registration.php`, `portal-snippet.php` → `includes/portal.php`,
`payments-snippet.php` → `includes/payments.php`). Edit the snippet files only; never commit files into
`fajr-portal/includes/` except `updater.php`.

## The plugin (Fajr Student Portal)

### First install (moving from Code Snippets)
1. Check `wp-config.php` has both secrets: `FAJR_WEBHOOK_SECRET` and `FAJR_PORTAL_SECRET` (and any other `FAJR_…`
   setting you changed inside a snippet). The plugin reads everything from `wp-config.php`.
2. Download `fajr-portal.zip` from the latest release
   (https://github.com/alyyousri/Fajr-autom/releases/latest) → Plugins → Add New → Upload Plugin → Activate.
   While the old snippets are active the plugin **stays off** and shows a yellow notice (no duplicate functions,
   no downtime).
3. Code Snippets → deactivate the three Fajr snippets (registration, portal, payments). From the next page load the
   plugin runs the same code. If a secret is missing from `wp-config.php` a red notice says which one.
4. Plugins → Fajr Student Portal → **Enable auto-updates** (recommended).
5. Test: open the portal, the payment page, and look at Fluent Forms entry logs. To roll back, deactivate the plugin
   and activate the snippets again.

### Updates
- Every change merged into `main` that bumps `Version:` **and** `FAJR_PORTAL_VERSION` in `fajr-portal/fajr-portal.php`
  (both must match; a test checks it) is built, tested and published as release `vX.Y.Z` by
  `.github/workflows/plugin-release.yml`. A merge without a version bump publishes nothing.
- WordPress checks GitHub twice a day (cached 6 h, 1 h after a failure); the plugin row has a
  **"البحث عن تحديث الآن"** link to check immediately. With auto-updates on, WordPress installs it by itself.
- The updater only accepts `fajr-portal.zip` from `github.com/alyyousri/Fajr-autom/releases/download/…`, ignores
  drafts and pre-releases, and sends nothing to GitHub. "View details" shows the release notes.
- Build locally: `python tools/build_plugin.py` → `dist/fajr-portal.zip`.

## Arabic name and camera button (plugin 1.15.0)

- **Arabic name** (`arabic_name`, admission form and form 8) is **optional**: many students have no Arabic keyboard.
  When filled it must be in Arabic letters ("Please write your full name in Arabic letters"); when empty the service
  writes it from the English name (`arabic_names.py`: common names such as Muhammad, Fatima, Abdul Rahman from a
  dictionary, other names by sound; the staff can correct it in Odoo). It is saved in the student's Arabic name field;
  the main Odoo name stays the English first and last name, as the staff write it (before, the Arabic name replaced it).
- **"📷 Take a photo"** next to the passport upload (back camera) and the personal photo (front camera, plugin 1.15.2)
  (`FAJR_CAMERA_FIELDS`, default `Passport_Copy:environment,personal_photo:user`; `''` turns the buttons off): opens the phone camera directly, while the upload button still offers
  the gallery and files. The photo goes into the same upload field, so Fluent Forms uploads it and the passport
  autofill runs as usual.

## Photos shrunk before upload (plugin 1.15.3)

The web server drops any upload larger than PHP's limit (2 MB on 2026-12-26, read from `wp_max_upload_size()`), although the
Fluent Forms fields allow 10 MB: the file then arrives empty and the student sees a misleading "The personal_photo field is
required". Phone camera photos are usually 3 MB or more. So for `personal_photo` and `Passport_Copy` (`FAJR_SHRINK_FIELDS`;
`''` turns it off) the page shrinks an image above the limit in the browser before Fluent Forms uploads it (longest side
2000 px, JPEG, under 90% of the limit), and the passport reader gets the same smaller file. A file that cannot be shrunk
(a PDF over the limit, or a photo format the browser cannot open, such as HEIC on some Android phones) is refused at once
with its size and the limit. Raising `upload_max_filesize` and `post_max_size` on the server is still worth doing for PDFs (done on
2026-12-26: 12 MB / 16 MB in `public_html/.user.ini`).

Since 1.15.4 the passport reader sends the image to `admin-ajax.php` as an uploaded file (multipart), not as base64 text:
the server's ModSecurity refuses a request whose non-file data is over 1 MB (413), and base64 is a third larger than the
file. WordPress turns the file into base64 for the reading service; the old `data` field still works for cached pages.

## Payment retries cover a night (plugin 1.15.0)

When Odoo cannot be reached while a payment is recorded (the Odoo server stops for hours at night), the plugin retries
after 15 min, 30 min, 1 h, 2 h, 4 h and 8 h (`FAJR_PAYMENTS_MAX_TRIES`, default 7: about 16 hours) before marking the
payment or order "record by hand". Each retry is noted on the WooCommerce order or in the Fluent Forms entry log.
A retry never records a payment twice.

## Student results by code without loading the server (plugin 1.17.0)

After the 28 Dec announcement the sites went down: every search on the results page was a full PHP request
(wpDataTables). The search now runs no PHP on the website:

- The results stay in **wpDataTables table 33** (`FAJR_RESULTS_TABLE_ID`), entered as before. WordPress sends a copy to
  the Fajr-autom service within 10 minutes of any change, or at once with **Fajr Portal → Results → Publish now**.
  Columns hidden in wpDataTables and its `wdt_*` columns are not sent; the code columns always are.
- A page with the shortcode **`[fajr_results]`** shows a search box. The visitor types the student code or its number
  (`FAJR_RESULTS_CODE_COLUMNS`, default `كود الطالب,رقم الطالب`); the browser asks the service directly
  (`/results/lookup`), which answers from memory in milliseconds. The page has no nonce, so the page cache can serve it. The box says "Student code - كود الطالب"
  (`[fajr_results placeholder="…"]` to change it, plugin 1.17.1); the number alone still works.
- A number shared by several students asks for the full code. 30 searches per visitor every 10 minutes
  (`RESULTS_MAX_LOOKUPS` on the service). Only pages on fajr.com may call it (`RESULTS_ALLOWED_ORIGINS`).
- After a restart the service asks WordPress for the copy (`/wp-json/fajr/v1/results-export`, with the webhook secret).

To switch: create a page with `[fajr_results]` (or put it on the current results page instead of the table), press
**Publish now** once, and search a code to check.

### Class places by code too (plugin 1.18.0)
The class places page (/classes/, wpDataTables **table 36**) works the same way: `[fajr_results set="classes"]`
(for example with `placeholder="Student number - رقم الطالب"`). The tables are listed in `FAJR_LOOKUP_TABLES`
(default `results:33,classes:36`); each is sent to the service as its own copy, **Publish now** sends all of them,
and the Results tab shows each table's last copy.

## Payments not recorded in Odoo (plugin 1.16.0)

**Fajr Portal → Odoo sync** lists the paid Stripe payments (fees forms and shop orders) since a date that are not in
Odoo: rejected (e.g. a wrong student code, with the reason), retries used up, still retrying, or never sent. Each row
links to the entry or order and has **Send again**, which sends it to Odoo at once with fresh retries; a payment already
in Odoo is not recorded twice. The list starts at most 60 days back (`FAJR_PAY_LIST_DAYS`) and never before 2026-12-05
(`FAJR_PAY_LIST_FROM`), when automatic recording started: earlier payments were recorded by hand.

## Passport autofill (plugin 1.14.0, message fix 1.14.1)

When a student uploads the passport copy (`Passport_Copy`) on the admission form or form 8, the page shrinks the image
(max 1600 px; a PDF up to 8 MB is sent as is) and sends it through `admin-ajax.php` (`fajr_passport_read`, nonce, 10 per
visitor per hour) to the reading service `fajr-ocr` on the site's own server (`FAJR_OCR_URL` in wp-config: `http://127.0.0.1:8100`;
empty = off). If the passport's two machine-readable lines are read **and their check digits are right**, the empty
fields are filled and highlighted for the student to check: `passport_no`, `passport_expiry`, `datetime_1` (birth date),
`input_radio` (gender), and the name (`names[first_name]` / `names[last_name]`, a suggestion only: the name has no check
digit). Fields the student already typed are never overwritten. If the passport cannot be read, nothing changes and the
student types the details. The passport number and expiry the student confirms go to Odoo (`passport_no`,
`passport_expiry_date`). WordPress waits at most 45 s for a read (plugin 1.15.6); with a remote service address the page
also wakes the service when it opens.

Under the Passport Copy field the student sees "Reading your passport…", then a green "✔ We filled N field(s)…" or a red
"We could not read…". Fluent Forms replaces the file input after its upload, so the script keeps the field's group from
the moment the file is chosen (and finds it again by `data-name` if the group itself was replaced); before 1.14.1 the
result message was written into the detached input's group and never appeared.

## Odoo sync (plugin 1.12.0)

**Fajr Portal → Odoo sync** lists registrations whose student is not in Odoo yet:

- **Automatic retries:** a registration where Odoo failed (or the service did not answer) is queued and retried by WP-cron
  every 10 minutes when due: first after 90 min, then 2/4/8/12/24 h, 8 tries in all. Stored in the option `fajr_odoo_queue`, so nothing
  is lost when the service restarts. Once created, the student is emailed the code and the code is saved on the
  WordPress account.
- **Needs attention:** Odoo refused the data (fix the entry in Fluent Forms, then "Retry now"), 8 failed tries, or a
  student with the same name and birth date already in Odoo under another email (not created twice: check by hand).
- **Check old registrations:** queues every admission-form entry since a date (default 2026-11-08, online only unless
  "include on-site" is ticked). 8 entries are checked every 10 minutes, or press "Process now".

WP-cron runs on page visits; on a quiet site use a real cron hitting `wp-cron.php`.

## Academic calendar (plugin 1.11.0)

The "Academic calendar" snippet is now part of the plugin (`wordpress/fajr-portal/includes/calendar.php`, committed
as is: it is not built from a snippet). Same shortcodes and look:

- `[fajr_calendar]`: the calendar page (month and list views, filters by type).
- `[fajr_upcoming count="4" types="cycle,intensive,event,activity" calendar="/calendar/"]`: upcoming dates block.
- `[fajr_course_dates program="code"]` on the course posts gets its dates from the intensive courses (filter `fajr_course_dates`).

Dates are edited in **Fajr Portal → Calendar** (users with `edit_users`): events & trips, level cycles (activity day,
"none", Thursday class days), holidays, intensive courses (one line per level: `start end`) and the details pages.
Rows are added with "+ Add …" and removed with ✕; nothing changes until **Save calendar**. Rows with a missing title or
an end before the start are not saved, and the message says which. Saved in the option `fajr_calendar`; until the first
save the dates of the old snippet are used.

Moving from the snippet: the module uses its own function names (`fajr_pcal_*`), so it loads next to the old snippet.
While the snippet is active it keeps the shortcodes, and the Calendar tab shows "Copy the dates from the snippet".
Press it, then turn the snippet off in WPCode: the plugin takes over on the next page load.

## Snippet: registration (`wpcode-snippet.php`, legacy install)

`wpcode-snippet.php` sends each Fluent Forms admission-form submission to the Flask webhook in this repo.
The sections below describe the snippets; the same code runs inside the plugin.

## Install / update
1. WPCode → Code Snippets → open the existing Fajr snippet (or Add New → PHP Snippet).
2. Replace its whole content with `wpcode-snippet.php` (never keep two copies active).
   **Do not paste the first `<?php` line** – WPCode's PHP snippet box adds it itself.
3. Set `FAJR_WEBHOOK_SECRET` to the same value as `WEBHOOK_SECRET` on the server.
   The secret travels in an HTTP header, so use **only English letters and digits** (no Arabic, no spaces,
   no quotes), at least 32 random characters. An Arabic secret never matches on the server (403) even if
   both sides are identical; the snippet refuses to send and logs why.
4. Check `FAJR_LEVEL_TEST_FORM_ID` is the Form ID of the admission form
   (Fluent Forms → All Forms → shortcode `[fluentform id="X"]`).
5. Activate.

## Secret handling
**Never commit the real secret** – this repo is public and the constant is intentionally empty here.
Either paste the secret into the snippet inside WordPress only, or define it once in `wp-config.php`:

```php
define('FAJR_WEBHOOK_SECRET', 'the-same-value-as-WEBHOOK_SECRET');
```

The snippet uses the `wp-config.php` value when it exists, so the snippet text can stay identical everywhere.

## On-site registration (since 2026-12-06; form fields since plugin 1.3.1)
Admission form (id 5) fields used: Study Mode `input_radio_1` (Online / On-site), *Are you currently in Egypt…*
`input_radio_2`, Preferred Branch `dropdown` (`NCR`, `HAY8`, `DOK`, `MAD`), Nationality `country-list_1`, Address
`address_1`, Personal Photo `personal_photo`, Passport Copy `Passport_Copy`.
- On-site: the student is created **in Odoo only** in the chosen branch (`ODOO_ONSITE_BRANCH_IDS`, default
  `NCR=1,HAY8=248,DOK=189,MAD=190`); the code follows the branch. Registering from home country (no branch shown):
  Nasr City. Category and price list stay empty for the staff. Welcome email with the code; no Moodle account.
- Saved on the student: nationality (Online too), address with country Egypt, and the photo and passport copy as
  **attachments** (read from the uploads folder on the server, 8 MB max each, `FAJR_ATTACHMENT_FIELDS`). Since
  2026-12-23 the personal photo also becomes the student's image in Odoo (JPG, PNG or GIF) and the passport copy fills
  the student's **Passport Attachment** field.
- On-site without a valid branch (and not from abroad) is skipped and logged, handled by hand as before.

## Fields sent
`first_name`, `last_name`, `arabic_name`, `mobile`, `email`, `birth_date`, `gender`,
`study_mode` (Online / On-site – the server ignores On-site) and `placement_slot` (optional).
Field names are matched in `fajr_field_map()`; add your form's field name there if it differs.
If `study_mode` cannot be found, nothing is sent and the log lists the field names that were received.
`gender` is required by Odoo (`op.student.gender` is NOT NULL). If its field name is not in the mapping, the snippet looks
for any field whose value is exactly Male / Female and logs `gender found in field '...'`. Whenever a field has no value,
the log shows `No value found for: <fields> | Field names in the form data: <names>` (names only, no values) so the
right name can be added to `fajr_field_map()`.

## Logs
The snippet writes `[Fajr Webhook] ...` lines with `error_log()` (hosting PHP error log, or
`wp-content/debug.log` when `WP_DEBUG_LOG` is on). Personal data is not logged.
Typical lines: `OK (200): {"status":"success",...}`, `{"status":"skipped",...}` for On-site,
`FAILED (403)` for a wrong secret, and `Ignored form id=N (...)` when another Fluent Form is submitted
(or when `FAJR_LEVEL_TEST_FORM_ID` does not match the admission form – the admission form is **5**).

## Student portal snippet

`portal-snippet.php` is a **separate** WPCode PHP snippet. It adds the shortcode `[fajr_student_portal]`, which shows the
logged-in user's details, studies, results, invoices and upcoming fees (Odoo) and online courses (Moodle). Visitors who are not logged in see a login link.

1. WPCode → Add New → PHP Snippet, paste `portal-snippet.php` without the first `<?php` line, activate.
2. Define the secret in `wp-config.php` (same value as `PORTAL_SECRET` on the server, **different** from the webhook
   secret, English letters and digits only, 32+ characters):
   ```php
   define('FAJR_PORTAL_SECRET', 'the-same-value-as-PORTAL_SECRET');
   ```
3. Create a page (e.g. "My portal") containing `[fajr_student_portal]`.
4. Students register themselves on WordPress with the email they used in the admission form. Keep WordPress's own email
   confirmation (the password is set from an emailed link). Do not use a registration form that skips it.

The student is matched by the WordPress account's email, so a student who registers with a different email sees
"We could not find a student record". Labels are in `fajr_portal_text()`: edit or translate them there.
The page is marked `DONOTCACHEPAGE` so caching plugins do not store one student's data.
Logs: `[Fajr Portal] ...` lines, e.g. `FORBIDDEN (403)` when the two secrets differ or the server clock is wrong.

## Payments snippet

`payments-snippet.php` is a **separate** PHP snippet for payments made with Stripe on WordPress:
WooCommerce (books) and the Fluent Forms fee payment form.

**Fluent Forms (form 4, "Payment form")**: when an entry's payment becomes *paid* by Stripe, it is sent to Odoo as a
draft invoice in the student-claims journal with two lines, *Studying fees - <Your Course>* and *Online payment fee*,
plus a draft payment in the Stripe journal, for the student code in the `student_code` field. The result is added to
the entry's logs (*Recorded in Odoo* / *NOT recorded in Odoo: record this payment by hand*). Settings:
`FAJR_FF_PAYMENT_FORM_IDS` ('4'), `FAJR_FF_FEES_FIELD` (`custom-payment-amount`), `FAJR_FF_ONLINE_FEE_FIELD`
(`custom-payment-amount_1`), `FAJR_FF_COURSE_FIELD` (`input_text`).

**WooCommerce** (books):

1. WPCode → Add New → PHP Snippet, paste `payments-snippet.php` without the first `<?php` line, activate.
   It uses `FAJR_WEBHOOK_SECRET` (already defined for the registration snippet, ideally in `wp-config.php`).
2. The checkout page must be the classic checkout (`[woocommerce_checkout]`): the snippet adds a required
   **Student code** field there. (The block checkout does not show classic fields.)
3. Each book's **SKU** in WooCommerce must equal its code (*Internal Reference*) in Odoo.

After a Stripe payment the order gets a note: *Recorded in Odoo as a draft (invoice …, payment …)*, or
*NOT recorded in Odoo (reason): record this payment by hand*. If the service does not answer, it retries after
15 min, 30 min, 1 h, 2 h, 4 h and 8 h (plugin 1.15.0; before: every 15 minutes, 5 times). Only payment methods whose ID starts with `stripe` are sent.

## WordPress accounts and the student code

- **New students**: the registration snippet (`wpcode-snippet.php`) creates a WordPress account for every admission
  form submission whose email has no account yet, and WordPress emails a link to set the password. If Odoo created
  the student in that request, the student code is saved on the account. Turn it off with
  `define('FAJR_CREATE_WP_ACCOUNTS', false);`. Several admission forms (e.g. an on-site copy):
  `define('FAJR_LEVEL_TEST_FORM_ID', '5,9');`.
- **Existing students** register on WordPress themselves (Settings → General → *Anyone can register*; with
  WooCommerce, enable *send a link to set the password* instead of letting users choose one). On their first visit to
  the portal page the code is found by email and saved on the account.
- The code is stored in the user meta `fajr_student_code`. It is written only from the service's answers, never from
  a form, and the portal and the WooCommerce checkout use it. To unlink an account, delete that meta (e.g. with a
  user-meta plugin) and the next portal visit links it again by email.

## Portal design and settings (`portal-snippet.php`)

Since plugin 1.2.0 every section is its own box whose content scrolls inside it (about 360 px high, 320 px on
phones; table headers stay visible). "My classes" and "Study history" are full width, the other sections sit two per
row on wide screens. Colours are only the home page's: navy `#252A51`, red `#BA343A`, light `#EBECF2` / `#FCFCFC`
and white (statuses: navy = done, red = needs attention, outlined/light = information). The default avatar is a
one-colour silhouette (navy on light): short hair for boys, shoulder-length hair for girls.


- The dashboard uses the site's identity (Blocksy palette: navy `#252A51`, red `#BA343A`, light `#EBECF2`; font
  Tajawal; 20px cards). Colours are CSS variables at the top of `fajr_portal_css()` (`--fjp-accent`, `--fjp-red`, …).
- Avatar by the student's gender in Odoo: a built-in grey male/female silhouette. To use your own images, upload them
  to the Media Library and add their links in `wp-config.php`:
  `define('FAJR_PORTAL_AVATAR_MALE', 'https://…/male.png');` and `define('FAJR_PORTAL_AVATAR_FEMALE', '…');`
- Arabic labels: translate the texts in `fajr_portal_text()` and add `define('FAJR_PORTAL_DIR', 'rtl');`.
- **My classes** (replaces the *Classes* page / wpDataTables Excel): the student's current and upcoming groups from
  Odoo (`op.batch`: level, time slot, classroom, teacher, dates), with *Ongoing* / *Starts …*. Finished groups move
  to *Study history*.
- **Online classroom** (plugin 1.9.0): online students (Moodle courses, or an `ONL` student code) get an "Online
  classroom" button to `FAJR_MOODLE_URL` (default `https://learn.fajr.com`, opens `/my/` in a new tab), and each course
  under *My online courses* links to its Moodle page, with a reminder that the Moodle password is separate.
- **Straight into Moodle, no password** (plugin 1.9.0 + service): those links go through `/?fajr_moodle=1` on the
  website, which asks the service (`POST /portal/moodle/login`) for a **one-time Moodle login link** from the Moodle
  plugin [auth_userkey](https://github.com/catalyst/moodle-auth_userkey) (valid 60 s, used once), then redirects there,
  landing on the course or on *My courses*. Only for a student the account can see in the portal (its email's
  students and codes linked with a confirmation); the Moodle account is found by the student's email in Odoo. If
  anything fails (plugin not installed, no Moodle account), the link simply opens Moodle's normal login.
  Moodle setup: install and enable *User key* authentication, mapping field **Email address**, IP restriction **off**;
  add the function `auth_userkey_request_login_url` to the web service our `MOODLE_TOKEN` uses (or set
  `MOODLE_USERKEY_TOKEN` on Render for a separate token), and give the web-service user
  `auth/userkey:generatekey`.
  Before the link is made, the service turns off Moodle's "force password change" for that account (once per email):
  a student who enters through the button usually does not know the temporary password, and the change page (which
  asks for it) locked them out (2026-12-21). Needs `core_user_get_users` and `core_user_update_users` on the token.
- **Exchange-rate leftovers** (service): a foreign-currency invoice whose residual in the **company currency** is 0
  (settled in EGP, only an exchange difference left in USD), or whose residual is under 0.02 (rounding), shows as
  **Paid** with nothing due. Odoo itself is not changed.
- **Credit on your account** (plugin 1.8.0): money on the student's account not yet applied to an invoice (posted,
  unreconciled receivable lines with a credit balance, per currency) shows as a tile. Drafts do not count, so a new
  online payment shows once the accountant posts it. The category is no longer shown next to the student code.
- Grades: Odoo grades are mostly between 100 and 200 (not out of 100), so they are shown as plain numbers. Set the
  maximum to show `155.5 / 200`: `define('FAJR_PORTAL_GRADE_MAX', 200);`.
- **Service requests** (plugin 1.4.0): a button next to *Pay fees*, with the same document icon as the portal video.
  Until a link is set it shows *Coming soon* and opens nothing. To activate it:
  `define('FAJR_SERVICES_URL', 'https://fajr.com/…');`.

## "Student Portal" button and login

- **Branded login page** (plugin 1.5.0): `wp-login.php` (log in, create an account, forgot password) uses the centre's
  colours, the Tajawal font and the Fajr logo, which links to the home page. On computers a navy side panel describes
  the portal. Change the logos with `define('FAJR_LOGIN_LOGO', '…')` (colour) and `define('FAJR_LOGIN_LOGO_WHITE', '…')`
  (white, side panel).

- `[fajr_portal_button]` shows a "Student Portal" button in the site's style (`[fajr_portal_button label="…"]` for
  another text). Or add a normal button/menu link to the portal page (e.g. Blocksy header builder → *Button*).
- A visitor who is not logged in and opens the portal page is sent to the WordPress login screen, which shows a
  *Student Portal* note and a *Create an account* link (only when *Anyone can register* is on). After logging in they
  come back to the portal.
- Students (users who cannot edit posts) who log in from the login screen land on the portal instead of the admin
  profile page, also after setting their password from the registration email. Staff are not affected.
- The portal page is found automatically (the published page containing `[fajr_student_portal]`); to force it:
  `define('FAJR_PORTAL_PAGE_URL', 'https://fajr.com/…/');`.

## Help messages for students

`portal-snippet.php` adds short help boxes on the WordPress screens: login (website account ≠ Moodle account,
forgot password), create account (use the email registered at Fajr, password comes by email, parents use their own
email), after registering (check Spam), forgot password, choose password. The new-account email is replaced by a
clear one (set-password link + portal link). The portal's "not found", "Add a student" and confirmation steps, and the
fee form's student checkbox, also explain what to do. All texts are in `fajr_portal_login_help()`,
`fajr_portal_new_user_email()` and `fajr_portal_text()`.

## Several students per account (parents) and linking by confirmation code

**Adding a student (since plugin 1.3.0):** the student number alone (the digits at the end of the code, e.g. `037699`)
or the full code. Confirmation, 3 tries each, nothing from the student's file is ever shown:
1. The student has an email in Odoo: a 6-digit code to that email. *I cannot open this email* switches to step 2.
2. Otherwise: the payer types a detail from the student's file (`LINK_VERIFY_FIELDS`, default mobile, then date of
   birth, then passport number, whichever is filled). 3 wrong answers for a student in 24 h = step 3.
3. Nothing to check: the payer types the student's full name and sends a request for the team.

**Fajr Portal dashboard** (admin menu, graduation-cap icon, users who can edit users):
- *Link requests*: approve or reject; the account is emailed either way. New requests are emailed to
  `FAJR_LINK_REQUESTS_EMAIL` (default: the site admin email); the menu shows how many are waiting.
- *Accounts*: search an account email or a student code, see the students shown, remove a code added by
  confirmation or approval, or forget the saved code. Students whose Odoo email is the account's email always show:
  fix the email in Odoo. The saved code is not sent to the service, so a corrected Odoo email unlinks the student.
- *Accounts* by **student code** (or its number; plugin 1.6.0): a card with the student's name and **email in Odoo**,
  the accounts that show the student, and two actions:
  - **Link to another account**: adds the code to that email's account without changing Odoo. No account with that
    email: one is created and gets a link to set its password. The email is told which student was added.
  - **Change the email in Odoo** (`op.student`, so its contact too): the student then shows in the new email's account
    and no longer in the old one (unless linked there). The service emails the new address with the student code; an
    account is created for it if there is none. **Moodle is not changed.**
  Both call the service with a token carrying the admin flag (`a`), which WordPress adds only for users who can edit
  users; the service refuses its `/portal/admin/*` endpoints without it.

- All students on the account's email (e.g. siblings) are shown as **capsules** at the top of the portal; the active
  one is filled in, the others are links (`?fajr_student=<code>`).
- **+ Add a student**: the parent types the child's student code; a 6-digit code is emailed to the child's email in
  Odoo; once entered, the code is saved on the account (`fajr_linked_codes` user meta, only from the service's answer)
  and the child appears as a capsule. A code alone never gives access. Parents whose own email is not a student see
  the same panel under the "not found" message.
- The list of the account's students is cached in the `fajr_students` user meta (refreshed hourly) for the forms.

## Fee payment form for several students

Each student in a payment gets the **branch** the payer chooses (a student may change branch, so the code is not
used for it). The service records the accountant's own entries as **drafts** (since plugin 1.1.0):
1. Stripe journal (Nasr City): debit Stripe / credit `10502 وسيط للتحويلات`, one line per student (code, branch, course).
2. Nasr City, journal *عام*: debit `10502` / credit the branch account (`10602` Maadi, `10603` Dokki, `10604` Online,
   `10607` Hay El Thamen). A Nasr City student: credit the student's account directly.
3. The branch company's general journal: debit `10601 مدينة نصر` / credit the student's account in that branch.
The 2.5 % online fee is **not** recorded (Stripe deducts it; it never reaches the bank).
Since 2026-12-08 entry 1 debits Stripe with the **net amount Stripe actually received** (read from Stripe with a
read-only key `STRIPE_API_KEY` on Render), so the Stripe journal matches the platform; the student still gets the
full amount. The difference is split between the students in proportion to their amounts, and each share is borne
by the student's branch on `50602 مصروفات بنكيه - on line transfer` (`PAYMENT_FEE_ACCOUNT`) in the branch company:
Nasr City transfers only the net to the branch, and the branch entry completes the student's full amount (a credit
if Stripe took less). Stripe not reachable: the full amount, with the warning `stripe_net_unavailable`.

In Fluent Forms (form 4):
1. Checkbox field, *Name Attribute* `pay_for`, options with **values** `1` … `12` (any labels: the
   plugin replaces them with the account's students' names and hides options without a student).
2. Twelve *Custom Payment Amount* fields named `amount_1` … `amount_12` (`FAJR_FF_MAX_SLOTS`, 12 since plugin 1.16.1); each with conditional logic
   *show if `pay_for` contains `1`* (… `2`, …). Their labels become "Amount for <name>".
3. Twelve *Dropdown* fields named `branch_1` … `branch_12`, each with the same condition as its `amount_N`. Options
   can be anything: the plugin fills them (Nasr City, Hay El Thamen, Dokki, Maadi, Online) and requires a choice.
   Since plugin 1.3.2 the branch in the student's code (else the branch in Odoo) is pre-selected with the note
   "Your branch on record: …"; the payer can change it.
4. The online fee field (`custom-payment-amount_1`): calculation = 2.5 % of `amount_1 + … + amount_12`.
5. Name and email: not needed after login. Name: a *Hidden* field with the value `{user.display_name}`. Email: keep a
   real *Email* field (Payment Settings require one) with *Default Value* `{user.user_email}` and *Container Class*
   `fajr-hidden`: the plugin hides any field with that class, and its value is still submitted.
6. Optional: a *Hidden Field* named `payment_details`. On submission it gets "code - branch - amount" for each
   student (`A-1 - Nasr City - 150 | B-2 - Dokki - 100`): it shows in the entry and can be mapped in
   *Payment Settings → Push Form Data to Stripe* (Stripe metadata, 500 characters max).
On submission the selected students' codes, amounts and branches are stored in the entry (`fajr_allocations`).
Branch → company/journal mapping: `BRANCHES` in `payments_service.py` (environment overrides `PAYMENT_COMPANY_*`,
`PAYMENT_JOURNAL_*`).

## Payment form 9 (student types the code, no login)
Since plugin 1.4.0 payments from form **9** are recorded too (`FAJR_FF_PAYMENT_FORM_IDS` = `4,9`): the code is read
from its *Student ID* field (`student`); the serial alone (e.g. `037699`) is enough. The form has no branch field,
so the branch in the student's code is used (warning `branch_from_code` for the accountant).

### Quick pay (plugin 1.7.0): one payment form, with or without login, up to 12 students (4 before 1.16.1)
Add the code fields below to **form 4** and it becomes one form for everyone (`FAJR_QP_FORM_IDS`, default `4,9`;
a form switches only once it really has a `qp_code_1` field, checked every 5 minutes):

- **Logged in with linked students:** as before: `pay_for` lists the students by name; the `qp_*` fields are hidden.
- **Not logged in, or an account with no student:** `pay_for` is hidden and the visitor types the code(s). The payment
  page no longer forces login; a short note above the form offers to log in instead.

Show `amount_N` / `branch_N` when **any** of: `pay_for` contains `N`, or `qp_code_N` is not empty (Fluent Forms
conditional logic, "any"). Slots 2–12 of the codes behind a checkbox such as `qp_more_2` … `qp_more_12` (any `qp_` field is hidden for
logged-in students).

| Field name | Type | Notes |
|---|---|---|
| `qp_code_1` … `qp_code_12` | Text | student code or its number. Slots 2–12 shown with a conditional "Add another student" |
| `amount_1` … `amount_12` | Custom payment amount | one per slot, same names as form 4 |
| `branch_1` … `branch_12` | Dropdown | options filled by the plugin; pre-selected from the code, changeable |
| `payment_details` | Hidden | filled on submit (push it to Stripe as on form 4) |
| online fee | Custom payment (calculated) | e.g. `({payment.amount_1} + {payment.amount_2} + …) * 0.025` |

- Leaving a code field, the visitor sees `✔ <full code> · A*** H*** · <branch>` (masked name), or why the code is not
  accepted. The browser asks WordPress (`admin-ajax.php?action=fajr_qp_lookup`, 20 checks per IP every 10 minutes),
  WordPress asks the service (`/portal/quick/lookup`, token flag `q`, which reaches nothing else). Answers are cached
  10 minutes.
- On submit every code is checked again on the server: unknown code, a number shared by several students, a missing
  amount or branch, or the same student twice → the form shows the error and nothing is paid.
- The entry stores `fajr_allocations` and `fajr_channel = quick`; the payment is recorded in Odoo exactly like form 4,
  and **each student's Odoo email gets a receipt** (student code, amount, branch), so a payment on a wrong code is
  noticed at once. The entries stay drafts for the accountant as before.
- An old form 9 with only the `student` field keeps working as described above.

## Form 8: new students register automatically (plugin 1.13.0)

A visitor on form 8 who answers **"No, this is my first time"** is registered exactly like the admission form, from the
branch they pick in `dropdown_1` (value `Online`, `NCR`, `HAY8`, `DOK` or `MAD`; branch names such as "Nasr City" or
"المعادي" are understood too):

- **Online:** student in Odoo, Moodle account in the placement course, WordPress account and the welcome email. The
  email shows the course they picked ("Requested course … our team will contact you to arrange your placement test")
  instead of a test time.
- **On-site:** student in Odoo in that branch, welcome email with the code, WordPress account; no Moodle.

The new-student fields use the admission form's Name Attributes so Odoo gets the same data: `names` (first/last; a full
name in one box is split at the first space), `arabic_name`, `datetime_1` (birth date), `input_radio` (gender; any field
whose value is Male/Female also works), `country-list_1` (nationality), `phone`, `email_1`, and for on-site `address_1`,
`personal_photo`, `Passport_Copy`. A single name is sent to Moodle with `-` as the last name; a missing birth date is
left empty in Odoo. Existing students are unchanged. Turn it off with `define('FAJR_ENTRY_REGISTER_ONLINE', false);`.

For entries that came in before this, use **Fajr Portal → Odoo sync → Register a form entry** with the entry ID (safe to
repeat: an existing student is not created twice). "Check old registrations" also covers new students on form 8.

## Form 8: new level / course entry (plugin 1.10.0)
`FAJR_ENTRY_FORM_IDS` (default `8`). Add a **Radio** `qp_registered` ("Are you already a Fajr student with a student
number?", values `yes` / `no`) and set conditional logic: `student_code` when `qp_registered = yes`; full name
(`names`), email (`email_1`) and branch when `qp_registered = no`.
- **Logged in with a linked code:** the question is hidden and answered `yes`; the code shows read-only as before.
- **Visitor, "yes":** types the code or its number; leaving the field shows `✔ code · masked name` (same check as quick
  pay). On submit the code is checked again and the full code is stored. No name or email asked.
- **Visitor, "no":** full name and email are required (checked on the server too), plus the branch.

## Payment page requires login

Since plugin 1.2.1 the form's direct Fluent Forms links (*Share → Landing Page*, `?ff_landing=4`, and
`?fluent-form=4`) redirect to the payment page, so they also ask for login first. Share
`https://fajr.com/payment-form/` with students. And wherever the payment form is shown to a visitor who is not
logged in (another page, a cached page), a "Log in to pay your fees" box with *Log in* / *Create an account*
replaces the form.

A visitor who is not logged in and opens the payment page (slug `payment-form`, setting `FAJR_LOGIN_REQUIRED_PAGES`,
several slugs separated by commas) is sent straight to the login screen, which says "Log in to pay your fees", and
comes back to the payment page after logging in. The checks inside the form stay as a safety net.

## Payment forms require a linked student account

For the forms in `FAJR_FF_LOGIN_REQUIRED_FORM_IDS` (default `'4'`, the fee payment form):
- not logged in → the submission is refused **before** Stripe with "Please log in to your student account" and a
  login link that returns to the form; the code field is locked and says *Log in first*;
- logged in but the account has no saved code → the snippet links it on the spot by email (same as a first portal
  visit); if no student is found, the submission is refused ("contact info@fajr.com");
- linked → the saved code is filled in, read-only, and enforced.
For a friendlier page, also tick Fluent Forms → the form → Settings → *Restrictions* → *Require user to be logged in*.

## Student code in Fluent Forms

The portal snippet also adds, for any Fluent Forms form:

- the SmartCode **`{fajr_student_code}`**: put it as the *Default Value* of a text field, and a logged-in student
  sees their code already filled in (empty for visitors or accounts not linked yet);
- enforcement: a field whose *Name Attribute* is **`student_code`** is overwritten on submission with the code saved
  on the logged-in student's account, so nobody can submit another student's code. Visitors type it themselves.
- display: a text field named `student_code` is filled with the saved code and made **read-only** for a logged-in
  student whose account is linked; visitors (and accounts not linked yet) get an empty field to type in.
  So: add a text field, set its *Name Attribute* to `student_code`, and do **not** tick Read only in the editor.
