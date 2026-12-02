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
 * Skill search: courses that unlock a skill, and suggested courses from the learner's gaps.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class find_courses_for_skill extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'query' => new external_value(
                PARAM_TEXT,
                'The skill, in the learner\'s words. Empty for suggestions only.',
                VALUE_DEFAULT,
                ''
            ),
        ]);
    }

    /**
     * Courses that unlock a skill, best first, or suggestions when the query is empty.
     *
     * @param mixed $query The skill
     * @return array
     */
    public static function execute($query = ''): array {
        global $USER;
        $params = self::validate_parameters(self::execute_parameters(), ['query' => $query]);
        self::coach_user();
        $userid = (int) $USER->id;
        $result = \local_lmslabs_coach\local\skills::search($userid, (string) $params['query']);
        if ($result['terms']) {
            // Gaps-based suggestions sit beside a real search, so the learner sees both.
            $result['suggestions'] = $result['suggestions']
                ?: \local_lmslabs_coach\local\skills::suggest($userid, 5)['suggestions'];
        }
        return self::json($result);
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
