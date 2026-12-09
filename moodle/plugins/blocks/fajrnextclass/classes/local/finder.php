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
     * Returns the person's coming and current sessions, soonest first.
     *
     * Sessions that are on now come first, then upcoming ones in time order.
     * Sessions without an opening time are not scheduled, so they are skipped.
     *
     * @param int $userid
     * @param int|null $courseid Limit to one course, or null for all of the person's courses.
     * @param int $limit Maximum number of sessions returned.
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
        foreach ($courses as $course) {
            $modinfo = get_fast_modinfo($course, $userid);
            foreach ($modinfo->get_instances_of('bigbluebuttonbn') as $cm) {
                if (!$cm->uservisible || $cm->deletioninprogress) {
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

        return array_slice($sessions, 0, max(1, $limit));
    }
}
