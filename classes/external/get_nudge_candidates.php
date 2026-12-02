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
 * Learners who match a nudge trigger right now. Nudge worker only.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_nudge_candidates extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'limit' => new external_value(PARAM_INT, 'Page size, up to 1000', VALUE_DEFAULT, 500),
            'offset' => new external_value(PARAM_INT, 'Start of the page, from the previous page\'s next', VALUE_DEFAULT, 0),
        ]);
    }

    /**
     * Learners who match a nudge trigger right now. Nudge worker only.
     *
     * @param int $limit Page size
     * @param int $offset Start of the page
     * @return array
     */
    public static function execute($limit = 500, $offset = 0): array {
        $params = self::validate_parameters(self::execute_parameters(), ['limit' => $limit, 'offset' => $offset]);
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/lmslabs_coach:nudge', $context);
        \local_lmslabs_coach\licensing\licence::require_feature('nudges');
        return self::json(\local_lmslabs_coach\local\nudges::page(null, $params['limit'], max(0, $params['offset'])));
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
