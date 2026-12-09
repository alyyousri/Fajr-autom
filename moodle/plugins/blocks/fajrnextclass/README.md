# block_fajrnextclass

Shows each person's next (or current) live class in a card of its own, with a Join button.

* Live classes are the course's BigBlueButton activities that have an opening time.
* Only activities the person can see are used, so group restrictions are respected.
* "Live now" sessions come first, then upcoming ones; finished sessions and recordings-only rooms are skipped.
* The Join button becomes active a few minutes before the start (setting: Site administration > Plugins > Blocks).
  The room itself opens and closes at the times set on the activity (see tool_fajrschedule).
* With theme_fajr the card appears automatically on the dashboard and course page; with any other theme add the block.
* A teacher (anyone who can open every group's session) sees only the sessions of the groups they are a member of,
  plus sessions that are not restricted to a group; sessions hidden from students (model classes) are left out.
  Adding a teacher to a group for a day puts that group's sessions in their card, and removing them takes them out.
  The list is longer for them (setting "Classes listed for a teacher", default 8), since a teacher can have several
  groups in a day. A teacher who belongs to no group sees no group sessions in the card.
