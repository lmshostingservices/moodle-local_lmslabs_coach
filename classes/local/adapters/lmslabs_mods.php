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

namespace local_lmslabs_coach\local\adapters;

/**
 * Adapters for LMS Labs activity plugins. Method names are module names; see base for the shape they return.
 *
 * Each one reads the plugin's own tables the same way the plugin's completion rules and learner screens do, so the
 * coach says what the learner would see on the activity page. A plugin that is not installed is never called.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class lmslabs_mods extends base {
    /**
     * Learning Activities: activities finished in the current attempt.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function aiactivities(\cm_info $cm, int $userid): array {
        $rows = self::attempt_rows('aiactivities_attempts', 'aiactivitiesid', (int) $cm->instance, $userid, 'status', [1]);
        if (!$rows['used']) {
            return [];
        }
        $result = self::from_attempts($rows, 0);
        unset($result['attempts']);
        $last = $rows['last'];
        if ((int) $last->totalcount > 0) {
            $result['progress'] = ['done' => (int) $last->completedcount, 'total' => (int) $last->totalcount,
                'unit' => 'activities'];
        }
        return $result;
    }

    /**
     * Anatomy: graded test attempts.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function aianatomy(\cm_info $cm, int $userid): array {
        $instance = self::instance($cm, 'id, allowtest, maxattempts');
        $extra = !empty($instance->allowtest) ? ['mode' => 'test'] : [];
        $rows = self::attempt_rows(
            'aianatomy_attempt',
            'aianatomyid',
            (int) $cm->instance,
            $userid,
            'state',
            ['finished'],
            [],
            $extra,
            'timestart'
        );
        return $rows['used'] ? self::from_attempts($rows, (int) $instance->maxattempts) : [];
    }

    /**
     * Branched scenario: attempts at the scenario (abandoned ones do not count).
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function aibranchedscenario(\cm_info $cm, int $userid): array {
        global $DB;
        $instance = self::instance($cm, 'id, maxattempts');
        $rows = $DB->get_records('aibranchedscenario_attempts', ['scenarioid' => $cm->instance, 'userid' => $userid], 'id ASC');
        $summary = ['used' => 0, 'finished' => 0, 'open' => false, 'lastactive' => 0, 'last' => null];
        foreach ($rows as $row) {
            if ($row->status === 'abandoned') {
                continue;
            }
            $summary['used']++;
            $summary['last'] = $row;
            $summary['lastactive'] = max($summary['lastactive'], (int) $row->timemodified);
            if ($row->status !== 'finished') {
                $summary['open'] = true;
            }
        }
        return $summary['used'] ? self::from_attempts($summary, (int) $instance->maxattempts) : [];
    }

    /**
     * Interactive video: attempts and how far through the video the learner got.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function aiinteractivevideo(\cm_info $cm, int $userid): array {
        $instance = self::instance($cm, 'id, allowtest, maxattempts, videoduration');
        $extra = !empty($instance->allowtest) ? ['mode' => 'test'] : [];
        $rows = self::attempt_rows(
            'aiinteractivevideo_attempt',
            'aiinteractivevideoid',
            (int) $cm->instance,
            $userid,
            'state',
            ['finished'],
            [],
            $extra
        );
        if (!$rows['used']) {
            return [];
        }
        $result = self::from_attempts($rows, (int) $instance->maxattempts);
        $duration = (int) $instance->videoduration;
        if ($rows['openrecord'] && $duration > 0) {
            $result['progress'] = ['done' => (int) floor(min($duration, (int) $rows['openrecord']->maxwatched) / MINSECS),
                'total' => (int) ceil($duration / MINSECS), 'unit' => 'minuteswatched'];
        }
        return $result;
    }

    /**
     * Knowledge check: attempts (plus any extra attempts granted to this learner) and the question reached.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function aiknowledgecheck(\cm_info $cm, int $userid): array {
        return self::question_attempts($cm, $userid, 'aiknowledgecheck');
    }

    /**
     * Video quiz: same model as the knowledge check.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function aivideoactivity(\cm_info $cm, int $userid): array {
        return self::question_attempts($cm, $userid, 'aivideoactivity');
    }

    /**
     * Language teacher: graded attempts (tests when tests are on), and phrases mastered.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function ailanguageteacher(\cm_info $cm, int $userid): array {
        global $DB;
        $instance = self::instance($cm, 'id, allowtest, maxattempts');
        $rows = self::attempt_rows(
            'ailanguageteacher_attempt',
            'ailanguageteacherid',
            (int) $cm->instance,
            $userid,
            'state',
            ['finished'],
            [],
            ['kind' => !empty($instance->allowtest) ? 'test' : 'practice'],
            'timestart'
        );
        $result = $rows['used'] ? self::from_attempts($rows, (int) $instance->maxattempts) : [];
        $states = $DB->get_records_menu('ailanguageteacher_progress', ['ailanguageteacherid' => $cm->instance,
            'userid' => $userid], '', 'id, state');
        if ($states) {
            $result['started'] = true;
            $result['progress'] = ['done' => count(array_filter($states, fn($s) => $s === 'mastered')),
                'total' => count($states), 'unit' => 'phrases'];
        }
        return $result;
    }

    /**
     * AI Quiz: attempts, and open and close dates with this learner's override (user first, then the most generous
     * group override), the same order the quiz module uses.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function aiquiz(\cm_info $cm, int $userid): array {
        global $DB;
        $quiz = self::instance($cm, 'id, timeopen, timeclose, attempts');
        $open = (int) $quiz->timeopen;
        $close = (int) $quiz->timeclose;
        $allowed = (int) $quiz->attempts;
        $override = $DB->get_record('aiquiz_overrides', ['aiquizid' => $quiz->id, 'userid' => $userid], '*', IGNORE_MULTIPLE);
        if (!$override) {
            $groupids = array_keys(groups_get_all_groups($cm->course, $userid, $cm->groupingid ?? 0, 'g.id'));
            if ($groupids) {
                [$in, $params] = $DB->get_in_or_equal($groupids);
                $groups = $DB->get_records_select(
                    'aiquiz_overrides',
                    "aiquizid = ? AND groupid $in",
                    array_merge([$quiz->id], $params)
                );
                if ($groups) {
                    $closes = array_map(fn($o) => $o->timeclose, array_filter($groups, fn($o) => $o->timeclose !== null));
                    $override = (object) [
                        'timeclose' => $closes ? (in_array(0, array_map('intval', $closes), true) ? 0 : max($closes)) : null,
                        'timeopen' => null, 'attempts' => null,
                    ];
                }
            }
        }
        if ($override) {
            $close = $override->timeclose !== null ? (int) $override->timeclose : $close;
            $open = isset($override->timeopen) && $override->timeopen !== null ? (int) $override->timeopen : $open;
            $allowed = isset($override->attempts) && $override->attempts !== null ? (int) $override->attempts : $allowed;
        }
        $rows = self::attempt_rows('aiquiz_attempts', 'aiquizid', (int) $cm->instance, $userid, 'state', ['finished']);
        $result = $rows['used'] ? self::from_attempts($rows, $allowed) : ['attempts' => ['used' => 0, 'allowed' => $allowed,
            'open' => false]];
        $result['dates'] = array_merge(self::date('opens', $open), self::date('closes', $close));
        return $result;
    }

    /**
     * Safety hazards: attempts (tests when test mode is on).
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function aisafetyhazards(\cm_info $cm, int $userid): array {
        $instance = self::instance($cm, 'id, testmode, maxattempts');
        $extra = !empty($instance->testmode) ? ['playmode' => 'test'] : [];
        $rows = self::attempt_rows(
            'aisafetyhazards_attempt',
            'aisafetyhazardsid',
            (int) $cm->instance,
            $userid,
            'state',
            ['finished'],
            [],
            $extra
        );
        return $rows['used'] ? self::from_attempts($rows, (int) $instance->maxattempts) : [];
    }

    /**
     * Soft skills: attempts (tests when test mode is on).
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function aisoftskills(\cm_info $cm, int $userid): array {
        $instance = self::instance($cm, 'id, testmode, maxattempts');
        $extra = !empty($instance->testmode) ? ['playmode' => 'test'] : [];
        $rows = self::attempt_rows(
            'aisoftskills_attempt',
            'aisoftskillsid',
            (int) $cm->instance,
            $userid,
            'state',
            ['finished'],
            [],
            $extra
        );
        return $rows['used'] ? self::from_attempts($rows, (int) $instance->maxattempts) : [];
    }

    /**
     * Science experiment: the stage reached, a report waiting for marking, and released feedback.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function aiscience(\cm_info $cm, int $userid): array {
        global $DB;
        $attempts = $DB->get_records(
            'aiscience_attempt',
            ['aiscienceid' => $cm->instance, 'userid' => $userid],
            'timemodified DESC, id DESC',
            '*',
            0,
            1
        );
        $attempt = reset($attempts);
        if (!$attempt) {
            return [];
        }
        $result = ['started' => true, 'lastactive' => (int) $attempt->timemodified];
        if ($attempt->status === 'inprogress') {
            $result['action'] = 'finish';
            if ((string) $attempt->stagename !== '') {
                $result['facts'] = [['label' => 'stage', 'value' => format_string($attempt->stagename)]];
            }
        } else if ($attempt->status === 'submitted') {
            $result['waiting'] = 'marking';
        } else if ($attempt->status === 'graded') {
            $result['feedback'] = self::text($attempt->feedback);
        }
        return $result;
    }

    /**
     * Speaking and writing tasks: tasks marked against tasks set, answers waiting for marking, and each task's due
     * date for this learner (their own assignment date first, then the task's date).
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function aispeakwrite(\cm_info $cm, int $userid): array {
        global $DB;
        $instance = self::instance($cm);
        if (class_exists('\mod_aispeakwrite\local\manager') && method_exists('\mod_aispeakwrite\local\manager', 'tasks_for_user')) {
            $tasks = \mod_aispeakwrite\local\manager::tasks_for_user($instance, $cm, $userid);
        } else {
            $tasks = $DB->get_records('aispeakwrite_task', ['aispeakwriteid' => $cm->instance, 'visible' => 1]);
            foreach ($tasks as $task) {
                $task->due = (int) ($DB->get_field('aispeakwrite_taskuser', 'duedate', ['taskid' => $task->id,
                    'userid' => $userid]) ?: $task->duedate);
            }
        }
        $subs = $DB->get_records(
            'aispeakwrite_sub',
            ['aispeakwriteid' => $cm->instance, 'userid' => $userid],
            'id ASC',
            'id, taskid, status, timemodified'
        );
        $marked = [];
        $pending = [];
        $last = 0;
        foreach ($subs as $sub) {
            $last = max($last, (int) $sub->timemodified);
            if ($sub->status === 'marked') {
                $marked[(int) $sub->taskid] = true;
            } else if ($sub->status === 'pending') {
                $pending[(int) $sub->taskid] = true;
            }
        }
        $result = ['started' => (bool) $subs, 'lastactive' => $last];
        if ($tasks) {
            $result['progress'] = ['done' => count(array_intersect_key($marked, $tasks)), 'total' => count($tasks),
                'unit' => 'tasks'];
        }
        if ($pending) {
            // Answers are marked automatically; pending means the marking has not come back yet.
            $result['waiting'] = 'automark';
        }
        // The earliest due date of a task not yet answered.
        $next = 0;
        foreach ($tasks as $id => $task) {
            if (!isset($marked[(int) $id]) && !isset($pending[(int) $id]) && !empty($task->due)) {
                $next = $next ? min($next, (int) $task->due) : (int) $task->due;
            }
        }
        $result['dates'] = array_merge(self::date('due', $next), self::date('exam', $instance->examdate ?? 0));
        return $result;
    }

    /**
     * Training simulation: the step reached.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function aitrainingsim(\cm_info $cm, int $userid): array {
        $instance = self::instance($cm, 'id, numsteps');
        $rows = self::attempt_rows(
            'aitrainingsim_attempts',
            'aitrainingsimid',
            (int) $cm->instance,
            $userid,
            'state',
            ['complete'],
            [],
            [],
            'timecreated'
        );
        if (!$rows['used']) {
            return [];
        }
        $result = self::from_attempts($rows, 0);
        unset($result['attempts']);
        if ($rows['openrecord'] && (int) $instance->numsteps > 0) {
            $result['progress'] = ['done' => (int) $rows['openrecord']->currentstep, 'total' => (int) $instance->numsteps,
                'unit' => 'steps'];
        }
        return $result;
    }

    /**
     * Video conference: when it starts, and whether the learner has joined.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function aivideoconf(\cm_info $cm, int $userid): array {
        global $DB;
        $instance = self::instance($cm, 'id, scheduledtime');
        $joined = $DB->record_exists('aivideoconf_attendance', ['aivideoconfid' => $cm->instance, 'userid' => $userid]);
        return ['started' => $joined, 'dates' => self::date('starts', $instance->scheduledtime)];
    }

    /**
     * Virtual classroom: when it opens and minutes attended against the minutes completion asks for.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function aivirtualclassroom(\cm_info $cm, int $userid): array {
        global $DB;
        $instance = self::instance($cm, 'id, timeopen, completionattendance');
        $seconds = (int) $DB->get_field_sql('SELECT SUM(seconds) FROM {aivirtualclassroom_att}
            WHERE aivirtualclassroomid = ? AND userid = ?', [$cm->instance, $userid]);
        $result = ['started' => $seconds > 0, 'dates' => self::date('starts', $instance->timeopen)];
        if ((int) $instance->completionattendance > 0) {
            $result['progress'] = ['done' => min((int) $instance->completionattendance, (int) floor($seconds / MINSECS)),
                'total' => (int) $instance->completionattendance, 'unit' => 'minutesattended'];
        }
        return $result;
    }

    /**
     * Certificate: issued or not, and when it expires.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function certificatepro(\cm_info $cm, int $userid): array {
        global $DB;
        $issues = $DB->get_records('certificatepro_issues', ['certificateproid' => $cm->instance, 'userid' => $userid,
            'revoked' => 0], 'timecreated DESC', 'id, expires, timecreated', 0, 1);
        $issue = reset($issues);
        if (!$issue) {
            return [];
        }
        return ['started' => true, 'result' => 'issued', 'dates' => self::date('expires', $issue->expires)];
    }

    /**
     * Interactive content: sections viewed against the sections in the package.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function contentcreator(\cm_info $cm, int $userid): array {
        global $DB;
        $viewed = $DB->count_records('contentcreator_evidence', ['cmid' => $cm->id, 'userid' => $userid, 'viewed' => 1]);
        $total = 0;
        if (class_exists('\mod_contentcreator\evidence') && method_exists('\mod_contentcreator\evidence', 'section_ids')) {
            $total = count(\mod_contentcreator\evidence::section_ids(\mod_contentcreator\evidence::manifest($cm)));
        }
        $progress = $DB->record_exists('contentcreator_progress', ['cmid' => $cm->id, 'userid' => $userid]);
        if (!$viewed && !$progress) {
            return [];
        }
        $result = ['started' => true];
        if ($total) {
            $result['progress'] = ['done' => min($viewed, $total), 'total' => $total, 'unit' => 'sections'];
        }
        return $result;
    }

    /**
     * Course information: acknowledged or not.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function courseinfo(\cm_info $cm, int $userid): array {
        global $DB;
        $ack = $DB->get_field(
            'courseinfo_ack',
            'timeacknowledged',
            ['courseinfoid' => $cm->instance, 'userid' => $userid],
            IGNORE_MULTIPLE
        );
        return $ack ? ['started' => true, 'result' => 'acknowledged', 'lastactive' => (int) $ack] : [];
    }

    /**
     * Observation checklist: the assessor's observation and decision.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function evidencechecklist(\cm_info $cm, int $userid): array {
        global $DB;
        $attempts = $DB->get_records(
            'evidencechecklist_attempt',
            ['checklistid' => $cm->instance, 'userid' => $userid],
            'attemptno DESC, id DESC',
            'id, status, decision, timemodified',
            0,
            1
        );
        $attempt = reset($attempts);
        if (!$attempt) {
            return ['waiting' => 'assessor'];
        }
        $result = ['started' => true, 'lastactive' => (int) $attempt->timemodified];
        if ($attempt->status !== 'finalised') {
            $result['waiting'] = 'assessor';
        } else if ($attempt->decision === 'competent') {
            $result['result'] = 'competent';
        } else {
            $result['result'] = 'notyetcompetent';
            $result['action'] = 'talk';
        }
        return $result;
    }

    /**
     * Label the diagram: graded test attempts.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function labeldiagram(\cm_info $cm, int $userid): array {
        $instance = self::instance($cm, 'id, allowtest, maxattempts');
        $extra = !empty($instance->allowtest) ? ['mode' => 'test'] : [];
        $rows = self::attempt_rows(
            'labeldiagram_attempt',
            'labeldiagramid',
            (int) $cm->instance,
            $userid,
            'state',
            ['finished'],
            [],
            $extra,
            'timestart'
        );
        return $rows['used'] ? self::from_attempts($rows, (int) $instance->maxattempts) : [];
    }

    /**
     * Practical assessment: draft, waiting for the supervisor or the trainer, or graded.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function practicalassessment(\cm_info $cm, int $userid): array {
        global $DB;
        $instance = self::instance($cm, 'id, requiresupervisor');
        $sub = $DB->get_record(
            'practicalassessment_submission',
            ['practicalassessmentid' => $cm->instance, 'userid' => $userid],
            '*',
            IGNORE_MULTIPLE
        );
        if (!$sub) {
            return ['action' => 'submit'];
        }
        $result = ['started' => true, 'lastactive' => (int) $sub->timemodified];
        switch ($sub->status) {
            case 'draft':
                $result['action'] = 'submit';
                break;
            case 'submitted':
                $result['waiting'] = !empty($instance->requiresupervisor) ? 'supervisor' : 'marking';
                break;
            case 'supervisor_verified':
                $result['waiting'] = 'marking';
                break;
            case 'graded':
                $result['feedback'] = self::text($sub->feedback);
                break;
        }
        return $result;
    }

    /**
     * Product explainer: attempts and the best score against the score completion asks for.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function productexplainer(\cm_info $cm, int $userid): array {
        global $DB;
        $instance = self::instance($cm, 'id, completionquiz, completionquizpercent');
        $rows = $DB->get_records(
            'productexplainer_attempts',
            ['productexplainerid' => $cm->instance, 'userid' => $userid],
            'id ASC',
            'id, score, timecreated'
        );
        if (!$rows) {
            return [];
        }
        $best = max(array_map(fn($r) => (int) $r->score, $rows));
        $result = ['started' => true, 'lastactive' => (int) max(array_column($rows, 'timecreated')),
            'attempts' => ['used' => count($rows), 'allowed' => 0, 'open' => false]];
        if (!empty($instance->completionquiz) && $best < (int) $instance->completionquizpercent) {
            // The explainer's own quiz score is shown to the learner on the activity's results screen.
            $result['action'] = 'retry';
            $result['failed'] = true;
            $result['facts'] = [['label' => 'bestscore', 'value' => $best . '%'],
                ['label' => 'scoreneeded', 'value' => (int) $instance->completionquizpercent . '%']];
        }
        return $result;
    }

    /**
     * Slides: slides viewed against enabled slides.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function slides(\cm_info $cm, int $userid): array {
        global $DB;
        $row = $DB->get_record('slides_completion', ['slidesid' => $cm->instance, 'userid' => $userid], '*', IGNORE_MULTIPLE);
        $total = $DB->count_records('slides_slide', ['slidesid' => $cm->instance, 'status' => 1]);
        if (!$row) {
            return [];
        }
        $total = $total ?: (int) $row->slidecount;
        return ['started' => true, 'lastactive' => (int) $row->timecreated,
            'progress' => ['done' => min((int) $row->slideviewed, $total), 'total' => $total, 'unit' => 'slides']];
    }

    /**
     * Slideshow: slides viewed.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function slideshow(\cm_info $cm, int $userid): array {
        global $DB;
        $row = $DB->get_record(
            'slideshow_completion',
            ['instanceid' => $cm->instance, 'userid' => $userid],
            '*',
            IGNORE_MULTIPLE
        );
        if (!$row || (int) $row->slidecount <= 0) {
            return $row ? ['started' => true] : [];
        }
        return ['started' => true, 'lastactive' => (int) $row->timemodified,
            'progress' => ['done' => min((int) $row->viewed, (int) $row->slidecount), 'total' => (int) $row->slidecount,
                'unit' => 'slides']];
    }

    /**
     * Smart workbook: draft, re-answer requests, and marking.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function smartworkbook(\cm_info $cm, int $userid): array {
        global $DB;
        $sub = $DB->get_record(
            'smartworkbook_submission',
            ['workbookid' => $cm->instance, 'userid' => $userid],
            '*',
            IGNORE_MULTIPLE
        );
        if (!$sub) {
            $answered = $DB->record_exists('smartworkbook_response', ['workbookid' => $cm->instance, 'userid' => $userid]);
            return $answered ? ['started' => true, 'action' => 'submit'] : [];
        }
        $result = ['started' => true, 'lastactive' => (int) $sub->timemodified];
        switch ($sub->status) {
            case 'draft':
                $result['action'] = 'submit';
                break;
            case 'reanswer':
                $result['action'] = 'resubmit';
                $result['feedback'] = self::text($sub->teacher_feedback);
                break;
            case 'submitted':
            case 'ai_marked':
            case 'ai_done':
                $result['waiting'] = 'marking';
                break;
            case 'grades_released':
                $result['feedback'] = self::text($sub->teacher_feedback);
                break;
        }
        return $result;
    }

    /**
     * Identity check: waiting for review, verified, or rejected.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function verifyid(\cm_info $cm, int $userid): array {
        global $DB;
        $attempts = $DB->get_records(
            'verifyid_attempts',
            ['verifyidid' => $cm->instance, 'userid' => $userid],
            'timecreated DESC, id DESC',
            'id, status, timecreated',
            0,
            1
        );
        $attempt = reset($attempts);
        if (!$attempt) {
            return [];
        }
        $result = ['started' => true, 'lastactive' => (int) $attempt->timecreated];
        if ($attempt->status === 'pending') {
            $result['waiting'] = 'verification';
        } else if ($attempt->status === 'verified') {
            $result['result'] = 'verified';
        } else if ($attempt->status === 'rejected') {
            $result['result'] = 'rejected';
            $result['action'] = 'retry';
        }
        return $result;
    }

    /**
     * Illustrated lesson: pages listened to against pages in the lesson.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function visuallearning(\cm_info $cm, int $userid): array {
        global $DB;
        $total = $DB->count_records('visuallearning_pages', ['visuallearningid' => $cm->instance]);
        $listened = $DB->count_records('visuallearning_progress', ['visuallearningid' => $cm->instance, 'userid' => $userid,
            'listened' => 1]);
        $viewed = $DB->get_field_sql('SELECT MAX(timelistened) FROM {visuallearning_progress}
            WHERE visuallearningid = ? AND userid = ?', [$cm->instance, $userid]);
        if (!$total || ($listened === 0 && !$viewed)) {
            return [];
        }
        return ['started' => true, 'lastactive' => (int) $viewed,
            'progress' => ['done' => min($listened, $total), 'total' => $total, 'unit' => 'pages']];
    }

    /**
     * Vocabulary: topics passed against topics in the activity.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function vocabmastery(\cm_info $cm, int $userid): array {
        global $DB;
        $total = $DB->count_records('vocabmastery_topic', ['vocabmasteryid' => $cm->instance]);
        $states = $DB->get_records(
            'vocabmastery_topicstate',
            ['vocabmasteryid' => $cm->instance, 'userid' => $userid],
            '',
            'id, passed, timemodified'
        );
        if (!$states || !$total) {
            return [];
        }
        return ['started' => true, 'lastactive' => (int) max(array_column($states, 'timemodified')),
            'progress' => ['done' => count(array_filter($states, fn($s) => !empty($s->passed))), 'total' => $total,
                'unit' => 'topics']];
    }

    /**
     * Workplace task: submitted and waiting, satisfactory, or not yet satisfactory with the supervisor's comment.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function workplacetask(\cm_info $cm, int $userid): array {
        global $DB;
        $subs = $DB->get_records(
            'workplacetask_submission',
            ['workplacetaskid' => $cm->instance, 'userid' => $userid],
            'timemodified DESC, id DESC',
            '*',
            0,
            1
        );
        $sub = reset($subs);
        if (!$sub || $sub->status === 'notsubmitted') {
            return ['action' => 'submit'];
        }
        $result = ['started' => true, 'lastactive' => (int) $sub->timemodified];
        if ($sub->status === 'submitted') {
            $result['waiting'] = 'marking';
        } else if ($sub->status === 'satisfactory') {
            $result['result'] = 'satisfactory';
            $result['feedback'] = self::text($sub->manager_comment);
        } else if ($sub->status === 'notyetsatisfactory') {
            $result['result'] = 'notyetsatisfactory';
            $result['action'] = 'resubmit';
            $result['feedback'] = self::text($sub->manager_comment);
        }
        return $result;
    }

    /**
     * Knowledge check and video quiz attempts: status 1 is finished, extra attempts come from overrides.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @param string $modname
     * @return array
     */
    protected static function question_attempts(\cm_info $cm, int $userid, string $modname): array {
        global $DB;
        $instance = self::instance($cm, 'id, maxattempts');
        $rows = self::attempt_rows("{$modname}_attempts", "{$modname}id", (int) $cm->instance, $userid, 'status', [1]);
        $allowed = (int) $instance->maxattempts;
        if ($allowed > 0) {
            $allowed += (int) $DB->get_field("{$modname}_overrides", 'extraattempts', ["{$modname}id" => $cm->instance,
                'userid' => $userid], IGNORE_MULTIPLE);
        }
        if (!$rows['used']) {
            return [];
        }
        $result = self::from_attempts($rows, $allowed);
        if ($rows['openrecord'] && (int) $rows['openrecord']->totalcount > 0) {
            $result['progress'] = ['done' => (int) $rows['openrecord']->currentquestion,
                'total' => (int) $rows['openrecord']->totalcount, 'unit' => 'questions'];
        }
        return $result;
    }
}
