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
 * Live class schedule tool: set the opening and closing times of a course's live classes in bulk.
 *
 * Steps: choose a course. Its page has tabs: the schedule (with edit and delete on every row), students into groups,
 * the live classes of a group (copies of the original classes, limited to the group), changing times from a weekly pattern
 * or a CSV file, and moving a class (postponing the ones after it). Changes of many classes show a preview first.
 *
 * @package    tool_fajrschedule
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->libdir . '/csvlib.class.php');

use tool_fajrschedule\form\csv_form;
use tool_fajrschedule\form\group_form;
use tool_fajrschedule\form\move_form;
use tool_fajrschedule\form\pattern_fields;
use tool_fajrschedule\form\pattern_form;
use tool_fajrschedule\form\row_form;
use tool_fajrschedule\local\members;
use tool_fajrschedule\local\parser;
use tool_fajrschedule\local\planner;
use tool_fajrschedule\local\scheduler;

$courseid = optional_param('courseid', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$token = optional_param('token', '', PARAM_ALPHANUM);
$tab = optional_param('tab', 'schedule', PARAM_ALPHA);
if (!in_array($tab, ['schedule', 'members', 'groupclasses', 'times', 'move'], true)) {
    $tab = 'schedule';
}

admin_externalpage_setup('tool_fajrschedule', '', $courseid ? ['courseid' => $courseid, 'tab' => $tab] : null);

$tz = core_date::get_user_timezone_object();
$tzname = core_date::get_user_timezone();
$datetimeformat = get_string('strftimedaydatetime', 'langconfig');

/**
 * Formats a time for display, or says it is not set.
 *
 * @param int $time
 * @return string
 */
function tool_fajrschedule_show_time(int $time): string {
    return $time ? userdate($time, get_string('strftimedaydatetime', 'langconfig')) : get_string('notset', 'tool_fajrschedule');
}

// ---------------------------------------------------------------- Step 1: choose a course.
if (!$courseid) {
    $sql = "SELECT c.id, c.fullname, COUNT(bb.id) AS num
              FROM {course} c
              JOIN {bigbluebuttonbn} bb ON bb.course = c.id
             WHERE c.id <> :siteid
          GROUP BY c.id, c.fullname
          ORDER BY c.fullname";
    $options = [];
    foreach ($DB->get_records_sql($sql, ['siteid' => SITEID]) as $record) {
        $options[$record->id] = format_string($record->fullname, true, ['context' => context_course::instance($record->id)]) .
            ' (' . get_string('numclasses', 'tool_fajrschedule', $record->num) . ')';
    }

    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('pluginname', 'tool_fajrschedule'));
    echo html_writer::tag('p', get_string('intro', 'tool_fajrschedule'));
    if (!$options) {
        echo $OUTPUT->notification(get_string('nocourses', 'tool_fajrschedule'), \core\output\notification::NOTIFY_INFO);
    } else {
        echo html_writer::start_tag('form', ['method' => 'get', 'action' => $PAGE->url->out_omit_querystring(), 'class' => 'mb-4']);
        echo html_writer::label(get_string('choosecourse', 'tool_fajrschedule'), 'id_courseid', true, ['class' => 'd-block mb-2']);
        echo html_writer::select($options, 'courseid', '', ['' => get_string('choosedots')], ['id' => 'id_courseid', 'class' => 'me-2']);
        echo html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-primary',
            'value' => get_string('continue')]);
        echo html_writer::end_tag('form');
    }
    echo $OUTPUT->footer();
    exit;
}

// ---------------------------------------------------------------- A course is chosen.
$course = get_course($courseid);
$coursecontext = context_course::instance($courseid);
require_capability('moodle/course:manageactivities', $coursecontext);
$coursename = format_string($course->fullname, true, ['context' => $coursecontext]);
$sessions = scheduler::get_sessions($courseid);
$canmanagegroups = has_capability('moodle/course:managegroups', $coursecontext);
if ($tab === 'members' && !$canmanagegroups) {
    $tab = 'schedule';
}
$backurl = new moodle_url('/admin/tool/fajrschedule/index.php');

/**
 * The address of one tab of this course's page.
 *
 * @param string $tabid
 * @param array $params Extra parameters.
 * @return moodle_url
 */
$taburl = function (string $tabid, array $params = []) use ($courseid): moodle_url {
    return new moodle_url('/admin/tool/fajrschedule/index.php', ['courseid' => $courseid, 'tab' => $tabid] + $params);
};
$courseurl = $taburl('schedule');

/**
 * The tabs at the top of the tool.
 *
 * @param string $current The tab to highlight.
 * @return string
 */
$tabsbar = function (string $current) use ($taburl, $canmanagegroups, $OUTPUT): string {
    $tabs = [];
    foreach (['schedule', 'members', 'groupclasses', 'times', 'move'] as $id) {
        if ($id === 'members' && !$canmanagegroups) {
            continue;
        }
        $tabs[] = new \core\output\tabobject($id, $taburl($id), get_string('tab_' . $id, 'tool_fajrschedule'));
    }
    return $OUTPUT->tabtree($tabs, $current);
};

/**
 * Starts a page of this course: the header, the course name and the tabs.
 *
 * @param string $current The tab to highlight.
 */
$begin = function (string $current) use ($OUTPUT, $coursename, $tabsbar): void {
    echo $OUTPUT->header();
    echo $OUTPUT->heading($coursename);
    echo $tabsbar($current);
};

// Download the spreadsheet template.
if ($action === 'template') {
    require_sesskey();
    $writer = new csv_export_writer('comma', '"', 'application/download', true);
    $writer->set_filename('live-class-schedule-course' . $courseid);
    $writer->add_data(['cmid', 'section', 'name', 'group', 'opens', 'closes']);
    $format = function (int $time) use ($tz): string {
        return $time ? (new DateTimeImmutable('@' . $time))->setTimezone($tz)->format('Y-m-d H:i') : '';
    };
    foreach ($sessions as $session) {
        $writer->add_data([$session->cmid, $session->sectionname, $session->name, $session->groupname,
            $format($session->opening), $format($session->closing)]);
    }
    $writer->download_file();
    exit;
}

