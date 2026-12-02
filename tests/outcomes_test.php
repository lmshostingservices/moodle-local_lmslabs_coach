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

use local_lmslabs_coach\local\outcomes;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/gradelib.php');
require_once($CFG->libdir . '/grade/grade_outcome.php');
require_once($CFG->libdir . '/completionlib.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\local\outcomes::class)]
/**
 * Learning outcomes: met, covered, awaiting a rating, and the trainer's rating queue, on Moodle 4.1 to 5.3.
 *
 * @package    local_lmslabs_coach
 * @category   test
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_lmslabs_coach\local\outcomes
 */
final class outcomes_test extends \advanced_testcase {
    /** @var \stdClass */
    protected $course;
    /** @var \stdClass */
    protected $learner;
    /** @var \stdClass */
    protected $scale;

    /**
     * A course with completion, a learner and a two-point scale.
     *
     * @return void
     */
    protected function make_course(): void {
        global $CFG;
        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->enablecompletion = 1;
        $CFG->enableoutcomes = 1;
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['enablecompletion' => 1]);
        $this->learner = $gen->create_and_enrol($this->course, 'student');
        $this->scale = $gen->create_scale(['scale' => 'Not yet competent,Competent', 'courseid' => $this->course->id]);
    }

    /**
     * A scaled outcome in the course.
     *
     * @param string $shortname
     * @return \stdClass
     */
    protected function scaled_outcome(string $shortname = 'hazards'): \stdClass {
        return $this->getDataGenerator()->create_grade_outcome([
            'courseid' => $this->course->id,
            'shortname' => $shortname,
            'fullname' => 'Identify ' . $shortname,
            'scaleid' => $this->scale->id,
        ]);
    }

    /**
     * An assignment with manual completion, linked to outcomes.
     *
     * @param int[] $outcomeids
     * @param array $extra
     * @return \stdClass course module record
     */
    protected function activity(array $outcomeids, array $extra = []): \stdClass {
        $params = ['course' => $this->course->id, 'completion' => COMPLETION_TRACKING_MANUAL] + $extra;
        foreach ($outcomeids as $id) {
            $params['outcome_' . $id] = 1;
        }
        $assign = $this->getDataGenerator()->create_module('assign', $params);
        return get_coursemodule_from_instance('assign', $assign->id, $this->course->id);
    }

    /**
     * Rate a learner on an activity's outcome item.
     *
     * @param \stdClass $cm
     * @param int $outcomeid
     * @param int|null $rating
     * @param int $userid
     * @return \grade_item
     */
    protected function rate(\stdClass $cm, int $outcomeid, ?int $rating, int $userid = 0): \grade_item {
        $item = \grade_item::fetch(['courseid' => $this->course->id, 'itemmodule' => 'assign',
            'iteminstance' => $cm->instance, 'outcomeid' => $outcomeid]);
        $this->assertNotFalse($item, 'Moodle created an outcome grade item for the activity');
        $item->update_final_grade($userid ?: $this->learner->id, $rating, 'test');
        return $item;
    }

    /**
     * Tick an activity complete for the learner.
     *
     * @param \stdClass $cm
     * @param int $userid
     * @return void
     */
    protected function complete(\stdClass $cm, int $userid = 0): void {
        $completion = new \completion_info($this->course);
        $completion->update_state(\cm_info::create($cm), COMPLETION_COMPLETE, $userid ?: $this->learner->id, true);
    }

    /**
     * Find an outcome by id in a learner result.
     *
     * @param array $data
     * @param int $id
     * @return array
     */
    protected function find(array $data, int $id): array {
        foreach ($data['outcomes'] as $o) {
            if ($o['id'] === $id) {
                return $o;
            }
        }
        $this->fail("Outcome $id not in result");
    }

    public function test_met_index(): void {
        $this->resetAfterTest();
        $this->assertSame(2, outcomes::met_index(2, 'upperhalf'));
        $this->assertSame(2, outcomes::met_index(3, 'upperhalf'));
        $this->assertSame(3, outcomes::met_index(4, 'upperhalf'));
        $this->assertSame(3, outcomes::met_index(5, 'upperhalf'));
        $this->assertSame(5, outcomes::met_index(5, 'top'));
        $this->assertSame(1, outcomes::met_index(1, 'upperhalf'));
        $this->assertSame(1, outcomes::met_index(0, 'upperhalf'));
        set_config('outcomemetrule', 'top', 'local_lmslabs_coach');
        $this->assertSame(4, outcomes::met_index(4));
    }

    public function test_assess_rules(): void {
        $a = fn($state, $rating = null, $hidden = false, $tracked = true) =>
            ['state' => $state, 'rating' => $rating, 'ratinghidden' => $hidden, 'tracked' => $tracked];
        $this->assertSame(outcomes::NOACTIVITIES, outcomes::assess(true, [], 2)['status']);
        $this->assertSame(outcomes::MET, outcomes::assess(true, [$a('complete', 2), $a('notstarted', 2)], 2)['status']);
        $this->assertSame(outcomes::NOTYET, outcomes::assess(true, [$a('complete', 2), $a('complete', 1)], 2)['status']);
        $this->assertSame(outcomes::AWAITING, outcomes::assess(true, [$a('complete', 2), $a('complete')], 2)['status']);
        $this->assertSame(outcomes::AWAITING, outcomes::assess(true, [$a('complete', null, true)], 2)['status']);
        $this->assertSame(outcomes::INPROGRESS, outcomes::assess(true, [$a('complete', 2), $a('notstarted')], 2)['status']);
        $this->assertSame(outcomes::NOTSTARTED, outcomes::assess(true, [$a('notstarted'), $a('locked')], 2)['status']);
        // A hidden rating never counts as met, however high.
        $this->assertNotSame(outcomes::MET, outcomes::assess(true, [$a('complete', null, true)], 1)['status']);
        // Scale-less: covered, never met.
        $untracked = $a('notstarted', null, false, false);
        $this->assertSame(outcomes::COVERED, outcomes::assess(false, [$a('complete'), $untracked], 0)['status']);
        $this->assertSame(outcomes::INPROGRESS, outcomes::assess(false, [$a('complete'), $a('notstarted')], 0)['status']);
        $this->assertSame(outcomes::NOTTRACKED, outcomes::assess(false, [$a('notstarted', null, false, false)], 0)['status']);
    }

    public function test_learner_sees_met_notyet_and_awaiting(): void {
        $this->make_course();
        $o1 = $this->scaled_outcome('hazards');
        $o2 = $this->scaled_outcome('ppe');
        $cm1 = $this->activity([$o1->id, $o2->id]);
        $cm2 = $this->activity([$o1->id]);

        $data = outcomes::for_user(get_course($this->course->id), (int) $this->learner->id);
        $this->assertTrue($data['support']['enabled']);
        $this->assertSame(outcomes::NOTSTARTED, $this->find($data, (int) $o1->id)['status']);
        $this->assertSame('Competent', $this->find($data, (int) $o1->id)['metrating']);
        $this->assertSame((int) $cm1->id, $this->find($data, (int) $o1->id)['nextactivity']['cmid']);

        $this->rate($cm1, (int) $o1->id, 2);
        $this->rate($cm2, (int) $o1->id, 2);
        $this->complete($cm1);
        $data = outcomes::for_user(get_course($this->course->id), (int) $this->learner->id);
        $hazards = $this->find($data, (int) $o1->id);
        $this->assertSame(outcomes::MET, $hazards['status']);
        $this->assertSame('Competent', $hazards['activities'][0]['ratinglabel']);
        $this->assertNull($hazards['nextactivity']);
        // Done but not rated on PPE: the trainer's move.
        $this->assertSame(outcomes::AWAITING, $this->find($data, (int) $o2->id)['status']);

        $this->rate($cm2, (int) $o1->id, 1);
        $data = outcomes::for_user(get_course($this->course->id), (int) $this->learner->id);
        $hazards = $this->find($data, (int) $o1->id);
        $this->assertSame(outcomes::NOTYET, $hazards['status']);
        $this->assertSame('rerate', $hazards['nextactivity']['why']);
        $this->assertSame(1, $data['summary']['notyet']);
        $this->assertSame('Identify hazards', $data['summary']['next']['name']);
        $this->assertStringContainsString('0 of 2 learning outcomes met', $data['summary']['label']);
    }

    public function test_hidden_rating_is_not_shown_to_the_learner(): void {
        $this->make_course();
        $o1 = $this->scaled_outcome();
        $cm = $this->activity([$o1->id]);
        $item = $this->rate($cm, (int) $o1->id, 1);
        $item->set_hidden(1);

        $data = outcomes::for_user(get_course($this->course->id), (int) $this->learner->id);
        $o = $this->find($data, (int) $o1->id);
        $this->assertSame(outcomes::AWAITING, $o['status']);
        $this->assertTrue($o['activities'][0]['ratinghidden']);
        $this->assertNull($o['activities'][0]['ratinglabel']);
        $this->assertStringNotContainsString('Not yet competent', json_encode($o['activities']));
    }

    public function test_hidden_activities_are_left_out(): void {
        $this->make_course();
        $o1 = $this->scaled_outcome();
        $this->activity([$o1->id], ['visible' => 0]);
        $data = outcomes::for_user(get_course($this->course->id), (int) $this->learner->id);
        $o = $this->find($data, (int) $o1->id);
        $this->assertSame([], $o['activities']);
        $this->assertSame(outcomes::NOACTIVITIES, $o['status']);
    }

    public function test_outcomes_switched_off(): void {
        global $CFG;
        $this->make_course();
        $this->scaled_outcome();
        $CFG->enableoutcomes = 0;
        $data = outcomes::for_user(get_course($this->course->id), (int) $this->learner->id);
        $this->assertFalse($data['support']['enabled']);
        $this->assertSame([], $data['outcomes']);
        $this->assertNull(outcomes::snapshot_summary(get_course($this->course->id), (int) $this->learner->id));
        $this->assertSame([], outcomes::cohort(get_course($this->course->id))['outcomes']);
    }

    public function test_scaleless_outcome_is_covered_not_met(): void {
        $this->make_course();
        if (!outcomes::support()['scaleless']) {
            $this->markTestSkipped('Learning outcomes without a scale arrived in Moodle 5.3.');
        }
        $outcome = new \grade_outcome();
        $outcome->courseid = $this->course->id;
        $outcome->shortname = 'law';
        $outcome->fullname = 'Understand WHS law';
        $outcome->insert();
        $cm = $this->activity([$outcome->id]);

        $data = outcomes::for_user(get_course($this->course->id), (int) $this->learner->id);
        $o = $this->find($data, (int) $outcome->id);
        $this->assertFalse($o['scaled']);
        $this->assertSame(outcomes::NOTSTARTED, $o['status']);
        $this->assertStringEndsWith('/course/learningoutcomes.php?id=' . $this->course->id, $data['pageurl']);

        $this->complete($cm);
        $data = outcomes::for_user(get_course($this->course->id), (int) $this->learner->id);
        $o = $this->find($data, (int) $outcome->id);
        $this->assertSame(outcomes::COVERED, $o['status']);
        $this->assertSame(1, $data['summary']['covered']);
        $this->assertSame(0, $data['summary']['met']);
    }

    public function test_cohort_counts_and_rate_queue(): void {
        $this->make_course();
        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $o1 = $this->scaled_outcome();
        $cm = $this->activity([$o1->id]);
        $this->rate($cm, (int) $o1->id, 2);
        $this->complete($cm);
        $this->complete($cm, (int) $other->id);

        $data = outcomes::cohort(get_course($this->course->id));
        $this->assertSame(2, $data['summary']['learners']);
        $this->assertSame(1, $data['outcomes'][0]['counts']['met']);
        $this->assertSame(1, $data['outcomes'][0]['counts']['awaiting']);
        $this->assertSame(50, $data['outcomes'][0]['metpercent']);
        $this->assertCount(1, $data['ratequeue']);
        $this->assertSame((int) $other->id, $data['ratequeue'][0]['userid']);

        // Separate groups: a trainer limited to one learner sees only them.
        $limited = outcomes::cohort(get_course($this->course->id), 0, [(int) $this->learner->id]);
        $this->assertSame(1, $limited['summary']['learners']);
        $this->assertSame([], $limited['ratequeue']);
        $this->assertCount(1, $limited['learners']);
    }

    public function test_snapshot_does_not_treat_outcome_ratings_as_grades(): void {
        $this->make_course();
        $o1 = $this->scaled_outcome();
        $cm = $this->activity([$o1->id]);
        $this->rate($cm, (int) $o1->id, 1);
        $snapshot = (new local\snapshot(get_course($this->course->id), (int) $this->learner->id))->build();
        $this->assertCount(1, $snapshot['grade']['items'], 'Only the assignment grade, not its outcome rating');
        $this->assertSame(1, $snapshot['outcomes']['rated']);
        $this->assertSame(1, $snapshot['outcomes']['notyet']);
    }

    public function test_web_service_keeps_learners_apart(): void {
        $this->make_course();
        set_config('licencekey', '', 'local_lmslabs_coach');
        set_config('pilotstart', time(), 'local_lmslabs_coach');
        set_config('pilotcourseid', $this->course->id, 'local_lmslabs_coach');
        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->scaled_outcome();
        $this->setUser($this->learner);
        $own = external\get_learning_outcomes::execute($this->course->id, 0);
        $this->assertSame((int) $this->course->id, json_decode($own['json'], true)['course']['id']);
        $this->expectException(\required_capability_exception::class);
        external\get_learning_outcomes::execute($this->course->id, $other->id);
    }

    public function test_hidden_grade_and_out_of_range_rating(): void {
        $this->make_course();
        $o1 = $this->scaled_outcome('one');
        $o2 = $this->scaled_outcome('two');
        $cm1 = $this->activity([$o1->id]);
        $cm2 = $this->activity([$o2->id]);
        $item = $this->rate($cm1, (int) $o1->id, 2);
        $grade = \grade_grade::fetch(['itemid' => $item->id, 'userid' => $this->learner->id]);
        $grade->set_hidden(1);
        $item2 = $this->rate($cm2, (int) $o2->id, null);
        $DB = $GLOBALS['DB'];
        $DB->insert_record('grade_grades', ['itemid' => $item2->id, 'userid' => $this->getDataGenerator()->create_user()->id,
            'finalgrade' => 9]);
        $data = outcomes::for_user(get_course($this->course->id), (int) $this->learner->id);
        $one = $this->find($data, (int) $o1->id);
        $this->assertSame(outcomes::AWAITING, $one['status'], 'A hidden grade is never shown as met');
        $this->assertNull($one['activities'][0]['ratinglabel']);
        $this->assertSame(outcomes::NOTSTARTED, $this->find($data, (int) $o2->id)['status']);
    }

    public function test_locked_activity_shows_as_locked_without_a_link(): void {
        $this->make_course();
        $o1 = $this->scaled_outcome();
        $past = $this->activity([], []);
        $restriction = json_encode(['op' => '&', 'showc' => [true], 'c' => [['type' => 'completion', 'cm' => (int) $past->id,
            'e' => COMPLETION_COMPLETE]]]);
        $cm = $this->activity([$o1->id], ['availability' => $restriction]);
        $data = outcomes::for_user(get_course($this->course->id), (int) $this->learner->id);
        $act = $this->find($data, (int) $o1->id)['activities'][0];
        $this->assertSame((int) $cm->id, $act['cmid']);
        $this->assertSame('locked', $act['state']);
        $this->assertSame('', $act['url']);
        $this->assertNull($this->find($data, (int) $o1->id)['nextactivity'], 'Never send a learner to a locked activity');
    }

    public function test_site_outcome_scope_and_unlinked_outcome(): void {
        $this->make_course();
        $site = $this->getDataGenerator()->create_grade_outcome(['courseid' => null, 'shortname' => 'site1',
            'fullname' => 'Site outcome', 'scaleid' => $this->scale->id]);
        \grade_outcome::fetch(['id' => $site->id])->use_in($this->course->id);
        $data = outcomes::for_user(get_course($this->course->id), (int) $this->learner->id);
        $o = $this->find($data, (int) $site->id);
        $this->assertSame('site', $o['scope']);
        $this->assertSame(outcomes::NOACTIVITIES, $o['status']);
        $this->assertNull($data['summary']['next']);
    }

    public function test_trainer_in_another_group_cannot_read_a_learner(): void {
        $this->make_course();
        set_config('licencekey', '', 'local_lmslabs_coach');
        set_config('pilotstart', time(), 'local_lmslabs_coach');
        set_config('pilotcourseid', $this->course->id, 'local_lmslabs_coach');
        $gen = $this->getDataGenerator();
        $DB = $GLOBALS['DB'];
        $DB->set_field('course', 'groupmode', SEPARATEGROUPS, ['id' => $this->course->id]);
        $DB->set_field('course', 'groupmodeforce', 1, ['id' => $this->course->id]);
        $trainer = $gen->create_and_enrol($this->course, 'teacher');
        $g1 = $gen->create_group(['courseid' => $this->course->id]);
        $g2 = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $g1->id, 'userid' => $trainer->id]);
        $gen->create_group_member(['groupid' => $g2->id, 'userid' => $this->learner->id]);
        $this->setUser($trainer);
        $this->expectException(\moodle_exception::class);
        external\get_learning_outcomes::execute($this->course->id, $this->learner->id);
    }
}
