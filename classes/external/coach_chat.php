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

namespace local_lmslabs_coach\external;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../externallib_compat.php');

use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_lmslabs_coach\ai\coach_engine;
use local_lmslabs_coach\local\choices;
use local_lmslabs_coach\local\journey;
use local_lmslabs_coach\local\learning_skills;

/**
 * Send a message to the in-Moodle coach and get its reply.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class coach_chat extends api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            // Raw, so a learner can ask about "<br>" or "x < y": it is only ever shown escaped, and sent to Claude as text.
            'message' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW — escaped on output.
                'Message; ignored when a choice card was tapped'
            ),
            'reset' => new external_value(PARAM_BOOL, 'Start a new conversation', VALUE_DEFAULT, false),
            'mode' => new external_value(PARAM_ALPHA, 'Learning mode: coach, guide, explain, quiz or reflect. Empty keeps '
                . 'the current one.', VALUE_DEFAULT, ''),
            'setid' => new external_value(PARAM_ALPHANUMEXT, 'The choice set a card was tapped in', VALUE_DEFAULT, ''),
            'choiceids' => new external_multiple_structure(
                new external_value(PARAM_ALPHANUMEXT, 'Choice id'),
                'The choices tapped (one, or several in a multi choice set)',
                VALUE_DEFAULT,
                []
            ),
            'practiceright' => new external_value(
                PARAM_INT,
                'Practice round finished: questions right; -1 for none',
                VALUE_DEFAULT,
                -1
            ),
        ]);
    }

    /**
     * Send a message to the in-Moodle coach and get its reply.
     *
     * A tap on a choice card sends the set and choice ids, never text: the words the coach hears are the ones it
     * offered, looked up in the session. The coach's own cards (welcome, reminders) are answered here without AI.
     *
     * @param mixed $courseid Course id
     * @param mixed $message Message
     * @param mixed $reset Start a new conversation
     * @param mixed $mode Learning mode
     * @param mixed $setid Choice set tapped
     * @param mixed $choiceids Choices tapped
     * @param mixed $practiceright Practice score
     * @return array
     */
    public static function execute(
        $courseid,
        $message,
        $reset = false,
        $mode = '',
        $setid = '',
        $choiceids = [],
        $practiceright = -1
    ): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid,
            'message' => $message,
            'reset' => $reset,
            'mode' => $mode,
            'setid' => $setid,
            'choiceids' => $choiceids,
            'practiceright' => $practiceright,
        ]);
        if ($params['mode'] !== '' && !learning_skills::valid_mode($params['mode'])) {
            throw new \invalid_parameter_exception('Unknown learning mode');
        }
        global $USER;
        $userid = (int) $USER->id;
        $course = self::learner_course($params['courseid']);
        $courseid = (int) $course->id;
        if ($params['reset']) {
            coach_engine::reset($courseid);
        }
        $context = \context_course::instance($courseid);

        // A tap: check it against what was really offered, and use the coach's own words for it.
        $text = \core_text::substr(trim($params['message']), 0, 4000);
        $picked = null;
        if ($params['setid'] !== '') {
            $tap = choices::resolve($courseid, $params['setid'], $params['choiceids']);
            if (!$tap) {
                throw new \invalid_parameter_exception('That choice is not available any more');
            }
            [$set, $picked, $text] = $tap;
            $action = $picked[0]['action'];
            if ($action === 'link') {
                throw new \invalid_parameter_exception('That choice is a link');
            }
            if ($action === 'welcome' || $action === 'dismiss') {
                journey::set_welcomed($userid);
                if ($action === 'dismiss') {
                    return self::local($course, get_string('coach_welcome_later', 'local_lmslabs_coach'), null, '');
                }
                return self::local(
                    $course,
                    get_string('coach_welcome_go', 'local_lmslabs_coach'),
                    choices::time_picker(),
                    'time'
                );
            }
            if ($action === 'checkin') {
                $days = (int) substr($picked[0]['id'], -1);
                $when = journey::set_checkin($userid, $courseid, $days);
                journey::set_stage($courseid, 'wrapup');
                $reply = $when
                    ? get_string('coach_checkin_set', 'local_lmslabs_coach', userdate(
                        $when,
                        get_string('strftimedaytime', 'langconfig'),
                        \core_date::get_user_timezone($USER)
                    ))
                    : get_string('coach_checkin_none', 'local_lmslabs_coach');
                return self::local($course, $reply, null, '');
            }
        } else if ($params['practiceright'] < 0 && $text === '') {
            throw new \invalid_parameter_exception('Empty message');
        }

        // Remember the learning mode the learner picked even when the turn below is locked or capped, so the panel
        // shows what they chose. A mode only changes how the coach teaches; it never unlocks anything.
        if ($params['mode'] !== '' && learning_skills::enabled()) {
            learning_skills::set_session_mode($courseid, $params['mode']);
        }
        // Exam lock is enforced here, not left to the prompt: no model call while a locked quiz attempt is open.
        if ($quizname = \local_lmslabs_coach\local\review::exam_lock($courseid, $userid)) {
            return self::local($course, get_string('coach_examlock', 'local_lmslabs_coach', $quizname), null, '');
        }
        if (\local_lmslabs_coach\ai\usage::capped($userid)) {
            return self::local($course, get_string('coach_dailycap', 'local_lmslabs_coach'), null, '');
        }
        // Reserve this message before the call, so parallel chats can't go over the cap; tokens are added after.
        $client = \local_lmslabs_coach\ai\factory::client();
        if (!$client) {
            throw new \moodle_exception('noaisource', 'local_lmslabs_coach');
        }
        $engine = new coach_engine($client, $course, $userid);
        if ($params['practiceright'] >= 0 && $params['setid'] === '') {
            $text = $engine->practice_result($params['practiceright']);
            if ($text === null) {
                throw new \invalid_parameter_exception('No practice round to report');
            }
        }
        \local_lmslabs_coach\ai\usage::record($userid, 0);
        try {
            $result = $engine->chat($text, $params['mode'], $picked !== null);
        } catch (\Throwable $e) {
            // A failed call (AI down, network, bad key) shouldn't use up one of the learner's messages.
            \local_lmslabs_coach\ai\usage::refund($userid);
            if ($e instanceof \moodle_exception && $e->errorcode === 'aierror') {
                // Admins see the details in Moodle's logs; the learner gets a plain message, never the provider's text.
                \local_lmslabs_coach\event\ai_request_failed::create([
                    'context' => \context_course::instance($courseid),
                    'other' => ['status' => (int) ($e->a->status ?? 0), 'source' => $client->source(),
                        'message' => \core_text::substr((string) ($e->a->message ?? ''), 0, 200)],
                ])->trigger();
                throw new \moodle_exception('coach_unavailable', 'local_lmslabs_coach');
            }
            throw $e;
        }

        // Cards that go with the reply: the coach's choices, practice, or the wrap-up. After the confidence check the
        // coach's own reminder choices follow, unless the coach offered its own.
        $cards = '';
        $setid = $result['setid'];
        $ok = $result['turnid'] !== '';
        if ($ok && $result['practice']) {
            $cards .= \local_lmslabs_coach\output\journey_cards::practice($result['practice']);
        }
        if ($ok && $result['wrapup']) {
            $cards .= \local_lmslabs_coach\output\journey_cards::wrapup(journey::wrapup($course, $userid));
            if (!$setid) {
                $setid = choices::remember($courseid, choices::confidence(), 'confidence');
                $cards .= choices::render(choices::confidence(), $setid);
            }
        }
        if ($ok && !$setid && $params['setid'] === 'confidence') {
            $setid = choices::remember($courseid, choices::reminders($userid), 'reminders');
            $cards .= choices::render(choices::reminders($userid), $setid);
        } else if ($ok && $result['choices']) {
            $cards .= choices::render($result['choices'], $setid);
        }
        return [
            'reply' => $result['reply'],
            'html' => \local_lmslabs_coach\output\reply::html($result['reply'], $context),
            'source' => $result['source'],
            'turnid' => $result['turnid'] ?? '',
            'aigenerated' => ($result['turnid'] ?? '') !== '',
            'mode' => $result['mode'],
            'you' => $picked ? s($text) : '',
            'cardhtml' => $cards,
            'setid' => $setid,
            'stage' => journey::stage($courseid, $userid),
        ];
    }

    /**
     * A reply the coach gives itself, without AI: the welcome, a booked check-in, the exam lock or the daily cap.
     *
     * @param \stdClass $course
     * @param string $reply
     * @param array|null $set Choice cards to show with it.
     * @param string $setid Fixed id for the set.
     * @return array
     */
    protected static function local(\stdClass $course, string $reply, ?array $set, string $setid): array {
        global $USER;
        $courseid = (int) $course->id;
        $cards = '';
        if ($set) {
            $setid = choices::remember($courseid, $set, $setid);
            $cards = choices::render($set, $setid);
        }
        return ['reply' => $reply, 'html' => \local_lmslabs_coach\output\reply::html(
            $reply,
            \context_course::instance($courseid)
        ), 'source' => 'moodle', 'turnid' => '', 'aigenerated' => false,
            'mode' => learning_skills::session_mode($courseid), 'you' => '', 'cardhtml' => $cards,
            'setid' => $set ? $setid : '', 'stage' => journey::stage($courseid, (int) $USER->id)];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'reply' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW — Markdown returned to the page.
                'Reply as Markdown'
            ),
            'html' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW — HTML built and cleaned by the plugin.
                'Reply as HTML'
            ),
            'source' => new external_value(PARAM_ALPHA, 'AI source used'),
            'turnid' => new external_value(PARAM_ALPHANUM, 'Id of this reply, for reporting it; empty if not written by AI'),
            'aigenerated' => new external_value(PARAM_BOOL, 'True when an AI wrote the reply (EU AI Act Art. 50)'),
            'mode' => new external_value(PARAM_ALPHA, 'Learning mode now in use'),
            'you' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW — already escaped.
                'What the learner said by tapping, escaped; empty when they typed'
            ),
            'cardhtml' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW — HTML from plugin templates.
                'Cards to show under the reply: choices, practice, wrap-up'
            ),
            'setid' => new external_value(PARAM_ALPHANUMEXT, 'The choice set shown, for the next tap'),
            'stage' => new external_value(PARAM_ALPHA, 'Step of the journey: welcome, today, doit or wrapup'),
        ]);
    }
}
