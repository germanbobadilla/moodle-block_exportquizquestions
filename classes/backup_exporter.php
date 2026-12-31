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
 * On Moodle 5.0 and later, every quiz's questions go into its own bank, wherever they come from:
 * a question the quiz uses from a shared question bank (or from another quiz's bank) is copied, in
 * the file, into a category of the same name in the quiz's own bank, and the quiz is pointed at
 * the copy. No question bank activity goes into the backup, so restoring never adds one to the
 * course. A category two quizzes use is copied into each. On Moodle 4.5, the course bank is used.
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
            $this->configure($bc->get_plan(), $cms);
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
        // On 4.5 too: a file made there must restore on 5.x without a new question bank.
        $this->into_own_banks($tree, $keep);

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
     *               each as id => true, and 'quizzes': quiz context id => ['cmid', 'entries'
     *               (entry id => true), 'pools' (category id => whether subcategories count)].
     */
    private function find_used(array $cms): array {
        global $DB;

        $keep = ['entries' => [], 'pools' => [], 'contexts' => [], 'quizzes' => []];
        foreach ($cms as $cm) {
            $contextid = (int) \context_module::instance($cm->id)->id;
            $keep['contexts'][$contextid] = true;
            $quiz = ['cmid' => (int) $cm->id, 'entries' => [], 'pools' => []];

            $entryids = $DB->get_fieldset_select(
                'question_references',
                'questionbankentryid',
                'usingcontextid = :contextid AND component = :component',
                ['contextid' => $contextid, 'component' => 'mod_quiz']
            );
            foreach ($entryids as $entryid) {
                $keep['entries'][(int) $entryid] = true;
                $quiz['entries'][(int) $entryid] = true;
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
                $subcategories = !empty($filter['category']['filteroptions']['includesubcategories']);
                $quiz['pools'][$categoryid] = ($quiz['pools'][$categoryid] ?? false) || $subcategories;
                if ($subcategories) {
                    foreach (question_categorylist($categoryid) as $subcategoryid) {
                        $keep['pools'][(int) $subcategoryid] = true;
                    }
                }
            }
            $keep['quizzes'][$contextid] = $quiz;
        }
        return $keep;
    }

    /**
     * Set up the backup: only the chosen quizzes and their sections, no user data.
     *
     * @param \backup_plan $plan The backup plan.
     * @param \cm_info[] $cms The quizzes to include.
     * @throws \moodle_exception If the site's backup settings force user data or other activities in.
     */
    private function configure(\backup_plan $plan, array $cms): void {
        foreach (self::SETTINGS_OFF as $name) {
            self::set($plan, $name, false);
        }
        foreach (self::SETTINGS_ON as $name) {
            self::set($plan, $name, true);
        }
        if ($plan->setting_exists('users') && $plan->get_setting('users')->get_value()) {
            throw new \moodle_exception('errorbackupusers', 'block_exportquizquestions');
        }

        // Each quiz, its section and, for a quiz in a subsection (Moodle 5.x), the subsection
        // activities holding it and their sections: without them the quiz is left out.
        $cmids = [];
        $sectionids = [];
        $modinfo = get_fast_modinfo($this->course);
        foreach ($cms as $cm) {
            for ($level = 0; $cm && $level < 10; $level++) {
                $cmids[(int) $cm->id] = true;
                $sectionids[(int) $cm->section] = true;
                $section = $cm->get_section_info();
                $component = (string) ($section->component ?? '');
                $cm = strpos($component, 'mod_') === 0
                    ? ($modinfo->get_instances_of(substr($component, 4))[(int) $section->itemid] ?? null) : null;
            }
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
     * Put each quiz's questions in its own bank, in an extracted and trimmed backup.
     *
     * Every category a quiz uses outside its own bank is copied into it: with the questions its
     * fixed slots use, or whole (and with its subcategories, if the slot includes them) for a
     * random slot. The copy keeps the category's name, sits at the top of the quiz's bank, and
     * gets new ids, as do its questions, answers and the rest, and its question files. The quiz's
     * slots are pointed at the copies. Then the categories outside the quizzes' banks are removed.
     *
     * @param string $tree The extracted backup's folder.
     * @param array $keep As returned by find_used().
     */
    private function into_own_banks(string $tree, array $keep): void {
        $questions = self::load($tree . '/questions.xml');
        if (!$questions) {
            return;
        }
        $files = self::load($tree . '/files.xml');
        $root = $questions->documentElement;

        $categories = [];
        $entrycategory = [];
        $questioncontexts = [];
        $next = 1;
        foreach ($questions->getElementsByTagName('question_category') as $category) {
            $id = (int) $category->getAttribute('id');
            $categories[$id] = $category;
            $questioncontexts[(int) self::child_text($category, 'contextid')] = true;
            foreach ($category->getElementsByTagName('question_bank_entry') as $entry) {
                $entrycategory[(int) $entry->getAttribute('id')] = $id;
            }
        }
        foreach ((new \DOMXPath($questions))->query('//*[@id]') as $element) {
            $next = max($next, (int) $element->getAttribute('id') + 1);
        }
        $nextfile = 1;
        $filelist = [];
        if ($files) {
            foreach ($files->getElementsByTagName('file') as $file) {
                $filelist[] = $file;
                $nextfile = max($nextfile, (int) $file->getAttribute('id') + 1);
            }
        }
        $contextof = fn(int $id): int => (int) self::child_text($categories[$id], 'contextid');
        $parentof = fn(int $id): int => (int) self::child_text($categories[$id], 'parent');
        // The first quiz to need a category gets it with its ids; later ones get a renumbered copy.
        $claimed = [];

        foreach ($keep['quizzes'] as $contextid => $quiz) {
            // The categories it needs from elsewhere: null for whole, or the entries it uses.
            $need = [];
            foreach (array_keys($quiz['entries']) as $entryid) {
                $categoryid = $entrycategory[$entryid] ?? 0;
                if ($categoryid && $contextof($categoryid) !== $contextid && ($need[$categoryid] ?? []) !== null) {
                    $need[$categoryid][$entryid] = true;
                }
            }
            foreach ($quiz['pools'] as $poolid => $subcategories) {
                if (!isset($categories[$poolid]) || $contextof($poolid) === $contextid) {
                    continue;
                }
                $pool = [$poolid];
                for ($i = 0; $subcategories && $i < count($pool); $i++) {
                    foreach (array_keys($categories) as $id) {
                        if ($parentof($id) === $pool[$i]) {
                            $pool[] = $id;
                        }
                    }
                }
                foreach ($pool as $id) {
                    $need[$id] = null;
                }
            }
            if (!$need) {
                continue;
            }
            foreach ($need as $categoryid => $entryids) {
                if ($entryids !== null) {
                    $need[$categoryid] = self::with_parts(
                        iterator_to_array($categories[$categoryid]->getElementsByTagName('question_bank_entry')),
                        $entryids
                    );
                }
            }

            $top = $this->top_category($questions, $contextid, $quiz['cmid'], $next);
            $copies = [];
            $entries = [];
            // Parents before their subcategories, so a subcategory goes under its parent's copy.
            $depth = function (int $id) use ($parentof, $categories): int {
                $depth = 0;
                while (($id = $parentof($id)) && isset($categories[$id])) {
                    $depth++;
                }
                return $depth;
            };
            $ids = array_keys($need);
            usort($ids, fn($a, $b) => $depth($a) <=> $depth($b));
            foreach ($ids as $oldid) {
                $copy = $categories[$oldid]->cloneNode(true);
                $renumber = isset($claimed[$oldid]);
                $claimed[$oldid] = true;
                if ($need[$oldid] !== null) {
                    foreach (iterator_to_array($copy->getElementsByTagName('question_bank_entry')) as $entry) {
                        if (!isset($need[$oldid][(int) $entry->getAttribute('id')])) {
                            $entry->parentNode->removeChild($entry);
                        }
                    }
                }
                $newid = $renumber ? $next++ : $oldid;
                $copy->setAttribute('id', (string) $newid);
                self::set_child($copy, 'contextid', (string) $contextid);
                self::set_child($copy, 'contextlevel', (string) CONTEXT_MODULE);
                self::set_child($copy, 'contextinstanceid', (string) $quiz['cmid']);
                self::set_child($copy, 'parent', (string) ($copies[$parentof($oldid)] ?? $top));
                self::set_child($copy, 'stamp', make_unique_id_code());

                // New ids for everything in it, by kind, for the references and files below.
                $map = ['*' => []];
                foreach (iterator_to_array((new \DOMXPath($questions))->query('.//*[@id]', $copy)) as $element) {
                    $old = (int) $element->getAttribute('id');
                    $new = $renumber ? $next++ : $old;
                    $element->setAttribute('id', (string) $new);
                    $map[$element->nodeName][$old] = $new;
                    $map['*'][$old] ??= $new;
                }
                if ($renumber) {
                    self::relink($copy, $map);
                }
                foreach ($copy->getElementsByTagName('question_bank_entry') as $entry) {
                    self::set_child($entry, 'questioncategoryid', (string) $newid);
                }
                foreach ($renumber ? $copy->getElementsByTagName('question') : [] as $question) {
                    $parent = (int) self::child_text($question, 'parent');
                    if ($parent && isset($map['question'][$parent])) {
                        self::set_child($question, 'parent', (string) $map['question'][$parent]);
                    }
                }
                foreach ($renumber ? $copy->getElementsByTagName('sequence') : [] as $sequence) {
                    $parts = array_map(
                        fn($id) => (string) ($map['question'][(int) $id] ?? $id),
                        explode(',', $sequence->textContent)
                    );
                    $sequence->textContent = implode(',', $parts);
                }
                $root->appendChild($copy);
                $copies[$oldid] = $newid;
                $entries += $map['question_bank_entry'] ?? [];

                foreach ($filelist as $file) {
                    $item = $this->copied_file_item($file, $contextof($oldid), $oldid, $newid, $map);
                    if ($item !== null) {
                        $filecopy = $file->cloneNode(true);
                        $filecopy->setAttribute('id', (string) $nextfile++);
                        self::set_child($filecopy, 'contextid', (string) $contextid);
                        self::set_child($filecopy, 'itemid', (string) $item);
                        $file->parentNode->appendChild($filecopy);
                    }
                }
            }
            $this->repoint_quiz($tree, $quiz['cmid'], $contextid, $copies, $entries, $top);
        }

        // What is left outside the quizzes' banks has been copied in: remove it, with its files.
        $outside = [];
        foreach ($categories as $id => $category) {
            if (!isset($keep['contexts'][$contextof($id)])) {
                $outside[$contextof($id)] = true;
                $category->parentNode->removeChild($category);
            }
        }
        foreach ($filelist as $file) {
            $component = self::child_text($file, 'component');
            if (
                isset($outside[(int) self::child_text($file, 'contextid')])
                && ($component === 'question' || strpos($component, 'qtype_') === 0)
            ) {
                $file->parentNode->removeChild($file);
            }
        }
        $needed = [];
        foreach ($questions->getElementsByTagName('question_category') as $category) {
            $needed[(int) $category->getAttribute('id')] = true;
            $questioncontexts[(int) self::child_text($category, 'contextid')] = true;
        }
        $keptids = [];
        foreach ((new \DOMXPath($questions))->query('//*[@id]') as $element) {
            $keptids[(int) $element->getAttribute('id')] = true;
        }
        $questions->save($tree . '/questions.xml');
        if ($files) {
            $files->save($tree . '/files.xml');
        }
        $this->trim_inforefs($tree, $needed);
        $this->trim_files($tree, $questioncontexts, $keptids);
    }

    /**
     * In a renumbered copy, point the values that name other records at their copies: which answer
     * is true or false (True/False), the answer a numerical or calculated record belongs to, and a
     * calculated question's dataset definitions.
     *
     * @param \DOMElement $copy The copied category.
     * @param array $map New ids by element name and old id.
     */
    private static function relink(\DOMElement $copy, array $map): void {
        $fields = ['trueanswer' => 'answer', 'falseanswer' => 'answer', 'answer' => 'answer',
            'datasetdefinition' => 'dataset_definition'];
        foreach ($fields as $field => $kind) {
            foreach (iterator_to_array($copy->getElementsByTagName($field)) as $element) {
                // Only plain values: <answer id="..."> is an answer itself, not a link to one.
                if ($element->hasAttribute('id') || $element->getElementsByTagName('*')->length) {
                    continue;
                }
                $old = trim($element->textContent);
                if (ctype_digit($old) && isset($map[$kind][(int) $old])) {
                    $element->textContent = (string) $map[$kind][(int) $old];
                }
            }
        }
    }

    /**
     * Some entries of a category, with the entries of their questions' parts. The parts of a cloze
     * question are questions of their own, with their own entries, and must come with it.
     *
     * @param \DOMElement[] $entries The category's question_bank_entry elements.
     * @param array $entryids The entries wanted, as id => true.
     * @return array Those entries and their parts' entries, as id => true.
     */
    private static function with_parts(array $entries, array $entryids): array {
        $questionentry = [];
        $parents = [];
        foreach ($entries as $entry) {
            $entryid = (int) $entry->getAttribute('id');
            foreach ($entry->getElementsByTagName('question') as $question) {
                $questionentry[(int) $question->getAttribute('id')] = $entryid;
                $parent = (int) self::child_text($question, 'parent');
                if ($parent) {
                    $parents[$entryid] = $parent;
                }
            }
        }
        $wanted = array_intersect_key($entryids, array_flip(array_map(fn($e) => (int) $e->getAttribute('id'), $entries)));
        foreach ($parents as $entryid => $parent) {
            if (isset($questionentry[$parent], $wanted[$questionentry[$parent]])) {
                $wanted[$entryid] = true;
            }
        }
        return $wanted;
    }

    /**
     * The top category of a quiz's bank in questions.xml, added if the backup has none.
     *
     * @param \DOMDocument $questions questions.xml.
     * @param int $contextid The quiz's context.
     * @param int $cmid The quiz.
     * @param int $next The next free id, moved on if a category is added.
     * @return int The top category's id.
     */
    private function top_category(\DOMDocument $questions, int $contextid, int $cmid, int &$next): int {
        foreach ($questions->getElementsByTagName('question_category') as $category) {
            if ((int) self::child_text($category, 'contextid') === $contextid && !(int) self::child_text($category, 'parent')) {
                return (int) $category->getAttribute('id');
            }
        }
        $top = $questions->createElement('question_category');
        $top->setAttribute('id', (string) $next++);
        $fields = ['name' => 'top', 'contextid' => $contextid, 'contextlevel' => CONTEXT_MODULE,
            'contextinstanceid' => $cmid, 'info' => '', 'infoformat' => 0, 'stamp' => make_unique_id_code(),
            'parent' => 0, 'sortorder' => 0, 'idnumber' => '$@NULL@$'];
        foreach ($fields as $name => $value) {
            $top->appendChild($questions->createElement($name))->appendChild($questions->createTextNode((string) $value));
        }
        $top->appendChild($questions->createElement('question_bank_entries'));
        $questions->documentElement->appendChild($top);
        return (int) $top->getAttribute('id');
    }

    /**
     * The item id a question file gets in a copied category, or null if it isn't one of its files.
     *
     * @param \DOMElement $file A file in files.xml.
     * @param int $contextid The original category's context.
     * @param int $oldid The original category.
     * @param int $newid The copy.
     * @param array $map New ids by element name and old id, '*' for any element.
     * @return int|null
     */
    private function copied_file_item(\DOMElement $file, int $contextid, int $oldid, int $newid, array $map): ?int {
        if ((int) self::child_text($file, 'contextid') !== $contextid) {
            return null;
        }
        $component = self::child_text($file, 'component');
        $area = self::child_text($file, 'filearea');
        $item = (int) self::child_text($file, 'itemid');
        if ($component === 'question') {
            if ($area === 'categoryinfo') {
                return $item === $oldid ? $newid : null;
            }
            $kind = match ($area) {
                'questiontext', 'generalfeedback', 'correctfeedback', 'partiallycorrectfeedback',
                'incorrectfeedback' => 'question',
                'answer', 'answerfeedback' => 'answer',
                'hint' => 'question_hint',
                default => '*',
            };
            return $map[$kind][$item] ?? null;
        }
        return strpos($component, 'qtype_') === 0 ? ($map['*'][$item] ?? null) : null;
    }

    /**
     * Point a quiz's slots at the copies in its own bank, and list the copies among what it uses.
     *
     * @param string $tree The extracted backup's folder.
     * @param int $cmid The quiz.
     * @param int $contextid The quiz's context.
     * @param array $copies Original category id => copy's id.
     * @param array $entries Original question bank entry id => copy's id.
     * @param int $top The quiz bank's top category.
     */
    private function repoint_quiz(string $tree, int $cmid, int $contextid, array $copies, array $entries, int $top): void {
        $quiz = self::load($tree . '/activities/quiz_' . $cmid . '/quiz.xml');
        if ($quiz) {
            foreach ($quiz->getElementsByTagName('question_reference') as $reference) {
                $entry = (int) self::child_text($reference, 'questionbankentryid');
                if (isset($entries[$entry])) {
                    self::set_child($reference, 'questionbankentryid', (string) $entries[$entry]);
                }
            }
            foreach ($quiz->getElementsByTagName('question_set_reference') as $reference) {
                $filter = json_decode(self::child_text($reference, 'filtercondition'), true);
                $old = (int) ($filter['filter']['category']['values'][0] ?? 0);
                if (!isset($copies[$old])) {
                    continue;
                }
                $filter['filter']['category']['values'] = [(string) $copies[$old]];
                if (isset($filter['cat'])) {
                    $filter['cat'] = $copies[$old] . ',' . $contextid;
                }
                self::set_child($reference, 'filtercondition', json_encode($filter));
                self::set_child($reference, 'questionscontextid', (string) $contextid);
            }
            $quiz->save($tree . '/activities/quiz_' . $cmid . '/quiz.xml');
        }

        $inforef = self::load($tree . '/activities/quiz_' . $cmid . '/inforef.xml');
        if ($inforef) {
            $list = $inforef->getElementsByTagName('question_categoryref')->item(0)
                ?? $inforef->documentElement->appendChild($inforef->createElement('question_categoryref'));
            foreach (array_merge([$top], array_values($copies)) as $id) {
                $category = $list->appendChild($inforef->createElement('question_category'));
                $category->appendChild($inforef->createElement('id'))->appendChild($inforef->createTextNode((string) $id));
            }
            $inforef->save($tree . '/activities/quiz_' . $cmid . '/inforef.xml');
        }
    }

    /**
     * Load an XML file of the backup, or null if it isn't there.
     *
     * @param string $path
     * @return \DOMDocument|null
     */
    private static function load(string $path): ?\DOMDocument {
        if (!is_readable($path)) {
            return null;
        }
        $doc = new \DOMDocument();
        $doc->preserveWhiteSpace = true;
        if (!$doc->load($path, LIBXML_PARSEHUGE)) {
            throw new \moodle_exception('errorbackup', 'block_exportquizquestions');
        }
        return $doc;
    }

    /**
     * Set the text of an element's first direct child with a given name.
     *
     * @param \DOMElement $element The element.
     * @param string $name The child's name.
     * @param string $value The text.
     */
    private static function set_child(\DOMElement $element, string $name, string $value): void {
        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->nodeName === $name) {
                $child->textContent = $value;
                return;
            }
        }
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
            $keepids = $pool ? null : self::with_parts($entries, $keep['entries']);
            foreach ($entries as $entry) {
                if ($keepids === null || isset($keepids[(int) $entry->getAttribute('id')])) {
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
