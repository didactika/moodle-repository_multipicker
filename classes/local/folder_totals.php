<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Count the files inside folders.
 *
 * @package repository_multipicker
 * @copyright 2026 Didactika.org
 * @author Hector Arrechea <hectorlazaroarrechea@gmail.com>
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
namespace repository_multipicker\local;

/**
 * Count the files inside the folders of a listing page, within limits, without reading them one by one.
 */
final class folder_totals {
    /**
     * The files inside some folders, counted for their cards, as many as a selection of each folder alone would bring.
     *
     * Only the nodes above the file areas are looked up in the file browser, within a limit for each folder and one for all of
     * them; the folders of the areas are read at once, area by area (area_totals()). A folder that goes past a limit is not
     * counted, and once the shared limit is reached the folders after it are not counted either.
     *
     * @param \file_info[] $nodes Readable folders, keyed by their encoded source.
     * @param int $limit File-browser lookups for all the folders; one folder may make a quarter of them.
     * @return int[] Files inside each folder counted within the limits, keyed by its encoded source.
     */
    public static function totals(array $nodes, int $limit = browser::MAXCOUNTNODES): array {
        $steps = 0;
        $files = [];
        $roots = [];
        foreach ($nodes as $source => $node) {
            if ($steps > $limit) {
                break;
            }
            $found = self::area_roots($node, $steps, $limit);
            if ($found === null) {
                continue;
            }
            $files[$source] = $found[0];
            foreach ($found[1] as $root) {
                $roots[] = [$source, $root];
            }
        }
        foreach (self::area_totals(array_column($roots, 1)) as $index => $total) {
            $files[$roots[$index][0]] += $total;
        }
        return $files;
    }

    /**
     * The folders of file areas under a folder, and the files found above them, looked up through the file browser.
     *
     * @param \file_info $node Readable folder.
     * @param int $steps Lookups made so far for every folder counted.
     * @param int $limit Lookups for every folder counted; this one may make a quarter of them.
     * @return array|null The number of files found outside the areas and the parameters of the folders of the areas, or null
     *     when the folder goes past a limit.
     */
    private static function area_roots(\file_info $node, int &$steps, int $limit): ?array {
        $start = $steps;
        $files = 0;
        $roots = [];
        $pending = [$node];
        while ($pending) {
            $current = array_pop($pending);
            if ($current instanceof \file_info_stored && $current->is_directory()) {
                $roots[] = $current->get_params();
                continue;
            }
            if (!$current->is_directory()) {
                $files++;
                continue;
            }
            foreach ($current->get_children() as $child) {
                $steps++;
                if ($steps - $start > intdiv($limit, 4) || $steps > $limit) {
                    return null;
                }
                if ($child->is_readable()) {
                    $pending[] = $child;
                }
            }
        }
        return [$files, $roots];
    }

    /**
     * The files under folders of file areas, read in two queries for each area: the records of its folders, and its files
     * counted by folder. A folder whose parent has no record is out of reach of the file browser, as in area_reader::files().
     *
     * @param array $roots Parameters of readable folders of file areas.
     * @return int[] Files under each folder, keyed as $roots.
     */
    private static function area_totals(array $roots): array {
        global $DB;
        $totals = array_fill_keys(array_keys($roots), 0);
        $areas = [];
        foreach ($roots as $index => $root) {
            $areas[json_encode([$root['contextid'], $root['component'], $root['filearea']])][$index] = $root;
        }
        foreach ($areas as $area) {
            $first = reset($area);
            foreach (array_chunk($area, 500, true) as $chunk) {
                [$items, $params] = $DB->get_in_or_equal(array_unique(array_column($chunk, 'itemid')), SQL_PARAMS_NAMED);
                $params += ['contextid' => $first['contextid'], 'component' => $first['component'],
                    'filearea' => $first['filearea']];
                $where = "contextid = :contextid AND component = :component AND filearea = :filearea AND itemid $items";
                $folders = [];
                $records = $DB->get_recordset_sql("SELECT itemid, filepath FROM {files} WHERE $where AND filename = '.'", $params);
                foreach ($records as $record) {
                    $folders[$record->itemid][] = $record->filepath;
                }
                $records->close();
                $counts = [];
                $records = $DB->get_recordset_sql("SELECT itemid, filepath, COUNT(1) AS numfiles
                                                     FROM {files}
                                                    WHERE $where AND filename <> '.'
                                                 GROUP BY itemid, filepath", $params);
                foreach ($records as $record) {
                    $counts[$record->itemid][$record->filepath] = (int)$record->numfiles;
                }
                $records->close();
                foreach ($chunk as $index => $root) {
                    $reached = self::reached($root['filepath'], $folders[$root['itemid']] ?? []);
                    $totals[$index] = array_sum(array_intersect_key($counts[$root['itemid']] ?? [], $reached));
                }
            }
        }
        return $totals;
    }

    /**
     * The folders under a folder of an area that the file browser reaches: those whose parents all have a record.
     *
     * @param string $root Path of the folder.
     * @param string[] $paths Paths of the folder records of its item.
     * @return array The folder and the folders reached under it, as keys.
     */
    private static function reached(string $root, array $paths): array {
        $reached = [$root => true];
        $paths = array_filter($paths, static fn($path) => $path !== $root && strpos($path, $root) === 0);
        usort($paths, static fn($a, $b) => strlen($a) <=> strlen($b));
        foreach ($paths as $path) {
            if (isset($reached[area_reader::parent_path($path)])) {
                $reached[$path] = true;
            }
        }
        return $reached;
    }
}
