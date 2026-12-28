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
 * Inspect, review and approve a recursive selection.
 *
 * @package repository_multipicker
 * @copyright 2026 Didactika.org
 * @author Hector Arrechea <hectorlazaroarrechea@gmail.com>
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
namespace repository_multipicker\local;

use repository_multipicker\output\review;

/**
 * Turn a selection into counts, a review tree or a one-time approval for the native picker.
 */
final class selection {
    /** @var array Accepted preparation modes. */
    public const MODES = ['inspect', 'review', 'approve'];
    /** @var array Accepted import methods. */
    public const COPYMODES = ['copy', 'reference'];

    /**
     * Prepare a selection.
     *
     * The review rules are: removed, the rows removed from the selection; kept, the rows kept inside removed folders; aliased,
     * copied and retained, the rows imported as aliases, as copies or with the method they had; and relayout, whether the rules
     * come from the review made with the other folder option, in which case the review is made with the folder option of the
     * selection and the unchecked rows stay in it, unchecked, instead of leaving the selection.
     *
     * @param string $token Bound scope token.
     * @param array $scope Current authorized scope.
     * @param string $mode Inspect counts, display a review or approve an import.
     * @param array $options Selection: sources, maxfiles, basepath, preservefolders, excluded and switched.
     * @param string $copymode Copy files or create aliases, except the switched files, which take the other method.
     * @param array $rules Review rules.
     * @return array Counts, exclusions and methods, plus the review level, with its unchecked rows, or the approved native file.
     */
    public static function prepare(
        string $token,
        array $scope,
        string $mode,
        array $options,
        string $copymode,
        array $rules = []
    ): array {
        $rules += ['removed' => [], 'kept' => [], 'aliased' => [], 'copied' => [], 'retained' => [], 'relayout' => false];
        self::check_request($mode, $copymode, $rules);
        $options['copymode'] = $copymode;
        $options['switched'] = $options['switched'] ?? [];
        [$snapshot, $options, $unchecked] = self::apply_rules($token, $scope, $mode, $options, $rules);
        $operations = $snapshot['operations'];
        $result = ['count' => count($operations), 'importable' => count(browser::importable($operations)),
            'counts' => $snapshot['counts'], 'excluded' => $options['excluded'], 'copymode' => $options['copymode'],
            'switched' => $options['switched']];
        if ($mode === 'review') {
            return $result + self::display($token, $operations, $options, $unchecked);
        }
        if ($mode === 'approve') {
            return $result + ['file' => self::approve($token, $scope, $operations, $options)];
        }
        return $result;
    }

    /**
     * Reject a request the chooser does not make.
     *
     * @param string $mode Requested mode.
     * @param string $copymode Requested import method.
     * @param array $rules Review rules.
     */
    private static function check_request(string $mode, string $copymode, array $rules): void {
        if (
            !in_array($mode, self::MODES, true) || !in_array($copymode, self::COPYMODES, true)
                || ($rules['relayout'] && $mode !== 'review')
        ) {
            throw new \moodle_exception('unavailable', 'repository_multipicker');
        }
    }

    /**
     * Prepare the selection with what its review rules change.
     *
     * @param string $token Bound scope token.
     * @param array $scope Current authorized scope.
     * @param string $mode Requested mode.
     * @param array $options Selection.
     * @param array $rules Review rules.
     * @return array The prepared snapshot, the resulting selection and the sources that stay unchecked in the review.
     */
    private static function apply_rules(string $token, array $scope, string $mode, array $options, array $rules): array {
        $retyped = $rules['aliased'] || $rules['copied'];
        $reviewed = self::reviewed_options($options, $rules);
        $snapshot = preview::prepare($token, $scope, $reviewed, $mode === 'approve' ? 'approve' : 'display');
        if (!$rules['removed'] && !$retyped) {
            return [$snapshot, $options, []];
        }
        $unchecked = [];
        if ($rules['removed']) {
            $changes = preview::exclusions($snapshot['operations'], $rules['removed'], $rules['kept']);
            if ($reviewed !== $options) {
                $unchecked = $changes;
            } else {
                $options = self::exclude($options, $changes);
            }
        }
        if ($retyped) {
            [$options['copymode'], $options['switched']] = self::retype(
                $snapshot['operations'],
                $options['copymode'],
                $options['switched'],
                $rules
            );
        }
        return self::prepare_changed($token, $scope, $options, $unchecked);
    }

    /**
     * The selection as the review on show was made: the rules name the rows of that review, so they are read in it, and it was
     * made with the other folder option when the folder option has just changed.
     *
     * @param array $options Selection.
     * @param array $rules Review rules.
     * @return array Selection of the review on show.
     */
    private static function reviewed_options(array $options, array $rules): array {
        if ($rules['relayout'] && ($rules['removed'] || $rules['aliased'] || $rules['copied'])) {
            $options['preservefolders'] = !$options['preservefolders'];
        }
        return $options;
    }

