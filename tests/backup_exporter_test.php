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
     * The backup holds only the chosen quiz, the question it uses and its random pool, and
     * restores into a new course with the quiz's settings and only those questions.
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
        \mod_quiz\quiz_settings::create($chosen->id)->get_structure()->add_random_questions(0, 1, [
            'filter' => [
                'category' => [
                    'jointype' => 1,
                    'values' => [$pool->id],
                    'filteroptions' => ['includesubcategories' => false],
                ],
            ],
        ]);

        $modinfo = get_fast_modinfo($course);
        $path = (new backup_exporter($course))->build([$modinfo->get_cm($chosen->cmid)]);

        // Nothing is left in the course's backup area.
        $this->assertEmpty(get_file_storage()->get_area_files(
            \context_course::instance($course->id)->id,
            'backup',
            'course',
            false,
            'id',
            false
        ));

        $folder = 'block_exportquizquestions_test';
        $dir = $CFG->tempdir . '/backup/' . $folder;
        $this->assertNotFalse(get_file_packer('application/vnd.moodle.backup')->extract_to_pathname($path, $dir));

        // Only the chosen quiz is in it (plus its question bank activity on Moodle 5.0 and later).
        $activities = array_values(array_diff(scandir($dir . '/activities'), ['.', '..']));
        $this->assertContains('quiz_' . $chosen->cmid, $activities);
        $this->assertNotContains('quiz_' . $other->cmid, $activities);
        $this->assertCount(0, array_filter($activities, fn($name) => !preg_match('/^(quiz|qbank)_/', $name)));

        // One question from the bank, and the whole pool.
        $doc = new \DOMDocument();
        $this->assertTrue($doc->load($dir . '/questions.xml'));
        $counts = [];
        foreach ($doc->getElementsByTagName('question_category') as $category) {
            $name = $category->getElementsByTagName('name')->item(0)->textContent;
            $counts[$name] = $category->getElementsByTagName('question_bank_entry')->length;
        }
        $this->assertSame(1, $counts['Bank']);
        $this->assertSame(3, $counts['Pool']);
        $this->assertSame(4, array_sum($counts));

        // Restore into a new course.
        $newcourseid = \restore_dbops::create_new_course('Restored', 'RESTORED', $course->category);
        $rc = new \restore_controller(
            $folder,
            $newcourseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            get_admin()->id,
            \backup::TARGET_NEW_COURSE
        );
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();

        $restored = $DB->get_record('quiz', ['course' => $newcourseid], '*', MUST_EXIST);
        $this->assertSame('Chosen quiz', $restored->name);
        $this->assertEquals(1800, $restored->timelimit);
        $this->assertEquals(3, $restored->attempts);
        $this->assertEquals(QUIZ_ATTEMPTLAST, $restored->grademethod);
        $this->assertEquals(2, $restored->questionsperpage);
        $this->assertEquals(2, $DB->count_records('quiz_slots', ['quizid' => $restored->id]));
        $this->assertFalse($DB->record_exists('quiz', ['course' => $newcourseid, 'name' => 'Other quiz']));

        // The new course has its own copy of the four questions, and its quiz uses them.
        $newcontext = \context_course::instance($newcourseid);
        $insidesql = "(x.id = :ctxid OR x.path LIKE :ctxpath)";
        $params = ['ctxid' => $newcontext->id, 'ctxpath' => $newcontext->path . '/%', 'quizid' => $restored->id];
        $this->assertEquals(4, $DB->count_records_sql(
            "SELECT COUNT(1)
               FROM {question_bank_entries} qbe
               JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
               JOIN {context} x ON x.id = qc.contextid
              WHERE $insidesql",
            $params
        ));
        $this->assertEquals(1, $DB->count_records_sql(
            "SELECT COUNT(1)
               FROM {question_references} qr
               JOIN {quiz_slots} s ON s.id = qr.itemid
               JOIN {question_bank_entries} qbe ON qbe.id = qr.questionbankentryid
               JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
               JOIN {context} x ON x.id = qc.contextid
              WHERE qr.component = 'mod_quiz' AND s.quizid = :quizid AND $insidesql",
            $params
        ));
        $this->assertEquals(1, $DB->count_records_sql(
            "SELECT COUNT(1)
               FROM {question_set_references} qsr
               JOIN {quiz_slots} s ON s.id = qsr.itemid
               JOIN {context} x ON x.id = qsr.questionscontextid
              WHERE qsr.component = 'mod_quiz' AND s.quizid = :quizid AND $insidesql",
            $params
        ));
    }
}
