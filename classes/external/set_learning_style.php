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
 * Save the learner's own choices for how course material is presented to them.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class set_learning_style extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'chunk' => new external_value(PARAM_ALPHA, 'short, standard or long; empty to keep', VALUE_DEFAULT, ''),
            'format' => new external_value(
                PARAM_ALPHA,
                'steps, summary, story or questions; empty to keep',
                VALUE_DEFAULT,
                ''
            ),
            'plain' => new external_value(PARAM_INT, '1 plain English, 0 not, -1 keep', VALUE_DEFAULT, -1),
            'checks' => new external_value(PARAM_INT, '1 quick check after each part, 0 not, -1 keep', VALUE_DEFAULT, -1),
            'focus' => new external_value(PARAM_INT, '1 one thing at a time, 0 not, -1 keep', VALUE_DEFAULT, -1),
            'examples' => new external_value(PARAM_INT, '1 workplace examples, 0 not, -1 keep', VALUE_DEFAULT, -1),
            'confirmed' => new external_value(PARAM_BOOL, 'The learner chose these'),
        ]);
    }

    /**
     * Save the learning style.
     *
     * @param mixed $chunk
     * @param mixed $format
     * @param mixed $plain
     * @param mixed $checks
     * @param mixed $focus
     * @param mixed $examples
     * @param mixed $confirmed
     * @return array
     */
    public static function execute(
        $chunk = '',
        $format = '',
        $plain = -1,
        $checks = -1,
        $focus = -1,
        $examples = -1,
        $confirmed = false
    ): array {
        global $USER;
        $params = self::validate_parameters(self::execute_parameters(), compact(
            'chunk',
            'format',
            'plain',
            'checks',
            'focus',
            'examples',
            'confirmed'
        ));
        self::require_confirmed($params['confirmed']);
        self::coach_user();
        $changes = [];
        if ($params['chunk'] !== '') {
            if (!isset(\local_lmslabs_coach\local\learning_style::CHUNKS[$params['chunk']])) {
                throw new \invalid_parameter_exception('Unknown chunk size');
            }
            $changes['chunk'] = $params['chunk'];
        }
        if ($params['format'] !== '') {
            if (!in_array($params['format'], \local_lmslabs_coach\local\learning_style::FORMATS, true)) {
                throw new \invalid_parameter_exception('Unknown format');
            }
            $changes['format'] = $params['format'];
        }
        foreach (['plain', 'checks', 'focus', 'examples'] as $flag) {
            if ($params[$flag] >= 0) {
                $changes[$flag] = (bool) $params[$flag];
            }
        }
        $style = \local_lmslabs_coach\local\learning_style::set((int) $USER->id, $changes);
        return self::json(['style' => $style, 'guidance' => \local_lmslabs_coach\local\learning_style::guidance($style)]);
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
