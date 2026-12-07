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
 * Training pathways: the pathway this course belongs to, its target date, and anything holding the course back.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class local_trainingpathways extends base {
    /**
     * Full name of a Training Pathways table.
     *
     * Training Pathways 1.1.1 renamed its tables from local_tp_* to local_trainingpathways_*;
     * older installs keep the old names.
     *
     * @param string $name Table name without its prefix, e.g. 'assignments'.
     * @return string
     */
    private static function tp(string $name): string {
        global $DB;
        static $prefix = null;
        if ($prefix === null) {
            $prefix = $DB->get_manager()->table_exists('local_trainingpathways_assignments') ?
                'local_trainingpathways_' : 'local_tp_';
        }
        return $prefix . $name;
    }

    /**
     * Facts.
     *
     * @param int $courseid
     * @param int $userid
     * @return array
     */
    public function get_snapshot_facts(int $courseid, int $userid): array {
        global $DB;
        $rows = $DB->get_records_sql("SELECT a.id, p.name, a.targetdate
              FROM {" . self::tp('assignments') . "} a
              JOIN {" . self::tp('pathways') . "} p ON p.id = a.pathwayid
              JOIN {" . self::tp('stages') . "} s ON s.pathwayid = p.id
              JOIN {" . self::tp('tasks') . "} t ON t.stageid = s.id
             WHERE a.userid = ? AND a.status = 'active' AND p.status = 'active' AND t.courseid = ?
          ORDER BY a.targetdate ASC", [$userid, $courseid]);
        $facts = [];
        foreach ($rows as $row) {
            $value = format_string($row->name);
            if ((int) $row->targetdate > 0) {
                $value .= ' · ' . get_string('fact_targetdate', 'local_lmslabs_coach', self::day((int) $row->targetdate));
            }
            $facts[] = self::fact('pathway', $value);
        }
        if (class_exists('\local_trainingpathways\sequence_service')) {
            foreach (\local_trainingpathways\sequence_service::blockers($userid, $courseid) as $reason) {
                $facts[] = self::fact('pathwayblocked', \local_lmslabs_coach\local\compat::text((string) $reason, 200));
            }
        }
        return $facts;
    }

    /**
     * The pathway target date as a deadline for this course.
     *
     * @param int $courseid
     * @param int $userid
     * @return array
     */
    public function get_next_steps(int $courseid, int $userid): array {
        global $DB;
        $target = (int) $DB->get_field_sql("SELECT MIN(a.targetdate)
              FROM {" . self::tp('assignments') . "} a
              JOIN {" . self::tp('stages') . "} s ON s.pathwayid = a.pathwayid
              JOIN {" . self::tp('tasks') . "} t ON t.stageid = s.id
             WHERE a.userid = ? AND a.status = 'active' AND a.targetdate > 0 AND t.courseid = ?", [$userid, $courseid]);
        if (
            !$target || $target > time() + 14 * DAYSECS
                || $DB->record_exists_select(
                    'course_completions',
                    'course = ? AND userid = ? AND timecompleted > 0',
                    [$courseid, $userid]
                )
        ) {
            return [];
        }
        return [['name' => get_string('fact_pathway', 'local_lmslabs_coach'), 'priority' => $target < time() ? 1 : 5,
            'due' => $target, 'reason' => get_string('reason_pathway', 'local_lmslabs_coach', self::day($target)),
            'url' => (new \moodle_url('/course/view.php', ['id' => $courseid]))->out(false)]];
    }
}
