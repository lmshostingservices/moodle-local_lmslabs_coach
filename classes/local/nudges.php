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
 * Nudge triggers and delivery. The rules are fixed and visible; Claude only drafts the wording.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class nudges {
    /** @var string[] Trigger codes. */
    const TRIGGERS = ['duesoon', 'unfinishedattempt', 'inactive', 'belowpass', 'completed', 'weekly', 'checkin'];

    /**
     * Learners who match a nudge trigger right now, one page at a time.
     *
     * Built per coach-enabled course, for active enrolments only, with each learner's own view of the course: hidden or
     * restricted activities are skipped, and due dates include user and group overrides and extensions. Triggers:
     * duesoon (next 48 hours, not done), unfinishedattempt (left open over a day), inactive (no visit for 7 days),
     * belowpass (course grade under the pass mark), completed (finished in the last day), weekly (Mondays, for
     * learners who asked for a weekly summary) and checkin (a check-in the learner booked at wrap-up). Whether each one
     * is actually sent is decided by send().
     *
     * @param int|null $now
     * @param int $limit Page size
     * @param int $offset Where this page starts
     * @return array candidates, total, next (offset of the next page or 0)
     */
    public static function page(?int $now = null, int $limit = 500, int $offset = 0): array {
        // The worker asks page by page. Work the list out once, on the first page, and serve the later pages from it,
        // so a big site isn't recomputed for every page.
        $cache = \cache::make_from_params(\cache_store::MODE_APPLICATION, 'local_lmslabs_coach', 'nudgecandidates');
        $cached = $now === null && $offset > 0 ? $cache->get('all') : false;
        if ($cached && $cached['time'] > time() - 15 * MINSECS) {
            $all = $cached['list'];
        } else {
            $all = self::candidates($now);
            if ($now === null) {
                $cache->set('all', ['time' => time(), 'list' => $all]);
            }
        }
        $limit = max(1, min(1000, $limit));
        return ['candidates' => array_slice($all, $offset, $limit), 'total' => count($all),
            'next' => $offset + $limit < count($all) ? $offset + $limit : 0];
    }

    /**
     * Every candidate, in a stable order (course, trigger, learner).
     *
     * @param int|null $now
     * @return array
     */
    public static function candidates(?int $now = null): array {
        global $DB, $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $now = $now ?? time();
        $result = [];
        $courses = $DB->get_records_select(
            'course',
            'id <> ? AND visible = 1 AND (enddate = 0 OR enddate > ?)',
            [SITEID, $now],
            'id',
            'id, fullname, enddate'
        );
        foreach ($courses as $course) {
            if (!self::course_enabled((int) $course->id)) {
                continue;
            }
            $context = \context_course::instance($course->id);
            $learners = get_enrolled_users($context, 'moodle/course:isincompletionreports', 0, 'u.id', null, 0, 0, true);
            if (!$learners) {
                continue;
            }
            $ids = array_map('intval', array_keys($learners));
            [$uin, $uparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
            $modinfo = get_fast_modinfo($course);
            $dated = array_filter($modinfo->get_cms(), fn($cm) => in_array($cm->modname, ['quiz', 'assign'], true)
                && $cm->visible && !$cm->deletioninprogress && self::may_be_due_soon($cm, $now));
            $completed = $DB->get_records_select_menu(
                'course_completions',
                "course = :course AND timecompleted IS NOT NULL AND userid $uin",
                ['course' => $course->id] + $uparams,
                '',
                'userid, timecompleted'
            );
            $weekly = date('N', $now) == 1 ? $DB->get_fieldset_select(
                'local_lmslabs_coach_prefs',
                'userid',
                "weekly = 1 AND enabled = 1 AND userid $uin",
                $uparams
            ) : [];
            $courseitem = \grade_item::fetch_course_item($course->id);
            $pass = $courseitem && $courseitem->gradepass > 0 && $courseitem->grademax > $courseitem->grademin
                ? ($courseitem->gradepass - $courseitem->grademin) / ($courseitem->grademax - $courseitem->grademin) : 0;
            $grades = $pass ? $DB->get_records_select_menu(
                'grade_grades',
                "itemid = :itemid AND finalgrade IS NOT NULL AND hidden = 0 AND userid $uin",
                ['itemid' => $courseitem->id] + $uparams,
                '',
                'userid, finalgrade'
            ) : [];
            $lastaccess = $DB->get_records_select_menu(
                'user_lastaccess',
                "courseid = :course AND userid $uin",
                ['course' => $course->id] + $uparams,
                '',
                'userid, timeaccess'
            );
            $open = $DB->get_records_sql(
                "SELECT qa.id, qa.userid, qa.quiz, qa.timemodified
                    FROM {quiz_attempts} qa JOIN {quiz} q ON q.id = qa.quiz
                   WHERE q.course = :course AND qa.state = 'inprogress' AND qa.preview = 0
                         AND qa.timemodified < :old AND qa.timemodified > :recent AND qa.userid $uin",
                ['course' => $course->id, 'old' => $now - DAYSECS, 'recent' => $now - 30 * DAYSECS] + $uparams
            );

            // Finished activities for everyone in one query, so "what's next" costs nothing per learner.
            $finishedcms = [];
            $rs = $DB->get_recordset_sql(
                "SELECT cmc.id, cmc.userid, cmc.coursemoduleid
                    FROM {course_modules_completion} cmc JOIN {course_modules} cm ON cm.id = cmc.coursemoduleid
                   WHERE cm.course = :course AND cmc.completionstate IN (1, 2) AND cmc.userid $uin",
                ['course' => $course->id] + $uparams
            );
            foreach ($rs as $row) {
                $finishedcms[(int) $row->userid][(int) $row->coursemoduleid] = true;
            }
            $rs->close();
            $coursename = format_string($course->fullname, true, ['context' => $context]);
            $checkins = journey::due_checkins((int) $course->id, $now);

            foreach ($ids as $userid) {
                // Each learner's own view of the course is only built when a trigger needs it: on a big site most
                // learners match nothing, and building it for everyone is what made this slow.
                $done = isset($completed[$userid]);
                $usermodinfo = null;
                $next = false;
                $nextcandidate = function (string $trigger) use (
                    &$usermodinfo,
                    &$next,
                    $course,
                    $userid,
                    $finishedcms,
                    $now,
                    $coursename
                ) {
                    if ($next === false) {
                        $usermodinfo = $usermodinfo ?? get_fast_modinfo($course, $userid);
                        $next = self::next_cm($usermodinfo, $finishedcms[$userid] ?? []);
                    }
                    $nextdue = 0;
                    if ($next && $next->modname === 'quiz') {
                        $nextdue = dates::quiz_close($next, $userid);
                    } else if ($next && $next->modname === 'assign') {
                        $nextdue = dates::assign_due($next, $userid);
                    }
                    return self::candidate(
                        $trigger,
                        $userid,
                        (int) $course->id,
                        $next ? (int) $next->id : 0,
                        $next ? $next->get_formatted_name() : $coursename,
                        $nextdue >= $now ? $nextdue : 0,
                        $coursename
                    );
                };
                if (!$done) {
                    foreach ($dated as $cm) {
                        if (!empty($finishedcms[$userid][$cm->id])) {
                            continue;
                        }
                        $usermodinfo = $usermodinfo ?? get_fast_modinfo($course, $userid);
                        $ucm = $usermodinfo->get_cm($cm->id);
                        if (!$ucm->uservisible) {
                            continue;
                        }
                        if ($cm->modname === 'quiz') {
                            $due = dates::quiz_close($ucm, $userid);
                            $finished = false;
                        } else {
                            $due = dates::assign_due($ucm, $userid);
                            $submission = $due >= $now && $due <= $now + 2 * DAYSECS
                                ? dates::assign_submission($ucm, $userid) : null;
                            $finished = $submission && $submission->status === 'submitted';
                        }
                        if ($due >= $now && $due <= $now + 2 * DAYSECS && !$finished) {
                            $result[] = self::candidate(
                                'duesoon',
                                $userid,
                                (int) $course->id,
                                (int) $cm->id,
                                $ucm->get_formatted_name(),
                                $due,
                                $coursename
                            );
                        }
                    }
                    if (
                        !empty($lastaccess[$userid]) && $lastaccess[$userid] < $now - 7 * DAYSECS
                            && $lastaccess[$userid] > $now - 60 * DAYSECS
                    ) {
                        $result[] = $nextcandidate('inactive');
                    }
                    if (
                        $pass && isset($grades[$userid]) && $courseitem->grademax > $courseitem->grademin
                            && ($grades[$userid] - $courseitem->grademin) / ($courseitem->grademax - $courseitem->grademin)
                            < $pass
                    ) {
                        $result[] = $nextcandidate('belowpass');
                    }
                }
                if ($done && $completed[$userid] > $now - DAYSECS) {
                    $result[] = self::candidate('completed', $userid, (int) $course->id, 0, $coursename, 0, $coursename);
                }
                if (!$done && in_array($userid, array_map('intval', $weekly), true)) {
                    $result[] = $nextcandidate('weekly');
                }
                if (!$done && in_array($userid, $checkins, true)) {
                    // The learner booked this check-in at wrap-up ("Tomorrow evening").
                    $result[] = $nextcandidate('checkin');
                }
            }
            foreach ($open as $attempt) {
                $cm = $modinfo->get_instances_of('quiz')[$attempt->quiz] ?? null;
                if ($cm && get_fast_modinfo($course, (int) $attempt->userid)->get_cm($cm->id)->uservisible) {
                    $result[] = self::candidate(
                        'unfinishedattempt',
                        (int) $attempt->userid,
                        (int) $course->id,
                        (int) $cm->id,
                        $cm->get_formatted_name(),
                        0,
                        $coursename
                    );
                }
            }
        }
        return $result;
    }

    /**
     * Could this quiz or assignment be due in the next two days for anyone? False when neither the activity date, nor
     * any override or extension, falls in that window, so no learner needs to be checked one by one.
     *
     * @param \cm_info $cm
     * @param int $now
     * @return bool
     */
    protected static function may_be_due_soon(\cm_info $cm, int $now): bool {
        global $DB;
        $from = $now;
        $to = $now + 2 * DAYSECS;
        if ($cm->modname === 'quiz') {
            $base = (int) $DB->get_field('quiz', 'timeclose', ['id' => $cm->instance]);
            return ($base >= $from && $base <= $to)
                || $DB->record_exists_select('quiz_overrides', 'quiz = ? AND timeclose IS NOT NULL', [$cm->instance]);
        }
        $base = (int) $DB->get_field('assign', 'duedate', ['id' => $cm->instance]);
        return ($base >= $from && $base <= $to)
            || $DB->record_exists_select('assign_overrides', 'assignid = ? AND duedate IS NOT NULL', [$cm->instance])
            || $DB->record_exists_select('assign_user_flags', 'assignment = ? AND extensionduedate >= ?', [$cm->instance, $from]);
    }

    /**
     * Send one nudge, after checking preferences, quiet hours, caps and duplicates.
     *
     * @param int $userid
     * @param int $courseid
     * @param string $trigger
     * @param int $cmid
     * @param string $subject
     * @param string $body
     * @param bool $aidrafted Written by AI: the learner sees a label and the message carries a machine-readable mark.
     * @return array sent (bool), reason (string)
     */
    public static function send(
        int $userid,
        int $courseid,
        string $trigger,
        int $cmid,
        string $subject,
        string $body,
        bool $aidrafted = true
    ): array {
        global $DB;
        if (!in_array($trigger, self::TRIGGERS, true)) {
            return ['sent' => false, 'reason' => 'unknowntrigger'];
        }
        // While AI is paused only plain template nudges go out. The worker resends this one as a template.
        if ($aidrafted && aiact::paused()) {
            return ['sent' => false, 'reason' => 'aipaused'];
        }
        $reason = prefs::may_nudge($userid, $trigger, $cmid);
        if ($reason !== '') {
            return ['sent' => false, 'reason' => $reason];
        }
        $user = \core_user::get_user($userid, '*', MUST_EXIST);
        $coachurl = new \moodle_url('/local/lmslabs_coach/index.php', ['courseid' => $courseid]);
        $claudeurl = (string) get_config('local_lmslabs_coach', 'claudeurl');
        $subject = \core_text::substr(clean_param($subject, PARAM_TEXT), 0, 120);
        $body = \core_text::substr(clean_param($body, PARAM_TEXT), 0, 600);

        $message = new \core\message\message();
        $message->component = 'local_lmslabs_coach';
        $message->name = 'nudge';
        $message->userfrom = \core_user::get_noreply_user();
        $message->userto = $user;
        $message->subject = $subject;
        // EU AI Act Art. 50: an AI-drafted nudge says so in words, and is marked in the message data and markup.
        $label = $aidrafted ? get_string('nudge_ai_label', 'local_lmslabs_coach', aiact::MODEL_PROVIDER) : '';
        $message->fullmessage = $body . "\n\n" . $coachurl->out(false) . ($label ? "\n\n" . $label : '');
        $message->fullmessageformat = FORMAT_PLAIN;
        $html = \html_writer::tag('p', s($body)) . \html_writer::tag(
            'p',
            \html_writer::link($coachurl, get_string('nudge_open_coach', 'local_lmslabs_coach')) .
            ($claudeurl ? ' · ' . \html_writer::link($claudeurl, get_string('nudge_open_claude', 'local_lmslabs_coach')) : '')
        );
        if ($aidrafted) {
            $html = \html_writer::div($html . \html_writer::tag(
                'p',
                s($label),
                ['style' => 'color:#64748b;font-size:12px;margin-top:12px']
            ), '', ['data-ai-generated' => 'true', 'data-ai-provider' => aiact::MODEL_PROVIDER]);
        }
        $message->fullmessagehtml = $html;
        $message->customdata = ['aigenerated' => $aidrafted, 'aiprovider' => $aidrafted ? aiact::MODEL_PROVIDER : ''];
        $message->smallmessage = $subject;
        $message->notification = 1;
        $message->contexturl = $coachurl->out(false);
        $message->contexturlname = get_string('pluginname', 'local_lmslabs_coach');
        $message->courseid = $courseid ?: SITEID;
        if (!message_send($message)) {
            return ['sent' => false, 'reason' => 'messagefailed'];
        }
        $DB->insert_record('local_lmslabs_coach_nudges', (object) [
            'userid' => $userid, 'courseid' => $courseid, 'cmid' => $cmid, 'nudgetrigger' => $trigger, 'timesent' => time(),
        ]);
        if ($trigger === 'checkin') {
            journey::checkin_sent($userid, $courseid);
        }
        return ['sent' => true, 'reason' => ''];
    }

    /**
     * Whether the coach runs in a course (setting: all courses, or a list) and the plan allows it.
     *
     * @param int $courseid
     * @return bool
     */
    public static function course_enabled(int $courseid): bool {
        $list = trim((string) get_config('local_lmslabs_coach', 'courses'));
        if ($list !== '') {
            $ids = array_map('intval', preg_split('/[\s,]+/', $list));
            if (!in_array($courseid, $ids, true)) {
                return false;
            }
        }
        return \local_lmslabs_coach\licensing\licence::course_allowed($courseid);
    }

    /**
     * Shape a candidate.
     *
     * @param string $trigger Trigger code.
     * @param int $userid Learner.
     * @param int $courseid Course.
     * @param int $cmid Activity, 0 for the course.
     * @param string $name Activity (or course) name to show.
     * @param int $due Due date, 0 for none.
     * @param string $course Course name.
     * @return array
     */
    protected static function candidate(
        string $trigger,
        int $userid,
        int $courseid,
        int $cmid,
        string $name,
        int $due,
        string $course = ''
    ): array {
        return ['trigger' => $trigger, 'userid' => $userid, 'courseid' => $courseid, 'cmid' => $cmid,
            'name' => $name, 'due' => $due, 'course' => $course];
    }

    /**
     * The learner's next activity: the first one in course order that they can see, that tracks completion,
     * and that they have not finished.
     *
     * @param \course_modinfo $modinfo The learner's own modinfo.
     * @param array $finished cmid => true
     * @return \cm_info|null
     */
    public static function next_cm(\course_modinfo $modinfo, array $finished): ?\cm_info {
        foreach ($modinfo->get_sections() as $cmids) {
            foreach ($cmids as $cmid) {
                $cm = $modinfo->get_cm($cmid);
                if ($cm->uservisible && $cm->completion && !$cm->deletioninprogress && empty($finished[$cm->id])) {
                    return $cm;
                }
            }
        }
        return null;
    }
}
