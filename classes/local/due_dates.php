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
 * Due dates for many learners at once.
 *
 * Gives the same answers as {@see dates} (user and group overrides, extensions, team submissions), but loads
 * everything for a set of courses in a fixed number of queries up front, so the nudge run never queries the
 * database once per learner or per activity.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class due_dates {
    /** @var array quiz id => timeclose */
    protected $quizclose = [];
    /** @var array quiz id => userid => override timeclose (null when the override keeps the date) */
    protected $quizuser = [];
    /** @var array quiz id => groupid => override timeclose */
    protected $quizgroup = [];
    /** @var array assign id => record (duedate, teamsubmission, teamsubmissiongroupingid) */
    protected $assigns = [];
    /** @var array assign id => userid => override duedate (null when the override keeps the date) */
    protected $assignuser = [];
    /** @var array assign id => list of [groupid, duedate], in override sort order */
    protected $assigngroup = [];
    /** @var array assign id => userid => extension due date */
    protected $extensions = [];
    /** @var array course id => userid => groupid list */
    protected $members = [];
    /** @var array grouping id => groupid => true */
    protected $groupings = [];
    /** @var array assign id => "userid:groupid" => latest submission */
    protected $submissions = [];

    /**
     * Load dates for these quizzes and assignments.
     *
     * @param int[] $courseids Courses the activities belong to (for group memberships).
     * @param int[] $quizids
     * @param int[] $assignids
     */
    public function __construct(array $courseids, array $quizids, array $assignids) {
        global $DB;
        $courseids = array_values(array_unique(array_map('intval', $courseids)));
        $quizids = array_values(array_unique(array_map('intval', $quizids)));
        $assignids = array_values(array_unique(array_map('intval', $assignids)));

        if ($quizids) {
            [$in, $params] = $DB->get_in_or_equal($quizids);
            $this->quizclose = array_map(
                'intval',
                $DB->get_records_select_menu('quiz', "id $in", $params, '', 'id, timeclose')
            );
            $rs = $DB->get_recordset_select(
                'quiz_overrides',
                "quiz $in",
                $params,
                'id ASC',
                'id, quiz, userid, groupid, timeclose'
            );
            foreach ($rs as $row) {
                $close = $row->timeclose === null ? null : (int) $row->timeclose;
                if ($row->userid) {
                    // Same as the single-learner lookup: the first override row for the learner wins.
                    $this->quizuser[$row->quiz] = $this->quizuser[$row->quiz] ?? [];
                    if (!array_key_exists($row->userid, $this->quizuser[$row->quiz])) {
                        $this->quizuser[$row->quiz][$row->userid] = $close;
                    }
                } else if ($row->groupid && $close !== null) {
                    $this->quizgroup[$row->quiz][$row->groupid] = $close;
                }
            }
            $rs->close();
        }

        if ($assignids) {
            [$in, $params] = $DB->get_in_or_equal($assignids);
            $this->assigns = $DB->get_records_select(
                'assign',
                "id $in",
                $params,
                '',
                'id, duedate, teamsubmission, teamsubmissiongroupingid'
            );
            $rs = $DB->get_recordset_select(
                'assign_overrides',
                "assignid $in",
                $params,
                'sortorder ASC, id ASC',
                'id, assignid, userid, groupid, duedate'
            );
            foreach ($rs as $row) {
                $due = $row->duedate === null ? null : (int) $row->duedate;
                if ($row->userid) {
                    $this->assignuser[$row->assignid] = $this->assignuser[$row->assignid] ?? [];
                    if (!array_key_exists($row->userid, $this->assignuser[$row->assignid])) {
                        $this->assignuser[$row->assignid][$row->userid] = $due;
                    }
                } else if ($row->groupid && $due !== null) {
                    $this->assigngroup[$row->assignid][] = [(int) $row->groupid, $due];
                }
            }
            $rs->close();
            $rs = $DB->get_recordset_select(
                'assign_user_flags',
                "assignment $in AND extensionduedate > 0",
                $params,
                '',
                'id, assignment, userid, extensionduedate'
            );
            foreach ($rs as $row) {
                $this->extensions[$row->assignment][$row->userid] = (int) $row->extensionduedate;
            }
            $rs->close();
            $rs = $DB->get_recordset_select(
                'assign_submission',
                "assignment $in AND latest = 1",
                $params,
                'id ASC',
                'id, assignment, userid, groupid, status, timemodified'
            );
            foreach ($rs as $row) {
                $key = (int) $row->userid . ':' . (int) $row->groupid;
                if (!isset($this->submissions[$row->assignment][$key])) {
                    $this->submissions[$row->assignment][$key] = $row;
                }
            }
            $rs->close();
        }

        if ($courseids && ($this->quizgroup || $this->assigngroup || $this->has_team_assignments())) {
            [$in, $params] = $DB->get_in_or_equal($courseids);
            $rs = $DB->get_recordset_sql(
                "SELECT gm.id, g.courseid, gm.userid, gm.groupid
                   FROM {groups_members} gm
                   JOIN {groups} g ON g.id = gm.groupid
                  WHERE g.courseid $in",
                $params
            );
            foreach ($rs as $row) {
                $this->members[$row->courseid][$row->userid][] = (int) $row->groupid;
            }
            $rs->close();
            $rs = $DB->get_recordset_sql(
                "SELECT gg.id, gg.groupingid, gg.groupid
                   FROM {groupings_groups} gg
                   JOIN {groupings} gs ON gs.id = gg.groupingid
                  WHERE gs.courseid $in",
                $params
            );
            foreach ($rs as $row) {
                $this->groupings[$row->groupingid][$row->groupid] = true;
            }
            $rs->close();
        }
    }

    /**
     * Load dates for every quiz and assignment among these activities.
     *
     * @param \cm_info[] $cms
     * @return self
     */
    public static function for_cms(array $cms): self {
        $courses = $quizzes = $assigns = [];
        foreach ($cms as $cm) {
            $courses[] = (int) $cm->course;
            if ($cm->modname === 'quiz') {
                $quizzes[] = (int) $cm->instance;
            } else if ($cm->modname === 'assign') {
                $assigns[] = (int) $cm->instance;
            }
        }
        return new self($courses, $quizzes, $assigns);
    }

    /**
     * Could this quiz or assignment be due in the next two days for anyone?
     *
     * @param \cm_info $cm
     * @param int $now
     * @return bool
     */
    public function may_be_due_soon(\cm_info $cm, int $now): bool {
        $to = $now + 2 * DAYSECS;
        if ($cm->modname === 'quiz') {
            $base = $this->quizclose[$cm->instance] ?? 0;
            $overrides = array_filter($this->quizuser[$cm->instance] ?? [], fn($close) => $close !== null);
            return ($base >= $now && $base <= $to) || $overrides || !empty($this->quizgroup[$cm->instance]);
        }
        $base = (int) ($this->assigns[$cm->instance]->duedate ?? 0);
        $overrides = array_filter($this->assignuser[$cm->instance] ?? [], fn($due) => $due !== null);
        $extended = array_filter($this->extensions[$cm->instance] ?? [], fn($due) => $due >= $now);
        return ($base >= $now && $base <= $to) || $overrides || !empty($this->assigngroup[$cm->instance]) || $extended;
    }

    /**
     * When the quiz closes for this learner, as {@see dates::quiz_close()}.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return int
     */
    public function quiz_close(\cm_info $cm, int $userid): int {
        $user = $this->quizuser[$cm->instance][$userid] ?? null;
        if ($user !== null) {
            return $user;
        }
        $closes = [];
        foreach ($this->user_groups((int) $cm->course, $userid, (int) ($cm->groupingid ?? 0)) as $groupid) {
            if (isset($this->quizgroup[$cm->instance][$groupid])) {
                $closes[] = $this->quizgroup[$cm->instance][$groupid];
            }
        }
        if ($closes) {
            return in_array(0, $closes, true) ? 0 : max($closes);
        }
        return $this->quizclose[$cm->instance] ?? 0;
    }

    /**
     * When the assignment is due for this learner, as {@see dates::assign_due()}.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return int
     */
    public function assign_due(\cm_info $cm, int $userid): int {
        $due = (int) ($this->assigns[$cm->instance]->duedate ?? 0);
        $user = $this->assignuser[$cm->instance][$userid] ?? null;
        if ($user !== null) {
            $due = $user;
        } else {
            $groups = array_flip($this->user_groups((int) $cm->course, $userid, 0));
            foreach ($this->assigngroup[$cm->instance] ?? [] as [$groupid, $groupdue]) {
                if (isset($groups[$groupid])) {
                    $due = $groupdue;
                    break;
                }
            }
        }
        $extension = $this->extensions[$cm->instance][$userid] ?? 0;
        return $extension > $due ? $extension : $due;
    }

    /**
     * The submission that counts for this learner, as {@see dates::assign_submission()}.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return \stdClass|null
     */
    public function assign_submission(\cm_info $cm, int $userid): ?\stdClass {
        $assign = $this->assigns[$cm->instance] ?? null;
        if (!$assign) {
            return null;
        }
        if (!$assign->teamsubmission) {
            return $this->submissions[$assign->id][$userid . ':0'] ?? null;
        }
        $groups = $this->user_groups((int) $cm->course, $userid, (int) $assign->teamsubmissiongroupingid);
        $groupid = count($groups) === 1 ? reset($groups) : 0;
        return $this->submissions[$assign->id]['0:' . $groupid] ?? null;
    }

    /**
     * The learner's groups in a course, limited to a grouping when one is given.
     *
     * @param int $courseid
     * @param int $userid
     * @param int $groupingid
     * @return int[]
     */
    protected function user_groups(int $courseid, int $userid, int $groupingid): array {
        $groups = array_values(array_unique($this->members[$courseid][$userid] ?? []));
        if ($groupingid) {
            $groups = array_values(array_filter($groups, fn($g) => isset($this->groupings[$groupingid][$g])));
        }
        return $groups;
    }

    /**
     * Is any loaded assignment a team assignment?
     *
     * @return bool
     */
    protected function has_team_assignments(): bool {
        foreach ($this->assigns as $assign) {
            if ($assign->teamsubmission) {
                return true;
            }
        }
        return false;
    }
}
