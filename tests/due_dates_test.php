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

use local_lmslabs_coach\local\dates;
use local_lmslabs_coach\local\due_dates;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\local\due_dates::class)]
/**
 * Bulk due dates give the same answers as the one-learner lookups, with a fixed number of queries.
 *
 * @package    local_lmslabs_coach
 * @category   test
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_lmslabs_coach\local\due_dates
 */
final class due_dates_test extends \advanced_testcase {
    public function test_same_answers_as_dates(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $base = time() + WEEKSECS;
        $quiz = $gen->create_module('quiz', ['course' => $course->id, 'timeclose' => $base]);
        $assign = $gen->create_module('assign', ['course' => $course->id, 'duedate' => $base]);
        $team = $gen->create_module('assign', ['course' => $course->id, 'duedate' => $base, 'teamsubmission' => 1]);
        $users = [];
        for ($i = 0; $i < 5; $i++) {
            $users[$i] = $gen->create_user();
            $gen->enrol_user($users[$i]->id, $course->id, 'student');
        }
        $g1 = $gen->create_group(['courseid' => $course->id]);
        $g2 = $gen->create_group(['courseid' => $course->id]);
        $gen->create_group_member(['groupid' => $g1->id, 'userid' => $users[1]->id]);
        $gen->create_group_member(['groupid' => $g1->id, 'userid' => $users[2]->id]);
        $gen->create_group_member(['groupid' => $g2->id, 'userid' => $users[2]->id]);
        $gen->create_group_member(['groupid' => $g2->id, 'userid' => $users[3]->id]);

        $DB->insert_record('quiz_overrides', ['quiz' => $quiz->id, 'groupid' => $g1->id, 'timeclose' => $base + DAYSECS]);
        $DB->insert_record('quiz_overrides', ['quiz' => $quiz->id, 'groupid' => $g2->id, 'timeclose' => $base + 3 * DAYSECS]);
        $DB->insert_record('quiz_overrides', ['quiz' => $quiz->id, 'userid' => $users[0]->id, 'timeclose' => $base - DAYSECS]);
        $DB->insert_record('assign_overrides', ['assignid' => $assign->id, 'groupid' => $g2->id, 'duedate' => $base + DAYSECS,
            'sortorder' => 1]);
        $DB->insert_record('assign_overrides', ['assignid' => $assign->id, 'groupid' => $g1->id, 'duedate' => $base + 2 * DAYSECS,
            'sortorder' => 2]);
        $DB->insert_record('assign_overrides', ['assignid' => $assign->id, 'userid' => $users[4]->id,
            'duedate' => $base - 2 * DAYSECS]);
        $DB->insert_record('assign_user_flags', ['assignment' => $assign->id, 'userid' => $users[3]->id,
            'extensionduedate' => $base + 5 * DAYSECS, 'locked' => 0, 'mailed' => 0, 'workflowstate' => '',
            'allocatedmarker' => 0]);
        $DB->insert_record('assign_submission', ['assignment' => $assign->id, 'userid' => $users[1]->id, 'groupid' => 0,
            'status' => 'submitted', 'latest' => 1, 'attemptnumber' => 0, 'timecreated' => time(), 'timemodified' => time()]);
        $DB->insert_record('assign_submission', ['assignment' => $team->id, 'userid' => 0, 'groupid' => $g1->id,
            'status' => 'submitted', 'latest' => 1, 'attemptnumber' => 0, 'timecreated' => time(), 'timemodified' => time()]);

        $modinfo = get_fast_modinfo($course);
        $cms = [$modinfo->get_cm($quiz->cmid), $modinfo->get_cm($assign->cmid), $modinfo->get_cm($team->cmid)];
        $before = $DB->perf_get_reads();
        $dues = due_dates::for_cms($cms);
        $this->assertLessThanOrEqual(25, $DB->perf_get_reads() - $before, 'Loading is a fixed number of queries');

        $before = $DB->perf_get_reads();
        $answers = [];
        foreach ($users as $user) {
            $answers[$user->id] = [
                $dues->quiz_close($cms[0], $user->id),
                $dues->assign_due($cms[1], $user->id),
                $dues->assign_submission($cms[1], $user->id)->status ?? null,
                $dues->assign_submission($cms[2], $user->id)->status ?? null,
            ];
        }
        $this->assertSame(0, $DB->perf_get_reads() - $before, 'No queries per learner');

        foreach ($users as $user) {
            $this->assertSame([
                dates::quiz_close($cms[0], $user->id),
                dates::assign_due($cms[1], $user->id),
                dates::assign_submission($cms[1], $user->id)->status ?? null,
                dates::assign_submission($cms[2], $user->id)->status ?? null,
            ], $answers[$user->id]);
        }
        $this->assertSame($base + 3 * DAYSECS, $answers[$users[2]->id][0], 'Most generous quiz group wins');
        $this->assertSame($base + 5 * DAYSECS, $answers[$users[3]->id][1], 'Extension wins');
        $this->assertTrue($dues->may_be_due_soon($cms[1], time()), 'Overrides may bring the date forward');
    }
}
