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

namespace local_lmslabs_coach\external;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../externallib_compat.php');

use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Save a coach note the learner agreed to.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class notes_save extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'topic' => new external_value(PARAM_TEXT, 'Topic', VALUE_DEFAULT, ''),
            'note' => new external_value(PARAM_TEXT, 'Note'),
            'id' => new external_value(PARAM_INT, 'Existing note id', VALUE_DEFAULT, 0),
            'confirmed' => new external_value(PARAM_BOOL, 'The learner said yes', VALUE_DEFAULT, false),
        ]);
    }

    /**
     * Save a coach note the learner agreed to.
     *
     * @param mixed $courseid Course id
     * @param mixed $topic Topic
     * @param mixed $note Note
     * @param mixed $id Existing note id
     * @param mixed $confirmed The learner said yes
     * @return array
     */
    public static function execute($courseid, $topic, $note, $id = false, $confirmed = false): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid,
            'topic' => $topic,
            'note' => $note,
            'id' => $id,
            'confirmed' => $confirmed,
        ]);
        global $USER;
        self::learner_course($params['courseid']);
        self::require_confirmed($params['confirmed']);
        $id = \local_lmslabs_coach\local\notes::save(
            (int) $USER->id,
            $params['courseid'],
            $params['topic'],
            $params['note'],
            $params['id']
        );
        return ['id' => $id];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure(['id' => new external_value(PARAM_INT, 'Record id or count')]);
    }
}
