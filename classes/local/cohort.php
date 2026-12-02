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

/**
 * Trainer and manager views, built from Moodle data trainers can already see. Never conversations or notes.
 *
 * Queries are batched per course so a cohort of 200 learners is one round of SQL, not 200 snapshots.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cohort {
    /**
     * Progress, grade, last access, section heatmap and risk flags per learner.
     *
     * @param \stdClass $course
     * @param int $groupid
     * @param int|null $now
     * @param int[]|null $onlyuserids Limit to these learners (separate groups), null for all.
     * @return array course, sections, learners, summary
     */
    public static function progress(
        \stdClass $course,
        int $groupid = 0,
        ?int $now = null,
        ?array $onlyuserids = null
    ): array {
        global $DB;
        $now = $now ?? time();
        $context = \context_course::instance($course->id);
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
        $modinfo = get_fast_modinfo($course);
        $completion = new \completion_info($course);

        // Tracked activities by section.
        $tracked = [];
        $sections = [];
        foreach ($modinfo->get_cms() as $cm) {
            if ($cm->deletioninprogress || !$cm->visible || $completion->is_enabled($cm) == COMPLETION_TRACKING_NONE) {
                continue;
            }
            $tracked[$cm->id] = $cm;
            $num = (int) $cm->sectionnum;
            if (!isset($sections[$num])) {
                $sections[$num] = ['number' => $num, 'name' => get_section_name($course, $cm->sectionnum), 'cmids' => []];
            }
            $sections[$num]['cmids'][] = (int) $cm->id;
        }
        ksort($sections);

        $userids = array_keys($learners);
        $result = ['course' => ['id' => (int) $course->id, 'fullname' => format_string($course->fullname)],
            'sections' => array_values(array_map(fn($s) => ['number' => $s['number'], 'name' => $s['name'],
                'total' => count($s['cmids'])], $sections)),
            'learners' => [], 'summary' => ['total' => count($userids), 'atrisk' => 0, 'complete' => 0,
                'averageprogress' => 0]];
        if (!$userids || !$tracked) {
            return $result;
        }

        [$uin, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
        [$cin, $cparams] = $DB->get_in_or_equal(array_keys($tracked), SQL_PARAMS_NAMED, 'c');
        $done = [];
        $rs = $DB->get_recordset_sql("SELECT id, userid, coursemoduleid FROM {course_modules_completion}
            WHERE userid $uin AND coursemoduleid $cin AND completionstate IN (1, 2)", $uparams + $cparams);
        foreach ($rs as $row) {
            $done[$row->userid][$row->coursemoduleid] = true;
        }
        $rs->close();

        $courseitem = \grade_item::fetch_course_item($course->id);
        $grades = [];
        $passmark = null;
        if ($courseitem) {
            $range = $courseitem->grademax - $courseitem->grademin;
            if ($range > 0) {
                $passmark = $courseitem->gradepass > 0 ? round(
                    100 * ($courseitem->gradepass - $courseitem->grademin) / $range,
                    1
                ) : null;
                $rows = $DB->get_records_sql(
                    "SELECT userid, finalgrade FROM {grade_grades}
                    WHERE itemid = :itemid AND userid $uin AND finalgrade IS NOT NULL",
                    ['itemid' => $courseitem->id] + $uparams
                );
                foreach ($rows as $row) {
                    $grades[$row->userid] = round(100 * ($row->finalgrade - $courseitem->grademin) / $range, 1);
                }
            }
        }

        $lastaccess = $DB->get_records_sql_menu("SELECT userid, timeaccess FROM {user_lastaccess}
            WHERE courseid = :courseid AND userid $uin", ['courseid' => $course->id] + $uparams);
        $openattempts = $DB->get_records_sql_menu("SELECT qa.userid, MIN(qa.timestart)
            FROM {quiz_attempts} qa JOIN {quiz} q ON q.id = qa.quiz
            WHERE q.course = :courseid AND qa.state IN ('inprogress', 'overdue') AND qa.preview = 0 AND qa.userid $uin
            GROUP BY qa.userid", ['courseid' => $course->id] + $uparams);
        $trend = [];
        $rs = $DB->get_recordset_sql("SELECT qa.id, qa.userid, qa.sumgrades, q.sumgrades AS maxsum
            FROM {quiz_attempts} qa JOIN {quiz} q ON q.id = qa.quiz
            WHERE q.course = :courseid AND qa.state = 'finished' AND qa.preview = 0 AND q.sumgrades > 0
                  AND qa.sumgrades IS NOT NULL AND qa.userid $uin
            ORDER BY qa.timefinish ASC", ['courseid' => $course->id] + $uparams);
        foreach ($rs as $row) {
            $trend[$row->userid][] = round(100 * $row->sumgrades / $row->maxsum, 1);
        }
        $rs->close();
        $attemptsleft = self::min_attempts_left($course->id, $uparams, $uin);
        $dated = self::dated($course, $modinfo, $tracked, $now);

        $sum = 0;
        foreach ($learners as $user) {
            $userdone = $done[$user->id] ?? [];
            $count = count($userdone);
            $percent = (int) round(100 * $count / count($tracked));
            $sum += $percent;
            $overdue = self::overdue($course, (int) $user->id, $dated, $userdone, $now);
            $flags = risk::flags([
                'now' => $now,
                'complete' => $count === count($tracked),
                'overdue' => $overdue,
                'grade' => $grades[$user->id] ?? null,
                'passmark' => $passmark,
                'attemptsleftmin' => $attemptsleft[$user->id] ?? null,
                'lastaccess' => (int) ($lastaccess[$user->id] ?? 0),
                'oldestopenattempt' => isset($openattempts[$user->id]) ? (int) $openattempts[$user->id] : null,
                'quiztrend' => $trend[$user->id] ?? [],
            ]);
            if ($flags) {
                $result['summary']['atrisk']++;
            }
            if ($count === count($tracked)) {
                $result['summary']['complete']++;
            }
            $heat = [];
            foreach ($sections as $section) {
                $n = count(array_filter($section['cmids'], fn($id) => !empty($userdone[$id])));
                $heat[] = count($section['cmids']) ? round($n / count($section['cmids']), 2) : 0;
            }
            $result['learners'][] = [
                'userid' => (int) $user->id,
                'fullname' => fullname($user),
                'percent' => $percent,
                'done' => $count,
                'total' => count($tracked),
                'grade' => $grades[$user->id] ?? null,
                'passmark' => $passmark,
                'lastaccess' => (int) ($lastaccess[$user->id] ?? 0),
                'sections' => $heat,
                'flags' => $flags,
                'suggestion' => self::suggestion($flags),
            ];
        }
        $result['summary']['averageprogress'] = (int) round($sum / max(1, count($learners)));
        usort($result['learners'], fn($a, $b) => [count($b['flags']), $a['percent']] <=> [count($a['flags']), $b['percent']]);
        return $result;
    }

    /**
     * Question-level difficulty across the cohort for one quiz, or every quiz in the course.
     *
     * @param \stdClass $course
     * @param int $cmid 0 for every quiz.
     * @param array|null $onlyuserids Limit to these learners (separate groups), null for everyone.
     * @return array
     */
    public static function question_difficulty(\stdClass $course, int $cmid = 0, ?array $onlyuserids = null): array {
        global $DB;
        $userwhere = '';
        $userparams = [];
        if ($onlyuserids !== null) {
            if (!$onlyuserids) {
                return [];
            }
            [$uin, $userparams] = $DB->get_in_or_equal($onlyuserids, SQL_PARAMS_NAMED, 'qdu');
            $userwhere = "AND quiza.userid $uin";
        }
        $modinfo = get_fast_modinfo($course);
        $result = [];
        foreach ($modinfo->get_instances_of('quiz') as $quizid => $cm) {
            if ($cmid && $cm->id != $cmid) {
                continue;
            }
            $rowkey = $DB->sql_concat('qa.slot', "'-'", 'qa.questionid');
            $sql = "SELECT $rowkey AS rowkey, qa.slot, qa.questionid, q.name, COUNT(1) AS attempts,
                           SUM(CASE WHEN qas.state = 'gradedwrong' THEN 1 ELSE 0 END) AS wrong,
                           SUM(CASE WHEN qas.state = 'gradedpartial' THEN 1 ELSE 0 END) AS partial,
                           AVG(qas.fraction) AS avgfraction
                      FROM {quiz_attempts} quiza
                      JOIN {question_attempts} qa ON qa.questionusageid = quiza.uniqueid
                      JOIN {question_attempt_steps} qas ON qas.questionattemptid = qa.id
                      JOIN {question} q ON q.id = qa.questionid
                     WHERE quiza.quiz = :quizid AND quiza.state = 'finished' AND quiza.preview = 0 $userwhere
                           AND qas.sequencenumber = (SELECT MAX(s2.sequencenumber) FROM {question_attempt_steps} s2
                                                      WHERE s2.questionattemptid = qa.id)
                  GROUP BY qa.slot, qa.questionid, q.name
                  ORDER BY qa.slot";
            $questions = [];
            foreach ($DB->get_records_sql($sql, ['quizid' => $quizid] + $userparams) as $row) {
                $resources = question_map::for_question((int) $course->id, (int) $row->questionid);
                $questions[] = [
                    'slot' => (int) $row->slot,
                    'questionid' => (int) $row->questionid,
                    'name' => format_string($row->name),
                    'attempts' => (int) $row->attempts,
                    'wrongpercent' => $row->attempts ? (int) round(100 * $row->wrong / $row->attempts) : 0,
                    'partialpercent' => $row->attempts ? (int) round(100 * $row->partial / $row->attempts) : 0,
                    'averagescore' => $row->avgfraction !== null ? (int) round(100 * $row->avgfraction) : null,
                    'section' => $resources[0]['label'] ?? '',
                    'sectionurl' => $resources[0]['url'] ?? '',
                ];
            }
            usort($questions, fn($a, $b) => $b['wrongpercent'] <=> $a['wrongpercent']);
            $result[] = ['cmid' => (int) $cm->id, 'name' => $cm->get_formatted_name(), 'questions' => $questions];
        }
        return $result;
    }

    /**
     * Submissions waiting to be graded, oldest first, for assignments the trainer can grade.
     *
     * @param \stdClass $course
     * @param int $userid The trainer.
     * @return array
     */
    public static function marking_queue(\stdClass $course, int $userid): array {
        global $DB;
        $modinfo = get_fast_modinfo($course, $userid);
        $visible = access::visible_userids($course, 0, $userid);
        $result = [];
        foreach ($modinfo->get_instances_of('assign') as $assignid => $cm) {
            if (!$cm->uservisible || !has_capability('mod/assign:grade', $cm->context, $userid)) {
                continue;
            }
            // Team submissions are graded per group; list them once, by team, if the trainer can see a member.
            $team = $DB->get_record('assign', ['id' => $assignid], 'teamsubmission, teamsubmissiongroupingid');
            if ($team->teamsubmission) {
                $sql = "SELECT s.id, s.groupid, s.timemodified
                          FROM {assign_submission} s
                         WHERE s.assignment = :assignid AND s.userid = 0 AND s.latest = 1 AND s.status = 'submitted'
                               AND NOT EXISTS (SELECT 1 FROM {assign_grades} g WHERE g.assignment = s.assignment
                                   AND g.attemptnumber = s.attemptnumber AND g.grade IS NOT NULL AND g.grade >= 0
                                   AND g.timemodified >= s.timemodified
                                   AND g.userid IN (SELECT gm.userid FROM {groups_members} gm WHERE gm.groupid = s.groupid))
                      ORDER BY s.timemodified ASC";
                foreach ($DB->get_records_sql($sql, ['assignid' => $assignid]) as $row) {
                    $members = $row->groupid ? array_map('intval', array_keys(groups_get_members($row->groupid, 'u.id'))) : [];
                    if ($visible !== null && !array_intersect($members, $visible)) {
                        continue;
                    }
                    $name = $row->groupid ? format_string(groups_get_group_name($row->groupid))
                        : get_string('defaultteam', 'assign');
                    $result[] = [
                        'cmid' => (int) $cm->id,
                        'activity' => $cm->get_formatted_name(),
                        'userid' => $members ? $members[0] : 0,
                        'fullname' => $name,
                        'team' => true,
                        'submitted' => (int) $row->timemodified,
                        'waitingdays' => (int) floor((time() - $row->timemodified) / DAYSECS),
                        'kind' => 'mark',
                        'url' => (new \moodle_url('/mod/assign/view.php', ['id' => $cm->id, 'action' => 'grader'] +
                            ($members ? ['userid' => $members[0]] : [])))->out(false),
                    ];
                }
                continue;
            }
            $sql = "SELECT s.id, s.userid, s.timemodified, s.attemptnumber, u.firstname, u.lastname,
                           u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename
                      FROM {assign_submission} s
                      JOIN {user} u ON u.id = s.userid
                 LEFT JOIN {assign_grades} g ON g.assignment = s.assignment AND g.userid = s.userid
                           AND g.attemptnumber = s.attemptnumber
                     WHERE s.assignment = :assignid AND s.latest = 1 AND s.status = 'submitted'
                           AND (g.id IS NULL OR g.grade IS NULL OR g.grade < 0 OR g.timemodified < s.timemodified)
                  ORDER BY s.timemodified ASC";
            foreach ($DB->get_records_sql($sql, ['assignid' => $assignid]) as $row) {
                if ($visible !== null && !in_array((int) $row->userid, $visible)) {
                    continue;
                }
                $result[] = [
                    'cmid' => (int) $cm->id,
                    'activity' => $cm->get_formatted_name(),
                    'userid' => (int) $row->userid,
                    'fullname' => fullname($row),
                    'submitted' => (int) $row->timemodified,
                    'waitingdays' => (int) floor((time() - $row->timemodified) / DAYSECS),

                    'kind' => 'mark',
                    'url' => (new \moodle_url('/mod/assign/view.php', ['id' => $cm->id, 'action' => 'grader',
                        'userid' => $row->userid]))->out(false),
                ];
            }
        }
        $result = array_merge($result, self::quiz_marking($modinfo, $userid, $visible), self::plugin_queue(
            $modinfo,
            $userid,
            $visible
        ));
        usort($result, fn($a, $b) => $a['submitted'] <=> $b['submitted']);
        return $result;
    }

    /** @var array LMS Labs work that waits for a trainer: table, instance field, waiting condition, time, capability, kind. */
    const PLUGIN_QUEUES = [
        'workplacetask' => ['workplacetask_submission', 'workplacetaskid', "status = 'submitted'", 'timemodified',
            'mod/workplacetask:grade', 'mark'],
        'practicalassessment' => ['practicalassessment_submission', 'practicalassessmentid',
            "(status = 'supervisor_verified' OR (status = 'submitted' AND NOT EXISTS (SELECT 1 FROM {practicalassessment} p
              WHERE p.id = w.practicalassessmentid AND p.requiresupervisor = 1)))", 'timemodified',
            'mod/practicalassessment:grade', 'mark'],
        'smartworkbook' => ['smartworkbook_submission', 'workbookid', "status IN ('submitted', 'ai_marked', 'ai_done')",
            'timemodified', 'mod/smartworkbook:grade', 'mark'],
        'aiscience' => ['aiscience_attempt', 'aiscienceid', "status = 'submitted'", 'timesubmitted', 'mod/aiscience:grade',
            'mark'],
        'evidencechecklist' => ['evidencechecklist_attempt', 'checklistid', "status <> 'finalised'", 'timemodified',
            'mod/evidencechecklist:assess', 'observe'],
        'verifyid' => ['verifyid_attempts', 'verifyidid', "status = 'pending'", 'timecreated', 'mod/verifyid:review', 'verify'],
    ];

    /**
     * Quiz attempts with essay (or other manually graded) questions waiting for the trainer.
     *
     * @param \course_modinfo $modinfo
     * @param int $userid The trainer.
     * @param int[]|null $visible Learners the trainer may see, null for all.
     * @return array
     */
    protected static function quiz_marking(\course_modinfo $modinfo, int $userid, ?array $visible): array {
        global $DB;
        $result = [];
        foreach ($modinfo->get_instances_of('quiz') as $quizid => $cm) {
            if (!$cm->uservisible || !has_capability('mod/quiz:grade', $cm->context, $userid)) {
                continue;
            }
            $sql = "SELECT qa.id, qa.userid, qa.timefinish, u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic,
                           u.middlename, u.alternatename
                      FROM {quiz_attempts} qa
                      JOIN {user} u ON u.id = qa.userid
                     WHERE qa.quiz = :quizid AND qa.state = 'finished' AND qa.preview = 0 AND qa.sumgrades IS NULL
                  ORDER BY qa.timefinish ASC";
            foreach ($DB->get_records_sql($sql, ['quizid' => $quizid]) as $row) {
                if ($visible !== null && !in_array((int) $row->userid, $visible)) {
                    continue;
                }
                $result[] = self::queue_item(
                    $cm,
                    $row,
                    (int) $row->timefinish,
                    'mark',
                    new \moodle_url('/mod/quiz/review.php', ['attempt' => $row->id])
                );
            }
        }
        return $result;
    }

    /**
     * LMS Labs submissions, observations and identity checks waiting for a trainer, from installed plugins only.
     *
     * @param \course_modinfo $modinfo
     * @param int $userid The trainer.
     * @param int[]|null $visible Learners the trainer may see, null for all.
     * @return array
     */
    protected static function plugin_queue(\course_modinfo $modinfo, int $userid, ?array $visible): array {
        global $DB;
        $result = [];
        foreach (self::PLUGIN_QUEUES as $modname => [$table, $field, $where, $timefield, $capability, $kind]) {
            if (!$modinfo->get_instances_of($modname) || !get_capability_info($capability)) {
                continue;
            }
            foreach ($modinfo->get_instances_of($modname) as $instanceid => $cm) {
                if (!$cm->uservisible || !has_capability($capability, $cm->context, $userid)) {
                    continue;
                }
                try {
                    $sql = "SELECT w.id, w.userid, w.$timefield AS waitingsince, u.firstname, u.lastname, u.firstnamephonetic,
                                   u.lastnamephonetic, u.middlename, u.alternatename
                              FROM {{$table}} w
                              JOIN {user} u ON u.id = w.userid
                             WHERE w.$field = :instance AND $where
                          ORDER BY w.$timefield ASC";
                    foreach ($DB->get_records_sql($sql, ['instance' => $instanceid]) as $row) {
                        if ($visible !== null && !in_array((int) $row->userid, $visible)) {
                            continue;
                        }
                        $result[] = self::queue_item($cm, $row, (int) $row->waitingsince, $kind, $cm->url);
                    }
                } catch (\Throwable $e) {
                    debugging("Completion Coach could not read the {$modname} queue: " . $e->getMessage(), DEBUG_DEVELOPER);
                }
            }
        }
        return $result;
    }

    /**
     * One marking queue row.
     *
     * @param \cm_info $cm
     * @param \stdClass $row Has userid and name fields.
     * @param int $since
     * @param string $kind mark, observe or verify
     * @param \moodle_url|null $url
     * @return array
     */
    protected static function queue_item(\cm_info $cm, \stdClass $row, int $since, string $kind, ?\moodle_url $url): array {
        return [
            'cmid' => (int) $cm->id,
            'activity' => $cm->get_formatted_name(),
            'type' => activities::type_name($cm->modname),
            'userid' => (int) $row->userid,
            'fullname' => fullname($row),
            'submitted' => $since,
            'waitingdays' => $since ? (int) floor((time() - $since) / DAYSECS) : 0,
            'kind' => $kind,
            'url' => $url ? $url->out(false) : '',
        ];
    }

    /**
     * Completion by team for managers. Teams come from a profile field (default department) or groups.
     *
     * @param int[] $courseids
     * @return array
     */
    public static function compliance(array $courseids): array {
        global $DB;
        $field = (string) get_config('local_lmslabs_coach', 'complianceteamfield') ?: 'department';
        $validity = (int) get_config('local_lmslabs_coach', 'compliancevaliditymonths');
        $now = time();
        $result = [];
        foreach ($courseids as $courseid) {
            $course = get_course($courseid);
            $context = \context_course::instance($courseid);
            $users = get_enrolled_users($context, 'moodle/course:isincompletionreports', 0, 'u.*', null, 0, 0, true);
            $teams = [];
            if (!$users) {
                $result[] = ['courseid' => (int) $courseid, 'fullname' => format_string($course->fullname),
                    'teams' => [], 'totals' => ['complete' => 0, 'inprogress' => 0, 'notstarted' => 0, 'expiring' => 0]];
                continue;
            }
            [$uin, $params] = $DB->get_in_or_equal(array_keys($users), SQL_PARAMS_NAMED);
            $completions = $DB->get_records_sql("SELECT userid, timecompleted, timestarted FROM {course_completions}
                WHERE course = :courseid AND userid $uin", ['courseid' => $courseid] + $params);
            $started = $DB->get_records_sql_menu("SELECT cmc.userid, COUNT(1) FROM {course_modules_completion} cmc
                JOIN {course_modules} cm ON cm.id = cmc.coursemoduleid
                WHERE cm.course = :courseid AND cmc.userid $uin AND cmc.completionstate > 0
                GROUP BY cmc.userid", ['courseid' => $courseid] + $params);
            $profile = self::team_values($field, array_keys($users), $courseid);
            foreach ($users as $user) {
                $team = $profile[$user->id] ?? get_string('noteam', 'local_lmslabs_coach');
                $teams[$team] = $teams[$team] ?? ['team' => $team, 'complete' => 0, 'inprogress' => 0, 'notstarted' => 0,
                    'expiring' => 0, 'expired' => 0];
                $comp = $completions[$user->id] ?? null;
                if ($comp && $comp->timecompleted) {
                    if ($validity) {
                        $expires = strtotime("+{$validity} months", (int) $comp->timecompleted);
                        if ($expires < $now) {
                            $teams[$team]['expired']++;
                            $teams[$team]['notstarted']++;
                            continue;
                        }
                        if ($expires < $now + 30 * DAYSECS) {
                            $teams[$team]['expiring']++;
                        }
                    }
                    $teams[$team]['complete']++;
                } else if (!empty($started[$user->id])) {
                    $teams[$team]['inprogress']++;
                } else {
                    $teams[$team]['notstarted']++;
                }
            }
            ksort($teams);
            $totals = ['complete' => 0, 'inprogress' => 0, 'notstarted' => 0, 'expiring' => 0];
            foreach ($teams as $t) {
                foreach ($totals as $k => $v) {
                    $totals[$k] += $t[$k];
                }
            }
            $result[] = ['courseid' => (int) $courseid, 'fullname' => format_string($course->fullname),
                'teams' => array_values($teams), 'totals' => $totals];
        }
        return $result;
    }

    /**
     * A suggested action for the trainer, from the strongest flag.
     *
     * @param array $flags
     * @return string
     */
    public static function suggestion(array $flags): string {
        if (!$flags) {
            return '';
        }
        return get_string('suggest_' . $flags[0]['code'], 'local_lmslabs_coach');
    }

    /**
     * Fewest attempts left on any graded quiz the learner has not passed.
     *
     * @param int $courseid
     * @param array $uparams
     * @param string $uin
     * @return array userid => int
     */
    protected static function min_attempts_left(int $courseid, array $uparams, string $uin): array {
        global $DB;
        $rows = $DB->get_records_sql("SELECT " . $DB->sql_concat('qa.userid', "'-'", 'q.id') . " AS k, qa.userid,
                   q.attempts, COUNT(1) AS used
              FROM {quiz_attempts} qa JOIN {quiz} q ON q.id = qa.quiz
             WHERE q.course = :courseid AND q.attempts > 0 AND qa.preview = 0 AND qa.userid $uin
          GROUP BY qa.userid, q.id, q.attempts", ['courseid' => $courseid] + $uparams);
        $result = [];
        foreach ($rows as $row) {
            $left = max(0, $row->attempts - $row->used);
            $result[$row->userid] = isset($result[$row->userid]) ? min($result[$row->userid], $left) : $left;
        }
        return $result;
    }

    /**
     * Activities past this learner's own deadline and not yet done. Dates are the learner's (overrides, extensions,
     * assigned tasks), and work that is submitted and waiting for a trainer is not overdue.
     *
     * @param \stdClass $course
     * @param int $userid
     * @param \cm_info[] $tracked
     * @param array $done cmid => true for completed activities
     * @param int $now
     * @return int
     */
    protected static function overdue(\stdClass $course, int $userid, array $tracked, array $done, int $now): int {
        $open = array_diff_key($tracked, $done);
        if (!$open) {
            return 0;
        }
        $modinfo = get_fast_modinfo($course, $userid);
        $reader = new activities($course, $userid, $modinfo, $now);
        $count = 0;
        foreach ($open as $cmid => $cm) {
            try {
                $usercm = $modinfo->get_cm($cmid);
                $date = $reader->deadline($usercm);
                if (!$date || $date >= $now) {
                    continue;
                }
                if (!activities::deadline_met($reader->get($usercm))) {
                    $count++;
                }
            } catch (\Throwable $e) {
                debugging("Completion Coach could not check the deadline of cm {$cmid}: " . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        return $count;
    }

    /**
     * The tracked activities that can have a deadline that has passed for at least one learner. Only these are checked
     * learner by learner, so a big course with few dated activities stays fast. Quiz, assignment and lesson dates can
     * differ per learner (overrides, extensions), so those count whenever any override exists.
     *
     * @param \stdClass $course
     * @param \course_modinfo $modinfo
     * @param \cm_info[] $tracked
     * @param int $now
     * @return \cm_info[] cmid => cm
     */
    protected static function dated(\stdClass $course, \course_modinfo $modinfo, array $tracked, int $now): array {
        global $DB, $USER;
        $reader = new activities($course, (int) $USER->id, $modinfo, $now);
        $overrides = ['quiz' => ['quiz_overrides', 'quiz'], 'assign' => ['assign_overrides', 'assignid'],
            'lesson' => ['lesson_overrides', 'lessonid']];
        $result = [];
        foreach ($tracked as $cmid => $cm) {
            if (in_array($cm->modname, activities::OWN_DATES, true) || !empty($cm->completionexpected)) {
                $result[$cmid] = $cm;
                continue;
            }
            if (isset($overrides[$cm->modname])) {
                [$table, $field] = $overrides[$cm->modname];
                if ($DB->record_exists($table, [$field => $cm->instance])) {
                    $result[$cmid] = $cm;
                    continue;
                }
            }
            try {
                $date = $reader->deadline($cm);
            } catch (\Throwable $e) {
                // Unknown: check it per learner, as before.
                $result[$cmid] = $cm;
                continue;
            }
            if ($date && $date < $now) {
                $result[$cmid] = $cm;
            }
        }
        return $result;
    }

    /**
     * Team name per user from a standard user field, a custom profile field, or course groups.
     *
     * @param string $field
     * @param int[] $userids
     * @param int $courseid
     * @return array
     */
    protected static function team_values(string $field, array $userids, int $courseid): array {
        global $DB;
        [$uin, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        if ($field === 'group') {
            $rows = $DB->get_records_sql(
                "SELECT gm.userid, MIN(g.name) AS name FROM {groups_members} gm
                JOIN {groups} g ON g.id = gm.groupid WHERE g.courseid = :courseid AND gm.userid $uin GROUP BY gm.userid",
                ['courseid' => $courseid] + $params
            );
            return array_map(fn($r) => $r->name, $rows);
        }
        if (in_array($field, ['department', 'institution', 'city', 'country'], true)) {
            return array_filter($DB->get_records_select_menu('user', "id $uin", $params, '', "id, $field"));
        }
        $fieldid = $DB->get_field('user_info_field', 'id', ['shortname' => $field]);
        if (!$fieldid) {
            return [];
        }
        return array_filter($DB->get_records_select_menu(
            'user_info_data',
            "fieldid = :fieldid AND userid $uin",
            ['fieldid' => $fieldid] + $params,
            '',
            'userid, data'
        ));
    }
}