// Put students into groups: check what will happen before anything is saved.
if ($action === 'previewmembers') {
    require_sesskey();
    require_capability('moodle/course:managegroups', $coursecontext);
    $userids = array_values(array_unique(array_map('intval', optional_param_array('userids', [], PARAM_INT))));
    $memode = optional_param('memode', members::MODE_EACH, PARAM_ALPHA);
    $megroup = optional_param('megroup', 0, PARAM_INT);
    $mename = trim(optional_param('mename', '', PARAM_TEXT));
    $mehidden = optional_param('mehidden', 0, PARAM_BOOL);

    $users = $userids ? $DB->get_records_list('user', 'id', $userids, '', 'id, email, ' .
        implode(', ', \core_user\fields::get_name_fields())) : [];
    $studentnames = members::student_names($users);
    foreach ($studentnames as $uid => $unused) {
        if (!is_enrolled($coursecontext, $uid, '', true)) {
            unset($studentnames[$uid]);
        }
    }
    $existinggroups = scheduler::get_course_groups($courseid);
    [$memberrows, $memberror] = members::plan($studentnames, $memode, $megroup, $mename, $existinggroups);

    $begin('members');
    echo $OUTPUT->heading(get_string('previewmembersheading', 'tool_fajrschedule'), 3);
    if ($memberror !== '') {
        echo $OUTPUT->notification(get_string('errormembers_' . $memberror, 'tool_fajrschedule'),
            \core\output\notification::NOTIFY_ERROR);
        echo $OUTPUT->render(new single_button($taburl('members'), get_string('back'), 'get'));
    } else {
        $table = new html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->head = [get_string('student', 'tool_fajrschedule'), get_string('email'), get_string('group'), get_string('status')];
        $groupcount = [];
        foreach ($memberrows as $row) {
            $groupcount[$row->groupname] = true;
            $badge = $row->isnew
                ? html_writer::span(get_string('groupnew', 'tool_fajrschedule'), 'badge bg-success text-white')
                : html_writer::span(get_string('groupexisting', 'tool_fajrschedule'), 'badge bg-secondary text-white');
            $table->data[] = [s($studentnames[$row->userid]), s($users[$row->userid]->email), s($row->groupname), $badge];
        }
        echo html_writer::table($table);

        $token = random_string(16);
        $SESSION->tool_fajrschedule = [$token => [
            'type' => 'members', 'courseid' => $courseid, 'userids' => array_keys($studentnames), 'memode' => $memode,
            'megroup' => $megroup, 'mename' => $mename, 'hidden' => (bool) $mehidden,
        ]];
        echo html_writer::tag('p', get_string('confirmmembers', 'tool_fajrschedule', (object) [
            'students' => count($memberrows), 'groups' => count($groupcount),
        ]));
        $applyurl = new moodle_url('/admin/tool/fajrschedule/index.php', [
            'courseid' => $courseid, 'action' => 'applymembers', 'token' => $token,
        ]);
        echo html_writer::start_div('d-flex gap-2');
        echo $OUTPUT->render(new single_button($applyurl, get_string('applymembers', 'tool_fajrschedule'), 'post',
            single_button::BUTTON_PRIMARY));
        echo $OUTPUT->render(new single_button($taburl('members'), get_string('cancel'), 'get'));
        echo html_writer::end_div();
    }
    echo $OUTPUT->footer();
    exit;
}

// Deleting live classes: say what will go before anything is removed.
if ($action === 'confirmdelete') {
    require_sesskey();
    $cmids = array_map('intval', optional_param_array('cmids', [], PARAM_INT));
    if ($single = optional_param('cmid', 0, PARAM_INT)) {
        $cmids[] = $single;
    }
    if (optional_param('orphans', 0, PARAM_BOOL)) {
        $cmids = array_merge($cmids, scheduler::orphan_cmids($sessions, scheduler::get_course_groups($courseid)));
    }
    // Only live classes of this course can be chosen.
    $cmids = array_values(array_unique(array_filter($cmids, function (int $id) use ($sessions): bool {
        return isset($sessions[$id]);
    })));

    $begin('schedule');
    echo $OUTPUT->heading(get_string('deleteheading', 'tool_fajrschedule'), 3);
    if (!$cmids) {
        echo $OUTPUT->notification(get_string('deletenoneselected', 'tool_fajrschedule'), \core\output\notification::NOTIFY_WARNING);
        echo $OUTPUT->render(new single_button($courseurl, get_string('back'), 'get'));
    } else {
        $table = new html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->head = [
            get_string('section'), get_string('liveclass', 'tool_fajrschedule'), get_string('group'),
            get_string('currentopens', 'tool_fajrschedule'),
        ];
        foreach ($cmids as $id) {
            $table->data[] = [
                s($sessions[$id]->sectionname), s($sessions[$id]->name),
                $sessions[$id]->groupname === '' ? get_string('everyone', 'tool_fajrschedule') : s($sessions[$id]->groupname),
                tool_fajrschedule_show_time($sessions[$id]->opening),
            ];
        }
        echo html_writer::table($table);
        echo $OUTPUT->notification(get_string('deleteconfirm', 'tool_fajrschedule', count($cmids)),
            \core\output\notification::NOTIFY_WARNING);
        echo html_writer::tag('p', get_string('deletenote', 'tool_fajrschedule'), ['class' => 'text-muted']);

        $token = random_string(16);
        $SESSION->tool_fajrschedule = [$token => ['type' => 'delete', 'courseid' => $courseid, 'cmids' => $cmids]];
        $applyurl = new moodle_url('/admin/tool/fajrschedule/index.php', [
            'courseid' => $courseid, 'action' => 'applydelete', 'token' => $token,
        ]);
        echo html_writer::start_div('d-flex gap-2');
        echo $OUTPUT->render(new single_button($applyurl, get_string('deleteapply', 'tool_fajrschedule', count($cmids)), 'post',
            single_button::BUTTON_DANGER));
        echo $OUTPUT->render(new single_button($courseurl, get_string('cancel'), 'get'));
        echo html_writer::end_div();
    }
    echo $OUTPUT->footer();
    exit;
}

