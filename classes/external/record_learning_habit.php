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
 * Count a learning habit the learner just practised with the coach in Claude (tried first, explained it back,
 * quizzed themselves, reflected). Counted once a day per habit, private to the learner, never a grade.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class record_learning_habit extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'habit' => new external_value(PARAM_ALPHA, 'tried, explained, quizzed or reflected'),
        ]);
    }

    /**
     * Count a habit for today.
     *
     * @param mixed $courseid Course id
     * @param mixed $habit tried, explained, quizzed or reflected
     * @return array
     */
    public static function execute($courseid, $habit): array {
        $params = self::validate_parameters(self::execute_parameters(), ['courseid' => $courseid, 'habit' => $habit]);
        global $USER;
        self::learner_course($params['courseid']);
        self::require_learn_with_ai();
        // Lessons are only marked done through their quick check, so 'lesson' is not accepted here.
        if (!in_array($params['habit'], learning_skills::HABITS, true)) {
            throw new \invalid_parameter_exception('Unknown habit');
        }
        return ['id' => (int) learning_skills::record((int) $USER->id, (int) $params['courseid'], $params['habit'])];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure(['id' => new external_value(PARAM_INT, '1 if newly counted today, 0 if already')]);
    }
}
