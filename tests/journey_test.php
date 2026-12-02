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

use local_lmslabs_coach\ai\coach_engine;
use local_lmslabs_coach\local\choices;
use local_lmslabs_coach\local\journey;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\local\choices::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\local\journey::class)]
/**
 * The visual learner journey: choice cards are cleaned and locked on the server, a tap can only say what the coach
 * offered, practice logs a score only, check-ins and milestones behave, and the side doors render without AI.
 *
 * @package    local_lmslabs_coach
 * @category   test
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_lmslabs_coach\local\choices
 * @covers     \local_lmslabs_coach\local\journey
 */
final class journey_test extends \advanced_testcase {
    /**
     * A pilot-licensed course with one learner.
     *
     * @return array [course, learner]
     */
    protected function course_and_learner(): array {
        $this->resetAfterTest();
        set_config('licencekey', '', 'local_lmslabs_coach');
        set_config('pilotstart', time(), 'local_lmslabs_coach');
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1]);
        set_config('pilotcourseid', $course->id, 'local_lmslabs_coach');
        $user = $gen->create_user(['timezone' => 'Australia/Perth']);
        $gen->enrol_user($user->id, $course->id, 'student');
        return [$course, $user];
    }

    /**
     * A scripted stand-in for the model: returns the responses given, records every request.
     *
     * @param array $script
     * @return \local_lmslabs_coach\ai\client
     */
    protected function fake_client(array $script): \local_lmslabs_coach\ai\client {
        return new class ($script) extends \local_lmslabs_coach\ai\client {
            /** @var array */
            public $requests = [];
            /** @var array */
            public $script;

            /**
             * Constructor.
             *
             * @param array $script
             */
            public function __construct(array $script) {
                $this->script = $script;
            }

            /**
             * Endpoint.
             *
             * @return string
             */
            protected function endpoint(): string {
                return 'https://example.invalid/';
            }

            /**
             * Headers.
             *
             * @param int $userid
             * @return array
             */
            protected function headers(int $userid): array {
                return [];
            }

            /**
             * Source.
             *
             * @return string
             */
            public function source(): string {
                return 'test';
            }

            /**
             * Send.
             *
             * @param array $body
             * @param int $userid
             * @return array
             */
            public function send(array $body, int $userid): array {
                $this->requests[] = $body;
                $done = ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'OK']]];
                return array_shift($this->script) ?? $done;
            }
        };
    }

    public function test_model_choices_are_plain_capped_and_from_the_icon_list(): void {
        $this->resetAfterTest();
        $set = choices::clean(['question' => '<b>Pick</b>', 'kind' => 'evil', 'stage' => 'nowhere', 'choices' => [
            ['id' => 'A B!', 'label' => '<img src=x onerror=alert(1)>Go' . "\u{200B}\u{0007}" . ' now', 'icon' => 'javascript:',
                'recommended' => true, 'reply' => '<script>x</script>'],
            ['id' => 'ab', 'label' => str_repeat('x', 200), 'hint' => str_repeat('y', 300), 'badge' => str_repeat('z', 40),
                'recommended' => true, 'icon' => 'HINT'],
            ['label' => '   '],
            'not an array',
        ]]);
        $this->assertSame('single', $set['kind']);
        $this->assertSame('', $set['stage']);
        $this->assertSame('Pick', $set['question']);
        $this->assertCount(2, $set['choices']);
        [$a, $b] = $set['choices'];
        $this->assertSame('Go now', $a['label']);
        $this->assertSame('ab', $a['id']);
        $this->assertNotSame($a['id'], $b['id']);
        $this->assertSame('arrow', $a['icon']);
        $this->assertSame('lightbulb', $b['icon']);
        $this->assertSame('x', $a['reply'], 'Tags are stripped from the reply too');
        $this->assertTrue($a['recommended']);
        $this->assertFalse($b['recommended'], 'Only one Suggested card');
        $this->assertSame(48, \core_text::strlen($b['label']));
        $this->assertSame(90, \core_text::strlen($b['hint']));
        $this->assertSame(16, \core_text::strlen($b['badge']));
        $this->assertSame('', $a['url'], 'The model cannot add links of its own');
        // Fewer than two real choices is no set at all.
        $this->assertNull(choices::clean(['choices' => [['label' => 'Only one']]]));
        $this->assertNull(choices::clean(['choices' => 'nope']));
    }

    public function test_rungs_the_policy_does_not_allow_are_always_locked(): void {
        $this->resetAfterTest();
        $ladder = ['choices' => [
            ['label' => 'Hint', 'rung' => 2],
            ['label' => 'Explain', 'rung' => 4, 'recommended' => true],
            ['label' => 'Answer', 'rung' => 6, 'locked' => false, 'recommended' => true],
        ]];
        // No reviewed attempt: only the answer rung is locked.
        $free = choices::clean($ladder);
        $this->assertSame([false, false, true], array_column($free['choices'], 'locked'));
        $this->assertSame('lock', $free['choices'][2]['icon']);
        $this->assertSame(get_string('choice_locked_reveal', 'local_lmslabs_coach'), $free['choices'][2]['reason']);
        // The trainer allows rungs 1 to 3 on this attempt: 4 and 6 are locked, and a locked card is never Suggested.
        $policy = choices::clean($ladder, [1, 2, 3]);
        $this->assertSame([false, true, true], array_column($policy['choices'], 'locked'));
        $this->assertFalse($policy['choices'][1]['recommended']);
        $this->assertSame(get_string('choice_locked_policy', 'local_lmslabs_coach'), $policy['choices'][1]['reason']);
        // Exam lock: nothing allowed, so nothing to pick.
        $this->assertNull(choices::clean($ladder, []));
        // A multi choice set with one open card is a single choice.
        $this->assertSame('single', choices::clean(['kind' => 'multi', 'choices' => [['label' => 'a'],
            ['label' => 'b', 'rung' => 6]]])['kind']);
    }

    public function test_links_only_to_activities_the_learner_can_open_here(): void {
        [$course, $user] = $this->course_and_learner();
        $gen = $this->getDataGenerator();
        $open = $gen->create_module('page', ['course' => $course->id]);
        $hidden = $gen->create_module('page', ['course' => $course->id, 'visible' => 0]);
        $elsewhere = $gen->create_module('page', ['course' => $gen->create_course()->id]);
        $set = choices::clean(['choices' => [
            ['label' => 'Open', 'cmid' => $open->cmid],
            ['label' => 'Hidden', 'cmid' => $hidden->cmid],
            ['label' => 'Elsewhere', 'cmid' => $elsewhere->cmid],
            ['label' => 'Made up', 'cmid' => 999999],
        ]], null, $course, (int) $user->id);
        $urls = array_column($set['choices'], 'url');
        $this->assertStringContainsString('/mod/page/view.php?id=' . $open->cmid, $urls[0]);
        $this->assertSame(['', '', ''], array_slice($urls, 1));
    }

    public function test_a_tap_can_only_say_what_was_offered(): void {
        [$course, $user] = $this->course_and_learner();
        $this->setUser($user);
        $set = choices::clean(['kind' => 'multi', 'choices' => [
            ['id' => 'a', 'label' => 'Apples', 'reply' => 'I like apples'],
            ['id' => 'b', 'label' => 'Bananas'],
            ['id' => 'c', 'label' => 'Answer', 'rung' => 6],
        ]]);
        $setid = choices::remember($course->id, $set);
        $this->assertNull(choices::resolve($course->id, 'snope', ['a']), 'Unknown set');
        $this->assertNull(choices::resolve($course->id, $setid, ['zzz']), 'Unknown choice');
        $this->assertNull(choices::resolve($course->id, $setid, ['c']), 'Locked choice');
        $this->assertNull(choices::resolve($course->id, $setid, []), 'Nothing picked');
        $this->assertNull(choices::resolve($course->id + 1, $setid, ['a']), 'Another course');
        [, $picked, $message] = choices::resolve($course->id, $setid, ['a', 'b']);
        $this->assertCount(2, $picked);
        $this->assertStringContainsString('I like apples, Bananas', $message);
        // A single choice set takes exactly one.
        $single = choices::remember($course->id, choices::time_picker(), 'time');
        $this->assertNull(choices::resolve($course->id, $single, ['time10', 'time20']));
        $this->assertSame(
            get_string('choice_time20_reply', 'local_lmslabs_coach'),
            choices::resolve($course->id, $single, ['time20'])[2]
        );
        // Only the last few sets are remembered.
        for ($i = 0; $i < choices::KEEP; $i++) {
            choices::remember($course->id, $set);
        }
        $this->assertNull(choices::resolve($course->id, $setid, ['a']));
    }

    public function test_engine_shows_choices_with_the_policy_enforced(): void {
        [$course, $user] = $this->course_and_learner();
        $this->setUser($user);
        journey::set_welcomed($user->id);
        $client = $this->fake_client([
            ['stop_reason' => 'tool_use', 'content' => [
                ['type' => 'tool_use', 'id' => 't1', 'name' => 'offer_choices', 'input' => ['stage' => 'unstuck', 'choices' => [
                    ['id' => 'hint', 'label' => 'Give me a hint', 'rung' => 2, 'icon' => 'hint'],
                    ['id' => 'reveal', 'label' => 'Show me the answer', 'rung' => 6, 'locked' => false],
                ]]],
                // An attempt nobody reviewed: every rung locked, so the set is refused.
                ['type' => 'tool_use', 'id' => 't2', 'name' => 'offer_choices', 'input' => ['attemptid' => 123, 'choices' => [
                    ['label' => 'Hint', 'rung' => 2], ['label' => 'Answer', 'rung' => 6]]]],
            ]],
            ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'How would you like help?']]],
        ]);
        $engine = new coach_engine($client, $course, (int) $user->id);
        $r = $engine->chat('I am stuck on question 3');
        $results = end($client->requests[1]['messages'])['content'];
        $this->assertArrayNotHasKey('is_error', $results[0]);
        $this->assertStringContainsString('"locked":["reveal"]', $results[0]['content']);
        $this->assertTrue($results[1]['is_error']);
        $this->assertNotEmpty($r['setid']);
        $this->assertSame([false, true], array_column($r['choices']['choices'], 'locked'));
        $this->assertSame('doit', $r['stage'], 'Unstuck is still the Do it step');
        // The tap now says the coach's own words, and counts as a tap in the log.
        [, , $message] = choices::resolve($course->id, $r['setid'], ['hint']);
        $this->assertSame('Give me a hint', $message);
        $this->assertNull(choices::resolve($course->id, $r['setid'], ['reveal']));
        $engine->chat($message, '', true);
        $log = $GLOBALS['DB']->get_record('local_lmslabs_coach_log', ['userid' => $user->id]);
        $this->assertSame(1, (int) $log->taps);
        $this->assertSame(1, (int) $log->typed);
    }

    public function test_practice_logs_the_topic_and_score_only(): void {
        global $DB;
        [$course, $user] = $this->course_and_learner();
        $this->setUser($user);
        $client = $this->fake_client([
            ['stop_reason' => 'tool_use', 'content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'show_practice',
                'input' => ['topic' => 'Fire classes', 'questions' => [
                    ['question' => 'Oil fire?', 'options' => ['Water', 'Wet chemical'], 'answer' => 1, 'why' => 'Class F'],
                    ['question' => 'Bad', 'options' => ['Same', 'Same'], 'answer' => 0, 'why' => 'x'],
                    ['question' => 'Bad index', 'options' => ['a', 'b'], 'answer' => 7, 'why' => 'x'],
                    ['question' => 'Petrol?', 'options' => ['A', 'B', 'E'], 'answer' => 1, 'why' => 'Class B'],
                ]]]]],
            ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'Try these.']]],
        ]);
        $engine = new coach_engine($client, $course, (int) $user->id);
        $r = $engine->chat('Quiz me on fire classes');
        $this->assertCount(2, $r['practice']['questions'], 'Broken questions are dropped');
        $this->assertNull($engine->practice_result(3), 'More right than there were questions');
        $this->assertNull($engine->practice_result(-1));
        $said = $engine->practice_result(1);
        $this->assertStringContainsString('1 of 2', $said);
        $this->assertNull($engine->practice_result(1), 'One report per round');
        $engine->chat($said);
        $log = $DB->get_record('local_lmslabs_coach_log', ['userid' => $user->id]);
        $this->assertSame('Fire classes: 1/2', $log->practice);
        $this->assertSame(1, (int) $log->taps, 'Finishing practice counts as a tap');
    }

    public function test_journey_steps_and_strip(): void {
        [$course, $user] = $this->course_and_learner();
        $this->setUser($user);
        $this->assertSame('welcome', journey::stage($course->id, $user->id));
        journey::set_welcomed($user->id);
        $this->assertSame('today', journey::stage($course->id, $user->id));
        journey::set_stage($course->id, 'unstuck');
        $this->assertSame('doit', journey::stage($course->id, $user->id));
        journey::set_stage($course->id, 'progress');
        $this->assertSame('doit', journey::stage($course->id, $user->id), 'Side doors leave the strip where it was');
        $strip = journey::strip('doit');
        $this->assertSame([true, true, false, false], array_column($strip['steps'], 'done'));
        $this->assertSame([false, false, true, false], array_column($strip['steps'], 'current'));
        coach_engine::reset($course->id);
        $this->assertSame('today', journey::stage($course->id, $user->id));
    }

    public function test_checkins_are_booked_in_the_learners_evening_and_sent_once(): void {
        [$course, $user] = $this->course_and_learner();
        $now = (new \DateTime('2026-11-24 10:00', new \DateTimeZone('Australia/Perth')))->getTimestamp();
        $when = journey::set_checkin($user->id, $course->id, 1, $now);
        $this->assertSame('2026-11-25 18:30', (new \DateTime('@' . $when))->setTimezone(new \DateTimeZone('Australia/Perth'))
            ->format('Y-m-d H:i'));
        $set = choices::reminders($user->id, $now);
        $this->assertStringContainsString('18:30', $set['choices'][0]['hint']);
        $this->assertSame([], journey::due_checkins($course->id, $when - 60));
        $this->assertSame([(int) $user->id], journey::due_checkins($course->id, $when + 60));
        $this->assertSame([], journey::due_checkins($course->id, $when + journey::CHECKIN_EXPIRY + 60), 'Too late: dropped');
        journey::checkin_sent($user->id, $course->id);
        $this->assertSame([], journey::due_checkins($course->id, $when + 60));
        journey::set_checkin($user->id, $course->id, 2, $now);
        journey::set_checkin($user->id, $course->id, 0, $now);
        $this->assertSame(0, journey::checkin($user->id, $course->id), 'No reminder cancels the booking');
    }

    public function test_milestones_are_real_and_celebrated_once(): void {
        global $DB;
        [$course, $user] = $this->course_and_learner();
        $this->setUser($user);
        $this->assertNull(journey::wrapup($course, $user->id)['milestone'], 'Nothing met, nothing celebrated');
        $DB->insert_record('course_completions', ['userid' => $user->id, 'course' => $course->id,
            'timeenrolled' => time() - DAYSECS, 'timestarted' => time() - DAYSECS, 'timecompleted' => time()]);
        $first = journey::wrapup($course, $user->id, false);
        $this->assertSame('course', $first['milestone']['key']);
        $this->assertSame('course', journey::wrapup($course, $user->id)['milestone']['key'], 'Not marked seen yet');
        $this->assertNull(journey::wrapup($course, $user->id)['milestone'], 'Once only');
    }

    public function test_welcome_and_checkin_taps_need_no_ai(): void {
        [$course, $user] = $this->course_and_learner();
        $this->setUser($user);
        $start = output\panel::journey($course->id, $user->id);
        $this->assertStringContainsString('data-setid="welcome"', $start['starthtml']);
        // No AI source is set up: these answers come from Moodle itself.
        $r = external\coach_chat::execute($course->id, '', false, '', 'welcome', ['start']);
        $this->assertSame('moodle', $r['source']);
        $this->assertFalse($r['aigenerated']);
        $this->assertSame('time', $r['setid']);
        $this->assertStringContainsString('data-choiceid="time10"', $r['cardhtml']);
        $this->assertSame('today', $r['stage']);
        $this->assertTrue(journey::welcomed($user->id));

        choices::remember($course->id, choices::reminders($user->id), 'reminders');
        $r = external\coach_chat::execute($course->id, 'ignored', false, '', 'reminders', ['checkin1']);
        $this->assertGreaterThan(time(), journey::checkin($user->id, $course->id));
        $this->assertSame('wrapup', $r['stage']);
        // The same set can't be replayed with a made-up choice.
        $this->expectException(\invalid_parameter_exception::class);
        external\coach_chat::execute($course->id, '', false, '', 'reminders', ['checkin9']);
    }

    public function test_side_doors_render_without_ai(): void {
        [$course, $user] = $this->course_and_learner();
        $this->setUser($user);
        $progress = external\get_coach_view::execute($course->id, 'progress');
        $this->assertStringContainsString('lmc-view-ring', $progress['html']);
        $skills = external\get_coach_view::execute($course->id, 'skills', 'Tom & "Jerry"');
        $this->assertStringContainsString('Tom &amp; &quot;Jerry&quot;', $skills['html']);
        $this->assertStringNotContainsString('"Jerry"', $skills['html']);
        $wrapup = external\get_coach_view::execute($course->id, 'wrapup');
        $this->assertSame('confidence', $wrapup['setid']);
        $this->assertSame('wrapup', $wrapup['stage']);
        $this->assertStringContainsString('data-choiceid="gettingthere"', $wrapup['html']);
        $start = external\get_coach_view::execute($course->id, 'start');
        $this->assertNotSame('', $start['hello']);
        try {
            external\get_coach_view::execute($course->id, 'skills', '<script>alert(1)</script>');
            $this->fail('Markup in a skill search is refused');
        } catch (\invalid_parameter_exception $e) {
            $this->assertStringContainsString('query', $e->getMessage());
        }
        $this->expectException(\invalid_parameter_exception::class);
        external\get_coach_view::execute($course->id, 'admin');
    }
}
