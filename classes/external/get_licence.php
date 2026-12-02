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
 * The site's Completion Coach plan, features and AI source.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_licence extends api {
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
     * The site's Completion Coach plan, features and AI source.
     *
     * @return array
     */
    public static function execute(): array {
        $params = [];
        global $CFG;
        self::validate_context(\context_system::instance());
        $status = \local_lmslabs_coach\licensing\licence::status();
        $client = \local_lmslabs_coach\ai\factory::client();
        return self::json([
            'plan' => $status['plan'],
            'valid' => $status['valid'],
            'reason' => $status['reason'],
            'features' => $status['features'],
            'pilot' => $status['pilot'],
            'expires' => $status['expires'],
            'byok' => $status['byok'],
            'aisource' => $client ? $client->source() : 'none',
            'moodle' => has_capability('moodle/site:config', \context_system::instance()) ? $CFG->release : '',
            'branch' => (int) $CFG->branch,
            'plugin' => get_config('local_lmslabs_coach', 'release'),
            'sitename' => format_string(get_site()->fullname),
            'accent' => (string) get_config('local_lmslabs_coach', 'accent'),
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
