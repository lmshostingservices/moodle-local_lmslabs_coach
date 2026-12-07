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

namespace local_lmslabs_coach\task;

/**
 * Daily: ask the LMS Labs licence server how the Bring your own AI subscription stands (installing a renewed key
 * when there is one), report this month's active learner count for billing (a count only, no personal data),
 * and tell site admins when the subscription needs attention.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class licence_check extends \core\task\scheduled_task {
    /**
     * Name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_licencecheck', 'local_lmslabs_coach');
    }

    /**
     * Run.
     *
     * @return void
     */
    public function execute() {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        // A plan key from the LMS Labs coach services renews itself while the unlock stands.
        if (\local_lmslabs_coach\local\cloud::renewal_due()) {
            $renewed = \local_lmslabs_coach\local\cloud::register();
            mtrace('LMS Labs coach services: ' .
                ($renewed['ok'] ? 'plan key renewed' : 'renewal failed (' . $renewed['error'] . ')'));
        }
        $remote = \local_lmslabs_coach\licensing\subscription::check();
        if ($remote) {
            mtrace("Bring your own AI subscription: {$remote['state']}");
            self::notify_admins($remote);
        }
        $status = \local_lmslabs_coach\licensing\licence::status();
        set_config('licencestatus', json_encode($status), 'local_lmslabs_coach');
        mtrace("Completion Coach plan: {$status['plan']}, active learners this month: {$status['active']}");

        $endpoint = (string) get_config('local_lmslabs_coach', 'usageurl');
        $key = (string) get_config('local_lmslabs_coach', 'licencekey');
        if ($endpoint === '' || $key === '') {
            return;
        }
        $curl = new \curl();
        $curl->setHeader(['Content-Type: application/json', 'Authorization: Bearer ' . $key,
            'X-LMSLabs-Site: ' . parse_url($CFG->wwwroot, PHP_URL_HOST)]);
        $curl->post($endpoint, json_encode([
            'site' => parse_url($CFG->wwwroot, PHP_URL_HOST),
            'month' => date('Y-m'),
            'activelearners' => $status['active'],
            'moodle' => $CFG->release,
            'plugin' => get_config('local_lmslabs_coach', 'version'),
        ]), ['CURLOPT_TIMEOUT' => 10]);
    }

    /**
     * Message site admins once each time the subscription moves into a state that needs them.
     *
     * @param array $remote The licence server's answer.
     * @return void
     */
    public static function notify_admins(array $remote): void {
        $state = (string) $remote['state'];
        $last = (string) get_config('local_lmslabs_coach', 'byoknotified');
        set_config('byoknotified', $state, 'local_lmslabs_coach');
        if ($state === $last || !in_array($state, ['past_due', 'grace', 'cancelled', 'expired', 'revoked'], true)) {
            return;
        }
        $url = new \moodle_url('/local/lmslabs_coach/byok.php');
        $until = (int) ($remote['graceuntil'] ?? 0);
        $a = (object) [
            'date' => $until ? userdate($until, get_string('strftimedate', 'langconfig')) : '',
            'url' => $url->out(false),
        ];
        foreach (get_admins() as $admin) {
            $message = new \core\message\message();
            $message->component = 'local_lmslabs_coach';
            $message->name = 'licence';
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = $admin;
            $message->subject = get_string('byok_msg_subject_' . $state, 'local_lmslabs_coach');
            $message->fullmessage = get_string('byok_msg_' . $state, 'local_lmslabs_coach', $a);
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = '';
            $message->smallmessage = $message->subject;
            // Moodle drops plugin messages sent with notification=0.
            $message->notification = 1;
            $message->contexturl = $a->url;
            $message->contexturlname = get_string('byok_title', 'local_lmslabs_coach');
            message_send($message);
        }
    }
}
