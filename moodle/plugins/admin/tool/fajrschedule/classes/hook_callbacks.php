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
 * Live class schedule tool - hook callbacks.
 *
 * @package    tool_fajrschedule
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_fajrschedule;

use core\hook\navigation\primary_extend;

defined('MOODLE_INTERNAL') || die();

/**
 * Hook callbacks for the live class schedule tool.
 *
 * @package    tool_fajrschedule
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hook_callbacks {

    /**
     * Adds "Class schedule" to the main menu (the top bar, and the menu of narrow screens)
     * for people who may use the tool, so it is one click away instead of buried in Site administration.
     *
     * @param primary_extend $hook
     */
    public static function primary_extend(primary_extend $hook): void {
        if (!isloggedin() || isguestuser()) {
            return;
        }
        if (!has_capability('tool/fajrschedule:manage', \context_system::instance())) {
            return;
        }
        $hook->get_primaryview()->add(
            get_string('navtitle', 'tool_fajrschedule'),
            new \moodle_url('/admin/tool/fajrschedule/index.php'),
            \navigation_node::TYPE_CUSTOM,
            null,
            'tool_fajrschedule',
            new \pix_icon('i/calendar', '')
        );
    }
}
