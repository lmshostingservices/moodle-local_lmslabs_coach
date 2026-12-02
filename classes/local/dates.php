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
 * Due dates and submissions as Moodle itself works them out for one learner: user overrides, then group overrides,
 * then the activity's own date, plus assignment extensions; and team submissions for team assignments.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class dates {
    /**
     * When a quiz closes for this learner (0 = never). Same order as quiz_update_effective_access(): a user override
     * wins; otherwise the most generous of the learner's group overrides (no close date counts as most generous).
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return int
     */
    public static function quiz_close(\cm_info $cm, int $userid): int {
        global $DB;
        $base = (int) $DB->get_field('quiz', 'timeclose', ['id' => $cm->instance]);
        $user = $DB->get_record(
            'quiz_overrides',
            ['quiz' => $cm->instance, 'userid' => $userid],
            'id, timeclose',
            IGNORE_MULTIPLE
        );
        if ($user && $user->timeclose !== null) {
            return (int) $user->timeclose;
        }
        $groupids = array_keys(groups_get_all_groups($cm->course, $userid, $cm->groupingid ?? 0, 'g.id'));
        if ($groupids) {
            [$in, $params] = $DB->get_in_or_equal($groupids);
            $closes = $DB->get_fieldset_select(
                'quiz_overrides',
                'timeclose',
                "quiz = ? AND groupid $in AND timeclose IS NOT NULL",
                array_merge([$cm->instance], $params)
            );
            if ($closes) {
                return in_array('0', array_map('strval', $closes), true) ? 0 : (int) max($closes);
            }
        }
        return $base;
    }

    /**
     * When an assignment is due for this learner (0 = no due date). User override, else the highest-priority group
     * override (lowest sortorder), else the activity date; an extension later than that wins.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return int
     */
    public static function assign_due(\cm_info $cm, int $userid): int {
        global $DB;
        $due = (int) $DB->get_field('assign', 'duedate', ['id' => $cm->instance]);
        $user = $DB->get_record(
            'assign_overrides',
            ['assignid' => $cm->instance, 'userid' => $userid],
            'id, duedate',
            IGNORE_MULTIPLE
        );
        if ($user && $user->duedate !== null) {
            $due = (int) $user->duedate;
        } else {
            $groupids = array_keys(groups_get_all_groups($cm->course, $userid, 0, 'g.id'));
            if ($groupids) {
                [$in, $params] = $DB->get_in_or_equal($groupids);
                $group = $DB->get_records_select(
                    'assign_overrides',
                    "assignid = ? AND groupid $in AND duedate IS NOT NULL",
                    array_merge([$cm->instance], $params),
                    'sortorder ASC',
                    'id, duedate',
                    0,
                    1
                );
                if ($group) {
                    $due = (int) reset($group)->duedate;
                }
            }
        }
        $extension = (int) $DB->get_field(
            'assign_user_flags',
            'extensionduedate',
            ['assignment' => $cm->instance, 'userid' => $userid]
        );
        return $extension > $due ? $extension : $due;
    }

    /**
     * The submission that counts for this learner: their own, or their team's for team assignments.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return \stdClass|null
     */
    public static function assign_submission(\cm_info $cm, int $userid): ?\stdClass {
        global $DB;
        $assign = $DB->get_record('assign', ['id' => $cm->instance], 'id, teamsubmission, teamsubmissiongroupingid');
        if (!$assign->teamsubmission) {
            return $DB->get_record('assign_submission', ['assignment' => $assign->id, 'userid' => $userid, 'groupid' => 0,
                'latest' => 1]) ?: null;
        }
        // Same rule as assign::get_submission_group(): exactly one group in the team grouping, else the default team.
        $groups = groups_get_all_groups($cm->course, $userid, (int) $assign->teamsubmissiongroupingid, 'g.id');
        $groupid = count($groups) === 1 ? (int) array_key_first($groups) : 0;
        return $DB->get_record('assign_submission', ['assignment' => $assign->id, 'userid' => 0, 'groupid' => $groupid,
            'latest' => 1]) ?: null;
    }
}
