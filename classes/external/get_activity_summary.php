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
 * Minutes active per day and per activity, streak and days since last visit.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_activity_summary extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'days' => new external_value(PARAM_INT, 'Days to look back', VALUE_DEFAULT, 7),
        ]);
    }

    /**
     * Minutes active per day and per activity, streak and days since last visit.
     *
     * @param mixed $courseid Course id
     * @param mixed $days Days to look back
     * @return array
     */
    public static function execute($courseid, $days = 7): array {
        $params = self::validate_parameters(self::execute_parameters(), ['courseid' => $courseid, 'days' => $days]);
        global $USER;
        $course = self::learner_course($params['courseid']);
        $days = max(1, min(90, $params['days']));
        $summary = \local_lmslabs_coach\local\activity::summary((int) $course->id, (int) $USER->id, $days);
        $cms = get_fast_modinfo($course)->get_cms();
        $percm = [];
        foreach ($summary['percm'] as $cmid => $minutes) {
            if (isset($cms[$cmid])) {
                $percm[] = ['cmid' => $cmid, 'name' => $cms[$cmid]->get_formatted_name(), 'minutes' => $minutes];
            }
        }
        usort($percm, fn($a, $b) => $b['minutes'] <=> $a['minutes']);
        $summary['percm'] = $percm;
        return self::json($summary);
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
