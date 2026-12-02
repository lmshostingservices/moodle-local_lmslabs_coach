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

namespace local_lmslabs_coach\coach\builtin;

/**
 * Recertify: when this course resets the learner's progress, so the coach can warn them before it happens.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class local_recertify extends base {
    /**
     * The next reset date for this learner.
     *
     * @param int $courseid
     * @param int $userid
     * @return int 0 when nothing is scheduled.
     */
    protected function next_reset(int $courseid, int $userid): int {
        global $CFG, $DB;
        $schedule = $DB->get_record('local_recertify_schedule', ['courseid' => $courseid, 'enabled' => 1], '*', IGNORE_MULTIPLE);
        if (!$schedule) {
            return 0;
        }
        require_once($CFG->dirroot . '/local/recertify/lib.php');
        if (!function_exists('local_recertify_next_reset_time')) {
            return 0;
        }
        $timestart = (int) $DB->get_field_sql('SELECT MIN(ue.timestart) FROM {user_enrolments} ue
            JOIN {enrol} e ON e.id = ue.enrolid WHERE e.courseid = ? AND ue.userid = ?', [$courseid, $userid]);
        $completed = (int) $DB->get_field('course_completions', 'timecompleted', ['course' => $courseid, 'userid' => $userid]);
        return (int) local_recertify_next_reset_time($schedule, $timestart, time(), $completed);
    }

    /**
     * Facts.
     *
     * @param int $courseid
     * @param int $userid
     * @return array
     */
    public function get_snapshot_facts(int $courseid, int $userid): array {
        $reset = $this->next_reset($courseid, $userid);
        return $reset ? [self::fact('recertify', self::day($reset))] : [];
    }

    /**
     * A reminder in the last 30 days before the reset, while the course is not yet complete again.
     *
     * @param int $courseid
     * @param int $userid
     * @return array
     */
    public function get_next_steps(int $courseid, int $userid): array {
        $reset = $this->next_reset($courseid, $userid);
        if (!$reset || $reset > time() + 30 * DAYSECS) {
            return [];
        }
        return [['name' => get_string('fact_recertify', 'local_lmslabs_coach'), 'priority' => 5, 'due' => $reset,
            'reason' => get_string('reason_recertify', 'local_lmslabs_coach', self::day($reset)),
            'url' => (new \moodle_url('/course/view.php', ['id' => $courseid]))->out(false)]];
    }
}
