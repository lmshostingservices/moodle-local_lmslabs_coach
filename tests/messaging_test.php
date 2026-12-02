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

use local_lmslabs_coach\external\send_learner_message;
use local_lmslabs_coach\external\share_with_trainer;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\external\share_with_trainer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\external\send_learner_message::class)]
/**
 * Messages between learners and trainers really arrive.
 *
 * @package    local_lmslabs_coach
 * @category   test
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_lmslabs_coach\external\share_with_trainer
 * @covers     \local_lmslabs_coach\external\send_learner_message
 */
final class messaging_test extends \advanced_testcase {
    /**
     * A course with a trainer and a learner in the same group, with the coach switched on.
     *
     * @return array
     */
    protected function setup_course(): array {
        $this->resetAfterTest();
        set_config('licencekey', '', 'local_lmslabs_coach');
        set_config('pilotstart', time(), 'local_lmslabs_coach');
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1, 'groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        set_config('pilotcourseid', $course->id, 'local_lmslabs_coach');
        $trainer = $gen->create_user(['firstname' => 'Priya']);
        $learner = $gen->create_user(['firstname' => 'Chloe']);
        $other = $gen->create_user();
        $gen->enrol_user($trainer->id, $course->id, 'teacher');
        $gen->enrol_user($learner->id, $course->id, 'student');
        $gen->enrol_user($other->id, $course->id, 'student');
        $group = $gen->create_group(['courseid' => $course->id]);
        $gen->create_group_member(['groupid' => $group->id, 'userid' => $trainer->id]);
        $gen->create_group_member(['groupid' => $group->id, 'userid' => $learner->id]);
        return [$course, $trainer, $learner, $other];
    }

    public function test_share_with_trainer_reaches_the_trainer(): void {
        [$course, $trainer, $learner] = $this->setup_course();
        $this->setUser($learner);
        $sink = $this->redirectMessages();
        $result = share_with_trainer::execute($course->id, 'Can we go over module 2?', true);
        $messages = $sink->get_messages();
        $sink->close();
        $this->assertSame(1, $result['id']);
        $this->assertCount(1, $messages);
        $this->assertEquals($trainer->id, $messages[0]->useridto);
        $this->assertSame('learnershare', $messages[0]->eventtype);
        $this->assertStringContainsString('module 2', $messages[0]->fullmessage);
    }

    public function test_share_with_nobody_is_an_error_not_a_silent_success(): void {
        global $DB;
        [$course, , , $other] = $this->setup_course();
        // Take the only trainer out of the course, so nobody can receive the message.
        $this->setUser($other);
        $teacherrole = $DB->get_field('role', 'id', ['shortname' => 'teacher']);
        foreach (get_enrolled_users(\context_course::instance($course->id), 'local/lmslabs_coach:viewcohort') as $u) {
            role_unassign($teacherrole, $u->id, \context_course::instance($course->id)->id);
        }
        $sink = $this->redirectMessages();
        try {
            share_with_trainer::execute($course->id, 'Help please', true);
            $this->fail('Expected an error when no trainer can receive the message');
        } catch (\moodle_exception $e) {
            $this->assertSame('share_nobody', $e->errorcode);
        }
        $this->assertCount(0, $sink->get_messages());
        $sink->close();
    }

    public function test_share_skips_trainers_of_other_groups(): void {
        [$course, $trainer, , $other] = $this->setup_course();
        $gen = $this->getDataGenerator();
        $editing = $gen->create_user();
        $gen->enrol_user($editing->id, $course->id, 'editingteacher');
        $othergroup = $gen->create_group(['courseid' => $course->id]);
        $gen->create_group_member(['groupid' => $othergroup->id, 'userid' => $other->id]);
        $this->setUser($other);
        $sink = $this->redirectMessages();
        share_with_trainer::execute($course->id, 'Stuck on the quiz', true);
        $to = array_map(fn($m) => (int) $m->useridto, $sink->get_messages());
        $sink->close();
        // Nobody teaches the other group, so it goes to the editing teacher who sees all groups, not to Priya.
        $this->assertSame([(int) $editing->id], $to);
        $this->assertNotContains((int) $trainer->id, $to);
    }

    public function test_trainer_checkin_reaches_the_learner(): void {
        [$course, $trainer, $learner, $other] = $this->setup_course();
        $this->setUser($trainer);
        $sink = $this->redirectMessages();
        // The other learner is not in the trainer's group, so separate groups skip them.
        // The plan check sits in execute(); deliver() is what sends.
        $sent = send_learner_message::deliver($course, [$learner->id, $other->id], 'How is the hazard quiz going?');
        $messages = $sink->get_messages();
        $sink->close();
        $this->assertSame(1, $sent);
        $this->assertCount(1, $messages);
        $this->assertEquals($learner->id, $messages[0]->useridto);
        $this->assertSame('checkin', $messages[0]->eventtype);
    }
}
