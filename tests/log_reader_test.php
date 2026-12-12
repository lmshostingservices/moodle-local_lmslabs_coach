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

use local_lmslabs_coach\local\activity;
use local_lmslabs_coach\local\adapters\core_mods;
use local_lmslabs_coach\local\compat;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\local\compat::class)]
/**
 * Reading learner activity through Moodle's log manager, never the log table.
 *
 * @package    local_lmslabs_coach
 * @category   test
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_lmslabs_coach\local\compat
 * @covers     \local_lmslabs_coach\local\adapters\core_mods
 * @covers     \local_lmslabs_coach\local\activity
 */
final class log_reader_test extends \advanced_testcase {
    public function test_book_chapters_and_resume_point_from_reader(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        set_config('buffersize', 0, 'logstore_standard');
        get_log_manager(true);
        $this->assertNotNull(compat::log_reader());

        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1]);
        $user = $gen->create_user();
        $gen->enrol_user($user->id, $course->id, 'student');
        $book = $gen->create_module('book', ['course' => $course->id]);
        $bookgen = $gen->get_plugin_generator('mod_book');
        $chapters = [];
        foreach (['PPE', 'Ladders', 'Chemicals'] as $title) {
            $chapters[] = $bookgen->create_chapter(['bookid' => $book->id, 'title' => $title]);
        }
        $context = \context_module::instance($book->cmid);
        $this->setUser($user);
        foreach ([$chapters[0], $chapters[1], $chapters[1]] as $chapter) {
            \mod_book\event\chapter_viewed::create_from_chapter($book, $context, $chapter)->trigger();
        }

        $cm = get_fast_modinfo($course, $user->id)->get_cm($book->cmid);
        $progress = core_mods::book($cm, $user->id);
        $this->assertSame(['done' => 2, 'total' => 3, 'unit' => 'chapters'], $progress['progress']);

        $point = activity::resume_point(get_course($course->id), $user->id);
        $this->assertSame((int) $book->cmid, $point['cmid']);
        $this->assertStringContainsString('chapterid=' . $chapters[1]->id, $point['url']);

        $summary = activity::summary($course->id, $user->id);
        $this->assertContains((int) $book->cmid, $summary['viewed']);
    }

    public function test_no_reader_means_no_log_facts(): void {
        $this->resetAfterTest();
        set_config('enabled_stores', '', 'tool_log');
        get_log_manager(true);
        $this->assertNull(compat::log_reader());
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $user = $gen->create_user();
        $book = $gen->create_module('book', ['course' => $course->id]);
        $gen->get_plugin_generator('mod_book')->create_chapter(['bookid' => $book->id]);
        $cm = get_fast_modinfo($course, $user->id)->get_cm($book->cmid);
        $this->assertSame([], core_mods::book($cm, $user->id));
        $this->assertSame([], activity::summary($course->id, $user->id)['viewed']);
    }
}
