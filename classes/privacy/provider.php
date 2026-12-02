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

/**
 * Privacy provider.
 *
 * Learner data tied to a course (coaching log, notes, nudges, practice, learning habits) lives in the course context,
 * so course deletion and course retention clear it. Preferences and connected apps live in the user context. Teacher
 * ids on policies and the question map are declared and anonymised on delete.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_lmslabs_coach\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_lmslabs_coach\local\journey;

/**
 * Privacy provider.
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\user_preference_provider {
    /** @var array Learner tables with a courseid, and the fields that hold personal data. */
    const COURSE_TABLES = [
        'local_lmslabs_coach_log' => ['userid', 'courseid', 'cmids', 'rungs', 'minutes', 'source', 'taps', 'typed', 'practice',
            'timecreated'],
        'local_lmslabs_coach_notes' => ['userid', 'courseid', 'topic', 'note', 'timecreated', 'timemodified'],
        'local_lmslabs_coach_nudges' => ['userid', 'courseid', 'cmid', 'nudgetrigger', 'timesent'],
        'local_lmslabs_coach_practice' => ['userid', 'courseid', 'cmid', 'topic', 'total', 'correct', 'shared', 'timecreated'],
        'local_lmslabs_coach_report' => ['userid', 'courseid', 'question', 'reply', 'reason', 'comment', 'resolution',
            'resolvedby', 'timecreated'],
        'local_lmslabs_coach_habit' => ['userid', 'courseid', 'habit', 'ref', 'timecreated'],
    ];

    /** @var string Reported replies also name the reviewer, who is a different user from the learner. */
    const REVIEW_TABLE = 'local_lmslabs_coach_report';

    /** @var array Tables tied to the user only. */
    const USER_TABLES = [
        'local_lmslabs_coach_prefs' => ['userid', 'enabled', 'quietstart', 'quietend', 'maxperday', 'weekly', 'timemodified'],
        'local_lmslabs_coach_otoken' => ['userid', 'clientid', 'expires', 'revoked', 'timecreated'],
        'local_lmslabs_coach_ocode' => ['userid', 'clientid', 'redirecturi', 'expires'],
        'local_lmslabs_coach_active' => ['userid', 'month', 'timecreated'],
    ];

    /** @var array Tables that record which teacher changed them. */
    const TEACHER_TABLES = [
        'local_lmslabs_coach_policy' => ['usermodified', 'courseid', 'cmid', 'policy', 'timemodified'],
        'local_lmslabs_coach_qmap' => ['usermodified', 'courseid', 'questionid', 'targetcmid', 'timemodified'],
    ];

    /**
     * Describe the data.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        foreach (self::COURSE_TABLES + self::USER_TABLES + self::TEACHER_TABLES as $table => $fields) {
            $collection->add_database_table($table, array_combine($fields, array_map(
                fn($f) => 'privacy:metadata:' . $table . ':' . $f,
                $fields
            )), 'privacy:metadata:' . $table);
        }
        $collection->add_external_location_link('anthropic', [
            'snapshot' => 'privacy:metadata:anthropic:snapshot',
            'message' => 'privacy:metadata:anthropic:message',
        ], 'privacy:metadata:anthropic');
        $collection->add_external_location_link('nudgeworker', [
            'userid' => 'privacy:metadata:nudgeworker:userid',
            'event' => 'privacy:metadata:nudgeworker:event',
        ], 'privacy:metadata:nudgeworker');
        $collection->add_user_preference('local_lmslabs_coach_usage', 'privacy:metadata:preference:usage');
        $collection->add_user_preference(\local_lmslabs_coach\local\learning_style::PREF, 'privacy:metadata:preference:style');
        $collection->add_user_preference(journey::PREF_WELCOMED, 'privacy:metadata:preference:welcomed');
        $collection->add_user_preference(journey::PREF_CHECKIN . '<courseid>', 'privacy:metadata:preference:checkin');
        $collection->add_user_preference(journey::PREF_SEEN . '<courseid>', 'privacy:metadata:preference:seen');
        return $collection;
    }

    /**
     * Contexts holding a user's data.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        global $DB;
        $contextlist = new contextlist();
        $params = ['contextlevel' => CONTEXT_COURSE, 'userid' => $userid];
        foreach (self::COURSE_TABLES as $table => $unused) {
            $contextlist->add_from_sql("SELECT DISTINCT ctx.id FROM {context} ctx
                JOIN {{$table}} t ON t.courseid = ctx.instanceid AND ctx.contextlevel = :contextlevel
                WHERE t.userid = :userid", $params);
        }
        foreach (self::TEACHER_TABLES as $table => $unused) {
            $contextlist->add_from_sql("SELECT DISTINCT ctx.id FROM {context} ctx
                JOIN {{$table}} t ON t.courseid = ctx.instanceid AND ctx.contextlevel = :contextlevel
                WHERE t.usermodified = :userid", $params);
        }
        $contextlist->add_from_sql("SELECT DISTINCT ctx.id FROM {context} ctx
            JOIN {" . self::REVIEW_TABLE . "} t ON t.courseid = ctx.instanceid AND ctx.contextlevel = :contextlevel
            WHERE t.resolvedby = :userid", $params);
        foreach (self::USER_TABLES as $table => $unused) {
            if ($DB->record_exists($table, ['userid' => $userid])) {
                $contextlist->add_user_context($userid);
                break;
            }
        }
        return $contextlist;
    }

    /**
     * Users with data in a context.
     *
     * @param userlist $userlist
     * @return void
     */
    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();
        if ($context instanceof \context_course) {
            foreach (self::COURSE_TABLES as $table => $unused) {
                $userlist->add_from_sql(
                    'userid',
                    "SELECT userid FROM {{$table}} WHERE courseid = :courseid",
                    ['courseid' => $context->instanceid]
                );
            }
            foreach (self::TEACHER_TABLES as $table => $unused) {
                $userlist->add_from_sql(
                    'usermodified',
                    "SELECT usermodified FROM {{$table}} WHERE courseid = :courseid",
                    ['courseid' => $context->instanceid]
                );
            }
            $userlist->add_from_sql(
                'resolvedby',
                "SELECT resolvedby FROM {" . self::REVIEW_TABLE . "} WHERE courseid = :courseid AND resolvedby > 0",
                ['courseid' => $context->instanceid]
            );
        } else if ($context instanceof \context_user) {
            global $DB;
            foreach (self::USER_TABLES as $table => $unused) {
                if ($DB->record_exists($table, ['userid' => $context->instanceid])) {
                    $userlist->add_user($context->instanceid);
                    return;
                }
            }
        }
    }

    /**
     * Export.
     *
     * @param approved_contextlist $contextlist
     * @return void
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_course) {
                foreach (self::COURSE_TABLES as $table => $fields) {
                    self::export_records($context, $table, $DB->get_records(
                        $table,
                        ['userid' => $userid, 'courseid' => $context->instanceid],
                        'id',
                        implode(', ', array_merge(['id'], $fields))
                    ));
                }
                foreach (self::TEACHER_TABLES as $table => $fields) {
                    self::export_records($context, $table, $DB->get_records(
                        $table,
                        ['usermodified' => $userid, 'courseid' => $context->instanceid],
                        'id',
                        implode(', ', array_merge(['id'], $fields))
                    ));
                }
                // Reports this user reviewed: what they wrote, not the learner's words.
                $reviewed = $DB->get_records_select(
                    self::REVIEW_TABLE,
                    'resolvedby = ? AND courseid = ? AND userid <> ?',
                    [$userid, $context->instanceid, $userid],
                    'id',
                    'id, courseid, resolution, timemodified'
                );
                if ($reviewed) {
                    writer::with_context($context)->export_data(
                        [
                            get_string('pluginname', 'local_lmslabs_coach'),
                            get_string('privacy:path:reviewed', 'local_lmslabs_coach'),
                        ],
                        (object) ['records' => array_values(array_map(function ($r) {
                            $r->timemodified = transform::datetime($r->timemodified);
                            unset($r->id);
                            return $r;
                        }, $reviewed))]
                    );
                }
            } else if ($context instanceof \context_user && $context->instanceid == $userid) {
                foreach (self::USER_TABLES as $table => $fields) {
                    self::export_records($context, $table, $DB->get_records(
                        $table,
                        ['userid' => $userid],
                        'id',
                        implode(', ', array_merge(['id'], $fields))
                    ));
                }
            }
        }
    }

    /**
     * Write one table's records.
     *
     * @param \context $context
     * @param string $table
     * @param array $records
     * @return void
     */
    protected static function export_records(\context $context, string $table, array $records): void {
        if (!$records) {
            return;
        }
        $data = array_values(array_map(function ($r) {
            foreach (['timecreated', 'timemodified', 'timesent', 'expires'] as $t) {
                if (isset($r->$t)) {
                    $r->$t = transform::datetime($r->$t);
                }
            }
            unset($r->id);
            return $r;
        }, $records));
        writer::with_context($context)->export_data(
            [get_string('pluginname', 'local_lmslabs_coach'), get_string('privacy:path:' . $table, 'local_lmslabs_coach')],
            (object) ['records' => $data]
        );
    }

    /**
     * Delete everything in a context.
     *
     * @param \context $context
     * @return void
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;
        if ($context instanceof \context_course) {
            foreach (self::COURSE_TABLES as $table => $unused) {
                $DB->delete_records($table, ['courseid' => $context->instanceid]);
            }
            foreach (self::TEACHER_TABLES as $table => $unused) {
                $DB->set_field($table, 'usermodified', 0, ['courseid' => $context->instanceid]);
            }
            // The learner rows (with any review note) are already gone with COURSE_TABLES.
            $DB->delete_records_select('user_preferences', 'name IN (?, ?)', [journey::PREF_CHECKIN . $context->instanceid,
                journey::PREF_SEEN . $context->instanceid]);
        } else if ($context instanceof \context_user) {
            self::delete_user_context((int) $context->instanceid);
        }
    }

    /**
     * Delete one user's data in the approved contexts.
     *
     * @param approved_contextlist $contextlist
     * @return void
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            self::delete_users_in($context, [$userid]);
        }
    }

    /**
     * Delete several users' data in one context.
     *
     * @param approved_userlist $userlist
     * @return void
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        self::delete_users_in($userlist->get_context(), array_map('intval', $userlist->get_userids()));
    }

    /**
     * Delete users' data in a context.
     *
     * @param \context $context
     * @param int[] $userids
     * @return void
     */
    protected static function delete_users_in(\context $context, array $userids): void {
        global $DB;
        if (!$userids) {
            return;
        }
        if ($context instanceof \context_course) {
            [$in, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
            $params['courseid'] = $context->instanceid;
            foreach (self::COURSE_TABLES as $table => $unused) {
                $DB->delete_records_select($table, "courseid = :courseid AND userid $in", $params);
            }
            foreach ($userids as $userid) {
                unset_user_preference(journey::PREF_CHECKIN . $context->instanceid, $userid);
                unset_user_preference(journey::PREF_SEEN . $context->instanceid, $userid);
            }
            foreach (self::TEACHER_TABLES as $table => $unused) {
                $DB->set_field_select($table, 'usermodified', 0, "courseid = :courseid AND usermodified $in", $params);
            }
            // A deleted reviewer is no longer named on the reports they reviewed.
            $DB->set_field_select(self::REVIEW_TABLE, 'resolvedby', 0, "courseid = :courseid AND resolvedby $in", $params);
        } else if ($context instanceof \context_user && in_array((int) $context->instanceid, $userids, true)) {
            self::delete_user_context((int) $context->instanceid);
        }
    }

    /**
     * Delete the user-context data: preferences, connected apps and pending sign-in codes.
     *
     * @param int $userid
     * @return void
     */
    protected static function delete_user_context(int $userid): void {
        global $DB;
        \local_lmslabs_coach\oauth\server::revoke_user($userid);
        foreach (self::USER_TABLES as $table => $unused) {
            $DB->delete_records($table, ['userid' => $userid]);
        }
        unset_user_preference('local_lmslabs_coach_usage', $userid);
        unset_user_preference(\local_lmslabs_coach\local\learning_style::PREF, $userid);
        foreach (self::journey_preferences($userid) as $name => $unused) {
            unset_user_preference($name, $userid);
        }
    }

    /**
     * The learner journey preferences: welcome seen, check-ins booked and milestones celebrated, per course.
     *
     * @param int $userid
     * @return array name => value
     */
    protected static function journey_preferences(int $userid): array {
        global $DB;
        $like = [$DB->sql_like('name', '?'), $DB->sql_like('name', '?'), 'name = ?'];
        return $DB->get_records_select_menu(
            'user_preferences',
            'userid = ? AND (' . implode(' OR ', $like) . ')',
            [$userid, $DB->sql_like_escape(journey::PREF_CHECKIN) . '%', $DB->sql_like_escape(journey::PREF_SEEN) . '%',
                journey::PREF_WELCOMED],
            'name',
            'name, value'
        );
    }

    /**
     * Export the daily coach usage preference, even for people with no other coach data.
     *
     * @param int $userid
     * @return void
     */
    public static function export_user_preferences(int $userid) {
        $usage = get_user_preferences('local_lmslabs_coach_usage', null, $userid);
        if ($usage !== null) {
            writer::export_user_preference(
                'local_lmslabs_coach',
                'local_lmslabs_coach_usage',
                $usage,
                get_string('privacy:metadata:preference:usage', 'local_lmslabs_coach')
            );
        }
        $style = get_user_preferences(\local_lmslabs_coach\local\learning_style::PREF, null, $userid);
        if ($style !== null) {
            writer::export_user_preference(
                'local_lmslabs_coach',
                \local_lmslabs_coach\local\learning_style::PREF,
                $style,
                get_string('privacy:metadata:preference:style', 'local_lmslabs_coach')
            );
        }
        foreach (self::journey_preferences($userid) as $name => $value) {
            $key = $name === journey::PREF_WELCOMED ? 'welcomed'
                : (strpos($name, journey::PREF_CHECKIN) === 0 ? 'checkin' : 'seen');
            writer::export_user_preference(
                'local_lmslabs_coach',
                $name,
                $key === 'seen' ? $value : userdate((int) $value),
                get_string('privacy:metadata:preference:' . $key, 'local_lmslabs_coach')
            );
        }
    }
}
