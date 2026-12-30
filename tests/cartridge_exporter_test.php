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
 * Tests for the IMS Common Cartridge export.
 *
 * @package    block_exportquizquestions
 * @copyright  2026 German Bobadilla, MA
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \block_exportquizquestions\cartridge_exporter
 * @covers     \block_exportquizquestions\choice_settings
 * @covers     \block_exportquizquestions\observer
 */
final class cartridge_exporter_test extends \advanced_testcase {
    /** QTI 1.2 namespace used in assessment files. */
    private const NS_QTI = 'http://www.imsglobal.org/xsd/ims_qtiasiv1p2';

    /** Content packaging namespace used in the manifest. */
    private const NS_CP = 'http://www.imsglobal.org/xsd/imsccv1p1/imscp_v1p1';

    /**
     * Load the libraries the tests need.
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        parent::setUpBeforeClass();
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
    }

    /**
     * Every supported question type is converted, other types are left out, and the files
     * pass core's Common Cartridge 1.1 schemas.
     */
    public function test_build_converts_supported_types(): void {
        global $CFG;
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module(
            'quiz',
            ['course' => $course->id, 'name' => 'Unit 1 Quiz', 'attempts' => 2, 'timelimit' => 600]
        );
        $category = $this->create_category($course);
        $types = [
            ['multichoice', 'one_of_four'],
            ['multichoice', 'two_of_four'],
            ['truefalse', 'true'],
            ['shortanswer', 'frogtoad'],
            ['numerical', 'pi'],
            ['essay', 'editor'],
            ['match', 'foursubq'],
        ];
        foreach ($types as [$qtype, $which]) {
            $this->add_question($quiz, $category, $qtype, $which);
        }

        $exporter = new cartridge_exporter($course, false);
        $dir = $this->extract($exporter->build($this->cms($course)));
        $cmid = (int) $quiz->cmid;

        $this->assertSame(['match' => 1], $exporter->get_skipped());

        $manifest = $this->load($dir . '/imsmanifest.xml');
        $this->assert_valid($manifest, $CFG->dirroot . '/backup/cc/schemas11/cc11libxml2validator.xsd');
        $resources = $manifest->getElementsByTagNameNS(self::NS_CP, 'resource');
        $this->assertSame(1, $resources->length);
        $this->assertSame('imsqti_xmlv1p2/imscc_xmlv1p1/assessment', $resources->item(0)->getAttribute('type'));

        $assessment = $this->load($dir . '/quiz_' . $cmid . '/assessment.xml');
        $this->assert_valid($assessment, $CFG->dirroot . '/backup/cc/schemas11/ccv1p1_qtiasiv1p2p1_v1p0.xsd');
        $xpath = $this->xpath($assessment);
        $this->assertSame('Unit 1 Quiz', $xpath->evaluate('string(/q:questestinterop/q:assessment/@title)'));
        $this->assertSame('2', $this->assessment_field($xpath, 'cc_maxattempts'));
        $this->assertSame('10', $this->assessment_field($xpath, 'qmd_timelimit'));

        $profiles = [];
        foreach ($xpath->query('//q:item//q:qtimetadatafield[q:fieldlabel="cc_profile"]/q:fieldentry') as $entry) {
            $profiles[] = $entry->nodeValue;
        }
        sort($profiles);
        $this->assertSame([
            'cc.essay.v0p1',
            'cc.fib.v0p1',
            'cc.fib.v0p1',
            'cc.multiple_choice.v0p1',
            'cc.multiple_response.v0p1',
            'cc.true_false.v0p1',
        ], $profiles);

        // The short answer keeps only its fully correct answer, "frog", as an exact match.
        $fib = '//q:item[.//q:fieldentry="cc.fib.v0p1"][.//q:varequal="frog"]';
        $this->assertSame(1, $xpath->query($fib)->length);
        $this->assertSame(0, $xpath->query($fib . '//q:varequal[.="toad" or .="*"]/../../q:setvar')->length);
    }

