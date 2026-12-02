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

use local_lmslabs_coach\local\prefs;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\local\prefs::class)]
/**
 * Nudge preferences: opt-out, quiet hours, daily cap and duplicates.
 *
 * @package    local_lmslabs_coach
 * @category   test
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_lmslabs_coach\local\prefs
 */
final class prefs_test extends \advanced_testcase {
    public function test_quiet_hours_wrap_midnight(): void {
        $this->assertTrue(prefs::in_quiet_hours(22, 20, 8));
        $this->assertTrue(prefs::in_quiet_hours(3, 20, 8));
        $this->assertFalse(prefs::in_quiet_hours(12, 20, 8));
        $this->assertTrue(prefs::in_quiet_hours(13, 12, 14));
        $this->assertFalse(prefs::in_quiet_hours(5, 7, 7));
    }

    public function test_set_clamps_values(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $saved = prefs::set($user->id, ['quietstart' => 40, 'quietend' => -3, 'maxperday' => 9, 'bogus' => 1]);
        $this->assertSame(23, $saved['quietstart']);
        $this->assertSame(0, $saved['quietend']);
        $this->assertSame(3, $saved['maxperday']);
        $this->assertArrayNotHasKey('bogus', $saved);
    }

    public function test_may_nudge_reasons(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user(['timezone' => 'Australia/Perth']);
        // Noon on the learner's own clock.
        $noon = (new \DateTime('2026-06-15 12:00', new \DateTimeZone(\core_date::get_user_timezone($user))))->getTimestamp();
        prefs::set($user->id, ['enabled' => 1, 'quietstart' => 20, 'quietend' => 8, 'maxperday' => 1]);

        $this->assertSame('', prefs::may_nudge($user->id, 'duesoon', 5, $noon));
        $this->assertSame('quiethours', prefs::may_nudge($user->id, 'duesoon', 5, $noon + 10 * HOURSECS));
        $this->assertSame('optedout', prefs::may_nudge($user->id, 'weekly', 0, $noon));

        $DB->insert_record('local_lmslabs_coach_nudges', ['userid' => $user->id, 'courseid' => 1, 'cmid' => 5,
            'nudgetrigger' => 'duesoon', 'timesent' => $noon - HOURSECS]);
        $this->assertSame('dailycap', prefs::may_nudge($user->id, 'inactive', 0, $noon));
        prefs::set($user->id, ['maxperday' => 3]);
        $this->assertSame('duplicate', prefs::may_nudge($user->id, 'duesoon', 5, $noon));

        prefs::set($user->id, ['enabled' => 0]);
        $this->assertSame('optedout', prefs::may_nudge($user->id, 'inactive', 0, $noon));
    }
}
