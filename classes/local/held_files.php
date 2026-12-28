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
 * Files the file manager already holds.
 *
 * @package repository_multipicker
 * @copyright 2026 Didactika.org
 * @author Hector Arrechea <hectorlazaroarrechea@gmail.com>
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
namespace repository_multipicker\local;

/**
 * Tell which sources the draft of a file manager already has, by name and content.
 */
final class held_files {
    /**
     * The files among some sources that the file manager already holds: its draft has a file of the same name and content.
     *
     * @param array $sources Encoded sources.
     * @param int $draftid Draft of the file manager, or 0 while it is not known.
     * @return array The sources of those files, as keys.
     */
    public static function imported(array $sources, int $draftid): array {
        global $DB;
        $hashes = self::pathname_hashes($sources);
        $held = $draftid && $hashes ? self::draft_files($draftid) : [];
        if (!$held) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal(array_keys($hashes), SQL_PARAMS_NAMED);
        $imported = [];
        $files = $DB->get_records_select('files', "pathnamehash $in", $params, '', 'id, pathnamehash, filename, contenthash');
        foreach ($files as $file) {
            if (isset($held[$file->filename . '/' . $file->contenthash])) {
                $imported[$hashes[$file->pathnamehash]] = true;
            }
        }
        return $imported;
    }

    /**
     * Say on each card whether the file manager already holds its file.
     *
     * @param array $cards Cards.
     * @param array $imported Sources of the files it holds, as keys.
     * @return array Cards.
     */
    public static function mark(array $cards, array $imported): array {
        return array_map(static fn($card) => $card + ['imported' => isset($imported[$card['source']])], $cards);
    }

    /**
     * The sources that name a file, by the pathname hash of that file.
     *
     * @param array $sources Encoded sources.
     * @return array Encoded sources keyed by pathname hash.
     */
    private static function pathname_hashes(array $sources): array {
        $hashes = [];
        foreach ($sources as $source) {
            $params = json_decode((string)base64_decode($source, true), true);
            if (
                !is_array($params) || empty($params['contextid']) || empty($params['component'])
                    || !isset($params['filearea'], $params['itemid'], $params['filepath'], $params['filename'])
                    || in_array($params['filename'], ['', '.'], true)
            ) {
                continue;
            }
            $hashes[\file_storage::get_pathname_hash(
                (int)$params['contextid'],
                $params['component'],
                $params['filearea'],
                (int)$params['itemid'],
                $params['filepath'],
                $params['filename']
            )] = $source;
        }
        return $hashes;
    }

    /**
     * Names and content hashes of the files of a draft of the current user.
     *
     * @param int $draftid Draft of the file manager.
     * @return array Name and content hash of each file, as keys.
     */
    private static function draft_files(int $draftid): array {
        global $DB, $USER;
        $held = [];
        $draft = $DB->get_records_select('files', "contextid = :contextid AND component = 'user' AND filearea = 'draft'
            AND itemid = :itemid AND filename <> '.'", ['contextid' => \context_user::instance($USER->id)->id,
            'itemid' => $draftid], '', 'id, filename, contenthash');
        foreach ($draft as $file) {
            $held[$file->filename . '/' . $file->contenthash] = true;
        }
        return $held;
    }
}
