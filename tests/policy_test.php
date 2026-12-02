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

use local_lmslabs_coach\local\policy;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\local\policy::class)]
/**
 * Help ladder policy: which rungs the coach may use, and when.
 *
 * @package    local_lmslabs_coach
 * @category   test
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_lmslabs_coach\local\policy
 */
final class policy_test extends \advanced_testcase {
    public function test_defaults(): void {
        $this->assertSame(policy::OFF, policy::default_for('assign', true));
        $this->assertSame(policy::FULL, policy::default_for('quiz', false));
        $this->assertSame(policy::OFF, policy::default_for('quiz', true, 1));
        $this->assertSame(policy::HINTS, policy::default_for('quiz', true, 3));
        $this->assertSame(policy::HINTS, policy::default_for('lesson', true));
        $this->assertSame(policy::FULL, policy::default_for('page', false));
    }

    public function test_no_help_while_an_attempt_is_open(): void {
        $this->assertSame([], policy::allowed_rungs(policy::HINTS, true, 2, false, true));
        $this->assertSame([], policy::allowed_rungs(policy::OFF, true, 0, true, true));
    }

    public function test_no_reveal_while_attempts_remain(): void {
        $rungs = policy::allowed_rungs(policy::HINTS, false, 2, false, true);
        $this->assertSame([1, 2, 3, 4, 5], $rungs);
        $this->assertNotContains(6, policy::allowed_rungs(policy::HINTS, false, null, false, true));
    }

    public function test_reveal_only_after_close_and_when_moodle_shows_answers(): void {
        $this->assertContains(6, policy::allowed_rungs(policy::HINTS, false, 0, true, true));
        $this->assertNotContains(6, policy::allowed_rungs(policy::HINTS, false, 0, true, false));
    }

    public function test_off_opens_explanations_after_the_final_attempt(): void {
        $this->assertSame([], policy::allowed_rungs(policy::OFF, false, 1, false, true));
        $this->assertSame([1, 2, 3, 4], policy::allowed_rungs(policy::OFF, false, 0, false, true));
    }

    public function test_full_never_shows_more_than_moodle(): void {
        $this->assertSame([1, 2, 3, 4, 5, 6], policy::allowed_rungs(policy::FULL, false, null, false, true));
        $this->assertSame([1, 2, 3, 4, 5], policy::allowed_rungs(policy::FULL, false, null, false, false));
    }

    public function test_policy_is_stored_per_activity(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'attempts' => 1, 'grade' => 10]);
        $cm = get_fast_modinfo($course)->get_cm($quiz->cmid);
        policy::set_for_cm($cm, policy::FULL);
        $this->assertSame(policy::FULL, policy::get_for_cm($cm));
    }

    public function test_ceiling_caps_every_level(): void {
        $this->assertSame([1, 2, 3], policy::allowed_rungs(policy::FULL, false, null, true, true, 3));
        $this->assertSame([1, 2], policy::allowed_rungs(policy::HINTS, false, 2, false, true, 2));
        $this->assertSame([], policy::allowed_rungs(policy::HINTS, true, 2, false, true, 5));
        // No ceiling, or the top rung, changes nothing.
        $this->assertSame(
            policy::allowed_rungs(policy::FULL, false, null, true, true),
            policy::allowed_rungs(policy::FULL, false, null, true, true, 0)
        );
    }

    public function test_save_settings_round_trip_and_cleanup(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $cm = get_coursemodule_from_id('page', $page->cmid);

        $settings = policy::settings_for_cm($cm);
        $this->assertSame(['policy' => policy::FULL, 'custom' => false, 'maxrung' => 0, 'material' => true], $settings);

        policy::save_settings($cm, policy::HINTS, 3, false);
        $settings = policy::settings_for_cm($cm);
        $this->assertSame([policy::HINTS, true, 3, false], [$settings['policy'], $settings['custom'], $settings['maxrung'],
            $settings['material']]);

        // A ceiling with the default level keeps the default but stores the ceiling.
        policy::save_settings($cm, policy::DEFAULT, 2, true);
        $settings = policy::settings_for_cm($cm);
        $this->assertSame([policy::FULL, false, 2, true], [$settings['policy'], $settings['custom'], $settings['maxrung'],
            $settings['material']]);

        // Back to every default removes the row; the top rung counts as no ceiling.
        policy::save_settings($cm, policy::DEFAULT, 6, true);
        $this->assertFalse($DB->record_exists('local_lmslabs_coach_policy', ['cmid' => $cm->id]));
        $this->assertSame(0, policy::settings_for_cm($cm)['maxrung']);
    }

    public function test_save_settings_refuses_bad_values(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $cm = get_coursemodule_from_id('page', $page->cmid);
        $this->expectException(\invalid_parameter_exception::class);
        policy::save_settings($cm, 'everything', 0, true);
    }

    public function test_save_settings_refuses_bad_ceiling(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $cm = get_coursemodule_from_id('page', $page->cmid);
        $this->expectException(\invalid_parameter_exception::class);
        policy::save_settings($cm, policy::FULL, 9, true);
    }

    public function test_ceiling_labels(): void {
        $this->assertSame(get_string('hl_ceiling_none', 'local_lmslabs_coach'), policy::ceiling_label(0));
        $this->assertSame(get_string('hl_ceiling_none', 'local_lmslabs_coach'), policy::ceiling_label(6));
        $this->assertSame(get_string('hl_ceiling_point', 'local_lmslabs_coach'), policy::ceiling_label(3));
    }
}