// Apply a checked schedule, create a group's live classes, or put students into groups.
if (in_array($action, ['apply', 'applygroup', 'applymembers', 'applydelete'], true)) {
    require_sesskey();
    $stored = $SESSION->tool_fajrschedule[$token] ?? null;
    $kind = ['apply' => 'times', 'applygroup' => 'group', 'applymembers' => 'members', 'applydelete' => 'delete'][$action];
    $begin(['times' => 'schedule', 'group' => 'groupclasses', 'members' => 'members', 'delete' => 'schedule'][$kind]);
    if (!$stored || (int) $stored['courseid'] !== $courseid || ($stored['type'] ?? 'times') !== $kind) {
        echo $OUTPUT->notification(get_string('plannotfound', 'tool_fajrschedule'), \core\output\notification::NOTIFY_ERROR);
    } else {
        // The preview can be used once only, so a reload or a second click cannot run it again.
        unset($SESSION->tool_fajrschedule[$token]);
        try {
            if ($kind === 'group') {
                require_capability('mod/bigbluebuttonbn:addinstance', $coursecontext);
                require_all_capabilities(['moodle/backup:backuptargetimport', 'moodle/restore:restoretargetimport'], $coursecontext);
                $created = scheduler::create_group_classes($courseid, (int) $stored['groupid'], $stored['templates'],
                    $stored['changes']);
                $groupnames = scheduler::get_course_groups($courseid);
                echo $OUTPUT->notification(get_string('groupcreated', 'tool_fajrschedule', (object) [
                    'count' => count($created),
                    'group' => s(scheduler::display_name($groupnames[(int) $stored['groupid']] ?? '', $coursecontext)),
                ]), \core\output\notification::NOTIFY_SUCCESS);
                echo html_writer::tag('p', get_string('groupcreated_next', 'tool_fajrschedule'));
            } else if ($kind === 'delete') {
                [$deleted, $failed] = scheduler::delete_classes($courseid, $stored['cmids']);
                if ($deleted) {
                    echo $OUTPUT->notification(get_string('deleted', 'tool_fajrschedule', $deleted),
                        \core\output\notification::NOTIFY_SUCCESS);
                }
                if ($failed) {
                    echo $OUTPUT->notification(get_string('deletefailed', 'tool_fajrschedule', s(implode(get_string('listsep', 'langconfig') . ' ', $failed))),
                        \core\output\notification::NOTIFY_ERROR);
                }
            } else if ($kind === 'members') {
                require_capability('moodle/course:managegroups', $coursecontext);
                [$newgroups, $added] = members::apply($courseid, $stored['userids'], $stored['memode'], (int) $stored['megroup'],
                    $stored['mename'], !empty($stored['hidden']));
                echo $OUTPUT->notification(get_string('membersadded', 'tool_fajrschedule', (object) [
                    'added' => $added, 'created' => count($newgroups),
                ]), \core\output\notification::NOTIFY_SUCCESS);
                echo html_writer::tag('p', get_string('membersnext', 'tool_fajrschedule'));
                $nextparams = ['courseid' => $courseid];
                if ($newgroups) {
                    $nextparams['pregroup'] = reset($newgroups);
                } else if ((int) $stored['megroup']) {
                    $nextparams['pregroup'] = (int) $stored['megroup'];
                }
                $nexturl = $taburl('groupclasses', array_diff_key($nextparams, ['courseid' => true]));
                echo html_writer::div(html_writer::link($nexturl, get_string('createclassesnow', 'tool_fajrschedule'),
                    ['class' => 'btn btn-primary']), 'mb-3');
            } else {
                $updated = scheduler::apply($courseid, $stored['changes']);
                echo $OUTPUT->notification(get_string('applied', 'tool_fajrschedule', $updated),
                    \core\output\notification::NOTIFY_SUCCESS);
            }
        } catch (\Throwable $e) {
            if ($kind === 'group') {
                // Copies made before the problem have already been removed.
                $message = get_string('errorcreatefailed', 'tool_fajrschedule', s($e->getMessage()));
            } else if ($e instanceof moodle_exception) {
                $message = s($e->getMessage());
            } else {
                throw $e;
            }
            echo $OUTPUT->notification($message, \core\output\notification::NOTIFY_ERROR);
        }
    }
    echo html_writer::div(
        html_writer::link($kind === 'members' ? $taburl('members') : $courseurl, get_string('backtocourse', 'tool_fajrschedule'),
            ['class' => 'btn btn-secondary me-2']) .
        html_writer::link(new moodle_url('/course/view.php', ['id' => $courseid]),
            get_string('opencourse', 'tool_fajrschedule'), ['class' => 'btn btn-secondary']),
        'mt-3'
    );
    echo $OUTPUT->footer();
    exit;
}

// What the course already has: its groups, and which live classes belong to which group.
$coursegroups = scheduler::get_course_groups($courseid);
$groupdisplay = [];
foreach ($coursegroups as $id => $rawname) {
    $groupdisplay[$id] = scheduler::display_name($rawname, $coursecontext);
}
$countbygroup = [];
foreach ($sessions as $session) {
    $countbygroup[$session->groupid] = ($countbygroup[$session->groupid] ?? 0) + 1;
}
$hasgroupclasses = count(array_diff_key($countbygroup, [0 => true])) > 0;

