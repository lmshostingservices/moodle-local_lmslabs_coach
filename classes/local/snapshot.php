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
 * Builds the learner snapshot: one structured picture of a learner in one course.
 *
 * The coach reasons from this, not from guesswork. It only contains what the learner can already see in Moodle.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class snapshot {
    /** @var int Snapshot schema version. */
    const VERSION = 1;

    /** @var \stdClass */
    protected $course;
    /** @var int */
    protected $userid;
    /** @var \course_modinfo */
    protected $modinfo;
    /** @var \completion_info */
    protected $completion;
    /** @var int */
    protected $now;
    /** @var array|null */
    protected $completionstates = null;
    /** @var activities Per-activity status reader. */
    protected $activities;

    /**
     * Constructor.
     *
     * @param \stdClass $course
     * @param int $userid
     * @param int|null $now
     */
    public function __construct(\stdClass $course, int $userid, ?int $now = null) {
        $this->course = $course;
        $this->userid = $userid;
        $this->now = $now ?? time();
        $this->modinfo = get_fast_modinfo($course, $userid);
        $this->completion = new \completion_info($course);
        $this->activities = new activities($course, $userid, $this->modinfo, $this->now);
    }

    /**
     * The per-activity status reader this snapshot uses.
     *
     * @return activities
     */
    public function activities(): activities {
        return $this->activities;
    }

    /**
     * Build the whole snapshot.
     *
     * @param bool $includenotes Include the learner's notes (only when the learner is the caller).
     * @return array
     */
    public function build(bool $includenotes = true): array {
        $progress = $this->progress();
        $grade = $this->grade();
        $quizzes = $this->quizzes();
        $assessments = $this->assessments();
        $due = $this->due();
        $habits = activity::summary($this->course->id, $this->userid, 7);
        $this->activities->set_viewed($habits['viewed']);
        $resume = $this->resume_point();
        $statuses = $this->activities->all();
        $providers = \local_lmslabs_coach\coach\registry::collect($this->course->id, $this->userid);
        $next = $this->next_activity();
        $weak = $this->weak_topic($quizzes, $assessments);

        $steps = next_step::rank([
            'now' => $this->now,
            'due' => $due,
            'resume' => $resume,
            'quizzes' => $quizzes,
            'assessments' => $assessments,
            'nextactivity' => $next,
            'weak' => $weak,
            'providers' => $providers['nextsteps'],
            'activities' => $statuses,
        ]);

        $remaining = $this->remaining();
        $snapshot = [
            'version' => self::VERSION,
            'generated' => $this->now,
            'course' => [
                'id' => (int) $this->course->id,
                'fullname' => format_string(
                    $this->course->fullname,
                    true,
                    ['context' => \context_course::instance($this->course->id)]
                ),
                'shortname' => format_string($this->course->shortname),
                'url' => (new \moodle_url('/course/view.php', ['id' => $this->course->id]))->out(false),
                'enddate' => (int) $this->course->enddate,
            ],
            'progress' => $progress,
            'grade' => $grade,
            'stoppedat' => $resume,
            'quizzes' => $quizzes,
            'assessments' => $assessments,
            'activities' => self::notable($statuses),
            'due' => array_values(array_filter($due, fn($d) => empty($d['complete']))),
            'nextsteps' => array_slice($steps, 0, 5),
            'howgoing' => [
                'minutesthisweek' => $habits['minutes'],
                'days' => $habits['days'],
                'streak' => $habits['streak'],
                'dayssincevisit' => $habits['dayssincevisit'],
                'lastvisit' => $habits['lastvisit'],
                'quiztrend' => $this->quiz_trend(),
            ],
            'distance' => [
                'activitiesleft' => $remaining['count'],
                'minutesleft' => $remaining['minutes'],
                'label' => self::duration_label($remaining['minutes']),
            ],
            'providers' => $providers['facts'],
            'helptopics' => $providers['helptopics'],
            'notes' => $includenotes ? notes::list($this->userid, $this->course->id, 5) : [],
            'outcomes' => $this->outcomes_summary(),
        ];
        $snapshot['headline'] = self::headline($snapshot);
        return $snapshot;
    }

    /**
     * Where the learner stopped. An open quiz attempt first (it has a clock); otherwise whichever is more recent: the
     * last activity they opened, or an unfinished attempt in any other activity (LMS Labs scenarios, videos, lessons).
     *
     * @return array|null
     */
    public function resume_point(): ?array {
        $resume = activity::resume_point($this->course, $this->userid);
        if ($resume && !empty($resume['attemptid'])) {
            return $resume;
        }
        $best = null;
        foreach ($this->modinfo->get_cms() as $cm) {
            if (!$cm->uservisible || $cm->deletioninprogress || $cm->modname === 'quiz') {
                continue;
            }
            $status = $this->activities->get($cm);
            if ($status['action'] !== 'finish' || $status['complete'] || !$status['lastactive']) {
                continue;
            }
            if (!$best || $status['lastactive'] > $best['lastactive']) {
                $best = $status;
            }
        }
        if ($best && (!$resume || $best['lastactive'] >= (int) $resume['when'])) {
            return [
                'name' => $best['name'],
                'cmid' => $best['cmid'],
                'modname' => $best['modname'],
                'url' => $best['url'],
                'attemptid' => 0,
                'page' => 0,
                'question' => 0,
                'questions' => 0,
                'timeleft' => null,
                'when' => $best['lastactive'],
                'detail' => $best['detail'],
            ];
        }
        if ($resume && empty($resume['detail'])) {
            $resume['detail'] = $this->activities->get($this->modinfo->get_cm($resume['cmid']))['detail'];
        }
        return $resume;
    }

    /**
     * Activities worth the coach's attention: started, waiting, failed, needing action, or with progress inside them.
     * Not-started and finished activities are left to the course map to keep the snapshot small.
     *
     * @param array $statuses
     * @return array
     */
    public static function notable(array $statuses): array {
        $result = [];
        foreach ($statuses as $status) {
            if (in_array($status['state'], ['notstarted', 'locked'], true) && !$status['due'] && !$status['starts']) {
                continue;
            }
            if ($status['state'] === 'complete' && !$status['failed'] && !$status['expires'] && $status['result'] === '') {
                continue;
            }
            $result[] = activities::compact($status);
        }
        return $result;
    }

    /**
     * Learning outcomes summary, or null when the course has none. Never breaks the snapshot.
     *
     * @return array|null
     */
    protected function outcomes_summary(): ?array {
        try {
            return outcomes::snapshot_summary($this->course, $this->userid);
        } catch (\Throwable $e) {
            debugging('Completion Coach: learning outcomes unavailable: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return null;
        }
    }

    /**
     * Completion progress.
     *
     * @return array
     */
    public function progress(): array {
        $done = 0;
        $total = 0;
        $sections = [];
        foreach ($this->tracked_cms() as $cm) {
            $total++;
            $complete = $this->is_complete($cm);
            $done += $complete ? 1 : 0;
            $sectionnum = (int) $cm->sectionnum;
            $sections[$sectionnum] = $sections[$sectionnum] ?? ['done' => 0, 'total' => 0];
            $sections[$sectionnum]['total']++;
            $sections[$sectionnum]['done'] += $complete ? 1 : 0;
        }
        $sectionsdone = count(array_filter($sections, fn($s) => $s['done'] === $s['total']));

        $criteriaopen = [];
        $coursecomplete = false;
        if ($this->completion->is_enabled() && $this->completion->has_criteria()) {
            $coursecomplete = $this->completion->is_course_complete($this->userid);
            foreach ($this->completion->get_completions($this->userid) as $criterion) {
                if (!$criterion->is_complete()) {
                    $criteriaopen[] = strip_tags($criterion->get_criteria()->get_title_detailed());
                }
            }
        }
        $percent = $total ? (int) round(100 * $done / $total) : 0;
        return [
            'percent' => $percent,
            'done' => $done,
            'total' => $total,
            'sectionsdone' => $sectionsdone,
            'sectionstotal' => count($sections),
            'coursecomplete' => $coursecomplete,
            'criteriaopen' => $criteriaopen,
            'label' => get_string(
                'progress_label',
                'local_lmslabs_coach',
                (object) ['percent' => $percent, 'done' => $done, 'total' => $total]
            ),
        ];
    }

    /**
     * Course total, pass mark and graded items, respecting hidden grades.
     *
     * @return array
     */
    public function grade(): array {
        $context = \context_course::instance($this->course->id);
        $viewhidden = has_capability('moodle/grade:viewhidden', $context, $this->userid);
        $result = ['percent' => null, 'passmark' => null, 'items' => [], 'needed' => null, 'label' => ''];

        $courseitem = \grade_item::fetch_course_item($this->course->id);
        if ($courseitem) {
            $grade = new \grade_grade(['itemid' => $courseitem->id, 'userid' => $this->userid]);
            $result['percent'] = $this->percent($courseitem, $grade, $viewhidden);
            $result['passmark'] = $this->pass_percent($courseitem);
        }

        $items = \grade_item::fetch_all(['courseid' => $this->course->id, 'itemtype' => 'mod']) ?: [];
        foreach ($items as $item) {
            // Outcome ratings live on their own grade items; they are reported by get_learning_outcomes, not as grades.
            if (!empty($item->outcomeid) || $item->gradetype == GRADE_TYPE_NONE || ($item->is_hidden() && !$viewhidden)) {
                continue;
            }
            $cm = activity::cm_for_instance($this->modinfo, $item->itemmodule, (int) $item->iteminstance);
            if (!$cm || !$cm->uservisible) {
                continue;
            }
            $grade = new \grade_grade(['itemid' => $item->id, 'userid' => $this->userid]);
            $name = $cm->get_formatted_name();
            if ((int) $item->itemnumber !== 0 || !empty($item->outcomeid)) {
                // Workshop assessment grades, whole-forum grades and outcomes are separate items for the same activity.
                $name .= ': ' . format_string((string) $item->itemname);
            }
            $result['items'][] = [
                'cmid' => (int) $cm->id,
                'name' => $name,
                'percent' => $this->percent($item, $grade, $viewhidden),
                'passmark' => $this->pass_percent($item),
                'weight' => $this->weight($item, $items),
            ];
        }

        if ($result['percent'] !== null && $result['passmark'] !== null) {
            $result['label'] = get_string(
                'grade_label',
                'local_lmslabs_coach',
                (object) ['grade' => round($result['percent']), 'pass' => round($result['passmark'])]
            );
            $result['needed'] = $this->needed_to_pass($result);
        } else if ($result['percent'] !== null) {
            $result['label'] = get_string('grade_label_nopass', 'local_lmslabs_coach', round($result['percent']));
        }
        return $result;
    }

    /**
     * "You need 62% on the final quiz to pass": only when one weighted, ungraded item decides it.
     *
     * @param array $grade
     * @return array|null
     */
    protected function needed_to_pass(array $grade): ?array {
        if ($grade['percent'] >= $grade['passmark']) {
            return null;
        }
        $ungraded = array_values(array_filter($grade['items'], fn($i) => $i['percent'] === null && $i['weight']));
        if (count($ungraded) !== 1) {
            return null;
        }
        $graded = array_filter($grade['items'], fn($i) => $i['percent'] !== null && $i['weight']);
        $sofar = 0.0;
        foreach ($graded as $item) {
            $sofar += $item['percent'] * $item['weight'] / 100;
        }
        $needed = ($grade['passmark'] - $sofar) / ($ungraded[0]['weight'] / 100);
        if ($needed <= 0 || $needed > 100) {
            return null;
        }
        return ['cmid' => $ungraded[0]['cmid'], 'name' => $ungraded[0]['name'], 'percent' => (int) ceil($needed)];
    }

    /**
     * Quiz attempts, results and what went wrong, as far as review options allow.
     *
     * @return array
     */
    public function quizzes(): array {
        global $DB;
        $result = [];
        $policies = policy::get_for_course($this->modinfo);
        foreach ($this->modinfo->get_instances_of('quiz') as $quizid => $cm) {
            if (!$cm->uservisible) {
                continue;
            }
            $quiz = $DB->get_record('quiz', ['id' => $quizid], 'id, attempts, grade, sumgrades, timeclose, timelimit');
            $attempts = $DB->get_records(
                'quiz_attempts',
                ['quiz' => $quizid, 'userid' => $this->userid, 'preview' => 0],
                'attempt ASC',
                'id, attempt, state, sumgrades, timefinish, timemodified'
            );
            $finished = array_filter($attempts, fn($a) => $a->state === 'finished');
            $open = array_filter($attempts, fn($a) => in_array($a->state, ['inprogress', 'overdue'], true));
            $allowed = (int) $quiz->attempts;
            $used = count($attempts);
            $attemptsleft = $allowed ? max(0, $allowed - $used) : null;
            $best = $DB->get_field('quiz_grades', 'grade', ['quiz' => $quizid, 'userid' => $this->userid]);
            $item = \grade_item::fetch(['courseid' => $this->course->id, 'itemtype' => 'mod', 'itemmodule' => 'quiz',
                'iteminstance' => $quizid, 'itemnumber' => 0]);
            $passpercent = $item ? $this->pass_percent($item) : null;
            $bestpercent = ($best !== false && $quiz->grade > 0) ? round(100 * $best / $quiz->grade, 1) : null;
            if ($finished && !$this->marks_visible($cm, (int) end($finished)->id)) {
                // Moodle's review options or the gradebook hide this result from the learner.
                $bestpercent = null;
            }

            $entry = [
                'cmid' => (int) $cm->id,
                'name' => $cm->get_formatted_name(),
                'url' => $cm->url ? $cm->url->out(false) : '',
                'attemptsallowed' => $allowed,
                'attemptsused' => $used,
                'attemptsleft' => $attemptsleft,
                'attemptopen' => !empty($open),
                'bestpercent' => $bestpercent,
                'passpercent' => $passpercent,
                'passed' => $bestpercent !== null && $passpercent !== null && $bestpercent >= $passpercent,
                'timeclose' => (int) $quiz->timeclose,
                'closed' => $quiz->timeclose > 0 && $quiz->timeclose < $this->now,
                'timelimitminutes' => $quiz->timelimit ? (int) ceil($quiz->timelimit / MINSECS) : null,
                'policy' => $policies[$cm->id] ?? policy::FULL,
                'lastattemptid' => 0,
                'wrong' => 0,
                'partial' => 0,
                'correctnessvisible' => false,
                'minutes' => activity::estimate_minutes($cm),
                'waitingmarking' => $this->activities->get($cm)['waiting'] === 'marking',
            ];
            if ($finished) {
                $last = end($finished);
                $entry['lastattemptid'] = (int) $last->id;
                try {
                    $attemptobj = compat::quiz_attempt((int) $last->id);
                    $options = $attemptobj->get_display_options(true);
                    $entry['correctnessvisible'] = (bool) $options->correctness;
                    if ($options->correctness) {
                        foreach ($attemptobj->get_slots() as $slot) {
                            $class = $attemptobj->get_question_attempt($slot)->get_state()->get_feedback_class();
                            if ($class === 'incorrect') {
                                $entry['wrong']++;
                            } else if ($class === 'partiallycorrect') {
                                $entry['partial']++;
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    debugging(
                        'Completion Coach could not read attempt ' . $last->id . ': ' . $e->getMessage(),
                        DEBUG_DEVELOPER
                    );
                }
            }
            $result[] = $entry;
        }
        return $result;
    }

    /**
     * Assignment status and released feedback.
     *
     * @return array
     */
    public function assessments(): array {
        global $DB;
        $result = [];
        foreach ($this->modinfo->get_instances_of('assign') as $assignid => $cm) {
            if (!$cm->uservisible) {
                continue;
            }
            $assign = $DB->get_record(
                'assign',
                ['id' => $assignid],
                'id, duedate, cutoffdate, markingworkflow, attemptreopenmethod, teamsubmission'
            );
            $submission = dates::assign_submission($cm, $this->userid);
            $flags = $DB->get_record('assign_user_flags', ['assignment' => $assignid, 'userid' => $this->userid]);
            $grades = $DB->get_records(
                'assign_grades',
                ['assignment' => $assignid, 'userid' => $this->userid],
                'attemptnumber DESC',
                '*',
                0,
                1
            );
            $grade = reset($grades);
            $released = !$assign->markingworkflow || ($flags && $flags->workflowstate === 'released');

            $status = $submission ? $submission->status : 'new';
            $graded = $grade && $grade->grade !== null && $grade->grade >= 0 && $released;
            $feedback = '';
            if ($graded && $DB->get_manager()->table_exists('assignfeedback_comments')) {
                $feedback = compat::text($DB->get_field(
                    'assignfeedback_comments',
                    'commenttext',
                    ['grade' => $grade->id]
                ), 500);
            }
            $due = dates::assign_due($cm, $this->userid);
            $result[] = [
                'cmid' => (int) $cm->id,
                'name' => $cm->get_formatted_name(),
                'url' => $cm->url ? $cm->url->out(false) : '',
                'status' => $status,
                'statuslabel' => get_string('assessment_' . ($graded ? 'graded' : $status), 'local_lmslabs_coach'),
                'graded' => $graded,
                'feedback' => $feedback,
                'due' => $due,
                'policy' => policy::get_for_cm($cm),
                'minutes' => activity::estimate_minutes($cm),
            ];
        }
        return $result;
    }

    /**
     * Everything with a date: quiz close, assignment due, expected completion. Overdue and upcoming.
     *
     * @return array
     */
    public function due(): array {
        $items = [];
        foreach ($this->modinfo->get_cms() as $cm) {
            if (!$cm->uservisible || $cm->deletioninprogress) {
                continue;
            }
            $status = $this->activities->get($cm);
            $done = activities::deadline_met($status);
            if ($status['due']) {
                $date = $status['due'];
                if ($date <= $this->now + 14 * DAYSECS && $date >= $this->now - 30 * DAYSECS) {
                    $items[] = $this->due_item($cm, $status, $date, $status['duekind'], $done, !$done && $date < $this->now);
                }
            }
            // A live session starting in the next two weeks; once it has started it is no longer something to plan for.
            if (
                $status['starts'] && $status['starts'] > $this->now && $status['starts'] <= $this->now + 14 * DAYSECS
                    && !$status['complete']
            ) {
                $items[] = $this->due_item($cm, $status, $status['starts'], 'starts', false, false);
            }
        }
        usort($items, fn($a, $b) => $a['due'] <=> $b['due']);
        return $items;
    }

    /**
     * One dated item.
     *
     * @param \cm_info $cm
     * @param array $status
     * @param int $date
     * @param string $kind
     * @param bool $complete
     * @param bool $overdue
     * @return array
     */
    protected function due_item(\cm_info $cm, array $status, int $date, string $kind, bool $complete, bool $overdue): array {
        return [
            'cmid' => (int) $cm->id,
            'name' => $cm->get_formatted_name(),
            'modname' => $cm->modname,
            'url' => $cm->url ? $cm->url->out(false) : '',
            'due' => $date,
            'kind' => $kind,
            'overdue' => $overdue,
            'complete' => $complete,
            'detail' => $status['detail'],
            'minutes' => activity::estimate_minutes($cm),
        ];
    }

    /**
     * Sections and activities with state, for the course map card.
     *
     * @return array
     */
    public function course_map(): array {
        $viewed = array_flip(activity::summary($this->course->id, $this->userid, 1)['viewed']);
        $this->activities->set_viewed(array_keys($viewed));
        $open = [];
        foreach ($this->quizzes() as $quiz) {
            if ($quiz['attemptopen']) {
                $open[$quiz['cmid']] = true;
            }
        }
        $sections = [];
        foreach ($this->modinfo->get_section_info_all() as $section) {
            if (!$section->uservisible && empty($section->availableinfo)) {
                continue;
            }
            $activities = [];
            foreach ($this->modinfo->sections[$section->section] ?? [] as $cmid) {
                $cm = $this->modinfo->get_cm($cmid);
                if (!$cm->is_visible_on_course_page() || $cm->modname === 'label' || $cm->deletioninprogress) {
                    continue;
                }
                $status = $this->activities->get($cm);
                $state = $status['state'];
                $reason = '';
                if ($state === 'locked') {
                    $reason = compat::text(is_string($cm->availableinfo) ? $cm->availableinfo : '', 200);
                } else if ($state === 'notstarted' && (isset($open[$cm->id]) || isset($viewed[$cm->id]))) {
                    $state = 'inprogress';
                }
                $activities[] = [
                    'cmid' => (int) $cm->id,
                    'name' => $cm->get_formatted_name(),
                    'modname' => $cm->modname,
                    'type' => $status['type'],
                    'url' => $cm->url ? $cm->url->out(false) : '',
                    'state' => $state,
                    'detail' => $status['detail'],
                    'reason' => $reason,
                    'tracked' => $status['tracked'],
                ];
            }
            if (!$activities) {
                continue;
            }
            $sections[] = [
                'number' => (int) $section->section,
                'name' => get_section_name($this->course, $section),
                'done' => count(array_filter($activities, fn($a) => $a['state'] === 'complete')),
                'total' => count($activities),
                'activities' => $activities,
            ];
        }
        return ['course' => ['id' => (int) $this->course->id, 'fullname' => format_string($this->course->fullname)],
            'sections' => $sections];
    }

    /**
     * The next incomplete activity in course order whose restrictions are met.
     *
     * @return array|null
     */
    public function next_activity(): ?array {
        foreach ($this->tracked_cms() as $cm) {
            if (!$cm->uservisible || $this->is_complete($cm)) {
                continue;
            }
            $status = $this->activities->get($cm);
            // Nothing for the learner to do while it waits for a trainer, or when the plugin says it is finished.
            if (in_array($status['state'], ['complete', 'waiting', 'outofattempts'], true)) {
                continue;
            }
            return [
                'cmid' => (int) $cm->id,
                'name' => $cm->get_formatted_name(),
                'url' => $cm->url ? $cm->url->out(false) : '',
                'minutes' => activity::estimate_minutes($cm),
            ];
        }
        return null;
    }

    /**
     * Last five finished quiz results in this course as percentages, oldest first.
     *
     * @return float[]
     */
    public function quiz_trend(): array {
        global $DB;
        $sql = "SELECT qa.id, qa.quiz, qa.sumgrades, q.sumgrades AS maxsum, qa.timefinish
                  FROM {quiz_attempts} qa
                  JOIN {quiz} q ON q.id = qa.quiz
                 WHERE qa.userid = ? AND q.course = ? AND qa.state = 'finished' AND qa.preview = 0
                       AND q.sumgrades > 0 AND qa.sumgrades IS NOT NULL
              ORDER BY qa.timefinish DESC";
        $rows = array_reverse($DB->get_records_sql($sql, [$this->userid, $this->course->id], 0, 10));
        $quizzes = $this->modinfo->get_instances_of('quiz');
        $rows = array_filter($rows, fn($r) => isset($quizzes[$r->quiz]) && $quizzes[$r->quiz]->uservisible
            && $this->marks_visible($quizzes[$r->quiz], (int) $r->id));
        return array_map(fn($r) => round(100 * $r->sumgrades / $r->maxsum, 1), array_slice(array_values($rows), -5));
    }

    /** @var array Memo of marks visibility per attempt. */
    protected $marksvisible = [];

    /**
     * May the learner see the marks for this finished attempt (review options and gradebook visibility)?
     *
     * @param \cm_info $cm
     * @param int $attemptid
     * @return bool
     */
    protected function marks_visible(\cm_info $cm, int $attemptid): bool {
        if (!isset($this->marksvisible[$attemptid])) {
            try {
                $options = compat::quiz_attempt($attemptid)->get_display_options(true);
                $this->marksvisible[$attemptid] = $options->marks >= \question_display_options::MARK_AND_MAX
                    && review::grade_visible($cm, $this->userid);
            } catch (\Throwable $e) {
                $this->marksvisible[$attemptid] = false;
            }
        }
        return $this->marksvisible[$attemptid];
    }

    /**
     * A weak topic to revise before a final assessment, from the most common mapped resource of wrong answers.
     *
     * @param array $quizzes
     * @param array $assessments
     * @return array|null
     */
    protected function weak_topic(array $quizzes, array $assessments): ?array {
        global $DB;
        $final = null;
        foreach (array_merge($quizzes, $assessments) as $item) {
            if ($item['policy'] === policy::OFF && empty($item['passed']) && empty($item['graded'])) {
                $final = $item;
                break;
            }
        }
        if (!$final) {
            return null;
        }
        $counts = [];
        foreach ($quizzes as $quiz) {
            if (!$quiz['lastattemptid'] || !$quiz['wrong']) {
                continue;
            }
            foreach (question_map::for_attempt($quiz['lastattemptid'], true) as $resources) {
                foreach ($resources as $resource) {
                    $key = $resource['label'];
                    $counts[$key] = ($counts[$key] ?? ['n' => 0, 'resource' => $resource]);
                    $counts[$key]['n']++;
                }
            }
        }
        if (!$counts) {
            return null;
        }
        uasort($counts, fn($a, $b) => $b['n'] <=> $a['n']);
        $top = reset($counts);
        return [
            'topic' => $top['resource']['label'],
            'name' => $final['name'],
            'url' => $top['resource']['url'],
            'cmid' => (int) $top['resource']['cmid'],
            'minutes' => (int) $top['resource']['minutes'],
        ];
    }

    /**
     * Activities left and the time they should take.
     *
     * @return array count, minutes
     */
    public function remaining(): array {
        $count = 0;
        $minutes = 0;
        foreach ($this->tracked_cms() as $cm) {
            if (!$this->is_complete($cm)) {
                $count++;
                $minutes += activity::estimate_minutes($cm);
            }
        }
        return ['count' => $count, 'minutes' => $minutes];
    }

    /**
     * The three numbers the coach always knows.
     *
     * @param array $s
     * @return array progress, standing, distance
     */
    public static function headline(array $s): array {
        $standing = $s['grade']['label'];
        if (!empty($s['grade']['needed'])) {
            $standing .= ' ' . get_string('grade_needed', 'local_lmslabs_coach', (object) $s['grade']['needed']);
        }
        return [
            'progress' => $s['progress']['label'],
            'standing' => $standing,
            'distance' => $s['distance']['activitiesleft']
                ? get_string('distance_label', 'local_lmslabs_coach', (object) [
                    'count' => $s['distance']['activitiesleft'], 'time' => $s['distance']['label']])
                : get_string('distance_done', 'local_lmslabs_coach'),
        ];
    }

    /**
     * "About 2 hours".
     *
     * @param int $minutes
     * @return string
     */
    public static function duration_label(int $minutes): string {
        if ($minutes <= 0) {
            return get_string('distance_done', 'local_lmslabs_coach');
        }
        if ($minutes < 60) {
            return get_string('about_minutes', 'local_lmslabs_coach', max(5, (int) (ceil($minutes / 5) * 5)));
        }
        $hours = round($minutes / 60 * 2) / 2;
        return get_string($hours == 1 ? 'about_hour' : 'about_hours', 'local_lmslabs_coach', $hours);
    }

    /**
     * Completion-tracked activities the learner can see, in course order.
     *
     * @return \cm_info[]
     */
    public function tracked_cms(): array {
        $result = [];
        foreach ($this->modinfo->get_cms() as $cm) {
            if ($cm->deletioninprogress || !$cm->is_visible_on_course_page()) {
                continue;
            }
            if ($this->completion->is_enabled($cm) == COMPLETION_TRACKING_NONE) {
                continue;
            }
            $result[] = $cm;
        }
        return $result;
    }

    /**
     * Whether the learner has completed an activity (complete or complete-pass).
     *
     * @param \cm_info $cm
     * @return bool
     */
    public function is_complete(\cm_info $cm): bool {
        return $this->activities->get($cm)['counted'];
    }

    /**
     * Percentage for a grade, or null when ungraded or hidden.
     *
     * @param \grade_item $item
     * @param \grade_grade $grade
     * @param bool $viewhidden
     * @return float|null
     */
    protected function percent(\grade_item $item, \grade_grade $grade, bool $viewhidden): ?float {
        if (!isset($grade->id) || $grade->finalgrade === null) {
            return null;
        }
        if (!$viewhidden && ($grade->is_hidden() || $item->is_hidden())) {
            return null;
        }
        // Natural aggregation stores a per-learner maximum when empty grades are excluded.
        $grade->grade_item = $item;
        $min = (float) $grade->get_grade_min();
        $range = (float) $grade->get_grade_max() - $min;
        if ($range <= 0) {
            return null;
        }
        return round(100 * ($grade->finalgrade - $min) / $range, 1);
    }

    /**
     * Pass mark as a percentage, or null when none is set.
     *
     * @param \grade_item $item
     * @return float|null
     */
    protected function pass_percent(\grade_item $item): ?float {
        $range = $item->grademax - $item->grademin;
        if ($item->gradepass <= 0 || $range <= 0) {
            return null;
        }
        return round(100 * ($item->gradepass - $item->grademin) / $range, 1);
    }

    /**
     * An item's weight in the course total, as a percentage, for the common aggregation methods.
     *
     * @param \grade_item $item
     * @param \grade_item[] $all every activity grade item in the course
     * @return float|null
     */
    protected function weight(\grade_item $item, array $all): ?float {
        $category = $item->get_parent_category();
        $siblings = array_filter($all, fn($i) => $i->categoryid == $item->categoryid && $i->gradetype != GRADE_TYPE_NONE
            && empty($i->outcomeid));
        switch ($category->aggregation) {
            case GRADE_AGGREGATE_SUM:
                return $item->aggregationcoef2 > 0 ? round($item->aggregationcoef2 * 100, 1) : null;
            case GRADE_AGGREGATE_WEIGHTED_MEAN:
                $total = array_sum(array_map(fn($i) => (float) $i->aggregationcoef, $siblings));
                return $total > 0 && $item->aggregationcoef > 0 ? round(100 * $item->aggregationcoef / $total, 1) : null;
            case GRADE_AGGREGATE_MEAN:
                return $siblings ? round(100 / count($siblings), 1) : null;
            default:
                return null;
        }
    }
}
