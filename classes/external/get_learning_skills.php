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
use core_external\external_single_structure;
use core_external\external_value;
use local_lmslabs_coach\local\learning_skills;

/**
 * Learn with AI for the calling learner: lessons, learning modes and their own habit counts. Learner only: there is
 * no userid, because nobody else sees a learner's habits.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_learning_skills extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'lesson' => new external_value(PARAM_ALPHA, 'A lesson key, to include its full content', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Learn with AI overview, and one lesson in full when asked.
     *
     * @param mixed $courseid Course id
     * @param mixed $lesson A lesson key, to include its full content
     * @return array
     */
    public static function execute($courseid, $lesson = ''): array {
        $params = self::validate_parameters(self::execute_parameters(), ['courseid' => $courseid, 'lesson' => $lesson]);
        global $USER;
        self::learner_course($params['courseid']);
        self::require_learn_with_ai();
        $data = learning_skills::overview((int) $USER->id, (int) $params['courseid']);
        if ($params['lesson'] !== '') {
            $data['lesson'] = learning_skills::lesson($params['lesson']);
        }
        return self::json($data);
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return self::json_returns();
    }
}
