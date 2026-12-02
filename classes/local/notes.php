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
 * Learner-owned coach notes. The learner can see and delete them at any time.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class notes {
    /**
     * List notes.
     *
     * @param int $userid
     * @param int $courseid 0 for all courses.
     * @param int $limit
     * @return array
     */
    public static function list(int $userid, int $courseid = 0, int $limit = 50): array {
        global $DB;
        $params = ['userid' => $userid];
        if ($courseid) {
            $params['courseid'] = $courseid;
        }
        $records = $DB->get_records('local_lmslabs_coach_notes', $params, 'timemodified DESC', '*', 0, $limit);
        return array_values(array_map(fn($r) => [
            'id' => (int) $r->id,
            'courseid' => (int) $r->courseid,
            'topic' => (string) $r->topic,
            'note' => (string) $r->note,
            'timemodified' => (int) $r->timemodified,
        ], $records));
    }

    /**
     * Save a note.
     *
     * @param int $userid
     * @param int $courseid
     * @param string $topic
     * @param string $note
     * @param int $id Existing note to update, or 0.
     * @return int
     */
    public static function save(int $userid, int $courseid, string $topic, string $note, int $id = 0): int {
        global $DB;
        $now = time();
        $note = \core_text::substr(trim($note), 0, 2000);
        $topic = \core_text::substr(trim($topic), 0, 255);
        if ($id) {
            $record = $DB->get_record('local_lmslabs_coach_notes', ['id' => $id, 'userid' => $userid], '*', MUST_EXIST);
            $record->topic = $topic;
            $record->note = $note;
            $record->timemodified = $now;
            $DB->update_record('local_lmslabs_coach_notes', $record);
            return $id;
        }
        return (int) $DB->insert_record('local_lmslabs_coach_notes', (object) [
            'userid' => $userid, 'courseid' => $courseid, 'topic' => $topic, 'note' => $note,
            'timecreated' => $now, 'timemodified' => $now,
        ]);
    }

    /**
     * Delete a note owned by the user.
     *
     * @param int $userid
     * @param int $id
     * @return bool
     */
    public static function delete(int $userid, int $id): bool {
        global $DB;
        if (!$DB->record_exists('local_lmslabs_coach_notes', ['id' => $id, 'userid' => $userid])) {
            return false;
        }
        $DB->delete_records('local_lmslabs_coach_notes', ['id' => $id, 'userid' => $userid]);
        return true;
    }
}
