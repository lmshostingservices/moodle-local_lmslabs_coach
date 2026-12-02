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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/completionlib.php');
require_once($CFG->libdir . '/gradelib.php');
require_once($CFG->libdir . '/grade/grade_outcome.php');
require_once($CFG->libdir . '/grade/grade_scale.php');

/**
 * Learning outcomes: which ones a learner has met, what is left, and what to do next.
 *
 * Moodle 5.3 renamed outcomes to "learning outcomes", made the rating scale optional and added a course page that
 * lists each outcome with its activities. A scaled outcome is rated by the trainer on each linked activity (a grade
 * item with an outcomeid). A scale-less outcome only describes what the activities teach, so it can be covered (its
 * activities are complete) but never "met". Moodle 4.1 to 5.2 have scaled outcomes only. Course competencies, where
 * enabled, are reported beside outcomes because many training organisations use them for the same purpose.
 *
 * Only facts the learner can already see are returned: hidden activities are left out and hidden ratings are never
 * shown to the learner.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class outcomes {
    /** @var int Schema version of the outcomes document. */
    const VERSION = 1;

    /** @var string Every linked activity is rated at or above the met rating. */
    const MET = 'met';
    /** @var string At least one linked activity is rated below the met rating. */
    const NOTYET = 'notyet';
    /** @var string The work is done but a rating is missing or not released yet: the trainer's move. */
    const AWAITING = 'awaiting';
    /** @var string Some of the linked work is done or rated. */
    const INPROGRESS = 'inprogress';
    /** @var string Nothing linked is done yet. */
    const NOTSTARTED = 'notstarted';
    /** @var string Scale-less outcome whose linked, tracked activities are all complete. */
    const COVERED = 'covered';
    /** @var string Scale-less outcome whose activities do not track completion. */
    const NOTTRACKED = 'nottracked';
    /** @var string No activity the learner can see is linked to the outcome. */
    const NOACTIVITIES = 'noactivities';

    /** @var int Most learners in one trainer view. */
    const MAX_LEARNERS = 500;

    /**
     * What this Moodle site supports.
     *
     * @return array enabled, scaleless, outcomespage, competencies, moodlebranch
     */
    public static function support(): array {
        global $CFG;
        // The 5.3 API (scale-less outcomes and the course page) arrived together.
        $scaleless = method_exists('\grade_outcome', 'get_modules_mapped_to_course_outcomes');
        $competencies = false;
        try {
            $competencies = class_exists('\core_competency\api') && \core_competency\api::is_enabled();
        } catch (\Throwable $e) {
            $competencies = false;
        }
        return [
            'enabled' => !empty($CFG->enableoutcomes),
            'scaleless' => $scaleless,
            'outcomespage' => $scaleless,
            'competencies' => $competencies,
            'moodlebranch' => compat::moodle_branch(),
        ];
    }

    /**
     * The lowest scale position (1-based) that counts as met.
     *
     * "upperhalf" (default): the upper half of the scale, so Satisfactory on Not yet satisfactory / Satisfactory /
     * Excellent, and Competent on Not yet competent / Competent. "top": only the highest position.
     *
     * @param int $scalesize Number of items on the scale.
     * @param string|null $rule Defaults to the site setting.
     * @return int
     */
    public static function met_index(int $scalesize, ?string $rule = null): int {
        $rule = $rule ?? (string) get_config('local_lmslabs_coach', 'outcomemetrule');
        if ($scalesize <= 1) {
            return max(1, $scalesize);
        }
        return $rule === 'top' ? $scalesize : intdiv($scalesize, 2) + 1;
    }

    /**
     * Decide an outcome's status from its linked activities. Pure, so the learner and trainer views agree.
     *
     * @param bool $scaled
     * @param array $activities Each: state (complete|notstarted|locked), tracked (bool), rating (?int, 1-based),
     *        ratinghidden (bool).
     * @param int $metindex
     * @return array status, done, total, rated, ratedmet
     */
    public static function assess(bool $scaled, array $activities, int $metindex): array {
        $total = count($activities);
        $tracked = array_filter($activities, fn($a) => !empty($a['tracked']));
        $done = count(array_filter($activities, fn($a) => ($a['state'] ?? '') === 'complete'));
        $result = ['status' => self::NOTSTARTED, 'done' => $done, 'total' => $total, 'rated' => 0, 'ratedmet' => 0];
        if (!$total) {
            $result['status'] = self::NOACTIVITIES;
            return $result;
        }
        if (!$scaled) {
            $trackeddone = count(array_filter($tracked, fn($a) => ($a['state'] ?? '') === 'complete'));
            if (!$tracked) {
                $result['status'] = self::NOTTRACKED;
            } else if ($trackeddone === count($tracked)) {
                $result['status'] = self::COVERED;
            } else if ($trackeddone > 0) {
                $result['status'] = self::INPROGRESS;
            }
            return $result;
        }
        $rated = array_filter($activities, fn($a) => isset($a['rating']) && $a['rating'] !== null && empty($a['ratinghidden']));
        $ratedmet = array_filter($rated, fn($a) => $a['rating'] >= $metindex);
        $hidden = array_filter($activities, fn($a) => !empty($a['ratinghidden']));
        $result['rated'] = count($rated);
        $result['ratedmet'] = count($ratedmet);
        if (count($rated) > count($ratedmet)) {
            $result['status'] = self::NOTYET;
        } else if (count($rated) === $total) {
            $result['status'] = self::MET;
        } else {
            // Work that is complete (or rated but not released) and still has no visible rating waits on the trainer.
            $unrated = array_filter($activities, fn($a) => !isset($a['rating']) || $a['rating'] === null
                || !empty($a['ratinghidden']));
            $waiting = array_filter($unrated, fn($a) => ($a['state'] ?? '') === 'complete' || !empty($a['ratinghidden']));
            if ($hidden || ($waiting && count($waiting) === count($unrated))) {
                $result['status'] = self::AWAITING;
            } else if ($rated || $done) {
                $result['status'] = self::INPROGRESS;
            }
        }
        return $result;
    }

    /**
     * One learner's learning outcomes (and course competencies) in one course.
     *
     * @param \stdClass $course
     * @param int $userid
     * @return array
     */
    public static function for_user(\stdClass $course, int $userid): array {
        $support = self::support();
        $context = \context_course::instance($course->id);
        $result = [
            'version' => self::VERSION,
            'course' => [
                'id' => (int) $course->id,
                'fullname' => format_string($course->fullname, true, ['context' => $context]),
            ],
            'support' => $support,
            'pageurl' => self::page_url((int) $course->id, $support),
            'outcomes' => [],
            'competencies' => [],
            'summary' => [],
        ];
        $modinfo = get_fast_modinfo($course, $userid);
        $completion = new \completion_info($course);
        if ($support['enabled']) {
            $viewhidden = has_capability('moodle/grade:viewhidden', $context, $userid);
            $result['outcomes'] = self::learner_outcomes($course, $userid, $modinfo, $completion, $viewhidden, $support);
        }
        if ($support['competencies']) {
            $result['competencies'] = self::learner_competencies($course, $userid, $modinfo, $completion);
        }
        $result['summary'] = self::summarise($result['outcomes'], $result['competencies']);
        return $result;
    }

    /**
     * Compact view for the learner snapshot: counts and the one outcome to work on next.
     *
     * @param \stdClass $course
     * @param int $userid
     * @return array|null null when the course uses neither outcomes nor competencies.
     */
    public static function snapshot_summary(\stdClass $course, int $userid): ?array {
        $data = self::for_user($course, $userid);
        if (!$data['outcomes'] && !$data['competencies']) {
            return null;
        }
        return $data['summary'] + ['pageurl' => $data['pageurl']];
    }

    /**
     * Learner view of every outcome available in the course.
     *
     * @param \stdClass $course
     * @param int $userid
     * @param \course_modinfo $modinfo
     * @param \completion_info $completion
     * @param bool $viewhidden
     * @param array $support
     * @return array
     */
    protected static function learner_outcomes(
        \stdClass $course,
        int $userid,
        \course_modinfo $modinfo,
        \completion_info $completion,
        bool $viewhidden,
        array $support
    ): array {
        $outcomes = \grade_outcome::fetch_all_available($course->id);
        if (!$outcomes) {
            return [];
        }
        $items = self::outcome_items((int) $course->id);
        $scalelessmap = $support['scaleless'] ? self::scaleless_map((int) $course->id) : [];
        $result = [];
        foreach ($outcomes as $outcome) {
            $scale = self::scale_items($outcome);
            $scaled = $scale !== null;
            $metindex = $scaled ? self::met_index(count($scale)) : 0;
            $activities = [];
            $rows = $scaled ? ($items[(int) $outcome->id] ?? []) : array_map(
                fn($cmid) => ['cmid' => $cmid, 'item' => null],
                $scalelessmap[(int) $outcome->id] ?? []
            );
            foreach ($rows as $row) {
                $cm = $modinfo->cms[$row['cmid']] ?? null;
                if (!$cm || $cm->deletioninprogress || !$cm->is_visible_on_course_page()) {
                    continue;
                }
                $activity = self::activity_row($cm, $userid, $completion);
                if ($scaled && $row['item']) {
                    $rating = self::rating($row['item'], $userid, $scale, $metindex, $viewhidden);
                    $activity = array_merge($activity, $rating);
                }
                $activities[(int) $cm->id] = $activity;
            }
            $activities = self::in_course_order($modinfo, $activities);
            $assessment = self::assess($scaled, $activities, $metindex);
            $result[] = [
                'id' => (int) $outcome->id,
                'shortname' => format_string($outcome->shortname, true, ['context' => \context_course::instance($course->id)]),
                'name' => format_string($outcome->fullname, true, ['context' => \context_course::instance($course->id)]),
                'description' => compat::text($outcome->description ?? '', 600),
                'scope' => empty($outcome->courseid) ? 'site' : 'course',
                'scaled' => $scaled,
                'scale' => $scale ?? [],
                'metrating' => $scaled ? $scale[$metindex - 1] : null,
                'activities' => array_values($activities),
                'nextactivity' => self::next_for($activities, $scaled),
            ] + $assessment + ['label' => self::label($assessment['status'])];
        }
        return $result;
    }

    /**
     * Course competencies with the learner's rating in this course, where competencies are enabled.
     *
     * @param \stdClass $course
     * @param int $userid
     * @param \course_modinfo $modinfo
     * @param \completion_info $completion
     * @return array
     */
    protected static function learner_competencies(
        \stdClass $course,
        int $userid,
        \course_modinfo $modinfo,
        \completion_info $completion
    ): array {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT c.id, c.shortname, c.idnumber, c.description, c.descriptionformat
               FROM {competency_coursecomp} cc
               JOIN {competency} c ON c.id = cc.competencyid
              WHERE cc.courseid = :courseid
           ORDER BY cc.sortorder, cc.id",
            ['courseid' => $course->id]
        );
        if (!$rows) {
            return [];
        }
        $ratings = $DB->get_records(
            'competency_usercompcourse',
            ['userid' => $userid, 'courseid' => $course->id],
            '',
            'competencyid, proficiency, grade'
        );
        $links = [];
        [$in, $params] = $DB->get_in_or_equal(array_keys($rows), SQL_PARAMS_NAMED);
        $modulelinks = $DB->get_records_select(
            'competency_modulecomp',
            "competencyid $in",
            $params,
            'sortorder, id',
            'id, cmid, competencyid'
        );
        foreach ($modulelinks as $link) {
            if (isset($modinfo->cms[$link->cmid])) {
                $links[(int) $link->competencyid][] = (int) $link->cmid;
            }
        }
        $context = \context_course::instance($course->id);
        $result = [];
        foreach ($rows as $row) {
            $activities = [];
            foreach ($links[(int) $row->id] ?? [] as $cmid) {
                $cm = $modinfo->cms[$cmid];
                if ($cm->deletioninprogress || !$cm->is_visible_on_course_page()) {
                    continue;
                }
                $activities[$cmid] = self::activity_row($cm, $userid, $completion);
            }
            $activities = self::in_course_order($modinfo, $activities);
            $rating = $ratings[$row->id] ?? null;
            $label = null;
            if ($rating && $rating->grade !== null) {
                try {
                    $scale = (new \core_competency\competency((int) $row->id))->get_scale();
                    $scale->load_items();
                    $label = $scale->scale_items[(int) $rating->grade - 1] ?? null;
                } catch (\Throwable $e) {
                    $label = null;
                }
            }
            $proficient = $rating && (int) $rating->proficiency === 1;
            $done = count(array_filter($activities, fn($a) => $a['state'] === 'complete'));
            if ($proficient) {
                $status = self::MET;
            } else if ($rating && $rating->grade !== null) {
                $status = self::NOTYET;
            } else if (!$activities) {
                $status = self::NOACTIVITIES;
            } else if ($done === count($activities)) {
                $status = self::AWAITING;
            } else {
                $status = $done ? self::INPROGRESS : self::NOTSTARTED;
            }
            $result[] = [
                'id' => (int) $row->id,
                'shortname' => format_string($row->shortname, true, ['context' => $context]),
                'idnumber' => s($row->idnumber),
                'description' => compat::text(
                    format_text($row->description, $row->descriptionformat, ['context' => $context]),
                    600
                ),
                'rating' => $label,
                'status' => $status,
                'label' => self::label($status),
                'done' => $done,
                'total' => count($activities),
                'activities' => array_values($activities),
                'nextactivity' => self::next_for($activities, false),
            ];
        }
        return $result;
    }

    /**
     * Trainer view: every outcome's status across the cohort, and who is waiting for a rating.
     *
     * Uses bulk queries, and the trainer's view of the course: activities hidden from learners are left out, ratings
     * are shown as the trainer sees them.
     *
     * @param \stdClass $course
     * @param int $groupid
     * @param int[]|null $onlyuserids
     * @return array
     */
    public static function cohort(\stdClass $course, int $groupid = 0, ?array $onlyuserids = null): array {
        global $DB;
        $support = self::support();
        $context = \context_course::instance($course->id);
        $result = [
            'version' => self::VERSION,
            'course' => ['id' => (int) $course->id, 'fullname' => format_string($course->fullname, true, ['context' => $context])],
            'support' => $support,
            'pageurl' => self::page_url((int) $course->id, $support),
            'graderurl' => (new \moodle_url('/grade/report/grader/index.php', ['id' => $course->id]))->out(false),
            'outcomes' => [],
            'learners' => [],
            'ratequeue' => [],
            'summary' => ['learners' => 0, 'outcomes' => 0, 'awaiting' => 0, 'truncated' => false],
        ];
        if (!$support['enabled']) {
            return $result;
        }
        $outcomes = \grade_outcome::fetch_all_available($course->id);
        if (!$outcomes) {
            return $result;
        }
        $learners = get_enrolled_users(
            $context,
            'moodle/course:isincompletionreports',
            $groupid,
            'u.id, u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename',
            'u.lastname, u.firstname',
            0,
            0,
            true
        );
        if ($onlyuserids !== null) {
            $learners = array_intersect_key($learners, array_flip($onlyuserids));
        }
        if (count($learners) > self::MAX_LEARNERS) {
            $learners = array_slice($learners, 0, self::MAX_LEARNERS, true);
            $result['summary']['truncated'] = true;
        }
        $modinfo = get_fast_modinfo($course);
        $completion = new \completion_info($course);
        $items = self::outcome_items((int) $course->id);
        $scalelessmap = $support['scaleless'] ? self::scaleless_map((int) $course->id) : [];

        // Linked activities each outcome uses, visible to learners.
        $plan = [];
        $allcmids = [];
        $allitemids = [];
        foreach ($outcomes as $outcome) {
            $scale = self::scale_items($outcome);
            $rows = $scale !== null ? ($items[(int) $outcome->id] ?? []) : array_map(
                fn($cmid) => ['cmid' => $cmid, 'item' => null],
                $scalelessmap[(int) $outcome->id] ?? []
            );
            $links = [];
            foreach ($rows as $row) {
                $cm = $modinfo->cms[$row['cmid']] ?? null;
                if (!$cm || $cm->deletioninprogress || !$cm->visible) {
                    continue;
                }
                $links[(int) $cm->id] = ['cm' => $cm, 'item' => $row['item']];
                $allcmids[(int) $cm->id] = true;
                if ($row['item']) {
                    $allitemids[(int) $row['item']->id] = true;
                }
            }
            $plan[(int) $outcome->id] = ['outcome' => $outcome, 'scale' => $scale, 'links' => $links];
        }

        $userids = array_map('intval', array_keys($learners));
        $states = self::bulk_completion(array_keys($allcmids), $userids);
        $grades = self::bulk_grades(array_keys($allitemids), $userids);

        $perlearner = [];
        foreach ($plan as $outcomeid => $p) {
            $scaled = $p['scale'] !== null;
            $metindex = $scaled ? self::met_index(count($p['scale'])) : 0;
            $counts = array_fill_keys([self::MET, self::NOTYET, self::AWAITING, self::INPROGRESS, self::NOTSTARTED,
                self::COVERED, self::NOTTRACKED, self::NOACTIVITIES], 0);
            foreach ($userids as $uid) {
                $activities = [];
                foreach ($p['links'] as $cmid => $link) {
                    $tracked = $completion->is_enabled($link['cm']) != COMPLETION_TRACKING_NONE;
                    $state = $tracked && in_array($states[$cmid][$uid] ?? -1, [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS], true)
                        ? 'complete' : 'notstarted';
                    $activity = ['cmid' => $cmid, 'state' => $state, 'tracked' => $tracked, 'rating' => null,
                        'ratinghidden' => false];
                    if ($scaled && $link['item']) {
                        $g = $grades[(int) $link['item']->id][$uid] ?? null;
                        $activity['rating'] = $g !== null ? (int) round($g) : null;
                    }
                    $activities[$cmid] = $activity;
                }
                $a = self::assess($scaled, $activities, $metindex);
                $counts[$a['status']]++;
                $perlearner[$uid][$outcomeid] = $a['status'];
                if ($a['status'] === self::AWAITING) {
                    $waiting = array_filter($activities, fn($x) => $x['state'] === 'complete' && $x['rating'] === null);
                    foreach ($waiting as $cmid => $x) {
                        $result['ratequeue'][] = [
                            'userid' => $uid,
                            'fullname' => fullname($learners[$uid]),
                            'outcomeid' => $outcomeid,
                            'outcome' => format_string($p['outcome']->fullname, true, ['context' => $context]),
                            'cmid' => $cmid,
                            'activity' => $p['links'][$cmid]['cm']->get_formatted_name(),
                        ];
                    }
                }
            }
            $n = max(1, count($userids));
            $result['outcomes'][] = [
                'id' => $outcomeid,
                'shortname' => format_string($p['outcome']->shortname, true, ['context' => $context]),
                'name' => format_string($p['outcome']->fullname, true, ['context' => $context]),
                'scope' => empty($p['outcome']->courseid) ? 'site' : 'course',
                'scaled' => $scaled,
                'metrating' => $scaled ? $p['scale'][$metindex - 1] : null,
                'activities' => array_values(array_map(fn($l) => [
                    'cmid' => (int) $l['cm']->id,
                    'name' => $l['cm']->get_formatted_name(),
                ], self::in_course_order($modinfo, $p['links']))),
                'counts' => $counts,
                'metpercent' => (int) round(100 * ($scaled ? $counts[self::MET] : $counts[self::COVERED]) / $n),
            ];
        }
        foreach ($learners as $uid => $learner) {
            $statuses = $perlearner[(int) $uid] ?? [];
            $result['learners'][] = [
                'userid' => (int) $uid,
                'fullname' => fullname($learner),
                'statuses' => (object) array_map('strval', $statuses),
                'met' => count(array_filter($statuses, fn($s) => in_array($s, [self::MET, self::COVERED], true))),
                'total' => count($statuses),
            ];
        }
        // Oldest first is unknown without timestamps; keep course order, capped so the result stays small.
        $result['summary'] = [
            'learners' => count($userids),
            'outcomes' => count($result['outcomes']),
            'awaiting' => count($result['ratequeue']),
            'truncated' => $result['summary']['truncated'],
        ];
        $result['ratequeue'] = array_slice($result['ratequeue'], 0, 100);
        return $result;
    }

    /**
     * Counts, and the outcome to work on next.
     *
     * @param array $outcomes
     * @param array $competencies
     * @return array
     */
    public static function summarise(array $outcomes, array $competencies): array {
        $scaled = array_filter($outcomes, fn($o) => $o['scaled']);
        $scaleless = array_filter($outcomes, fn($o) => !$o['scaled']);
        $count = fn(array $list, string $status) => count(array_filter($list, fn($o) => $o['status'] === $status));
        $next = null;
        // Work on the first outcome rated below the bar, then the first one in progress, then the first not started.
        foreach ([self::NOTYET, self::INPROGRESS, self::NOTSTARTED] as $status) {
            foreach (array_merge($outcomes, $competencies) as $o) {
                if ($o['status'] === $status && !empty($o['nextactivity'])) {
                    $next = ['id' => $o['id'], 'name' => $o['name'] ?? $o['shortname'], 'status' => $status,
                        'kind' => isset($o['scaled']) ? 'outcome' : 'competency', 'activity' => $o['nextactivity']];
                    break 2;
                }
            }
        }
        return [
            'outcomes' => count($outcomes),
            'rated' => count($scaled),
            'met' => $count($scaled, self::MET),
            'notyet' => $count($scaled, self::NOTYET),
            'awaiting' => $count($scaled, self::AWAITING),
            'informational' => count($scaleless),
            'covered' => $count($scaleless, self::COVERED),
            'competencies' => count($competencies),
            'proficient' => $count($competencies, self::MET),
            'next' => $next,
            'label' => self::summary_label(
                count($scaled),
                $count($scaled, self::MET),
                count($scaleless),
                $count($scaleless, self::COVERED),
                count($competencies),
                $count($competencies, self::MET)
            ),
        ];
    }

    /**
     * "3 of 5 learning outcomes met, 2 of 4 covered".
     *
     * @param int $rated
     * @param int $met
     * @param int $informational
     * @param int $covered
     * @param int $competencies
     * @param int $proficient
     * @return string
     */
    protected static function summary_label(
        int $rated,
        int $met,
        int $informational,
        int $covered,
        int $competencies,
        int $proficient
    ): string {
        $parts = [];
        if ($rated) {
            $parts[] = get_string('outcomes_summary_met', 'local_lmslabs_coach', (object) ['met' => $met, 'total' => $rated]);
        }
        if ($informational) {
            $parts[] = get_string(
                'outcomes_summary_covered',
                'local_lmslabs_coach',
                (object) ['covered' => $covered, 'total' => $informational]
            );
        }
        if ($competencies) {
            $parts[] = get_string(
                'outcomes_summary_competencies',
                'local_lmslabs_coach',
                (object) ['met' => $proficient, 'total' => $competencies]
            );
        }
        return implode(', ', $parts);
    }

    /**
     * Learner-facing words for a status.
     *
     * @param string $status
     * @return string
     */
    public static function label(string $status): string {
        return get_string('outcome_status_' . $status, 'local_lmslabs_coach');
    }

    /**
     * The course's learning outcomes page (5.3) or, before that, the learner's grade report.
     *
     * @param int $courseid
     * @param array $support
     * @return string
     */
    protected static function page_url(int $courseid, array $support): string {
        $url = $support['outcomespage']
            ? new \moodle_url('/course/learningoutcomes.php', ['id' => $courseid])
            : new \moodle_url('/grade/report/user/index.php', ['id' => $courseid]);
        return $url->out(false);
    }

    /**
     * Scale items for a scaled outcome, or null for a scale-less one.
     *
     * @param \grade_outcome $outcome
     * @return string[]|null
     */
    protected static function scale_items(\grade_outcome $outcome): ?array {
        if (empty($outcome->scaleid)) {
            return null;
        }
        $scale = \grade_scale::fetch(['id' => $outcome->scaleid]);
        if (!$scale) {
            return null;
        }
        $scale->load_items();
        $items = array_values(array_map(fn($i) => format_string(trim($i)), $scale->scale_items));
        return $items ?: null;
    }

    /**
     * Activity grade items that carry an outcome, by outcome id, then course module.
     *
     * @param int $courseid
     * @return array outcomeid => list of ['cmid' => int, 'item' => \grade_item]
     */
    protected static function outcome_items(int $courseid): array {
        $items = \grade_item::fetch_all(['courseid' => $courseid, 'itemtype' => 'mod']) ?: [];
        $result = [];
        $cmcache = [];
        foreach ($items as $item) {
            if (empty($item->outcomeid) || empty($item->itemmodule)) {
                continue;
            }
            $key = $item->itemmodule . ':' . $item->iteminstance;
            if (!array_key_exists($key, $cmcache)) {
                $cm = get_coursemodule_from_instance($item->itemmodule, $item->iteminstance, $courseid, false, IGNORE_MISSING);
                $cmcache[$key] = $cm ? (int) $cm->id : null;
            }
            if ($cmcache[$key]) {
                $result[(int) $item->outcomeid][] = ['cmid' => $cmcache[$key], 'item' => $item];
            }
        }
        return $result;
    }

    /**
     * Scale-less outcome links (Moodle 5.3), by outcome id.
     *
     * @param int $courseid
     * @return array outcomeid => int[] cmids
     */
    protected static function scaleless_map(int $courseid): array {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT gom.id, goc.outcomeid, gom.cmid
               FROM {grade_outcomes_modules} gom
               JOIN {grade_outcomes_courses} goc ON goc.id = gom.outcomecourseid
              WHERE goc.courseid = :courseid",
            ['courseid' => $courseid]
        );
        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row->outcomeid][] = (int) $row->cmid;
        }
        return $result;
    }

    /**
     * One linked activity as the learner sees it.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @param \completion_info $completion
     * @return array
     */
    protected static function activity_row(\cm_info $cm, int $userid, \completion_info $completion): array {
        $tracked = $completion->is_enabled($cm) != COMPLETION_TRACKING_NONE;
        $state = 'notstarted';
        $reason = '';
        if (!$cm->uservisible) {
            $state = 'locked';
            $reason = compat::text(is_string($cm->availableinfo) ? $cm->availableinfo : '', 200);
        } else if ($tracked) {
            $data = $completion->get_data($cm, false, $userid);
            if (in_array((int) $data->completionstate, [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS], true)) {
                $state = 'complete';
            }
        }
        return [
            'cmid' => (int) $cm->id,
            'name' => $cm->get_formatted_name(),
            'modname' => $cm->modname,
            'url' => $cm->uservisible && $cm->url ? $cm->url->out(false) : '',
            'state' => $state,
            'reason' => $reason,
            'tracked' => $tracked,
            'minutes' => activity::estimate_minutes($cm),
            'rating' => null,
            'ratinglabel' => null,
            'ratingmet' => null,
            'ratinghidden' => false,
        ];
    }

    /**
     * The learner's rating on an outcome grade item, as far as they may see it.
     *
     * @param \grade_item $item
     * @param int $userid
     * @param string[] $scale
     * @param int $metindex
     * @param bool $viewhidden
     * @return array rating, ratinglabel, ratingmet, ratinghidden
     */
    protected static function rating(\grade_item $item, int $userid, array $scale, int $metindex, bool $viewhidden): array {
        $grade = new \grade_grade(['itemid' => $item->id, 'userid' => $userid]);
        $none = ['rating' => null, 'ratinglabel' => null, 'ratingmet' => null, 'ratinghidden' => false];
        if (empty($grade->id) || $grade->finalgrade === null) {
            return $none;
        }
        if (!$viewhidden && ($item->is_hidden() || $grade->is_hidden())) {
            // Rated, but the trainer has not released it: say only that it is not released yet.
            return ['ratinghidden' => true] + $none;
        }
        $index = (int) round((float) $grade->finalgrade);
        if ($index < 1 || $index > count($scale)) {
            return $none;
        }
        return ['rating' => $index, 'ratinglabel' => $scale[$index - 1], 'ratingmet' => $index >= $metindex,
            'ratinghidden' => false];
    }

    /**
     * The first linked activity still to do: not complete (scale-less) or not yet rated at the bar (scaled).
     *
     * @param array $activities
     * @param bool $scaled
     * @return array|null
     */
    protected static function next_for(array $activities, bool $scaled): ?array {
        foreach ($activities as $a) {
            if ($a['state'] === 'locked' || !$a['url']) {
                continue;
            }
            if ($scaled) {
                $unrated = $a['rating'] === null && !$a['ratinghidden'];
                $todo = $a['ratingmet'] === false || ($unrated && $a['state'] !== 'complete');
            } else {
                $todo = $a['state'] !== 'complete' && $a['tracked'];
            }
            if ($todo) {
                return ['cmid' => $a['cmid'], 'name' => $a['name'], 'url' => $a['url'], 'minutes' => $a['minutes'],
                    'why' => $a['ratingmet'] === false ? 'rerate' : 'todo'];
            }
        }
        return null;
    }

    /**
     * Sort activities (keyed by cmid) in course order.
     *
     * @param \course_modinfo $modinfo
     * @param array $activities
     * @return array
     */
    protected static function in_course_order(\course_modinfo $modinfo, array $activities): array {
        $order = array_flip(array_keys($modinfo->get_cms()));
        uksort($activities, fn($a, $b) => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX));
        return $activities;
    }

    /**
     * Completion states for many learners in one query.
     *
     * @param int[] $cmids
     * @param int[] $userids
     * @return array cmid => userid => completionstate
     */
    protected static function bulk_completion(array $cmids, array $userids): array {
        global $DB;
        if (!$cmids || !$userids) {
            return [];
        }
        [$cin, $cparams] = $DB->get_in_or_equal($cmids, SQL_PARAMS_NAMED, 'c');
        [$uin, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
        $result = [];
        $rs = $DB->get_recordset_select(
            'course_modules_completion',
            "coursemoduleid $cin AND userid $uin",
            $cparams + $uparams,
            '',
            'id, coursemoduleid, userid, completionstate'
        );
        foreach ($rs as $row) {
            $result[(int) $row->coursemoduleid][(int) $row->userid] = (int) $row->completionstate;
        }
        $rs->close();
        return $result;
    }

    /**
     * Final grades on outcome items for many learners in one query.
     *
     * @param int[] $itemids
     * @param int[] $userids
     * @return array itemid => userid => finalgrade
     */
    protected static function bulk_grades(array $itemids, array $userids): array {
        global $DB;
        if (!$itemids || !$userids) {
            return [];
        }
        [$iin, $iparams] = $DB->get_in_or_equal($itemids, SQL_PARAMS_NAMED, 'i');
        [$uin, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
        $result = [];
        $rs = $DB->get_recordset_select(
            'grade_grades',
            "itemid $iin AND userid $uin AND finalgrade IS NOT NULL",
            $iparams + $uparams,
            '',
            'id, itemid, userid, finalgrade'
        );
        foreach ($rs as $row) {
            $result[(int) $row->itemid][(int) $row->userid] = (float) $row->finalgrade;
        }
        $rs->close();
        return $result;
    }
}
