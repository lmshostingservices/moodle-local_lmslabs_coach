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

use local_lmslabs_coach\local\learning_style;
use local_lmslabs_coach\local\material;
use local_lmslabs_coach\local\policy;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\local\material::class)]
/**
 * Course material shown natively in the learner's own AI app: what is shown, what never is, and chunking.
 *
 * @package    local_lmslabs_coach
 * @category   test
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_lmslabs_coach\local\material
 */
final class material_test extends \advanced_testcase {
    /**
     * A course with completion and an enrolled learner, set as the current user.
     *
     * @return array [course, learner]
     */
    protected function course_and_learner(): array {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1]);
        $learner = $gen->create_user();
        $gen->enrol_user($learner->id, $course->id, 'student');
        $this->setUser($learner);
        return [$course, $learner];
    }

    public function test_html_becomes_safe_blocks(): void {
        $this->resetAfterTest();
        $blocks = material::html_blocks('<h2>Before you dig</h2><p>Call <b>first</b>.<script>alert(1)</script></p>'
            . '<p><img src="x.png" alt="A spotter guiding an excavator"></p><p><img src="y.png" alt=""></p>'
            . '<ul><li>Pothole by hand</li><li>Use a spotter</li></ul><table><tr><th>Gas</th><td>Yellow</td></tr></table>'
            . '<form><input value="secret"></form><pre>code</pre>');
        $types = array_column($blocks, 'type');
        $this->assertSame('heading', $types[0]);
        $this->assertContains('list', $types);
        $this->assertContains('table', $types);
        $this->assertContains('code', $types);
        $json = json_encode($blocks);
        $this->assertStringNotContainsString('alert(1)', $json);
        $this->assertStringNotContainsString('secret', $json);
        $this->assertStringNotContainsString('<', implode(' ', array_filter(array_column($blocks, 'text'))));
        // Images become their alt text; decorative images (empty alt) are dropped.
        $images = array_values(array_filter($blocks, fn($b) => $b['type'] === 'image'));
        $this->assertCount(1, $images);
        $this->assertStringContainsString('spotter', $images[0]['text']);
        $this->assertSame([], material::html_blocks('   '));
    }

    public function test_chunks_follow_the_learners_choice(): void {
        $this->resetAfterTest();
        $blocks = [];
        for ($i = 1; $i <= 30; $i++) {
            $blocks[] = ['type' => 'paragraph', 'text' => trim(str_repeat("Word$i ", 50))];
        }
        $short = material::split($blocks, learning_style::words('short'));
        $long = material::split($blocks, learning_style::words('long'));
        $this->assertGreaterThan(count($long), count($short));
        $this->assertSame(30, array_sum(array_map(fn($p) => count($p['blocks']), $short)));
        // Headings start parts, but never leave a one-line part.
        $parts = material::split([['type' => 'heading', 'level' => 2, 'text' => 'A'], ['type' => 'paragraph', 'text' => 'One.'],
            ['type' => 'heading', 'level' => 2, 'text' => 'B'], ['type' => 'paragraph', 'text' => 'Two.']], 150);
        $this->assertCount(1, $parts);
        $this->assertSame('A', $parts[0]['title']);
    }

    public function test_what_is_never_shown(): void {
        global $DB;
        [$course, $learner] = $this->course_and_learner();
        $gen = $this->getDataGenerator();
        $open = $gen->create_module('page', ['course' => $course->id, 'content' => '<p>Shore any trench over 1.5 m.</p>']);
        $hidden = $gen->create_module('page', ['course' => $course->id, 'visible' => 0]);
        $kept = $gen->create_module('page', ['course' => $course->id]);
        $locked = $gen->create_module('lesson', ['course' => $course->id, 'usepassword' => 1, 'password' => 'x']);
        $modinfo = get_fast_modinfo($course, $learner->id);
        policy::save_settings($modinfo->get_cm($kept->cmid), policy::DEFAULT, 0, false);
        $modinfo = get_fast_modinfo($course, $learner->id);

        $this->assertNull(material::blocked($modinfo->get_cm($open->cmid), (int) $learner->id));
        $this->assertSame('hidden', material::blocked($modinfo->get_cm($hidden->cmid), (int) $learner->id));
        $this->assertSame('notallowed', material::blocked($modinfo->get_cm($kept->cmid), (int) $learner->id));
        $this->assertSame('password', material::blocked($modinfo->get_cm($locked->cmid), (int) $learner->id));

        $part = material::part($modinfo->get_cm($open->cmid), (int) $learner->id);
        $this->assertStringContainsString('1.5 m', json_encode($part['blocks']));
        $this->assertSame(1, $part['parts']);
        $this->assertTrue($part['canmarkread']);

        $this->expectException(\moodle_exception::class);
        material::part($modinfo->get_cm($kept->cmid), (int) $learner->id);
    }

    public function test_course_list_and_mark_read(): void {
        [$course, $learner] = $this->course_and_learner();
        $gen = $this->getDataGenerator();
        $page = $gen->create_module('page', ['course' => $course->id, 'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionview' => 1]);
        $gen->create_module('page', ['course' => $course->id, 'visible' => 0, 'name' => 'Hidden page']);
        $quiz = $gen->create_module('quiz', ['course' => $course->id, 'name' => 'Check']);
        $list = material::course_list(get_course($course->id), (int) $learner->id);
        $items = array_merge(...array_column($list['sections'], 'activities'));
        $names = array_column($items, 'name');
        $this->assertNotContains('Hidden page', $names);
        $byid = array_column($items, null, 'cmid');
        $this->assertSame('read', $byid[$page->cmid]['kind']);
        $this->assertSame('do', $byid[$quiz->cmid]['kind']);
        $this->assertFalse($byid[$page->cmid]['done']);

        $cm = get_fast_modinfo($course, $learner->id)->get_cm($page->cmid);
        $this->assertTrue(material::record_read($cm, get_course($course->id)));
        // A quiz can be read about, but reading it never counts as doing it.
        $this->assertFalse(material::can_mark_read(
            get_fast_modinfo($course, $learner->id)->get_cm($quiz->cmid),
            (int) $learner->id
        ));
    }
}
