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

use local_lmslabs_coach\local\activities;
use local_lmslabs_coach\local\adapters\registry;
use local_lmslabs_coach\local\cohort;
use local_lmslabs_coach\local\snapshot;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\local\activities::class)]
/**
 * Per-activity status: states, adapters, dates and the trainer's marking queue.
 *
 * @package    local_lmslabs_coach
 * @category   test
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_lmslabs_coach\local\activities
 */
final class activities_test extends \advanced_testcase {
    /** @var \stdClass */
    protected $course;
    /** @var \stdClass */
    protected $learner;

    /**
     * A course with completion and one learner.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['enablecompletion' => 1]);
        $this->learner = $gen->create_user();
        $gen->enrol_user($this->learner->id, $this->course->id, 'student');
    }

    /**
     * Status for one module as the learner sees it.
     *
     * @param int $cmid
     * @return array
     */
    protected function activity_status(int $cmid): array {
        $reader = new activities($this->course, (int) $this->learner->id);
        return $reader->get(get_fast_modinfo($this->course, $this->learner->id)->get_cm($cmid));
    }

    public function test_every_listed_type_has_an_adapter(): void {
        foreach (registry::CORE as $modname) {
            $this->assertTrue(method_exists(local\adapters\core_mods::class, $modname), $modname);
        }
        foreach (registry::LMSLABS as $modname) {
            $this->assertTrue(method_exists(local\adapters\lmslabs_mods::class, $modname), $modname);
        }
        $this->assertTrue(registry::known('quiz'));
        $this->assertFalse(registry::known('somethingelse'));
    }

    public function test_assign_draft_then_waiting_for_marking(): void {
        global $DB;
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $this->course->id,
            'duedate' => time() - DAYSECS, 'submissiondrafts' => 1, 'assignsubmission_onlinetext_enabled' => 1,
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionsubmit' => 1]);
        $row = ['assignment' => $assign->id, 'userid' => $this->learner->id, 'status' => 'draft', 'attemptnumber' => 0,
            'latest' => 1, 'groupid' => 0, 'timecreated' => time(), 'timemodified' => time()];
        $id = $DB->insert_record('assign_submission', $row);

        $status = $this->activity_status($assign->cmid);
        $this->assertSame('submit', $status['action']);
        $this->assertSame('inprogress', $status['state']);
        $this->assertFalse(activities::deadline_met($status), 'A draft does not meet the due date');

        $DB->set_field('assign_submission', 'status', 'submitted', ['id' => $id]);
        $status = $this->activity_status($assign->cmid);
        $this->assertSame('marking', $status['waiting']);
        $this->assertSame('waiting', $status['state']);
        $this->assertTrue(activities::deadline_met($status), 'Submitted work is not overdue');
    }

    public function test_quiz_waiting_for_essay_marking_shows_in_queue(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $quiz = $gen->create_module('quiz', ['course' => $this->course->id, 'attempts' => 2]);
        $DB->insert_record('quiz_attempts', ['quiz' => $quiz->id, 'userid' => $this->learner->id, 'attempt' => 1,
            'uniqueid' => 987654, 'layout' => '', 'currentpage' => 0, 'preview' => 0, 'state' => 'finished',
            'timestart' => time() - HOURSECS, 'timefinish' => time() - 60, 'timemodified' => time() - 60,
            'timemodifiedoffline' => 0, 'sumgrades' => null]);

        $status = $this->activity_status($quiz->cmid);
        $this->assertSame('marking', $status['waiting']);
        $this->assertSame('waiting', $status['state']);
        $this->assertSame(['used' => 1, 'allowed' => 2, 'open' => false, 'left' => 1], $status['attempts']);

        $trainer = $gen->create_user();
        $gen->enrol_user($trainer->id, $this->course->id, 'editingteacher');
        $queue = cohort::marking_queue($this->course, (int) $trainer->id);
        $this->assertCount(1, $queue);
        $this->assertSame((int) $quiz->cmid, $queue[0]['cmid']);
        $this->assertSame('mark', $queue[0]['kind']);
    }

    public function test_open_attempt_left_is_the_resume_point_for_non_quiz(): void {
        global $DB;
        $lesson = $this->getDataGenerator()->create_module('lesson', ['course' => $this->course->id]);
        $DB->insert_record('lesson_timer', ['lessonid' => $lesson->id, 'userid' => $this->learner->id,
            'starttime' => time() - 600, 'lessontime' => time() - 300, 'completed' => 0]);
        $status = $this->activity_status($lesson->cmid);
        $this->assertSame('finish', $status['action']);
        $this->assertSame('inprogress', $status['state']);

        $resume = (new snapshot($this->course, (int) $this->learner->id))->resume_point();
        $this->assertSame((int) $lesson->cmid, $resume['cmid']);
    }

