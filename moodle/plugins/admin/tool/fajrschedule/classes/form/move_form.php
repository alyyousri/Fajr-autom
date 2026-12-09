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
 * Form for moving one live class, and optionally the ones after it.
 *
 * @package    tool_fajrschedule
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_fajrschedule\form;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Form for giving one live class a new time, with or without the classes after it.
 *
 * Custom data: courseid; movescope (the set of classes being shown); classes (cmid => label, already safe to print inside an option).
 *
 * @package    tool_fajrschedule
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class move_form extends \moodleform {

    /** @var string Move only the chosen class. */
    const MODE_ONE = 'one';

    /** @var string Move the chosen class and every later class by the same amount. */
    const MODE_FOLLOWING = 'following';

    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;

        $mform->addElement('hidden', 'courseid', $this->_customdata['courseid']);
        $mform->setType('courseid', PARAM_INT);
        $mform->addElement('hidden', 'movescope', $this->_customdata['movescope']);
        $mform->setType('movescope', PARAM_ALPHANUM);
        $mform->addElement('hidden', 'mode', 'move');
        $mform->setType('mode', PARAM_ALPHA);

        $classes = ['' => get_string('choosedots')] + $this->_customdata['classes'];
        $mform->addElement('select', 'movecmid', get_string('moveclass', 'tool_fajrschedule'), $classes);
        $mform->setType('movecmid', PARAM_INT);
        $mform->addRule('movecmid', get_string('required'), 'required', null, 'client');

        $mform->addElement('date_time_selector', 'movenewopening', get_string('movenewopening', 'tool_fajrschedule'),
            ['step' => 1]);
        $mform->addHelpButton('movenewopening', 'movenewopening', 'tool_fajrschedule');

        $mform->addElement('select', 'movemode', get_string('movemode', 'tool_fajrschedule'), [
            self::MODE_ONE => get_string('movemode_one', 'tool_fajrschedule'),
            self::MODE_FOLLOWING => get_string('movemode_following', 'tool_fajrschedule'),
        ]);
        $mform->setDefault('movemode', self::MODE_ONE);
        $mform->addHelpButton('movemode', 'movemode', 'tool_fajrschedule');

        $this->add_action_buttons(false, get_string('previewchanges', 'tool_fajrschedule'));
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
        if (empty($data['movecmid']) || !array_key_exists((int) $data['movecmid'], $this->_customdata['classes'])) {
            $errors['movecmid'] = get_string('errormoveclass', 'tool_fajrschedule');
        }
        return $errors;
    }
}
