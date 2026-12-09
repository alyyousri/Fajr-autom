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
 * Reads a schedule CSV file and turns its date cells into timestamps.
 *
 * @package    tool_fajrschedule
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_fajrschedule\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Reads a schedule CSV file and turns its date cells into timestamps.
 *
 * This class does not call any Moodle function, so it can be tested on its own.
 *
 * @package    tool_fajrschedule
 * @copyright  2026 Fajr Center
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class parser {

    /** @var string Dates written year-month-day, e.g. 2026-12-01 19:00 (recommended). */
    const FORMAT_ISO = 'iso';

    /** @var string Dates written day/month/year, e.g. 01/12/2026 19:00. */
    const FORMAT_DMY = 'dmy';

    /** @var string Dates written month/day/year, e.g. 12/01/2026 7:00 PM. */
    const FORMAT_MDY = 'mdy';

    /** @var string The cell value that clears a time. */
    const CLEAR = '-';

    /**
     * The date formats accepted for each choice of date order.
     *
     * @param string $dateformat One of the FORMAT_ constants.
     * @return string[] PHP date formats.
     */
    protected static function formats(string $dateformat): array {
        $times = ['H:i', 'G:i', 'H:i:s', 'G:i:s', 'g:i A', 'g:i a', 'h:i A', 'h:i a'];
        switch ($dateformat) {
            case self::FORMAT_DMY:
                $dates = ['d/m/Y', 'j/n/Y', 'd-m-Y', 'j-n-Y', 'd.m.Y', 'j.n.Y'];
                break;
            case self::FORMAT_MDY:
                $dates = ['m/d/Y', 'n/j/Y', 'm-d-Y', 'n-j-Y'];
                break;
            default:
                $dates = ['Y-m-d', 'Y-n-j', 'Y/m/d', 'Y/n/j'];
        }
        $formats = [];
        foreach ($dates as $date) {
            foreach ($times as $time) {
                $formats[] = $date . ' ' . $time;
                $formats[] = $date . '\T' . $time;
            }
        }
        return $formats;
    }

    /**
     * Turns one date cell into a timestamp.
     *
     * @param string $value The cell text, such as "2026-12-01 19:00".
     * @param string $dateformat One of the FORMAT_ constants.
     * @param \DateTimeZone $tz The time zone the times are written in.
     * @return int|null The timestamp, or null when the text is not a valid date and time.
     */
    public static function parse_datetime(string $value, string $dateformat, \DateTimeZone $tz): ?int {
        $value = trim(preg_replace('/\s+/u', ' ', $value));
        foreach (self::formats($dateformat) as $format) {
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $value, $tz);
            if (!$date) {
                continue;
            }
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                // For example 31 February, which PHP would silently roll over.
                continue;
            }
            return $date->getTimestamp();
        }
        return null;
    }

    /**
     * Finds the separator used in a CSV file: comma, semicolon or tab.
     *
     * Excel in some languages saves with semicolons, so this looks at the header line.
     *
     * @param string $content
     * @return string
     */
    public static function detect_delimiter(string $content): string {
        $firstline = strtok($content, "\n");
        $firstline = $firstline === false ? '' : $firstline;
        $counts = [
            ',' => substr_count($firstline, ','),
            ';' => substr_count($firstline, ';'),
            "\t" => substr_count($firstline, "\t"),
        ];
        arsort($counts);
        return (string) array_key_first($counts);
    }

    /**
     * Reads the CSV text into rows keyed by column name.
     *
     * @param string $content The file contents.
     * @return array [array $rows, array $errors] Each row has the keys cmid, opens, closes and line.
     */
    public static function read_rows(string $content): array {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        $content = preg_replace('/\r\n?/', "\n", $content);
        $content = trim($content);
        if ($content === '') {
            return [[], [['code' => 'emptyfile']]];
        }

        $delimiter = self::detect_delimiter($content);
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);

        $header = fgetcsv($stream, 0, $delimiter, '"', '');
        $columns = [];
        foreach ((array) $header as $index => $name) {
            $name = strtolower(trim((string) $name));
            $name = str_replace([' ', '_'], '', $name);
            if (in_array($name, ['cmid', 'id'])) {
                $columns['cmid'] = $index;
            } else if (in_array($name, ['opens', 'open', 'opening', 'openingtime'])) {
                $columns['opens'] = $index;
            } else if (in_array($name, ['closes', 'close', 'closing', 'closingtime'])) {
                $columns['closes'] = $index;
            }
        }
        if (!isset($columns['cmid']) || (!isset($columns['opens']) && !isset($columns['closes']))) {
            fclose($stream);
            return [[], [['code' => 'missingcolumns']]];
        }

        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            $line++;
            if ($cells === [null] || count(array_filter($cells, fn($c) => trim((string) $c) !== '')) === 0) {
                continue; // Empty line.
            }
            $rows[] = [
                'line' => $line,
                'cmid' => trim((string) ($cells[$columns['cmid']] ?? '')),
                'opens' => isset($columns['opens']) ? trim((string) ($cells[$columns['opens']] ?? '')) : '',
                'closes' => isset($columns['closes']) ? trim((string) ($cells[$columns['closes']] ?? '')) : '',
            ];
        }
        fclose($stream);

        return [$rows, []];
    }

    /**
     * Turns the CSV text into a list of changes.
     *
     * An empty cell means "leave as it is", and a single dash means "remove this time".
     *
     * @param string $content The file contents.
     * @param string $dateformat One of the FORMAT_ constants.
     * @param \DateTimeZone $tz The time zone the times are written in.
     * @param int[] $validcmids The course module ids of the live classes in the chosen course.
     * @return array [array $changes, array $errors]
     *               $changes: cmid => ['opening' => int|null, 'closing' => int|null], null meaning unchanged and 0 meaning cleared.
     *               $errors: each ['code' => string, 'line' => int, 'value' => string].
     */
    public static function parse(string $content, string $dateformat, \DateTimeZone $tz, array $validcmids): array {
        [$rows, $errors] = self::read_rows($content);
        if ($errors) {
            return [[], $errors];
        }

        $changes = [];
        foreach ($rows as $row) {
            $line = $row['line'];
            if (!ctype_digit($row['cmid']) || !in_array((int) $row['cmid'], $validcmids, true)) {
                $errors[] = ['code' => 'unknowncmid', 'line' => $line, 'value' => $row['cmid']];
                continue;
            }
            $cmid = (int) $row['cmid'];
            if (isset($changes[$cmid])) {
                $errors[] = ['code' => 'duplicatecmid', 'line' => $line, 'value' => $row['cmid']];
                continue;
            }

            $change = ['opening' => null, 'closing' => null];
            $rowok = true;
            foreach (['opens' => 'opening', 'closes' => 'closing'] as $column => $key) {
                $cell = $row[$column];
                if ($cell === '') {
                    continue;
                }
                if ($cell === self::CLEAR) {
                    $change[$key] = 0;
                    continue;
                }
                $timestamp = self::parse_datetime($cell, $dateformat, $tz);
                if ($timestamp === null) {
                    $errors[] = ['code' => 'baddate', 'line' => $line, 'value' => $cell];
                    $rowok = false;
                    continue;
                }
                $change[$key] = $timestamp;
            }
            if ($rowok) {
                $changes[$cmid] = $change;
            }
        }

        return [$changes, $errors];
    }
}