    /**
     * Prepare the selection again once its rules have changed it.
     *
     * @param string $token Bound scope token.
     * @param array $scope Current authorized scope.
     * @param array $options Selection.
     * @param array $unchecked Sources that stay unchecked in the review.
     * @return array The prepared snapshot, the resulting selection and the sources that stay unchecked in the review.
     */
    private static function prepare_changed(string $token, array $scope, array $options, array $unchecked): array {
        try {
            return [preview::prepare($token, $scope, $options), $options, $unchecked];
        } catch (\moodle_exception $exception) {
            // When the new folder option gives an unchecked file the name of another, the unchecked files leave the
            // selection, as they would on import, so the review can be made.
            if (!$unchecked || $exception->errorcode !== 'conflict') {
                throw $exception;
            }
            $options = self::exclude($options, $unchecked);
            return [preview::prepare($token, $scope, $options), $options, []];
        }
    }

    /**
     * Leave some sources out of a selection.
     *
     * @param array $options Selection.
     * @param array $sources Sources to leave out.
     * @return array Selection.
     */
    private static function exclude(array $options, array $sources): array {
        $options['excluded'] = array_values(array_unique(array_merge($options['excluded'], $sources)));
        return $options;
    }

    /**
     * The first page of a review, which withdraws any earlier approval.
     *
     * @param string $token Bound scope token.
     * @param array $operations Resulting files.
     * @param array $options Selection.
     * @param array $unchecked Sources that stay unchecked in the review.
     * @return array The review level and its unchecked rows.
     */
    private static function display(string $token, array $operations, array $options, array $unchecked): array {
        scope_cache::update($token, [], ['approval']);
        return ['review' => review::level($operations, $options['copymode'] === 'reference', '/', 0, $options['switched']),
            'unchecked' => $unchecked ? review::unchecked($operations, $unchecked) : []];
    }

    /**
     * Approve the import of a prepared selection.
     *
     * @param string $token Bound scope token.
     * @param array $scope Current authorized scope.
     * @param array $operations Resulting files.
     * @param array $options Selection.
     * @return array The native picker entry of the batch.
     */
    private static function approve(string $token, array $scope, array $operations, array $options): array {
        if (!$operations) {
            throw new \moodle_exception('nothing', 'repository_multipicker');
        }
        $importable = browser::importable($operations);
        if (!$importable) {
            throw new \moodle_exception('nothingimportable', 'repository_multipicker');
        }
        $nonce = bin2hex(random_bytes(16));
        scope_cache::update($token, ['approval' => browser::fingerprint($operations), 'approvalnonce' => $nonce,
            'sources' => $options['sources'], 'maxfiles' => $options['maxfiles'], 'basepath' => $options['basepath'],
            'preservefolders' => $options['preservefolders'], 'copymode' => $options['copymode'],
            'excluded' => $options['excluded'], 'switched' => $options['switched']]);
        return self::native_file($token, $nonce, $scope, $importable[0]['filename']);
    }

    /**
     * The import method of each resulting file once the methods chosen in the review are applied.
     * The rule of the whole review gives the method of the selection; the files whose method differs from it are switched.
     * A file under a rule that retains its method, or under no rule, keeps the one it had.
     *
     * @param array $operations Resulting files before the change.
     * @param string $copymode Method of the selection before the change.
     * @param array $switched Sources that took the other method before the change.
     * @param array $types Review rules: aliased, copied and retained.
     * @return array The method of the selection and its switched sources.
     */
    private static function retype(array $operations, string $copymode, array $switched, array $types): array {
        [$aliased, $copied] = preview::partition($operations, $types['aliased'], $types['copied'], $types['retained']);
        $aliased = array_flip($aliased);
        $copied = array_flip($copied);
        $before = array_flip($switched);
        $method = in_array('folder:/', $types['aliased'], true) ? 'reference'
            : (in_array('folder:/', $types['copied'], true) ? 'copy' : $copymode);
        $result = [];
        foreach ($operations as $operation) {
            $source = $operation['source'];
            $reference = isset($aliased[$source])
                || (!isset($copied[$source]) && ($copymode === 'reference') !== isset($before[$source]));
            if ($reference !== ($method === 'reference')) {
                $result[] = $source;
            }
        }
        return [$method, $result];
    }

    /**
     * The single native picker entry that stands for an approved batch.
     *
     * @param string $token Bound scope token.
     * @param string $nonce One-time approval nonce.
     * @param array $scope Current authorized scope.
     * @param string $title First importable filename.
     * @return array Native file entry for M.core_filepicker.select_file().
     */
    private static function native_file(string $token, string $nonce, array $scope, string $title): array {
        global $OUTPUT;
        $source = 'batch:' . $token . ':' . $nonce;
        return ['title' => $title, 'source' => $source,
            'sourcekey' => sha1($source . \repository::get_secret_key() . sesskey()),
            'repository_id' => (int)$scope['repositoryid'],
            'thumbnail' => $OUTPUT->image_url('f/document')->out(false)];
    }
}
