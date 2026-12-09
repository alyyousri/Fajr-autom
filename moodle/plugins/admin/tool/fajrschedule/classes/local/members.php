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
 * Puts students into groups: an existing group, a new group for each student, or one new group for all of them.
 *
 * @package    tool_fajrschedule
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_fajrschedule\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Finds the students of a course that are in no group, plans where they go, and does it.
 *
 * {@see self::plan()} does not call any Moodle function except the string helpers, so it can be tested on its own.
 *
 * @package    tool_fajrschedule
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class members {

    /** @var string Add the students to a group that already exists. */
    const MODE_EXISTING = 'existing';

    /** @var string Create a new group for every student, named after the student. */
    const MODE_EACH = 'each';

    /** @var string Create one new group and put all the students in it. */
    const MODE_ONE = 'one';

    /** @var int The longest group name Moodle stores. */
    const MAX_NAME = 254;

    /**
     * Lists the students of a course who are in no group of the course.
     *
     * Students are the people with a student role in the course who are enrolled and not suspended.
     *
     * @param int $courseid
     * @param int $limit The most students to return.
     * @return array [\stdClass[] $students keyed by id (with id, email and the name fields), int $total]
     */
    public static function get_ungrouped_students(int $courseid, int $limit = 300): array {
        global $DB;

        $context = \context_course::instance($courseid);
        [$enrolledsql, $params] = get_enrolled_sql($context, '', 0, true);
        $names = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $from = "FROM {user} u
                WHERE u.id IN ($enrolledsql)
                  AND u.deleted = 0
                  AND EXISTS (SELECT 1
                                FROM {role_assignments} ra
                                JOIN {role} r ON r.id = ra.roleid
                               WHERE ra.userid = u.id AND ra.contextid = :fsctx AND r.archetype = :fsarch)
                  AND NOT EXISTS (SELECT 1
                                    FROM {groups_members} gm
                                    JOIN {groups} g ON g.id = gm.groupid
                                   WHERE gm.userid = u.id AND g.courseid = :fscourse)";
        $params += ['fsctx' => $context->id, 'fsarch' => 'student', 'fscourse' => $courseid];

        $total = $DB->count_records_sql("SELECT COUNT(1) $from", $params);
        $students = $DB->get_records_sql("SELECT u.id, u.email, $names $from ORDER BY u.lastname, u.firstname, u.id",
            $params, 0, $limit);
        return [$students, (int) $total];
    }

    /**
     * Decides which group every student goes to.
     *
     * @param string[] $students Student id => the name to give a group made for the student (plain text).
     * @param string $mode One of the MODE_ constants.
     * @param int $groupid The group to use in MODE_EXISTING.
     * @param string $newname The name of the new group in MODE_ONE.
     * @param string[] $groups The groups the course has now: group id => name.
     * @return array [array $rows, string $error] Each row has userid, groupname, groupid (0 for a group still to be made)
     *               and isnew. $error is empty, or one of: nostudents, badmode, nogroup, noname, nameexists.
     */
    public static function plan(array $students, string $mode, int $groupid, string $newname, array $groups): array {
        if (!$students) {
            return [[], 'nostudents'];
        }

        $taken = [];
        foreach ($groups as $name) {
            $taken[\core_text::strtolower(trim($name))] = true;
        }
        $rows = [];

        if ($mode === self::MODE_EXISTING) {
            if (!isset($groups[$groupid])) {
                return [[], 'nogroup'];
            }
            foreach ($students as $userid => $name) {
                $rows[] = (object) ['userid' => (int) $userid, 'groupname' => $groups[$groupid], 'groupid' => $groupid, 'isnew' => false];
            }
            return [$rows, ''];
        }

        if ($mode === self::MODE_ONE) {
            $name = \core_text::substr(trim($newname), 0, self::MAX_NAME);
            if ($name === '') {
                return [[], 'noname'];
            }
            if (isset($taken[\core_text::strtolower($name)])) {
                return [[], 'nameexists'];
            }
            foreach ($students as $userid => $unused) {
                $rows[] = (object) ['userid' => (int) $userid, 'groupname' => $name, 'groupid' => 0, 'isnew' => true];
            }
            return [$rows, ''];
        }

        if ($mode === self::MODE_EACH) {
            foreach ($students as $userid => $studentname) {
                $base = trim($studentname) === '' ? (string) $userid : trim($studentname);
                $name = \core_text::substr($base, 0, self::MAX_NAME);
                for ($i = 2; isset($taken[\core_text::strtolower($name)]); $i++) {
                    $suffix = ' (' . $i . ')';
                    $name = \core_text::substr($base, 0, self::MAX_NAME - \core_text::strlen($suffix)) . $suffix;
                }
                $taken[\core_text::strtolower($name)] = true;
                $rows[] = (object) ['userid' => (int) $userid, 'groupname' => $name, 'groupid' => 0, 'isnew' => true];
            }
            return [$rows, ''];
        }

        return [[], 'badmode'];
    }

    /**
     * The names to give groups made for students.
     *
     * @param \stdClass[] $users User records with the name fields.
     * @return string[] User id => full name as plain text.
     */
    public static function student_names(array $users): array {
        $names = [];
        foreach ($users as $user) {
            $names[(int) $user->id] = clean_param(fullname($user), PARAM_TEXT);
        }
        return $names;
    }

    /**
     * Puts the chosen students into groups, creating the new groups first. All or nothing.
     *
     * Everything is checked again when this runs, so a preview that has become out of date cannot do harm.
     *
     * @param int $courseid
     * @param int[] $userids The students chosen.
     * @param string $mode One of the MODE_ constants.
     * @param int $groupid The group to use in MODE_EXISTING.
     * @param string $newname The name of the new group in MODE_ONE.
     * @param bool $hidden Whether new groups are hidden from students who are not in them.
     * @return array [int[] $groupids the new groups, int $added the students put into groups]
     * @throws \moodle_exception When the plan is not valid; nothing is saved in that case.
     */
    public static function apply(int $courseid, array $userids, string $mode, int $groupid, string $newname, bool $hidden): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/group/lib.php');

        $context = \context_course::instance($courseid);
        $users = $DB->get_records_list('user', 'id', $userids, '', 'id, ' .
            implode(', ', \core_user\fields::get_name_fields()));
        $students = [];
        foreach (self::student_names($users) as $id => $name) {
            if (!is_enrolled($context, $id, '', true)) {
                throw new \moodle_exception('errornotenrolled', 'tool_fajrschedule', '', $name);
            }
            $students[$id] = $name;
        }

        [$rows, $error] = self::plan($students, $mode, $groupid, $newname, scheduler::get_course_groups($courseid));
        if ($error !== '') {
            throw new \moodle_exception('errormembers_' . $error, 'tool_fajrschedule');
        }

        $created = [];
        $added = 0;
        $transaction = $DB->start_delegated_transaction();
        try {
            foreach ($rows as $row) {
                $target = $row->groupid;
                if ($row->isnew) {
                    if (!isset($created[$row->groupname])) {
                        $created[$row->groupname] = groups_create_group((object) [
                            'courseid' => $courseid,
                            'name' => $row->groupname,
                            'visibility' => $hidden ? GROUPS_VISIBILITY_MEMBERS : GROUPS_VISIBILITY_ALL,
                        ]);
                    }
                    $target = $created[$row->groupname];
                }
                if (!groups_add_member($target, $row->userid)) {
                    throw new \moodle_exception('errornotenrolled', 'tool_fajrschedule', '', $students[$row->userid] ?? $row->userid);
                }
                $added++;
            }
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }
        $transaction->allow_commit();

        return [array_values($created), $added];
    }
}
