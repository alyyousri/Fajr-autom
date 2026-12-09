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
 * Form for changing the times of existing live classes from a weekly pattern.
 *
 * @package    tool_fajrschedule
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_fajrschedule\form;

use tool_fajrschedule\local\planner;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Form for creating a schedule from a weekly pattern: which days, what time, how long.
 *
 * Custom data: courseid, and scopes (value => label) which is the list of choices for "which live classes"
 * and is left empty when the course has no group-specific live classes.
 *
 * @package    tool_fajrschedule
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class pattern_form extends \moodleform {

    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;

        $mform->addElement('hidden', 'courseid', $this->_customdata['courseid']);
        $mform->setType('courseid', PARAM_INT);
        $mform->addElement('hidden', 'mode', 'pattern');
        $mform->setType('mode', PARAM_ALPHA);

        $scopes = $this->_customdata['scopes'] ?? [];
        if (count($scopes) > 1) {
            $mform->addElement('select', 'scope', get_string('scope', 'tool_fajrschedule'), $scopes);
            $mform->addHelpButton('scope', 'scope', 'tool_fajrschedule');
        }

        $mform->addElement('select', 'which', get_string('which', 'tool_fajrschedule'), [
            planner::WHICH_UNSCHEDULED => get_string('which_unscheduled', 'tool_fajrschedule'),
            planner::WHICH_ALL => get_string('which_all', 'tool_fajrschedule'),
        ]);
        $mform->setDefault('which', planner::WHICH_UNSCHEDULED);

        pattern_fields::add($mform);

        $this->add_action_buttons(false, get_string('previewchanges', 'tool_fajrschedule'));
    }

    /**
     * Validates the pattern.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        return parent::validation($data, $files) + pattern_fields::validate($data);
    }
}
