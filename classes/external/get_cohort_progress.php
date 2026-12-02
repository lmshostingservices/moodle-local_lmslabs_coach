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
 * Progress, grade, last access and risk flags per learner.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_cohort_progress extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'groupid' => new external_value(PARAM_INT, 'Group id, 0 for all', VALUE_DEFAULT, 0),
        ]);
    }

    /**
     * Progress, grade, last access and risk flags per learner.
     *
     * @param mixed $courseid Course id
     * @param mixed $groupid Group id, 0 for all
     * @return array
     */
    public static function execute($courseid, $groupid = false): array {
        $params = self::validate_parameters(self::execute_parameters(), ['courseid' => $courseid, 'groupid' => $groupid]);
        $course = self::trainer_course($params['courseid']);
        $groupid = $params['groupid'];
        $data = \local_lmslabs_coach\local\cohort::progress(
            $course,
            $groupid,
            null,
            \local_lmslabs_coach\local\access::visible_userids($course, $groupid)
        );
        $allowed = \local_lmslabs_coach\local\access::viewer_groups($course);
        $groups = array_filter(groups_get_all_groups($course->id), fn($g) => $allowed === null || in_array((int) $g->id, $allowed));
        $data['groups'] = array_values(array_map(
            fn($g) => ['id' => (int) $g->id, 'name' => format_string($g->name)],
            $groups
        ));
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
