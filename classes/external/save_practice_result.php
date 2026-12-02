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
 * Save a practice result. Formative only, never in the gradebook.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class save_practice_result extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'cmid' => new external_value(PARAM_INT, 'Related activity', VALUE_DEFAULT, 0),
            'topic' => new external_value(PARAM_TEXT, 'Topic'),
            'total' => new external_value(PARAM_INT, 'Questions'),
            'correct' => new external_value(PARAM_INT, 'Correct'),
            'share' => new external_value(PARAM_BOOL, 'Share with trainer', VALUE_DEFAULT, false),
            'confirmed' => new external_value(PARAM_BOOL, 'The learner said yes', VALUE_DEFAULT, false),
        ]);
    }

    /**
     * Save a practice result. Formative only, never in the gradebook.
     *
     * @param mixed $courseid Course id
     * @param mixed $cmid Related activity
     * @param mixed $topic Topic
     * @param mixed $total Questions
     * @param mixed $correct Correct
     * @param mixed $share Share with trainer
     * @param mixed $confirmed The learner said yes
     * @return array
     */
    public static function execute($courseid, $cmid, $topic, $total, $correct, $share = false, $confirmed = false): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid,
            'cmid' => $cmid,
            'topic' => $topic,
            'total' => $total,
            'correct' => $correct,
            'share' => $share,
            'confirmed' => $confirmed,
        ]);
        global $DB, $USER;
        $course = self::learner_course($params['courseid']);
        if ($params['cmid']) {
            $cm = get_fast_modinfo($course)->get_cm((int) $params['cmid']);
            if (!$cm->uservisible) {
                throw new \moodle_exception('invalidcoursemodule');
            }
        }
        self::require_confirmed($params['confirmed']);
        \local_lmslabs_coach\licensing\licence::require_feature('practice');
        $total = max(1, min(50, $params['total']));
        $id = $DB->insert_record('local_lmslabs_coach_practice', (object) [
            'userid' => $USER->id, 'courseid' => $params['courseid'], 'cmid' => $params['cmid'],
            'topic' => \core_text::substr($params['topic'], 0, 255), 'total' => $total,
            'correct' => max(0, min($total, $params['correct'])), 'shared' => (int) $params['share'], 'timecreated' => time(),
        ]);
        return ['id' => (int) $id];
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
