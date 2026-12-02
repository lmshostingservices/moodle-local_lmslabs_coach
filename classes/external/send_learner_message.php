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
 * Send a check-in message the trainer approved to learners.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class send_learner_message extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'userids' => new external_multiple_structure(
                new external_value(PARAM_INT, 'Learner ids'),
                'Learner ids',
                VALUE_REQUIRED
            ),
            'message' => new external_value(PARAM_TEXT, 'Message the trainer approved'),
            'confirmed' => new external_value(PARAM_BOOL, 'The trainer approved this message', VALUE_DEFAULT, false),
        ]);
    }

    /**
     * Send a check-in message the trainer approved to learners.
     *
     * @param mixed $courseid Course id
     * @param array $userids Learner ids
     * @param mixed $message Message the trainer approved
     * @param mixed $confirmed The trainer approved this message
     * @return array
     */
    public static function execute($courseid, array $userids, $message, $confirmed = false): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid,
            'userids' => $userids,
            'message' => $message,
            'confirmed' => $confirmed,
        ]);
        $course = self::trainer_course($params['courseid'], 'local/lmslabs_coach:messagelearners');
        self::require_confirmed($params['confirmed']);
        return ['id' => self::deliver($course, $params['userids'], $params['message'])];
    }

    /**
     * Send the check-in to each learner the trainer can see. Returns how many received it.
     *
     * @param \stdClass $course
     * @param int[] $userids
     * @param string $message
     * @return int
     */
    public static function deliver(\stdClass $course, array $userids, string $message): int {
        global $USER;
        $context = \context_course::instance($course->id);
        $text = \core_text::substr(trim($message), 0, 2000);
        $sent = 0;
        foreach (array_unique($userids) as $userid) {
            if (
                !is_enrolled($context, $userid, '', true)
                    || !\local_lmslabs_coach\local\access::can_see_user($course, (int) $userid)
            ) {
                continue;
            }
            $note = new \core\message\message();
            $note->component = 'local_lmslabs_coach';
            $note->name = 'checkin';
            $note->userfrom = $USER;
            $note->userto = \core_user::get_user($userid);
            $note->subject = format_string($course->shortname);
            $note->fullmessage = $text;
            $note->fullmessageformat = FORMAT_PLAIN;
            $note->fullmessagehtml = \html_writer::tag('p', s($text));
            $note->smallmessage = $text;
            // Moodle only delivers plugin messages as notifications; a personal message (notification 0) from a plugin
            // provider is dropped by message_send() without an error.
            $note->notification = 1;
            $note->contexturl = (new \moodle_url('/local/lmslabs_coach/index.php', ['courseid' => $course->id]))->out(false);
            $note->contexturlname = format_string($course->fullname, true, ['context' => $context]);
            $note->courseid = $course->id;
            $sent += message_send($note) ? 1 : 0;
        }
        return $sent;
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
