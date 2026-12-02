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

use core_external\external_api;
use core_external\external_single_structure;
use core_external\external_value;
use local_lmslabs_coach\licensing\licence;

/**
 * Shared checks for the Completion Coach web services.
 *
 * Complex results (the snapshot, cohort views) are returned as a versioned JSON document in a single "json" field so
 * the connector and the coach can evolve without breaking older Moodle sites. Schemas are in docs/snapshot.md.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class api extends external_api {
    /**
     * Validate a course for a learner using the coach, and the plan.
     *
     * @param int $courseid
     * @param bool $allowpaused Allow while an admin has paused AI (the learner reading their own saved data).
     * @return \stdClass
     */
    protected static function learner_course(int $courseid, bool $allowpaused = false): \stdClass {
        global $USER;
        $course = get_course($courseid);
        $context = \context_course::instance($courseid);
        self::validate_context($context);
        require_capability('local/lmslabs_coach:usecoach', $context);
        licence::require_feature('coach');
        self::require_own_ai_allowed();
        if (!$allowpaused) {
            // EU AI Act human oversight: one switch stops every AI feature for learners, in Moodle and in Claude.
            \local_lmslabs_coach\local\aiact::require_not_paused();
        }
        if (!licence::course_allowed($courseid) || !\local_lmslabs_coach\local\nudges::course_enabled($courseid)) {
            throw new \moodle_exception('coursenotenabled', 'local_lmslabs_coach');
        }
        \local_lmslabs_coach\licensing\seats::admit((int) $USER->id);
        return $course;
    }

    /**
     * A learner using the coach outside one course (skill search): the plan allows it and they can use the coach in
     * at least one course where it is switched on.
     *
     * @return void
     */
    protected static function coach_user(): void {
        global $USER;
        self::validate_context(\context_system::instance());
        licence::require_feature('coach');
        self::require_own_ai_allowed();
        foreach (enrol_get_my_courses(['id']) as $course) {
            if (
                has_capability('local/lmslabs_coach:usecoach', \context_course::instance($course->id))
                    && licence::course_allowed((int) $course->id)
                    && \local_lmslabs_coach\local\nudges::course_enabled((int) $course->id)
            ) {
                \local_lmslabs_coach\licensing\seats::admit((int) $USER->id);
                return;
            }
        }
        throw new \moodle_exception('coursenotenabled', 'local_lmslabs_coach');
    }

    /**
     * Validate a course for a trainer view.
     *
     * @param int $courseid
     * @param string $capability
     * @param string $feature
     * @return \stdClass
     */
    protected static function trainer_course(
        int $courseid,
        string $capability = 'local/lmslabs_coach:viewcohort',
        string $feature = 'trainer'
    ): \stdClass {
        $course = get_course($courseid);
        $context = \context_course::instance($courseid);
        self::validate_context($context);
        require_capability($capability, $context);
        licence::require_feature($feature);
        self::require_own_ai_allowed();
        return $course;
    }

    /**
     * Every coach web service validates its context through here, so switching off "Connect your own AI app" stops
     * every call from a person's AI app, not only the course ones. The nudge worker's service account is exempt.
     *
     * @param \context $context
     * @return void
     */
    public static function validate_context($context) {
        parent::validate_context($context);
        if (!in_array(static::class, [get_nudge_candidates::class, send_nudge::class], true)) {
            self::require_own_ai_allowed();
        }
    }

    /**
     * Calls from a person's own AI app (web service requests with their OAuth token) stop when the admin switches off
     * "Connect your own AI app". Calls from Moodle pages (AJAX) are not affected.
     *
     * @return void
     */
    protected static function require_own_ai_allowed(): void {
        if (defined('WS_SERVER') && WS_SERVER && !\local_lmslabs_coach\local\ai_apps::enabled()) {
            throw new \moodle_exception('ownai_off_error', 'local_lmslabs_coach');
        }
    }

    /**
     * The learner a call is about: the caller, or (for trainers and the nudge worker) another enrolled learner.
     *
     * @param \stdClass $course
     * @param int $userid
     * @return int
     */
    protected static function target_user(\stdClass $course, int $userid): int {
        global $USER;
        if (!$userid || $userid == $USER->id) {
            return (int) $USER->id;
        }
        $context = \context_course::instance($course->id);
        if (
            !has_capability('local/lmslabs_coach:viewcohort', $context)
                && !has_capability('local/lmslabs_coach:nudge', \context_system::instance())
        ) {
            throw new \required_capability_exception($context, 'local/lmslabs_coach:viewcohort', 'nopermissions', '');
        }
        if (has_capability('local/lmslabs_coach:viewcohort', $context)) {
            \local_lmslabs_coach\local\access::require_learner($course, $userid);
        } else if (!is_enrolled($context, $userid, '', true)) {
            throw new \moodle_exception('notenrolled', 'local_lmslabs_coach');
        }
        return $userid;
    }

    /**
     * A write that the person must have confirmed in the conversation or card.
     *
     * @param bool $confirmed
     * @return void
     */
    protected static function require_confirmed(bool $confirmed): void {
        if (!$confirmed) {
            throw new \moodle_exception('confirmationrequired', 'local_lmslabs_coach');
        }
    }

    /**
     * Learn with AI must be switched on for the site.
     *
     * @return void
     */
    protected static function require_learn_with_ai(): void {
        if (!\local_lmslabs_coach\local\learning_skills::enabled()) {
            throw new \moodle_exception('ls_off', 'local_lmslabs_coach');
        }
    }

    /**
     * JSON result.
     *
     * @param mixed $data
     * @return array
     */
    protected static function json($data): array {
        return ['json' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
    }

    /**
     * JSON returns structure.
     *
     * @return external_single_structure
     */
    protected static function json_returns(): external_single_structure {
        return new external_single_structure([
            'json' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW — JSON document.
                'JSON document, see docs/snapshot.md'
            ),
        ]);
    }
}
