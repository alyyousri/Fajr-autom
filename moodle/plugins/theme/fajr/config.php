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
 * Fajr theme configuration. A child of Boost: layouts, templates and
 * behaviour come from Boost, this theme only changes the look.
 *
 * @package    theme_fajr
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$THEME->name = 'fajr';
$THEME->sheets = [];
$THEME->editor_sheets = [];
$THEME->parents = ['boost'];
// Every layout is inherited from Boost, except the login page which has its own split design.
$THEME->layouts = [
    'login' => [
        'file' => 'login.php',
        'regions' => [],
        'options' => ['langmenu' => true],
    ],
];
$THEME->enable_dock = false;
$THEME->yuicssmodules = [];
$THEME->rendererfactory = 'theme_overridden_renderer_factory';
$THEME->requiredblocks = '';
$THEME->addblockposition = BLOCK_ADDBLOCK_POSITION_FLATNAV;
$THEME->iconsystem = \core\output\icon_system::FONTAWESOME;
$THEME->haseditswitch = true;
$THEME->usescourseindex = true;
$THEME->activityheaderconfig = [
    'notitle' => true,
];

// Compile Boost's default preset between our own pre and post SCSS.
// If compilation ever fails Moodle falls back to Boost's precompiled CSS,
// so the site stays usable (just without the Fajr look).
$THEME->scss = function (theme_config $theme) {
    return theme_fajr_get_main_scss_content($theme);
};
$THEME->prescsscallback = 'theme_fajr_get_pre_scss';
$THEME->precompiledcsscallback = 'theme_boost_get_precompiled_css';
