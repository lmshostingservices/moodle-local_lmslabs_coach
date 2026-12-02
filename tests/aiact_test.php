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

use local_lmslabs_coach\local\aiact;
use local_lmslabs_coach\local\nudges;
use local_lmslabs_coach\local\reports;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\local\aiact::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\local\reports::class)]
/**
 * EU AI Act alignment: disclosure on nudges, the pause switch, reporting replies and its privacy handling.
 *
 * @package    local_lmslabs_coach
 * @category   test
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_lmslabs_coach\local\aiact
 * @covers     \local_lmslabs_coach\local\reports
 */
final class aiact_test extends \advanced_testcase {
    /**
     * A course with a learner and an editing trainer.
     *
     * @return array [course, learner, trainer]
     */
    protected function course_with_people(): array {
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1, 'shortname' => 'LSE101']);
        $learner = $gen->create_user();
        $trainer = $gen->create_user();
        $gen->enrol_user($learner->id, $course->id, 'student');
        $gen->enrol_user($trainer->id, $course->id, 'editingteacher');
        // Nudges allowed at any hour, up to three a day, weekly check-ins on.
        \local_lmslabs_coach\local\prefs::set((int) $learner->id, ['enabled' => 1, 'weekly' => 1, 'quietstart' => 0,
            'quietend' => 0, 'maxperday' => 3]);
        return [$course, $learner, $trainer];
    }

    /**
     * Put one coach turn in the learner's session, as the engine does.
     *
     * @param int $courseid
     * @param string $turnid
     * @return void
     */
    protected function seed_turn(int $courseid, string $turnid): void {
        global $SESSION;
        $key = 'local_lmslabs_coach_chat_' . $courseid;
        $SESSION->$key = [['Where was I?', 'You stopped at **question 6**.', $turnid, 'claude-opus-5-5', 'sitekey']];
    }

    public function test_ai_nudges_are_labelled_and_marked_templates_are_not(): void {
        $this->resetAfterTest();
        [$course, $learner] = $this->course_with_people();
        $sink = $this->redirectMessages();
        $ai = nudges::send($learner->id, $course->id, 'weekly', 0, 'This week: Hazard Quiz', 'Your next step is the quiz.', true);
        $this->assertTrue($ai['sent']);
        $plain = nudges::send($learner->id, $course->id, 'duesoon', 0, 'Hazard Quiz is due', 'It is due Friday.', false);
        $this->assertTrue($plain['sent']);
        $messages = $sink->get_messages();
        $this->assertCount(2, $messages);
        [$first, $second] = $messages;
        $this->assertStringContainsString('drafted by AI', $first->fullmessage);
        $this->assertStringContainsString('data-ai-generated="true"', $first->fullmessagehtml);
        $this->assertTrue(json_decode($first->customdata)->aigenerated);
        $this->assertStringNotContainsString('drafted by AI', $second->fullmessage);
        $this->assertStringNotContainsString('data-ai-generated', $second->fullmessagehtml);
        $this->assertFalse(json_decode($second->customdata)->aigenerated);
    }

    public function test_pause_blocks_ai_nudges_but_not_templates(): void {
        $this->resetAfterTest();
        [$course, $learner] = $this->course_with_people();
        set_config('aipaused', 1, 'local_lmslabs_coach');
        $this->redirectMessages();
        $this->assertSame(
            ['sent' => false, 'reason' => 'aipaused'],
            nudges::send($learner->id, $course->id, 'weekly', 0, 'S', 'B', true)
        );
        $this->assertTrue(nudges::send($learner->id, $course->id, 'weekly', 0, 'S', 'B', false)['sent']);
    }

    public function test_pause_switch(): void {
        $this->resetAfterTest();
        $this->assertFalse(aiact::paused());
        aiact::require_not_paused();
        set_config('aipaused', 1, 'local_lmslabs_coach');
        $this->assertTrue(aiact::paused());
        $this->expectException(\moodle_exception::class);
        aiact::require_not_paused();
    }

    public function test_report_copies_only_the_reported_turn_and_notifies_reviewers(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $learner, $trainer] = $this->course_with_people();
        $this->setUser($learner);
        $this->seed_turn($course->id, 'turnabc');
        $sink = $this->redirectMessages();
        $id = reports::create($learner->id, $course->id, 'turnabc', 'wrong', 'Question 6 is not where I stopped');
        $row = $DB->get_record('local_lmslabs_coach_report', ['id' => $id]);
        $this->assertSame('Where was I?', $row->question);
        $this->assertSame('You stopped at **question 6**.', $row->reply);
        $this->assertSame('claude-opus-5-5', $row->model);
        $this->assertSame('sitekey', $row->source);
        $this->assertSame('open', $row->status);
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertEquals($trainer->id, $messages[0]->useridto);
        $this->assertSame('aireport', $messages[0]->eventtype);
        // The same reply twice is one report.
        $this->assertSame($id, reports::create($learner->id, $course->id, 'turnabc', 'other'));
        $this->assertSame(1, reports::count_open($course->id));
    }

    public function test_report_refuses_unknown_turns_reasons_and_when_disabled(): void {
        $this->resetAfterTest();
        [$course, $learner] = $this->course_with_people();
        $this->setUser($learner);
        $this->seed_turn($course->id, 'turnabc');
        try {
            reports::create($learner->id, $course->id, 'madeup', 'wrong');
            $this->fail('A turn that is not in the session cannot be reported');
        } catch (\moodle_exception $e) {
            $this->assertSame('report_notfound', $e->errorcode);
        }
        try {
            reports::create($learner->id, $course->id, '', 'wrong');
            $this->fail('An empty turn id cannot be reported');
        } catch (\moodle_exception $e) {
            $this->assertSame('report_notfound', $e->errorcode);
        }
        try {
            reports::create($learner->id, $course->id, 'turnabc', 'nonsense');
            $this->fail('Unknown reasons are refused');
        } catch (\invalid_parameter_exception $e) {
            $this->assertStringContainsString('reason', $e->getMessage());
        }
        // Another course's session does not hold this turn.
        $other = $this->getDataGenerator()->create_course();
        try {
            reports::create($learner->id, $other->id, 'turnabc', 'wrong');
            $this->fail('Turns are per course');
        } catch (\moodle_exception $e) {
            $this->assertSame('report_notfound', $e->errorcode);
        }
        set_config('reportsenabled', 0, 'local_lmslabs_coach');
        $this->expectException(\moodle_exception::class);
        reports::create($learner->id, $course->id, 'turnabc', 'wrong');
    }

    public function test_daily_limit(): void {
        global $SESSION;
        $this->resetAfterTest();
        [$course, $learner] = $this->course_with_people();
        $this->setUser($learner);
        $this->redirectMessages();
        $key = 'local_lmslabs_coach_chat_' . $course->id;
        $SESSION->$key = [];
        for ($i = 0; $i <= reports::DAILY_LIMIT; $i++) {
            $SESSION->$key[] = ['q' . $i, 'r' . $i, 't' . $i, 'm', 'core'];
        }
        for ($i = 0; $i < reports::DAILY_LIMIT; $i++) {
            reports::create($learner->id, $course->id, 't' . $i, 'other');
        }
        $this->expectException(\moodle_exception::class);
        reports::create($learner->id, $course->id, 't' . reports::DAILY_LIMIT, 'other');
    }

    public function test_resolve_reopen_and_retention(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $learner, $trainer] = $this->course_with_people();
        $this->setUser($learner);
        $this->redirectMessages();
        $this->seed_turn($course->id, 'turnabc');
        $id = reports::create($learner->id, $course->id, 'turnabc', 'answers');
        reports::resolve($id, 'Checked the quiz policy: set to Hints only.', $trainer->id);
        $row = $DB->get_record('local_lmslabs_coach_report', ['id' => $id]);
        $this->assertSame('resolved', $row->status);
        $this->assertEquals($trainer->id, $row->resolvedby);
        $this->assertSame(0, reports::count_open());
        reports::reopen($id);
        $this->assertSame(1, reports::count_open());

        set_config('reportretentiondays', 5, 'local_lmslabs_coach');
        $this->assertSame(30, aiact::retention_days(), 'Retention is at least 30 days');
        $this->assertSame(0, reports::cleanup(time() + 29 * DAYSECS));
        $this->assertSame(1, reports::cleanup(time() + 31 * DAYSECS));
        $this->assertFalse($DB->record_exists('local_lmslabs_coach_report', ['id' => $id]));
    }

    public function test_controls_and_features_have_every_string(): void {
        $this->resetAfterTest();
        foreach (aiact::controls() as $c) {
            $this->assertNotEmpty($c['title']);
            $this->assertStringNotContainsString('[[', $c['detail']);
        }
        $features = aiact::features();
        $this->assertCount(count(aiact::FEATURES), $features);
        foreach ($features as $f) {
            $this->assertStringNotContainsString('[[', $f['why']);
            $this->assertSame(in_array($f['code'], aiact::AI_FEATURES, true), $f['ai']);
        }
        set_config('aiactcontact', 'ai@banksiaridge.example', 'local_lmslabs_coach');
        $this->assertSame('ai@banksiaridge.example', aiact::contact());
        set_config('aipolicyurl', 'javascript:alert(1)', 'local_lmslabs_coach');
        $this->assertNull(aiact::policy_url());
    }
}
