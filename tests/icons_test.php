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

use local_lmslabs_coach\output\icons;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\output\icons::class)]
/**
 * Coach icons: Font Awesome through Moodle's icon system, with the right names for each Moodle version.
 *
 * @package    local_lmslabs_coach
 * @category   test
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_lmslabs_coach\output\icons
 */
final class icons_test extends \advanced_testcase {
    public function test_map_uses_font_awesome_6_from_moodle_44_and_4_7_before(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->branch = '405';
        $map = icons::fontawesome_map();
        $this->assertCount(count(icons::MAP), $map);
        $this->assertSame('fa-triangle-exclamation', $map['local_lmslabs_coach:alert']);
        $this->assertSame('fa-regular fa-clock', $map['local_lmslabs_coach:clock']);
        $CFG->branch = '401';
        $map = icons::fontawesome_map();
        $this->assertSame('fa-exclamation-triangle', $map['local_lmslabs_coach:alert']);
        $this->assertSame('fa-clock-o', $map['local_lmslabs_coach:clock']);
        foreach ($map as $classes) {
            $this->assertStringNotContainsString('fa-regular', $classes, 'Font Awesome 4.7 has no style prefixes');
        }
    }

    public function test_icon_is_a_decorative_font_awesome_pix_icon_at_an_mds_size(): void {
        $this->resetAfterTest();
        \cache::make('core', 'fontawesomeiconmapping')->purge();
        $html = icons::icon('check', 22);
        $this->assertMatchesRegularExpression('/<i [^>]*class="[^"]*fa-check[^"]*lmc-icon lmc-icon-lg/', $html);
        $this->assertStringContainsString('aria-hidden="true"', $html);
        $this->assertStringNotContainsString('<svg', $html);
        $this->assertStringContainsString('fa-arrow-right', icons::icon('no-such-icon'));
        $this->assertStringContainsString('lmc-icon-sm', icons::icon('shield', 12));
        $this->assertStringContainsString('lmc-icon-md', icons::icon('send', 18));
    }
}
