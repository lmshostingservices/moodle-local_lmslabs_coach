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

/**
 * One learner's status on any activity: Moodle core, LMS Labs, or anything else installed.
 *
 * Three sources, most general first:
 * 1. Moodle's completion API: done or not, failed, and each condition still open, worded as Moodle words it.
 * 2. Moodle's activity dates API (with the learner's overrides) and calendar-free dates from adapters.
 * 3. An adapter for the activity type, when there is one: attempts, progress inside the activity, work waiting for a
 *    trainer, results that need action.
 *
 * A failure in any one activity is contained: that activity reports what it can and the rest of the course is unaffected.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class activities {
    /** @var array activity_dates dataid => kind. Opening dates are kept for "opens"; the rest are deadlines. */
    const DATE_KINDS = [
        'duedate' => 'due', 'deadline' => 'due', 'submissionend' => 'due',
        'timeclose' => 'closes', 'timeavailableto' => 'closes', 'assessmentend' => 'closes',
        'timeopen' => 'opens', 'available' => 'opens', 'allowsubmissionsfromdate' => 'opens', 'timeavailablefrom' => 'opens',
        'submissionstart' => 'opens', 'assessmentstart' => 'opens',
    ];

    /** @var string[] Activity types whose adapter works out the learner's own deadline. */
    const OWN_DATES = ['aiquiz', 'aispeakwrite', 'workshop'];

    /** @var string[] Activity types whose opening time is a live session start. */
    const LIVE = ['bigbluebuttonbn', 'aivideoconf', 'aivirtualclassroom'];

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
    /** @var array cmid => status */
    protected $cache = [];
    /** @var array cmid => true for activities the learner has opened recently (from the log). */
    protected $viewed = [];

    /**
     * Constructor.
     *
     * @param \stdClass $course
     * @param int $userid
     * @param \course_modinfo|null $modinfo The learner's modinfo.
     * @param int|null $now
     */
    public function __construct(\stdClass $course, int $userid, ?\course_modinfo $modinfo = null, ?int $now = null) {
        $this->course = $course;
        $this->userid = $userid;
        $this->modinfo = $modinfo ?? get_fast_modinfo($course, $userid);
        $this->completion = new \completion_info($course);
        $this->now = $now ?? time();
    }

    /**
     * Tell the reader which activities the learner has opened, so "in progress" covers activities with no adapter.
     *
     * @param int[] $cmids
     * @return void
     */
    public function set_viewed(array $cmids): void {
        $this->viewed = array_flip(array_map('intval', $cmids));
    }

    /**
     * Status for one activity.
     *
     * @param \cm_info $cm
     * @return array
     */
    public function get(\cm_info $cm): array {
        if (isset($this->cache[$cm->id])) {
            return $this->cache[$cm->id];
        }
        $status = [
            'cmid' => (int) $cm->id,
            'name' => $cm->get_formatted_name(),
            'modname' => $cm->modname,
            'type' => self::type_name($cm->modname),
            'url' => $cm->url ? $cm->url->out(false) : '',
            'tracked' => false,
            'complete' => false,
            'counted' => false,
            'failed' => false,
            'nocriteria' => false,
            'todo' => [],
            'state' => 'notstarted',
            'detail' => '',
            'due' => 0,
            'duekind' => '',
            'opens' => 0,
            'starts' => 0,
            'expires' => 0,
            'attempts' => null,
            'progress' => null,
            'waiting' => '',
            'result' => '',
            'action' => '',
            'feedback' => '',
            'facts' => [],
            'lastactive' => 0,
            'started' => false,
            'duedone' => false,
            'readable' => true,
        ];

        try {
            $this->read_completion($cm, $status);
        } catch (\Throwable $e) {
            $status['readable'] = false;
            debugging("Completion Coach could not read completion for cm {$cm->id}: " . $e->getMessage(), DEBUG_DEVELOPER);
        }
        try {
            $this->read_dates($cm, $status);
        } catch (\Throwable $e) {
            debugging("Completion Coach could not read dates for cm {$cm->id}: " . $e->getMessage(), DEBUG_DEVELOPER);
        }
        try {
            $this->apply_adapter($cm, adapters\registry::read($cm, $this->userid), $status);
        } catch (\Throwable $e) {
            $status['readable'] = false;
            debugging("Completion Coach could not read {$cm->modname} cm {$cm->id}: " . $e->getMessage(), DEBUG_DEVELOPER);
        }
        $this->derive($cm, $status);
        return $this->cache[$cm->id] = $status;
    }

    /**
     * Status for every activity the learner can see on the course page, in course order.
     *
     * @return array
     */
    public function all(): array {
        $result = [];
        foreach ($this->modinfo->get_cms() as $cm) {
            if ($cm->deletioninprogress || !$cm->is_visible_on_course_page() || in_array($cm->modname, ['label', 'subsection'])) {
                continue;
            }
            $result[] = $this->get($cm);
        }
        return $result;
    }

    /**
     * Completion: Moodle's overall state, whether Moodle shows it as done, and the conditions still open.
     *
     * "counted" follows Moodle's course progress (complete or complete-pass), so percentages match the dashboard.
     * "complete" follows the activity's own Done badge, which also counts a failing grade when only "receive a grade"
     * is required.
     *
     * @param \cm_info $cm
     * @param array $status
     * @return void
     */
    protected function read_completion(\cm_info $cm, array &$status): void {
        if ($this->completion->is_enabled($cm) == COMPLETION_TRACKING_NONE) {
            return;
        }
        $status['tracked'] = true;
        $data = $this->completion->get_data($cm, false, $this->userid);
        $state = (int) $data->completionstate;
        $status['counted'] = in_array($state, [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS], true);
        $status['failed'] = $state === COMPLETION_COMPLETE_FAIL;

        $details = \core_completion\cm_completion_details::get_instance($cm, $this->userid);
        $status['complete'] = $status['counted'] || ($status['failed'] && $details->is_overall_complete());
        if ($details->is_automatic()) {
            $conditions = $details->get_details();
            $status['nocriteria'] = !$conditions;
            foreach ($conditions as $condition) {
                if ((int) $condition->status === COMPLETION_COMPLETE_FAIL) {
                    // A grade below the pass mark, even while another condition is still open.
                    $status['failed'] = true;
                }
                if (!in_array((int) $condition->status, [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS], true)) {
                    $status['todo'][] = compat::text((string) $condition->description, 120);
                }
            }
        } else if (!$status['complete']) {
            $status['todo'][] = get_string('todo_manual', 'local_lmslabs_coach');
        }
        if (!empty($data->viewed) || $state !== COMPLETION_INCOMPLETE) {
            $status['started'] = true;
        }
    }

    /**
     * Dates from Moodle's activity dates API (overrides included) and the completion date the trainer set.
     *
     * @param \cm_info $cm
     * @param array $status
     * @return void
     */
    protected function read_dates(\cm_info $cm, array &$status): void {
        if ($cm->modname === 'quiz') {
            $this->set_date($status, 'closes', dates::quiz_close($cm, $this->userid));
        } else if ($cm->modname === 'assign') {
            $this->set_date($status, 'due', dates::assign_due($cm, $this->userid));
        }
        foreach (\core\activity_dates::get_dates_for_module($cm, $this->userid) as $date) {
            $kind = self::DATE_KINDS[$date['dataid'] ?? ''] ?? null;
            if (in_array($cm->modname, self::LIVE, true)) {
                // A live session has a start time, not a deadline: its closing time is when the room shuts.
                $kind = $kind === 'opens' ? 'starts' : null;
            }
            if ($kind) {
                $this->set_date($status, $kind, (int) ($date['timestamp'] ?? 0));
            }
        }
        if (!$status['due'] && !empty($cm->completionexpected)) {
            $this->set_date($status, 'expected', (int) $cm->completionexpected);
        }
    }

    /**
     * Record a date. A due date wins over a closing date; quiz and assignment dates (already override-aware) are set
     * first and are not replaced.
     *
     * @param array $status
     * @param string $kind
     * @param int $time
     * @return void
     */
    protected function set_date(array &$status, string $kind, int $time): void {
        if ($time <= 0) {
            return;
        }
        if (in_array($kind, ['opens', 'starts', 'expires'], true)) {
            if (!$status[$kind]) {
                $status[$kind] = $time;
            }
            return;
        }
        if ($kind === 'exam') {
            $status['facts'][] = ['label' => get_string('fact_exam', 'local_lmslabs_coach'),
                'value' => userdate($time, get_string('strftimedaydate', 'langconfig'))];
            return;
        }
        $rank = ['due' => 3, 'closes' => 2, 'expected' => 1];
        if (!$status['due'] || ($rank[$kind] ?? 0) > ($rank[$status['duekind']] ?? 0)) {
            $status['due'] = $time;
            $status['duekind'] = $kind;
        }
    }

    /**
     * Merge what the adapter knows.
     *
     * @param \cm_info $cm
     * @param array $read
     * @param array $status
     * @return void
     */
    protected function apply_adapter(\cm_info $cm, array $read, array &$status): void {
        if (!$read) {
            return;
        }
        foreach (['attempts', 'progress'] as $key) {
            if (!empty($read[$key])) {
                $status[$key] = $read[$key];
            }
        }
        if (!empty($read['failed'])) {
            $status['failed'] = true;
        }
        if (!empty($read['duedone'])) {
            $status['duedone'] = true;
        }
        foreach (['waiting', 'result', 'action', 'feedback'] as $key) {
            if (!empty($read[$key])) {
                $status[$key] = (string) $read[$key];
            }
        }
        $status['started'] = $status['started'] || !empty($read['started']);
        $status['lastactive'] = max($status['lastactive'], (int) ($read['lastactive'] ?? 0));
        if (!empty($read['cleardates'])) {
            $status['due'] = 0;
            $status['duekind'] = '';
        }
        foreach ($read['dates'] ?? [] as $date) {
            if ($date['kind'] === 'due' || $date['kind'] === 'closes') {
                // The adapter knows per-learner dates (overrides, assigned tasks) that the generic API does not.
                $status['due'] = 0;
                $status['duekind'] = '';
            }
        }
        foreach ($read['dates'] ?? [] as $date) {
            $this->set_date($status, $date['kind'], (int) $date['time']);
        }
        foreach ($read['facts'] ?? [] as $fact) {
            $label = get_string_manager()->string_exists('fact_' . $fact['label'], 'local_lmslabs_coach')
                ? get_string('fact_' . $fact['label'], 'local_lmslabs_coach') : $fact['label'];
            $status['facts'][] = ['label' => $label, 'value' => (string) $fact['value']];
        }
    }

    /**
     * Settle the single state the coach and the course map use, and a one-line detail.
     *
     * States: locked, complete, waiting, failed, outofattempts, actionneeded, inprogress, notstarted.
     *
     * @param \cm_info $cm
     * @param array $status
     * @return void
     */
    protected function derive(\cm_info $cm, array &$status): void {
        $attempts = $status['attempts'];
        $left = null;
        if ($attempts && (int) $attempts['allowed'] > 0) {
            $left = max(0, (int) $attempts['allowed'] - (int) $attempts['used']);
            $status['attempts']['left'] = $left;
        }
        if (isset($this->viewed[$cm->id])) {
            $status['started'] = true;
        }
        $failed = $status['failed'] || in_array($status['result'], ['notyetcompetent', 'notyetsatisfactory', 'rejected'], true);

        if (!$cm->uservisible) {
            $status['state'] = 'locked';
        } else if ($status['complete']) {
            $status['state'] = 'complete';
        } else if ($status['waiting'] !== '') {
            $status['state'] = 'waiting';
        } else if (in_array($status['action'], ['resubmit', 'talk', 'retry'], true) && $status['result'] !== '') {
            $status['state'] = 'actionneeded';
        } else if ($failed && $left === 0 && empty($attempts['open'])) {
            $status['state'] = 'outofattempts';
        } else if ($failed) {
            $status['state'] = 'failed';
        } else if (in_array($status['result'], ['satisfactory', 'competent', 'verified', 'issued', 'acknowledged'], true)) {
            // The plugin's own record says this is finished even though Moodle completion has nothing to go on.
            $status['state'] = 'complete';
        } else if ($status['started'] || !empty($attempts['open'])) {
            $status['state'] = 'inprogress';
        }
        $status['detail'] = $this->detail($status);
    }

    /**
     * One plain line describing where the learner is with this activity.
     *
     * @param array $status
     * @return string
     */
    protected function detail(array $status): string {
        $parts = [];
        if ($status['waiting'] !== '') {
            $parts[] = get_string('waiting_' . $status['waiting'], 'local_lmslabs_coach');
        }
        if ($status['result'] !== '') {
            $parts[] = get_string('result_' . $status['result'], 'local_lmslabs_coach');
        }
        if ($status['state'] === 'outofattempts') {
            $parts[] = get_string('detail_outofattempts', 'local_lmslabs_coach');
        } else if ($status['state'] === 'failed') {
            $parts[] = get_string('detail_failed', 'local_lmslabs_coach');
        }
        if (!empty($status['progress']) && (int) $status['progress']['total'] > 0) {
            $parts[] = get_string('progress_unit', 'local_lmslabs_coach', (object) [
                'done' => (int) $status['progress']['done'], 'total' => (int) $status['progress']['total'],
                'unit' => get_string('unit_' . $status['progress']['unit'], 'local_lmslabs_coach')]);
        }
        if (!empty($status['attempts']) && ($status['attempts']['used'] || $status['attempts']['allowed'])) {
            $a = $status['attempts'];
            $parts[] = !empty($a['open']) ? get_string('detail_attemptopen', 'local_lmslabs_coach')
                : ($a['allowed'] ? get_string('detail_attemptsof', 'local_lmslabs_coach', (object) $a)
                    : get_string('detail_attempts', 'local_lmslabs_coach', $a['used']));
        }
        if ($status['action'] !== '' && $status['waiting'] === '' && $status['state'] !== 'complete') {
            $parts[] = get_string('action_' . $status['action'], 'local_lmslabs_coach');
        }
        if ($status['nocriteria'] && $status['state'] !== 'complete' && !$parts) {
            $parts[] = get_string('detail_nocriteria', 'local_lmslabs_coach');
        }
        return implode(' · ', array_unique($parts));
    }

    /**
     * This learner's deadline for an activity, cheaply: no adapter is run unless the type keeps its own dates.
     *
     * @param \cm_info $cm
     * @return int 0 when there is none.
     */
    public function deadline(\cm_info $cm): int {
        if ($cm->modname === 'quiz') {
            return dates::quiz_close($cm, $this->userid) ?: (int) $cm->completionexpected;
        }
        if ($cm->modname === 'assign') {
            return dates::assign_due($cm, $this->userid) ?: (int) $cm->completionexpected;
        }
        if (in_array($cm->modname, self::OWN_DATES, true)) {
            return $this->get($cm)['due'];
        }
        $status = ['due' => 0, 'duekind' => '', 'opens' => 0, 'starts' => 0, 'expires' => 0, 'facts' => []];
        $this->read_dates($cm, $status);
        return (int) $status['due'];
    }

    /**
     * Whether the work this activity's deadline asks for is done: complete, submitted and waiting, or the adapter says
     * the deadline's part is finished (a workshop submission made before the assessment phase).
     *
     * @param array $status
     * @return bool
     */
    public static function deadline_met(array $status): bool {
        return $status['complete'] || $status['state'] === 'complete' || $status['waiting'] !== '' || $status['duedone'];
    }

    /**
     * The activity type's name as Moodle shows it.
     *
     * @param string $modname
     * @return string
     */
    public static function type_name(string $modname): string {
        static $names = [];
        if (!isset($names[$modname])) {
            $names[$modname] = get_string_manager()->string_exists('modulename', 'mod_' . $modname)
                ? get_string('modulename', 'mod_' . $modname) : $modname;
        }
        return $names[$modname];
    }

    /**
     * The status as the coach sends it on: empty and default values dropped to keep the snapshot small.
     *
     * @param array $status
     * @return array
     */
    public static function compact(array $status): array {
        $keep = ['cmid', 'name', 'type', 'state', 'url'];
        return array_filter(
            $status,
            fn($value, $key) => in_array($key, $keep, true)
            || !($value === '' || $value === null || $value === [] || $value === false || $value === 0),
            ARRAY_FILTER_USE_BOTH
        );
    }
}
