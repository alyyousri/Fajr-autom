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
 * The "next live class" card.
 *
 * @package    block_fajrnextclass
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_fajrnextclass\output;

use block_fajrnextclass\local\finder;
use renderable;
use renderer_base;
use templatable;

defined('MOODLE_INTERNAL') || die();

/**
 * The "next live class" card: the soonest session in the foreground and the next ones beside it.
 *
 * @package    block_fajrnextclass
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hero implements renderable, templatable {

    /** @var \stdClass[] Sessions from {@see finder::find()}, the first is the featured one. */
    protected $sessions;

    /** @var bool Whether to name the course next to each session. */
    protected $showcourse;

    /**
     * Constructor.
     *
     * @param \stdClass[] $sessions
     * @param bool $showcourse
     */
    public function __construct(array $sessions, bool $showcourse) {
        $this->sessions = array_values($sessions);
        $this->showcourse = $showcourse;
    }

    /**
     * Builds the card for a person, or returns null when they have nothing coming up.
     *
     * @param int $userid
     * @param int|null $courseid One course, or null for all of the person's courses.
     * @return self|null
     */
    public static function for_user(int $userid, ?int $courseid = null): ?self {
        $sessions = finder::find($userid, $courseid, 3);
        if (!$sessions) {
            return null;
        }
        return new self($sessions, $courseid === null);
    }

    /**
     * Formats a short date such as "Sunday, 30 November 2026".
     *
     * @param int $time
     * @return string
     */
    protected static function format_date(int $time): string {
        return userdate($time, get_string('strftimedaydate', 'langconfig'));
    }

    /**
     * Formats a time of day.
     *
     * @param int $time
     * @return string
     */
    protected static function format_time(int $time): string {
        return userdate($time, get_string('strftimetime', 'langconfig'));
    }

    /**
     * Exports the data for the mustache template.
     *
     * @param renderer_base $output
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $now = time();
        $main = $this->sessions[0];

        $islive = $main->state === finder::STATE_LIVE;
        $joinable = $main->state !== finder::STATE_UPCOMING;

        if ($islive) {
            $kicker = get_string('kickerlive', 'block_fajrnextclass');
        } else if ($main->state === finder::STATE_SOON) {
            $kicker = get_string('kickersoon', 'block_fajrnextclass');
        } else {
            $kicker = get_string('kickernext', 'block_fajrnextclass');
        }

        $timetext = self::format_time($main->opening);
        if ($main->closing > $main->opening) {
            $timetext .= ' - ' . self::format_time($main->closing);
        }

        $startsin = '';
        if (!$islive && $main->opening > $now) {
            $startsin = get_string('startsin', 'block_fajrnextclass', format_time($main->opening - $now));
        }

        $then = [];
        foreach (array_slice($this->sessions, 1) as $session) {
            $then[] = [
                'name' => $session->name,
                'coursename' => $this->showcourse ? $session->coursename : '',
                'when' => self::format_date($session->opening) . ', ' . self::format_time($session->opening),
                'url' => $session->url ? $session->url->out(false) : '',
            ];
        }

        $calendarurl = new \moodle_url('/calendar/view.php', ['view' => 'day', 'time' => $main->opening]);
        $courseurl = new \moodle_url('/course/view.php', ['id' => $main->courseid]);

        return [
            'kicker' => $kicker,
            'islive' => $islive,
            'title' => $main->name,
            'coursename' => $this->showcourse ? $main->coursename : '',
            'courseurl' => $courseurl->out(false),
            'datetext' => self::format_date($main->opening),
            'timetext' => $timetext,
            'startsin' => $startsin,
            'joinurl' => $main->url ? $main->url->out(false) : '',
            'joinenabled' => $joinable && $main->url,
            'joinopens' => (int) $main->joinopens,
            'servernow' => $now,
            'calendarurl' => $calendarurl->out(false),
            'timezone' => \core_date::get_localised_timezone(\core_date::get_user_timezone()),
            'hasthen' => !empty($then),
            'then' => $then,
        ];
    }
}
