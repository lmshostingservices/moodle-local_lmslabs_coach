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

use local_lmslabs_coach\local\dates;

/**
 * Adapters for Moodle core activities. Method names are module names; see base for the shape they return.
 *
 * Completion conditions, grades and the dates Moodle publishes through activity_dates are read generically, so these
 * only add what those APIs leave out: attempts, drafts not yet submitted, work waiting for marking, and workshop
 * phases.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class core_mods extends base {
    /**
     * Assignment: a draft that was never submitted, work waiting for marking, and a reopened attempt.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function assign(\cm_info $cm, int $userid): array {
        global $DB;
        $assign = self::instance($cm, 'id, markingworkflow, submissiondrafts, maxattempts, attemptreopenmethod');
        $submission = dates::assign_submission($cm, $userid);
        if (!$submission) {
            return [];
        }
        $result = ['started' => $submission->status !== 'new', 'lastactive' => (int) $submission->timemodified];
        if ($submission->status === 'draft') {
            $result['action'] = 'submit';
        } else if ($submission->status === 'reopened') {
            $result['action'] = 'resubmit';
        } else if ($submission->status === 'submitted') {
            $grades = $DB->get_records(
                'assign_grades',
                ['assignment' => $assign->id, 'userid' => $userid, 'attemptnumber' => $submission->attemptnumber],
                'id DESC',
                'id, grade, timemodified',
                0,
                1
            );
            $grade = reset($grades);
            $flags = $DB->get_record('assign_user_flags', ['assignment' => $assign->id, 'userid' => $userid], 'id, workflowstate');
            $released = !$assign->markingworkflow || ($flags && $flags->workflowstate === 'released');
            $graded = $grade && $grade->grade !== null && $grade->grade >= 0 && $grade->timemodified >= $submission->timemodified;
            if (!$graded || !$released) {
                $result['waiting'] = 'marking';
            }
        }
        // Attempts only mean something when the trainer can reopen the assignment.
        if ((int) $assign->maxattempts > 1 && (string) $assign->attemptreopenmethod !== 'none') {
            $result['attempts'] = ['used' => (int) $submission->attemptnumber + 1, 'allowed' => (int) $assign->maxattempts,
                'open' => in_array($submission->status, ['draft', 'reopened'], true)];
        }
        return $result;
    }

    /**
     * Quiz: attempts and an attempt whose essay questions are waiting for the trainer.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function quiz(\cm_info $cm, int $userid): array {
        global $DB;
        $quiz = self::instance($cm, 'id, attempts');
        $rows = self::attempt_rows(
            'quiz_attempts',
            'quiz',
            (int) $cm->instance,
            $userid,
            'state',
            ['finished', 'abandoned'],
            [],
            ['preview' => 0]
        );
        $result = self::from_attempts($rows, (int) $quiz->attempts);
        $last = $rows['last'];
        if ($last && $last->state === 'finished' && $last->sumgrades === null) {
            // Finished but not yet fully graded: an essay or another manually graded question needs the trainer.
            $result['waiting'] = 'marking';
        }
        return $result;
    }

    /**
     * Lesson: an unfinished visit, and retakes.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function lesson(\cm_info $cm, int $userid): array {
        global $DB;
        $lesson = self::instance($cm, 'id, retake');
        $timers = $DB->get_records('lesson_timer', ['lessonid' => $cm->instance, 'userid' => $userid], 'starttime ASC');
        if (!$timers) {
            return [];
        }
        $last = end($timers);
        $finished = count(array_filter($timers, fn($t) => !empty($t->completed)));
        $result = ['started' => true, 'lastactive' => (int) $last->lessontime];
        if (empty($last->completed)) {
            $result['action'] = 'finish';
        }
        if (empty($lesson->retake)) {
            $result['attempts'] = ['used' => max(1, $finished), 'allowed' => 1, 'open' => empty($last->completed)];
        }
        return $result;
    }

    /**
     * SCORM: attempts used against the package limit (Moodle 4.3+ attempt table, or the older tracks table).
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function scorm(\cm_info $cm, int $userid): array {
        global $DB;
        $scorm = self::instance($cm, 'id, maxattempt');
        if ($DB->get_manager()->table_exists('scorm_attempt')) {
            $rows = $DB->get_records(
                'scorm_attempt',
                ['scormid' => $cm->instance, 'userid' => $userid],
                'attempt ASC',
                'id, attempt'
            );
            $used = count($rows);
        } else {
            $used = (int) $DB->get_field_sql(
                'SELECT MAX(attempt) FROM {scorm_scoes_track} WHERE scormid = ? AND userid = ?',
                [$cm->instance, $userid]
            );
        }
        if (!$used) {
            return [];
        }
        return ['started' => true, 'attempts' => ['used' => $used, 'allowed' => (int) $scorm->maxattempt, 'open' => false]];
    }

    /**
     * H5P activity: attempts the learner has made.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function h5pactivity(\cm_info $cm, int $userid): array {
        global $DB;
        $rows = $DB->get_records(
            'h5pactivity_attempts',
            ['h5pactivityid' => $cm->instance, 'userid' => $userid],
            'attempt ASC',
            'id, attempt, timemodified'
        );
        if (!$rows) {
            return [];
        }
        return ['started' => true, 'lastactive' => (int) max(array_column($rows, 'timemodified')),
            'attempts' => ['used' => count($rows), 'allowed' => 0, 'open' => false]];
    }

    /**
     * Workshop: what this phase asks of the learner.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function workshop(\cm_info $cm, int $userid): array {
        global $DB;
        $workshop = self::instance($cm, 'id, phase, submissionend, assessmentend');
        $submission = $DB->get_record('workshop_submissions', ['workshopid' => $cm->instance, 'authorid' => $userid,
            'example' => 0], 'id, timemodified', IGNORE_MULTIPLE);
        // Workshop dates only matter in their own phase, so the generic dates are replaced by the current phase's one.
        $result = ['started' => (bool) $submission, 'cleardates' => true];
        $phase = (int) $workshop->phase;
        if ($phase === 20) {
            if (!$submission) {
                $result['action'] = 'submit';
            } else {
                $result['duedone'] = true;
            }
            $result['dates'] = self::date('due', $workshop->submissionend);
        } else if ($phase === 30) {
            $todo = $DB->count_records_select('workshop_assessments', 'reviewerid = ? AND grade IS NULL AND submissionid IN
                (SELECT id FROM {workshop_submissions} WHERE workshopid = ?)', [$userid, $cm->instance]);
            if ($todo) {
                $result['action'] = 'assess';
                $result['progress'] = ['done' => 0, 'total' => $todo, 'unit' => 'reviews'];
            } else {
                $result['duedone'] = true;
            }
            $result['dates'] = self::date('due', $workshop->assessmentend);
        } else if ($phase === 40 && $submission) {
            $result['waiting'] = 'review';
        }
        return $result;
    }

    /**
     * Glossary entries against the number completion asks for.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function glossary(\cm_info $cm, int $userid): array {
        global $DB;
        $needed = (int) $DB->get_field('glossary', 'completionentries', ['id' => $cm->instance]);
        $count = $DB->count_records('glossary_entries', ['glossaryid' => $cm->instance, 'userid' => $userid]);
        return self::entries($count, $needed, 'entries');
    }

    /**
     * Database entries against the number completion asks for.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function data(\cm_info $cm, int $userid): array {
        global $DB;
        $needed = (int) $DB->get_field('data', 'completionentries', ['id' => $cm->instance]);
        $count = $DB->count_records('data_records', ['dataid' => $cm->instance, 'userid' => $userid]);
        return self::entries($count, $needed, 'entries');
    }

    /**
     * Forum posts against the number completion asks for (posts, discussions or replies, whichever is highest).
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function forum(\cm_info $cm, int $userid): array {
        global $DB;
        $forum = self::instance($cm, 'id, completionposts, completiondiscussions, completionreplies');
        $posts = $DB->count_records_sql('SELECT COUNT(1) FROM {forum_posts} p JOIN {forum_discussions} d ON d.id = p.discussion
            WHERE d.forum = ? AND p.userid = ?', [$cm->instance, $userid]);
        if ((int) $forum->completionposts > 0) {
            return self::entries($posts, (int) $forum->completionposts, 'posts');
        }
        return $posts ? ['started' => true] : [];
    }

    /**
     * Book: chapters read, from the log store.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function book(\cm_info $cm, int $userid): array {
        global $DB;
        $total = $DB->count_records('book_chapters', ['bookid' => $cm->instance, 'hidden' => 0]);
        $reader = $total ? \local_lmslabs_coach\local\compat::log_reader() : null;
        if (!$reader) {
            return [];
        }
        // Chapters viewed, read through the log manager (never the log table itself), so any SQL log store works.
        $chapters = [];
        $events = $reader->get_events_select_iterator(
            'contextinstanceid = :cmid AND contextlevel = :level AND userid = :userid AND eventname = :eventname',
            ['cmid' => $cm->id, 'level' => CONTEXT_MODULE, 'userid' => $userid,
                'eventname' => '\mod_book\event\chapter_viewed'],
            'id ASC',
            0,
            0
        );
        foreach ($events as $event) {
            if ($event) {
                $chapters[(int) $event->objectid] = true;
            }
        }
        $events->close();
        $read = count($chapters);
        if (!$read) {
            return [];
        }
        return ['started' => true, 'progress' => ['done' => min($read, $total), 'total' => $total, 'unit' => 'chapters']];
    }

    /**
     * BigBlueButton: sessions joined and the start time.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array
     */
    public static function bigbluebuttonbn(\cm_info $cm, int $userid): array {
        global $DB;
        $joins = $DB->count_records('bigbluebuttonbn_logs', ['bigbluebuttonbnid' => $cm->instance, 'userid' => $userid,
            'log' => 'Join']);
        $result = $joins ? ['started' => true, 'facts' => [['label' => 'sessionsjoined', 'value' => (string) $joins]]] : [];
        // Moodle 4.5 and older don't report BigBlueButton times to the activity dates API, so read the start time here.
        $opening = (int) $DB->get_field('bigbluebuttonbn', 'openingtime', ['id' => $cm->instance]);
        if ($opening) {
            $result['dates'] = self::date('starts', $opening);
        }
        return $result;
    }

    /**
     * Entries made against a required number.
     *
     * @param int $count
     * @param int $needed
     * @param string $unit
     * @return array
     */
    protected static function entries(int $count, int $needed, string $unit): array {
        if (!$count && !$needed) {
            return [];
        }
        $result = ['started' => $count > 0];
        if ($needed > 0) {
            $result['progress'] = ['done' => min($count, $needed), 'total' => $needed, 'unit' => $unit];
        }
        return $result;
    }
}
