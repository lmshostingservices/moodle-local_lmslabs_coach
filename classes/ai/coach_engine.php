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

namespace local_lmslabs_coach\ai;

use local_lmslabs_coach\local\aiact;
use local_lmslabs_coach\local\choices;
use local_lmslabs_coach\local\coach_log;
use local_lmslabs_coach\local\journey;
use local_lmslabs_coach\local\learning_skills;
use local_lmslabs_coach\local\outcomes;
use local_lmslabs_coach\local\review;
use local_lmslabs_coach\local\skills;
use local_lmslabs_coach\local\snapshot;

/**
 * The in-Moodle coach: a tool-calling loop over the learner's own data, for learners without a Claude account.
 *
 * The conversation lives only in the learner's Moodle session. It is never written to the database.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class coach_engine {
    /** @var int Tool round trips per reply. */
    const MAX_TOOL_ROUNDS = 4;
    /** @var int Messages kept in the session. */
    const MAX_HISTORY = 12;

    /** @var client */
    protected $client;
    /** @var \stdClass */
    protected $course;
    /** @var int */
    protected $userid;
    /** @var int[] */
    protected $cmids = [];
    /** @var int[] Help-ladder rungs used this turn. */
    protected $rungs = [];
    /** @var array<int, int[]> Allowed rungs per attempt reviewed this turn. */
    protected $allowed = [];
    /** @var string Learning mode for this turn, one of learning_skills::MODES. */
    protected $mode = learning_skills::MODE_COACH;
    /** @var array|null Choice cards offered with this reply (the last offer_choices call wins). */
    protected $choices = null;
    /** @var array|null Practice questions shown with this reply. */
    protected $practice = null;
    /** @var bool The coach asked for the wrap-up card. */
    protected $wrapup = false;
    /** @var bool The learner tapped a card for this message instead of typing. */
    protected $tapped = false;
    /** @var string A practice round the learner just finished, "topic: right/total", for the coaching log. */
    protected $practiced = '';

    /**
     * Constructor.
     *
     * @param client $client
     * @param \stdClass $course
     * @param int $userid
     */
    public function __construct(client $client, \stdClass $course, int $userid) {
        $this->client = $client;
        $this->course = $course;
        $this->userid = $userid;
    }

    /**
     * Send the learner's message and return the coach's reply.
     *
     * @param string $message
     * @param string $mode Learning mode; empty keeps the mode already picked in this conversation.
     * @param bool $tapped The message came from a choice card the learner tapped.
     * @return array reply (markdown), source, turnid, mode, choices (set and setid), practice, wrapup, stage
     */
    public function chat(string $message, string $mode = '', bool $tapped = false): array {
        $this->tapped = $tapped;
        if (!journey::welcomed($this->userid)) {
            // Typing straight away is a fine way to start too: the welcome has done its job.
            journey::set_welcomed($this->userid);
        }
        if ($tapped === false && $this->practiced !== '') {
            $this->tapped = true;
        }
        global $SESSION;
        if ($mode !== '') {
            learning_skills::set_session_mode((int) $this->course->id, $mode);
        }
        $this->mode = learning_skills::enabled() ? learning_skills::session_mode((int) $this->course->id)
            : learning_skills::MODE_COACH;
        $key = 'local_lmslabs_coach_chat_' . $this->course->id;
        // History holds plain text turns only (no tool results or thinking), so it stays small and can be trimmed safely.
        $history = $SESSION->$key ?? [];
        $isnew = !$history;
        $messages = [];
        foreach ($history as $turn) {
            [$usertext, $assistanttext] = $turn;
            $messages[] = ['role' => 'user', 'content' => $usertext];
            $messages[] = ['role' => 'assistant', 'content' => $assistanttext];
        }
        $messages[] = ['role' => 'user', 'content' => $message];
        $tokens = 0;
        $model = '';

        $reply = '';
        for ($round = 0; $round <= self::MAX_TOOL_ROUNDS; $round++) {
            $response = $this->client->send($this->request($messages), $this->userid);
            $tokens += (int) ($response['usage']['input_tokens'] ?? 0) + (int) ($response['usage']['output_tokens'] ?? 0);
            $model = (string) ($response['model'] ?? $model);
            // A malformed answer (no content list) ends the turn quietly instead of raising warnings.
            $content = is_array($response['content'] ?? null) ? $response['content'] : [];
            $messages[] = ['role' => 'assistant', 'content' => $content];
            if (($response['stop_reason'] ?? '') === 'refusal') {
                $reply = get_string('coach_refusal', 'local_lmslabs_coach');
                break;
            }
            if (($response['stop_reason'] ?? '') !== 'tool_use') {
                foreach ($content as $block) {
                    if (($block['type'] ?? '') === 'text') {
                        $reply .= (string) ($block['text'] ?? '');
                    }
                }
                break;
            }
            $results = [];
            foreach ($content as $block) {
                if (($block['type'] ?? '') !== 'tool_use' || empty($block['id']) || empty($block['name'])) {
                    continue;
                }
                try {
                    $output = $this->run_tool($block['name'], (array) ($block['input'] ?? []));
                    $results[] = ['type' => 'tool_result', 'tool_use_id' => $block['id'],
                        'content' => json_encode($output, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
                } catch (\Throwable $e) {
                    $results[] = ['type' => 'tool_result', 'tool_use_id' => $block['id'], 'is_error' => true,
                        'content' => $e->getMessage()];
                }
            }
            if (!$results) {
                break;
            }
            $messages[] = ['role' => 'user', 'content' => $results];
        }

        $turnid = '';
        $setid = '';
        if ($reply !== '' && $this->choices) {
            $setid = choices::remember((int) $this->course->id, $this->choices);
            if ($this->choices['stage'] !== '') {
                journey::set_stage((int) $this->course->id, $this->choices['stage']);
            }
        }
        if ($reply !== '' && $this->practice) {
            // Remember the round, so the score the learner sends back is checked against how many questions there were.
            $SESSION->{'local_lmslabs_coach_practice_' . $this->course->id} = ['topic' => $this->practice['topic'],
                'total' => count($this->practice['questions'])];
        }
        if ($reply !== '' && $this->wrapup) {
            journey::set_stage((int) $this->course->id, 'wrapup');
        }
        if ($reply !== '') {
            // Each turn keeps an id, the model that wrote it and the AI source, so a learner can report it (EU AI Act).
            // The cards shown with it are kept too, so the conversation looks the same after moving between pages.
            $turnid = random_string(16);
            $extras = ['choices' => $setid ? $this->choices : null, 'setid' => $setid, 'practice' => $this->practice,
                'wrapup' => $this->wrapup];
            $history[] = [$message, $reply, $turnid, $model ?: aiact::model(), $this->client->source(), $extras];
            $SESSION->$key = array_slice($history, -self::MAX_HISTORY);
            // The learner practised a learning habit: count it once for today. Counting, never judging.
            if (learning_skills::enabled() && ($habit = learning_skills::habit_for_mode($this->mode))) {
                learning_skills::record($this->userid, (int) $this->course->id, $habit);
            }
        }
        usage::add_tokens($this->userid, $tokens);
        $this->log_session($isnew);
        $ok = $reply !== '';
        return ['reply' => $reply ?: get_string('coach_noreply', 'local_lmslabs_coach'), 'source' => $this->client->source(),
            'turnid' => $turnid, 'mode' => $this->mode, 'choices' => $ok && $setid ? $this->choices : null, 'setid' => $setid,
            'practice' => $ok ? $this->practice : null, 'wrapup' => $ok && $this->wrapup,
            'stage' => journey::stage((int) $this->course->id, $this->userid)];
    }

    /**
     * Forget the conversation.
     *
     * @param int $courseid
     * @return void
     */
    public static function reset(int $courseid): void {
        global $SESSION;
        $key = 'local_lmslabs_coach_chat_' . $courseid;
        $logkey = 'local_lmslabs_coach_log_' . $courseid;
        $modekey = 'local_lmslabs_coach_mode_' . $courseid;
        $setskey = 'local_lmslabs_coach_sets_' . $courseid;
        unset(
            $SESSION->$key,
            $SESSION->$logkey,
            $SESSION->$modekey,
            $SESSION->$setskey,
            $SESSION->{'local_lmslabs_coach_practice_' . $courseid}
        );
        journey::reset($courseid);
    }

    /**
     * Build a Messages API request.
     *
     * @param array $messages
     * @return array
     */
    protected function request(array $messages): array {
        $system = [['type' => 'text', 'text' => prompt::system() . "\n\nToday is " . userdate(
            time(),
            get_string('strftimedaydate', 'langconfig')
        ) . '.', 'cache_control' => ['type' => 'ephemeral']]];
        // The mode goes after the cached rules, so switching modes keeps the cache and the rules always come first.
        if ($modetext = prompt::mode($this->mode)) {
            $system[] = ['type' => 'text', 'text' => $modetext];
        }
        // How this learner likes material shown: fixed sentences from their own choices, never free text.
        $system[] = ['type' => 'text', 'text' => 'How this learner likes to learn (their own choice): '
            . \local_lmslabs_coach\local\learning_style::guidance(\local_lmslabs_coach\local\learning_style::get($this->userid))];
        $request = [
            'model' => (string) get_config('local_lmslabs_coach', 'model') ?: 'claude-opus-5-5',
            'max_tokens' => 4000,
            'thinking' => ['type' => 'adaptive'],
            'output_config' => ['effort' => (string) get_config('local_lmslabs_coach', 'effort') ?: 'medium'],
            'system' => $system,
            'tools' => prompt::tools(),
            'messages' => $messages,
        ];
        if (get_config('local_lmslabs_coach', 'fallbacks') !== '0') {
            $request['fallbacks'] = 'default';
        }
        return $request;
    }

    /**
     * Run one tool as the learner.
     *
     * @param string $name
     * @param array $input
     * @return array
     */
    protected function run_tool(string $name, array $input): array {
        switch ($name) {
            case 'get_snapshot':
                return (new snapshot($this->course, $this->userid))->build();
            case 'get_course_map':
                return (new snapshot($this->course, $this->userid))->course_map();
            case 'get_learning_outcomes':
                return outcomes::for_user($this->course, $this->userid);
            case 'find_courses_for_skill':
                return skills::search($this->userid, (string) ($input['query'] ?? ''), 6);
            case 'get_resume_point':
                $point = (new snapshot($this->course, $this->userid))->resume_point();
                if ($point) {
                    $this->cmids[] = $point['cmid'];
                }
                return $point ?? ['none' => true];
            case 'get_attempt_review':
                $attemptid = (int) ($input['attemptid'] ?? 0);
                if (!$this->owns_attempt($attemptid)) {
                    throw new \moodle_exception('nopermissions', 'error', '', 'review this attempt');
                }
                $review = review::attempt($attemptid);
                $this->cmids[] = $review['cmid'];
                $this->allowed[$attemptid] = $review['locked'] ? [] : array_map('intval', $review['allowedrungs']);
                return $review;
            case 'get_activity_content':
                $cmid = (int) ($input['cmid'] ?? 0);
                $modinfo = get_fast_modinfo($this->course, $this->userid);
                $cms = $modinfo->get_cms();
                if (!isset($cms[$cmid])) {
                    throw new \moodle_exception('invalidcoursemodule', 'error');
                }
                $this->cmids[] = $cmid;
                return \local_lmslabs_coach\local\material::part($cms[$cmid], $this->userid, (int) ($input['part'] ?? 0));
            case 'note_help_rung':
                $attemptid = (int) ($input['attemptid'] ?? 0);
                $rung = (int) ($input['rung'] ?? 0);
                if (!isset($this->allowed[$attemptid])) {
                    throw new \moodle_exception('nopermissions', 'error', '', 'call get_attempt_review for this attempt first');
                }
                if (!in_array($rung, $this->allowed[$attemptid], true)) {
                    throw new \moodle_exception('nopermissions', 'error', '', 'rung ' . $rung . ' is not allowed for this attempt');
                }
                $this->rungs[] = $rung;
                return ['ok' => true];
            case 'offer_choices':
                $attemptid = (int) ($input['attemptid'] ?? 0);
                $set = choices::clean(
                    $input,
                    $attemptid ? ($this->allowed[$attemptid] ?? []) : null,
                    $this->course,
                    $this->userid
                );
                if (!$set) {
                    throw new \invalid_parameter_exception('Offer 2 to 6 choices, each with a label, at least one not locked');
                }
                $this->choices = $set;
                return ['shown' => count($set['choices']), 'locked' => array_values(array_map(
                    fn($c) => $c['id'],
                    array_filter($set['choices'], fn($c) => $c['locked'])
                )),
                    'note' => 'The learner sees these as cards under your reply. Keep your text to one short line before them.'];
            case 'show_practice':
                $practice = choices::practice($input);
                if (!$practice) {
                    throw new \invalid_parameter_exception('Each question needs text, 2 to 5 different options and the index of '
                        . 'the right one');
                }
                $this->practice = $practice;
                return ['shown' => count($practice['questions'])];
            case 'show_wrap_up':
                $this->wrapup = true;
                return ['shown' => true, 'note' => 'The card shows today\'s work, progress, any new milestone, a confidence '
                    . 'check and when to check in next. Keep your text to one or two lines.'];
        }
        throw new \coding_exception('Unknown tool ' . $name);
    }

    /**
     * The learner finished a practice round on the answer cards. Checked against the round the coach really showed;
     * only the topic and the score go to the coaching log, never the answers.
     *
     * @param int $right Questions answered right.
     * @return string|null What the learner says to the coach, or null when there is no round to report.
     */
    public function practice_result(int $right): ?string {
        global $SESSION;
        $key = 'local_lmslabs_coach_practice_' . $this->course->id;
        $round = $SESSION->$key ?? null;
        if (!$round || $right < 0 || $right > $round['total']) {
            return null;
        }
        unset($SESSION->$key);
        $topic = $round['topic'] !== '' ? $round['topic'] : get_string('practice_title', 'local_lmslabs_coach');
        $this->practiced = "{$topic}: {$right}/{$round['total']}";
        return get_string('practice_summary', 'local_lmslabs_coach', ['topic' => $topic, 'right' => $right,
            'total' => $round['total']]);
    }

    /**
     * Keep one coaching log row per conversation: activities touched, help rungs used and minutes so far.
     *
     * @param bool $isnew First message of a conversation
     * @return void
     */
    protected function log_session(bool $isnew): void {
        global $SESSION;
        $logkey = 'local_lmslabs_coach_log_' . $this->course->id;
        $state = $SESSION->$logkey ?? null;
        if ($isnew || !$state) {
            $state = ['id' => 0, 'start' => time(), 'cmids' => [], 'rungs' => []];
        }
        $state['cmids'] = array_values(array_unique(array_merge($state['cmids'], $this->cmids)));
        $state['rungs'] = array_values(array_unique(array_merge($state['rungs'], $this->rungs)));
        // How the learner answered: a tapped card or typed text. Counts only, for the choice cards' own health check.
        $state['taps'] = ($state['taps'] ?? 0) + ($this->tapped ? 1 : 0);
        $state['typed'] = ($state['typed'] ?? 0) + ($this->tapped ? 0 : 1);
        $state['practice'] = $state['practice'] ?? [];
        if ($this->practiced !== '') {
            $state['practice'][] = $this->practiced;
        }
        // Time between the first and the latest message, at least one minute, capped like log_session.
        $minutes = (int) max(1, min(180, ceil((time() - $state['start']) / 60)));
        if (
            $state['id'] && coach_log::update(
                (int) $state['id'],
                $this->userid,
                $state['cmids'],
                $state['rungs'],
                $minutes,
                $state['taps'],
                $state['typed'],
                $state['practice']
            )
        ) {
            $SESSION->$logkey = $state;
            return;
        }
        $state['id'] = coach_log::record(
            $this->userid,
            (int) $this->course->id,
            $state['cmids'],
            $state['rungs'],
            $minutes,
            'moodle',
            $state['taps'],
            $state['typed'],
            $state['practice']
        );
        $SESSION->$logkey = $state;
    }

    /**
     * The attempt belongs to the learner and this course.
     *
     * @param int $attemptid
     * @return bool
     */
    protected function owns_attempt(int $attemptid): bool {
        global $DB;
        return $DB->record_exists_sql('SELECT 1 FROM {quiz_attempts} qa JOIN {quiz} q ON q.id = qa.quiz
            WHERE qa.id = ? AND qa.userid = ? AND q.course = ?', [$attemptid, $this->userid, $this->course->id]);
    }
}
