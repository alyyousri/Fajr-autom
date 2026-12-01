# Student portal – working notes

Status: design discussion (no code yet).

## Goal
A student portal on the WordPress site. The student logs in on WordPress and sees their own data
(courses studied, payments, results, timetable, …), requests services and pays online; everything is
recorded in Odoo against their student number.

## Proposed architecture
- WordPress = UI + login only. No Odoo/Moodle credentials inside WordPress.
- The existing Flask service becomes the portal API: it is the only component that talks to Odoo and Moodle.
- The server derives the student from the logged-in session, never from a student ID sent by the browser.
- Phases: 1) read-only views → 2) service requests → 3) online payments.

## Known facts
- Odoo: https://sys.fajr.com, database `Fajr`, **version 13.0** (OpenEduCat, `op.student`).
  Odoo 13 has no API keys: the integration user authenticates with its password.
- Moodle: https://learn.fajr.com.
- Cloud environment `fajr-autom` allows only sys.fajr.com and learn.fajr.com.

## Open questions
1. Accounts: how a student gets a WordPress account (proposed: created by the registration webhook);
   same password as Moodle or separate; existing students; online only or on-site too.
2. Source of each item (Odoo or Moodle): courses/levels, results, timetable, fees/payments.
3. How fees are recorded in Odoo (invoices `account.move`, OpenEduCat `op.student.fees.details`, sale orders).
4. Service list, which have fees, Helpdesk/Approvals module or not.
5. Payment gateway, currencies, pay existing invoices only or buy new items too.
6. WooCommerce? Same site or subdomain? Arabic + English?

## Access needed (read-only)
Environment variables to add in the `fajr-autom` environment settings (never in chat or in this repo):
`ODOO_USERNAME`, `ODOO_PASSWORD`, `MOODLE_TOKEN` (a separate read-only web service).
