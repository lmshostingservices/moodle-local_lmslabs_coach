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
 * Report one coach reply for human review.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_reply extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'turnid' => new external_value(PARAM_ALPHANUM, 'Reply id from coach_chat'),
            'reason' => new external_value(PARAM_ALPHA, 'wrong, answers, unsafe, unfair or other'),
            'comment' => new external_value(PARAM_TEXT, 'Optional comment (tags are stripped when saved)', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Report one coach reply for human review.
     *
     * @param mixed $courseid Course id
     * @param mixed $turnid Reply id from coach_chat
     * @param mixed $reason Reason code
     * @param mixed $comment Optional comment
     * @return array
     */
    public static function execute($courseid, $turnid, $reason, $comment = ''): array {
        global $USER;
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid,
            'turnid' => $turnid,
            'reason' => $reason,
            'comment' => $comment,
        ]);
        // Reporting stays open while AI is paused, so a learner can still flag the reply that caused the pause.
        $course = self::learner_course($params['courseid'], true);
        $id = \local_lmslabs_coach\local\reports::create(
            (int) $USER->id,
            (int) $course->id,
            $params['turnid'],
            $params['reason'],
            $params['comment']
        );
        return ['id' => $id, 'message' => get_string('report_thanks', 'local_lmslabs_coach')];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'id' => new external_value(PARAM_INT, 'Report id'),
            'message' => new external_value(PARAM_TEXT, 'Confirmation for the learner'),
        ]);
    }
}
