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
 * Course sections and resources that teach each wrong question in an attempt.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_question_resources extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'attemptid' => new external_value(PARAM_INT, 'Quiz attempt id'),
        ]);
    }

    /**
     * Course sections and resources that teach each wrong question in an attempt.
     *
     * @param mixed $attemptid Quiz attempt id
     * @return array
     */
    public static function execute($attemptid): array {
        $params = self::validate_parameters(self::execute_parameters(), ['attemptid' => $attemptid]);
        global $DB, $USER;
        $attempt = $DB->get_record('quiz_attempts', ['id' => $params['attemptid']], 'id, quiz, userid', MUST_EXIST);
        $course = self::learner_course((int) $DB->get_field('quiz', 'course', ['id' => $attempt->quiz]));
        if ($attempt->userid != $USER->id) {
            self::target_user($course, (int) $attempt->userid);
        }
        // Same checks as the review: finished, Moodle review options, correctness visible, policy not locked.
        $review = \local_lmslabs_coach\local\review::attempt((int) $attempt->id, true);
        $result = [];
        if (!$review['locked']) {
            foreach ($review['questions'] as $q) {
                if ($q['resources']) {
                    $result[] = ['slot' => $q['slot'], 'resources' => $q['resources']];
                }
            }
        }
        return self::json(['questions' => $result, 'locked' => $review['locked'], 'lockreason' => $review['lockreason']]);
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
