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

use core_external\external_api;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\local\review::class)]
/**
 * Attempt review through the same external-function path the panel (AJAX) and Claude (web service) use.
 *
 * @package    local_lmslabs_coach
 * @category   test
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_lmslabs_coach\local\review
 */
final class review_test extends \advanced_testcase {
    /**
     * A pilot course with a learner who has finished a one-question quiz with a wrong answer.
     *
     * @param array $quizoptions Extra quiz settings.
     * @return array [user, attemptid]
     */
    protected function finished_wrong_attempt(array $quizoptions = []): array {
        $this->resetAfterTest();
        set_config('licencekey', '', 'local_lmslabs_coach');
        set_config('pilotstart', time(), 'local_lmslabs_coach');
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        set_config('pilotcourseid', $course->id, 'local_lmslabs_coach');
        $user = $gen->create_user();
        $gen->enrol_user($user->id, $course->id, 'student');

        $quiz = $gen->create_module(
            'quiz',
            ['course' => $course->id, 'attempts' => 0, 'grade' => 10, 'sumgrades' => 1] + $quizoptions
        );
        $qgen = $gen->get_plugin_generator('core_question');
        $category = $qgen->create_question_category(['contextid' => \context_module::instance($quiz->cmid)->id]);
        $question = $qgen->create_question('shortanswer', null, ['category' => $category->id]);
        quiz_add_quiz_question($question->id, $quiz);

        $this->setUser($user);
        $quizgen = $gen->get_plugin_generator('mod_quiz');
        $attempt = $quizgen->create_attempt($quiz->id, $user->id);
        $quizgen->submit_responses($attempt->id, [1 => 'newt'], false, true);
        return [$user, (int) $attempt->id];
    }

    /**
     * Call one of the plugin's functions the way service.php does, and decode its JSON payload.
     *
     * @param int $attemptid
     * @return array
     */
    protected function call_review(int $attemptid): array {
        global $CFG;
        // Every $PAGE the external layer creates now behaves as it does in a real AJAX request.
        $CFG->moodlepageclassfile = __DIR__ . '/fixtures/strict_page.php';
        $CFG->moodlepageclass = 'local_lmslabs_coach_strict_page';
        // As service.php receives it in a real AJAX request.
        $GLOBALS['_POST']['sesskey'] = sesskey();
        $response = external_api::call_external_function(
            'local_lmslabs_coach_get_attempt_review',
            ['attemptid' => $attemptid],
            true
        );
        $this->assertFalse($response['error'], json_encode($response['exception'] ?? null));
        return json_decode($response['data']['json'], true);
    }

    public function test_review_unlocks_through_the_ajax_path_when_moodle_allows_it(): void {
        [, $attemptid] = $this->finished_wrong_attempt();
        $review = $this->call_review($attemptid);
        $this->assertFalse($review['locked'], $review['lockreason']);
        $this->assertTrue($review['finished']);
        $this->assertSame('hints', $review['policy']);
        $this->assertNotEmpty($review['allowedrungs']);
        $this->assertCount(1, $review['questions']);
        $this->assertSame('incorrect', $review['questions'][0]['state']);
        $this->assertSame('newt', $review['questions'][0]['yourAnswer']);
    }

    public function test_review_stays_locked_when_moodle_review_options_hide_the_attempt(): void {
        // Nothing reviewable at any time: Moodle refuses the review, so the coach must too.
        $hidden = [];
        $options = ['attempt', 'correctness', 'marks', 'specificfeedback', 'generalfeedback', 'rightanswer', 'overallfeedback'];
        foreach ($options as $o) {
            foreach (['during', 'immediately', 'open', 'closed'] as $when) {
                $hidden["{$o}{$when}"] = 0;
            }
        }
        [, $attemptid] = $this->finished_wrong_attempt($hidden);
        $review = $this->call_review($attemptid);
        $this->assertTrue($review['locked']);
        $this->assertSame(get_string('review_locked_moodle', 'local_lmslabs_coach'), $review['lockreason']);
        $this->assertSame([], $review['questions']);
    }
}
