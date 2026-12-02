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
 * Tick a manual activity completion, only after the learner confirms.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mark_complete extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id'),
            'confirmed' => new external_value(PARAM_BOOL, 'The learner said yes', VALUE_DEFAULT, false),
        ]);
    }

    /**
     * Tick a manual activity completion, only after the learner confirms.
     *
     * @param mixed $cmid Course module id
     * @param mixed $confirmed The learner said yes
     * @return array
     */
    public static function execute($cmid, $confirmed = false): array {
        $params = self::validate_parameters(self::execute_parameters(), ['cmid' => $cmid, 'confirmed' => $confirmed]);
        global $CFG, $USER;
        require_once($CFG->libdir . '/completionlib.php');
        [$course, $cm] = get_course_and_cm_from_cmid($params['cmid'], '', 0, (int) $USER->id);
        self::learner_course((int) $course->id);
        self::require_confirmed($params['confirmed']);
        if (!$cm->uservisible) {
            throw new \moodle_exception('activityiscurrentlyhidden');
        }
        $completion = new \completion_info($course);
        if ($completion->is_enabled($cm) != COMPLETION_TRACKING_MANUAL) {
            throw new \moodle_exception('notmanualcompletion', 'local_lmslabs_coach');
        }
        $completion->update_state($cm, COMPLETION_COMPLETE, (int) $USER->id);
        return ['id' => (int) $cm->id];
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
