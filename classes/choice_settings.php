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
 * Carries what Common Cartridge loses through a Common Cartridge: how multiple choice questions
 * are shown, and the marks of a quiz.
 *
 * Common Cartridge has no field for them, and core's importer numbers every question's choices
 * "a., b., c." and shows "Select one:". So the export adds an empty tag with the settings in its
 * class to the question text, and when a cartridge has been restored on a site with this plugin,
 * the settings are applied and the tag is removed. Anywhere else the tag shows nothing. (Not an
 * HTML comment: core's importer drops those.)
 *
 * The same goes for marks: core's importer gives every question 1 mark, every quiz a total of 4
 * whatever its questions add up to, a maximum grade of 10 and no shuffling. A second tag, on every
 * question, has its marks and the quiz's maximum grade and shuffling.
 *
 * @package    block_exportquizquestions
 * @copyright  2026 German Bobadilla, MA
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class choice_settings {
    /** Start of every tag. */
    private const START = '<span class="block_exportquizquestions-';

    /** The whole tag. Only these values are accepted: the file can come from anywhere. */
    private const PATTERN = '~<span class="block_exportquizquestions-choices-(\w+)-([01])-([01])"></span>~';

    /** The tag with the marks: the question's, the quiz's maximum grade and its shuffling. */
    private const PATTERN_MARKS =
        '~<span class="block_exportquizquestions-marks-(\d{1,7}(?:\.\d+)?)-(\d{1,7}(?:\.\d+)?)-([01])"></span>~';

    /**
     * Add the tag to a question's text.
     *
     * @param string $text The question text, as HTML. A tag left by an earlier import is replaced.
     * @param \stdClass $options The question's options, from question_bank::load_question_data().
     * @return string
     */
    public static function add_to(string $text, \stdClass $options): string {
        return preg_replace(self::PATTERN, '', $text) . self::START . 'choices-' . $options->answernumbering
            . '-' . (int) !empty($options->showstandardinstruction)
            . '-' . (int) !empty($options->shuffleanswers) . '"></span>';
    }

    /**
     * Add the tag with the marks to a question's text.
     *
     * @param string $text The question text, as HTML. A tag left by an earlier import is replaced.
     * @param float $mark The question's marks in the quiz.
     * @param float $grade The quiz's maximum grade.
     * @param bool $shuffle Whether the quiz shuffles its questions.
     * @return string
     */
    public static function add_marks_to(string $text, float $mark, float $grade, bool $shuffle): string {
        $number = fn(float $value): string => rtrim(rtrim(number_format($value, 5, '.', ''), '0'), '.');
        return preg_replace(self::PATTERN_MARKS, '', $text) . self::START . 'marks-' . $number($mark)
            . '-' . $number($grade) . '-' . (int) $shuffle . '"></span>';
    }

    /**
     * Apply the settings to the questions and quizzes of a restored course, and remove the tags.
     *
     * @param \context_course $context The course.
     * @return int How many questions had a tag.
     */
    public static function apply(\context_course $context): int {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/question/engine/bank.php');
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        $questions = $DB->get_records_sql(
            "SELECT q.id, q.qtype, q.questiontext, qv.questionbankentryid AS entryid
               FROM {question} q
               JOIN {question_versions} qv ON qv.questionid = q.id
               JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
               JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
               JOIN {context} ctx ON ctx.id = qc.contextid
              WHERE (ctx.id = :contextid OR " . $DB->sql_like('ctx.path', ':path') . ")
                    AND " . $DB->sql_like('q.questiontext', ':marker'),
            [
                'contextid' => $context->id,
                'path' => $DB->sql_like_escape($context->path) . '/%',
                'marker' => '%' . $DB->sql_like_escape(self::START) . '%',
            ]
        );
        $numberings = array_keys(\question_bank::get_qtype('multichoice')->get_numbering_styles());
        $count = 0;
        $quizzes = [];
        $entryids = [];
        foreach ($questions as $question) {
            $choices = preg_match(self::PATTERN, $question->questiontext, $matches) ? $matches : null;
            $marks = preg_match(self::PATTERN_MARKS, $question->questiontext, $matches) ? $matches : null;
            if (!$choices && !$marks) {
                continue;
            }
            if ($choices && $question->qtype === 'multichoice' && in_array($choices[1], $numberings, true)) {
                $optionsid = $DB->get_field('qtype_multichoice_options', 'id', ['questionid' => $question->id]);
                if ($optionsid) {
                    $DB->update_record('qtype_multichoice_options', (object) [
                        'id' => $optionsid,
                        'answernumbering' => $choices[1],
                        'showstandardinstruction' => (int) $choices[2],
                        'shuffleanswers' => (int) $choices[3],
                    ]);
                }
            }
            if ($marks) {
                $slots = $DB->get_records_sql(
                    "SELECT s.id, s.quizid
                       FROM {quiz_slots} s
                       JOIN {quiz} qz ON qz.id = s.quizid
                       JOIN {question_references} qr ON qr.itemid = s.id
                            AND qr.component = 'mod_quiz' AND qr.questionarea = 'slot'
                      WHERE qz.course = ? AND qr.questionbankentryid = ?",
                    [$context->instanceid, $question->entryid]
                );
                foreach ($slots as $slot) {
                    // A quiz someone has already taken keeps its marks: changing them needs regrading.
                    $quizzes[$slot->quizid] ??= $DB->record_exists('quiz_attempts', ['quiz' => $slot->quizid]) ? false : $marks;
                    if ($quizzes[$slot->quizid]) {
                        $DB->set_field('quiz_slots', 'maxmark', (float) $marks[1], ['id' => $slot->id]);
                    }
                }
            }
            $entryids[] = (int) $question->entryid;
            $text = preg_replace([self::PATTERN, self::PATTERN_MARKS], '', $question->questiontext);
            $DB->set_field('question', 'questiontext', $text, ['id' => $question->id]);
            \question_bank::notify_question_edited($question->id);
            $count++;
        }
        foreach (array_filter($quizzes) as $quizid => [, , $grade, $shuffle]) {
            $DB->set_field('quiz_sections', 'shufflequestions', (int) $shuffle, ['quizid' => $quizid]);
            \mod_quiz\quiz_settings::create($quizid)->get_grade_calculator()->recompute_quiz_sumgrades();
            // Loaded again, with the new total.
            \mod_quiz\quiz_settings::create($quizid)->get_grade_calculator()->update_quiz_maximum_grade((float) $grade);
        }
        // Each quiz's questions in its own bank, not the course's shared one.
        own_banks::move($context, $entryids);
        return $count;
    }
}
