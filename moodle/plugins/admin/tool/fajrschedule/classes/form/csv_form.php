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
 * Form for uploading a filled-in schedule file.
 *
 * @package    tool_fajrschedule
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_fajrschedule\form;

use tool_fajrschedule\local\parser;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Form for uploading a filled-in schedule file.
 *
 * @package    tool_fajrschedule
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class csv_form extends \moodleform {

    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;

        $mform->addElement('hidden', 'courseid', $this->_customdata['courseid']);
        $mform->setType('courseid', PARAM_INT);
        $mform->addElement('hidden', 'mode', 'csv');
        $mform->setType('mode', PARAM_ALPHA);

        $mform->addElement('filepicker', 'csvfile', get_string('csvfile', 'tool_fajrschedule'), null,
            ['accepted_types' => ['.csv', '.txt']]);
        $mform->addRule('csvfile', null, 'required');

        $mform->addElement('select', 'dateformat', get_string('dateformat', 'tool_fajrschedule'), [
            parser::FORMAT_ISO => get_string('dateformat_iso', 'tool_fajrschedule'),
            parser::FORMAT_DMY => get_string('dateformat_dmy', 'tool_fajrschedule'),
            parser::FORMAT_MDY => get_string('dateformat_mdy', 'tool_fajrschedule'),
        ]);
        $mform->setDefault('dateformat', parser::FORMAT_ISO);
        $mform->addHelpButton('dateformat', 'dateformat', 'tool_fajrschedule');

        $this->add_action_buttons(false, get_string('previewchanges', 'tool_fajrschedule'));
    }
}
