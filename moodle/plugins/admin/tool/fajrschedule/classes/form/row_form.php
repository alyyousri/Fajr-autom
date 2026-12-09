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
 * Form for changing the opening and closing time of one live class.
 *
 * @package    tool_fajrschedule
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_fajrschedule\form;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Edits the two times of one live class straight from the schedule table.
 *
 * Custom data: courseid, cmid, rowscope (the filter of the table, kept when the form is closed).
 *
 * @package    tool_fajrschedule
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class row_form extends \moodleform {

    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;

        $mform->addElement('hidden', 'courseid', $this->_customdata['courseid']);
        $mform->setType('courseid', PARAM_INT);
        $mform->addElement('hidden', 'tab', 'schedule');
        $mform->setType('tab', PARAM_ALPHA);
        $mform->addElement('hidden', 'edit', $this->_customdata['cmid']);
        $mform->setType('edit', PARAM_INT);
        $mform->addElement('hidden', 'rowscope', $this->_customdata['rowscope'] ?? 'all');
        $mform->setType('rowscope', PARAM_ALPHANUM);

        // Minutes are listed one by one, so a time such as 17:03 is not rounded when the form is saved.
        $mform->addElement('date_time_selector', 'opening', get_string('newopens', 'tool_fajrschedule'),
            ['optional' => true, 'step' => 1]);
        $mform->addElement('date_time_selector', 'closing', get_string('newcloses', 'tool_fajrschedule'),
            ['optional' => true, 'step' => 1]);

        $this->add_action_buttons(true, get_string('saverowtimes', 'tool_fajrschedule'));
    }

    /**
     * Checks the two times are in a sensible order: a closing time needs an opening time, and comes after it.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $opening = (int) ($data['opening'] ?? 0);
        $closing = (int) ($data['closing'] ?? 0);
        if ($closing > 0 && $opening <= 0) {
            $errors['closing'] = get_string('error_closingwithoutopening', 'tool_fajrschedule');
        } else if ($closing > 0 && $closing <= $opening) {
            $errors['closing'] = get_string('error_closingbeforeopening', 'tool_fajrschedule');
        }
        return $errors;
    }
}
