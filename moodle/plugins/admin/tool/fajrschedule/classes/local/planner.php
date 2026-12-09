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
 * Plans opening and closing times for a course's live classes from a weekly pattern.
 *
 * @package    tool_fajrschedule
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_fajrschedule\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Plans opening and closing times for a course's live classes from a weekly pattern.
 *
 * This class does not call any Moodle function, so it can be tested on its own.
 *
 * @package    tool_fajrschedule
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class planner {

    /** @var string Only classes that have no opening time yet get a time. */
    const WHICH_UNSCHEDULED = 'unscheduled';

    /** @var string Every class gets a new time, replacing the old one. */
    const WHICH_ALL = 'all';

    /** @var int The farthest day (from the start date) searched for a free slot. */
    const MAX_DAYS = 1500;

    /**
     * Reads a list of dates, one per line, such as holidays.
     *
     * @param string $text Lines such as 2026-12-25.
     * @param \DateTimeZone $tz
     * @return array [string[] $dates (Y-m-d), string[] $invalid lines]
     */
    public static function parse_dates(string $text, \DateTimeZone $tz): array {
        $dates = [];
        $invalid = [];
        foreach (preg_split('/[\r\n,;]+/', $text) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $line, $tz);
            $errors = \DateTimeImmutable::getLastErrors();
            if (!$date || ($errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
                $invalid[] = $line;
                continue;
            }
            $dates[$date->format('Y-m-d')] = true;
        }
        return [array_keys($dates), $invalid];
    }

    /**
     * Gives each live class, in course order, the next date that falls on one of the chosen weekdays.
     *
     * @param \stdClass[] $sessions In course order. Each has cmid, opening and closing.
     * @param \DateTimeZone $tz The time zone the pattern is written in.
     * @param string $startdate The first date that can be used (Y-m-d).
     * @param int[] $weekdays The chosen weekdays, 0 (Sunday) to 6 (Saturday).
     * @param string $time The start time of every class (H:i).
     * @param int $minutes Length of every class.
     * @param int $grace Minutes after the end of the class during which the link stays open.
     * @param string $which One of the WHICH_ constants.
     * @param string[] $skipdates Dates with no class (Y-m-d).
     * @return array [array $changes, int $notplaced] $changes is cmid => ['opening' => int, 'closing' => int];
     *               $notplaced is how many classes found no free date.
     */
    public static function plan(array $sessions, \DateTimeZone $tz, string $startdate, array $weekdays, string $time,
            int $minutes, int $grace, string $which, array $skipdates = []): array {

        $queue = [];
        foreach ($sessions as $session) {
            if ($which === self::WHICH_ALL || empty($session->opening)) {
                $queue[] = $session;
            }
        }
        if (!$queue || !$weekdays) {
            return [[], 0];
        }

        $skip = array_flip($skipdates);
        $weekdays = array_map('intval', $weekdays);
        $changes = [];

        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $startdate, $tz);
        [$hour, $minute] = array_map('intval', explode(':', $time));

        for ($i = 0; $i < self::MAX_DAYS && $queue; $i++) {
            $candidate = $day->modify('+' . $i . ' day');
            if (!in_array((int) $candidate->format('w'), $weekdays, true) || isset($skip[$candidate->format('Y-m-d')])) {
                continue;
            }
            $session = array_shift($queue);
            $opening = $candidate->setTime($hour, $minute)->getTimestamp();
            $closing = $opening + ($minutes + $grace) * MINSECS;
            $changes[(int) $session->cmid] = ['opening' => $opening, 'closing' => $closing];
        }

        return [$changes, count($queue)];
    }

    /**
     * Gives one live class a new opening time and, if asked, moves every later class by the same number of days.
     *
     * The moved class keeps its length. The later classes move by whole days only: they keep their own time of
     * day, so postponing a class to tomorrow moves the rest to tomorrow without touching their hours. The days
     * are counted on the calendar of the time zone, so a clock change for summer time does not shift anything.
     * The new time may be in the past.
     *
     * @param \stdClass[] $sessions The classes of one set, in course order. Each has cmid, opening and closing.
     * @param int $cmid The class to move.
     * @param int $newopening Its new opening time.
     * @param bool $following Whether the classes after it move too.
     * @param \DateTimeZone $tz
     * @return array [array $changes, bool $nobasis] $changes is cmid => ['opening' => int, 'closing' => int|null], where null
     *               means unchanged. $nobasis is true when later classes were wanted but the class had no opening time
     *               to count the days from, so only the class itself was changed.
     */
    public static function move(array $sessions, int $cmid, int $newopening, bool $following, \DateTimeZone $tz): array {
        if (!isset($sessions[$cmid])) {
            return [[], false];
        }
        $target = $sessions[$cmid];
        $length = ($target->opening > 0 && $target->closing > $target->opening) ? $target->closing - $target->opening : 0;
        $changes = [
            $cmid => ['opening' => $newopening, 'closing' => $length ? $newopening + $length : 0],
        ];
        if (!$following) {
            return [$changes, false];
        }
        if ($target->opening <= 0) {
            return [$changes, true];
        }

        $old = (new \DateTimeImmutable('@' . $target->opening))->setTimezone($tz);
        $new = (new \DateTimeImmutable('@' . $newopening))->setTimezone($tz);
        // Whole calendar days between the two dates, counted in UTC so a clock change cannot shift the count.
        $utc = new \DateTimeZone('UTC');
        $days = (int) (new \DateTimeImmutable($old->format('Y-m-d'), $utc))
            ->diff(new \DateTimeImmutable($new->format('Y-m-d'), $utc))->format('%r%a');
        $shift = function (int $time) use ($tz, $days): int {
            return (new \DateTimeImmutable('@' . $time))->setTimezone($tz)->modify(sprintf('%+d days', $days))->getTimestamp();
        };

        $later = false;
        foreach ($sessions as $session) {
            if ((int) $session->cmid === $cmid) {
                $later = true;
                continue;
            }
            if ($later && $session->opening > 0) {
                $changes[(int) $session->cmid] = [
                    'opening' => $shift((int) $session->opening),
                    'closing' => $session->closing > 0 ? $shift((int) $session->closing) : null,
                ];
            }
        }
        return [$changes, false];
    }
}
