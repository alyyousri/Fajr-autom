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
 * Finds the live classes (BigBlueButton sessions) a person can still attend.
 *
 * @package    block_fajrnextclass
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_fajrnextclass\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Finds the live classes (BigBlueButton sessions) a person can still attend.
 *
 * Only sessions that the person can actually see are considered (access restrictions,
 * group restrictions and hidden activities are all honoured), so a student never sees
 * a session that belongs to another group.
 *
 * Teachers can open every group's session, so for them the list is narrowed to the groups they are
 * members of (plus sessions that are not restricted to a group). Adding a teacher to a group for a day,
 * to cover for a colleague, therefore puts that group's sessions in their card, and removing them takes
 * the sessions out again.
 *
 * @package    block_fajrnextclass
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class finder {

    /** @var string The session is happening now. */
    const STATE_LIVE = 'live';

    /** @var string The session starts within the join window. */
    const STATE_SOON = 'soon';

    /** @var string The session starts later. */
    const STATE_UPCOMING = 'upcoming';

    /**
     * Minutes before the start when the Join button becomes active.
     *
     * @return int
     */
    public static function join_window_minutes(): int {
        $value = get_config('block_fajrnextclass', 'joinminutesbefore');
        return ($value === false || $value === '' || (int) $value < 0) ? 15 : (int) $value;
    }

    /**
     * Assumed class length (minutes) for a session that has an opening time but no closing time.
     *
     * @return int
     */
    public static function default_minutes(): int {
        $value = (int) get_config('block_fajrnextclass', 'defaultminutes');
        return $value > 0 ? $value : 120;
    }

    /**
     * The most sessions listed for a person who only sees their own groups' sessions (a teacher with several groups a day).
     *
     * @return int
     */
    public static function teacher_max(): int {
        $value = (int) get_config('block_fajrnextclass', 'teachermaxclasses');
        return $value > 0 ? $value : 8;
    }

    /**
     * Finds the group a session is restricted to ("Restrict access" > Group), if any.
     *
     * Only a plain "all of the following" rule is looked at, which is what tool_fajrschedule writes
     * and what a teacher gets when adding one group restriction.
     *
     * @param string|null $availability The availability JSON of the course module.
     * @return int The group id, or 0 when the session is not restricted to one group.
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
     * Whether a session belongs in the list of someone who only sees their own groups' sessions.
     *
     * @param int $groupid The group the session is restricted to, or 0 when it is not restricted.
     * @param bool $visible Whether the activity is shown to students (the eye is open).
     * @param int[]|null $mygroups The groups the person is a member of, or null when their list is not narrowed.
     * @return bool
     */
    public static function allowed_for_groups(int $groupid, bool $visible, ?array $mygroups): bool {
        if ($mygroups === null) {
            return true;
        }
        // A session hidden from students (such as a model class) cannot be attended by anyone.
        if (!$visible) {
            return false;
        }
        return $groupid === 0 || in_array($groupid, $mygroups, true);
    }

    /**
     * The groups a person's list is narrowed to in a course.
     *
     * Someone who can open every group's sessions (a teacher or manager) sees only the groups they belong to.
     * Everyone else is already limited by Moodle itself, so their list is not narrowed here.
     *
     * @param \stdClass $course
     * @param int $userid
     * @return int[]|null The group ids (possibly none), or null when the list is not narrowed.
     */
    protected static function groups_to_limit_to(\stdClass $course, int $userid): ?array {
        if (!has_capability('moodle/site:accessallgroups', \context_course::instance($course->id), $userid)) {
            return null;
        }
        $groups = groups_get_user_groups($course->id, $userid)[0] ?? [];
        return array_map('intval', array_values($groups));
    }

    /**
     * Returns the person's coming and current sessions, soonest first.
     *
     * Sessions that are on now come first, then upcoming ones in time order.
     * Sessions without an opening time are not scheduled, so they are skipped.
     *
     * @param int $userid
     * @param int|null $courseid Limit to one course, or null for all of the person's courses.
     * @param int $limit Maximum number of sessions returned (a teacher whose list is narrowed to their groups gets
     *                   the larger "teachermaxclasses" setting when it is higher, since several groups can meet in a day).
     * @param int|null $now Current time (for tests).
     * @return \stdClass[]
     */
    public static function find(int $userid, ?int $courseid = null, int $limit = 3, ?int $now = null): array {
        global $DB;

        $now = $now ?? time();

        if ($courseid) {
            $courses = [get_course($courseid)];
        } else {
            $courses = enrol_get_users_courses($userid, true, 'id, fullname, shortname, visible');
        }
        if (!$courses) {
            return [];
        }

        // Visible BigBlueButton activities, per course.
        $cms = [];
        $narrowed = false;
        foreach ($courses as $course) {
            $modinfo = get_fast_modinfo($course, $userid);
            $mygroups = self::groups_to_limit_to($course, $userid);
            $narrowed = $narrowed || $mygroups !== null;
            foreach ($modinfo->get_instances_of('bigbluebuttonbn') as $cm) {
                if (!$cm->uservisible || $cm->deletioninprogress) {
                    continue;
                }
                if (!self::allowed_for_groups(self::group_of_availability($cm->availability), (bool) $cm->visible, $mygroups)) {
                    continue;
                }
                $cms[$cm->instance] = [$course, $cm];
            }
        }
        if (!$cms) {
            return [];
        }

        $records = $DB->get_records_list('bigbluebuttonbn', 'id', array_keys($cms), '', 'id, type, openingtime, closingtime');
        $window = self::join_window_minutes() * MINSECS;
        $assumed = self::default_minutes() * MINSECS;

        $sessions = [];
        foreach ($records as $record) {
            // Recording-only activities have no live room.
            if ((int) $record->type === \mod_bigbluebuttonbn\instance::TYPE_RECORDING_ONLY) {
                continue;
            }
            $opening = (int) $record->openingtime;
            $closing = (int) $record->closingtime;
            if ($opening <= 0) {
                continue;
            }
            $end = $closing > 0 ? $closing : $opening + $assumed;
            if ($end <= $now) {
                continue;
            }

            [$course, $cm] = $cms[$record->id];

            $session = new \stdClass();
            $session->cmid = (int) $cm->id;
            $session->courseid = (int) $course->id;
            $session->coursename = format_string($course->fullname, true, [
                'context' => \context_course::instance($course->id),
                'escape' => false, // The template escapes it.
            ]);
            $session->name = $cm->get_formatted_name(['escape' => false]);
            $session->url = $cm->url;
            $session->opening = $opening;
            $session->closing = $closing;
            $session->joinopens = $opening - $window;
            if ($opening <= $now) {
                $session->state = self::STATE_LIVE;
            } else if ($session->joinopens <= $now) {
                $session->state = self::STATE_SOON;
            } else {
                $session->state = self::STATE_UPCOMING;
            }
            $sessions[] = $session;
        }

        // Live first, then by opening time.
        usort($sessions, function ($a, $b) {
            $alive = $a->state === self::STATE_LIVE ? 0 : 1;
            $blive = $b->state === self::STATE_LIVE ? 0 : 1;
            return [$alive, $a->opening, $a->cmid] <=> [$blive, $b->opening, $b->cmid];
        });

        if ($narrowed) {
            $limit = max($limit, self::teacher_max());
        }
        return array_slice($sessions, 0, max(1, $limit));
    }
}
