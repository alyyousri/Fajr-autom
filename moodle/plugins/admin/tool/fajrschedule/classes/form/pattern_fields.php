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
 * The weekly-pattern fields shared by the "set times" form and the "create classes for a group" form.
 *
 * @package    tool_fajrschedule
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_fajrschedule\form;

use tool_fajrschedule\local\planner;

defined('MOODLE_INTERNAL') || die();

/**
 * Adds, validates and reads the weekly-pattern fields: days, first date, start time, length, grace and skipped dates.
 *
 * A prefix is put in front of every element name, so two forms on the same page do not share element ids.
 *
 * @package    tool_fajrschedule
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class pattern_fields {

    /** @var string[] Calendar language strings for the days, Sunday first. */
    const DAYS = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

    /**
     * Adds the pattern fields to a form.
     *
     * @param \MoodleQuickForm $mform
     * @param string $prefix Put in front of every element name.
     * @return string[] The names of all the elements added (for disabledIf).
     */
    public static function add(\MoodleQuickForm $mform, string $prefix = ''): array {
        $mform->addElement('date_selector', $prefix . 'startdate', get_string('startdate', 'tool_fajrschedule'));

        $days = [];
        foreach (self::DAYS as $index => $day) {
            $days[] = $mform->createElement('advcheckbox', $prefix . 'day' . $index, '', get_string($day, 'calendar'),
                null, [0, 1]);
        }
        $mform->addGroup($days, $prefix . 'weekdays', get_string('weekdays', 'tool_fajrschedule'), ' &nbsp; ', false);

        $mform->addElement('text', $prefix . 'starttime', get_string('starttime', 'tool_fajrschedule'), ['size' => 6]);
        $mform->setType($prefix . 'starttime', PARAM_RAW_TRIMMED);
        $mform->setDefault($prefix . 'starttime', '19:00');
        $mform->addHelpButton($prefix . 'starttime', 'starttime', 'tool_fajrschedule');

        $mform->addElement('text', $prefix . 'minutes', get_string('minutes', 'tool_fajrschedule'), ['size' => 4]);
        $mform->setType($prefix . 'minutes', PARAM_INT);
        $mform->setDefault($prefix . 'minutes', 90);

        $mform->addElement('text', $prefix . 'grace', get_string('grace', 'tool_fajrschedule'), ['size' => 4]);
        $mform->setType($prefix . 'grace', PARAM_INT);
        $mform->setDefault($prefix . 'grace', 15);
        $mform->addHelpButton($prefix . 'grace', 'grace', 'tool_fajrschedule');

        $mform->addElement('textarea', $prefix . 'skipdates', get_string('skipdates', 'tool_fajrschedule'),
            ['rows' => 4, 'cols' => 24]);
        $mform->setType($prefix . 'skipdates', PARAM_RAW);
        $mform->addHelpButton($prefix . 'skipdates', 'skipdates', 'tool_fajrschedule');

        return array_map(function (string $name) use ($prefix): string {
            return $prefix . $name;
        }, ['startdate', 'weekdays', 'starttime', 'minutes', 'grace', 'skipdates']);
    }

    /**
     * Checks the pattern fields.
     *
     * @param array $data The submitted form data.
     * @param string $prefix
     * @return array Errors keyed by element name.
     */
    public static function validate(array $data, string $prefix = ''): array {
        $errors = [];

        $anyday = false;
        for ($i = 0; $i < 7; $i++) {
            $anyday = $anyday || !empty($data[$prefix . 'day' . $i]);
        }
        if (!$anyday) {
            $errors[$prefix . 'weekdays'] = get_string('errornoday', 'tool_fajrschedule');
        }
        if (!preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', trim($data[$prefix . 'starttime'] ?? ''))) {
            $errors[$prefix . 'starttime'] = get_string('errortime', 'tool_fajrschedule');
        }
        $minutes = (int) ($data[$prefix . 'minutes'] ?? 0);
        if ($minutes < 5 || $minutes > 600) {
            $errors[$prefix . 'minutes'] = get_string('errorminutes', 'tool_fajrschedule');
        }
        $grace = (int) ($data[$prefix . 'grace'] ?? -1);
        if ($grace < 0 || $grace > 240) {
            $errors[$prefix . 'grace'] = get_string('errorgrace', 'tool_fajrschedule');
        }
        [, $invalid] = planner::parse_dates((string) ($data[$prefix . 'skipdates'] ?? ''), \core_date::get_user_timezone_object());
        if ($invalid) {
            $errors[$prefix . 'skipdates'] = get_string('errorskipdates', 'tool_fajrschedule', implode(', ', $invalid));
        }

        return $errors;
    }

    /**
     * Reads the submitted pattern into the values {@see planner::plan()} needs.
     *
     * @param \stdClass $data From get_data().
     * @param \DateTimeZone $tz
     * @param string $prefix
     * @return array [int[] $weekdays, string $startdate (Y-m-d), string $time (H:i), int $minutes, int $grace, string[] $skipdates]
     */
    public static function read(\stdClass $data, \DateTimeZone $tz, string $prefix = ''): array {
        $weekdays = [];
        for ($i = 0; $i < 7; $i++) {
            if (!empty($data->{$prefix . 'day' . $i})) {
                $weekdays[] = $i;
            }
        }
        $startdate = (new \DateTimeImmutable('@' . (int) $data->{$prefix . 'startdate'}))->setTimezone($tz)->format('Y-m-d');
        [$hour, $minute] = array_map('intval', explode(':', trim($data->{$prefix . 'starttime'})));
        [$skipdates] = planner::parse_dates((string) $data->{$prefix . 'skipdates'}, $tz);

        return [
            $weekdays,
            $startdate,
            sprintf('%02d:%02d', $hour, $minute),
            (int) $data->{$prefix . 'minutes'},
            (int) $data->{$prefix . 'grace'},
            $skipdates,
        ];
    }
}
