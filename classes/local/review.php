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

use core_external\external_api;

/**
 * Attempt review for the coach: wrong and partial questions, what Moodle lets the learner see, the help rungs
 * allowed, and the course content that teaches each question.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class review {
    /**
     * Review an attempt as the current user.
     *
     * @param int $attemptid
     * @param bool $wrongonly
     * @return array
     */
    public static function attempt(int $attemptid, bool $wrongonly = true): array {
        global $DB, $USER;
        $attemptobj = compat::quiz_attempt($attemptid);
        $cm = get_fast_modinfo($attemptobj->get_courseid())->get_cm($attemptobj->get_cmid());
        $quiz = $attemptobj->get_quiz();
        $owner = (int) $attemptobj->get_userid();
        $now = time();

        $open = $DB->record_exists_select('quiz_attempts', "quiz = ? AND userid = ? AND state IN ('inprogress', 'overdue')
            AND preview = 0", [$quiz->id, $owner]);
        $used = $DB->count_records('quiz_attempts', ['quiz' => $quiz->id, 'userid' => $owner, 'preview' => 0]);
        $attemptsleft = $quiz->attempts ? max(0, $quiz->attempts - $used) : null;
        $closed = $quiz->timeclose > 0 && $quiz->timeclose < $now;
        $policy = policy::get_for_cm($cm);

        $base = [
            'attemptid' => $attemptid,
            'cmid' => (int) $cm->id,
            'quiz' => $cm->get_formatted_name(),
            'url' => (new \moodle_url('/mod/quiz/review.php', ['attempt' => $attemptid]))->out(false),
            'policy' => $policy,
            'policylabel' => policy::label($policy),
            'attemptsleft' => $attemptsleft,
            'attemptopen' => $open,
            'closed' => $closed,
            'finished' => $attemptobj->is_finished(),
            'locked' => false,
            'lockreason' => '',
            'revealallowed' => false,
            'allowedrungs' => [],
            'questions' => [],
            'score' => null,
        ];

        // Any open attempt on a locked quiz in the course locks every review, so a second tab can't be used mid-exam.
        $lockedby = self::exam_lock((int) $cm->course, $owner);
        if ($lockedby !== null) {
            $base['locked'] = true;
            // Name the open assessment when it isn't this quiz, so the learner knows what to finish first.
            $base['lockreason'] = $lockedby === $cm->get_formatted_name()
                ? get_string('review_locked_exam', 'local_lmslabs_coach')
                : get_string('review_locked_other', 'local_lmslabs_coach', $lockedby);
            return $base;
        }
        if (!$attemptobj->is_finished()) {
            $base['locked'] = true;
            $base['lockreason'] = get_string('review_locked_open', 'local_lmslabs_coach');
            return $base;
        }

        // Moodle's own review function: it applies the review options, so only what the learner may see comes back.
        // Called directly rather than through call_external_function(), because a nested external call gives
        // mod_quiz a fresh $PAGE with no context, and its question renderer then fails in AJAX requests.
        // The quiz context is validated first, exactly as Moodle's web service layer would do.
        try {
            external_api::validate_context(\context_module::instance($cm->id));
            $data = \mod_quiz_external::clean_returnvalue(
                \mod_quiz_external::get_attempt_review_returns(),
                \mod_quiz_external::get_attempt_review($attemptid, -1)
            );
            $response = ['data' => $data];
        } catch (\moodle_exception $e) {
            $base['locked'] = true;
            $base['lockreason'] = get_string('review_locked_moodle', 'local_lmslabs_coach');
            return $base;
        }
        $options = $attemptobj->get_display_options(true);
        $base['revealallowed'] = (bool) $options->rightanswer;
        $base['allowedrungs'] = policy::allowed_rungs(
            $policy,
            $open,
            $attemptsleft,
            $closed,
            (bool) $options->rightanswer,
            policy::settings_for_cm($cm)['maxrung']
        );
        if ($open && in_array($policy, [policy::OFF, policy::HINTS], true)) {
            $base['locked'] = true;
            $base['lockreason'] = get_string('review_locked_exam', 'local_lmslabs_coach');
            return $base;
        }
        $marksvisible = $options->marks >= \question_display_options::MARK_AND_MAX && self::grade_visible($cm, $owner);
        if ($marksvisible && isset($response['data']['grade']) && $quiz->grade > 0) {
            $base['score'] = round(100 * (float) $response['data']['grade'] / $quiz->grade, 1);
        }

        $resources = question_map::for_attempt($attemptid, $wrongonly);
        foreach ($response['data']['questions'] as $q) {
            $slot = (int) $q['slot'];
            $qa = $attemptobj->get_question_attempt($slot);
            $class = $options->correctness ? $qa->get_state()->get_feedback_class() : 'unknown';
            if ($wrongonly && !in_array($class, ['incorrect', 'partiallycorrect'], true)) {
                continue;
            }
            $text = '';
            if ($options->attempt) {
                $question = $qa->get_question(false);
                $text = compat::text($question->format_questiontext($qa), 800);
            }
            $base['questions'][] = [
                'slot' => $slot,
                'number' => (string) ($q['questionnumber'] ?? $q['number'] ?? $slot),
                'type' => $q['type'],
                'state' => $class,
                'mark' => $marksvisible && isset($q['mark']) ? (string) $q['mark'] : '',
                'maxmark' => $marksvisible && isset($q['maxmark']) ? (float) $q['maxmark'] : null,
                'question' => $text,
                'yourAnswer' => $options->correctness ? compat::text($qa->get_response_summary(), 300) : '',
                // General feedback often states the answer, so it goes only where a reveal is allowed.
                'feedback' => compat::text(self::feedback(
                    $q['html'],
                    $options->feedback && $options->correctness,
                    $options->generalfeedback && in_array(6, $base['allowedrungs'], true) && $options->rightanswer
                ), 600),
                'rightAnswer' => in_array(6, $base['allowedrungs'], true) && $options->rightanswer
                    ? compat::text($qa->get_right_answer_summary(), 300) : '',
                'topic' => self::topic($qa, $resources[$slot] ?? []),
                'resources' => $resources[$slot] ?? [],
            ];
        }
        return $base;
    }

    /**
     * Specific and general feedback only. Never the right answer, the number of parts correct or hints, which Moodle
     * renders in the same outcome block.
     *
     * @param string $html Rendered question HTML from mod_quiz_get_attempt_review.
     * @param bool $specific
     * @param bool $general
     * @return string HTML
     */
    public static function feedback(string $html, bool $specific, bool $general): string {
        if ((!$specific && !$general) || trim($html) === '') {
            return '';
        }
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($doc);
        $parts = [];
        $classes = array_filter(['specificfeedback' => $specific, 'generalfeedback' => $general]);
        foreach (array_keys($classes) as $class) {
            $nodes = $xpath->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' $class ')]");
            foreach ($nodes as $node) {
                foreach (['rightanswer', 'numpartscorrect', 'im-feedback', 'hint'] as $strip) {
                    foreach (
                        iterator_to_array($xpath->query(
                            ".//*[contains(concat(' ', normalize-space(@class), ' '), ' $strip ')]",
                            $node
                        )) as $bad
                    ) {
                        $bad->parentNode->removeChild($bad);
                    }
                }
                $parts[] = $doc->saveHTML($node);
            }
        }
        return implode("\n", $parts);
    }

    /**
     * The learner's latest finished attempt on a quiz, or 0.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return int
     */
    public static function latest_attempt(\cm_info $cm, int $userid): int {
        global $DB;
        return (int) $DB->get_field_sql("SELECT MAX(id) FROM {quiz_attempts}
            WHERE quiz = ? AND userid = ? AND state = 'finished' AND preview = 0", [$cm->instance, $userid]);
    }

    /**
     * Is the learner's grade for this activity visible to them in the gradebook?
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return bool
     */
    public static function grade_visible(\cm_info $cm, int $userid): bool {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $context = \context_course::instance($cm->course);
        if (has_capability('moodle/grade:viewhidden', $context, $userid)) {
            return true;
        }
        $item = \grade_item::fetch(['courseid' => $cm->course, 'itemtype' => 'mod', 'itemmodule' => $cm->modname,
            'iteminstance' => $cm->instance, 'itemnumber' => 0]);
        if (!$item) {
            return true;
        }
        if ($item->is_hidden()) {
            return false;
        }
        $grade = \grade_grade::fetch(['itemid' => $item->id, 'userid' => $userid]);
        return !$grade || !$grade->is_hidden();
    }

    /**
     * An open attempt on a quiz in the course that locks coaching: policy Off or Hints only.
     *
     * The in-Moodle chat and the connector's review services refuse while one is open, whatever the learner says.
     *
     * @param int $courseid
     * @param int $userid
     * @return string|null The quiz name, or null when nothing is locked.
     */
    public static function exam_lock(int $courseid, int $userid): ?string {
        global $DB;
        $quizids = $DB->get_fieldset_sql(
            "SELECT DISTINCT qa.quiz FROM {quiz_attempts} qa JOIN {quiz} q ON q.id = qa.quiz
            WHERE q.course = ? AND qa.userid = ? AND qa.preview = 0 AND qa.state IN ('inprogress', 'overdue')",
            [$courseid, $userid]
        );
        if (!$quizids) {
            return null;
        }
        $modinfo = get_fast_modinfo($courseid, $userid);
        foreach ($quizids as $quizid) {
            $cm = $modinfo->get_instances_of('quiz')[$quizid] ?? null;
            if ($cm && in_array(policy::get_for_cm($cm), [policy::OFF, policy::HINTS], true)) {
                return $cm->get_formatted_name();
            }
        }
        return null;
    }

    /**
     * Pull one part of the rendered question HTML as text.
     *
     * @param string $html
     * @param string $class
     * @param bool $raw Return HTML rather than text.
     * @return string
     */
    protected static function section(string $html, string $class, bool $raw = false): string {
        if (
            !preg_match('/<div class="' . preg_quote($class, '/') . '[^"]*"[^>]*>(.*?)<\/div>\s*(<\/div>|<div class="(?!' .
                preg_quote($class, '/') . '))/s', $html, $m)
        ) {
            return '';
        }
        return $raw ? $m[1] : compat::text($m[1], 800);
    }

    /**
     * A short topic for a question: the mapped resource label, else the first tag, else the question name.
     *
     * @param \question_attempt $qa
     * @param array $resources
     * @return string
     */
    protected static function topic($qa, array $resources): string {
        if ($resources) {
            return $resources[0]['label'];
        }
        $tags = \core_tag_tag::get_item_tags_array('core_question', 'question', $qa->get_question_id());
        if ($tags) {
            return reset($tags);
        }
        return format_string($qa->get_question(false)->name);
    }
}
