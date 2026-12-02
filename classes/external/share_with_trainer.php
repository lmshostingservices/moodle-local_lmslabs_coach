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
 * Send a short message the learner approved to their trainer.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class share_with_trainer extends api {
    /** Messages a learner can send to trainers each day. */
    const DAILY_LIMIT = 5;

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'message' => new external_value(PARAM_TEXT, 'Message the learner approved'),
            'confirmed' => new external_value(PARAM_BOOL, 'The learner said yes', VALUE_DEFAULT, false),
        ]);
    }

    /**
     * Send a short message the learner approved to their trainer.
     *
     * @param mixed $courseid Course id
     * @param mixed $message Message the learner approved
     * @param mixed $confirmed The learner said yes
     * @return array
     */
    public static function execute($courseid, $message, $confirmed = false): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid,
            'message' => $message,
            'confirmed' => $confirmed,
        ]);
        global $USER;
        $course = self::learner_course($params['courseid']);
        self::require_confirmed($params['confirmed']);
        // A few messages a day is plenty; this stops a looping client from flooding trainers.
        $cache = \cache::make_from_params(\cache_store::MODE_APPLICATION, 'local_lmslabs_coach', 'shares');
        $key = $USER->id . '_' . date('Ymd');
        $count = (int) $cache->get($key);
        if ($count >= self::DAILY_LIMIT) {
            throw new \moodle_exception('sharelimit', 'local_lmslabs_coach');
        }
        $cache->set($key, $count + 1);
        $context = \context_course::instance($course->id);
        $groups = groups_get_all_groups($course->id, $USER->id);
        $trainers = get_enrolled_users($context, 'local/lmslabs_coach:viewcohort', 0, 'u.*', null, 0, 0, true);
        if ($groups) {
            $ingroup = [];
            foreach ($groups as $group) {
                $ingroup += get_enrolled_users($context, 'local/lmslabs_coach:viewcohort', $group->id, 'u.*', null, 0, 0, true);
            }
            // No trainer in the learner's groups: only trainers who see every group may get it, never a trainer
            // of another group who can't see this learner.
            $trainers = $ingroup ?: array_filter(
                $trainers,
                fn($t) => has_capability('moodle/site:accessallgroups', $context, $t)
            );
        }
        $text = \core_text::substr(trim($params['message']), 0, 1000);
        $sent = 0;
        foreach ($trainers as $trainer) {
            if ($trainer->id == $USER->id) {
                continue;
            }
            $message = new \core\message\message();
            $message->component = 'local_lmslabs_coach';
            $message->name = 'learnershare';
            $message->userfrom = $USER;
            $message->userto = $trainer;
            $message->subject = get_string('share_subject', 'local_lmslabs_coach', (object) ['name' => fullname($USER),
                'course' => format_string($course->shortname)]);
            $message->fullmessage = $text;
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = \html_writer::tag('p', s($text));
            $message->smallmessage = $text;
            // Moodle only delivers plugin messages as notifications; a personal message (notification 0) from a plugin
            // provider is dropped by message_send() without an error.
            $message->notification = 1;
            $message->contexturl = (new \moodle_url('/local/lmslabs_coach/cohort.php', ['courseid' => $course->id]))->out(false);
            $message->contexturlname = get_string('insights_title', 'local_lmslabs_coach');
            $message->courseid = $course->id;
            $sent += message_send($message) ? 1 : 0;
        }
        if (!$sent) {
            // Never tell the learner it was sent when nobody received it.
            $cache->set($key, $count);
            throw new \moodle_exception('share_nobody', 'local_lmslabs_coach');
        }
        return ['id' => $sent];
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