    public function test_entries_progress_and_completion_expected(): void {
        global $DB;
        $expected = time() + 3 * DAYSECS;
        $glossary = $this->getDataGenerator()->create_module('glossary', ['course' => $this->course->id,
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionentries' => 3, 'completionexpected' => $expected]);
        $DB->insert_record('glossary_entries', ['glossaryid' => $glossary->id, 'userid' => $this->learner->id,
            'concept' => 'Hazard', 'definition' => 'x', 'definitionformat' => FORMAT_HTML, 'definitiontrust' => 0,
            'attachment' => '', 'timecreated' => time(), 'timemodified' => time(), 'teacherentry' => 0,
            'sourceglossaryid' => 0, 'usedynalink' => 0, 'casesensitive' => 0, 'fullmatch' => 0, 'approved' => 1]);

        $status = $this->activity_status($glossary->cmid);
        $this->assertSame(['done' => 1, 'total' => 3, 'unit' => 'entries'], $status['progress']);
        $this->assertSame('inprogress', $status['state']);
        $this->assertStringContainsString('1 of 3', $status['detail']);
        $this->assertSame($expected, $status['due']);
    }

    public function test_live_session_start_time_on_every_version(): void {
        $opening = time() + DAYSECS;
        $session = $this->getDataGenerator()->create_module('bigbluebuttonbn', ['course' => $this->course->id,
            'openingtime' => $opening, 'closingtime' => $opening + HOURSECS]);
        $status = $this->activity_status($session->cmid);
        $this->assertSame($opening, $status['starts'], 'Moodle 4.5 and older do not report this through activity dates');
        $this->assertSame(0, $status['due'], 'A session closing is not a deadline');
    }

    /**
     * The state follows the most important thing the learner needs to know.
     *
     * @param array $fields Status fields set before deriving.
     * @param string $state Expected state.
     * @dataProvider derive_provider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('derive_provider')]
    public function test_derive_states(array $fields, string $state): void {
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $cm = get_fast_modinfo($this->course, $this->learner->id)->get_cm($page->cmid);
        $reader = new activities($this->course, (int) $this->learner->id);
        $status = $fields + ['complete' => false, 'waiting' => '', 'action' => '', 'result' => '', 'failed' => false,
            'attempts' => null, 'progress' => null, 'started' => false, 'nocriteria' => false, 'state' => 'notstarted'];
        $method = new \ReflectionMethod($reader, 'derive');
        $method->setAccessible(true);
        $method->invokeArgs($reader, [$cm, &$status]);
        $this->assertSame($state, $status['state']);
        $this->assertSame($state === 'notstarted', $status['detail'] === '', 'Every other state explains itself');
    }

    /**
     * Cases for test_derive_states.
     *
     * @return array
     */
    public static function derive_provider(): array {
        return [
            'nothing yet' => [[], 'notstarted'],
            'complete wins' => [['complete' => true, 'waiting' => 'marking'], 'complete'],
            'waiting on trainer' => [['waiting' => 'assessor', 'started' => true], 'waiting'],
            'trainer wants a resubmission' => [['result' => 'notyetsatisfactory', 'action' => 'resubmit'], 'actionneeded'],
            'failed with tries left' => [['failed' => true, 'attempts' => ['used' => 1, 'allowed' => 3, 'open' => false]],
                'failed'],
            'failed with none left' => [['failed' => true, 'attempts' => ['used' => 3, 'allowed' => 3, 'open' => false]],
                'outofattempts'],
            'plugin says competent' => [['result' => 'competent'], 'complete'],
            'started' => [['started' => true, 'progress' => ['done' => 2, 'total' => 5, 'unit' => 'slides']], 'inprogress'],
        ];
    }

    public function test_all_lists_activities_compactly(): void {
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $statuses = (new activities($this->course, (int) $this->learner->id))->all();
        $this->assertSame([(int) $page->cmid], array_column($statuses, 'cmid'));
        $compact = activities::compact($statuses[0]);
        $this->assertArrayHasKey('state', $compact);
        $this->assertArrayNotHasKey('waiting', $compact, 'Empty values are dropped');
    }
}
