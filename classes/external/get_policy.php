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
 * Coach policy for one activity and the help rungs allowed right now.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_policy extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id'),
        ]);
    }

    /**
     * Coach policy for one activity and the help rungs allowed right now.
     *
     * @param mixed $cmid Course module id
     * @return array
     */
    public static function execute($cmid): array {
        $params = self::validate_parameters(self::execute_parameters(), ['cmid' => $cmid]);
        global $DB, $USER;
        [$course, $cm] = get_course_and_cm_from_cmid($params['cmid']);
        self::learner_course((int) $course->id);
        if (!$cm->uservisible) {
            throw new \moodle_exception('invalidcoursemodule', 'error');
        }
        $settings = \local_lmslabs_coach\local\policy::settings_for_cm($cm);
        $policy = $settings['policy'];
        $open = false;
        $attemptsleft = null;
        $closed = false;
        if ($cm->modname === 'quiz') {
            $quiz = $DB->get_record('quiz', ['id' => $cm->instance], 'id, attempts, timeclose');
            $open = $DB->record_exists_select(
                'quiz_attempts',
                "quiz = ? AND userid = ? AND state IN ('inprogress', 'overdue') AND preview = 0",
                [$quiz->id, $USER->id]
            );
            $used = $DB->count_records('quiz_attempts', ['quiz' => $quiz->id, 'userid' => $USER->id, 'preview' => 0]);
            $attemptsleft = $quiz->attempts ? max(0, $quiz->attempts - $used) : null;
            $closed = $quiz->timeclose > 0 && $quiz->timeclose < time();
        }
        return self::json([
            'cmid' => (int) $cm->id,
            'name' => $cm->get_formatted_name(),
            'policy' => $policy,
            'label' => \local_lmslabs_coach\local\policy::label($policy),
            'attemptopen' => $open,
            'exammode' => $open && $policy === \local_lmslabs_coach\local\policy::OFF,
            'allowedrungs' => \local_lmslabs_coach\local\policy::allowed_rungs(
                $policy,
                $open,
                $attemptsleft,
                $closed,
                false,
                $settings['maxrung']
            ),
            'maxrung' => $settings['maxrung'],
            'ceiling' => \local_lmslabs_coach\local\policy::ceiling_label($settings['maxrung']),
            'material' => $settings['material'],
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
