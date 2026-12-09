<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Language strings (English) for the Live class schedule tool.
 *
 * @package   tool_fajrschedule
 * @copyright 2026 Fajr Center
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['allgroupshaveclasses'] = 'Every group of this course already has live classes. Create a new group first, or change the times of the existing classes from the "Change times" tab.';
$string['anothercourse'] = 'Choose another course';
$string['applied'] = 'Done. The times of {$a} live class(es) were saved.';
$string['applychanges'] = 'Apply {$a} change(s)';
$string['applymembers'] = 'Put the students into groups';
$string['backtocourse'] = 'Back to the schedule';
$string['choosecourse'] = 'Course';
$string['confirmapply'] = 'These {$a} live class(es) will get the new times shown above. Check them, then apply.';
$string['confirmcreate'] = '{$a->count} live class(es) will be created for the group {$a->group}.';
$string['confirmmembers'] = '{$a->students} student(s) will be put into {$a->groups} group(s).';
$string['copiedfrom'] = 'Copied from';
$string['copyfrom'] = 'Copy the classes from';
$string['copyfrom_help'] = 'The set of live classes to copy. Normally this is the model classes, which are not limited to any group. You can also copy another group\'s classes.';
$string['createclasses'] = 'Create {$a} class(es)';
$string['createclassesnow'] = 'Create their live classes now';
$string['csverror_baddate'] = 'Line {$a->line}: "{$a->value}" is not a valid date and time. Use the format 2026-12-01 19:00, or choose the matching date format.';
$string['csverror_duplicatecmid'] = 'Line {$a->line}: the live class {$a->value} appears more than once in the file.';
$string['csverror_emptyfile'] = 'The file is empty.';
$string['csverror_missingcolumns'] = 'The file needs a "cmid" column and at least one of the columns "opens" and "closes". Use the downloaded template.';
$string['csverror_unknowncmid'] = 'Line {$a->line}: "{$a->value}" is not a live class of this course.';
$string['csvfile'] = 'Schedule file (CSV)';
$string['currentcloses'] = 'Closes now';
$string['currentopens'] = 'Opens now';
$string['currentschedule'] = 'Current schedule';
$string['dateformat'] = 'Date format in the file';
$string['dateformat_dmy'] = 'Day first: 01/12/2026 19:00';
$string['dateformat_help'] = 'The downloaded template writes dates as 2026-12-01 19:00. If you opened and saved the file in Excel and it changed how dates look, choose the format that matches what you see now.';
$string['dateformat_iso'] = 'Year first: 2026-12-01 19:00';
$string['dateformat_mdy'] = 'Month first: 12/01/2026 7:00 PM';
$string['deleteapply'] = 'Delete {$a} live class(es)';
$string['deleteconfirm'] = 'You are about to delete {$a} live class(es) from this course. Each one is removed together with its calendar event and its join link.';
$string['deleted'] = 'Deleted {$a} live class(es).';
$string['deletefailed'] = 'These could not be deleted: {$a}';
$string['deleteheading'] = 'Delete live classes';
$string['deletenoneselected'] = 'Tick at least one live class first.';
$string['deletenote'] = 'Recordings that already exist are not deleted from the BigBlueButton server. If the recycle bin is on, a deleted class can be restored from it, and Moodle may finish removing it in the background.';
$string['deleteorphans'] = 'Delete classes of deleted groups ({$a})';
$string['deleterow'] = 'Delete';
$string['deleteselected'] = 'Delete the ticked classes';
$string['downloadtemplate'] = 'Download the spreadsheet template';
$string['editrow'] = 'Edit times';
$string['editrowheading'] = 'Times of: {$a}';
$string['error_closingbeforeopening'] = 'Closing is not after opening';
$string['error_closingwithoutopening'] = 'Closing time needs an opening time';
$string['errorcreatefailed'] = 'The classes could not be created: {$a} Any copies made before the problem were removed. Check the course page before trying again.';
$string['errorduplicate'] = 'Moodle could not copy the live class "{$a}".';
$string['errorgrace'] = 'Enter a number between 0 and 240.';
$string['errorgrouphasclasses'] = 'This group already has live classes. To change their times, use the "Change times" tab and choose the group.';
$string['errormembers_badmode'] = 'Choose what to do with the students.';
$string['errormembers_nameexists'] = 'A group with this name already exists. Choose it as an existing group, or use another name.';
$string['errormembers_nogroup'] = 'Choose an existing group.';
$string['errormembers_noname'] = 'Write a name for the new group.';
$string['errormembers_nostudents'] = 'Choose at least one student.';
$string['errorminutes'] = 'Enter a number between 5 and 600.';
$string['errormoveclass'] = 'Choose a class from the list.';
$string['errornoavailability'] = '"Restrict access" or its "Restriction by group" rule is turned off for this site (Site administration > Advanced features > Enable restricted access; Plugins > Availability restrictions), so a class cannot be limited to a group. Turn it on first.';
$string['errornocapability'] = 'You are not allowed to duplicate activities in this course.';
$string['errornoday'] = 'Choose at least one day.';
$string['errornogroup'] = 'This group no longer exists in the course.';
$string['errornotemplates'] = 'There are no live classes to copy from the chosen source.';
$string['errornotenrolled'] = '{$a} is not an active student of this course, so nothing was saved.';
$string['errorrowgone'] = 'This live class no longer exists.';
$string['errorsinplan'] = 'The schedule has errors, so nothing was saved.';
$string['errorskipdates'] = 'These are not valid dates (use 2026-12-25): {$a}';
$string['errortemplategone'] = 'The live class {$a} is no longer in the course. Start again.';
$string['errortime'] = 'Enter a time such as 19:00.';
$string['everyone'] = 'Everyone';
$string['fajrschedule:manage'] = 'Set the opening and closing times of live classes in bulk';
$string['firstclass'] = 'First class';
$string['fixerrors'] = 'Fix the problems above and try again. Nothing was changed.';
$string['forgroup'] = 'Group';
$string['forgroup_help'] = 'Only groups that have no live classes yet are listed. For a private student, create a group that holds that student, then choose it here.';
$string['grace'] = 'Keep the link open after the class ends (minutes)';
$string['grace_help'] = 'The join link closes at the end of the class plus this many minutes. After that nobody can enter the room, so students cannot end up in a finished class. People already inside are not removed.';
$string['groupcreated'] = 'Done. {$a->count} live class(es) were created for the group {$a->group}.';
$string['groupcreated_next'] = 'Check the result with a test student who is in the group and another who is not. The student outside the group should not see these classes at all.';
$string['groupexisting'] = 'Existing group';
$string['groupmembers'] = 'Members';
$string['groupnew'] = 'New group';
$string['intro'] = 'Set when each live class opens and closes. The join link works only between these two times, and the "Next live class" card on the student dashboard follows them.';
$string['lastclass'] = 'Last class';
$string['liveclass'] = 'Live class';
$string['managemembers'] = 'Manage members';
$string['megroup'] = 'Existing group (for "An existing group")';
$string['mehidden'] = 'Hide the new groups from the other students';
$string['mehidden_desc'] = 'Recommended when groups are named after students: other students will not see these groups, their names or their members.';
$string['membersadded'] = 'Done. {$a->added} student(s) were put into groups, and {$a->created} new group(s) were created.';
$string['membersnext'] = 'Next, create the live classes of the new group(s) in the "Group classes" tab.';
$string['memode'] = 'Put the chosen students in';
$string['memode_each'] = 'A new group for each student, named after the student';
$string['memode_existing'] = 'An existing group';
$string['memode_one'] = 'One new group for all of them';
$string['mename'] = 'Name of the new group (for "One new group")';
$string['minutes'] = 'Class length (minutes)';
$string['modelclasses'] = 'Model classes (not limited to a group)';
$string['moveclass'] = 'Class to move';
$string['movemode'] = 'What moves';
$string['movemode_following'] = 'This class and every later class, by the same number of days';
$string['movemode_help'] = '"This class only" changes just the chosen class. The other choice also moves every class after it in the same set by the same number of days, and only the days: their hours stay as they are, so postponing a class to tomorrow postpones the rest to the next day at their usual hours. To change an hour, edit that class by hand. Classes without an opening time are skipped, and each class keeps its length.';
$string['movemode_one'] = 'This class only';
$string['movenewopening'] = 'New opening time';
$string['movenewopening_help'] = 'The new start time of the chosen class. It can be in the past, and its hour can differ from before. The closing time moves with it, so the class keeps its length.';
$string['movenobasis'] = 'The chosen class had no opening time, so there is no date to count the postponement from. Only this class was changed; the later classes were left as they are.';
$string['movenoclasses'] = 'This set has no live classes.';
$string['movewhose'] = 'Whose classes';
$string['navtitle'] = 'Class schedule';
$string['newclassname'] = 'New class name';
$string['newcloses'] = 'Will close';
$string['newopens'] = 'Will open';
$string['nocourses'] = 'No course has a live class (BigBlueButton) yet.';
$string['nogroups'] = 'This course has no groups yet. Create them in Participants > Groups, add the students, then come back.';
$string['nosessions'] = 'This course has no live class (BigBlueButton) activities.';
$string['nosources'] = 'There is no live class to copy from.';
$string['nostudentswithoutgroup'] = 'Every student of this course is already in a group.';
$string['nothingtochange'] = 'Nothing to change: the times are already as requested.';
$string['notplaced'] = '{$a} live class(es) did not fit before the end of the search window and were left without a time.';
$string['notset'] = 'Not set';
$string['numclasses'] = '{$a} live classes';
$string['opencourse'] = 'Open the course';
$string['optioncsv'] = 'Edit in a spreadsheet';
$string['optioncsv_desc'] = 'Download the template, fill in the "opens" and "closes" columns (leave a cell empty to keep it, or write - to remove a time), save it as CSV and upload it. Do not change the "cmid" column.';
$string['optionmove'] = 'Move a class (and postpone the ones after it)';
$string['optionmove_desc'] = 'Give one live class a new date and time, even if it has already passed. You can also move every later class of the same set by the same number of days (hours unchanged), which is how you postpone the rest of the course.';
$string['optionpattern'] = 'Create from a weekly pattern';
$string['optionpattern_desc'] = 'For classes that repeat every week. The live classes are given dates one after another, in the order they appear on the course page.';
$string['orphannotice'] = '{$a} live class(es) belong to a group that was deleted, so students no longer see them. You can delete them.';
$string['othersuntouched'] = '{$a} other live class(es) of this course are not touched.';
$string['plannotfound'] = 'This preview has expired. Please create the schedule again.';
$string['pluginname'] = 'Live class schedule';
$string['previewchanges'] = 'Preview the changes';
$string['previewcreate'] = 'Preview the new classes';
$string['previewcreate_note'] = 'Each copy keeps the settings of the original, gets its own room, is shown to students, and is hidden from everybody outside the group. Copying takes a few seconds per class.';
$string['previewcreateheading'] = 'New live classes for the group {$a}';
$string['previewheading'] = 'Check the changes';
$string['previewmembersheading'] = 'Check before saving';
$string['privacy:metadata'] = 'The Live class schedule tool changes live classes (their times, and copies made for groups) and stores no personal data.';
$string['rowactions'] = 'Actions';
$string['rowsaved'] = 'The times of "{$a}" were saved.';
$string['saverowtimes'] = 'Save times';
$string['scope'] = 'Change the times of';
$string['scope_all'] = 'All live classes ({$a})';
$string['scope_group'] = 'Group: {$a->group} ({$a->count})';
$string['scope_help'] = 'When some live classes belong to a group, choose whose classes get the new times: all of them, only the model classes that no group is limited to, or the classes of one group.';
$string['scope_master'] = 'Model classes, not limited to a group ({$a})';
$string['sectiongroup'] = 'Create live classes for a group';
$string['sectiongroup_desc'] = 'One step: each live class of the chosen set is copied for the group, limited to that group (students outside it do not see it at all) and given its own times. Each copy gets its own room.';
$string['sectionmembers'] = 'Put students into groups';
$string['sectionmembers_desc'] = 'Students enrolled in this course who are not in any group yet. Choose some of them, then put them in an existing group, in one new group, or give each a new group named after them.';
$string['sectiontimes'] = 'Change the times of existing classes';
$string['sectiontimes_desc'] = 'For classes that already exist. If some of them belong to a group, you can choose whose classes to change.';
$string['setschedule'] = 'Times';
$string['setschedule_desc'] = 'Give the new classes opening and closing times from a weekly pattern';
$string['showclasses'] = 'Show the classes';
$string['showwhich'] = 'Show the classes of';
$string['skipdates'] = 'Dates with no class';
$string['skipdates_help'] = 'One date per line, written like 2026-12-25 (holidays, breaks). These days are skipped.';
$string['source_master'] = 'Model classes, not limited to a group ({$a})';
$string['startdate'] = 'First date to use';
$string['starttime'] = 'Class start time';
$string['starttime_help'] = 'The time the class starts and the room opens, such as 19:00. Teachers and students can enter the room from this time.';
$string['statuschange'] = 'Will change';
$string['statusunchanged'] = 'No change';
$string['student'] = 'Student';
$string['studentsshown'] = 'Showing the first {$a->shown} of {$a->total} students without a group.';
$string['summary'] = '{$a->total} live class(es) in this course, {$a->unscheduled} without an opening time.';
$string['tab_groupclasses'] = 'Group classes';
$string['tab_members'] = 'Students and groups';
$string['tab_move'] = 'Move and postpone';
$string['tab_schedule'] = 'Schedule';
$string['tab_times'] = 'Change times';
$string['timezonenote'] = 'Times are in your time zone: {$a}';
$string['unknowngroup'] = '(deleted group)';
$string['weekdays'] = 'Class days';
$string['which'] = 'Apply to';
$string['which_all'] = 'All live classes (replace existing times)';
$string['which_unscheduled'] = 'Only live classes that have no opening time yet';
$string['withouttime'] = 'Without a time';
