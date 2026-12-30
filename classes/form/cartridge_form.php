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
 * Form for choosing the quizzes to export as a Moodle backup or IMS Common Cartridge.
 *
 * @package    block_exportquizquestions
 * @copyright  2026 German Bobadilla, MA
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_exportquizquestions\form;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Form for choosing the quizzes to export as a Moodle backup or IMS Common Cartridge.
 *
 * Custom data: 'courseid' (int), 'quizzes' (cmid => formatted quiz name) and 'canbackup'
 * (bool, whether to offer the Moodle backup download).
 *
 * @package    block_exportquizquestions
 * @copyright  2026 German Bobadilla, MA
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cartridge_form extends \moodleform {
    /**
     * Define the form.
     */
    protected function definition() {
        $mform = $this->_form;

        $mform->addElement('hidden', 'courseid', $this->_customdata['courseid']);
        $mform->setType('courseid', PARAM_INT);

        $mform->addElement('static', 'intro', '', get_string('cartridgeintro', 'block_exportquizquestions'));

        $mform->addElement('header', 'quizzesheader', get_string('cartridgequizzes', 'block_exportquizquestions'));
        $mform->setExpanded('quizzesheader');
        foreach ($this->_customdata['quizzes'] as $cmid => $name) {
            $mform->addElement('advcheckbox', 'quiz[' . $cmid . ']', '', $name, ['group' => 1]);
        }
        $this->add_checkbox_controller(1);

        $mform->addElement('header', 'optionsheader', get_string('randommode', 'block_exportquizquestions'));
        $mform->setExpanded('optionsheader');
        $mform->addElement('radio', 'randommode', '', get_string('randommode_sample', 'block_exportquizquestions'), 'sample');
        $mform->addElement('radio', 'randommode', '', get_string('randommode_full', 'block_exportquizquestions'), 'full');
        $mform->setDefault('randommode', 'sample');
        $mform->setType('randommode', PARAM_ALPHA);
        $mform->addHelpButton('optionsheader', 'randommode', 'block_exportquizquestions');

        // The Moodle backup comes first: it is the one to use when the quizzes stay in Moodle.
        $buttons = [];
        if (!empty($this->_customdata['canbackup'])) {
            $buttons[] = $mform->createElement('submit', 'submitbackup', get_string('backupdownload', 'block_exportquizquestions'));
        }
        $buttons[] = $mform->createElement('submit', 'submitbutton', get_string('cartridgedownload', 'block_exportquizquestions'));
        $buttons[] = $mform->createElement('cancel');
        $mform->addGroup($buttons, 'buttonar', '', [' '], false);
        $mform->closeHeaderBefore('buttonar');
    }

    /**
     * Require at least one quiz.
     *
     * @param array $data Submitted data.
     * @param array $files Submitted files.
     * @return array Errors.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (!array_filter($data['quiz'] ?? [])) {
            // Headers cannot show errors, so it goes on the first quiz's checkbox.
            $first = array_key_first($this->_customdata['quizzes']);
            $errors['quiz[' . $first . ']'] = get_string('errornoquizselected', 'block_exportquizquestions');
        }
        return $errors;
    }
}
