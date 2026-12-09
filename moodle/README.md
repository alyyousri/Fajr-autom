# learn.fajr.com (Moodle): Fajr's student site

Moodle work collected from the claude.ai chat «مراجعة كود Fajr-autom», so all of Fajr's work is in one place.

## Contents

Each plugin folder is laid out as it sits on the Moodle server (`theme/fajr`, `blocks/fajrnextclass`, `admin/tool/fajrschedule`), for Moodle 4.5.

| Path | Contents | Version here |
|---|---|---|
| `design/` | Design mockups for the student site in Fajr's identity: login, student dashboard, course page (copied from the artifact «نماذج تصميم موقع الطلاب (Moodle) بهوية فجر») | — |
| `plugins/theme/fajr/` | Fajr theme (login page, colours, logos, the team's lesson buttons) | 1.2 (2026120902) |
| `plugins/blocks/fajrnextclass/` | «Next live class» card on the dashboard and course page; teacher card | 1.1 (2026112900) |
| `plugins/admin/tool/fajrschedule/` | Live class schedule tool: tabs, weekly pattern, CSV, per-group copies, move a class, students into groups, edit/delete, «Members» button | 1.5 (2026112901) |
| `INSTALL_AR.md` | Arabic install guide, sections 1–12 | — |

These are the last versions from the chat (block 1.1, tool 1.5); theme 1.2 adds the lesson buttons. When the chat or a session produces a newer ZIP, replace the folder and update this table.

## Design
- Headings Tajawal, body Poppins, navy `#16213E`, red `#C8162D`, pill buttons, 16px cards: the look of the fajr.com home page.
- Names, dates and classes in the mockups are placeholders, to be replaced with live data from Moodle.
- The `.dc.html` files open in the Design artifact. They need its `support.js` and do not open on their own in a browser.

## Teacher card (block_fajrnextclass 1.1, tool 1.5; install guide section 12)
- The teacher sees only the classes of the groups they belong to, ordered by time, plus the general classes that are not tied to a group.
- Classes shown: 8 for the teacher (3 for the student), set in the block setting «Classes listed for a teacher».
- Core classes hidden from students do not show on the teacher's card.
- Substitute teacher: Participants → Groups → Members, add them to the group; remove them after the class.
- A «Members» button was added to the «Schedule» tab of the tool (tool_fajrschedule) to open each group's members page.
- Notes:
  - A teacher in no group sees no classes on their card.
  - The filtering is on the card only: the course page and the calendar still show the teacher every group's classes.
  - The teacher must be enrolled with the Moderator role before the base classes are copied to the groups, otherwise they join as a viewer. Not yet checked against copying.
- Tested only outside Moodle so far (no Moodle server here). Test on the server after upload: course 122.

## Related
- The Flask service creates Moodle accounts at registration (`app.py`, `MOODLE_URL` / `MOODLE_TOKEN`).
- The WordPress student portal reads from Moodle: see `docs/student-portal-plan.md`.
