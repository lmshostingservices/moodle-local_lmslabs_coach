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
 * Set the coach policy for one or more activities.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class set_policy extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmids' => new external_multiple_structure(
                new external_value(PARAM_INT, 'Course module ids'),
                'Course module ids',
                VALUE_REQUIRED
            ),
            'policy' => new external_value(PARAM_ALPHA, 'full, hints, off, default, or keep to leave the level as it is'),
            'maxrung' => new external_value(PARAM_INT, 'Most help allowed: 0 no ceiling, 1 to 5, -1 unchanged', VALUE_DEFAULT, -1),
            'material' => new external_value(
                PARAM_INT,
                '1 share material with the learner\'s AI, 0 do not, -1 unchanged',
                VALUE_DEFAULT,
                -1
            ),
        ]);
    }

    /**
     * Set the coach policy for one or more activities.
     *
     * @param array $cmids Course module ids
     * @param mixed $policy full, hints, off, default or keep
     * @param mixed $maxrung Help ceiling, -1 unchanged
     * @param mixed $material Material sharing, -1 unchanged
     * @return array
     */
    public static function execute(array $cmids, $policy, $maxrung = -1, $material = -1): array {
        global $DB;
        $params = self::validate_parameters(self::execute_parameters(), ['cmids' => $cmids, 'policy' => $policy,
            'maxrung' => $maxrung, 'material' => $material]);
        $levels = array_merge(\local_lmslabs_coach\local\policy::ALL, ['default', 'keep']);
        if (!in_array($params['policy'], $levels, true)) {
            throw new \invalid_parameter_exception('Unknown policy ' . $params['policy']);
        }
        if ($params['maxrung'] < -1 || $params['maxrung'] > 5 || $params['material'] < -1 || $params['material'] > 1) {
            throw new \invalid_parameter_exception('maxrung must be -1 to 5 and material -1 to 1');
        }
        $done = 0;
        foreach (array_unique($params['cmids']) as $cmid) {
            [$course, $cm] = get_course_and_cm_from_cmid($cmid);
            self::trainer_course((int) $course->id, 'local/lmslabs_coach:managepolicy', 'coach');
            $record = $DB->get_record('local_lmslabs_coach_policy', ['cmid' => $cm->id]);
            $level = $params['policy'] === 'keep' ? ($record->policy ?? 'default') : $params['policy'];
            \local_lmslabs_coach\local\policy::save_settings(
                $cm,
                in_array($level, \local_lmslabs_coach\local\policy::ALL, true) ? $level : 'default',
                $params['maxrung'] >= 0 ? $params['maxrung'] : (int) ($record->maxrung ?? 0),
                $params['material'] >= 0 ? (bool) $params['material'] : (bool) ($record->material ?? 1)
            );
            $done++;
        }
        return ['id' => $done];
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
