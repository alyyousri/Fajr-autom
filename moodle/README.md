# learn.fajr.com (Moodle): Fajr's student site

Moodle work collected from the claude.ai chat «مراجعة كود Fajr-autom», so all of Fajr's work is in one place.

## Contents

| Path | Contents | Status |
|---|---|---|
| `design/` | Design mockups for the student site in Fajr's identity: login, student dashboard, course page (copied from the artifact «نماذج تصميم موقع الطلاب (Moodle) بهوية فجر») | Imported |
| `plugins/block_fajrnextclass/` | Teacher/student card block for upcoming classes (version 1.5) | **Missing**: upload the ZIP from the chat |
| `plugins/tool_fajrschedule/` | Admin tool for the schedule (version 1.1) | **Missing**: upload the ZIP from the chat |
| `INSTALL_AR.md` | Arabic install guide (section 12: the teacher card) | **Missing**: upload it from the chat |

## Design
- Headings Tajawal, body Poppins, navy `#16213E`, red `#C8162D`, pill buttons, 16px cards: the look of the fajr.com home page.
- Names, dates and classes in the mockups are placeholders, to be replaced with live data from Moodle.
- The `.dc.html` files open in the Design artifact. They need its `support.js` and do not open on their own in a browser.

## Teacher card (from the chat, block_fajrnextclass 1.5)
- The teacher sees only the classes of the groups they belong to, ordered by time, plus the general classes that are not tied to a group.
- Classes shown: 8 for the teacher (3 for the student), set in the block setting «Classes listed for a teacher».
- Core classes hidden from students do not show on the teacher's card.
- Substitute teacher: Participants → Groups → Members, add them to the group; remove them after the class.
- A «Members» button was added to the «Schedule» tab of the tool (tool_fajrschedule) to open each group's members page.
- Notes:
  - A teacher in no group sees no classes on their card.
  - The filtering is on the card only: the course page and the calendar still show the teacher every group's classes.
  - The teacher must be enrolled with the Moderator role before the base classes are copied to the groups, otherwise they join as a viewer. Not yet checked against copying.
- Tested only outside Moodle so far. Test on the server after upload: course 122.

## Related
- The Flask service creates Moodle accounts at registration (`app.py`, `MOODLE_URL` / `MOODLE_TOKEN`).
- The WordPress student portal reads from Moodle: see `docs/student-portal-plan.md`.
