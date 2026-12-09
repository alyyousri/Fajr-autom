# block_fajrnextclass

Shows each person's next (or current) live class in a card of its own, with a Join button.

* Live classes are the course's BigBlueButton activities that have an opening time.
* Only activities the person can see are used, so group restrictions are respected.
* "Live now" sessions come first, then upcoming ones; finished sessions and recordings-only rooms are skipped.
* The Join button becomes active a few minutes before the start (setting: Site administration > Plugins > Blocks).
  The room itself opens and closes at the times set on the activity (see tool_fajrschedule).
* With theme_fajr the card appears automatically on the dashboard and course page; with any other theme add the block.