// Which live classes a change can apply to (only offered when some classes belong to a group).
$scopes = ['all' => get_string('scope_all', 'tool_fajrschedule', count($sessions))];
// Where a new group's classes can be copied from.
$sources = [];
if (!empty($countbygroup[0])) {
    $sources['master'] = get_string('source_master', 'tool_fajrschedule', $countbygroup[0]);
}
if ($hasgroupclasses) {
    $scopes['master'] = get_string('scope_master', 'tool_fajrschedule', (int) ($countbygroup[0] ?? 0));
    foreach ($countbygroup as $id => $count) {
        if ($id) {
            $label = get_string('scope_group', 'tool_fajrschedule', (object) [
                'group' => s($groupdisplay[$id] ?? get_string('unknowngroup', 'tool_fajrschedule')), 'count' => $count,
            ]);
            $scopes['g' . $id] = $label;
            $sources['g' . $id] = $label;
        }
    }
}
// Groups that can still get classes: the ones that have none yet.
$newgroups = [];
foreach ($groupdisplay as $id => $name) {
    if (empty($countbygroup[$id])) {
        $newgroups[$id] = s($name);
    }
}

// The table of the schedule can be limited to one set of classes.
$rowscope = optional_param('rowscope', 'all', PARAM_ALPHANUM);
if (!isset($scopes[$rowscope])) {
    $rowscope = 'all';
}

// Moving one class (and the ones after it) works inside one set of classes: the model classes or one group's.
$movescopes = $hasgroupclasses ? array_diff_key($scopes, ['all' => true]) : ['all' => $scopes['all']];
$movescope = optional_param('movescope', '', PARAM_ALPHANUM);
if (!isset($movescopes[$movescope])) {
    $movescope = count($movescopes) === 1 ? (string) array_key_first($movescopes) : '';
}

// Only the forms of the open tab are built: each one sends its data back to its own tab.
$csvform = null;
$patternform = null;
$moveform = null;
$groupform = null;
$rowform = null;
$moveclasses = [];
$rowerror = '';
$editcmid = 0;

if ($tab === 'times') {
    $csvform = new csv_form($taburl('times'), ['courseid' => $courseid]);
    $patternform = new pattern_form($taburl('times'), ['courseid' => $courseid, 'scopes' => $scopes]);
} else if ($tab === 'move') {
    if ($movescope !== '') {
        foreach (scheduler::filter_sessions($sessions, $movescope) as $session) {
            $moveclasses[$session->cmid] = s($session->sectionname . ' — ' . $session->name . ' — ' .
                tool_fajrschedule_show_time($session->opening));
        }
        if ($moveclasses) {
            $moveform = new move_form($taburl('move', ['movescope' => $movescope]),
                ['courseid' => $courseid, 'movescope' => $movescope, 'classes' => $moveclasses]);
        }
    }
} else if ($tab === 'groupclasses') {
    $groupform = $newgroups && $sources
        ? new group_form($taburl('groupclasses'), ['courseid' => $courseid, 'groups' => $newgroups, 'sources' => $sources,
            'defaultgroup' => optional_param('pregroup', 0, PARAM_INT)])
        : null;
} else if ($tab === 'schedule') {
    // Editing the times of one row.
    $editcmid = optional_param('edit', 0, PARAM_INT);
    if ($editcmid) {
        if (!isset($sessions[$editcmid])) {
            redirect($courseurl, get_string('errorrowgone', 'tool_fajrschedule'), null,
                \core\output\notification::NOTIFY_ERROR);
        }
        $rowform = new row_form($taburl('schedule'), ['courseid' => $courseid, 'cmid' => $editcmid, 'rowscope' => $rowscope]);
        $rowform->set_data(['opening' => $sessions[$editcmid]->opening, 'closing' => $sessions[$editcmid]->closing]);
        $backtotable = $taburl('schedule', ['rowscope' => $rowscope]);
        if ($rowform->is_cancelled()) {
            redirect($backtotable);
        } else if ($data = $rowform->get_data()) {
            try {
                scheduler::apply($courseid, [$editcmid => ['opening' => (int) $data->opening, 'closing' => (int) $data->closing]]);
            } catch (moodle_exception $e) {
                $rowerror = s($e->getMessage());
            }
            if ($rowerror === '') {
                redirect($backtotable, get_string('rowsaved', 'tool_fajrschedule', s($sessions[$editcmid]->name)), null,
                    \core\output\notification::NOTIFY_SUCCESS);
            }
        }
    }
}

// Build a schedule from whichever form was submitted.
$changes = null;
$creategroup = null;
$parseerrors = [];
$warnings = [];
if ($csvform && ($data = $csvform->get_data())) {
    $content = $csvform->get_file_content('csvfile');
    [$changes, $parseerrors] = parser::parse((string) $content, $data->dateformat, $tz, array_keys($sessions));
} else if ($patternform && ($data = $patternform->get_data())) {
    [$weekdays, $startdate, $time, $minutes, $grace, $skipdates] = pattern_fields::read($data, $tz);
    $scoped = scheduler::filter_sessions($sessions, $data->scope ?? 'all');
    [$changes, $notplaced] = planner::plan($scoped, $tz, $startdate, $weekdays, $time, $minutes, $grace, $data->which, $skipdates);
    if ($notplaced > 0) {
        $warnings[] = get_string('notplaced', 'tool_fajrschedule', $notplaced);
    }
} else if ($moveform && ($data = $moveform->get_data())) {
    [$changes, $nobasis] = planner::move(scheduler::filter_sessions($sessions, $movescope), (int) $data->movecmid,
        (int) $data->movenewopening, $data->movemode === move_form::MODE_FOLLOWING, $tz);
    if ($nobasis) {
        $warnings[] = get_string('movenobasis', 'tool_fajrschedule');
    }
} else if ($groupform && ($data = $groupform->get_data())) {
    $creategroup = (object) ['groupid' => (int) $data->groupid, 'source' => $data->source, 'changes' => [], 'warnings' => []];
    if (!empty($data->setschedule)) {
        [$weekdays, $startdate, $time, $minutes, $grace, $skipdates] = pattern_fields::read($data, $tz, group_form::PREFIX);
        $templates = scheduler::filter_sessions($sessions, $data->source);
        [$creategroup->changes, $notplaced] = planner::plan($templates, $tz, $startdate, $weekdays, $time, $minutes, $grace,
            planner::WHICH_ALL, $skipdates);
        if ($notplaced > 0) {
            $creategroup->warnings[] = get_string('notplaced', 'tool_fajrschedule', $notplaced);
        }
    }
}

