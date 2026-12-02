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
use core_external\external_single_structure;
use core_external\external_value;
use local_lmslabs_coach\local\choices;
use local_lmslabs_coach\local\journey;
use local_lmslabs_coach\output\journey_cards;

/**
 * The coach panel's side doors and wrap-up, as HTML: progress (ring and outcome tiles), find a skill, and the wrap-up
 * card with its confidence check. No AI is used.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_coach_view extends api {
    /** @var string[] Views. */
    const VIEWS = ['progress', 'skills', 'wrapup', 'start'];

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'view' => new external_value(PARAM_ALPHA, 'progress, skills, wrapup, or start (a new conversation)'),
            'query' => new external_value(PARAM_TEXT, 'Skill to find (skills view)', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Render one view.
     *
     * @param mixed $courseid
     * @param mixed $view
     * @param mixed $query
     * @return array
     */
    public static function execute($courseid, $view, $query = ''): array {
        global $USER;
        $params = self::validate_parameters(
            self::execute_parameters(),
            ['courseid' => $courseid, 'view' => $view, 'query' => $query]
        );
        if (!in_array($params['view'], self::VIEWS, true)) {
            throw new \invalid_parameter_exception('Unknown view');
        }
        $userid = (int) $USER->id;
        $course = self::learner_course($params['courseid'], true);
        $courseid = (int) $course->id;
        $setid = '';
        $hello = '';
        switch ($params['view']) {
            case 'progress':
                $html = journey_cards::progress($course, $userid);
                break;
            case 'skills':
                $html = journey_cards::skills($userid, \core_text::substr(trim($params['query']), 0, 120));
                break;
            case 'start':
                // New chat: forget the conversation and open with the welcome or the time picker again.
                \local_lmslabs_coach\ai\coach_engine::reset($courseid);
                $start = \local_lmslabs_coach\output\panel::journey($courseid, $userid);
                [$hello, $html] = [$start['hello'], $start['starthtml']];
                break;
            default:
                journey::set_welcomed($userid);
                $html = journey_cards::wrapup(journey::wrapup($course, $userid));
                $setid = choices::remember($courseid, choices::confidence(), 'confidence');
                $html .= choices::render(choices::confidence(), $setid);
                journey::set_stage($courseid, 'wrapup');
        }
        return ['html' => $html, 'setid' => $setid, 'hello' => $hello, 'stage' => journey::stage($courseid, $userid)];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'html' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW — HTML from plugin templates.
                'The view'
            ),
            'setid' => new external_value(PARAM_ALPHANUMEXT, 'Choice set shown in the view, if any'),
            'hello' => new external_value(PARAM_TEXT, 'The coach\'s opening line (start only)'),
            'stage' => new external_value(PARAM_ALPHA, 'Step of the journey'),
        ]);
    }
}
