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
 * Core renderer for the Fajr theme.
 *
 * @package    theme_fajr
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace theme_fajr\output;

defined('MOODLE_INTERNAL') || die();

/**
 * Renderer overrides for the Fajr theme.
 *
 * @package    theme_fajr
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class core_renderer extends \theme_boost\output\core_renderer {

    /** @var int How long (seconds) the "is this person staff" answer is remembered in the session. */
    const STAFF_CACHE_TTL = 600;

    /**
     * Adds the class "fajr-staff" to the body for administrators and for anyone who can edit
     * course content (teachers, managers). The theme uses it to keep the navigation menus visible
     * for staff even when a site-wide rule (Site administration > Appearance > Additional HTML)
     * hides the menus for everyone.
     *
     * @param array $additionalclasses
     * @return string
     */
    public function body_css_classes(array $additionalclasses = []) {
        if ($this->is_staff_member()) {
            $additionalclasses[] = 'fajr-staff';
        }
        return parent::body_css_classes($additionalclasses);
    }

    /**
     * Whether the current person is an administrator or can edit content in at least one course.
     *
     * The answer for teachers is remembered in the session for a few minutes, so that the course
     * lookup does not run on every page.
     *
     * @return bool
     */
    protected function is_staff_member(): bool {
        global $USER, $SESSION;

        if (!isloggedin() || isguestuser()) {
            return false;
        }
        if (is_siteadmin()) {
            return true;
        }

        $cached = $SESSION->theme_fajr_staff ?? null;
        if (is_array($cached) && isset($cached['value'], $cached['time']) &&
                (int) $cached['time'] > time() - self::STAFF_CACHE_TTL) {
            return (bool) $cached['value'];
        }

        $courses = get_user_capability_course('moodle/course:manageactivities', $USER->id, false, '', '', 1);
        $value = !empty($courses);
        $SESSION->theme_fajr_staff = ['value' => $value, 'time' => time()];
        return $value;
    }

    /**
     * The compact logo in the top bar. When the administrator has not uploaded one
     * (Site administration > Appearance > Logos), the Fajr logo that ships with the theme is used.
     *
     * @param int $maxwidth
     * @param int $maxheight
     * @return \moodle_url|false
     */
    public function get_compact_logo_url($maxwidth = 300, $maxheight = 300) {
        $url = parent::get_compact_logo_url($maxwidth, $maxheight);
        if (empty($url)) {
            return $this->image_url('fajr-color', 'theme_fajr');
        }
        return $url;
    }

    /**
     * Adds the "next live class" card at the top of the dashboard and of the course page,
     * when the "Next live class" block plugin is installed.
     *
     * If the administrator has placed the block on the page itself, nothing is added here,
     * so the card never appears twice.
     *
     * @param bool $onlyifnotcalledbefore
     * @return string
     */
    public function course_content_header($onlyifnotcalledbefore = false) {
        global $USER;

        $output = parent::course_content_header($onlyifnotcalledbefore);

        if (!isloggedin() || isguestuser() || !class_exists('\block_fajrnextclass\output\hero')) {
            return $output;
        }
        if ($this->page->user_is_editing() || $this->page->blocks->is_block_present('fajrnextclass')) {
            return $output;
        }

        $courseid = null;
        if ($this->page->pagelayout === 'mydashboard' && $this->page->pagetype === 'my-index') {
            $courseid = null; // All of the person's courses.
        } else if ($this->page->pagelayout === 'course' && strpos($this->page->pagetype, 'course-view-') === 0) {
            $courseid = (int) $this->page->course->id;
        } else {
            return $output;
        }

        $hero = \block_fajrnextclass\output\hero::for_user((int) $USER->id, $courseid);
        if ($hero) {
            $output .= $this->render_from_template('block_fajrnextclass/hero', $hero->export_for_template($this));
        }
        return $output;
    }
}
