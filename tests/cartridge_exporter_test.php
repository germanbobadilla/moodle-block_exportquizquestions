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
 */
#[\PHPUnit\Framework\Attributes\CoversClass(cartridge_exporter::class)]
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
        foreach (
            [
            ['multichoice', 'one_of_four'],
            ['multichoice', 'two_of_four'],
            ['truefalse', 'true'],
            ['shortanswer', 'frogtoad'],
            ['numerical', 'pi'],
            ['essay', 'editor'],
            ['match', 'foursubq'],
            ] as [$qtype, $which]
        ) {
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
