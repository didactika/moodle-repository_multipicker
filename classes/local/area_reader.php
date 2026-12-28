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
 * Read a folder of a file area whole.
 *
 * @package repository_multipicker
 * @copyright 2026 Didactika.org
 * @author Hector Arrechea <hectorlazaroarrechea@gmail.com>
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
namespace repository_multipicker\local;

/**
 * A folder of a file area, read in two queries instead of one file-browser lookup for each of its files and folders.
 */
final class area_reader {
    /** @var string The fields of a file and of its reference that file_storage reads to build a stored_file. */
    private const FILEFIELDS = 'f.id, f.contenthash, f.pathnamehash, f.contextid, f.component, f.filearea, f.itemid,
        f.filepath, f.filename, f.userid, f.filesize, f.mimetype, f.status, f.source, f.author, f.license, f.timecreated,
        f.timemodified, f.sortorder, f.referencefileid, r.repositoryid, r.reference, r.lastsync AS referencelastsync';

    /**
     * The files under a folder of a file area, read whole: its folders in one query and its files in another.
     *
     * Every file of an area can be read by whoever can read the folder above it, as core assumes in
     * file_info_stored::count_non_empty_children(), so the result is the one of a walk through the file browser, with the same
     * relative paths, ancestors, exclusions and limits, without a lookup for each node.
     *
     * @param \file_info_stored $node Readable folder of a file area.
     * @param string $relative Relative source path of the folder.
     * @param array $ancestors Encoded ancestors of the folder, the folder included.
     * @param array $omitted Identities of the removed descendants.
     * @param array $visited Identities already visited.
     * @param array $files Pathname hashes of the files already given.
     * @param int $steps Nodes counted so far.
     * @return \Generator Authorized file leaves.
     */
    public static function files(
        \file_info_stored $node,
        string $relative,
        array $ancestors,
        array $omitted,
        array &$visited,
        array &$files,
        int &$steps
    ): \Generator {
        global $DB;
        $root = $node->get_params();
        $where = 'f.contextid = :contextid AND f.component = :component AND f.filearea = :filearea AND f.itemid = :itemid
                  AND ' . $DB->sql_substr('f.filepath', 1, \core_text::strlen($root['filepath'])) . ' = :filepath';
        $conditions = ['contextid' => $root['contextid'], 'component' => $root['component'], 'filearea' => $root['filearea'],
            'itemid' => $root['itemid'], 'filepath' => $root['filepath']];
        $inside = static fn($record) => strpos($record->filepath, $root['filepath']) === 0;
        $folders = self::folders($root, $where, $conditions, $relative, $ancestors, $omitted, $visited, $steps);

        $fs = get_file_storage();
        $records = $DB->get_recordset_sql("SELECT " . self::FILEFIELDS . "
                                             FROM {files} f
                                        LEFT JOIN {files_reference} r ON f.referencefileid = r.id
                                            WHERE $where AND f.filename <> '.'
                                         ORDER BY f.filepath, f.filename", $conditions);
        try {
            foreach ($records as $record) {
                if (!isset($folders[$record->filepath]) || !$inside($record)) {
                    continue;
                }
                source_tree::step($steps);
                $params = self::params($root['contextid'], $record, $record->filename);
                $identity = json_encode($params);
                if (isset($visited[$identity]) || isset($omitted[$identity]) || isset($files[$record->pathnamehash])) {
                    continue;
                }
                $visited[$identity] = true;
                $files[$record->pathnamehash] = true;
                [$filepath, $fileancestors] = $folders[$record->filepath];
                yield [$fs->get_file_instance($record), $params, $filepath, $fileancestors];
            }
        } finally {
            $records->close();
        }
    }

    /**
     * The folders under a folder of a file area that the file browser reaches, each with its relative path and ancestors.
     *
     * @param array $root Node parameters of the folder.
     * @param string $where SQL that selects the records under the folder.
     * @param array $conditions Parameters of the SQL.
     * @param string $relative Relative source path of the folder.
     * @param array $ancestors Encoded ancestors of the folder, the folder included.
     * @param array $omitted Identities of the removed descendants.
     * @param array $visited Identities already visited.
     * @param int $steps Nodes counted so far.
     * @return array Relative path and ancestors of each folder, keyed by its path.
     */
    private static function folders(
        array $root,
        string $where,
        array $conditions,
        string $relative,
        array $ancestors,
        array $omitted,
        array &$visited,
        int &$steps
    ): array {
        global $DB;

        // Core lists a folder through its own record, so a folder whose parent has none is out of reach, as are the folders
        // under a removed one. A parent path is shorter than the paths of its children, so it is placed first.
        $folders = [$root['filepath'] => [$relative, $ancestors]];
        $records = array_filter(
            $DB->get_records_sql("SELECT f.id, f.component, f.filearea, f.itemid, f.filepath
                                    FROM {files} f
                                   WHERE $where AND f.filename = '.'", $conditions),
            static fn($record) => strpos($record->filepath, $root['filepath']) === 0
        );
        usort($records, static fn($a, $b) => strlen($a->filepath) <=> strlen($b->filepath));
        foreach ($records as $record) {
            $parent = self::parent_path($record->filepath);
            if ($record->filepath === $root['filepath'] || !isset($folders[$parent])) {
                continue;
            }
            source_tree::step($steps);
            $identity = json_encode(self::params($root['contextid'], $record, '.'));
            if (isset($visited[$identity]) || isset($omitted[$identity])) {
                continue;
            }
            $visited[$identity] = true;
            [$parentpath, $parentancestors] = $folders[$parent];
            $name = substr($record->filepath, strlen($parent), -1);
            $folders[$record->filepath] = [$parentpath . clean_param($name, PARAM_FILE) . '/',
                array_merge($parentancestors, [base64_encode($identity)])];
        }

        return $folders;
    }

    /**
     * The node parameters of a file or folder of an area, in the order and with the values file_info_stored::get_params()
     * gives, so they name the node as the file browser does.
     *
     * @param int $contextid Context of the area, as the folder above gives it.
     * @param \stdClass $record Record of the file or folder.
     * @param string $filename File name, or '.' for a folder.
     * @return array Node parameters.
     */
    private static function params($contextid, \stdClass $record, string $filename): array {
        return ['contextid' => $contextid, 'component' => $record->component, 'filearea' => $record->filearea,
            'itemid' => $record->itemid, 'filepath' => $record->filepath, 'filename' => $filename];
    }

    /**
     * The folder a folder of an area is in.
     *
     * @param string $filepath Path of a folder of an area, other than its root.
     * @return string Path of its parent folder.
     */
    public static function parent_path(string $filepath): string {
        return substr($filepath, 0, strrpos(rtrim($filepath, '/'), '/') + 1);
    }
}
