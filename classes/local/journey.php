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
 * The learner's journey through a coaching session: Welcome (first visit only), Today, Do it, Wrap up.
 *
 * The stage lives in the session, like the conversation. The welcome, the next check-in and the milestones already
 * celebrated are user preferences, so they follow the learner and are exported and deleted with their data.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class journey {
    /** @var string[] The steps on the path strip, in order. */
    const STEPS = ['welcome', 'today', 'doit', 'wrapup'];
    /** @var string User preference: the learner has seen the welcome. */
    const PREF_WELCOMED = 'local_lmslabs_coach_welcomed';
    /** @var string User preference prefix: next check-in time for a course. */
    const PREF_CHECKIN = 'local_lmslabs_coach_checkin_';
    /** @var string User preference prefix: milestones already celebrated in a course. */
    const PREF_SEEN = 'local_lmslabs_coach_seen_';
    /** @var int A check-in nobody could send for this long is dropped. */
    const CHECKIN_EXPIRY = 3 * DAYSECS;

    /**
     * Has the learner seen the welcome?
     *
     * @param int $userid
     * @return bool
     */
    public static function welcomed(int $userid): bool {
        return (bool) get_user_preferences(self::PREF_WELCOMED, false, $userid);
    }

    /**
     * Mark the welcome as seen.
     *
     * @param int $userid
     * @return void
     */
    public static function set_welcomed(int $userid): void {
        set_user_preference(self::PREF_WELCOMED, time(), $userid);
    }

    /**
     * The step the learner is on in this course.
     *
     * @param int $courseid
     * @param int $userid
     * @return string One of {@see STEPS}.
     */
    public static function stage(int $courseid, int $userid): string {
        global $SESSION;
        if (!self::welcomed($userid)) {
            return 'welcome';
        }
        $stage = $SESSION->{'local_lmslabs_coach_stage_' . $courseid} ?? 'today';
        return in_array($stage, self::STEPS, true) ? $stage : 'today';
    }

    /**
     * Move the learner along. A set's stage maps onto the strip: unstuck is still Do it, progress and skills are
     * side doors that leave the strip where it was.
     *
     * @param int $courseid
     * @param string $stage
     * @return void
     */
    public static function set_stage(int $courseid, string $stage): void {
        global $SESSION;
        $map = ['today' => 'today', 'doit' => 'doit', 'unstuck' => 'doit', 'wrapup' => 'wrapup'];
        if (isset($map[$stage])) {
            $SESSION->{'local_lmslabs_coach_stage_' . $courseid} = $map[$stage];
        }
    }

    /**
     * Forget the stage (New chat).
     *
     * @param int $courseid
     * @return void
     */
    public static function reset(int $courseid): void {
        global $SESSION;
        unset($SESSION->{'local_lmslabs_coach_stage_' . $courseid});
    }

    /**
     * Template context for the path strip.
     *
     * @param string $current
     * @return array
     */
    public static function strip(string $current): array {
        $at = array_search($current, self::STEPS, true);
        $steps = [];
        foreach (self::STEPS as $i => $step) {
            $steps[] = [
                'step' => $step,
                'label' => get_string('journey_' . $step, 'local_lmslabs_coach'),
                'done' => $i < $at,
                'current' => $i === $at,
                'last' => $i === count(self::STEPS) - 1,
            ];
        }
        return ['steps' => $steps, 'current' => $current,
            'currentlabel' => get_string('journey_' . $current, 'local_lmslabs_coach')];
    }

    /**
     * Book the next check-in for a course, or cancel it (0 days).
     *
     * @param int $userid
     * @param int $courseid
     * @param int $days 1, 2, or 0 for none.
     * @param int|null $now
     * @return int The time booked, or 0.
     */
    public static function set_checkin(int $userid, int $courseid, int $days, ?int $now = null): int {
        if ($days <= 0) {
            unset_user_preference(self::PREF_CHECKIN . $courseid, $userid);
            return 0;
        }
        $when = choices::checkin_time(min(7, $days), $userid, $now ?? time());
        set_user_preference(self::PREF_CHECKIN . $courseid, $when, $userid);
        return $when;
    }

    /**
     * The check-in booked for a course, 0 if none.
     *
     * @param int $userid
     * @param int $courseid
     * @return int
     */
    public static function checkin(int $userid, int $courseid): int {
        return (int) get_user_preferences(self::PREF_CHECKIN . $courseid, 0, $userid);
    }

    /**
     * Learners whose check-in in this course is due now: booked time passed, not yet expired.
     *
     * @param int $courseid
     * @param int $now
     * @return int[] User ids.
     */
    public static function due_checkins(int $courseid, int $now): array {
        global $DB;
        $rows = $DB->get_records('user_preferences', ['name' => self::PREF_CHECKIN . $courseid], '', 'id, userid, value');
        $due = [];
        foreach ($rows as $row) {
            $when = (int) $row->value;
            if ($when && $when <= $now && $when > $now - self::CHECKIN_EXPIRY) {
                $due[] = (int) $row->userid;
            }
        }
        return $due;
    }

    /**
     * Booked check-ins that are due now, for every course at once.
     *
     * @param int $now
     * @return array courseid => userid list
     */
    public static function due_checkins_by_course(int $now): array {
        global $DB;
        $rs = $DB->get_recordset_select(
            'user_preferences',
            $DB->sql_like('name', ':prefix'),
            ['prefix' => $DB->sql_like_escape(self::PREF_CHECKIN) . '%'],
            '',
            'id, userid, name, value'
        );
        $due = [];
        foreach ($rs as $row) {
            $courseid = (int) substr($row->name, strlen(self::PREF_CHECKIN));
            $when = (int) $row->value;
            if ($courseid && $when && $when <= $now && $when > $now - self::CHECKIN_EXPIRY) {
                $due[$courseid][] = (int) $row->userid;
            }
        }
        $rs->close();
        return $due;
    }

    /**
     * The check-in was sent: clear it, so it goes once.
     *
     * @param int $userid
     * @param int $courseid
     * @return void
     */
    public static function checkin_sent(int $userid, int $courseid): void {
        unset_user_preference(self::PREF_CHECKIN . $courseid, $userid);
    }

    /**
     * What the wrap-up shows: today's work, progress now, and a milestone to celebrate if one is new.
     *
     * Celebrates only real milestones: an outcome or competency rated as met, or the course completed. Each one once.
     *
     * @param \stdClass $course
     * @param int $userid
     * @param bool $markseen Remember the milestone as celebrated.
     * @return array
     */
    public static function wrapup(\stdClass $course, int $userid, bool $markseen = true): array {
        global $DB, $SESSION;
        $courseid = (int) $course->id;
        $snapshot = (new snapshot($course, $userid))->build();
        $log = $SESSION->{'local_lmslabs_coach_log_' . $courseid} ?? null;
        $minutes = $log ? (int) max(1, min(180, ceil((time() - $log['start']) / 60))) : 0;
        $donetoday = $DB->count_records_sql(
            'SELECT COUNT(1) FROM {course_modules_completion} cmc JOIN {course_modules} cm ON cm.id = cmc.coursemoduleid
              WHERE cm.course = ? AND cmc.userid = ? AND cmc.completionstate IN (1, 2) AND cmc.timemodified >= ?',
            [$courseid, $userid, usergetmidnight(time())]
        );

        $seen = json_decode((string) get_user_preferences(self::PREF_SEEN . $courseid, '[]', $userid), true) ?: [];
        $milestone = null;
        $complete = $DB->get_field('course_completions', 'timecompleted', ['course' => $courseid, 'userid' => $userid]);
        if ($complete && !in_array('course', $seen, true)) {
            $milestone = ['key' => 'course', 'kind' => get_string('milestone_course', 'local_lmslabs_coach'),
                'name' => $snapshot['course']['fullname'], 'detail' => userdate(
                    (int) $complete,
                    get_string('strftimedaydate', 'langconfig')
                )];
        }
        $outcomes = outcomes::for_user($course, $userid);
        $met = array_merge(
            array_map(
                fn($o) => ['key' => 'o' . $o['id'], 'name' => $o['name']],
                array_filter($outcomes['outcomes'], fn($o) => $o['status'] === outcomes::MET)
            ),
            array_map(
                fn($c) => ['key' => 'c' . $c['id'], 'name' => $c['shortname'] ?? $c['name'] ?? ''],
                array_filter($outcomes['competencies'], fn($c) => $c['status'] === outcomes::MET)
            )
        );
        $new = array_values(array_filter($met, fn($m) => !in_array($m['key'], $seen, true)));
        if (!$milestone && $new) {
            $milestone = ['key' => $new[0]['key'], 'kind' => get_string('milestone_outcome', 'local_lmslabs_coach'),
                'name' => $new[0]['name'], 'detail' => count($new) > 1
                    ? get_string('milestone_more', 'local_lmslabs_coach', count($new) - 1) : ''];
        }
        if ($markseen && ($milestone || $new)) {
            $keys = array_merge($seen, array_map(fn($m) => $m['key'], $new), $milestone ? [$milestone['key']] : []);
            set_user_preference(self::PREF_SEEN . $courseid, json_encode(array_values(array_unique($keys))), $userid);
        }
        return [
            'minutes' => $minutes,
            'donetoday' => $donetoday,
            'percent' => (int) $snapshot['progress']['percent'],
            'milestone' => $milestone,
            'next' => $snapshot['nextsteps'][0] ?? null,
        ];
    }
}
