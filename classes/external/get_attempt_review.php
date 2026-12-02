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
 * Wrong and partial questions for a finished attempt.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_attempt_review extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'attemptid' => new external_value(PARAM_INT, 'Quiz attempt id'),
            'all' => new external_value(PARAM_BOOL, 'Include right answers too', VALUE_DEFAULT, false),
        ]);
    }

    /**
     * Wrong and partial questions for a finished attempt.
     *
     * @param mixed $attemptid Quiz attempt id
     * @param mixed $all Include right answers too
     * @return array
     */
    public static function execute($attemptid, $all = false): array {
        $params = self::validate_parameters(self::execute_parameters(), ['attemptid' => $attemptid, 'all' => $all]);
        global $DB, $USER;
        $attempt = $DB->get_record('quiz_attempts', ['id' => $params['attemptid']], 'id, quiz, userid', MUST_EXIST);
        $courseid = (int) $DB->get_field('quiz', 'course', ['id' => $attempt->quiz]);
        $course = self::learner_course($courseid);
        if ($attempt->userid != $USER->id) {
            self::target_user($course, (int) $attempt->userid);
        }
        return self::json(\local_lmslabs_coach\local\review::attempt((int) $attempt->id, !$params['all']));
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
