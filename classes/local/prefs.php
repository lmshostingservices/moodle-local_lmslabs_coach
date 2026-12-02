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

namespace local_lmslabs_coach\local;

/**
 * Learner nudge preferences: on or off, quiet hours, at most one a day by default, weekly summary.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class prefs {
    /**
     * Get preferences, with defaults.
     *
     * @param int $userid
     * @return array
     */
    public static function get(int $userid): array {
        global $DB;
        $record = $DB->get_record('local_lmslabs_coach_prefs', ['userid' => $userid]);
        return [
            'enabled' => $record ? (bool) $record->enabled : (bool) get_config('local_lmslabs_coach', 'nudgesdefault'),
            'quietstart' => $record ? (int) $record->quietstart : 20,
            'quietend' => $record ? (int) $record->quietend : 8,
            'maxperday' => $record ? (int) $record->maxperday : 1,
            'weekly' => $record ? (bool) $record->weekly : false,
        ];
    }

    /**
     * Set preferences.
     *
     * @param int $userid
     * @param array $prefs
     * @return array
     */
    public static function set(int $userid, array $prefs): array {
        global $DB;
        $current = self::get($userid);
        $merged = array_merge($current, array_intersect_key($prefs, $current));
        $merged['quietstart'] = max(0, min(23, (int) $merged['quietstart']));
        $merged['quietend'] = max(0, min(23, (int) $merged['quietend']));
        $merged['maxperday'] = max(0, min(3, (int) $merged['maxperday']));
        $record = $DB->get_record('local_lmslabs_coach_prefs', ['userid' => $userid]);
        $data = (object) [
            'userid' => $userid,
            'enabled' => (int) $merged['enabled'],
            'quietstart' => $merged['quietstart'],
            'quietend' => $merged['quietend'],
            'maxperday' => $merged['maxperday'],
            'weekly' => (int) $merged['weekly'],
            'timemodified' => time(),
        ];
        if ($record) {
            $data->id = $record->id;
            $DB->update_record('local_lmslabs_coach_prefs', $data);
        } else {
            $DB->insert_record('local_lmslabs_coach_prefs', $data);
        }
        return self::get($userid);
    }

    /**
     * Whether a nudge may go out now, and why not.
     *
     * @param int $userid
     * @param string $trigger
     * @param int $cmid
     * @param int|null $now
     * @return string Empty when allowed, otherwise the reason code.
     */
    public static function may_nudge(int $userid, string $trigger, int $cmid, ?int $now = null): string {
        global $DB;
        $now = $now ?? time();
        $prefs = self::get($userid);
        // A check-in is one the learner booked themselves at wrap-up, so it goes even with other nudges off.
        if (!$prefs['enabled'] && $trigger !== 'weekly' && $trigger !== 'checkin') {
            return 'optedout';
        }
        if ($trigger === 'weekly' && !$prefs['weekly']) {
            return 'optedout';
        }
        $user = \core_user::get_user($userid);
        if (!$user || $user->deleted || $user->suspended) {
            return 'inactiveuser';
        }
        $hour = (int) userdate($now, '%H', \core_date::get_user_timezone($user), false);
        if (self::in_quiet_hours($hour, $prefs['quietstart'], $prefs['quietend'])) {
            return 'quiethours';
        }
        $today = $DB->count_records_select(
            'local_lmslabs_coach_nudges',
            'userid = ? AND timesent > ?',
            [$userid, $now - DAYSECS]
        );
        if ($prefs['maxperday'] <= 0 || $today >= $prefs['maxperday']) {
            return 'dailycap';
        }
        if (
            $trigger !== 'checkin' && $DB->record_exists_select(
                'local_lmslabs_coach_nudges',
                'userid = ? AND nudgetrigger = ? AND cmid = ? AND timesent > ?',
                [$userid, $trigger, $cmid, $now - 3 * DAYSECS]
            )
        ) {
            return 'duplicate';
        }
        return '';
    }

    /**
     * Quiet hours can wrap midnight (20 to 8).
     *
     * @param int $hour
     * @param int $start
     * @param int $end
     * @return bool
     */
    public static function in_quiet_hours(int $hour, int $start, int $end): bool {
        if ($start === $end) {
            return false;
        }
        return $start < $end ? ($hour >= $start && $hour < $end) : ($hour >= $start || $hour < $end);
    }
}
