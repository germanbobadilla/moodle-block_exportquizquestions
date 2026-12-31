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
 * Puts the questions of an imported cartridge in each quiz's own bank.
 *
 * @package    block_exportquizquestions
 * @copyright  2026 German Bobadilla, MA
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class own_banks {
    /**
     * Move each category holding questions of a cartridge from this plugin into the bank of the
     * quiz that uses it.
     *
     * Core's Common Cartridge import puts every quiz's questions in a category of the course's
     * bank (on 5.x, a "System shared question bank" it creates). Each such category used by one
     * quiz goes into that quiz's own bank instead, and a question bank left empty is removed.
     *
     * @param \context_course $context The course.
     * @param int[] $entryids Question bank entries that carried this plugin's tags.
     * @return int How many categories were moved.
     */
    public static function move(\context_course $context, array $entryids): int {
        global $CFG, $DB;
        require_once($CFG->libdir . '/questionlib.php');
        require_once($CFG->dirroot . '/course/lib.php');
        if (!$entryids) {
            return 0;
        }
        [$insql, $inparams] = $DB->get_in_or_equal(array_values(array_unique($entryids)));
        $categories = $DB->get_records_sql(
            "SELECT DISTINCT qc.id, qc.contextid, x.contextlevel, x.instanceid
               FROM {question_bank_entries} qbe
               JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
               JOIN {context} x ON x.id = qc.contextid
              WHERE qbe.id $insql",
            $inparams
        );

        $moved = 0;
        $from = [];
        foreach ($categories as $category) {
            // The quizzes of this course whose slots use the category's questions.
            $quizcmids = $DB->get_fieldset_sql(
                "SELECT DISTINCT cm.id
                   FROM {question_bank_entries} qbe
                   JOIN {question_references} qr ON qr.questionbankentryid = qbe.id
                        AND qr.component = 'mod_quiz' AND qr.questionarea = 'slot'
                   JOIN {context} qx ON qx.id = qr.usingcontextid
                   JOIN {course_modules} cm ON cm.id = qx.instanceid
                  WHERE qbe.questioncategoryid = ? AND cm.course = ?",
                [$category->id, $context->instanceid]
            );
            if (count($quizcmids) !== 1) {
                continue;
            }
            $quizcontext = \context_module::instance((int) reset($quizcmids));
            if ((int) $category->contextid === (int) $quizcontext->id) {
                continue;
            }
            $top = question_get_top_category($quizcontext->id, true);
            $DB->update_record('question_categories', (object) [
                'id' => $category->id,
                'contextid' => $quizcontext->id,
                'parent' => $top->id,
            ]);
            move_question_set_references($category->id, $category->id, $category->contextid, $quizcontext->id);
            question_move_category_to_context($category->id, $category->contextid, $quizcontext->id);
            $from[(int) $category->contextid] = $category;
            $moved++;
        }

        // A question bank activity of this course left without questions.
        foreach ($from as $category) {
            if ((int) $category->contextlevel !== CONTEXT_MODULE) {
                continue;
            }
            $cm = get_coursemodule_from_id('qbank', (int) $category->instanceid);
            if (!$cm || (int) $cm->course !== (int) $context->instanceid) {
                continue;
            }
            $left = $DB->count_records_sql(
                "SELECT COUNT(1)
                   FROM {question_bank_entries} qbe
                   JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
                  WHERE qc.contextid = ?",
                [$category->contextid]
            );
            if ($left) {
                continue;
            }
            if (method_exists('\\core_courseformat\\local\\cmactions', 'delete')) {
                (new \core_courseformat\local\cmactions(get_course($cm->course)))->delete((int) $cm->id);
            } else {
                course_delete_module((int) $cm->id);
            }
        }
        return $moved;
    }
}
