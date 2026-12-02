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

use local_lmslabs_coach\licensing\licence;
use local_lmslabs_coach\licensing\seats;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\licensing\seats::class)]
/**
 * Seats: active learners per month, and the plan limit with grace.
 *
 * @package    local_lmslabs_coach
 * @category   test
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_lmslabs_coach\licensing\seats
 */
final class seats_test extends \advanced_testcase {
    public function test_touch_counts_each_learner_once_a_month(): void {
        $this->resetAfterTest();
        seats::reset();
        $a = $this->getDataGenerator()->create_user();
        $this->assertTrue(seats::touch($a->id));
        seats::reset();
        $this->assertFalse(seats::touch($a->id));
        $this->assertSame(1, seats::count());
        $this->assertSame(0, seats::count(strtotime('+1 month')));
    }

    public function test_pilot_admits_up_to_the_limit_plus_grace(): void {
        $this->resetAfterTest();
        set_config('licencekey', '', 'local_lmslabs_coach');
        set_config('pilotstart', time(), 'local_lmslabs_coach');
        $limit = (int) ceil(licence::status()['learners'] * (1 + seats::GRACE));
        for ($i = 0; $i < $limit; $i++) {
            seats::reset();
            seats::admit($this->getDataGenerator()->create_user()->id);
        }
        $this->assertSame($limit, seats::count());
        seats::reset();
        $this->expectException(\moodle_exception::class);
        seats::admit($this->getDataGenerator()->create_user()->id);
    }

    public function test_existing_learners_keep_their_seat(): void {
        $this->resetAfterTest();
        set_config('licencekey', '', 'local_lmslabs_coach');
        set_config('pilotstart', time(), 'local_lmslabs_coach');
        $first = $this->getDataGenerator()->create_user();
        seats::reset();
        seats::admit($first->id);
        $limit = (int) ceil(licence::status()['learners'] * (1 + seats::GRACE));
        for ($i = 1; $i < $limit; $i++) {
            seats::reset();
            seats::admit($this->getDataGenerator()->create_user()->id);
        }
        seats::reset();
        seats::admit($first->id);
        $this->assertSame($limit, seats::count());
    }
}
