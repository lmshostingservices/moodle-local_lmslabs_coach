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
 * Record that coaching happened. Never the conversation.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class log_session extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'cmids' => new external_multiple_structure(
                new external_value(PARAM_INT, 'Activities worked on'),
                'Activities worked on',
                VALUE_DEFAULT,
                []
            ),
            'rungs' => new external_multiple_structure(
                new external_value(PARAM_INT, 'Help rungs used, 1 to 6'),
                'Help rungs used, 1 to 6',
                VALUE_DEFAULT,
                []
            ),
            'minutes' => new external_value(PARAM_INT, 'Minutes', VALUE_DEFAULT, 0),
        ]);
    }

    /**
     * Record that coaching happened. Never the conversation.
     *
     * @param mixed $courseid Course id
     * @param array $cmids Activities worked on
     * @param array $rungs Help rungs used, 1 to 6
     * @param mixed $minutes Minutes
     * @return array
     */
    public static function execute($courseid, array $cmids = [], array $rungs = [], $minutes = false): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid,
            'cmids' => $cmids,
            'rungs' => $rungs,
            'minutes' => $minutes,
        ]);
        global $USER;
        $course = self::learner_course($params['courseid']);
        // Keep only activities in this course the learner can see, and a sensible session length. Entries from the
        // connector are shown to assessors as reported by Claude.
        $modinfo = get_fast_modinfo($course);
        $cms = $modinfo->get_cms();
        $cmids = array_values(array_filter(
            array_map('intval', $params['cmids']),
            fn($id) => isset($cms[$id]) && $cms[$id]->uservisible
        ));
        // Rungs 1 to 4 are general coaching. A practice question (5) or a revealed answer (6) counts only when the
        // latest finished attempt of one of the logged quizzes allows it, the same rule the in-Moodle coach follows.
        $allowed = [1, 2, 3, 4];
        foreach ($cmids as $cmid) {
            if (
                $cms[$cmid]->modname === 'quiz' && ($attemptid = \local_lmslabs_coach\local\review::latest_attempt(
                    $cms[$cmid],
                    (int) $USER->id
                ))
            ) {
                $review = \local_lmslabs_coach\local\review::attempt($attemptid);
                if (empty($review['locked'])) {
                    $allowed = array_merge($allowed, array_map('intval', $review['allowedrungs']));
                }
            }
        }
        $rungs = array_values(array_intersect(array_map('intval', $params['rungs']), $allowed));
        $minutes = max(0, min(180, (int) $params['minutes']));
        $id = \local_lmslabs_coach\local\coach_log::record(
            (int) $USER->id,
            (int) $course->id,
            $cmids,
            $rungs,
            $minutes,
            'claude'
        );
        return ['id' => $id];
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
