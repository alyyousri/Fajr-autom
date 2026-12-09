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
 * Next live class block - admin settings.
 *
 * @package    block_fajrnextclass
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($ADMIN->fulltree) {
    $settings->add(new admin_setting_configtext(
        'block_fajrnextclass/joinminutesbefore',
        get_string('joinminutesbefore', 'block_fajrnextclass'),
        get_string('joinminutesbefore_desc', 'block_fajrnextclass'),
        15,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'block_fajrnextclass/defaultminutes',
        get_string('defaultminutes', 'block_fajrnextclass'),
        get_string('defaultminutes_desc', 'block_fajrnextclass'),
        120,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'block_fajrnextclass/teachermaxclasses',
        get_string('teachermaxclasses', 'block_fajrnextclass'),
        get_string('teachermaxclasses_desc', 'block_fajrnextclass'),
        8,
        PARAM_INT
    ));
}