if (!$sessions) {
    echo $OUTPUT->header();
    echo $OUTPUT->heading($coursename);
    echo html_writer::tag('p', html_writer::link($backurl, get_string('anothercourse', 'tool_fajrschedule')) .
        ' &middot; ' . get_string('timezonenote', 'tool_fajrschedule', $tzname));
    echo $OUTPUT->notification(get_string('nosessions', 'tool_fajrschedule'), \core\output\notification::NOTIFY_INFO);
    echo $OUTPUT->footer();
    exit;
}

// ---------------------------------------------------------------- Preview of a group's new live classes.
if ($creategroup !== null) {
    $groupid = $creategroup->groupid;
    $groupraw = $coursegroups[$groupid] ?? '';
    $templates = scheduler::filter_sessions($sessions, $creategroup->source);
    $problems = [];
    if (!scheduler::can_restrict_by_group()) {
        $problems[] = get_string('errornoavailability', 'tool_fajrschedule');
    }
    if (!has_capability('mod/bigbluebuttonbn:addinstance', $coursecontext) ||
            !has_all_capabilities(['moodle/backup:backuptargetimport', 'moodle/restore:restoretargetimport'], $coursecontext)) {
        $problems[] = get_string('errornocapability', 'tool_fajrschedule');
    }
    if (!isset($coursegroups[$groupid])) {
        $problems[] = get_string('errornogroup', 'tool_fajrschedule');
    }
    if (!empty($countbygroup[$groupid])) {
        $problems[] = get_string('errorgrouphasclasses', 'tool_fajrschedule');
    }
    if (!$templates) {
        $problems[] = get_string('errornotemplates', 'tool_fajrschedule');
    }

    $begin('groupclasses');
    echo $OUTPUT->heading(get_string('previewcreateheading', 'tool_fajrschedule', s($groupdisplay[$groupid] ?? '')), 3);
    foreach ($problems as $problem) {
        echo $OUTPUT->notification($problem, \core\output\notification::NOTIFY_ERROR);
    }
    foreach ($creategroup->warnings as $warning) {
        echo $OUTPUT->notification($warning, \core\output\notification::NOTIFY_WARNING);
    }

    if (!$problems) {
        $rows = scheduler::plan_group_copies($templates, $groupraw, $creategroup->changes, $coursecontext);
        $table = new html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->head = [
            get_string('section'), get_string('copiedfrom', 'tool_fajrschedule'), get_string('newclassname', 'tool_fajrschedule'),
            get_string('newopens', 'tool_fajrschedule'), get_string('newcloses', 'tool_fajrschedule'),
        ];
        foreach ($rows as $row) {
            $table->data[] = [
                s($row->template->sectionname), s($row->template->name), s($row->newdisplay),
                tool_fajrschedule_show_time($row->opening), tool_fajrschedule_show_time($row->closing),
            ];
        }
        echo html_writer::table($table);
        echo html_writer::tag('p', get_string('previewcreate_note', 'tool_fajrschedule'), ['class' => 'text-muted']);

        $token = random_string(16);
        $SESSION->tool_fajrschedule = [$token => [
            'type' => 'group', 'courseid' => $courseid, 'groupid' => $groupid,
            'templates' => array_map('intval', array_keys($templates)), 'changes' => $creategroup->changes,
        ]];
        echo html_writer::tag('p', get_string('confirmcreate', 'tool_fajrschedule', (object) [
            'count' => count($rows), 'group' => s($groupdisplay[$groupid]),
        ]));
        $applyurl = new moodle_url('/admin/tool/fajrschedule/index.php', [
            'courseid' => $courseid, 'action' => 'applygroup', 'token' => $token,
        ]);
        echo html_writer::start_div('d-flex gap-2');
        echo $OUTPUT->render(new single_button($applyurl, get_string('createclasses', 'tool_fajrschedule', count($rows)), 'post',
            single_button::BUTTON_PRIMARY));
        echo $OUTPUT->render(new single_button($taburl('groupclasses'), get_string('cancel'), 'get'));
        echo html_writer::end_div();
    } else {
        echo $OUTPUT->render(new single_button($taburl('groupclasses'), get_string('back'), 'get'));
    }
    echo $OUTPUT->footer();
    exit;
}

