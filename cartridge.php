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
 * Exports the chosen quizzes of a course as one Moodle backup (.mbz) or IMS Common Cartridge (.imscc).
 *
 * @package    block_exportquizquestions
 * @copyright  2026 German Bobadilla, MA
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('courseid', PARAM_INT);
$course = get_course($courseid);
require_login($course);
$coursecontext = context_course::instance($course->id);
require_capability('moodle/question:managecategory', $coursecontext);

$url = new moodle_url('/blocks/exportquizquestions/cartridge.php', ['courseid' => $course->id]);
$courseurl = new moodle_url('/course/view.php', ['id' => $course->id]);
$PAGE->set_url($url);
$PAGE->set_context($coursecontext);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('cartridge', 'block_exportquizquestions'));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $coursecontext]));

$cms = [];
$quizzes = [];
foreach (get_fast_modinfo($course)->get_instances_of('quiz') as $cm) {
    if ($cm->uservisible) {
        $cms[$cm->id] = $cm;
        $quizzes[$cm->id] = $cm->get_formatted_name();
    }
}

$canbackup = has_capability('moodle/backup:backupcourse', $coursecontext);
$form = new \block_exportquizquestions\form\cartridge_form(
    $url,
    ['courseid' => $course->id, 'quizzes' => $quizzes, 'canbackup' => $canbackup]
);

if ($form->is_cancelled()) {
    redirect($courseurl);
}

if ($data = $form->get_data()) {
    // Keep the course's own quiz order, whatever order the checkboxes were submitted in.
    $chosen = array_filter((array) $data->quiz);
    $selected = array_values(array_intersect_key($cms, $chosen));

    if (!empty($data->submitbackup)) {
        require_capability('moodle/backup:backupcourse', $coursecontext);
        $exporter = new \block_exportquizquestions\backup_exporter($course);
        try {
            $path = $exporter->build($selected);
        } catch (moodle_exception $e) {
            redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
        }
        $filename = clean_filename($course->shortname . ' - Quizzes') . '.mbz';
        send_file($path, $filename, 0, 0, false, true, 'application/vnd.moodle.backup');
    }

    $exporter = new \block_exportquizquestions\cartridge_exporter($course, $data->randommode === 'full');
    try {
        $path = $exporter->build($selected);
    } catch (moodle_exception $e) {
        redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
    }

    $filename = clean_filename($course->shortname . ' - Quizzes') . '.imscc';
    send_file($path, $filename, 0, 0, false, true, 'application/zip');
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('cartridge', 'block_exportquizquestions'));
if (!$quizzes) {
    echo $OUTPUT->notification(get_string('noquizzes', 'block_exportquizquestions'), 'info');
    echo $OUTPUT->continue_button($courseurl);
} else {
    $form->display();
}
echo $OUTPUT->footer();
