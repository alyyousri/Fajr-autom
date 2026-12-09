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
 * Next live class block: shows the person's next (or current) live class in a card of its own.
 *
 * @package    block_fajrnextclass
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Next live class block.
 *
 * @package    block_fajrnextclass
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class block_fajrnextclass extends block_base {

    /**
     * Initialise the block.
     */
    public function init() {
        $this->title = get_string('pluginname', 'block_fajrnextclass');
    }

    /**
     * Where the block can be added: the dashboard and course pages.
     *
     * @return array
     */
    public function applicable_formats() {
        return ['my' => true, 'course-view' => true, 'site' => false];
    }

    /**
     * The block has site-wide settings.
     *
     * @return bool
     */
    public function has_config() {
        return true;
    }

    /**
     * The card has its own heading, so the block title is not shown.
     *
     * @return bool
     */
    public function hide_header() {
        return true;
    }

    /**
     * One card per page is enough.
     *
     * @return bool
     */
    public function instance_allow_multiple() {
        return false;
    }

    /**
     * Returns the block content.
     *
     * @return stdClass
     */
    public function get_content() {
        global $USER;

        if ($this->content !== null) {
            return $this->content;
        }

        $this->content = new stdClass();
        $this->content->text = '';
        $this->content->footer = '';

        if (!isloggedin() || isguestuser()) {
            return $this->content;
        }

        // On a course page show that course only; on the dashboard show all of the person's courses.
        $courseid = null;
        if (!empty($this->page->course->id) && (int) $this->page->course->id !== SITEID) {
            $courseid = (int) $this->page->course->id;
        }

        $hero = \block_fajrnextclass\output\hero::for_user((int) $USER->id, $courseid);
        if ($hero) {
            $renderer = $this->page->get_renderer('core');
            $this->content->text = $renderer->render_from_template(
                'block_fajrnextclass/hero',
                $hero->export_for_template($renderer)
            );
        }

        return $this->content;
    }
}
