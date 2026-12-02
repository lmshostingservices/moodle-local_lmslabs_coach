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
 * Courses the learner can coach in, with progress and what is due.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_courses extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([

        ]);
    }

    /**
     * Courses the learner can coach in, with progress and what is due.
     *
     * @return array
     */
    public static function execute(): array {
        $params = [];
        global $USER;
        $context = \context_system::instance();
        self::validate_context($context);
        $courses = enrol_get_my_courses(['enddate', 'startdate'], 'visible DESC, sortorder ASC');
        $result = [];
        foreach ($courses as $course) {
            $ccontext = \context_course::instance($course->id);
            if (
                !has_capability('local/lmslabs_coach:usecoach', $ccontext)
                    || !\local_lmslabs_coach\local\nudges::course_enabled((int) $course->id)
            ) {
                continue;
            }
            $full = get_course($course->id);
            $snapshot = new \local_lmslabs_coach\local\snapshot($full, (int) $USER->id);
            $progress = $snapshot->progress();
            $due = array_values(array_filter($snapshot->due(), fn($d) => empty($d['complete'])));
            $resume = \local_lmslabs_coach\local\activity::resume_point($full, (int) $USER->id);
            $result[] = [
                'id' => (int) $course->id,
                'fullname' => format_string($course->fullname, true, ['context' => $ccontext]),
                'url' => (new \moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
                'percent' => $progress['percent'],
                'done' => $progress['done'],
                'total' => $progress['total'],
                'nextdue' => $due[0] ?? null,
                'openattempt' => $resume && $resume['attemptid'] ? $resume : null,
                'lastaccess' => (int) ($course->lastaccess ?? 0),
            ];
        }
        // Closest to a due date or with an unfinished attempt first.
        usort($result, function ($a, $b) {
            $ka = [$a['openattempt'] ? 0 : 1, $a['nextdue']['due'] ?? PHP_INT_MAX, -$a['lastaccess']];
            $kb = [$b['openattempt'] ? 0 : 1, $b['nextdue']['due'] ?? PHP_INT_MAX, -$b['lastaccess']];
            return $ka <=> $kb;
        });
        return self::json(['courses' => $result]);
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
