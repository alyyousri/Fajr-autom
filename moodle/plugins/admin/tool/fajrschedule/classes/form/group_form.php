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
 * Form for creating the live classes of one group.
 *
 * @package    tool_fajrschedule
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_fajrschedule\form;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Form for creating the live classes of one group: the group, the live classes to copy, and an optional weekly pattern.
 *
 * Custom data: courseid; groups (group id => name, already safe to print inside an option);
 * sources (value => label for the "copy from" list, already safe to print); defaultgroup (optional group id to select).
 *
 * @package    tool_fajrschedule
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class group_form extends \moodleform {

    /** @var string Prefix of the pattern elements, so their ids differ from the ones in the other form. */
    const PREFIX = 'g';

    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;

        $mform->addElement('hidden', 'courseid', $this->_customdata['courseid']);
        $mform->setType('courseid', PARAM_INT);
        $mform->addElement('hidden', 'mode', 'group');
        $mform->setType('mode', PARAM_ALPHA);

        $groups = ['' => get_string('choosedots')] + $this->_customdata['groups'];
        $mform->addElement('select', 'groupid', get_string('forgroup', 'tool_fajrschedule'), $groups);
        $mform->setType('groupid', PARAM_INT);
        $mform->addRule('groupid', get_string('required'), 'required', null, 'client');
        $default = (int) ($this->_customdata['defaultgroup'] ?? 0);
        if ($default && array_key_exists($default, $this->_customdata['groups'])) {
            $mform->setDefault('groupid', $default);
        }
        $mform->addHelpButton('groupid', 'forgroup', 'tool_fajrschedule');

        $mform->addElement('select', 'source', get_string('copyfrom', 'tool_fajrschedule'), $this->_customdata['sources']);
        $mform->setType('source', PARAM_ALPHANUM);
        $mform->addHelpButton('source', 'copyfrom', 'tool_fajrschedule');

        $mform->addElement('advcheckbox', 'setschedule', get_string('setschedule', 'tool_fajrschedule'),
            get_string('setschedule_desc', 'tool_fajrschedule'));
        $mform->setDefault('setschedule', 1);

        $names = pattern_fields::add($mform, self::PREFIX);
        foreach ($names as $name) {
            $mform->disabledIf($name, 'setschedule', 'notchecked');
        }

        $this->add_action_buttons(false, get_string('previewcreate', 'tool_fajrschedule'));
    }

    /**
     * Validates the form.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);

        if (empty($data['groupid']) || !array_key_exists((int) $data['groupid'], $this->_customdata['groups'])) {
            $errors['groupid'] = get_string('required');
        }
        if (!array_key_exists($data['source'] ?? '', $this->_customdata['sources'])) {
            $errors['source'] = get_string('required');
        }
        if (!empty($data['setschedule'])) {
            $errors += pattern_fields::validate($data, self::PREFIX);
        }

        return $errors;
    }
}
