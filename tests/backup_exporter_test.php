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

namespace block_exportquizquestions;

/**
 * Tests for the Moodle backup (.mbz) export.
 *
 * @package    block_exportquizquestions
 * @copyright  2026 German Bobadilla, MA
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_exportquizquestions\backup_exporter
 */
final class backup_exporter_test extends \advanced_testcase {
    /**
     * Load the libraries the tests need.
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        parent::setUpBeforeClass();
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
    }

    /**
     * Add random questions drawing from a category to a quiz.
     *
     * @param \stdClass $quiz
     * @param int $categoryid
     * @param int $number
     */
    private function add_random(\stdClass $quiz, int $categoryid, int $number): void {
        \mod_quiz\quiz_settings::create($quiz->id)->get_structure()->add_random_questions(0, $number, [
            'filter' => ['category' => ['jointype' => 1, 'values' => [$categoryid],
                'filteroptions' => ['includesubcategories' => false]]],
        ]);
    }

    /**
     * Export quizzes and extract the file.
     *
     * @param \stdClass $course
     * @param int[] $cmids
     * @return string The extracted backup's folder name, under the backup temp folder.
     */
    private function export(\stdClass $course, array $cmids): string {
        global $CFG;
        $modinfo = get_fast_modinfo($course);
        // As saving the quiz in Moodle does: the generator's questions don't update the total marks.
        foreach ($cmids as $cmid) {
            \mod_quiz\quiz_settings::create((int) $modinfo->get_cm($cmid)->instance)
                ->get_grade_calculator()->recompute_quiz_sumgrades();
        }
        $path = (new backup_exporter($course))->build(array_map(fn($id) => $modinfo->get_cm($id), $cmids));
        $folder = 'block_exportquizquestions_' . random_string(8);
        $this->assertNotFalse(get_file_packer('application/vnd.moodle.backup')
            ->extract_to_pathname($path, $CFG->tempdir . '/backup/' . $folder));
        return $folder;
    }

    /**
     * Restore an extracted backup into a new course.
     *
     * @param string $folder
     * @param int $categoryid Course category for the new course.
     * @return int The new course's id.
     */
    private function restore(string $folder, int $categoryid): int {
        $courseid = \restore_dbops::create_new_course('Restored', 'RESTORED' . random_string(4), $categoryid);
        $rc = new \restore_controller(
            $folder,
            $courseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            get_admin()->id,
            \backup::TARGET_NEW_COURSE
        );
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        return $courseid;
    }

