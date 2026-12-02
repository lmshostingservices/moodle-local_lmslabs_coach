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

use local_lmslabs_coach\local\skills;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\local\skills::class)]
/**
 * Skill search: courses that unlock a skill, suggestions from gaps, and catalogue visibility.
 *
 * @package    local_lmslabs_coach
 * @category   test
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_lmslabs_coach\local\skills
 */
final class skills_test extends \advanced_testcase {
    public function test_terms_and_scoring(): void {
        $this->assertSame(['forklift'], skills::terms('I need to learn forklift skills'));
        $this->assertSame([], skills::terms('  the   a  '));
        $this->assertSame(['first', 'aid'], skills::terms('First AID!!'));
        $this->assertCount(skills::MAXTERMS, skills::terms('one two three four five six seven eight'));
        $this->assertSame(['50'], skills::terms('50% x'));
        $this->assertSame(1.0, skills::score_text('Provide First Aid', ['first', 'aid'], 'first aid'));
        $this->assertSame(0.8, skills::score_text('Aid given first', ['first', 'aid'], 'first aid'));
        $this->assertSame(0.3, skills::score_text('Aid stations', ['first', 'aid'], 'first aid'));
        // Word starts only: "lift" is not inside "forklift".
        $this->assertSame(0.0, skills::score_text('Forklift basics', ['lift'], 'lift'));
        $this->assertSame(1.0, skills::score_text('Forklift basics', ['fork'], 'fork'));
        // Regex characters in a query are literal.
        $this->assertSame(0.0, skills::score_text('anything', ['.*'], '.*'));
    }

    public function test_search_matches_outcomes_and_respects_the_catalogue(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->enableoutcomes = 1;
        $gen = $this->getDataGenerator();
        $learner = $gen->create_user();
        $forklift = $gen->create_course(['fullname' => 'Warehouse Operations', 'summary' => 'Stock control.']);
        $hidden = $gen->create_course(['fullname' => 'Forklift Advanced', 'visible' => 0]);
        $other = $gen->create_course(['fullname' => 'Customer Service']);
        $scale = $gen->create_scale(['scale' => 'No,Yes']);
        $outcome = $gen->create_grade_outcome(['courseid' => $forklift->id, 'shortname' => 'fl',
            'fullname' => 'Operate a forklift safely', 'scaleid' => $scale->id]);
        $this->assertNotEmpty($outcome->id);
        $this->self_enrolment_on($forklift);

        $result = skills::search((int) $learner->id, 'forklift');
        $ids = array_column($result['results'], 'id');
        $this->assertContains((int) $forklift->id, $ids, 'Found through its learning outcome');
        $this->assertNotContains((int) $hidden->id, $ids, 'Hidden courses never appear');
        $this->assertNotContains((int) $other->id, $ids);
        $row = $result['results'][array_search((int) $forklift->id, $ids)];
        $this->assertSame('Operate a forklift safely', $row['unlocks'][0]['name']);
        $this->assertSame('available', $row['status']);
        $this->assertTrue($row['selfenrol']);
        $this->assertSame('enrol', $row['action']);

        // An enrolled learner sees their status and a continue link.
        $gen->enrol_user($learner->id, $forklift->id, 'student');
        $row = skills::search((int) $learner->id, 'forklift')['results'][0];
        $this->assertSame('enrolled', $row['status']);
        $this->assertStringContainsString('/course/view.php?id=' . $forklift->id, $row['url']);

        // Course names match too, and nothing at all gives skills to pick from.
        $this->assertSame((int) $other->id, skills::search((int) $learner->id, 'customer service')['results'][0]['id']);
        $none = skills::search((int) $learner->id, 'zzqx');
        $this->assertSame([], $none['results']);
        $this->assertContains('Operate a forklift safely', $none['skills']);
    }

