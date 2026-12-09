# tool_fajrschedule

Site administration > Courses > Live class schedule, and "Class schedule" in the main menu (top bar and the menu of
narrow screens) for everyone who holds `tool/fajrschedule:manage`.

**Tabs.** After a course is chosen the page has five tabs, and only the chosen one is shown: Schedule, Students and
groups, Group classes, Change times, Move and postpone.

**Edit and delete every row.** The Schedule tab lists every live class with its times. "Edit times" opens a small form
with the opening and closing time of that class and saves it at once (the same follow-up as the activity's own edit
form, calendar event included). "Delete" asks for confirmation first; ticked rows can be deleted together. Deletion
uses Moodle's own `course_delete_module()` (asynchronous when the recycle bin is on, like the course page), touches
only live classes of the chosen course, and leaves existing recordings on the BigBlueButton server. Classes whose
group was deleted (students cannot see them) are marked, with a button that deletes them all after a confirmation.

**Set times in bulk.** Sets the opening and closing time of a course's BigBlueButton activities, either from a
weekly pattern (days, start time, length, holidays) or from a CSV file. A preview is always shown first, and
nothing is saved unless every row is valid. Each activity is saved the way its own edit form does it
(calendar event included), inside one database transaction. When some live classes belong to a group, the
change can be limited to the model classes or to one group's classes.

**Create live classes for a group.** One step per group: every live class of a chosen set (normally the model
classes) is copied with Moodle's own "Duplicate", so the copy keeps the original's settings and gets its own
room with no old logs or recordings. The copy is renamed "<class> - <group>", shown to students, limited to the
group with "Restrict access > Group" (hidden, not greyed out, for everybody else) and given its own times.
A group that already has live classes is refused, and if one copy fails the copies already made are removed.
Needs "Restrict access" and its group rule to be enabled on the site.

**Move a class.** Gives one live class a new opening time (also in the past), keeping its length, and can move
every later class of the same set (the model classes, or one group's) by the same number of days. Later classes
keep their own time of day; only the moved class gets the exact new hour. Days are counted on the calendar of the
user's time zone, so summer-time changes shift nothing. The result goes through the same preview and checks as the
other options.

**Put students into groups.** Lists the active students of the course who are in no group. Choose some and put them
in an existing group, in one new group, or give each a new group named after the student (a repeated name gets
" (2)", " (3)"...). New groups can be hidden from the other students ("visible to members"), which is advisable
when groups are named after students. A preview comes first, everything is checked again when saving, and the
groups and memberships are saved in one transaction. Afterwards a button leads to "Create live classes for a group"
with the new group already chosen.
