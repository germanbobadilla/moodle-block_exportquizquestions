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
 * Version metadata for the Export Quiz Questions block.
 *
 * @package    block_exportquizquestions
 * @copyright  2026 German Bobadilla, MA
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$plugin->component = 'block_exportquizquestions';
$plugin->version   = 2026120100;
$plugin->requires  = 2024100700;
$plugin->supported = [405, 503];
// Accepted into the Moodle Plugins directory as of this version. From here on, any
// change to this plugin needs to be resubmitted there as a new version, not just
// pushed to GitHub.
$plugin->maturity  = MATURITY_STABLE;
$plugin->release   = '1.5.0';
