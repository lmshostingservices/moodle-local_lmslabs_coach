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

namespace local_lmslabs_coach\licensing;

/**
 * Seat counting: a learner takes a seat for the month the first time they use the coach in any way (Moodle panel,
 * Claude connector or nudges they act on). Learners who already hold a seat are never blocked mid-month.
 *
 * Being GPL, this check can be patched out; the LMS Labs gateway and usage reports are the real enforcement.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class seats {
    /** Over-plan headroom before new learners are turned away, as a fraction of the plan. */
    const GRACE = 0.1;

    /** @var array<int, bool> Learners already counted in this request. */
    protected static $seen = [];

    /**
     * Current month as YYYYMM.
     *
     * @param int|null $now
     * @return int
     */
    public static function month(?int $now = null): int {
        return (int) date('Ym', $now ?? time());
    }

    /**
     * Learners holding a seat this month.
     *
     * @param int|null $now
     * @return int
     */
    public static function count(?int $now = null): int {
        global $DB;
        return $DB->count_records('local_lmslabs_coach_active', ['month' => self::month($now)]);
    }

    /**
     * Record that a learner used the coach this month. Cheap: once per request, one indexed lookup.
     *
     * @param int $userid
     * @return bool True if this took a new seat.
     */
    public static function touch(int $userid): bool {
        global $DB;
        if (!$userid || isset(self::$seen[$userid])) {
            return false;
        }
        self::$seen[$userid] = true;
        $month = self::month();
        if ($DB->record_exists('local_lmslabs_coach_active', ['month' => $month, 'userid' => $userid])) {
            return false;
        }
        try {
            $DB->insert_record('local_lmslabs_coach_active', ['userid' => $userid, 'month' => $month, 'timecreated' => time()]);
        } catch (\dml_write_exception $e) {
            return false; // Another request got there first.
        }
        \cache::make_from_params(\cache_store::MODE_APPLICATION, 'local_lmslabs_coach', 'activelearners')->delete('count');
        return true;
    }

    /**
     * Let a learner use the coach: counts their seat, or refuses a new learner when the site is past its plan plus grace.
     *
     * @param int $userid
     * @return void
     * @throws \moodle_exception seatlimit
     */
    public static function admit(int $userid): void {
        global $DB;
        if (!$userid || isset(self::$seen[$userid])) {
            return;
        }
        $month = self::month();
        if (!$DB->record_exists('local_lmslabs_coach_active', ['month' => $month, 'userid' => $userid])) {
            $limit = (int) (licence::status()['learners'] ?? 0);
            if ($limit > 0 && self::count() >= (int) ceil($limit * (1 + self::GRACE))) {
                throw new \moodle_exception('seatlimit', 'local_lmslabs_coach');
            }
        }
        self::touch($userid);
    }

    /**
     * Forget per-request state (tests).
     *
     * @return void
     */
    public static function reset(): void {
        self::$seen = [];
    }
}
