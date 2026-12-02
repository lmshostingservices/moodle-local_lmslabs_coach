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

namespace local_lmslabs_coach\local;

/**
 * The coaching log: when coaching happened, on which activities, and which help rungs were used.
 * It never stores what was said.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class coach_log {
    /**
     * Record a session.
     *
     * @param int $userid
     * @param int $courseid
     * @param int[] $cmids
     * @param int[] $rungs
     * @param int $minutes
     * @param string $source claude or moodle
     * @param int $taps Messages sent by tapping a choice card
     * @param int $typed Messages typed
     * @param string[] $practice Practice rounds, "topic: right/total"
     * @return int
     */
    public static function record(
        int $userid,
        int $courseid,
        array $cmids,
        array $rungs,
        int $minutes,
        string $source = 'claude',
        int $taps = 0,
        int $typed = 0,
        array $practice = []
    ): int {
        global $DB;
        $cmids = array_values(array_unique(array_filter(array_map('intval', $cmids))));
        $rungs = array_values(array_unique(array_filter(array_map('intval', $rungs), fn($r) => $r >= 1 && $r <= 6)));
        sort($rungs);
        return (int) $DB->insert_record('local_lmslabs_coach_log', (object) [
            'userid' => $userid,
            'courseid' => $courseid,
            'cmids' => implode(',', $cmids),
            'rungs' => implode(',', $rungs),
            'minutes' => max(0, min(600, $minutes)),
            'source' => $source === 'moodle' ? 'moodle' : 'claude',
            'taps' => max(0, min(9999, $taps)),
            'typed' => max(0, min(9999, $typed)),
            'practice' => self::practice($practice),
            'timecreated' => time(),
        ]);
    }

    /**
     * Update a session that is still going. Only the learner's own row.
     *
     * @param int $id
     * @param int $userid
     * @param int[] $cmids
     * @param int[] $rungs
     * @param int $minutes
     * @param int $taps Messages sent by tapping a choice card
     * @param int $typed Messages typed
     * @param string[] $practice Practice rounds, "topic: right/total"
     * @return bool False if the row is gone or not theirs
     */
    public static function update(
        int $id,
        int $userid,
        array $cmids,
        array $rungs,
        int $minutes,
        int $taps = 0,
        int $typed = 0,
        array $practice = []
    ): bool {
        global $DB;
        if (!$DB->record_exists('local_lmslabs_coach_log', ['id' => $id, 'userid' => $userid])) {
            return false;
        }
        $cmids = array_values(array_unique(array_filter(array_map('intval', $cmids))));
        $rungs = array_values(array_unique(array_filter(array_map('intval', $rungs), fn($r) => $r >= 1 && $r <= 6)));
        sort($rungs);
        $DB->update_record('local_lmslabs_coach_log', (object) ['id' => $id, 'cmids' => implode(',', $cmids),
            'rungs' => implode(',', $rungs), 'minutes' => max(0, min(600, $minutes)),
            'taps' => max(0, min(9999, $taps)), 'typed' => max(0, min(9999, $typed)),
            'practice' => self::practice($practice)]);
        return true;
    }

    /**
     * Practice rounds as stored: the latest ones that fit in 255 characters.
     *
     * @param string[] $rounds
     * @return string
     */
    protected static function practice(array $rounds): string {
        $out = '';
        foreach (array_reverse($rounds) as $round) {
            $round = trim(str_replace(';', ',', (string) $round));
            $next = $out === '' ? $round : $round . '; ' . $out;
            if (\core_text::strlen($next) > 255) {
                break;
            }
            $out = $next;
        }
        return $out;
    }

    /**
     * Log entries for a learner in a course, with activity names and rung labels.
     *
     * @param int $userid
     * @param int $courseid
     * @param int $cmid Only sessions that touched this activity, or 0.
     * @return array
     */
    public static function for_learner(int $userid, int $courseid, int $cmid = 0): array {
        global $DB;
        $course = get_course($courseid);
        $modinfo = get_fast_modinfo($course);
        $cms = $modinfo->get_cms();
        $rows = $DB->get_records(
            'local_lmslabs_coach_log',
            ['userid' => $userid, 'courseid' => $courseid],
            'timecreated DESC',
            '*',
            0,
            500
        );
        $result = [];
        foreach ($rows as $row) {
            $ids = $row->cmids === '' || $row->cmids === null ? [] : array_map('intval', explode(',', $row->cmids));
            if ($cmid && !in_array($cmid, $ids, true)) {
                continue;
            }
            $rungs = $row->rungs === '' || $row->rungs === null ? [] : array_map('intval', explode(',', $row->rungs));
            $result[] = [
                'id' => (int) $row->id,
                'time' => (int) $row->timecreated,
                'minutes' => (int) $row->minutes,
                'source' => $row->source,
                'activities' => array_values(array_map(fn($id) => isset($cms[$id]) ? $cms[$id]->get_formatted_name()
                    : get_string('deletedactivity', 'local_lmslabs_coach'), $ids)),
                'rungs' => $rungs,
                'rungnames' => array_map(fn($r) => get_string('rung_' . policy::RUNGS[$r], 'local_lmslabs_coach'), $rungs),
                'reveal' => in_array(6, $rungs, true),
            ];
        }
        return $result;
    }
}