// ---------------------------------------------------------------- Preview of new times.
if ($changes !== null) {
    $previewback = $tab === 'move' ? $taburl('move', ['movescope' => $movescope]) : $taburl('times');
    $begin($tab);
    echo $OUTPUT->heading(get_string('previewheading', 'tool_fajrschedule'), 3);

    foreach ($parseerrors as $error) {
        $a = (object) ['line' => $error['line'] ?? 0, 'value' => s($error['value'] ?? '')];
        echo $OUTPUT->notification(get_string('csverror_' . $error['code'], 'tool_fajrschedule', $a),
            \core\output\notification::NOTIFY_ERROR);
    }
    foreach ($warnings as $warning) {
        echo $OUTPUT->notification($warning, \core\output\notification::NOTIFY_WARNING);
    }

    [$rows, $changed, $errorcount] = scheduler::build_plan($sessions, $changes);

    if ($rows) {
        $table = new html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->head = [
            get_string('section'), get_string('liveclass', 'tool_fajrschedule'), get_string('group'),
            get_string('currentopens', 'tool_fajrschedule'), get_string('currentcloses', 'tool_fajrschedule'),
            get_string('newopens', 'tool_fajrschedule'), get_string('newcloses', 'tool_fajrschedule'),
            get_string('status'),
        ];
        foreach ($rows as $row) {
            if ($row->status === scheduler::STATUS_ERROR) {
                $status = html_writer::span(get_string('error_' . $row->error, 'tool_fajrschedule'), 'badge bg-danger text-white');
            } else if ($row->status === scheduler::STATUS_CHANGE) {
                $status = html_writer::span(get_string('statuschange', 'tool_fajrschedule'), 'badge bg-success text-white');
            } else {
                $status = html_writer::span(get_string('statusunchanged', 'tool_fajrschedule'), 'badge bg-secondary text-white');
            }
            $table->data[] = [
                s($row->session->sectionname),
                s($row->session->name),
                $row->session->groupname === '' ? get_string('everyone', 'tool_fajrschedule') : s($row->session->groupname),
                tool_fajrschedule_show_time($row->session->opening),
                tool_fajrschedule_show_time($row->session->closing),
                tool_fajrschedule_show_time($row->newopening),
                tool_fajrschedule_show_time($row->newclosing),
                $status,
            ];
        }
        echo html_writer::table($table);
    }

    $others = count($sessions) - count($rows);
    if ($others > 0) {
        echo html_writer::tag('p', get_string('othersuntouched', 'tool_fajrschedule', $others), ['class' => 'text-muted']);
    }

    if (!$parseerrors && $errorcount === 0 && $changed > 0) {
        $token = random_string(16);
        $SESSION->tool_fajrschedule = [$token => ['courseid' => $courseid, 'changes' => $changes]];
        echo html_writer::tag('p', get_string('confirmapply', 'tool_fajrschedule', $changed));
        $applyurl = new moodle_url('/admin/tool/fajrschedule/index.php', [
            'courseid' => $courseid, 'action' => 'apply', 'token' => $token,
        ]);
        echo html_writer::start_div('d-flex gap-2');
        echo $OUTPUT->render(new single_button($applyurl, get_string('applychanges', 'tool_fajrschedule', $changed), 'post',
            single_button::BUTTON_PRIMARY));
        echo $OUTPUT->render(new single_button($previewback, get_string('cancel'), 'get'));
        echo html_writer::end_div();
    } else {
        if (!$parseerrors && $errorcount === 0 && $changed === 0) {
            echo $OUTPUT->notification(get_string('nothingtochange', 'tool_fajrschedule'),
                \core\output\notification::NOTIFY_INFO);
        } else {
            echo $OUTPUT->notification(get_string('fixerrors', 'tool_fajrschedule'), \core\output\notification::NOTIFY_WARNING);
        }
        echo $OUTPUT->render(new single_button($previewback, get_string('back'), 'get'));
    }

    echo $OUTPUT->footer();
    exit;
}

// ---------------------------------------------------------------- The page of the open tab.
echo $OUTPUT->header();
echo $OUTPUT->heading($coursename);
echo html_writer::tag('p', html_writer::link($backurl, get_string('anothercourse', 'tool_fajrschedule')) .
    ' &middot; ' . get_string('timezonenote', 'tool_fajrschedule', $tzname));
echo $tabsbar($tab);

