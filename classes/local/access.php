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
 * Who a trainer may see: separate groups limit a trainer without moodle/site:accessallgroups to their own groups.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class access {
    /**
     * Groups a viewer is limited to, or null when they may see every learner.
     *
     * @param \stdClass $course
     * @param int|null $viewerid Defaults to the current user.
     * @return int[]|null
     */
    public static function viewer_groups(\stdClass $course, ?int $viewerid = null): ?array {
        global $USER;
        $viewerid = $viewerid ?? (int) $USER->id;
        $context = \context_course::instance($course->id);
        if (
            groups_get_course_groupmode($course) != SEPARATEGROUPS
                || has_capability('moodle/site:accessallgroups', $context, $viewerid)
        ) {
            return null;
        }
        return array_map('intval', array_keys(groups_get_all_groups($course->id, $viewerid)));
    }

    /**
     * The groups a trainer view covers. 0 means "my groups" (or everyone when not limited).
     *
     * @param \stdClass $course
     * @param int $groupid
     * @param int|null $viewerid
     * @return int[]|null null for every learner
     */
    public static function groups_for_view(\stdClass $course, int $groupid, ?int $viewerid = null): ?array {
        $allowed = self::viewer_groups($course, $viewerid);
        if ($groupid) {
            $group = groups_get_group($groupid);
            if (!$group || $group->courseid != $course->id || ($allowed !== null && !in_array($groupid, $allowed))) {
                throw new \moodle_exception('notingroup', 'local_lmslabs_coach');
            }
            return [$groupid];
        }
        return $allowed;
    }

    /**
     * Learner ids a trainer view covers, or null for every learner.
     *
     * @param \stdClass $course
     * @param int $groupid
     * @param int|null $viewerid
     * @return int[]|null
     */
    public static function visible_userids(\stdClass $course, int $groupid = 0, ?int $viewerid = null): ?array {
        global $DB;
        $groups = self::groups_for_view($course, $groupid, $viewerid);
        if ($groups === null) {
            return null;
        }
        if (!$groups) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($groups);
        return array_map('intval', $DB->get_fieldset_sql(
            "SELECT DISTINCT userid FROM {groups_members} WHERE groupid $in",
            $params
        ));
    }

    /**
     * Can the viewer see this learner?
     *
     * @param \stdClass $course
     * @param int $userid
     * @param int|null $viewerid
     * @return bool
     */
    public static function can_see_user(\stdClass $course, int $userid, ?int $viewerid = null): bool {
        $allowed = self::viewer_groups($course, $viewerid);
        if ($allowed === null) {
            return true;
        }
        $theirs = array_map('intval', array_keys(groups_get_all_groups($course->id, $userid)));
        return (bool) array_intersect($allowed, $theirs);
    }

    /**
     * Throw unless the viewer can see this active, enrolled learner.
     *
     * @param \stdClass $course
     * @param int $userid
     * @return void
     */
    public static function require_learner(\stdClass $course, int $userid): void {
        $context = \context_course::instance($course->id);
        if (!is_enrolled($context, $userid, '', true)) {
            throw new \moodle_exception('notenrolled', 'local_lmslabs_coach');
        }
        if (!self::can_see_user($course, $userid)) {
            throw new \moodle_exception('notingroup', 'local_lmslabs_coach');
        }
    }
}