    /**
     * Where a restored quiz's questions are: how many slots reach its own bank, how many reach
     * elsewhere, and how many questions its own bank holds.
     *
     * @param int $courseid The restored course.
     * @param string $name The quiz's name.
     * @return array inside, outside, own
     */
    private function placement(int $courseid, string $name): array {
        global $DB;
        $quiz = $DB->get_record('quiz', ['course' => $courseid, 'name' => $name], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('quiz', $quiz->id, $courseid, false, MUST_EXIST);
        $quizcontext = \context_module::instance($cm->id);
        $inside = fn(int $contextid) => $contextid === (int) $quizcontext->id;

        $contexts = array_merge(
            $DB->get_fieldset_sql(
                "SELECT qc.contextid FROM {question_references} qr
                   JOIN {quiz_slots} s ON s.id = qr.itemid
                   JOIN {question_bank_entries} qbe ON qbe.id = qr.questionbankentryid
                   JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
                  WHERE qr.component = 'mod_quiz' AND s.quizid = ?",
                [$quiz->id]
            ),
            $DB->get_fieldset_sql(
                "SELECT qsr.questionscontextid FROM {question_set_references} qsr
                   JOIN {quiz_slots} s ON s.id = qsr.itemid
                  WHERE qsr.component = 'mod_quiz' AND s.quizid = ?",
                [$quiz->id]
            )
        );
        $in = count(array_filter($contexts, fn($id) => $inside((int) $id)));
        return [
            'inside' => $in,
            'outside' => count($contexts) - $in,
            'own' => $DB->count_records_sql(
                "SELECT COUNT(1) FROM {question_bank_entries} qbe
                   JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
                  WHERE qc.contextid = ?",
                [$quizcontext->id]
            ),
        ];
    }

    /**
     * Question bank activities in a course.
     *
     * @param int $courseid
     * @return int
     */
    private function banks(int $courseid): int {
        global $DB;
        return $DB->count_records_sql(
            "SELECT COUNT(1) FROM {course_modules} cm JOIN {modules} m ON m.id = cm.module AND m.name = 'qbank'
              WHERE cm.course = ? AND cm.deletioninprogress = 0",
            [$courseid]
        );
    }

    /**
     * Questions in a course, its activities' banks included.
     *
     * @param int $courseid
     * @return int
     */
    private function questions(int $courseid): int {
        global $DB;
        $context = \context_course::instance($courseid);
        return $DB->count_records_sql(
            "SELECT COUNT(1) FROM {question_bank_entries} qbe
               JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
               JOIN {context} x ON x.id = qc.contextid
              WHERE x.id = ? OR x.path LIKE ?",
            [$context->id, $context->path . '/%']
        );
    }

    /**
     * Start an attempt, as the admin, to show every slot of a restored quiz gives a question.
     *
     * @param int $courseid
     * @param string $name
     * @return int Questions in the attempt.
     */
    private function attempt(int $courseid, string $name): int {
        global $DB;
        $quiz = $DB->get_record('quiz', ['course' => $courseid, 'name' => $name], '*', MUST_EXIST);
        $quizobj = \mod_quiz\quiz_settings::create($quiz->id, get_admin()->id);
        $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
        $quba->set_preferred_behaviour($quizobj->get_quiz()->preferredbehaviour);
        $attempt = quiz_create_attempt($quizobj, 1, false, time(), true, get_admin()->id);
        quiz_start_new_attempt($quizobj, $quba, $attempt, 1, time());
        return count($quba->get_slots());
    }

    /**
     * The backup holds only the chosen quiz, the question it uses and its random pool; it restores
     * with the quiz's settings and those questions in the quiz's own bank, and adds no question bank.
     */
    public function test_build_keeps_only_used_questions(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $chosen = $this->getDataGenerator()->create_module('quiz', [
            'course' => $course->id,
            'name' => 'Chosen quiz',
            'timelimit' => 1800,
            'attempts' => 3,
            'grademethod' => QUIZ_ATTEMPTLAST,
            'questionsperpage' => 2,
        ]);
        $other = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'name' => 'Other quiz']);

        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $context = quiz_question_set::resolve_bank_context($course);
        $bank = $generator->create_question_category(['contextid' => $context->id, 'name' => 'Bank']);
        $pool = $generator->create_question_category(['contextid' => $context->id, 'name' => 'Pool']);
        $questions = [];
        for ($i = 0; $i < 5; $i++) {
            $questions[] = $generator->create_question('truefalse', null, ['category' => $bank->id]);
        }
        for ($i = 0; $i < 3; $i++) {
            $generator->create_question('shortanswer', null, ['category' => $pool->id]);
        }
        quiz_add_quiz_question($questions[0]->id, $chosen);
        quiz_add_quiz_question($questions[1]->id, $other);
        $this->add_random($chosen, (int) $pool->id, 1);

        $folder = $this->export($course, [(int) $chosen->cmid]);

        // Nothing is left in the course's backup area.
        $this->assertEmpty(get_file_storage()->get_area_files(
            \context_course::instance($course->id)->id,
            'backup',
            'course',
            false,
            'id',
            false
        ));

        // Only the chosen quiz is in it: no question bank activity.
        $dir = $CFG->tempdir . '/backup/' . $folder;
        $this->assertSame(['quiz_' . $chosen->cmid], array_values(array_diff(scandir($dir . '/activities'), ['.', '..'])));

        // One question from the bank, and the whole pool; on 5.x, in the quiz's own bank.
        $doc = new \DOMDocument();
        $this->assertTrue($doc->load($dir . '/questions.xml'));
        $counts = [];
        $contexts = [];
        foreach ($doc->getElementsByTagName('question_category') as $category) {
            $name = $category->getElementsByTagName('name')->item(0)->textContent;
            $counts[$name] = $category->getElementsByTagName('question_bank_entry')->length;
            $contexts[$name] = (int) $category->getElementsByTagName('contextid')->item(0)->textContent;
        }
        $this->assertSame(1, $counts['Bank']);
        $this->assertSame(3, $counts['Pool']);
        $this->assertSame(4, array_sum($counts));
        $quizcontextid = (int) \context_module::instance($chosen->cmid)->id;
        $this->assertSame($quizcontextid, $contexts['Bank']);
        $this->assertSame($quizcontextid, $contexts['Pool']);

