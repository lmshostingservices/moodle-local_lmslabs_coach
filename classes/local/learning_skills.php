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
 * Learn with AI: learning modes, short lessons on using AI to build real skills, and the learner's own habit counts.
 *
 * Everything here is fixed content and plain counting. The AI never marks a lesson, never scores a habit and never
 * decides anything about the learner. A habit is counted when the learner does it (sends a message in that mode),
 * once per habit per day, and only the learner sees the counts.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class learning_skills {
    /** @var string The usual coach. */
    const MODE_COACH = 'coach';

    /** @var array Learning modes: mode => [icon, habit it counts towards]. Order is the order shown. */
    const MODES = [
        'coach' => ['message', ''],
        'guide' => ['lightbulb', 'tried'],
        'explain' => ['messagetext', 'explained'],
        'quiz' => ['helpcircle', 'quizzed'],
        'reflect' => ['pen', 'reflected'],
    ];

    /** @var string[] Habits the learner can build, in display order. */
    const HABITS = ['tried', 'explained', 'quizzed', 'reflected'];

    /** @var string Habit recorded when a lesson's quick check is answered well. */
    const LESSON = 'lesson';

    /** @var array Lessons: key => [icon, mode to try it in, minutes, number of options, index of the best option]. */
    const LESSONS = [
        'ownwork' => ['shield', 'coach', 2, 3, 1],
        'hints' => ['lightbulb', 'guide', 2, 3, 1],
        'explain' => ['messagetext', 'explain', 2, 3, 2],
        'quiz' => ['helpcircle', 'quiz', 2, 3, 2],
        'verify' => ['search', 'coach', 2, 3, 0],
        'space' => ['calendar', 'quiz', 2, 3, 1],
        'reflect' => ['pen', 'reflect', 2, 3, 0],
    ];

    /** @var string Table. */
    const TABLE = 'local_lmslabs_coach_habit';

    /**
     * Is this a learning mode?
     *
     * @param string $mode
     * @return bool
     */
    public static function valid_mode(string $mode): bool {
        return isset(self::MODES[$mode]);
    }

    /**
     * Is this a lesson?
     *
     * @param string $lesson
     * @return bool
     */
    public static function valid_lesson(string $lesson): bool {
        return isset(self::LESSONS[$lesson]);
    }

    /**
     * The habit a mode counts towards, or '' for the usual coach.
     *
     * @param string $mode
     * @return string
     */
    public static function habit_for_mode(string $mode): string {
        return self::MODES[$mode][1] ?? '';
    }

    /**
     * Count a habit for today. Counting the same habit twice on one day does nothing, so counts are "days you did it".
     *
     * @param int $userid
     * @param int $courseid
     * @param string $habit One of HABITS, or LESSON with the lesson key as $ref.
     * @param string $ref For lessons, the lesson key. Otherwise left empty and the day is used.
     * @param int|null $now
     * @return bool True if this was new.
     */
    public static function record(int $userid, int $courseid, string $habit, string $ref = '', ?int $now = null): bool {
        global $DB;
        if ($habit === self::LESSON) {
            if (!self::valid_lesson($ref)) {
                throw new \invalid_parameter_exception('Unknown lesson ' . $ref);
            }
        } else if (!in_array($habit, self::HABITS, true)) {
            throw new \invalid_parameter_exception('Unknown habit ' . $habit);
        } else {
            $ref = 'd' . self::day($userid, $now ?? time());
        }
        $key = ['userid' => $userid, 'courseid' => $courseid, 'habit' => $habit, 'ref' => $ref];
        if ($DB->record_exists(self::TABLE, $key)) {
            return false;
        }
        try {
            $DB->insert_record(self::TABLE, (object) ($key + ['timecreated' => $now ?? time()]));
        } catch (\dml_write_exception $e) {
            // Two requests at once: the unique index kept one row, which is what we want.
            return false;
        }
        return true;
    }

    /**
     * The learner's day number in their own time zone (YYYYMMDD), so "one a day" follows their midnight.
     *
     * @param int $userid
     * @param int $time
     * @return string
     */
    protected static function day(int $userid, int $time): string {
        $user = \core_user::get_user($userid, 'id, timezone');
        $tz = \core_date::get_user_timezone($user ?: null);
        return (new \DateTime('@' . $time))->setTimezone(new \DateTimeZone($tz))->format('Ymd');
    }

    /**
     * Lessons the learner has done in this course.
     *
     * @param int $userid
     * @param int $courseid
     * @return string[]
     */
    public static function lessons_done(int $userid, int $courseid): array {
        global $DB;
        $done = $DB->get_fieldset_select(
            self::TABLE,
            'ref',
            'userid = ? AND courseid = ? AND habit = ?',
            [$userid, $courseid, self::LESSON]
        );
        return array_values(array_intersect(array_keys(self::LESSONS), $done));
    }

    /**
     * Mark a lesson's quick check. Fixed answers, checked here, never by the AI. A good answer counts the lesson as done.
     *
     * @param int $userid
     * @param int $courseid
     * @param string $lesson
     * @param int $answer Index of the option picked.
     * @return array correct (bool), feedback (string), done (lessons done count)
     */
    public static function check(int $userid, int $courseid, string $lesson, int $answer): array {
        if (!self::valid_lesson($lesson)) {
            throw new \invalid_parameter_exception('Unknown lesson ' . $lesson);
        }
        [, , , $options, $best] = self::LESSONS[$lesson];
        if ($answer < 0 || $answer >= $options) {
            throw new \invalid_parameter_exception('Pick one of the options');
        }
        $correct = $answer === $best;
        if ($correct) {
            self::record($userid, $courseid, self::LESSON, $lesson);
        }
        return [
            'correct' => $correct,
            'feedback' => get_string("ls_lesson_{$lesson}_fb{$answer}", 'local_lmslabs_coach'),
            'done' => count(self::lessons_done($userid, $courseid)),
        ];
    }

    /**
     * Habit summary: days each habit was practised in the last 7 days and in total, plus a 7-day strip.
     *
     * @param int $userid
     * @param int $courseid
     * @param int|null $now
     * @return array
     */
    public static function habits(int $userid, int $courseid, ?int $now = null): array {
        global $DB;
        $now = $now ?? time();
        [$in, $params] = $DB->get_in_or_equal(self::HABITS);
        $rows = $DB->get_records_select(
            self::TABLE,
            "userid = ? AND courseid = ? AND habit $in",
            array_merge([$userid, $courseid], $params),
            'timecreated ASC',
            'id, habit, ref, timecreated'
        );
        $days = [];
        for ($i = 6; $i >= 0; $i--) {
            $days['d' . self::day($userid, $now - $i * DAYSECS)] = [];
        }
        $week = array_fill_keys(self::HABITS, 0);
        $total = array_fill_keys(self::HABITS, 0);
        foreach ($rows as $row) {
            $total[$row->habit]++;
            if (isset($days[$row->ref])) {
                $week[$row->habit]++;
                $days[$row->ref][] = $row->habit;
            }
        }
        $strip = [];
        foreach ($days as $ref => $habits) {
            $strip[] = ['day' => substr($ref, 1), 'habits' => array_values(array_unique($habits))];
        }
        return [
            'week' => $week,
            'total' => $total,
            'activedays' => count(array_filter($strip, fn($d) => !empty($d['habits']))),
            'days' => $strip,
        ];
    }

    /**
     * Everything for the learner's Learn with AI view and the connector, as plain data.
     *
     * @param int $userid
     * @param int $courseid
     * @return array
     */
    public static function overview(int $userid, int $courseid): array {
        $done = self::lessons_done($userid, $courseid);
        $lessons = [];
        foreach (self::LESSONS as $key => [$icon, $mode, $minutes]) {
            $lessons[] = [
                'key' => $key,
                'title' => get_string("ls_lesson_{$key}", 'local_lmslabs_coach'),
                'summary' => get_string("ls_lesson_{$key}_sum", 'local_lmslabs_coach'),
                'mode' => $mode,
                'minutes' => $minutes,
                'done' => in_array($key, $done, true),
            ];
        }
        $next = array_values(array_filter($lessons, fn($l) => !$l['done']))[0] ?? null;
        $modes = [];
        foreach (self::MODES as $mode => [$icon, $habit]) {
            $modes[] = [
                'mode' => $mode,
                'title' => get_string("ls_mode_{$mode}", 'local_lmslabs_coach'),
                'summary' => get_string("ls_mode_{$mode}_sum", 'local_lmslabs_coach'),
                'habit' => $habit,
            ];
        }
        return [
            'lessons' => $lessons,
            'lessonsdone' => count($done),
            'lessonstotal' => count(self::LESSONS),
            'nextlesson' => $next ? $next['key'] : null,
            'habits' => self::habits($userid, $courseid),
            'modes' => $modes,
            'private' => get_string('ls_private', 'local_lmslabs_coach'),
        ];
    }

    /**
     * Full content of one lesson, for the lesson page and the connector.
     *
     * @param string $lesson
     * @return array
     */
    public static function lesson(string $lesson): array {
        if (!self::valid_lesson($lesson)) {
            throw new \invalid_parameter_exception('Unknown lesson ' . $lesson);
        }
        [$icon, $mode, $minutes, $count] = self::LESSONS[$lesson];
        $c = "ls_lesson_{$lesson}";
        $options = [];
        for ($i = 0; $i < $count; $i++) {
            $options[] = get_string("{$c}_o{$i}", 'local_lmslabs_coach');
        }
        return [
            'key' => $lesson,
            'icon' => $icon,
            'mode' => $mode,
            'minutes' => $minutes,
            'title' => get_string($c, 'local_lmslabs_coach'),
            'summary' => get_string("{$c}_sum", 'local_lmslabs_coach'),
            'why' => get_string("{$c}_why", 'local_lmslabs_coach'),
            'try' => [
                get_string("{$c}_try0", 'local_lmslabs_coach'),
                get_string("{$c}_try1", 'local_lmslabs_coach'),
            ],
            'avoid' => get_string("{$c}_avoid", 'local_lmslabs_coach'),
            'question' => get_string("{$c}_q", 'local_lmslabs_coach'),
            'options' => $options,
        ];
    }

    /**
     * The mode the learner picked for this course's conversation.
     *
     * @param int $courseid
     * @return string
     */
    public static function session_mode(int $courseid): string {
        global $SESSION;
        $key = 'local_lmslabs_coach_mode_' . $courseid;
        $mode = (string) ($SESSION->$key ?? self::MODE_COACH);
        return self::valid_mode($mode) ? $mode : self::MODE_COACH;
    }

    /**
     * Remember the mode for this course's conversation.
     *
     * @param int $courseid
     * @param string $mode
     * @return void
     */
    public static function set_session_mode(int $courseid, string $mode): void {
        global $SESSION;
        if (!self::valid_mode($mode)) {
            throw new \invalid_parameter_exception('Unknown learning mode ' . $mode);
        }
        $key = 'local_lmslabs_coach_mode_' . $courseid;
        $SESSION->$key = $mode;
    }

    /**
     * Is Learn with AI switched on for this site?
     *
     * @return bool
     */
    public static function enabled(): bool {
        return get_config('local_lmslabs_coach', 'learnwithai') !== '0';
    }
}