// ------------------------------------------------ Tab: the schedule, with edit and delete on every row.
if ($tab === 'schedule') {
    echo $OUTPUT->heading(get_string('currentschedule', 'tool_fajrschedule'), 3);

    // With groups there can be hundreds of rows, so a short table per group comes first.
    if ($hasgroupclasses) {
        $bygroup = [];
        foreach ($sessions as $session) {
            $info = $bygroup[$session->groupid] ?? (object) ['count' => 0, 'unscheduled' => 0, 'first' => 0, 'last' => 0];
            $info->count++;
            if ($session->opening) {
                $info->first = $info->first ? min($info->first, $session->opening) : $session->opening;
                $info->last = max($info->last, $session->opening);
            } else {
                $info->unscheduled++;
            }
            $bygroup[$session->groupid] = $info;
        }
        $order = [0];
        foreach (array_keys($groupdisplay) as $id) {
            $order[] = $id;
        }
        $order = array_unique(array_merge($order, array_keys($bygroup)));

        $summary = new html_table();
        $summary->attributes['class'] = 'generaltable table-sm';
        $summary->head = [
            get_string('group'), get_string('liveclass', 'tool_fajrschedule'), get_string('withouttime', 'tool_fajrschedule'),
            get_string('firstclass', 'tool_fajrschedule'), get_string('lastclass', 'tool_fajrschedule'),
        ];
        if ($canmanagegroups) {
            // One click to the page where a teacher is added to (or taken out of) a group, e.g. to cover for a colleague.
            $summary->head[] = get_string('groupmembers', 'tool_fajrschedule');
        }
        foreach ($order as $id) {
            if (empty($bygroup[$id])) {
                continue;
            }
            $info = $bygroup[$id];
            $label = $id === 0 ? get_string('modelclasses', 'tool_fajrschedule')
                : s($groupdisplay[$id] ?? get_string('unknowngroup', 'tool_fajrschedule'));
            $summaryrow = [
                $label, $info->count, $info->unscheduled,
                tool_fajrschedule_show_time($info->first), tool_fajrschedule_show_time($info->last),
            ];
            if ($canmanagegroups) {
                $summaryrow[] = isset($coursegroups[$id])
                    ? html_writer::link(new moodle_url('/group/members.php', ['group' => $id]),
                        get_string('managemembers', 'tool_fajrschedule'), ['class' => 'btn btn-sm btn-outline-secondary'])
                    : '';
            }
            $summary->data[] = $summaryrow;
        }
        echo html_writer::table($summary);
    }

    // Classes of groups that were deleted: students cannot see them any more.
    $orphans = scheduler::orphan_cmids($sessions, $coursegroups);
    if ($orphans) {
        echo $OUTPUT->notification(get_string('orphannotice', 'tool_fajrschedule', count($orphans)),
            \core\output\notification::NOTIFY_WARNING);
        echo html_writer::div(html_writer::link(
            $taburl('schedule', ['action' => 'confirmdelete', 'orphans' => 1, 'sesskey' => sesskey()]),
            get_string('deleteorphans', 'tool_fajrschedule', count($orphans)), ['class' => 'btn btn-outline-danger']), 'mb-3');
    }

    // Edit the times of one row.
    if ($rowform) {
        echo html_writer::div('', '', ['id' => 'editrow']);
        echo html_writer::start_div('card mb-4');
        echo html_writer::start_div('card-body');
        echo $OUTPUT->heading(get_string('editrowheading', 'tool_fajrschedule', s($sessions[$editcmid]->name)), 4);
        if ($rowerror !== '') {
            echo $OUTPUT->notification($rowerror, \core\output\notification::NOTIFY_ERROR);
        }
        $rowform->display();
        echo html_writer::end_div();
        echo html_writer::end_div();
    }

    // Which classes the table shows.
    if (count($scopes) > 1) {
        echo html_writer::start_tag('form', ['method' => 'get', 'action' => $PAGE->url->out_omit_querystring(),
            'class' => 'mb-3']);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'courseid', 'value' => $courseid]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'tab', 'value' => 'schedule']);
        echo html_writer::label(get_string('showwhich', 'tool_fajrschedule'), 'id_rowscope', true, ['class' => 'd-block mb-2']);
        echo html_writer::select($scopes, 'rowscope', $rowscope, false, ['id' => 'id_rowscope', 'class' => 'me-2']);
        echo html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-secondary',
            'value' => get_string('showclasses', 'tool_fajrschedule')]);
        echo html_writer::end_tag('form');
    }

    // The table: a tick box, the times, and the actions of each row. The ticked rows can be deleted together.
    $shown = scheduler::filter_sessions($sessions, $rowscope);
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $PAGE->url->out_omit_querystring(), 'class' => 'mb-3']);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'courseid', 'value' => $courseid]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'confirmdelete']);

    $table = new html_table();
    $table->attributes['class'] = 'generaltable table-sm';
    $master = new \core\output\checkbox_toggleall('sessions', true, [
        'id' => 'select-all-sessions', 'name' => 'select-all-sessions', 'label' => get_string('selectall'),
        'labelclasses' => 'visually-hidden', 'classes' => 'm-1',
    ]);
    $table->head = [
        $OUTPUT->render($master), get_string('section'), get_string('liveclass', 'tool_fajrschedule'), get_string('group'),
        get_string('currentopens', 'tool_fajrschedule'), get_string('currentcloses', 'tool_fajrschedule'),
        get_string('rowactions', 'tool_fajrschedule'),
    ];
    $unscheduled = 0;
    $rownumber = 0;
    foreach ($shown as $session) {
        $unscheduled += $session->opening ? 0 : 1;
        $box = new \core\output\checkbox_toggleall('sessions', false, [
            'id' => 'session' . $session->cmid, 'name' => 'cmids[]', 'value' => $session->cmid,
            'label' => $session->name, 'labelclasses' => 'visually-hidden', 'classes' => 'm-1',
        ]);
        $editurl = $taburl('schedule', ['edit' => $session->cmid, 'rowscope' => $rowscope]);
        $editurl->set_anchor('editrow');
        $deleteurl = $taburl('schedule', ['action' => 'confirmdelete', 'cmid' => $session->cmid, 'sesskey' => sesskey()]);
        if ($session->groupid && !isset($coursegroups[$session->groupid])) {
            $groupcell = html_writer::span(s($session->groupname), 'badge bg-warning text-dark');
        } else {
            $groupcell = $session->groupname === '' ? get_string('everyone', 'tool_fajrschedule') : s($session->groupname);
        }
        $table->data[] = [
            $OUTPUT->render($box), s($session->sectionname), s($session->name), $groupcell,
            tool_fajrschedule_show_time($session->opening), tool_fajrschedule_show_time($session->closing),
            html_writer::link($editurl, get_string('editrow', 'tool_fajrschedule'),
                ['class' => 'btn btn-sm btn-outline-secondary me-1']) .
            html_writer::link($deleteurl, get_string('deleterow', 'tool_fajrschedule'),
                ['class' => 'btn btn-sm btn-outline-danger']),
        ];
        if ($session->cmid === $editcmid) {
            $table->rowclasses[$rownumber] = 'table-active';
        }
        $rownumber++;
    }
    echo html_writer::table($table);
    echo html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-danger',
        'value' => get_string('deleteselected', 'tool_fajrschedule')]);
    echo html_writer::end_tag('form');

    echo html_writer::tag('p', get_string('summary', 'tool_fajrschedule', (object) [
        'total' => count($shown), 'unscheduled' => $unscheduled,
    ]), ['class' => 'text-muted']);
}

