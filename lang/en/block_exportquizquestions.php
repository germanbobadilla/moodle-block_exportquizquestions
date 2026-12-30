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
 * English strings for the Export Quiz Questions block.
 *
 * @package    block_exportquizquestions
 * @copyright  2026 German Bobadilla, MA
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['backupdownload'] = 'Download Moodle backup (.mbz)';
$string['cartridge'] = 'Export quizzes';
$string['cartridgedownload'] = 'Download .imscc';
$string['cartridgeintro'] = '<p>Choose the quizzes to include, then the kind of file.</p><p><strong>Moodle backup (.mbz)</strong>: for Moodle. Restoring it brings back the quizzes with all their settings and only the questions they use. For random questions, the whole category each one draws from is included, so the restored quiz keeps drawing at random. Restore it from the Restore page of the course you want the quizzes in.</p><p><strong>IMS Common Cartridge (.imscc)</strong>: for other learning platforms. Each quiz becomes its own assessment with only its questions. Only the time limit and number of attempts are kept from the quiz settings. Marks, the maximum grade, shuffling, choice numbering and "Select one:" are also kept when the file is restored on a Moodle site with this plugin. Multiple choice, true/false, short answer, numerical (exact answers only) and essay questions are converted; questions of any other type are left out.</p>';
$string['cartridgelink'] = 'Export chosen quizzes (.mbz or .imscc)';
$string['cartridgequizzes'] = 'Quizzes';
$string['cartridgesection'] = 'Quizzes';
$string['errorbackup'] = 'The Moodle backup could not be created.';
$string['errorbackupusers'] = 'This site\'s backup settings always include user data, so the quizzes cannot be backed up without student attempts. Ask an administrator to unlock "Include enrolled users" in the general backup defaults.';
$string['errorcartridge'] = 'The Common Cartridge file could not be created.';
$string['errorformat'] = 'The export format "{$a}" is not available on this site.';
$string['errorimport'] = 'The quiz questions could not be copied into the subcategory.';
$string['errornocartridgequestions'] = 'None of the chosen quizzes have questions that Common Cartridge supports.';
$string['errornoquestions'] = 'This quiz has no questions to export.';
$string['errornoquestionsbulk'] = 'None of this course\'s quizzes have questions to export.';
$string['errornoquizselected'] = 'Choose at least one quiz.';
$string['export'] = 'Export';
$string['exportquizquestions:addinstance'] = 'Add an Export Quiz Questions block';
$string['exportquizquestions:myaddinstance'] = 'Add an Export Quiz Questions block to the Dashboard';
$string['format'] = 'Format';
$string['mode'] = 'Download';
$string['mode_bulk'] = 'All quizzes in this course';
$string['mode_help'] = 'Questions are copied into "[shortname] | Quizzes" in the question bank, in a subcategory named after each quiz. Re-importing the exported file into another course recreates this structure automatically.';
$string['mode_single'] = 'A specific quiz';
$string['noquizzes'] = 'This course has no quizzes.';
$string['pluginname'] = 'Export Quiz Questions';
$string['privacy:metadata'] = 'The Export Quiz Questions block stores no personal data.';
$string['quizzes'] = 'Quiz';
$string['randommode'] = 'Random question slots';
$string['randommode_full'] = 'All questions from their source categories';
$string['randommode_help'] = 'For the .imscc file and the block\'s own export. "All questions from their source categories" can be very large if a quiz draws from a big shared pool. A Moodle backup (.mbz) always includes the whole source category, so the restored quiz can keep drawing at random.';
$string['randommode_sample'] = 'Only as many questions as the quiz uses';
$string['randomwarning'] = '{$a} random question slots were found; every question in their source categories was included.';
$string['subcategoryhelp'] = 'Exporting rebuilds the subcategory first, so it always matches the quiz\'s current questions.';
