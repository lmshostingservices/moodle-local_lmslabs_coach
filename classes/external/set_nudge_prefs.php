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
 * Update the learner's nudge preferences.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class set_nudge_prefs extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'enabled' => new external_value(PARAM_BOOL, 'Nudges on', VALUE_DEFAULT, null),
            'quietstart' => new external_value(PARAM_INT, 'Quiet hours start (0-23)', VALUE_DEFAULT, null),
            'quietend' => new external_value(PARAM_INT, 'Quiet hours end (0-23)', VALUE_DEFAULT, null),
            'maxperday' => new external_value(PARAM_INT, 'Most nudges a day (0-3)', VALUE_DEFAULT, null),
            'weekly' => new external_value(PARAM_BOOL, 'Weekly summary', VALUE_DEFAULT, null),
        ]);
    }

    /**
     * Update the learner's nudge preferences.
     *
     * @param mixed $enabled Nudges on
     * @param mixed $quietstart Quiet hours start (0-23)
     * @param mixed $quietend Quiet hours end (0-23)
     * @param mixed $maxperday Most nudges a day (0-3)
     * @param mixed $weekly Weekly summary
     * @return array
     */
    public static function execute(
        $enabled = null,
        $quietstart = null,
        $quietend = null,
        $maxperday = null,
        $weekly = null
    ): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'enabled' => $enabled,
            'quietstart' => $quietstart,
            'quietend' => $quietend,
            'maxperday' => $maxperday,
            'weekly' => $weekly,
        ]);
        global $USER;
        self::validate_context(\context_user::instance($USER->id));
        $prefs = array_filter($params, fn($v) => $v !== null);
        return self::json(\local_lmslabs_coach\local\prefs::set((int) $USER->id, $prefs));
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
