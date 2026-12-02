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
 * Face-to-face workshops: the learner's next booked session for this course.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class local_workshops extends base {
    /**
     * The next booked workshop.
     *
     * @param int $courseid
     * @param int $userid
     * @return \stdClass|null
     */
    protected function next_booking(int $courseid, int $userid): ?\stdClass {
        global $DB;
        $rows = $DB->get_records_sql("SELECT w.id, w.workshopname, w.startdatetime, w.venue
              FROM {local_workshops} w
              JOIN {local_workshop_participants} p ON p.workshopid = w.id
             WHERE w.courseid = ? AND p.userid = ? AND p.bookingstatus IN ('Booked', 'Confirmed') AND w.startdatetime > ?
          ORDER BY w.startdatetime ASC", [$courseid, $userid, time()], 0, 1);
        return reset($rows) ?: null;
    }

    /**
     * Facts.
     *
     * @param int $courseid
     * @param int $userid
     * @return array
     */
    public function get_snapshot_facts(int $courseid, int $userid): array {
        $booking = $this->next_booking($courseid, $userid);
        if (!$booking) {
            return [];
        }
        $value = format_string($booking->workshopname) . ' · '
            . userdate((int) $booking->startdatetime, get_string('strftimedaydatetime', 'langconfig'));
        if (trim((string) $booking->venue) !== '') {
            $value .= ' · ' . format_string($booking->venue);
        }
        return [self::fact('workshop', $value)];
    }

    /**
     * A reminder in the two days before the workshop.
     *
     * @param int $courseid
     * @param int $userid
     * @return array
     */
    public function get_next_steps(int $courseid, int $userid): array {
        $booking = $this->next_booking($courseid, $userid);
        if (!$booking || (int) $booking->startdatetime > time() + 2 * DAYSECS) {
            return [];
        }
        return [['name' => format_string($booking->workshopname), 'priority' => 1, 'due' => (int) $booking->startdatetime,
            'reason' => get_string(
                'reason_workshop',
                'local_lmslabs_coach',
                userdate((int) $booking->startdatetime, get_string('strftimedaydatetime', 'langconfig'))
            ), 'url' => '']];
    }
}