    /**
     * Each quiz's assessment holds only the questions that quiz uses.
     */
    public function test_build_keeps_each_quiz_to_its_own_questions(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $category = $this->create_category($course);
        $quiz1 = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'name' => 'Quiz 1']);
        $quiz2 = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'name' => 'Quiz 2']);
        $q1 = $this->add_question($quiz1, $category, 'truefalse', 'true');
        $q2 = $this->add_question($quiz2, $category, 'multichoice', 'one_of_four');
        $q3 = $this->add_question($quiz2, $category, 'essay', 'editor');
        // In the bank, but in neither quiz.
        $this->getDataGenerator()->get_plugin_generator('core_question')->create_question(
            'truefalse',
            'true',
            ['category' => $category->id]
        );

        $dir = $this->extract((new cartridge_exporter($course, false))->build($this->cms($course)));

        $this->assertSame(['q' . $q1->id], $this->item_idents($dir . '/quiz_' . $quiz1->cmid . '/assessment.xml'));
        $this->assertSame(
            ['q' . $q2->id, 'q' . $q3->id],
            $this->item_idents($dir . '/quiz_' . $quiz2->cmid . '/assessment.xml')
        );
    }

    /**
     * A quiz with no supported question is left out, and exporting only such quizzes fails.
     */
    public function test_build_leaves_out_quizzes_without_supported_questions(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $category = $this->create_category($course);
        $matching = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'name' => 'Matching']);
        $this->add_question($matching, $category, 'match', 'foursubq');

        try {
            (new cartridge_exporter($course, false))->build($this->cms($course));
            $this->fail('Expected an exception when no quiz has a supported question.');
        } catch (\moodle_exception $e) {
            $this->assertSame('errornocartridgequestions', $e->errorcode);
        }

        $other = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'name' => 'Other']);
        $this->add_question($other, $category, 'truefalse', 'true');
        $dir = $this->extract((new cartridge_exporter($course, false))->build($this->cms($course)));
        $this->assertFileDoesNotExist($dir . '/quiz_' . $matching->cmid . '/assessment.xml');
        $this->assertFileExists($dir . '/quiz_' . $other->cmid . '/assessment.xml');
    }

    /**
     * A cartridge restored with core's own importer brings back how the choices are shown.
     */
    public function test_restored_questions_keep_choice_settings(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $category = $this->create_category($course);
        $expected = [];
        foreach ([['none', 0, 0], ['ABCD', 1, 1], ['abc', 0, 1], ['iii', 1, 0]] as $i => [$numbering, $instruction, $shuffle]) {
            $question = $this->add_question($quiz, $category, 'multichoice', $i % 2 ? 'two_of_four' : 'one_of_four');
            $DB->set_field('question', 'name', "Question $i", ['id' => $question->id]);
            $DB->set_field('question', 'questiontext', "<p>What is $i?</p>", ['id' => $question->id]);
            $options = $DB->get_record('qtype_multichoice_options', ['questionid' => $question->id], '*', MUST_EXIST);
            $options->answernumbering = $numbering;
            $options->showstandardinstruction = $instruction;
            $options->shuffleanswers = $shuffle;
            $DB->update_record('qtype_multichoice_options', $options);
            \question_bank::notify_question_edited($question->id);
            $expected["Question $i"] = "$numbering/$instruction/$shuffle/4";
        }
        // Marks set in the quiz, a maximum grade of its own, and shuffled questions.
        $this->add_question($quiz, $category, 'essay', 'editor');
        foreach ([1 => 2, 2 => 1, 3 => 0.5, 4 => 1, 5 => 4] as $slot => $mark) {
            $DB->set_field('quiz_slots', 'maxmark', $mark, ['quizid' => $quiz->id, 'slot' => $slot]);
        }
        $DB->set_field('quiz', 'grade', 100, ['id' => $quiz->id]);
        $DB->set_field('quiz_sections', 'shufflequestions', 1, ['quizid' => $quiz->id]);
        $path = (new cartridge_exporter($course, false))->build($this->cms($course));

        // Into a course that has a question of its own, which must not change.
        $target = $this->getDataGenerator()->create_course();
        $own = $this->getDataGenerator()->get_plugin_generator('core_question')
            ->create_question('multichoice', 'one_of_four', ['category' => $this->create_category($target)->id]);
        $before = $DB->get_record('qtype_multichoice_options', ['questionid' => $own->id]);

        $folder = 'block_exportquizquestions_cc';
        get_file_packer('application/zip')->extract_to_pathname($path, $CFG->tempdir . '/backup/' . $folder);
        $rc = new \restore_controller(
            $folder,
            $target->id,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            get_admin()->id,
            \backup::TARGET_EXISTING_ADDING
        );
        $this->assertEquals(\backup::STATUS_REQUIRE_CONV, $rc->get_status());
        // Core's importer reads its templates relative to this folder, where restore.php runs.
        $cwd = getcwd();
        chdir($CFG->dirroot . '/backup');
        $rc->convert();
        chdir($cwd);
        // Warnings are fine (the restore page lets the user go on), errors are not.
        $rc->execute_precheck();
        $this->assertArrayNotHasKey('errors', $rc->get_precheck_results());
        $rc->execute_plan();
        $rc->destroy();

        $questions = $DB->get_records_sql(
            "SELECT q.id, q.name, q.questiontext, o.answernumbering, o.showstandardinstruction, o.shuffleanswers
               FROM {quiz} qz
               JOIN {quiz_slots} s ON s.quizid = qz.id
               JOIN {question_references} qr ON qr.itemid = s.id AND qr.component = 'mod_quiz' AND qr.questionarea = 'slot'
               JOIN {question_versions} qv ON qv.questionbankentryid = qr.questionbankentryid
               JOIN {question} q ON q.id = qv.questionid
               JOIN {qtype_multichoice_options} o ON o.questionid = q.id
              WHERE qz.course = ?",
            [$target->id]
        );
        $actual = [];
        foreach ($questions as $question) {
            $actual[$question->name] = implode('/', [$question->answernumbering, $question->showstandardinstruction,
                $question->shuffleanswers, $DB->count_records('question_answers', ['question' => $question->id])]);
            // The settings' tag is gone and the text is as it was.
            $this->assertMatchesRegularExpression('~^<p>What is \d\?</p>$~', $question->questiontext);
        }
        ksort($actual);
        $this->assertSame($expected, $actual);
        $restored = $DB->get_record('quiz', ['course' => $target->id], '*', MUST_EXIST);
        $this->assertEquals(8.5, $restored->sumgrades);
        $this->assertEquals(100, $restored->grade);
        $this->assertEquals([2, 1, 0.5, 1, 4], array_map(
            'floatval',
            array_values($DB->get_records_menu('quiz_slots', ['quizid' => $restored->id], 'slot', 'slot, maxmark'))
        ));
        $this->assertEquals(1, $DB->get_field('quiz_sections', 'shufflequestions', ['quizid' => $restored->id]));
        $gradeitem = \grade_item::fetch(['itemmodule' => 'quiz', 'iteminstance' => $restored->id, 'itemnumber' => 0]);
        $this->assertEquals(100, $gradeitem->grademax);
        $like = $DB->sql_like('questiontext', '?');
        $this->assertFalse($DB->record_exists_select('question', $like, ['%block_exportquizquestions-%']));
        $this->assertEquals($before, $DB->get_record('qtype_multichoice_options', ['questionid' => $own->id]));
    }

    /**
     * Create a question category where the course's questions live (course context on 4.5,
     * a question bank activity on 5.x).
     *
     * @param \stdClass $course The course.
     * @return \stdClass The category.
     */
    private function create_category(\stdClass $course): \stdClass {
        $context = quiz_question_set::resolve_bank_context($course);
        return $this->getDataGenerator()->get_plugin_generator('core_question')
            ->create_question_category(['contextid' => $context->id]);
    }

    /**
     * Create a question and add it to a quiz.
     *
     * @param \stdClass $quiz The quiz.
     * @param \stdClass $category The question category.
     * @param string $qtype The question type.
     * @param string $which The question type's test data name.
     * @return \stdClass The question.
     */
    private function add_question(\stdClass $quiz, \stdClass $category, string $qtype, string $which): \stdClass {
        $question = $this->getDataGenerator()->get_plugin_generator('core_question')
            ->create_question($qtype, $which, ['category' => $category->id]);
        quiz_add_quiz_question($question->id, $quiz);
        return $question;
    }

    /**
     * The course's quizzes, in course order.
     *
     * @param \stdClass $course The course.
     * @return \cm_info[]
     */
    private function cms(\stdClass $course): array {
        return array_values(get_fast_modinfo($course->id)->get_instances_of('quiz'));
    }

    /**
     * Extract a package into a new temporary folder.
     *
     * @param string $path The .imscc file.
     * @return string The folder.
     */
    private function extract(string $path): string {
        $dir = make_request_directory();
        $this->assertNotFalse(get_file_packer('application/zip')->extract_to_pathname($path, $dir));
        return $dir;
    }

    /**
     * Load an XML file.
     *
     * @param string $path The file.
     * @return \DOMDocument
     */
    private function load(string $path): \DOMDocument {
        $this->assertFileExists($path);
        $doc = new \DOMDocument();
        $this->assertTrue($doc->load($path));
        return $doc;
    }

    /**
     * An XPath for a QTI document, with the QTI namespace as "q".
     *
     * @param \DOMDocument $doc The document.
     * @return \DOMXPath
     */
    private function xpath(\DOMDocument $doc): \DOMXPath {
        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('q', self::NS_QTI);
        return $xpath;
    }

    /**
     * Read one of the assessment's metadata fields.
     *
     * @param \DOMXPath $xpath XPath for the assessment.
     * @param string $label The field label.
     * @return string The field value.
     */
    private function assessment_field(\DOMXPath $xpath, string $label): string {
        return $xpath->evaluate('string(/q:questestinterop/q:assessment/q:qtimetadata/q:qtimetadatafield' .
            '[q:fieldlabel="' . $label . '"]/q:fieldentry)');
    }

    /**
     * The idents of an assessment's items, in order.
     *
     * @param string $path The assessment file.
     * @return string[]
     */
    private function item_idents(string $path): array {
        $idents = [];
        foreach ($this->xpath($this->load($path))->query('//q:item/@ident') as $ident) {
            $idents[] = $ident->nodeValue;
        }
        return $idents;
    }

    /**
     * Assert a document passes an XML schema.
     *
     * @param \DOMDocument $doc The document.
     * @param string $schema The schema file.
     */
    private function assert_valid(\DOMDocument $doc, string $schema): void {
        $previous = libxml_use_internal_errors(true);
        $valid = $doc->schemaValidate($schema);
        $errors = array_map(function (\LibXMLError $error) {
            return trim($error->message) . ' (line ' . $error->line . ')';
        }, libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $this->assertTrue($valid, implode("\n", $errors));
    }
}
