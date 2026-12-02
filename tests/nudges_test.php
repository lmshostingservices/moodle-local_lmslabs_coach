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

use local_lmslabs_coach\local\nudges;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\local\nudges::class)]
/**
 * Nudge candidates: who should hear from the coach, about what, and with which date.
 *
 * @package    local_lmslabs_coach
 * @category   test
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_lmslabs_coach\local\nudges
 */
final class nudges_test extends \advanced_testcase {
    public function test_due_soon_and_next_activity(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('licencekey', '', 'local_lmslabs_coach');
        set_config('pilotstart', time(), 'local_lmslabs_coach');
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1, 'fullname' => 'Work Safely']);
        set_config('pilotcourseid', $course->id, 'local_lmslabs_coach');
        $now = time();
        $page = $gen->create_module('page', ['course' => $course->id, 'name' => 'Reading Safety Signs',
            'completion' => COMPLETION_TRACKING_MANUAL]);
        $quiz = $gen->create_module('quiz', ['course' => $course->id, 'name' => 'Hazard Quiz', 'timeclose' => $now + DAYSECS,
            'completion' => COMPLETION_TRACKING_MANUAL]);
        $user = $gen->create_user();
        $gen->enrol_user($user->id, $course->id, 'student');
        $DB->insert_record('user_lastaccess', ['userid' => $user->id, 'courseid' => $course->id,
            'timeaccess' => $now - 10 * DAYSECS]);

        $page1 = nudges::page($now, 500, 0);
        $byt = [];
        foreach ($page1['candidates'] as $c) {
            $byt[$c['trigger']] = $c;
        }
        $this->assertSame('Hazard Quiz', $byt['duesoon']['name']);
        $this->assertSame((int) $quiz->cmid, $byt['duesoon']['cmid']);
        $this->assertSame('Work Safely', $byt['duesoon']['course']);
        $this->assertSame('Reading Safety Signs', $byt['inactive']['name'], 'Inactive learners are pointed at their next activity');
        $this->assertSame((int) $page->cmid, $byt['inactive']['cmid']);
    }

    public function test_paging(): void {
        $this->resetAfterTest();
        set_config('licencekey', '', 'local_lmslabs_coach');
        set_config('pilotstart', time(), 'local_lmslabs_coach');
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        set_config('pilotcourseid', $course->id, 'local_lmslabs_coach');
        $gen->create_module('quiz', ['course' => $course->id, 'timeclose' => time() + DAYSECS]);
        for ($i = 0; $i < 3; $i++) {
            $gen->enrol_user($gen->create_user()->id, $course->id, 'student');
        }
        $first = nudges::page(null, 2, 0);
        $this->assertCount(2, $first['candidates']);
        $this->assertSame(2, $first['next']);
        $second = nudges::page(null, 2, $first['next']);
        $this->assertCount(1, $second['candidates']);
        $this->assertSame(0, $second['next']);
    }
}