        $newcourseid = $this->restore($folder, (int) $course->category);
        $restored = $DB->get_record('quiz', ['course' => $newcourseid], '*', MUST_EXIST);
        $this->assertSame('Chosen quiz', $restored->name);
        $this->assertEquals(1800, $restored->timelimit);
        $this->assertEquals(3, $restored->attempts);
        $this->assertEquals(QUIZ_ATTEMPTLAST, $restored->grademethod);
        $this->assertEquals(2, $restored->questionsperpage);
        $this->assertEquals(2, $DB->count_records('quiz_slots', ['quizid' => $restored->id]));
        $this->assertFalse($DB->record_exists('quiz', ['course' => $newcourseid, 'name' => 'Other quiz']));

        $this->assertSame(
            ['inside' => 2, 'outside' => 0, 'own' => 4],
            $this->placement($newcourseid, 'Chosen quiz')
        );
        $this->assertSame(4, $this->questions($newcourseid));
        $this->assertSame(0, $this->banks($newcourseid));
        $this->assertSame(2, $this->attempt($newcourseid, 'Chosen quiz'));
    }

    /**
     * Two quizzes using the same questions (True/False, numerical and cloze) and drawing from the
     * same category each get their own copy of them, in their own bank, and each copy works.
     */
    public function test_shared_category_is_copied_into_each_quiz(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $context = quiz_question_set::resolve_bank_context($course);
        $shared = $generator->create_question_category(['contextid' => $context->id, 'name' => 'Shared']);
        $pool = $generator->create_question_category(['contextid' => $context->id, 'name' => 'Shared pool']);
        $used = [
            $generator->create_question('truefalse', null, ['category' => $shared->id]),
            $generator->create_question('numerical', null, ['category' => $shared->id]),
            $generator->create_question('multianswer', 'twosubq', ['category' => $shared->id]),
        ];
        $generator->create_question('truefalse', null, ['category' => $shared->id]);
        for ($i = 0; $i < 3; $i++) {
            $generator->create_question('shortanswer', null, ['category' => $pool->id]);
        }
        $quizzes = [];
        foreach (['First quiz', 'Second quiz'] as $name) {
            $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'name' => $name]);
            foreach ($used as $question) {
                quiz_add_quiz_question($question->id, $quiz);
            }
            $this->add_random($quiz, (int) $pool->id, 2);
            $quizzes[] = $quiz;
        }

        $folder = $this->export($course, array_map(fn($q) => (int) $q->cmid, $quizzes));
        $newcourseid = $this->restore($folder, (int) $course->category);

        // Each quiz: 3 questions and 3 in the pool, plus the cloze question's 2 parts.
        foreach (['First quiz', 'Second quiz'] as $name) {
            $this->assertSame(
                ['inside' => 5, 'outside' => 0, 'own' => 8],
                $this->placement($newcourseid, $name),
                $name
            );
            $this->assertSame(5, $this->attempt($newcourseid, $name), $name);
        }
        $this->assertSame(16, $this->questions($newcourseid));

        // Every True/False and numerical answer link, and every cloze part, stays inside its copy.
        global $DB;
        foreach (
            $DB->get_records_sql("SELECT q.id, q.qtype FROM {question} q
                JOIN {question_versions} qv ON qv.questionid = q.id
                JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
                JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
                JOIN {context} x ON x.id = qc.contextid
               WHERE x.path LIKE ?", [\context_course::instance($newcourseid)->path . '/%']) as $question
        ) {
            if ($question->qtype === 'truefalse') {
                $options = $DB->get_record('question_truefalse', ['question' => $question->id], '*', MUST_EXIST);
                foreach ([$options->trueanswer, $options->falseanswer] as $answerid) {
                    $this->assertEquals($question->id, $DB->get_field('question_answers', 'question', ['id' => $answerid]));
                }
            } else if ($question->qtype === 'numerical') {
                foreach ($DB->get_fieldset_select('question_numerical', 'answer', 'question = ?', [$question->id]) as $answerid) {
                    $this->assertEquals($question->id, $DB->get_field('question_answers', 'question', ['id' => $answerid]));
                }
            } else if ($question->qtype === 'multianswer') {
                $sequence = explode(',', $DB->get_field('question_multianswer', 'sequence', ['question' => $question->id]));
                $this->assertCount(2, $sequence);
                foreach ($sequence as $partid) {
                    $this->assertEquals($question->id, $DB->get_field('question', 'parent', ['id' => $partid]));
                }
            }
        }
        $this->assertSame(0, $this->banks($newcourseid));
    }

    /**
     * A cloze question with an image, from a shared bank, works in the restored quiz: its parts and
     * its image come with it.
     */
    public function test_cloze_question_with_image(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $context = quiz_question_set::resolve_bank_context($course);
        $category = $generator->create_question_category(['contextid' => $context->id, 'name' => 'Cloze']);
        $cloze = $generator->create_question('multianswer', 'twosubq', ['category' => $category->id]);
        $DB->set_field('question', 'questiontext', '<p><img src="@@PLUGINFILE@@/picture.png"></p>' .
            $DB->get_field('question', 'questiontext', ['id' => $cloze->id]), ['id' => $cloze->id]);
        get_file_storage()->create_file_from_string(['contextid' => $context->id, 'component' => 'question',
            'filearea' => 'questiontext', 'itemid' => $cloze->id, 'filepath' => '/', 'filename' => 'picture.png'], 'PNG');
        \question_bank::notify_question_edited($cloze->id);
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'name' => 'Cloze quiz']);
        quiz_add_quiz_question($cloze->id, $quiz);

        $newcourseid = $this->restore($this->export($course, [(int) $quiz->cmid]), (int) $course->category);

        $this->assertSame(1, $this->placement($newcourseid, 'Cloze quiz')['inside']);
        $this->assertSame(1, $this->attempt($newcourseid, 'Cloze quiz'));
        $restored = $DB->get_record_sql(
            "SELECT q.id, qc.contextid FROM {question} q
               JOIN {question_versions} qv ON qv.questionid = q.id
               JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
               JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
               JOIN {context} x ON x.id = qc.contextid
              WHERE q.qtype = 'multianswer' AND (x.id = ? OR x.path LIKE ?)",
            [\context_course::instance($newcourseid)->id, \context_course::instance($newcourseid)->path . '/%'],
            MUST_EXIST
        );
        // Both parts belong to the restored question.
        $sequence = explode(',', $DB->get_field('question_multianswer', 'sequence', ['question' => $restored->id]));
        $this->assertCount(2, $sequence);
        foreach ($sequence as $partid) {
            $this->assertEquals($restored->id, $DB->get_field('question', 'parent', ['id' => $partid]));
        }
        $this->assertTrue(get_file_storage()->file_exists(
            $restored->contextid,
            'question',
            'questiontext',
            $restored->id,
            '/',
            'picture.png'
        ));
    }

    /**
     * A quiz inside a subsection is in the backup.
     */
    public function test_quiz_in_subsection(): void {
        global $DB;
        if (!\core_component::get_component_directory('mod_subsection')) {
            $this->markTestSkipped('No subsections before Moodle 4.5.');
        }
        $this->resetAfterTest();
        $this->setAdminUser();
        // Moodle 4.5 has them disabled by default.
        $DB->set_field('modules', 'visible', 1, ['name' => 'subsection']);
        $course = $this->getDataGenerator()->create_course(['numsections' => 1]);
        $subsection = $this->getDataGenerator()->create_module('subsection', ['course' => $course->id, 'section' => 1]);
        $delegated = $DB->get_field(
            'course_sections',
            'section',
            ['component' => 'mod_subsection', 'itemid' => $subsection->id],
            MUST_EXIST
        );
        $quiz = $this->getDataGenerator()->create_module(
            'quiz',
            ['course' => $course->id, 'name' => 'Quiz in a subsection', 'section' => $delegated]
        );
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category(
            ['contextid' => quiz_question_set::resolve_bank_context($course)->id]
        );
        quiz_add_quiz_question($generator->create_question('truefalse', null, ['category' => $category->id])->id, $quiz);

        $newcourseid = $this->restore($this->export($course, [(int) $quiz->cmid]), (int) $course->category);

        $this->assertSame(['inside' => 1, 'outside' => 0, 'own' => 1], $this->placement($newcourseid, 'Quiz in a subsection'));
        $this->assertSame(0, $this->banks($newcourseid));
    }
}
