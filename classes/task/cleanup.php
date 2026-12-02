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
 * Remove expired OAuth codes and tokens, and old nudge records.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cleanup extends \core\task\scheduled_task {
    /**
     * Name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_cleanup', 'local_lmslabs_coach');
    }

    /**
     * Run.
     *
     * @return void
     */
    public function execute() {
        global $DB;
        $now = time();
        $DB->delete_records_select('local_lmslabs_coach_ocode', 'expires < ?', [$now]);
        $expired = $DB->get_records_select('local_lmslabs_coach_otoken', 'expires < ? OR revoked = 1', [$now]);
        foreach ($expired as $token) {
            if ($token->externaltokenid) {
                $DB->delete_records('external_tokens', ['id' => $token->externaltokenid]);
            }
            $DB->delete_records('local_lmslabs_coach_otoken', ['id' => $token->id]);
        }
        $DB->delete_records_select('local_lmslabs_coach_nudges', 'timesent < ?', [$now - 90 * DAYSECS]);
        // People with no coach tokens left lose the app connection role.
        foreach (array_unique(array_map(fn($t) => (int) $t->userid, $expired)) as $userid) {
            \local_lmslabs_coach\local\setup::revoke_ws($userid);
        }
        // Clients nobody has used for 30 days (and with no live tokens) are removed.
        $idle = $now - \local_lmslabs_coach\oauth\server::CLIENT_IDLE;
        $DB->delete_records_select('local_lmslabs_coach_oclient', 'lastused < ? AND timecreated < ? AND clientid NOT IN
            (SELECT clientid FROM {local_lmslabs_coach_otoken} WHERE revoked = 0)', [$idle, $idle]);
        // Reported coach replies are kept only for the review period set by the admin.
        \local_lmslabs_coach\local\reports::cleanup($now);
        // Learn with AI habit days older than a year are not shown anywhere. Lessons done are kept.
        $DB->delete_records_select(
            'local_lmslabs_coach_habit',
            'habit <> ? AND timecreated < ?',
            [\local_lmslabs_coach\local\learning_skills::LESSON, $now - 365 * DAYSECS]
        );
        // Seat history older than two years is not needed for billing.
        $DB->delete_records_select('local_lmslabs_coach_active', 'month < ?', [(int) date('Ym', $now - 730 * DAYSECS)]);
    }
}