// ------------------------------------------------ Tab: students into groups.
if ($tab === 'members') {
    echo $OUTPUT->heading(get_string('sectionmembers', 'tool_fajrschedule'), 3);
    echo html_writer::tag('p', get_string('sectionmembers_desc', 'tool_fajrschedule'));
    [$ungrouped, $totalungrouped] = members::get_ungrouped_students($courseid, 300);
    if (!$ungrouped) {
        echo $OUTPUT->notification(get_string('nostudentswithoutgroup', 'tool_fajrschedule'),
            \core\output\notification::NOTIFY_INFO);
    } else {
        $studentnames = members::student_names($ungrouped);
        echo html_writer::start_tag('form', ['method' => 'post', 'action' => $PAGE->url->out_omit_querystring(),
            'class' => 'mb-4']);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'courseid', 'value' => $courseid]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'previewmembers']);

        $table = new html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $master = new \core\output\checkbox_toggleall('students', true, [
            'id' => 'select-all-students', 'name' => 'select-all-students', 'label' => get_string('selectall'),
            'labelclasses' => 'visually-hidden', 'classes' => 'm-1',
        ]);
        $table->head = [$OUTPUT->render($master), get_string('student', 'tool_fajrschedule'), get_string('email')];
        foreach ($ungrouped as $student) {
            $box = new \core\output\checkbox_toggleall('students', false, [
                'id' => 'student' . $student->id, 'name' => 'userids[]', 'value' => $student->id,
                'label' => $studentnames[$student->id], 'labelclasses' => 'visually-hidden', 'classes' => 'm-1',
            ]);
            $table->data[] = [$OUTPUT->render($box), s($studentnames[$student->id]), s($student->email)];
        }
        echo html_writer::table($table);
        if ($totalungrouped > count($ungrouped)) {
            echo html_writer::tag('p', get_string('studentsshown', 'tool_fajrschedule', (object) [
                'shown' => count($ungrouped), 'total' => $totalungrouped,
            ]), ['class' => 'text-muted']);
        }

        $modes = [
            members::MODE_EACH => get_string('memode_each', 'tool_fajrschedule'),
            members::MODE_EXISTING => get_string('memode_existing', 'tool_fajrschedule'),
            members::MODE_ONE => get_string('memode_one', 'tool_fajrschedule'),
        ];
        echo html_writer::start_div('mb-3');
        echo html_writer::label(get_string('memode', 'tool_fajrschedule'), 'id_memode', true, ['class' => 'd-block mb-1']);
        echo html_writer::select($modes, 'memode', members::MODE_EACH, false, ['id' => 'id_memode']);
        echo html_writer::end_div();

        $existing = [];
        foreach ($groupdisplay as $id => $name) {
            $existing[$id] = s($name);
        }
        echo html_writer::start_div('mb-3');
        echo html_writer::label(get_string('megroup', 'tool_fajrschedule'), 'id_megroup', true, ['class' => 'd-block mb-1']);
        echo html_writer::select($existing, 'megroup', optional_param('pregroup', 0, PARAM_INT),
            ['' => get_string('choosedots')], ['id' => 'id_megroup']);
        echo html_writer::end_div();

        echo html_writer::start_div('mb-3');
        echo html_writer::label(get_string('mename', 'tool_fajrschedule'), 'id_mename', true, ['class' => 'd-block mb-1']);
        echo html_writer::empty_tag('input', ['type' => 'text', 'name' => 'mename', 'id' => 'id_mename', 'size' => 30,
            'maxlength' => 254, 'class' => 'form-control d-inline-block w-auto']);
        echo html_writer::end_div();

        echo html_writer::start_div('form-check mb-3');
        echo html_writer::empty_tag('input', ['type' => 'checkbox', 'name' => 'mehidden', 'value' => 1, 'id' => 'id_mehidden',
            'checked' => 'checked', 'class' => 'form-check-input']);
        echo html_writer::label(get_string('mehidden', 'tool_fajrschedule'), 'id_mehidden', true, ['class' => 'form-check-label']);
        echo html_writer::tag('div', get_string('mehidden_desc', 'tool_fajrschedule'), ['class' => 'text-muted small']);
        echo html_writer::end_div();

        echo html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-primary',
            'value' => get_string('previewchanges', 'tool_fajrschedule')]);
        echo html_writer::end_tag('form');
    }
}

// ------------------------------------------------ Tab: live classes for a group.
if ($tab === 'groupclasses') {
    echo $OUTPUT->heading(get_string('sectiongroup', 'tool_fajrschedule'), 3);
    echo html_writer::tag('p', get_string('sectiongroup_desc', 'tool_fajrschedule'));
    if (!scheduler::can_restrict_by_group()) {
        echo $OUTPUT->notification(get_string('errornoavailability', 'tool_fajrschedule'), \core\output\notification::NOTIFY_ERROR);
    } else if (!$coursegroups) {
        echo $OUTPUT->notification(get_string('nogroups', 'tool_fajrschedule'), \core\output\notification::NOTIFY_INFO);
    } else if (!$groupform) {
        echo $OUTPUT->notification(get_string(!$sources ? 'nosources' : 'allgroupshaveclasses', 'tool_fajrschedule'),
            \core\output\notification::NOTIFY_INFO);
    } else {
        $groupform->display();
    }
}

// ------------------------------------------------ Tab: change the times (weekly pattern or spreadsheet).
if ($tab === 'times') {
    echo $OUTPUT->heading(get_string('sectiontimes', 'tool_fajrschedule'), 3);
    echo html_writer::tag('p', get_string('sectiontimes_desc', 'tool_fajrschedule'));
    echo $OUTPUT->heading(get_string('optionpattern', 'tool_fajrschedule'), 4);
    echo html_writer::tag('p', get_string('optionpattern_desc', 'tool_fajrschedule'));
    $patternform->display();

    echo $OUTPUT->heading(get_string('optioncsv', 'tool_fajrschedule'), 4);
    echo html_writer::tag('p', get_string('optioncsv_desc', 'tool_fajrschedule'));
    $templateurl = new moodle_url('/admin/tool/fajrschedule/index.php', [
        'courseid' => $courseid, 'action' => 'template', 'sesskey' => sesskey(),
    ]);
    echo html_writer::tag('p', html_writer::link($templateurl, get_string('downloadtemplate', 'tool_fajrschedule'),
        ['class' => 'btn btn-secondary']));
    $csvform->display();
}

// ------------------------------------------------ Tab: move a class and postpone the ones after it.
if ($tab === 'move') {
    echo $OUTPUT->heading(get_string('optionmove', 'tool_fajrschedule'), 3);
    echo html_writer::tag('p', get_string('optionmove_desc', 'tool_fajrschedule'));
    if (count($movescopes) > 1) {
        echo html_writer::start_tag('form', ['method' => 'get', 'action' => $PAGE->url->out_omit_querystring(),
            'class' => 'mb-3']);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'courseid', 'value' => $courseid]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'tab', 'value' => 'move']);
        echo html_writer::label(get_string('movewhose', 'tool_fajrschedule'), 'id_movescope', true, ['class' => 'd-block mb-2']);
        echo html_writer::select($movescopes, 'movescope', $movescope, ['' => get_string('choosedots')],
            ['id' => 'id_movescope', 'class' => 'me-2']);
        echo html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-secondary',
            'value' => get_string('showclasses', 'tool_fajrschedule')]);
        echo html_writer::end_tag('form');
    }
    if ($moveform) {
        $moveform->display();
    } else if ($movescope !== '') {
        echo $OUTPUT->notification(get_string('movenoclasses', 'tool_fajrschedule'), \core\output\notification::NOTIFY_INFO);
    }
}

echo $OUTPUT->footer();
