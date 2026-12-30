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
 * Builds an IMS Common Cartridge 1.1 package from a set of quizzes.
 *
 * @package    block_exportquizquestions
 * @copyright  2026 German Bobadilla, MA
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_exportquizquestions;

/**
 * Builds an IMS Common Cartridge 1.1 (.imscc) package from a set of quizzes.
 *
 * Each quiz becomes one QTI 1.2 assessment holding only the questions that quiz uses (found
 * with quiz_question_set::analyse(), so nothing in the question bank is created or changed).
 * Common Cartridge only defines six question types, so Moodle questions are mapped as follows
 * and every other type is left out:
 *
 * - multichoice (one answer)        => cc.multiple_choice.v0p1
 * - multichoice (several answers)   => cc.multiple_response.v0p1
 * - truefalse                       => cc.true_false.v0p1
 * - shortanswer, numerical          => cc.fib.v0p1 (fully correct, exact answers only)
 * - essay                           => cc.essay.v0p1
 *
 * The XML follows the CC 1.1 profile of QTI 1.2.1 (backup/cc/schemas11 in core), and is laid
 * out so core's own Common Cartridge importer (backup/cc/entity11.quiz.class.php) restores it
 * as Moodle quizzes. Images used in question text and feedback are copied into the package as
 * webcontent resources and linked with $IMS-CC-FILEBASE$.
 *
 * @package    block_exportquizquestions
 * @copyright  2026 German Bobadilla, MA
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class cartridge_exporter {
    /** Content packaging namespace for Common Cartridge 1.1 manifests. */
    private const NS_CP = 'http://www.imsglobal.org/xsd/imsccv1p1/imscp_v1p1';
    /** LOM namespace for manifest-level metadata. */
    private const NS_LOM = 'http://ltsc.ieee.org/xsd/imsccv1p1/LOM/manifest';
    /** QTI 1.2 ASI namespace for assessments. */
    private const NS_QTI = 'http://www.imsglobal.org/xsd/ims_qtiasiv1p2';
    /** XML Schema instance namespace. */
    private const NS_XSI = 'http://www.w3.org/2001/XMLSchema-instance';
    /** Resource type for a CC 1.1 assessment. */
    private const TYPE_ASSESSMENT = 'imsqti_xmlv1p2/imscc_xmlv1p1/assessment';
    /** Identifier of the single response every exported item uses. */
    private const RESPONSE = 'response1';
    /** Identifier of an item's general feedback block. */
    private const GENERAL_FEEDBACK = 'general_fb';

    /** @var \stdClass The course the quizzes belong to. */
    private \stdClass $course;

    /** @var bool Whether random slots contribute their whole source pool. See quiz_question_set::analyse(). */
    private bool $expandrandom;

    /** @var array Package path => stored_file or [string content], as zip_packer takes them. */
    private array $files = [];

    /** @var array Stored file id => ['ident' => manifest identifier, 'path' => package path]. */
    private array $webresources = [];

    /** @var array Manifest identifiers of the web resources the quiz being built uses. */
    private array $currentdeps = [];

    /** @var array Moodle question type => number of questions left out because of it. */
    private array $skipped = [];

    /**
     * Constructor.
     *
     * @param \stdClass $course The course the quizzes belong to.
     * @param bool $expandrandom Whether random slots contribute every question they could draw
     *             (true), or one representative question per slot (false).
     */
    public function __construct(\stdClass $course, bool $expandrandom) {
        $this->course = $course;
        $this->expandrandom = $expandrandom;
    }

    /**
     * Build the package and write it to a temporary file.
     *
     * Quizzes that end up with no supported questions are left out of the package.
     *
     * @param \cm_info[] $cms The quizzes to include, in the order they should appear.
     * @return string Path of the temporary .imscc file. The caller sends and deletes it.
     * @throws \moodle_exception If none of the quizzes has a supported question.
     */
    public function build(array $cms): string {
        global $CFG;

        require_once($CFG->dirroot . '/question/engine/bank.php');

        $assessments = [];
        foreach ($cms as $cm) {
            $assessment = $this->build_assessment($cm);
            if ($assessment !== null) {
                $assessments[] = $assessment;
            }
        }
        if (!$assessments) {
            throw new \moodle_exception('errornocartridgequestions', 'block_exportquizquestions');
        }

        $this->files['imsmanifest.xml'] = [$this->build_manifest($assessments)];

        $path = make_request_directory() . '/cartridge.imscc';
        $packer = get_file_packer('application/zip');
        if (!$packer->archive_to_pathname($this->files, $path)) {
            throw new \moodle_exception('errorcartridge', 'block_exportquizquestions');
        }
        return $path;
    }

    /**
     * Questions that were left out because Common Cartridge has no matching type.
     *
     * @return array Moodle question type => count.
     */
    public function get_skipped(): array {
        return $this->skipped;
    }

    /**
     * Build one quiz's assessment.xml and add it to the package.
     *
     * @param \cm_info $cm The quiz.
     * @return array|null With 'ident', 'title', 'path' and 'deps', or null if the quiz has no
     *                    supported questions.
     */
    private function build_assessment(\cm_info $cm): ?array {
        global $DB;

        $quiz = $DB->get_record('quiz', ['id' => $cm->instance], 'id, attempts, timelimit, grade', MUST_EXIST);
        $marks = $this->slot_marks($cm);
        $shuffle = $DB->record_exists('quiz_sections', ['quizid' => $quiz->id, 'shufflequestions' => 1]);
        $analysis = quiz_question_set::analyse($cm, $this->expandrandom);
        $this->currentdeps = [];

        $doc = new \DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $root = $doc->createElementNS(self::NS_QTI, 'questestinterop');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', self::NS_XSI);
        $root->setAttributeNS(self::NS_XSI, 'xsi:schemaLocation', self::NS_QTI .
            ' http://www.imsglobal.org/profile/cc/ccv1p1/ccv1p1_qtiasiv1p2p1_v1p0.xsd');
        $doc->appendChild($root);

        $title = $cm->get_formatted_name();
        $assessment = $this->el($root, 'assessment', ['ident' => 'QUIZ_' . $cm->id, 'title' => $title]);
        $meta = $this->el($assessment, 'qtimetadata');
        $this->field($meta, 'cc_profile', 'cc.exam.v0p1');
        $this->field($meta, 'qmd_assessmenttype', 'Examination');
        $this->field($meta, 'qmd_scoretype', 'Percentage');
        $this->field($meta, 'qmd_feedbackpermitted', 'Yes');
        $this->field($meta, 'qmd_hintspermitted', 'No');
        $this->field($meta, 'qmd_solutionspermitted', 'No');
        $minutes = (int) floor((int) $quiz->timelimit / 60);
        if ($minutes > 0) {
            $this->field($meta, 'qmd_timelimit', (string) $minutes);
        }
        // CC 1.1 only allows 1 to 5 attempts, or "unlimited".
        $attempts = (int) $quiz->attempts;
        $this->field($meta, 'cc_maxattempts', ($attempts >= 1 && $attempts <= 5) ? (string) $attempts : 'unlimited');

        $section = $this->el($assessment, 'section', ['ident' => 'root_section']);
        $count = 0;
        foreach (array_keys($analysis['questionids']) as $questionid) {
            $question = \question_bank::load_question_data($questionid);
            // Marks belong to the quiz, not the question. Questions from a random slot keep their own.
            $mark = $marks[(int) $question->questionbankentryid] ?? (float) $question->defaultmark;
            $question->questiontext = choice_settings::add_marks_to(
                $this->html(
                    $question->questiontext,
                    (int) $question->questiontextformat,
                    $question,
                    'questiontext',
                    (int) $question->id
                ),
                $mark,
                (float) $quiz->grade,
                $shuffle
            );
            $question->questiontextformat = FORMAT_HTML;
            if ($this->add_item($section, $question, $mark)) {
                $count++;
            } else {
                $this->skipped[$question->qtype] = ($this->skipped[$question->qtype] ?? 0) + 1;
            }
        }
        if ($count === 0) {
            return null;
        }

        $path = 'quiz_' . $cm->id . '/assessment.xml';
        $this->files[$path] = [$doc->saveXML()];
        return [
            'ident' => 'RES_QUIZ_' . $cm->id,
            'title' => $title,
            'path' => $path,
            'deps' => array_keys($this->currentdeps),
        ];
    }

    /**
     * The marks each question chosen by hand has in a quiz.
     *
     * @param \cm_info $cm The quiz.
     * @return float[] Question bank entry id => marks.
     */
    private function slot_marks(\cm_info $cm): array {
        global $DB;
        return array_map('floatval', $DB->get_records_sql_menu(
            "SELECT qr.questionbankentryid, s.maxmark
               FROM {quiz_slots} s
               JOIN {question_references} qr ON qr.itemid = s.id
                    AND qr.component = 'mod_quiz' AND qr.questionarea = 'slot'
              WHERE s.quizid = ?",
            [$cm->instance]
        ));
    }

    /**
     * Add one question to an assessment section, if Common Cartridge supports its type.
     *
     * @param \DOMElement $section The assessment's section.
     * @param \stdClass $question Question data from question_bank::load_question_data(), with its
     *             text already turned into HTML for the package.
     * @param float $mark The question's marks in the quiz.
     * @return bool Whether the question was added.
     */
    private function add_item(\DOMElement $section, \stdClass $question, float $mark): bool {
        $answers = array_values((array) ($question->options->answers ?? []));

        switch ($question->qtype) {
            case 'multichoice':
                if (count($answers) < 2) {
                    return false;
                }
                $single = !empty($question->options->single);
                $profile = $single ? 'cc.multiple_choice.v0p1' : 'cc.multiple_response.v0p1';
                break;
            case 'truefalse':
                $profile = 'cc.true_false.v0p1';
                break;
            case 'shortanswer':
            case 'numerical':
                $answers = array_values(array_filter($answers, function ($answer) {
                    return trim($answer->answer) !== '' && strpos($answer->answer, '*') === false;
                }));
                if (!array_filter($answers, [self::class, 'is_fully_correct'])) {
                    // Wildcard-only or partial-credit-only answers cannot be expressed as an
                    // exact fill-in-the-blank match.
                    return false;
                }
                $profile = 'cc.fib.v0p1';
                break;
            case 'essay':
                $profile = 'cc.essay.v0p1';
                break;
            default:
                return false;
        }

        $item = $this->el($section, 'item', ['ident' => 'q' . $question->id, 'title' => $question->name]);
        $meta = $this->el($this->el($item, 'itemmetadata'), 'qtimetadata');
        $this->field($meta, 'cc_profile', $profile);
        // CC weighting is a whole number from 1 to 99.
        $this->field($meta, 'cc_weighting', (string) max(1, min(99, (int) round($mark))));
        $this->field($meta, 'qmd_scoringpermitted', 'Yes');
        $this->field($meta, 'qmd_computerscored', $question->qtype === 'essay' ? 'No' : 'Yes');

        $presentation = $this->el($item, 'presentation');
        $text = $question->questiontext;
        if ($question->qtype === 'multichoice') {
            // Applied and removed by this plugin when the cartridge is restored.
            $text = choice_settings::add_to($text, $question->options);
        }
        $this->mattext($this->el($presentation, 'material'), $text);

        $resprocessing = $this->el($item, 'resprocessing');
        $outcomes = $this->el($resprocessing, 'outcomes');
        $this->el($outcomes, 'decvar', ['varname' => 'SCORE', 'vartype' => 'Decimal',
            'minvalue' => '0', 'maxvalue' => '100']);

        // Feedback texts, keyed by ident, written as itemfeedback after resprocessing.
        $feedback = [];
        $general = $this->html(
            $question->generalfeedback ?? '',
            (int) ($question->generalfeedbackformat ?? FORMAT_HTML),
            $question,
            'generalfeedback',
            (int) $question->id
        );
        if (trim(strip_tags($general, '<img>')) !== '') {
            // Core's importer reads every continue="Yes" condition's feedback as general feedback.
            $condition = $this->el($resprocessing, 'respcondition', ['title' => 'General feedback', 'continue' => 'Yes']);
            $this->el($this->el($condition, 'conditionvar'), 'other');
            $this->el($condition, 'displayfeedback', ['feedbacktype' => 'Response', 'linkrefid' => self::GENERAL_FEEDBACK]);
            $feedback[self::GENERAL_FEEDBACK] = $general;
        }

        switch ($question->qtype) {
            case 'multichoice':
                $this->add_choices($presentation, $resprocessing, $question, $answers, $single, $feedback);
                break;
            case 'truefalse':
                $this->add_truefalse($presentation, $resprocessing, $question, $feedback);
                break;
            case 'shortanswer':
            case 'numerical':
                $this->add_fib($presentation, $resprocessing, $question, $answers, $feedback);
                break;
            case 'essay':
                $rows = (int) ($question->options->responsefieldlines ?? 0);
                $responsestr = $this->el($presentation, 'response_str', ['ident' => self::RESPONSE, 'rcardinality' => 'Single']);
                $this->el($responsestr, 'render_fib', ['rows' => (string) ($rows > 0 ? $rows : 15)]);
                // An essay is graded by hand, but resprocessing must still hold one condition.
                if (!isset($feedback[self::GENERAL_FEEDBACK])) {
                    $condition = $this->el($resprocessing, 'respcondition', ['continue' => 'No']);
                    $this->el($this->el($condition, 'conditionvar'), 'other');
                }
                break;
        }

        foreach ($feedback as $ident => $html) {
            $itemfeedback = $this->el($item, 'itemfeedback', ['ident' => $ident]);
            $this->mattext($this->el($this->el($itemfeedback, 'flow_mat'), 'material'), $html);
        }
        return true;
    }

    /**
     * Add a multiple choice or multiple response question's choices and scoring.
     *
     * Common Cartridge scores choices all-or-nothing, so partial credit is not carried over:
     * with one answer, the highest-scoring choices are correct; with several, every choice
     * worth more than zero must be selected and every other choice left unselected.
     *
     * @param \DOMElement $presentation The item's presentation.
     * @param \DOMElement $resprocessing The item's resprocessing.
     * @param \stdClass $question The question data.
     * @param array $answers The question's answers.
     * @param bool $single Whether only one choice can be selected.
     * @param array $feedback Feedback texts by ident, added to.
     */
    private function add_choices(
        \DOMElement $presentation,
        \DOMElement $resprocessing,
        \stdClass $question,
        array $answers,
        bool $single,
        array &$feedback
    ): void {
        $responselid = $this->el($presentation, 'response_lid', ['ident' => self::RESPONSE,
            'rcardinality' => $single ? 'Single' : 'Multiple']);
        $renderchoice = $this->el(
            $responselid,
            'render_choice',
            ['shuffle' => !empty($question->options->shuffleanswers) ? 'Yes' : 'No']
        );
        foreach ($answers as $answer) {
            $label = $this->el($renderchoice, 'response_label', ['ident' => 'a' . $answer->id]);
            $this->mattext(
                $this->el($label, 'material'),
                $this->html($answer->answer, (int) $answer->answerformat, $question, 'answer', (int) $answer->id)
            );
        }

        $best = max(array_map(function ($answer) {
            return (float) $answer->fraction;
        }, $answers));

        if (!$single) {
            // One condition scores the whole response; core's importer reads the correct choices
            // from its varequal case="Yes" elements that are not inside a <not>.
            $condition = $this->el($resprocessing, 'respcondition', ['title' => 'Correct', 'continue' => 'Yes']);
            $and = $this->el($this->el($condition, 'conditionvar'), 'and');
            foreach ($answers as $answer) {
                if ((float) $answer->fraction > 0) {
                    $this->el($and, 'varequal', ['respident' => self::RESPONSE, 'case' => 'Yes'], 'a' . $answer->id);
                } else {
                    $this->el(
                        $this->el($and, 'not'),
                        'varequal',
                        ['respident' => self::RESPONSE, 'case' => 'Yes'],
                        'a' . $answer->id
                    );
                }
            }
            $this->el($condition, 'setvar', ['varname' => 'SCORE', 'action' => 'Set'], '100');
        }

        foreach ($answers as $answer) {
            $correct = $single && $best > 0 && (float) $answer->fraction >= $best;
            $text = $this->html(
                $answer->feedback ?? '',
                (int) ($answer->feedbackformat ?? FORMAT_HTML),
                $question,
                'answerfeedback',
                (int) $answer->id
            );
            $hasfeedback = trim(strip_tags($text, '<img>')) !== '';
            if (!$correct && !$hasfeedback) {
                continue;
            }
            $condition = $this->el($resprocessing, 'respcondition', ['continue' => 'No']);
            $this->el(
                $this->el($condition, 'conditionvar'),
                'varequal',
                ['respident' => self::RESPONSE],
                'a' . $answer->id
            );
            if ($correct) {
                $this->el($condition, 'setvar', ['varname' => 'SCORE', 'action' => 'Set'], '100');
            }
            if ($hasfeedback) {
                $ident = 'a' . $answer->id . '_fb';
                $this->el($condition, 'displayfeedback', ['feedbacktype' => 'Response', 'linkrefid' => $ident]);
                $feedback[$ident] = $text;
            }
        }
    }

    /**
     * Add a true/false question's two choices and scoring.
     *
     * @param \DOMElement $presentation The item's presentation.
     * @param \DOMElement $resprocessing The item's resprocessing.
     * @param \stdClass $question The question data.
     * @param array $feedback Feedback texts by ident, added to.
     */
    private function add_truefalse(
        \DOMElement $presentation,
        \DOMElement $resprocessing,
        \stdClass $question,
        array &$feedback
    ): void {
        $answers = $question->options->answers;
        $choices = [
            'true' => $answers[$question->options->trueanswer] ?? null,
            'false' => $answers[$question->options->falseanswer] ?? null,
        ];

        $responselid = $this->el($presentation, 'response_lid', ['ident' => self::RESPONSE, 'rcardinality' => 'Single']);
        $renderchoice = $this->el($responselid, 'render_choice');
        foreach (array_keys($choices) as $value) {
            $label = $this->el($renderchoice, 'response_label', ['ident' => $value]);
            $this->mattext($this->el($label, 'material'), get_string($value, 'qtype_truefalse'));
        }

        foreach ($choices as $value => $answer) {
            if ($answer === null) {
                continue;
            }
            $correct = (float) $answer->fraction > 0;
            $text = $this->html(
                $answer->feedback ?? '',
                (int) ($answer->feedbackformat ?? FORMAT_HTML),
                $question,
                'answerfeedback',
                (int) $answer->id
            );
            $hasfeedback = trim(strip_tags($text, '<img>')) !== '';
            if (!$correct && !$hasfeedback) {
                continue;
            }
            $condition = $this->el($resprocessing, 'respcondition', ['continue' => 'No']);
            $this->el($this->el($condition, 'conditionvar'), 'varequal', ['respident' => self::RESPONSE], $value);
            if ($correct) {
                $this->el($condition, 'setvar', ['varname' => 'SCORE', 'action' => 'Set'], '100');
            }
            if ($hasfeedback) {
                $ident = $value . '_fb';
                $this->el($condition, 'displayfeedback', ['feedbacktype' => 'Response', 'linkrefid' => $ident]);
                $feedback[$ident] = $text;
            }
        }
    }

    /**
     * Add a fill-in-the-blank response and scoring for a short answer or numerical question.
     *
     * Every fully correct answer is accepted as an exact match. Other answers are kept only for
     * their feedback, and score nothing. Numerical tolerances and units are not carried over.
     *
     * @param \DOMElement $presentation The item's presentation.
     * @param \DOMElement $resprocessing The item's resprocessing.
     * @param \stdClass $question The question data.
     * @param array $answers The question's answers (without wildcards).
     * @param array $feedback Feedback texts by ident, added to.
     */
    private function add_fib(
        \DOMElement $presentation,
        \DOMElement $resprocessing,
        \stdClass $question,
        array $answers,
        array &$feedback
    ): void {
        $responsestr = $this->el($presentation, 'response_str', ['ident' => self::RESPONSE, 'rcardinality' => 'Single']);
        $renderfib = $this->el($responsestr, 'render_fib');
        $this->el($renderfib, 'response_label', ['ident' => 'answer1', 'rshuffle' => 'No']);

        $case = ($question->qtype === 'shortanswer' && !empty($question->options->usecase)) ? 'Yes' : 'No';

        // Core's importer takes the correct answers from the first condition that sets SCORE to
        // 100, so all of them go in one condition (several varequal elements match any of them).
        $condition = $this->el($resprocessing, 'respcondition', ['title' => 'Correct', 'continue' => 'No']);
        $conditionvar = $this->el($condition, 'conditionvar');
        $correctfeedback = [];
        foreach ($answers as $answer) {
            if (self::is_fully_correct($answer)) {
                $this->el($conditionvar, 'varequal', ['respident' => self::RESPONSE, 'case' => $case], trim($answer->answer));
                $text = $this->html(
                    $answer->feedback ?? '',
                    (int) ($answer->feedbackformat ?? FORMAT_HTML),
                    $question,
                    'answerfeedback',
                    (int) $answer->id
                );
                if (trim(strip_tags($text, '<img>')) !== '') {
                    $correctfeedback[] = $text;
                }
            }
        }
        $this->el($condition, 'setvar', ['varname' => 'SCORE', 'action' => 'Set'], '100');
        if ($correctfeedback) {
            $this->el($condition, 'displayfeedback', ['feedbacktype' => 'Response', 'linkrefid' => 'correct_fb']);
            $feedback['correct_fb'] = implode('', $correctfeedback);
        }

        foreach ($answers as $answer) {
            if (self::is_fully_correct($answer)) {
                continue;
            }
            $text = $this->html(
                $answer->feedback ?? '',
                (int) ($answer->feedbackformat ?? FORMAT_HTML),
                $question,
                'answerfeedback',
                (int) $answer->id
            );
            if (trim(strip_tags($text, '<img>')) === '') {
                continue;
            }
            $condition = $this->el($resprocessing, 'respcondition', ['continue' => 'No']);
            $this->el(
                $this->el($condition, 'conditionvar'),
                'varequal',
                ['respident' => self::RESPONSE, 'case' => $case],
                trim($answer->answer)
            );
            $ident = 'a' . $answer->id . '_fb';
            $this->el($condition, 'displayfeedback', ['feedbacktype' => 'Response', 'linkrefid' => $ident]);
            $feedback[$ident] = $text;
        }
    }

    /**
     * Whether an answer earns full marks.
     *
     * @param \stdClass $answer A question answer.
     * @return bool
     */
    private static function is_fully_correct(\stdClass $answer): bool {
        return (float) $answer->fraction >= 0.9999999;
    }

    /**
     * Build imsmanifest.xml.
     *
     * The organization nests the quizzes in one section under the root item, the same way core's
     * importer expects course sections and activities.
     *
     * @param array $assessments As returned by build_assessment().
     * @return string The manifest XML.
     */
    private function build_manifest(array $assessments): string {
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $manifest = $doc->createElementNS(self::NS_CP, 'manifest');
        $manifest->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:lomimscc', self::NS_LOM);
        $manifest->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', self::NS_XSI);
        $manifest->setAttribute('identifier', 'MANIFEST_' . $this->course->id . '_' . time());
        $manifest->setAttributeNS(
            self::NS_XSI,
            'xsi:schemaLocation',
            self::NS_CP . ' http://www.imsglobal.org/profile/cc/ccv1p1/ccv1p1_imscp_v1p2_v1p0.xsd ' .
            self::NS_LOM . ' http://www.imsglobal.org/profile/cc/ccv1p1/LOM/ccv1p1_lommanifest_v1p0.xsd'
        );
        $doc->appendChild($manifest);

        $metadata = $this->cp($manifest, 'metadata');
        $this->cp($metadata, 'schema', [], 'IMS Common Cartridge');
        $this->cp($metadata, 'schemaversion', [], '1.1.0');
        $lom = $metadata->appendChild($doc->createElementNS(self::NS_LOM, 'lomimscc:lom'));
        $general = $lom->appendChild($doc->createElementNS(self::NS_LOM, 'lomimscc:general'));
        $titlenode = $general->appendChild($doc->createElementNS(self::NS_LOM, 'lomimscc:title'));
        $string = $titlenode->appendChild($doc->createElementNS(self::NS_LOM, 'lomimscc:string'));
        $string->appendChild($doc->createTextNode(format_string(
            $this->course->fullname,
            true,
            ['context' => \context_course::instance($this->course->id)]
        )));

        $organization = $this->cp(
            $this->cp($manifest, 'organizations'),
            'organization',
            ['identifier' => 'ORG_1', 'structure' => 'rooted-hierarchy']
        );
        $rootitem = $this->cp($organization, 'item', ['identifier' => 'ROOT']);
        $sectionitem = $this->cp($rootitem, 'item', ['identifier' => 'SECTION_1']);
        $this->cp($sectionitem, 'title', [], get_string('cartridgesection', 'block_exportquizquestions'));
        foreach ($assessments as $assessment) {
            $item = $this->cp($sectionitem, 'item', ['identifier' => 'ITEM_' . $assessment['ident'],
                'identifierref' => $assessment['ident']]);
            $this->cp($item, 'title', [], $assessment['title']);
        }

        $resources = $this->cp($manifest, 'resources');
        foreach ($assessments as $assessment) {
            $resource = $this->cp($resources, 'resource', ['identifier' => $assessment['ident'],
                'type' => self::TYPE_ASSESSMENT]);
            $this->cp($resource, 'file', ['href' => $assessment['path']]);
            foreach ($assessment['deps'] as $dep) {
                $this->cp($resource, 'dependency', ['identifierref' => $dep]);
            }
        }
        foreach ($this->webresources as $webresource) {
            $resource = $this->cp($resources, 'resource', ['identifier' => $webresource['ident'],
                'type' => 'webcontent', 'href' => $webresource['path']]);
            $this->cp($resource, 'file', ['href' => $webresource['path']]);
        }

        return $doc->saveXML();
    }

    /**
     * Turn a question text into HTML for the package, with its embedded files copied in.
     *
     * @param string $text The text, as stored.
     * @param int $format The text's format (FORMAT_HTML, FORMAT_MOODLE, ...).
     * @param \stdClass $question The question the text belongs to.
     * @param string $filearea The question file area the text's files are in.
     * @param int $itemid The file area item id (question id or answer id).
     * @return string HTML.
     */
    private function html(string $text, int $format, \stdClass $question, string $filearea, int $itemid): string {
        if ($text === '') {
            return '';
        }
        $text = $this->rewrite_files($text, (int) $question->contextid, $filearea, $itemid);
        if ($format !== FORMAT_HTML) {
            $text = format_text($text, $format, ['noclean' => true, 'para' => false, 'filter' => false,
                'context' => \context_system::instance()]);
        }
        return $text;
    }

    /**
     * Copy the files a text embeds into the package, and point its links at the copies.
     *
     * @param string $text The text, with @@PLUGINFILE@@ links.
     * @param int $contextid The question's context id.
     * @param string $filearea The question file area.
     * @param int $itemid The file area item id.
     * @return string The text, linking to $IMS-CC-FILEBASE$ paths instead.
     */
    private function rewrite_files(string $text, int $contextid, string $filearea, int $itemid): string {
        if (strpos($text, '@@PLUGINFILE@@') === false) {
            return $text;
        }
        $files = get_file_storage()->get_area_files($contextid, 'question', $filearea, $itemid, 'filepath, filename', false);
        // Longest paths first, so one file's link is never replaced inside a longer one's.
        usort($files, function (\stored_file $a, \stored_file $b) {
            return strlen($b->get_filepath() . $b->get_filename()) - strlen($a->get_filepath() . $a->get_filename());
        });
        foreach ($files as $file) {
            $relative = $file->get_filepath() . $file->get_filename();
            $encoded = implode('/', array_map('rawurlencode', explode('/', $relative)));
            // Assessment files sit one folder down, so web resources are reached through "../".
            $target = '$IMS-CC-FILEBASE$../' . $this->add_web_resource($file);
            $text = str_replace(['@@PLUGINFILE@@' . $encoded, '@@PLUGINFILE@@' . $relative], $target, $text);
        }
        return $text;
    }

    /**
     * Add a file to the package as a webcontent resource (once), and note the current quiz uses it.
     *
     * @param \stored_file $file The file.
     * @return string The file's path in the package.
     */
    private function add_web_resource(\stored_file $file): string {
        $id = (int) $file->get_id();
        if (!isset($this->webresources[$id])) {
            $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $file->get_filename());
            $path = 'web_resources/' . $id . '/' . $name;
            $this->webresources[$id] = ['ident' => 'WR_' . $id, 'path' => $path];
            $this->files[$path] = $file;
        }
        $this->currentdeps[$this->webresources[$id]['ident']] = true;
        return $this->webresources[$id]['path'];
    }

    /**
     * Append a QTI element.
     *
     * @param \DOMNode $parent The parent element.
     * @param string $name The element name.
     * @param array $attributes Attribute name => value.
     * @param string|null $text Text content, escaped as needed.
     * @return \DOMElement The new element.
     */
    private function el(\DOMNode $parent, string $name, array $attributes = [], ?string $text = null): \DOMElement {
        return $this->append($parent, self::NS_QTI, $name, $attributes, $text);
    }

    /**
     * Append a content packaging (manifest) element.
     *
     * @param \DOMNode $parent The parent element.
     * @param string $name The element name.
     * @param array $attributes Attribute name => value.
     * @param string|null $text Text content, escaped as needed.
     * @return \DOMElement The new element.
     */
    private function cp(\DOMNode $parent, string $name, array $attributes = [], ?string $text = null): \DOMElement {
        return $this->append($parent, self::NS_CP, $name, $attributes, $text);
    }

    /**
     * Append an element in a namespace.
     *
     * @param \DOMNode $parent The parent element.
     * @param string $namespace The namespace URI.
     * @param string $name The element name.
     * @param array $attributes Attribute name => value.
     * @param string|null $text Text content, escaped as needed.
     * @return \DOMElement The new element.
     */
    private function append(\DOMNode $parent, string $namespace, string $name, array $attributes, ?string $text): \DOMElement {
        $doc = $parent instanceof \DOMDocument ? $parent : $parent->ownerDocument;
        $element = $doc->createElementNS($namespace, $name);
        foreach ($attributes as $attribute => $value) {
            $element->setAttribute($attribute, $value);
        }
        if ($text !== null) {
            $element->appendChild($doc->createTextNode($text));
        }
        $parent->appendChild($element);
        return $element;
    }

    /**
     * Append a qtimetadatafield.
     *
     * @param \DOMElement $qtimetadata The qtimetadata element.
     * @param string $label The field label.
     * @param string $entry The field value.
     */
    private function field(\DOMElement $qtimetadata, string $label, string $entry): void {
        $field = $this->el($qtimetadata, 'qtimetadatafield');
        $this->el($field, 'fieldlabel', [], $label);
        $this->el($field, 'fieldentry', [], $entry);
    }

    /**
     * Append an HTML mattext.
     *
     * @param \DOMElement $material The material element.
     * @param string $html The HTML.
     */
    private function mattext(\DOMElement $material, string $html): void {
        $this->el($material, 'mattext', ['texttype' => 'text/html'], $html);
    }
}
