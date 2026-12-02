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
 * Send one nudge, obeying the learner's preferences. Nudge worker only.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class send_nudge extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'userid' => new external_value(PARAM_INT, 'Learner id'),
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'trigger' => new external_value(PARAM_ALPHA, 'Trigger code'),
            'cmid' => new external_value(PARAM_INT, 'Activity', VALUE_DEFAULT, 0),
            'subject' => new external_value(PARAM_TEXT, 'Subject'),
            'body' => new external_value(PARAM_TEXT, 'Body'),
            'aidrafted' => new external_value(PARAM_BOOL, 'Drafted by AI. Labelled for the learner (EU AI Act Art. 50); '
                . 'defaults to true so an older worker never sends unlabelled AI text', VALUE_DEFAULT, true),
        ]);
    }

    /**
     * Send one nudge, obeying the learner's preferences. Nudge worker only.
     *
     * @param mixed $userid Learner id
     * @param mixed $courseid Course id
     * @param mixed $trigger Trigger code
     * @param mixed $cmid Activity
     * @param mixed $subject Subject
     * @param mixed $body Body
     * @param mixed $aidrafted Drafted by AI
     * @return array
     */
    public static function execute($userid, $courseid, $trigger, $cmid, $subject, $body, $aidrafted = true): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'userid' => $userid,
            'courseid' => $courseid,
            'trigger' => $trigger,
            'cmid' => $cmid,
            'subject' => $subject,
            'body' => $body,
            'aidrafted' => $aidrafted,
        ]);
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/lmslabs_coach:nudge', $context);
        \local_lmslabs_coach\licensing\licence::require_feature('nudges');
        return self::json(\local_lmslabs_coach\local\nudges::send(
            $params['userid'],
            $params['courseid'],
            $params['trigger'],
            $params['cmid'],
            $params['subject'],
            $params['body'],
            (bool) $params['aidrafted']
        ));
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
