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
 * Reads and updates the opening and closing times of a course's live classes.
 *
 * @package    tool_fajrschedule
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_fajrschedule\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Reads and updates the opening and closing times of a course's live classes (BigBlueButton activities).
 *
 * @package    tool_fajrschedule
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scheduler {

    /** @var string Row status: the new times are the same as the current ones. */
    const STATUS_UNCHANGED = 'unchanged';

    /** @var string Row status: the times will change. */
    const STATUS_CHANGE = 'change';

    /** @var string Row status: the row cannot be applied. */
    const STATUS_ERROR = 'error';

    /**
     * Turns a formatted (HTML-safe) title into plain text, ready to be escaped once when shown.
     *
     * @param string $html
     * @return string
     */
    protected static function plain(string $html): string {
        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * A stored name as plain text for display. Print it with s() so it is escaped exactly once.
     *
     * @param string $name The name as stored.
     * @param \context $context
     * @return string
     */
    public static function display_name(string $name, \context $context): string {
        return self::plain(format_string($name, true, ['context' => $context]));
    }

    /**
     * Lists the live classes of a course in the order they appear on the course page.
     *
     * @param int $courseid
     * @return \stdClass[] Keyed by course module id. Each has cmid, instance, section, sectionname, name (plain text for
     *         display), rawname (as stored), groupid (0 when the class is not restricted to one group), groupname,
     *         opening, closing.
     */
    public static function get_sessions(int $courseid): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');

        $course = get_course($courseid);
        $modinfo = get_fast_modinfo($course);

        $cms = [];
        foreach ($modinfo->get_section_info_all() as $sectioninfo) {
            foreach ($modinfo->sections[$sectioninfo->section] ?? [] as $cmid) {
                $cm = $modinfo->cms[$cmid] ?? null;
                if (!$cm || $cm->modname !== 'bigbluebuttonbn' || $cm->deletioninprogress) {
                    continue;
                }
                $cms[$cm->instance] = [$cm, $sectioninfo];
            }
        }
        if (!$cms) {
            return [];
        }

        $records = $DB->get_records_list('bigbluebuttonbn', 'id', array_keys($cms), '', 'id, openingtime, closingtime');
        $groups = self::get_course_groups($courseid);
        $coursecontext = \context_course::instance($courseid);

        $sessions = [];
        foreach ($cms as $instanceid => [$cm, $sectioninfo]) {
            $session = new \stdClass();
            $session->cmid = (int) $cm->id;
            $session->instance = (int) $instanceid;
            $session->section = (int) $sectioninfo->section;
            $session->sectionname = self::plain(get_section_name($course, $sectioninfo));
            $session->name = self::plain(format_string($cm->name, true, ['context' => $cm->context]));
            $session->rawname = (string) $cm->name;
            $session->groupid = self::group_of_availability($cm->availability);
            $session->groupname = '';
            if ($session->groupid) {
                $session->groupname = isset($groups[$session->groupid])
                    ? self::plain(format_string($groups[$session->groupid], true, ['context' => $coursecontext]))
                    : get_string('unknowngroup', 'tool_fajrschedule');
            }
            $session->opening = isset($records[$instanceid]) ? (int) $records[$instanceid]->openingtime : 0;
            $session->closing = isset($records[$instanceid]) ? (int) $records[$instanceid]->closingtime : 0;
            $sessions[$session->cmid] = $session;
        }
        return $sessions;
    }

    /**
     * Whether this site lets a live class be limited to a group: "Restrict access" is on and its group rule is enabled.
     *
     * Without that, a copy limited to a group would be shown to everybody.
     *
     * @return bool
     */
    public static function can_restrict_by_group(): bool {
        global $CFG;
        if (empty($CFG->enableavailability)) {
            return false;
        }
        return array_key_exists('group', \core_plugin_manager::instance()->get_enabled_plugins('availability') ?? []);
    }

    /**
     * The groups of a course.
     *
     * @param int $courseid
     * @return string[] Group id => group name as stored (not yet formatted for display).
     */
    public static function get_course_groups(int $courseid): array {
        global $DB;
        return $DB->get_records_menu('groups', ['courseid' => $courseid], 'name, id', 'id, name');
    }

    /**
     * Finds the group a live class is restricted to ("Restrict access" > Group), if any.
     *
     * Only a plain "all of the following" rule is looked at, which is what this tool writes and what a teacher
     * gets when adding one group restriction.
     *
     * @param string|null $availability The availability JSON of the course module.
     * @return int The group id, or 0 when the class is not restricted to one group.
     */
    public static function group_of_availability(?string $availability): int {
        if ($availability === null || $availability === '') {
            return 0;
        }
        $tree = json_decode($availability);
        if (!is_object($tree) || ($tree->op ?? '') !== '&' || !isset($tree->c) || !is_array($tree->c)) {
            return 0;
        }
        foreach ($tree->c as $child) {
            if (is_object($child) && ($child->type ?? '') === 'group' && !empty($child->id)) {
                return (int) $child->id;
            }
        }
        return 0;
    }

    /**
     * Builds the availability JSON that limits a live class to one group and hides it from everybody else.
     *
     * Any other restriction the class already has is kept, and a restriction to a different group is replaced.
     *
     * @param string|null $availability The current availability JSON of the class.
     * @param int $groupid
     * @return string
     */
    public static function with_group(?string $availability, int $groupid): string {
        $condition = (object) ['type' => 'group', 'id' => $groupid];
        $tree = ($availability === null || $availability === '') ? null : json_decode($availability);

        if (!is_object($tree) || !isset($tree->c) || !is_array($tree->c) || !$tree->c) {
            return json_encode(['op' => '&', 'c' => [$condition], 'showc' => [false]]);
        }

        if (($tree->op ?? '') === '&' && isset($tree->showc) && is_array($tree->showc)) {
            $children = [];
            $show = [];
            foreach ($tree->c as $index => $child) {
                if (is_object($child) && ($child->type ?? '') === 'group' && !empty($child->id)) {
                    continue;
                }
                $children[] = $child;
                $show[] = (bool) ($tree->showc[$index] ?? true);
            }
            $children[] = $condition;
            $show[] = false;
            return json_encode(['op' => '&', 'c' => $children, 'showc' => $show]);
        }

        // Another kind of rule (any of, none of...): keep it whole as one part of a new "all of".
        $inner = (object) ['op' => $tree->op ?? '&', 'c' => $tree->c];
        return json_encode(['op' => '&', 'c' => [$inner, $condition], 'showc' => [false, false]]);
    }

    /**
     * Picks the live classes a change applies to.
     *
     * @param \stdClass[] $sessions From {@see self::get_sessions()}.
     * @param string $scope "all", "master" (classes not restricted to a group) or "g" followed by a group id.
     * @return \stdClass[] The chosen classes, in the same order.
     */
    public static function filter_sessions(array $sessions, string $scope): array {
        if ($scope === 'all') {
            return $sessions;
        }
        $groupid = 0;
        if (preg_match('/^g(\d+)$/', $scope, $matches)) {
            $groupid = (int) $matches[1];
        } else if ($scope !== 'master') {
            return [];
        }
        return array_filter($sessions, function (\stdClass $session) use ($groupid): bool {
            return $session->groupid === $groupid;
        });
    }

    /**
     * The name of a group's copy of a live class: the original name, a dash, then the group name.
     *
     * @param string $classname The class name as stored.
     * @param string $groupname The group name as stored.
     * @return string At most 255 characters.
     */
    public static function copy_name(string $classname, string $groupname): string {
        $suffix = ' - ' . trim($groupname);
        $room = max(1, 255 - \core_text::strlen($suffix));
        $name = \core_text::substr(trim($classname), 0, $room) . $suffix;
        return \core_text::substr($name, 0, 255);
    }

    /**
     * Describes the copies that would be made for a group, without changing anything.
     *
     * @param \stdClass[] $templates The classes to copy, in course order, from {@see self::get_sessions()}.
     * @param string $groupname The group name as stored.
     * @param array $changes cmid of the original => ['opening' => int, 'closing' => int]; missing means no time.
     * @param \context $context For formatting names.
     * @return \stdClass[] Each has template, newname (as stored), newdisplay (plain text), opening, closing.
     */
    public static function plan_group_copies(array $templates, string $groupname, array $changes, \context $context): array {
        $rows = [];
        foreach ($templates as $template) {
            $newname = self::copy_name($template->rawname, $groupname);
            $rows[] = (object) [
                'template' => $template,
                'newname' => $newname,
                'newdisplay' => self::plain(format_string($newname, true, ['context' => $context])),
                'opening' => (int) ($changes[$template->cmid]['opening'] ?? 0),
                'closing' => (int) ($changes[$template->cmid]['closing'] ?? 0),
            ];
        }
        return $rows;
    }

    /**
     * Checks the requested changes against the current state and describes each row.
     *
     * @param \stdClass[] $sessions From {@see self::get_sessions()}.
     * @param array $changes cmid => ['opening' => int|null, 'closing' => int|null]; null leaves the time alone, 0 clears it.
     * @return array [array $rows, int $changed, int $errors]. Each row has: session, newopening, newclosing, status, error.
     */
    public static function build_plan(array $sessions, array $changes): array {
        $rows = [];
        $changed = 0;
        $errors = 0;

        foreach ($sessions as $cmid => $session) {
            if (!isset($changes[$cmid])) {
                continue;
            }
            $newopening = $changes[$cmid]['opening'] ?? null;
            $newclosing = $changes[$cmid]['closing'] ?? null;
            $newopening = $newopening === null ? $session->opening : (int) $newopening;
            $newclosing = $newclosing === null ? $session->closing : (int) $newclosing;

            $error = '';
            if ($newclosing > 0 && $newopening <= 0) {
                $error = 'closingwithoutopening';
            } else if ($newclosing > 0 && $newclosing <= $newopening) {
                $error = 'closingbeforeopening';
            }

            if ($error !== '') {
                $status = self::STATUS_ERROR;
                $errors++;
            } else if ($newopening === $session->opening && $newclosing === $session->closing) {
                $status = self::STATUS_UNCHANGED;
            } else {
                $status = self::STATUS_CHANGE;
                $changed++;
            }

            $rows[] = (object) [
                'session' => $session,
                'newopening' => $newopening,
                'newclosing' => $newclosing,
                'status' => $status,
                'error' => $error,
            ];
        }

        return [$rows, $changed, $errors];
    }

    /**
     * Saves the changes, all or nothing.
     *
     * Each live class is updated in the same way as when a teacher edits it, so the calendar event
     * for its opening time is created, moved or removed, and the change is logged.
     *
     * @param int $courseid
     * @param array $changes cmid => ['opening' => int|null, 'closing' => int|null]
     * @return int The number of live classes that were changed.
     * @throws \moodle_exception When a row is not valid; nothing is saved in that case.
     */
    public static function apply(int $courseid, array $changes): int {
        global $DB;

        $sessions = self::get_sessions($courseid);
        [$rows, , $errors] = self::build_plan($sessions, $changes);
        if ($errors > 0) {
            throw new \moodle_exception('errorsinplan', 'tool_fajrschedule');
        }

        $modinfo = get_fast_modinfo($courseid);
        $updated = 0;

        $transaction = $DB->start_delegated_transaction();
        try {
            foreach ($rows as $row) {
                if ($row->status !== self::STATUS_CHANGE) {
                    continue;
                }
                $cm = $modinfo->get_cm($row->session->cmid);
                $record = $DB->get_record('bigbluebuttonbn', ['id' => $cm->instance], '*', MUST_EXIST);
                $record->openingtime = $row->newopening;
                $record->closingtime = $row->newclosing;
                $record->timemodified = time();
                $DB->update_record('bigbluebuttonbn', $record);

                // The same follow-up the activity's own edit form performs (calendar event for the opening time).
                $record->coursemodule = $cm->id;
                \mod_bigbluebuttonbn\local\helpers\mod_helper::process_post_save($record);

                \core\event\course_module_updated::create_from_cm($cm, $cm->context)->trigger();
                $updated++;
            }
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }
        $transaction->allow_commit();

        rebuild_course_cache($courseid, true);

        return $updated;
    }

    /**
     * The live classes that belong to a group which no longer exists.
     *
     * Such a class is restricted to a group that was deleted, so students can no longer see it.
     *
     * @param \stdClass[] $sessions From {@see self::get_sessions()}.
     * @param array $coursegroups From {@see self::get_course_groups()}: the groups the course has now (id => name).
     * @return int[] The course module ids, in course order.
     */
    public static function orphan_cmids(array $sessions, array $coursegroups): array {
        $cmids = [];
        foreach ($sessions as $session) {
            if ($session->groupid && !isset($coursegroups[$session->groupid])) {
                $cmids[] = (int) $session->cmid;
            }
        }
        return $cmids;
    }

    /**
     * Deletes live classes from the course.
     *
     * Only ids that are live classes of this course are touched, whatever was asked for. Each class is removed the way
     * Moodle's own "Delete" does it, so it is hidden at once and, when the recycle bin is on, can be restored from it.
     * Recordings that already exist stay on the BigBlueButton server (Moodle only detaches them from the deleted class).
     *
     * @param int $courseid
     * @param int[] $cmids The course module ids to delete.
     * @return array [int $deleted, string[] $failed]: how many were deleted, and the names of the ones that could not be.
     */
    public static function delete_classes(int $courseid, array $cmids): array {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');

        $sessions = self::get_sessions($courseid);
        $deleted = 0;
        $failed = [];
        foreach (array_unique(array_map('intval', $cmids)) as $cmid) {
            if (!isset($sessions[$cmid])) {
                continue;
            }
            \core_php_time_limit::raise(300);
            try {
                // Asynchronous when the recycle bin is on, exactly like the course page; the class disappears at once.
                course_delete_module($cmid, true);
                $deleted++;
            } catch (\Throwable $e) {
                $failed[] = $sessions[$cmid]->name;
                debugging('Could not delete live class ' . $cmid . ': ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        rebuild_course_cache($courseid, true);

        return [$deleted, $failed];
    }

    /**
     * Creates a group's live classes: one copy of each original class, limited to the group and given its own times.
     *
     * Each copy is made the same way Moodle's "Duplicate" does it, so it keeps the original's settings and gets
     * its own room (meeting id and passwords) with no old logs or recordings. The copy is then renamed, shown to
     * students, hidden from everybody outside the group, and given its opening and closing times.
     *
     * The copies are made one at a time and cannot share one database transaction. If one fails, the copies already
     * made are deleted again, so a failed run leaves the course as it was.
     *
     * @param int $courseid
     * @param int $groupid The group to create the classes for.
     * @param int[] $templatecmids The course module ids of the classes to copy, in the order they should be created.
     * @param array $changes cmid of the original => ['opening' => int, 'closing' => int]; missing means no time.
     * @return int[] The course module ids of the new classes.
     * @throws \moodle_exception When the group already has live classes, or a copy cannot be made.
     */
    public static function create_group_classes(int $courseid, int $groupid, array $templatecmids, array $changes): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');

        if (!self::can_restrict_by_group()) {
            throw new \moodle_exception('errornoavailability', 'tool_fajrschedule');
        }
        $course = get_course($courseid);
        $groups = self::get_course_groups($courseid);
        if (!isset($groups[$groupid])) {
            throw new \moodle_exception('errornogroup', 'tool_fajrschedule');
        }
        $groupname = $groups[$groupid];

        $sessions = self::get_sessions($courseid);
        if (self::filter_sessions($sessions, 'g' . $groupid)) {
            throw new \moodle_exception('errorgrouphasclasses', 'tool_fajrschedule');
        }
        foreach ($templatecmids as $cmid) {
            if (!isset($sessions[$cmid])) {
                throw new \moodle_exception('errortemplategone', 'tool_fajrschedule', '', $cmid);
            }
        }

        $modinfo = get_fast_modinfo($course);
        $created = [];

        try {
            foreach ($templatecmids as $templatecmid) {
                // Each copy is a backup and a restore, which can take a few seconds. Give every copy its own time.
                \core_php_time_limit::raise(300);

                $original = $modinfo->get_cm($templatecmid);
                $new = duplicate_module($course, $original, (int) $original->section, false);
                if (!$new) {
                    throw new \moodle_exception('errorduplicate', 'tool_fajrschedule', '', $sessions[$templatecmid]->name);
                }
                $newcmid = (int) $new->id;
                $created[] = $newcmid;

                set_coursemodule_name($newcmid, self::copy_name($sessions[$templatecmid]->rawname, $groupname));

                // Limit to the group and hide from everyone else, keeping any other rule the original has.
                $DB->set_field('course_modules', 'availability',
                    self::with_group($original->availability, $groupid), ['id' => $newcmid]);

                // The original may be hidden (it is the model), but its copy must be shown to the group.
                if ($original->get_section_info()->visible) {
                    set_coursemodule_visible($newcmid, 1, 1, false);
                } else {
                    $DB->set_field('course_modules', 'visibleold', 1, ['id' => $newcmid]);
                }

                // Times, with the same follow-up as the activity's own edit form (calendar event).
                $record = $DB->get_record('bigbluebuttonbn', ['id' => $new->instance], '*', MUST_EXIST);
                $record->openingtime = (int) ($changes[$templatecmid]['opening'] ?? 0);
                $record->closingtime = (int) ($changes[$templatecmid]['closing'] ?? 0);
                $record->timemodified = time();
                $DB->update_record('bigbluebuttonbn', $record);
                $record->coursemodule = $newcmid;
                \mod_bigbluebuttonbn\local\helpers\mod_helper::process_post_save($record);
            }
        } catch (\Throwable $e) {
            foreach (array_reverse($created) as $cmid) {
                try {
                    course_delete_module($cmid);
                } catch (\Throwable $ignored) {
                    debugging('Could not remove the unfinished copy ' . $cmid . ': ' . $ignored->getMessage(), DEBUG_DEVELOPER);
                }
            }
            rebuild_course_cache($courseid, true);
            throw $e;
        }

        rebuild_course_cache($courseid, true);

        $modinfo = get_fast_modinfo($courseid);
        foreach ($created as $cmid) {
            $cm = $modinfo->get_cm($cmid);
            \core\event\course_module_updated::create_from_cm($cm, $cm->context)->trigger();
        }

        return $created;
    }
}
