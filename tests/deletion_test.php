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

#[\PHPUnit\Framework\Attributes\CoversNothing]
/**
 * Deleting a user or a course leaves no coach data behind.
 *
 * @package    local_lmslabs_coach
 * @category   test
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class deletion_test extends \advanced_testcase {
    /**
     * Coach rows for one learner in one course, plus a policy and a question link.
     *
     * @param int $userid
     * @param \stdClass $course
     * @param int $cmid
     * @return void
     */
    protected function add_rows(int $userid, \stdClass $course, int $cmid): void {
        global $DB;
        $now = time();
        $DB->insert_record('local_lmslabs_coach_notes', ['userid' => $userid, 'courseid' => $course->id, 'topic' => 't',
            'note' => 'n', 'timecreated' => $now, 'timemodified' => $now]);
        $DB->insert_record('local_lmslabs_coach_log', ['userid' => $userid, 'courseid' => $course->id, 'cmids' => '',
            'rungs' => '', 'minutes' => 1, 'source' => 'moodle', 'timecreated' => $now]);
        $DB->insert_record('local_lmslabs_coach_practice', ['userid' => $userid, 'courseid' => $course->id, 'cmid' => $cmid,
            'topic' => 't', 'total' => 5, 'correct' => 4, 'shared' => 0, 'timecreated' => $now]);
        $DB->insert_record('local_lmslabs_coach_prefs', ['userid' => $userid, 'enabled' => 1, 'quietstart' => 21,
            'quietend' => 8, 'maxperday' => 1, 'weekly' => 0, 'timemodified' => $now]);
        $DB->insert_record('local_lmslabs_coach_active', ['userid' => $userid, 'month' => (int) date('Ym'),
            'timecreated' => $now]);
        $DB->insert_record('local_lmslabs_coach_policy', ['cmid' => $cmid, 'courseid' => $course->id, 'policy' => 'off',
            'usermodified' => 0, 'timemodified' => $now]);
        $DB->insert_record('local_lmslabs_coach_qmap', ['courseid' => $course->id, 'questionid' => 1, 'targetcmid' => $cmid,
            'targetsection' => 0, 'minutes' => 0, 'approved' => 1, 'usermodified' => 0, 'timemodified' => $now]);
    }

    public function test_deleting_a_user_removes_their_coach_data(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $page = $gen->create_module('page', ['course' => $course->id]);
        $user = $gen->create_user();
        $keep = $gen->create_user();
        $gen->enrol_user($user->id, $course->id, 'student');
        $gen->enrol_user($keep->id, $course->id, 'student');
        $this->add_rows($user->id, $course, $page->cmid);
        $DB->insert_record('local_lmslabs_coach_notes', ['userid' => $keep->id, 'courseid' => $course->id, 'topic' => 't',
            'note' => 'other learner', 'timecreated' => time(), 'timemodified' => time()]);

        delete_user($user);

        foreach (['notes', 'log', 'practice', 'prefs', 'active'] as $table) {
            $this->assertSame(0, $DB->count_records('local_lmslabs_coach_' . $table, ['userid' => $user->id]), $table);
        }
        $this->assertSame(1, $DB->count_records('local_lmslabs_coach_notes', ['userid' => $keep->id]));
        // The course's policy and question links belong to the course, not the learner.
        $this->assertSame(1, $DB->count_records('local_lmslabs_coach_policy', ['courseid' => $course->id]));
    }

    public function test_deleting_a_course_removes_its_coach_data(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $other = $gen->create_course();
        $page = $gen->create_module('page', ['course' => $course->id]);
        $otherpage = $gen->create_module('page', ['course' => $other->id]);
        $user = $gen->create_user();
        $this->add_rows($user->id, $course, $page->cmid);
        $DB->insert_record('local_lmslabs_coach_notes', ['userid' => $user->id, 'courseid' => $other->id, 'topic' => 't',
            'note' => 'other course', 'timecreated' => time(), 'timemodified' => time()]);
        $DB->insert_record('local_lmslabs_coach_policy', ['cmid' => $otherpage->cmid, 'courseid' => $other->id,
            'policy' => 'off', 'usermodified' => 0, 'timemodified' => time()]);

        delete_course($course, false);

        foreach (['notes', 'log', 'practice', 'policy', 'qmap'] as $table) {
            $this->assertSame(0, $DB->count_records('local_lmslabs_coach_' . $table, ['courseid' => $course->id]), $table);
        }
        $this->assertSame(1, $DB->count_records('local_lmslabs_coach_notes', ['courseid' => $other->id]));
        $this->assertSame(1, $DB->count_records('local_lmslabs_coach_policy', ['courseid' => $other->id]));
        // Site-wide rows (nudge preferences, active months) stay with the user.
        $this->assertSame(1, $DB->count_records('local_lmslabs_coach_prefs', ['userid' => $user->id]));
    }
}
