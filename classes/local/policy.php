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
 * Per-activity coach policy and the help ladder rules.
 *
 * Rungs: 1 ask, 2 nudge, 3 point, 4 explain the concept, 5 practise, 6 reveal (only where allowed).
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class policy {
    /** @var string All six rungs, at any time. */
    const FULL = 'full';
    /** @var string Rungs 1 to 5 at any time, rung 6 only after the quiz closes. */
    const HINTS = 'hints';
    /** @var string No question help while an attempt is open, rungs 1 to 4 after the final attempt. */
    const OFF = 'off';

    /** @var string[] Valid policies. */
    const ALL = [self::FULL, self::HINTS, self::OFF];

    /** @var array Rung names, used in the coaching log and the assessor view. */
    const RUNGS = [1 => 'ask', 2 => 'nudge', 3 => 'point', 4 => 'explain', 5 => 'practise', 6 => 'reveal'];

    /** @var string Stored when a trainer changed only the help cap or material sharing, not the level. */
    const DEFAULT = 'default';

    /**
     * The default policy for an activity, used until a trainer sets one.
     *
     * @param string $modname Module name, e.g. quiz.
     * @param bool $graded Whether the activity has a visible grade item worth marks.
     * @param int $attempts Attempts allowed (quiz), 0 means unlimited.
     * @return string
     */
    public static function default_for(string $modname, bool $graded, int $attempts = 0): string {
        if ($modname === 'assign') {
            return self::OFF;
        }
        if ($modname === 'quiz') {
            if (!$graded) {
                return self::FULL;
            }
            return $attempts === 1 ? self::OFF : self::HINTS;
        }
        if (in_array($modname, ['scorm', 'lesson', 'h5pactivity', 'workshop'], true) && $graded) {
            return self::HINTS;
        }
        return self::FULL;
    }

    /**
     * The help rungs the coach may use on a question right now.
     *
     * @param string $policy full, hints or off.
     * @param bool $attemptopen The learner has an attempt in progress on this activity.
     * @param int|null $attemptsleft Attempts remaining, null for unlimited.
     * @param bool $closed The activity has closed (close date passed).
     * @param bool $revealallowed Moodle's own review options show the right answer now.
     * @param int $maxrung The trainer's most-help ceiling for the activity, 0 for none.
     * @return int[]
     */
    public static function allowed_rungs(
        string $policy,
        bool $attemptopen,
        ?int $attemptsleft,
        bool $closed,
        bool $revealallowed,
        int $maxrung = 0
    ): array {
        $rungs = self::level_rungs($policy, $attemptopen, $attemptsleft, $closed, $revealallowed);
        if ($maxrung > 0) {
            // The trainer's per-activity ceiling: never more help than this, whatever the level would allow.
            $rungs = array_values(array_filter($rungs, fn($r) => $r <= $maxrung));
        }
        return $rungs;
    }

    /**
     * The rungs a help level allows right now, before the activity's own ceiling.
     *
     * @param string $policy
     * @param bool $attemptopen
     * @param int|null $attemptsleft
     * @param bool $closed
     * @param bool $revealallowed
     * @return int[]
     */
    protected static function level_rungs(
        string $policy,
        bool $attemptopen,
        ?int $attemptsleft,
        bool $closed,
        bool $revealallowed
    ): array {
        $finalattemptdone = $attemptsleft !== null && $attemptsleft <= 0;
        // Integrity rule: no answer keys while the learner can still re-attempt.
        $canreveal = $revealallowed && ($finalattemptdone || $closed);

        switch ($policy) {
            case self::OFF:
                if ($attemptopen) {
                    return [];
                }
                return ($finalattemptdone || $closed) ? [1, 2, 3, 4] : [];
            case self::HINTS:
                if ($attemptopen) {
                    return [];
                }
                $rungs = [1, 2, 3, 4, 5];
                if ($canreveal && $closed) {
                    $rungs[] = 6;
                }
                return $rungs;
            case self::FULL:
            default:
                // Full is for practice content: all six rungs, but never more than Moodle itself shows.
                return $revealallowed ? [1, 2, 3, 4, 5, 6] : [1, 2, 3, 4, 5];
        }
    }

    /**
     * Get the stored or default policy for a course module.
     *
     * @param \cm_info|\stdClass $cm
     * @return string
     */
    public static function get_for_cm($cm): string {
        global $DB;
        $stored = $DB->get_field('local_lmslabs_coach_policy', 'policy', ['cmid' => $cm->id]);
        if ($stored && in_array($stored, self::ALL, true)) {
            return $stored;
        }
        [$graded, $attempts] = self::grading_info($cm);
        return self::default_for($cm->modname, $graded, $attempts);
    }

    /**
     * Policies for every activity in a course, keyed by cmid.
     *
     * @param \course_modinfo $modinfo
     * @return array
     */
    public static function get_for_course(\course_modinfo $modinfo): array {
        return array_map(fn($settings) => $settings['policy'], self::settings_for_course($modinfo));
    }

    /**
     * Everything a trainer set for one activity: level, the most help allowed and whether its material may be shown
     * in the learner's AI tool.
     *
     * @param \cm_info|\stdClass $cm
     * @return array ['policy' => string, 'custom' => bool, 'maxrung' => int, 'material' => bool]
     */
    public static function settings_for_cm($cm): array {
        global $DB;
        $record = $DB->get_record('local_lmslabs_coach_policy', ['cmid' => $cm->id], 'policy, maxrung, material');
        return self::settings_from($cm, $record ?: null);
    }

    /**
     * Settings for every activity in a course, keyed by cmid, in one query.
     *
     * @param \course_modinfo $modinfo
     * @return array
     */
    public static function settings_for_course(\course_modinfo $modinfo): array {
        global $DB;
        $stored = $DB->get_records(
            'local_lmslabs_coach_policy',
            ['courseid' => $modinfo->get_course_id()],
            '',
            'cmid, policy, maxrung, material'
        );
        $result = [];
        foreach ($modinfo->get_cms() as $cm) {
            $result[$cm->id] = self::settings_from($cm, $stored[$cm->id] ?? null);
        }
        return $result;
    }

    /**
     * Resolve stored settings against the activity's defaults.
     *
     * @param \cm_info|\stdClass $cm
     * @param \stdClass|null $record
     * @return array
     */
    protected static function settings_from($cm, ?\stdClass $record): array {
        $custom = $record && in_array($record->policy, self::ALL, true);
        if ($custom) {
            $policy = $record->policy;
        } else {
            [$graded, $attempts] = self::grading_info($cm);
            $policy = self::default_for($cm->modname, $graded, $attempts);
        }
        $maxrung = $record ? max(0, min(6, (int) $record->maxrung)) : 0;
        return [
            'policy' => $policy,
            'custom' => $custom,
            'maxrung' => $maxrung === 6 ? 0 : $maxrung,
            'material' => $record ? (bool) $record->material : true,
        ];
    }

    /**
     * Save everything for one activity. A row that matches every default is removed.
     *
     * @param \cm_info|\stdClass $cm
     * @param string $policy full, hints, off or default.
     * @param int $maxrung 0 for no ceiling, else 1 to 5.
     * @param bool $material Whether the activity's own material may be shown in the learner's AI tool.
     * @return void
     */
    public static function save_settings($cm, string $policy, int $maxrung, bool $material): void {
        global $DB, $USER;
        if ($policy !== self::DEFAULT && !in_array($policy, self::ALL, true)) {
            throw new \invalid_parameter_exception('Unknown policy ' . $policy);
        }
        if ($maxrung < 0 || $maxrung > 6) {
            throw new \invalid_parameter_exception('Help ceiling must be 0 to 6');
        }
        $maxrung = $maxrung === 6 ? 0 : $maxrung;
        $record = $DB->get_record('local_lmslabs_coach_policy', ['cmid' => $cm->id]);
        if ($policy === self::DEFAULT && $maxrung === 0 && $material) {
            if ($record) {
                $DB->delete_records('local_lmslabs_coach_policy', ['id' => $record->id]);
            }
            return;
        }
        $fields = ['policy' => $policy, 'maxrung' => $maxrung, 'material' => (int) $material,
            'usermodified' => $USER->id, 'timemodified' => time()];
        if ($record) {
            $DB->update_record('local_lmslabs_coach_policy', (object) (['id' => $record->id] + $fields));
        } else {
            $DB->insert_record('local_lmslabs_coach_policy', (object) (['cmid' => $cm->id, 'courseid' => $cm->course] + $fields));
        }
    }

    /**
     * Label for a help ceiling.
     *
     * @param int $maxrung
     * @return string
     */
    public static function ceiling_label(int $maxrung): string {
        if ($maxrung <= 0 || $maxrung >= 6) {
            return get_string('hl_ceiling_none', 'local_lmslabs_coach');
        }
        return get_string('hl_ceiling_' . self::RUNGS[$maxrung], 'local_lmslabs_coach');
    }

    /**
     * Save a policy.
     *
     * @param \cm_info|\stdClass $cm
     * @param string $policy
     * @return void
     */
    public static function set_for_cm($cm, string $policy): void {
        global $DB, $USER;
        if (!in_array($policy, self::ALL, true)) {
            throw new \invalid_parameter_exception('Unknown policy ' . $policy);
        }
        $record = $DB->get_record('local_lmslabs_coach_policy', ['cmid' => $cm->id]);
        $now = time();
        if ($record) {
            $record->policy = $policy;
            $record->usermodified = $USER->id;
            $record->timemodified = $now;
            $DB->update_record('local_lmslabs_coach_policy', $record);
        } else {
            $DB->insert_record('local_lmslabs_coach_policy', (object) [
                'cmid' => $cm->id,
                'courseid' => $cm->course,
                'policy' => $policy,
                'maxrung' => 0,
                'material' => 1,
                'usermodified' => $USER->id,
                'timemodified' => $now,
            ]);
        }
    }

    /**
     * Whether an activity is graded and how many attempts it allows.
     *
     * @param \cm_info|\stdClass $cm
     * @return array [bool graded, int attempts]
     */
    public static function grading_info($cm): array {
        global $DB;
        // A request cache rather than a static, so it never outlives the request (or a PHPUnit reset).
        $cache = \cache::make_from_params(\cache_store::MODE_REQUEST, 'local_lmslabs_coach', 'gradinginfo');
        $hit = $cache->get($cm->id);
        if ($hit !== false) {
            return $hit;
        }
        $graded = false;
        $attempts = 0;
        if ($cm->modname === 'quiz') {
            $quiz = $DB->get_record('quiz', ['id' => $cm->instance], 'id, grade, attempts');
            $graded = $quiz && $quiz->grade > 0;
            $attempts = $quiz ? (int) $quiz->attempts : 0;
        } else if ($cm->modname === 'assign') {
            $graded = true;
        } else {
            $graded = $DB->record_exists_select(
                'grade_items',
                'courseid = ? AND itemtype = ? AND itemmodule = ? AND iteminstance = ? AND gradetype > 0',
                [$cm->course, 'mod', $cm->modname, $cm->instance]
            );
        }
        $cache->set($cm->id, [$graded, $attempts]);
        return [$graded, $attempts];
    }

    /**
     * Human label for a policy.
     *
     * @param string $policy
     * @return string
     */
    public static function label(string $policy): string {
        return get_string('policy_' . $policy, 'local_lmslabs_coach');
    }
}
