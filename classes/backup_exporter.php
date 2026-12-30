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
 * Builds a Moodle backup (.mbz) of chosen quizzes with only the questions they use.
 *
 * @package    block_exportquizquestions
 * @copyright  2026 German Bobadilla, MA
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_exportquizquestions;

/**
 * Builds a Moodle backup (.mbz) of chosen quizzes with only the questions they use.
 *
 * The backup is made by core's own backup code, as a course backup that includes only the
 * chosen quizzes and their sections, without user data. Restoring it brings the quizzes back
 * with all their settings.
 *
 * On Moodle 5.0 and later, shared question banks are activities (mod_qbank). A bank in this
 * course that the quizzes take questions from goes into the backup too, so restoring recreates
 * it with the questions in it, and the quizzes' random slots point at the restored bank. Without
 * it, core restores those questions into a default bank but leaves the random slots naming the
 * original bank, which does not exist on another site. Banks in other courses cannot be part of
 * a course backup; for those, core's own restore behaviour applies.
 *
 * Core's backup does not limit the questions to the ones the quizzes use: Moodle 4.5 includes
 * the whole question bank of every context a quiz takes questions from, and 5.x includes the
 * whole bank of each quiz's own context. So the file is trimmed afterwards, keeping:
 *
 * - every question a fixed slot uses (all its versions);
 * - every question in a category a random slot draws from (and in its subcategories if the slot
 *   includes them), so the restored quiz can still draw at random;
 * - the categories those questions are in, their parent categories, and the categories of the
 *   quizzes' own contexts.
 *
 * Other questions and categories are removed from questions.xml, and the question files only
 * they used are removed from files.xml and the package. Core's restore only restores files
 * whose owner is in the backup, so nothing it needs is lost.
 *
 * @package    block_exportquizquestions
 * @copyright  2026 German Bobadilla, MA
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class backup_exporter {
    /** Root backup settings turned off: no user data or course-wide extras. */
    private const SETTINGS_OFF = [
        'users', 'anonymize', 'role_assignments', 'comments', 'userscompletion', 'logs',
        'grade_histories', 'badges', 'calendarevents', 'blocks', 'filters', 'groups',
        'contentbankcontent', 'xapistate', 'legacyfiles',
    ];

    /** Root backup settings turned on: activities, their files and their questions. */
    private const SETTINGS_ON = ['activities', 'files', 'questionbank'];

    /** @var \stdClass The course the quizzes belong to. */
    private \stdClass $course;

    /**
     * Constructor.
     *
     * @param \stdClass $course The course the quizzes belong to.
     */
    public function __construct(\stdClass $course) {
        $this->course = $course;
    }

    /**
     * Back up the quizzes and write the trimmed backup to a temporary file.
     *
     * @param \cm_info[] $cms The quizzes to include.
     * @return string Path of the temporary .mbz file. It is deleted at the end of the request.
     * @throws \moodle_exception If the backup cannot be made.
     */
    public function build(array $cms): string {
        global $CFG, $USER;

        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->libdir . '/questionlib.php');

        \core_php_time_limit::raise();
        raise_memory_limit(MEMORY_EXTRA);

        $keep = $this->find_used($cms);
        $dir = make_request_directory();
        $source = $dir . '/source.mbz';

        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $this->course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id
        );
        try {
            $this->configure($bc->get_plan(), $cms, $keep['banks']);
            $bc->execute_plan();
            $file = $bc->get_results()['backup_destination'] ?? null;
            if (!$file instanceof \stored_file) {
                throw new \moodle_exception('errorbackup', 'block_exportquizquestions');
            }
            // The backup is saved in the course's backup area; it is only wanted as a download.
            $file->copy_content_to($source);
            $file->delete();
        } finally {
            $bc->destroy();
        }

        $packer = \tgz_packer::is_tgz_file($source)
            ? get_file_packer('application/vnd.moodle.backup')
            : get_file_packer('application/zip');
        $tree = $dir . '/tree';
        if (!$packer->extract_to_pathname($source, $tree)) {
            throw new \moodle_exception('errorbackup', 'block_exportquizquestions');
        }
        @unlink($source);

        $this->trim($tree, $keep);
        $this->restore_banks_first($tree, $keep['banks']);

        $entries = [];
        foreach (scandir($tree) as $name) {
            if ($name !== '.' && $name !== '..') {
                $entries[$name] = $tree . '/' . $name;
            }
        }
        $path = $dir . '/quizzes.mbz';
        if (!$packer->archive_to_pathname($entries, $path)) {
            throw new \moodle_exception('errorbackup', 'block_exportquizquestions');
        }
        remove_dir($tree);
        return $path;
    }

    /**
     * Find what the quizzes use from the question bank.
     *
     * @param \cm_info[] $cms The quizzes.
     * @return array With 'entries' (question bank entry ids the fixed slots use), 'pools' (ids of
     *               the categories random slots draw from) and 'contexts' (the quizzes' context ids),
     *               each as id => true, and 'banks' (the question bank activities of this course
     *               they come from, as cm_info).
     */
    private function find_used(array $cms): array {
        global $DB;

        $keep = ['entries' => [], 'pools' => [], 'contexts' => [], 'banks' => []];
        foreach ($cms as $cm) {
            $contextid = (int) \context_module::instance($cm->id)->id;
            $keep['contexts'][$contextid] = true;

            $entryids = $DB->get_fieldset_select(
                'question_references',
                'questionbankentryid',
                'usingcontextid = :contextid AND component = :component',
                ['contextid' => $contextid, 'component' => 'mod_quiz']
            );
            foreach ($entryids as $entryid) {
                $keep['entries'][(int) $entryid] = true;
            }

            $filters = $DB->get_fieldset_select(
                'question_set_references',
                'filtercondition',
                'usingcontextid = :contextid AND component = :component',
                ['contextid' => $contextid, 'component' => 'mod_quiz']
            );
            foreach ($filters as $filtercondition) {
                $filter = quiz_question_set::normalise_filter($filtercondition);
                $categoryid = (int) ($filter['category']['values'][0] ?? 0);
                if (!$categoryid) {
                    continue;
                }
                $keep['pools'][$categoryid] = true;
                if (!empty($filter['category']['filteroptions']['includesubcategories'])) {
                    foreach (question_categorylist($categoryid) as $subcategoryid) {
                        $keep['pools'][(int) $subcategoryid] = true;
                    }
                }
            }
        }
        $keep['banks'] = $this->find_banks($keep);
        return $keep;
    }

    /**
     * Find the question bank activities of this course that the used questions are in.
     *
     * @param array $keep As built by find_used().
     * @return \cm_info[] The bank activities, by course module id.
     */
    private function find_banks(array $keep): array {
        global $DB;

        if (!defined('FEATURE_PUBLISHES_QUESTIONS')) {
            // Before Moodle 5.0, shared questions live in the course's own question bank.
            return [];
        }
        $categoryids = array_keys($keep['pools']);
        if ($keep['entries']) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($keep['entries']));
            $categoryids = array_merge($categoryids, $DB->get_fieldset_select(
                'question_bank_entries',
                'DISTINCT questioncategoryid',
                "id $insql",
                $params
            ));
        }
        if (!$categoryids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_unique($categoryids));
        $contextids = $DB->get_fieldset_select('question_categories', 'DISTINCT contextid', "id $insql", $params);

        $banks = [];
        $modinfo = get_fast_modinfo($this->course);
        foreach ($contextids as $contextid) {
            $context = \context::instance_by_id((int) $contextid, IGNORE_MISSING);
            if (!$context || $context->contextlevel != CONTEXT_MODULE || isset($keep['contexts'][(int) $contextid])) {
                continue;
            }
            $cms = $modinfo->get_cms();
            $cm = $cms[$context->instanceid] ?? null;
            if ($cm && plugin_supports('mod', $cm->modname, FEATURE_PUBLISHES_QUESTIONS, false)) {
                $banks[$cm->id] = $cm;
            }
        }
        return $banks;
    }

    /**
     * Set up the backup: only the chosen quizzes, their question banks and their sections, no user data.
     *
     * @param \backup_plan $plan The backup plan.
     * @param \cm_info[] $cms The quizzes to include.
     * @param \cm_info[] $banks The question bank activities to include.
     * @throws \moodle_exception If the site's backup settings force user data or other activities in.
     */
    private function configure(\backup_plan $plan, array $cms, array $banks): void {
        foreach (self::SETTINGS_OFF as $name) {
            self::set($plan, $name, false);
        }
        foreach (self::SETTINGS_ON as $name) {
            self::set($plan, $name, true);
        }
        if ($plan->setting_exists('users') && $plan->get_setting('users')->get_value()) {
            throw new \moodle_exception('errorbackupusers', 'block_exportquizquestions');
        }

        $cmids = [];
        $sectionids = [];
        foreach (array_merge($cms, array_values($banks)) as $cm) {
            $cmids[(int) $cm->id] = true;
            $sectionids[(int) $cm->section] = true;
        }

        // Activities first: turning a section off afterwards also turns off what is left in it.
        $activities = [];
        $sections = [];
        foreach ($plan->get_settings() as $setting) {
            if (!preg_match('/^(\w+)_(\d+)_included$/', $setting->get_name(), $matches)) {
                continue;
            }
            if ($setting->get_level() == \backup_setting::ACTIVITY_LEVEL) {
                $activities[] = [$setting, isset($cmids[(int) $matches[2]])];
            } else if ($setting->get_level() == \backup_setting::SECTION_LEVEL) {
                $sections[] = [$setting, isset($sectionids[(int) $matches[2]])];
            }
        }
        foreach (array_merge($activities, $sections) as [$setting, $value]) {
            if ($setting->get_status() == \base_setting::NOT_LOCKED) {
                $setting->set_value($value);
            }
        }
        foreach ($activities as [$setting, $value]) {
            if ((bool) $setting->get_value() !== $value) {
                throw new \moodle_exception('errorbackup', 'block_exportquizquestions');
            }
        }
    }

    /**
     * Change a root setting, if it exists and the site has not locked it.
     *
     * @param \backup_plan $plan The backup plan.
     * @param string $name The setting name.
     * @param bool $value The value.
     */
    private static function set(\backup_plan $plan, string $name, bool $value): void {
        if (!$plan->setting_exists($name)) {
            return;
        }
        $setting = $plan->get_setting($name);
        if ($setting->get_status() == \base_setting::NOT_LOCKED) {
            $setting->set_value($value);
        }
    }

    /**
     * Make restore create the question bank activities before the quizzes.
     *
     * Restore goes through the sections, and each section's activities, in the order
     * moodle_backup.xml lists them. When a bank is restored, core points the random slots at it
     * only for quizzes restored earlier in its own context; a quiz restored before the bank keeps
     * naming the original bank. So the banks, and their sections, go first in those lists.
     *
     * @param string $tree The extracted backup's folder.
     * @param \cm_info[] $banks The question bank activities in the backup.
     */
    private function restore_banks_first(string $tree, array $banks): void {
        if (!$banks) {
            return;
        }
        $path = $tree . '/moodle_backup.xml';
        $doc = new \DOMDocument();
        $doc->preserveWhiteSpace = true;
        if (!$doc->load($path, LIBXML_PARSEHUGE)) {
            throw new \moodle_exception('errorbackup', 'block_exportquizquestions');
        }
        $xpath = new \DOMXPath($doc);

        $banksections = [];
        foreach ($banks as $bank) {
            $banksections[(int) $bank->section] = true;
        }
        $lists = [
            ['//contents/activities', 'activity', 'moduleid', $banks],
            ['//contents/sections', 'section', 'sectionid', $banksections],
        ];
        foreach ($lists as [$listpath, $itemname, $idname, $first]) {
            $list = $xpath->query($listpath)->item(0);
            if (!$list) {
                continue;
            }
            $items = [];
            foreach ($list->childNodes as $child) {
                if ($child instanceof \DOMElement && $child->nodeName === $itemname) {
                    $items[] = $child;
                }
            }
            if (!$items) {
                continue;
            }
            $front = $items[0];
            foreach ($items as $item) {
                if (isset($first[(int) self::child_text($item, $idname)]) && $item !== $front) {
                    $list->insertBefore($item, $front);
                }
            }
        }
        $doc->save($path);
    }

    /**
     * Remove the questions the quizzes do not use, and their files, from an extracted backup.
     *
     * @param string $tree The extracted backup's folder.
     * @param array $keep As returned by find_used().
     */
    private function trim(string $tree, array $keep): void {
        $questionsxml = $tree . '/questions.xml';
        if (!is_readable($questionsxml)) {
            return;
        }
        $doc = new \DOMDocument();
        $doc->preserveWhiteSpace = true;
        if (!$doc->load($questionsxml, LIBXML_PARSEHUGE)) {
            throw new \moodle_exception('errorbackup', 'block_exportquizquestions');
        }

        $categories = [];
        $parents = [];
        $questioncontexts = [];
        foreach ($doc->getElementsByTagName('question_category') as $category) {
            $id = (int) $category->getAttribute('id');
            $categories[$id] = $category;
            $parents[$id] = (int) self::child_text($category, 'parent');
            $questioncontexts[(int) self::child_text($category, 'contextid')] = true;
        }

        // Keep the used entries, and find the categories that are still needed.
        $needed = [];
        foreach ($categories as $id => $category) {
            $pool = isset($keep['pools'][$id]);
            $kept = 0;
            $entries = [];
            foreach ($category->getElementsByTagName('question_bank_entry') as $entry) {
                $entries[] = $entry;
            }
            foreach ($entries as $entry) {
                if ($pool || isset($keep['entries'][(int) $entry->getAttribute('id')])) {
                    $kept++;
                } else {
                    $entry->parentNode->removeChild($entry);
                }
            }
            if ($kept || $pool || isset($keep['contexts'][(int) self::child_text($category, 'contextid')])) {
                $needed[$id] = true;
            }
        }
        foreach (array_keys($needed) as $id) {
            $parent = $parents[$id] ?? 0;
            while ($parent && isset($categories[$parent]) && !isset($needed[$parent])) {
                $needed[$parent] = true;
                $parent = $parents[$parent] ?? 0;
            }
        }
        foreach ($categories as $id => $category) {
            if (!isset($needed[$id])) {
                $category->parentNode->removeChild($category);
            }
        }

        // Every id left in questions.xml (categories, questions, answers, hints and the like):
        // a question file whose item id is none of these belonged to a question that was removed.
        $keptids = [];
        foreach ((new \DOMXPath($doc))->query('//*[@id]') as $element) {
            $keptids[(int) $element->getAttribute('id')] = true;
        }
        $doc->save($questionsxml);

        $this->trim_inforefs($tree, $needed);
        $this->trim_files($tree, $questioncontexts, $keptids);
    }

    /**
     * Remove the removed categories from the activities' and course's lists of what they use.
     *
     * Moodle 4.5 lists every category of the course's question bank there. Restore loads those
     * lists, and a category that is listed but not in questions.xml stops the questions being
     * restored at all.
     *
     * @param string $tree The extracted backup's folder.
     * @param array $needed Ids of the categories left in questions.xml, as id => true.
     */
    private function trim_inforefs(string $tree, array $needed): void {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tree, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getFilename() !== 'inforef.xml') {
                continue;
            }
            $doc = new \DOMDocument();
            $doc->preserveWhiteSpace = true;
            if (!$doc->load($file->getPathname(), LIBXML_PARSEHUGE)) {
                throw new \moodle_exception('errorbackup', 'block_exportquizquestions');
            }
            $removed = false;
            $categories = [];
            foreach ($doc->getElementsByTagName('question_category') as $category) {
                $categories[] = $category;
            }
            foreach ($categories as $category) {
                if (!isset($needed[(int) self::child_text($category, 'id')])) {
                    $category->parentNode->removeChild($category);
                    $removed = true;
                }
            }
            if ($removed) {
                $doc->save($file->getPathname());
            }
        }
    }

    /**
     * Remove the files of removed questions from files.xml and the package.
     *
     * @param string $tree The extracted backup's folder.
     * @param array $questioncontexts Context ids that hold question categories, as id => true.
     * @param array $keptids Ids of everything left in questions.xml, as id => true.
     */
    private function trim_files(string $tree, array $questioncontexts, array $keptids): void {
        $filesxml = $tree . '/files.xml';
        if (!is_readable($filesxml)) {
            return;
        }
        $doc = new \DOMDocument();
        $doc->preserveWhiteSpace = true;
        if (!$doc->load($filesxml, LIBXML_PARSEHUGE)) {
            throw new \moodle_exception('errorbackup', 'block_exportquizquestions');
        }

        $files = [];
        foreach ($doc->getElementsByTagName('file') as $file) {
            $files[] = $file;
        }
        $removedhashes = [];
        $usedhashes = [];
        foreach ($files as $file) {
            $component = self::child_text($file, 'component');
            $isquestionfile = $component === 'question' || strpos($component, 'qtype_') === 0;
            $hash = self::child_text($file, 'contenthash');
            if (
                $isquestionfile
                && isset($questioncontexts[(int) self::child_text($file, 'contextid')])
                && !isset($keptids[(int) self::child_text($file, 'itemid')])
            ) {
                $file->parentNode->removeChild($file);
                $removedhashes[$hash] = true;
            } else {
                $usedhashes[$hash] = true;
            }
        }
        $doc->save($filesxml);

        foreach (array_keys(array_diff_key($removedhashes, $usedhashes)) as $hash) {
            if (preg_match('/^[0-9a-f]{40}$/', $hash)) {
                @unlink($tree . '/files/' . substr($hash, 0, 2) . '/' . $hash);
            }
        }
    }

    /**
     * The text of an element's first direct child with a given name.
     *
     * @param \DOMElement $element The element.
     * @param string $name The child's name.
     * @return string The text, or '' if there is no such child.
     */
    private static function child_text(\DOMElement $element, string $name): string {
        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->nodeName === $name) {
                return $child->textContent;
            }
        }
        return '';
    }
}
