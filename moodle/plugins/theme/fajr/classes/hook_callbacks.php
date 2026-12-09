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
 * Hook callbacks for the Fajr theme.
 *
 * @package    theme_fajr
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace theme_fajr;

use core\hook\output\before_standard_head_html_generation;

defined('MOODLE_INTERNAL') || die();

/**
 * Hook callbacks for the Fajr theme.
 *
 * @package    theme_fajr
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hook_callbacks {

    /** @var string Google Fonts stylesheet with the two Fajr typefaces (Tajawal and Poppins). */
    const FONTS_URL = 'https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700'
        . '&family=Tajawal:wght@400;500;700;800&display=swap';

    /**
     * Loads the Fajr typefaces, only when this theme is the one being displayed.
     *
     * @param before_standard_head_html_generation $hook
     */
    public static function before_standard_head_html_generation(before_standard_head_html_generation $hook): void {
        global $PAGE;

        if (empty($PAGE->theme) || $PAGE->theme->name !== 'fajr') {
            return;
        }
        $hook->add_html(
            '<link rel="preconnect" href="https://fonts.googleapis.com">' .
            '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' .
            '<link rel="stylesheet" href="' . self::FONTS_URL . '">'
        );
    }
}