    public function test_sql_wildcards_are_literal(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $learner = $gen->create_user();
        $gen->create_course(['fullname' => 'Anything at all']);
        $this->assertSame([], skills::search((int) $learner->id, '%%')['results']);
        $this->assertSame([], skills::search((int) $learner->id, '__')['results']);
    }

    public function test_suggestions_from_learning_plan_gaps(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!\core_competency\api::is_enabled()) {
            set_config('enabled', 1, 'core_competency');
        }
        $gen = $this->getDataGenerator();
        $cgen = $gen->get_plugin_generator('core_competency');
        $learner = $gen->create_user();
        $framework = $cgen->create_framework();
        $comp = $cgen->create_competency(['competencyframeworkid' => $framework->get('id'), 'shortname' => 'Provide first aid']);
        $course = $gen->create_course(['fullname' => 'HLTAID011 First Aid']);
        $cgen->create_course_competency(['courseid' => $course->id, 'competencyid' => $comp->get('id')]);
        $plan = $cgen->create_plan(['userid' => $learner->id, 'status' => \core_competency\plan::STATUS_ACTIVE]);
        $cgen->create_plan_competency(['planid' => $plan->get('id'), 'competencyid' => $comp->get('id')]);

        $result = skills::suggest((int) $learner->id);
        $this->assertSame('Provide first aid', $result['gaps'][0]['name']);
        $this->assertSame((int) $course->id, $result['suggestions'][0]['id']);
        $this->assertStringContainsString('Provide first aid', $result['suggestions'][0]['reason']);

        // Searching by competency name finds the same course.
        $found = skills::search((int) $learner->id, 'first aid');
        $this->assertSame((int) $course->id, $found['results'][0]['id']);
        $this->assertSame('competency', $found['results'][0]['unlocks'][0]['kind']);
    }

    public function test_odd_queries_are_safe(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $learner = $gen->create_user();
        $gen->create_course(['fullname' => 'Ärztliche Grundlagen', 'summary' => 'Kurs.']);
        $this->assertSame(['ärztliche'], skills::terms('ÄRZTLICHE'));
        $this->assertNotEmpty(skills::search((int) $learner->id, 'ärztliche')['results']);
        $long = skills::search((int) $learner->id, str_repeat('abc ', 500));
        $this->assertLessThanOrEqual(120, \core_text::strlen($long['query']));
        $this->assertSame([], skills::search((int) $learner->id, "') OR 1=1 --")['results']);
        $this->assertSame([], skills::search((int) $learner->id, '<script>alert(1)</script>')['results']);
    }

    public function test_skill_search_needs_a_coached_course(): void {
        $this->resetAfterTest();
        set_config('licencekey', '', 'local_lmslabs_coach');
        set_config('pilotstart', time(), 'local_lmslabs_coach');
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $other = $gen->create_course();
        set_config('pilotcourseid', $course->id, 'local_lmslabs_coach');
        $outsider = $gen->create_and_enrol($other, 'student');
        $this->setUser($outsider);
        try {
            external\find_courses_for_skill::execute('anything');
            $this->fail('A learner with no coached course must not search');
        } catch (\moodle_exception $e) {
            $this->assertSame('coursenotenabled', $e->errorcode);
        }
        $learner = $gen->create_and_enrol($course, 'student');
        $this->setUser($learner);
        $result = json_decode(external\find_courses_for_skill::execute('')['json'], true);
        $this->assertSame([], $result['terms']);
        $this->assertArrayHasKey('skills', $result);
    }

    /**
     * Add an open self enrolment method to a course.
     *
     * @param \stdClass $course
     * @return void
     */
    protected function self_enrolment_on(\stdClass $course): void {
        $plugin = enrol_get_plugin('self');
        $instances = array_filter(enrol_get_instances($course->id, false), fn($i) => $i->enrol === 'self');
        $instance = reset($instances);
        if (!$instance) {
            $plugin->add_instance($course, ['status' => ENROL_INSTANCE_ENABLED]);
            return;
        }
        $plugin->update_status($instance, ENROL_INSTANCE_ENABLED);
    }
}
