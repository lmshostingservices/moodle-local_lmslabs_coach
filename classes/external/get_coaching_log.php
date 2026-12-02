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
 * Coaching log for a learner in a course. Assessors only.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_coaching_log extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'userid' => new external_value(PARAM_INT, 'Learner id'),
            'cmid' => new external_value(PARAM_INT, 'Only sessions on this activity', VALUE_DEFAULT, 0),
        ]);
    }

    /**
     * Coaching log for a learner in a course. Assessors only.
     *
     * @param mixed $courseid Course id
     * @param mixed $userid Learner id
     * @param mixed $cmid Only sessions on this activity
     * @return array
     */
    public static function execute($courseid, $userid, $cmid = false): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid,
            'userid' => $userid,
            'cmid' => $cmid,
        ]);
        $course = self::trainer_course($params['courseid'], 'local/lmslabs_coach:viewcoachlog', 'assessorlog');
        \local_lmslabs_coach\local\access::require_learner($course, (int) $params['userid']);
        $user = \core_user::get_user($params['userid'], '*', MUST_EXIST);
        return self::json([
            'learner' => ['id' => (int) $user->id, 'fullname' => fullname($user)],
            'entries' => \local_lmslabs_coach\local\coach_log::for_learner((int) $user->id, (int) $course->id, $params['cmid']),
        ]);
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
