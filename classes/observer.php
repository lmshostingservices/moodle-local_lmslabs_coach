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

namespace local_lmslabs_coach;

/**
 * Event observer: queues a signed webhook to the nudge worker for learning events.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observer {
    /**
     * Queue a webhook. Sending happens in an ad hoc task so page loads never wait on the network.
     *
     * @param \core\event\base $event
     * @return void
     */
    public static function queue_webhook(\core\event\base $event): void {
        global $CFG;
        $url = (string) get_config('local_lmslabs_coach', 'webhookurl');
        if ($url === '' || !licensing\licence::has('nudges')) {
            return;
        }
        $data = $event->get_data();
        if (empty($data['courseid']) || !local\nudges::course_enabled((int) $data['courseid'])) {
            return;
        }
        $userid = (int) ($data['relateduserid'] ?: $data['userid']);
        $payload = [
            'site' => $CFG->wwwroot,
            'event' => $data['eventname'],
            'userid' => $userid,
            'courseid' => (int) $data['courseid'],
            'cmid' => $data['contextlevel'] == CONTEXT_MODULE ? (int) $data['contextinstanceid'] : 0,
            'objectid' => (int) $data['objectid'],
            'time' => (int) $data['timecreated'],
        ];
        $task = new task\send_webhook();
        $task->set_custom_data($payload);
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * Sign a body: HMAC-SHA256 over "timestamp.body".
     *
     * @param string $body
     * @param int $timestamp
     * @param string $secret
     * @return string
     */
    public static function sign(string $body, int $timestamp, string $secret): string {
        return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }
}
