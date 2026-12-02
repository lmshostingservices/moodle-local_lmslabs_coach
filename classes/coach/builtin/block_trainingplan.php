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
 * Training plan: the planned start and finish for this course in the learner's plan.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class block_trainingplan extends base {
    /**
     * Facts.
     *
     * @param int $courseid
     * @param int $userid
     * @return array
     */
    public function get_snapshot_facts(int $courseid, int $userid): array {
        global $DB;
        $rows = $DB->get_records(
            'block_trainingplan_userseq',
            ['userid' => $userid, 'courseid' => $courseid],
            'enddate DESC',
            'id, startdate, enddate',
            0,
            1
        );
        $row = reset($rows);
        if (!$row || (int) $row->enddate <= 0) {
            return [];
        }
        return [self::fact('planfinish', self::day((int) $row->enddate))];
    }
}
