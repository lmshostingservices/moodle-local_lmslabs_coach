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

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_lmslabs_coach\privacy\provider;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\privacy\provider::class)]
/**
 * Privacy: find, export and delete a learner's coach data without touching anyone else's.
 *
 * @package    local_lmslabs_coach
 * @category   test
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_lmslabs_coach\privacy\provider
 */
final class privacy_test extends \core_privacy\tests\provider_testcase {
    /**
     * Two learners with notes in one course.
     *
     * @return array
     */
    protected function setup_data(): array {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        [$a, $b] = [$gen->create_user(), $gen->create_user()];
        foreach ([$a, $b] as $u) {
            $DB->insert_record('local_lmslabs_coach_notes', ['userid' => $u->id, 'courseid' => $course->id,
                'topic' => 'Hazards', 'note' => 'Private note', 'timecreated' => time(), 'timemodified' => time()]);
            $DB->insert_record('local_lmslabs_coach_prefs', ['userid' => $u->id, 'enabled' => 1, 'quietstart' => 20,
                'quietend' => 8, 'maxperday' => 1, 'weekly' => 0, 'timemodified' => time()]);
        }
        return [$course, $a, $b];
    }

    public function test_contexts_and_users(): void {
        [$course, $a] = $this->setup_data();
        $contexts = provider::get_contexts_for_userid($a->id)->get_contextids();
        $this->assertContains((int) \context_course::instance($course->id)->id, array_map('intval', $contexts));
        $userlist = new userlist(\context_course::instance($course->id), 'local_lmslabs_coach');
        provider::get_users_in_context($userlist);
        $this->assertCount(2, $userlist->get_userids());
    }

    public function test_export(): void {
        [$course, $a] = $this->setup_data();
        $context = \context_course::instance($course->id);
        $this->export_context_data_for_user($a->id, $context, 'local_lmslabs_coach');
        $this->assertTrue(writer::with_context($context)->has_any_data());
    }

    public function test_delete_one_learner_only(): void {
        global $DB;
        [$course, $a, $b] = $this->setup_data();
        $context = \context_course::instance($course->id);
        provider::delete_data_for_user(new approved_contextlist(
            $a,
            'local_lmslabs_coach',
            [$context->id, \context_user::instance($a->id)->id]
        ));
        $this->assertFalse($DB->record_exists('local_lmslabs_coach_notes', ['userid' => $a->id]));
        $this->assertFalse($DB->record_exists('local_lmslabs_coach_prefs', ['userid' => $a->id]));
        $this->assertTrue($DB->record_exists('local_lmslabs_coach_notes', ['userid' => $b->id]));
    }

    public function test_reported_replies_for_learner_and_reviewer(): void {
        global $DB;
        [$course, $a, $b] = $this->setup_data();
        $reviewer = $this->getDataGenerator()->create_user();
        $context = \context_course::instance($course->id);
        $id = $DB->insert_record('local_lmslabs_coach_report', ['userid' => $a->id, 'courseid' => $course->id,
            'question' => 'Q', 'reply' => 'R', 'reason' => 'wrong', 'comment' => '', 'model' => 'm', 'source' => 'core',
            'status' => 'resolved', 'resolvedby' => $reviewer->id, 'resolution' => 'Fixed the page',
            'timecreated' => time(), 'timemodified' => time()]);

        // The reviewer is found in the course and can export what they wrote.
        $contexts = array_map('intval', provider::get_contexts_for_userid($reviewer->id)->get_contextids());
        $this->assertContains((int) $context->id, $contexts);
        $userlist = new userlist($context, 'local_lmslabs_coach');
        provider::get_users_in_context($userlist);
        $this->assertContains((int) $reviewer->id, array_map('intval', $userlist->get_userids()));
        $this->export_context_data_for_user($reviewer->id, $context, 'local_lmslabs_coach');
        $this->assertTrue(writer::with_context($context)->has_any_data());

        // Deleting the reviewer keeps the learner's report but removes their name from it.
        provider::delete_data_for_users(new approved_userlist($context, 'local_lmslabs_coach', [$reviewer->id]));
        $this->assertEquals(0, $DB->get_field('local_lmslabs_coach_report', 'resolvedby', ['id' => $id]));

        // Deleting the learner removes the report.
        provider::delete_data_for_users(new approved_userlist($context, 'local_lmslabs_coach', [$a->id]));
        $this->assertFalse($DB->record_exists('local_lmslabs_coach_report', ['id' => $id]));
    }

    public function test_delete_users_in_course(): void {
        global $DB;
        [$course, $a, $b] = $this->setup_data();
        $context = \context_course::instance($course->id);
        provider::delete_data_for_users(new approved_userlist($context, 'local_lmslabs_coach', [$b->id]));
        $this->assertTrue($DB->record_exists('local_lmslabs_coach_notes', ['userid' => $a->id]));
        $this->assertFalse($DB->record_exists('local_lmslabs_coach_notes', ['userid' => $b->id]));
    }
}
