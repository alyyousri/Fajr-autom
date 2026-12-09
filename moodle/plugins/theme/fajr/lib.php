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
 * Fajr theme callbacks.
 *
 * @package    theme_fajr
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Returns the main SCSS content: Boost's default preset followed by our post SCSS.
 *
 * Our variables (colours, fonts, radii) are injected before this through
 * {@see theme_fajr_get_pre_scss()}, and Boost's preset declares its variables
 * with !default, so ours win.
 *
 * @param theme_config $theme The theme config object.
 * @return string
 */
function theme_fajr_get_main_scss_content($theme) {
    global $CFG;

    $scss = file_get_contents($CFG->dirroot . '/theme/boost/scss/preset/default.scss');
    $scss .= "\n" . file_get_contents($CFG->dirroot . '/theme/fajr/scss/post.scss');

    return $scss;
}

/**
 * Returns the SCSS to prepend (the Fajr variables).
 *
 * @param theme_config $theme The theme config object.
 * @return string
 */
function theme_fajr_get_pre_scss($theme) {
    global $CFG;

    return file_get_contents($CFG->dirroot . '/theme/fajr/scss/pre.scss');
}
