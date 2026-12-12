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
 * Activity history from the standard log store: resume point, time on task, streaks and estimates.
 * Everything here is for one learner and is only ever shown to that learner or their trainers.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class activity {
    /** @var int A gap longer than this starts a new study session. */
    const SESSION_GAP = 30 * MINSECS;
    /** @var int Time credited for the last event in a session. */
    const LAST_EVENT_CREDIT = 2 * MINSECS;

    /** @var array Default minutes per activity type, when nothing better is known. */
    const DEFAULT_MINUTES = [
        'page' => 6, 'book' => 12, 'url' => 5, 'resource' => 8, 'label' => 1, 'quiz' => 15, 'assign' => 45,
        'scorm' => 20, 'lesson' => 15, 'h5pactivity' => 8, 'forum' => 10, 'feedback' => 5, 'choice' => 2,
        'glossary' => 8, 'wiki' => 10, 'workshop' => 45, 'lti' => 15, 'folder' => 5, 'survey' => 5,
    ];

    /**
     * Where the learner stopped: an open quiz attempt first, then the last book chapter, lesson page or activity viewed.
     *
     * @param \stdClass $course
     * @param int $userid
     * @return array|null name, cmid, modname, url, attemptid, page, question, questions, timeleft, when, detail
     */
    public static function resume_point(\stdClass $course, int $userid): ?array {
        global $DB;
        $modinfo = get_fast_modinfo($course, $userid);
        $now = time();

        // 1. An unfinished quiz attempt.
        $sql = "SELECT qa.id, qa.quiz, qa.currentpage, qa.timestart, qa.timemodified, q.timelimit, q.timeclose
                  FROM {quiz_attempts} qa
                  JOIN {quiz} q ON q.id = qa.quiz
                 WHERE qa.userid = :userid AND q.course = :courseid AND qa.state IN ('inprogress', 'overdue')
                       AND qa.preview = 0
              ORDER BY qa.timemodified DESC";
        $attempts = $DB->get_records_sql($sql, ['userid' => $userid, 'courseid' => $course->id], 0, 1);
        if ($attempt = reset($attempts)) {
            $cm = self::cm_for_instance($modinfo, 'quiz', $attempt->quiz);
            if ($cm && $cm->uservisible) {
                $page = (int) $attempt->currentpage;
                $slot = (int) $DB->get_field_sql(
                    'SELECT MIN(slot) FROM {quiz_slots} WHERE quizid = ? AND page = ?',
                    [$attempt->quiz, $page + 1]
                );
                $total = $DB->count_records('quiz_slots', ['quizid' => $attempt->quiz]);
                $question = $slot ? self::display_number($attempt->quiz, $slot) : $page + 1;
                $timeleft = null;
                if ($attempt->timelimit > 0) {
                    $timeleft = max(0, $attempt->timestart + $attempt->timelimit - $now);
                }
                if ($attempt->timeclose > 0) {
                    $untilclose = max(0, $attempt->timeclose - $now);
                    $timeleft = $timeleft === null ? $untilclose : min($timeleft, $untilclose);
                }
                return [
                    'name' => $cm->get_formatted_name(),
                    'cmid' => (int) $cm->id,
                    'modname' => 'quiz',
                    'url' => (new \moodle_url('/mod/quiz/attempt.php', ['attempt' => $attempt->id, 'page' => $page,
                        'cmid' => $cm->id]))->out(false),
                    'attemptid' => (int) $attempt->id,
                    'page' => $page + 1,
                    'question' => (int) $question,
                    'questions' => (int) $total,
                    'timeleft' => $timeleft,
                    'when' => (int) $attempt->timemodified,
                    'detail' => get_string(
                        'resume_quiz_detail',
                        'local_lmslabs_coach',
                        (object) ['question' => $question, 'total' => $total]
                    ),
                ];
            }
        }

        $reader = compat::log_reader();
        if (!$reader) {
            return null;
        }

        // 2. The last thing viewed in this course that is not yet complete, read through the log manager.
        $completion = new \completion_info($course);
        $events = $reader->get_events_select(
            "userid = :userid AND courseid = :courseid AND contextlevel = :level AND crud = 'r'
             AND timecreated > :since",
            ['userid' => $userid, 'courseid' => $course->id, 'level' => CONTEXT_MODULE, 'since' => $now - 60 * DAYSECS],
            'timecreated DESC, id DESC',
            0,
            50
        );
        foreach ($events as $event) {
            $cms = $modinfo->get_cms();
            if (!isset($cms[$event->contextinstanceid])) {
                continue;
            }
            $cm = $cms[$event->contextinstanceid];
            if (!$cm->uservisible) {
                continue;
            }
            if ($completion->is_enabled($cm)) {
                $data = $completion->get_data($cm, false, $userid);
                if (in_array((int) $data->completionstate, [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS], true)) {
                    continue;
                }
            }
            $point = [
                'name' => $cm->get_formatted_name(),
                'cmid' => (int) $cm->id,
                'modname' => $cm->modname,
                'url' => $cm->url ? $cm->url->out(false) : '',
                'attemptid' => 0,
                'page' => 0,
                'question' => 0,
                'questions' => 0,
                'timeleft' => null,
                'when' => (int) $event->timecreated,
                'detail' => '',
            ];
            if ($event->eventname === '\mod_book\event\chapter_viewed' && $event->objectid) {
                $title = $DB->get_field('book_chapters', 'title', ['id' => $event->objectid]);
                $point['url'] = (new \moodle_url('/mod/book/view.php', ['id' => $cm->id,
                    'chapterid' => $event->objectid]))->out(false);
                $point['detail'] = get_string('resume_book_detail', 'local_lmslabs_coach', format_string((string) $title));
            } else if (strpos($event->eventname, '\mod_lesson\event\\') === 0 && $event->objecttable === 'lesson_pages') {
                $title = $DB->get_field('lesson_pages', 'title', ['id' => $event->objectid]);
                $point['url'] = (new \moodle_url('/mod/lesson/view.php', ['id' => $cm->id,
                    'pageid' => $event->objectid]))->out(false);
                $point['detail'] = get_string('resume_lesson_detail', 'local_lmslabs_coach', format_string((string) $title));
            } else if ($event->eventname === '\mod_scorm\event\sco_launched' && $event->objectid) {
                $point['url'] = (new \moodle_url('/mod/scorm/player.php', ['a' => $cm->instance,
                    'scoid' => $event->objectid, 'currentorg' => '']))->out(false);
                $point['detail'] = get_string('resume_scorm_detail', 'local_lmslabs_coach');
            }
            return $point;
        }
        return null;
    }

    /**
     * Time on task and habits from the log store.
     *
     * @param int $courseid
     * @param int $userid
     * @param int $days
     * @return array minutes, days (date => minutes), percm (cmid => minutes), viewed (cmid list), streak,
     *               lastvisit, dayssincevisit, sessions
     */
    public static function summary(int $courseid, int $userid, int $days = 7): array {
        global $DB;
        $now = time();
        $since = $now - $days * DAYSECS;
        $result = ['minutes' => 0, 'days' => [], 'percm' => [], 'viewed' => [], 'streak' => 0, 'lastvisit' => 0,
            'dayssincevisit' => null, 'sessions' => 0];

        $lastaccess = (int) $DB->get_field('user_lastaccess', 'timeaccess', ['userid' => $userid, 'courseid' => $courseid]);
        $result['lastvisit'] = $lastaccess;
        $result['dayssincevisit'] = $lastaccess ? (int) floor(($now - $lastaccess) / DAYSECS) : null;

        for ($i = $days - 1; $i >= 0; $i--) {
            $result['days'][userdate($now - $i * DAYSECS, '%Y-%m-%d')] = 0;
        }
        $reader = compat::log_reader();
        if (!$reader) {
            return $result;
        }

        $rs = $reader->get_events_select_iterator(
            'userid = :userid AND courseid = :courseid AND timecreated >= :since',
            ['userid' => $userid, 'courseid' => $courseid, 'since' => min($since, $now - 60 * DAYSECS)],
            'timecreated ASC, id ASC',
            0,
            0
        );
        $prev = null;
        $activedays = [];
        foreach ($rs as $logged) {
            if (!$logged) {
                // An event from a plugin that is no longer installed can't be restored; skip it.
                continue;
            }
            $event = (object) ['timecreated' => (int) $logged->timecreated, 'contextlevel' => (int) $logged->contextlevel,
                'contextinstanceid' => (int) $logged->contextinstanceid];
            $activedays[userdate($event->timecreated, '%Y-%m-%d')] = true;
            if ($event->contextlevel == CONTEXT_MODULE) {
                $result['viewed'][(int) $event->contextinstanceid] = true;
            }
            if ($event->timecreated < $since) {
                $prev = null;
                continue;
            }
            if ($prev) {
                $gap = $event->timecreated - $prev->timecreated;
                $credit = $gap <= self::SESSION_GAP ? $gap : self::LAST_EVENT_CREDIT;
                if ($gap > self::SESSION_GAP) {
                    $result['sessions']++;
                }
                self::credit($result, $prev, $credit);
            } else {
                $result['sessions']++;
            }
            $prev = $event;
        }
        if ($prev) {
            self::credit($result, $prev, self::LAST_EVENT_CREDIT);
        }
        $rs->close();

        foreach ($result['days'] as $day => $seconds) {
            $result['days'][$day] = (int) round($seconds / MINSECS);
        }
        foreach ($result['percm'] as $cmid => $seconds) {
            $result['percm'][$cmid] = (int) round($seconds / MINSECS);
        }
        $result['minutes'] = array_sum($result['days']);
        $result['viewed'] = array_keys($result['viewed']);

        // Streak: consecutive days with activity, counting back from today (or yesterday).
        $streak = 0;
        for ($i = 0; $i < 60; $i++) {
            $day = userdate($now - $i * DAYSECS, '%Y-%m-%d');
            if (!empty($activedays[$day])) {
                $streak++;
            } else if ($i > 0 || $streak > 0) {
                break;
            }
        }
        $result['streak'] = $streak;
        return $result;
    }

    /**
     * Estimated minutes to finish an activity.
     *
     * @param \cm_info $cm
     * @return int
     */
    public static function estimate_minutes(\cm_info $cm): int {
        global $DB;
        static $cache = [];
        if (isset($cache[$cm->id])) {
            return $cache[$cm->id];
        }
        $minutes = self::DEFAULT_MINUTES[$cm->modname] ?? 10;
        if ($cm->modname === 'quiz') {
            $limit = (int) $DB->get_field('quiz', 'timelimit', ['id' => $cm->instance]);
            if ($limit > 0) {
                $minutes = (int) ceil($limit / MINSECS);
            } else {
                $minutes = max(5, 2 * $DB->count_records('quiz_slots', ['quizid' => $cm->instance]));
            }
        } else if ($cm->modname === 'page') {
            $content = (string) $DB->get_field('page', 'content', ['id' => $cm->instance]);
            $minutes = max(2, (int) ceil(str_word_count(strip_tags($content)) / 200) + 1);
        } else if ($cm->modname === 'book') {
            $chapters = $DB->get_records('book_chapters', ['bookid' => $cm->instance, 'hidden' => 0], '', 'id, content');
            $words = 0;
            foreach ($chapters as $chapter) {
                $words += str_word_count(strip_tags((string) $chapter->content));
            }
            $minutes = max(3, (int) ceil($words / 200) + count($chapters));
        }
        return $cache[$cm->id] = $minutes;
    }

    /**
     * Credit time to the day and activity of an event.
     *
     * @param array $result
     * @param \stdClass $event
     * @param int $seconds
     * @return void
     */
    protected static function credit(array &$result, \stdClass $event, int $seconds): void {
        $day = userdate($event->timecreated, '%Y-%m-%d');
        if (isset($result['days'][$day])) {
            $result['days'][$day] += $seconds;
        }
        if ($event->contextlevel == CONTEXT_MODULE) {
            $cmid = (int) $event->contextinstanceid;
            $result['percm'][$cmid] = ($result['percm'][$cmid] ?? 0) + $seconds;
        }
    }

    /**
     * Find a cm by module instance.
     *
     * @param \course_modinfo $modinfo
     * @param string $modname
     * @param int $instance
     * @return \cm_info|null
     */
    public static function cm_for_instance(\course_modinfo $modinfo, string $modname, int $instance): ?\cm_info {
        $instances = $modinfo->get_instances_of($modname);
        return $instances[$instance] ?? null;
    }

    /**
     * The number a learner sees for a quiz slot (handles description items and custom numbering).
     *
     * @param int $quizid
     * @param int $slot
     * @return string
     */
    protected static function display_number(int $quizid, int $slot): string {
        global $DB;
        $columns = $DB->get_columns('quiz_slots');
        if (isset($columns['displaynumber'])) {
            $custom = $DB->get_field('quiz_slots', 'displaynumber', ['quizid' => $quizid, 'slot' => $slot]);
            if ($custom !== false && $custom !== null && $custom !== '') {
                return (string) $custom;
            }
        }
        return (string) $slot;
    }
}
