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
 * Check the learner's answer to a Learn with AI lesson's quick check. Fixed answers, checked by Moodle, never by AI.
 * A good answer marks the lesson done for the learner. Nothing goes to the gradebook.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class check_learning_lesson extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'lesson' => new external_value(PARAM_ALPHA, 'Lesson key'),
            'answer' => new external_value(PARAM_INT, 'Index of the option the learner picked'),
        ]);
    }

    /**
     * Check a lesson answer.
     *
     * @param mixed $courseid Course id
     * @param mixed $lesson Lesson key
     * @param mixed $answer Index of the option the learner picked
     * @return array
     */
    public static function execute($courseid, $lesson, $answer): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid,
            'lesson' => $lesson,
            'answer' => $answer,
        ]);
        global $USER;
        self::learner_course($params['courseid']);
        self::require_learn_with_ai();
        return learning_skills::check((int) $USER->id, (int) $params['courseid'], $params['lesson'], (int) $params['answer']);
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'correct' => new external_value(PARAM_BOOL, 'The best option was picked'),
            'feedback' => new external_value(PARAM_TEXT, 'Why, in plain words'),
            'done' => new external_value(PARAM_INT, 'Lessons done in this course'),
        ]);
    }
}
