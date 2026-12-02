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
 * The whole learner snapshot for one course in one call.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_snapshot extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'userid' => new external_value(PARAM_INT, 'Learner id, trainers and nudge worker only', VALUE_DEFAULT, 0),
        ]);
    }

    /**
     * The whole learner snapshot for one course in one call.
     *
     * @param mixed $courseid Course id
     * @param mixed $userid Learner id, trainers and nudge worker only
     * @return array
     */
    public static function execute($courseid, $userid = false): array {
        $params = self::validate_parameters(self::execute_parameters(), ['courseid' => $courseid, 'userid' => $userid]);
        global $USER;
        $course = self::learner_course($params['courseid']);
        $userid = self::target_user($course, $params['userid']);
        $snapshot = (new \local_lmslabs_coach\local\snapshot($course, $userid))->build($userid == $USER->id);
        return self::json($snapshot);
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
