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

/**
 * Record that the learner read an activity's material in their AI tool (Moodle's view event and view completion).
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mark_material_read extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id'),
            'confirmed' => new external_value(PARAM_BOOL, 'The learner said they read it'),
        ]);
    }

    /**
     * Record that the learner read the material.
     *
     * @param mixed $cmid Course module id
     * @param mixed $confirmed The learner confirmed
     * @return array
     */
    public static function execute($cmid, $confirmed): array {
        global $USER;
        $params = self::validate_parameters(self::execute_parameters(), ['cmid' => $cmid, 'confirmed' => $confirmed]);
        self::require_confirmed($params['confirmed']);
        [$course] = get_course_and_cm_from_cmid($params['cmid']);
        self::learner_course((int) $course->id);
        $cm = get_fast_modinfo($course, (int) $USER->id)->get_cm($params['cmid']);
        // A plain reason (hidden, opens later, exam lock) before Moodle's own login check, which would only say "no".
        $blocked = \local_lmslabs_coach\local\material::blocked($cm, (int) $USER->id);
        if ($blocked !== null) {
            throw new \moodle_exception('mat_blocked_' . $blocked, 'local_lmslabs_coach');
        }
        self::validate_context(\context_module::instance($cm->id));
        $complete = \local_lmslabs_coach\local\material::record_read($cm, $course);
        return self::json(['cmid' => (int) $cm->id, 'recorded' => true, 'complete' => $complete,
            'name' => $cm->get_formatted_name()]);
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
