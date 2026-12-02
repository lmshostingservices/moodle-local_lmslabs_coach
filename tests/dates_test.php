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

#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\local\dates::class)]
/**
 * Learner-specific dates: user and group overrides, extensions and team submissions.
 *
 * @package    local_lmslabs_coach
 * @category   test
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_lmslabs_coach\local\dates
 */
final class dates_test extends \advanced_testcase {
    public function test_quiz_close_follows_overrides(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $base = time() + WEEKSECS;
        $quiz = $gen->create_module('quiz', ['course' => $course->id, 'timeclose' => $base]);
        [$ann, $ben, $cat] = [$gen->create_user(), $gen->create_user(), $gen->create_user()];
        foreach ([$ann, $ben, $cat] as $u) {
            $gen->enrol_user($u->id, $course->id, 'student');
        }
        $g1 = $gen->create_group(['courseid' => $course->id]);
        $g2 = $gen->create_group(['courseid' => $course->id]);
        $gen->create_group_member(['groupid' => $g1->id, 'userid' => $ben->id]);
        $gen->create_group_member(['groupid' => $g1->id, 'userid' => $cat->id]);
        $gen->create_group_member(['groupid' => $g2->id, 'userid' => $cat->id]);
        $DB->insert_record('quiz_overrides', ['quiz' => $quiz->id, 'groupid' => $g1->id, 'timeclose' => $base + DAYSECS]);
        $DB->insert_record('quiz_overrides', ['quiz' => $quiz->id, 'groupid' => $g2->id, 'timeclose' => $base + 3 * DAYSECS]);
        $DB->insert_record('quiz_overrides', ['quiz' => $quiz->id, 'userid' => $ann->id, 'timeclose' => $base - DAYSECS]);

        $cm = get_fast_modinfo($course)->get_cm($quiz->cmid);
        $this->assertSame($base - DAYSECS, dates::quiz_close($cm, $ann->id));
        $this->assertSame($base + DAYSECS, dates::quiz_close($cm, $ben->id));
        $this->assertSame($base + 3 * DAYSECS, dates::quiz_close($cm, $cat->id), 'Most generous group wins');
    }

    public function test_assign_due_with_extension(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $due = time() + WEEKSECS;
        $assign = $gen->create_module('assign', ['course' => $course->id, 'duedate' => $due]);
        $user = $gen->create_user();
        $gen->enrol_user($user->id, $course->id, 'student');
        $cm = get_fast_modinfo($course)->get_cm($assign->cmid);
        $this->assertSame($due, dates::assign_due($cm, $user->id));
        $DB->insert_record('assign_user_flags', ['assignment' => $assign->id, 'userid' => $user->id,
            'extensionduedate' => $due + 2 * DAYSECS, 'locked' => 0, 'mailed' => 0, 'workflowstate' => '', 'allocatedmarker' => 0]);
        $this->assertSame($due + 2 * DAYSECS, dates::assign_due($cm, $user->id));
    }
}
