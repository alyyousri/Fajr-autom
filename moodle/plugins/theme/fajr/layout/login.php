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
 * Login page layout for the Fajr theme (split design: form beside a brand panel).
 *
 * @package   theme_fajr
 * @copyright 2026 Fajr Center
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$bodyattributes = $OUTPUT->body_attributes();

$templatecontext = [
    'sitename' => format_string($SITE->shortname, true, ['context' => context_course::instance(SITEID), 'escape' => false]),
    'output' => $OUTPUT,
    'bodyattributes' => $bodyattributes,
    'homeurl' => (new moodle_url('/'))->out(false),
    'logocolor' => $OUTPUT->image_url('fajr-color', 'theme_fajr')->out(false),
    'logowhite' => $OUTPUT->image_url('fajr-white', 'theme_fajr')->out(false),
];

echo $OUTPUT->render_from_template('theme_fajr/login', $templatecontext);
