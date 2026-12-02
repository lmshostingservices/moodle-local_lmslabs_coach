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

/**
 * Web service functions and the Completion Coach service.
 *
 * Every function runs with the calling user's own permissions. The connector calls them
 * with a per-learner token minted by the plugin's OAuth server.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$definitions = [
    // Learner functions.
    'get_courses' => ['read', 'Courses the learner can coach in, with progress and what is due.'],
    'get_snapshot' => ['read', 'The whole learner snapshot for one course in one call.'],
    'get_course_map' => ['read', 'Sections and activities with completion state and lock reasons.'],
    'get_resume_point' => ['read', 'Where the learner stopped: open quiz attempt, book chapter, lesson page or activity.'],
    'get_activity_summary' => ['read', 'Minutes active per day and per activity, streak and days since last visit.'],
    'get_attempt_review' => ['read', 'Wrong and partial answers on a finished attempt, within review options and coach policy.'],
    'get_question_resources' => ['read', 'Course sections and resources that teach each wrong question in an attempt.'],
    'get_policy' => ['read', 'Coach policy for one activity and the help rungs allowed right now.'],
    'log_session' => ['write', 'Record that coaching happened (time, activities, rungs). Never the conversation.'],
    'notes_get' => ['read', 'The learner\'s own coach notes.'],
    'notes_save' => ['write', 'Save a coach note (learner confirmed).'],
    'notes_delete' => ['write', 'Delete one of the learner\'s coach notes.'],
    'get_nudge_prefs' => ['read', 'The learner\'s nudge preferences.'],
    'set_nudge_prefs' => ['write', 'Update the learner\'s nudge preferences.'],
    'mark_complete' => ['write', 'Tick a manual activity completion, only after the learner confirms.'],
    'save_practice_result' => ['write', 'Save a practice result (formative, never written to the gradebook).'],
    'get_course_material' => ['read', 'Everything the learner can read in a course, and whether it can be shown in their AI tool.'],
    'get_activity_content' => ['read', 'One part of an activity\'s material, chunked to the learner\'s chosen size.'],
    'mark_material_read' => ['write', 'Record that the learner read an activity\'s material in their AI tool.'],
    'get_learning_style' => ['read', 'The learner\'s own choices for how material is presented (private).'],
    'set_learning_style' => ['write', 'Save the learner\'s own choices for how material is presented.'],
    'get_learning_skills' => ['read', 'Learn with AI: lessons, learning modes and the learner\'s own habit counts.'],
    'check_learning_lesson' => ['write', 'Check a Learn with AI lesson answer (fixed answers, never graded by AI).'],
    'record_learning_habit' => ['write', 'Count a learning habit the learner practised today (private to them).'],
    'share_with_trainer' => ['write', 'Send a short message the learner approved to their trainer.'],
    'get_providers' => ['read', 'What installed LMS Labs plugins contribute for this learner and course.'],
    'get_learning_outcomes' => ['read', 'Learning outcomes and course competencies: met, covered, still to do, next activity.'],
    'find_courses_for_skill' => ['read', 'Courses that unlock a skill, and suggested courses from the learner\'s gaps.'],
    'get_licence' => ['read', 'The site\'s Completion Coach plan, features and AI source.'],
    // Trainer, assessor and manager functions.
    'get_cohort_progress' => ['read', 'Progress, grade, last access and risk flags per learner (trainers only).'],
    'get_question_difficulty' => ['read', 'Question-level difficulty across the cohort (trainers only).'],
    'get_cohort_outcomes' => ['read', 'Learning outcomes across the cohort and who is waiting for a rating (trainers only).'],
    'get_marking_queue' => ['read', 'Submissions waiting to be graded, oldest first (trainers only).'],
    'get_coaching_log' => ['read', 'Coaching log for a learner in a course (assessors only).'],
    'send_learner_message' => ['write', 'Send a check-in message the trainer approved to learners.'],
    'set_policy' => ['write', 'Set the help level, help ceiling and material sharing for one or more activities.'],
    'get_compliance' => ['read', 'Completion by team for one or more courses (managers only).'],
    // Nudge worker functions (service account only).
    'get_nudge_candidates' => ['read', 'Learners who match a nudge trigger right now.'],
    'send_nudge' => ['write', 'Send one nudge through Moodle messaging, obeying the learner\'s preferences.'],
    // In-Moodle coach panel.
    'coach_chat' => ['write', 'Send a message to the in-Moodle coach and get its reply.'],
    'get_coach_view' => ['write', 'The coach panel\'s progress, find a skill and wrap-up views (no AI).'],
    'report_reply' => ['write', 'Report one in-Moodle coach reply for human review (EU AI Act oversight).'],
];

$functions = [];
foreach ($definitions as $name => [$type, $description]) {
    $functions['local_lmslabs_coach_' . $name] = [
        'classname' => 'local_lmslabs_coach\\external\\' . $name,
        'description' => $description,
        'type' => $type,
        'ajax' => true,
        'loginrequired' => true,
    ];
}

$services = [
    'LMS Labs Completion Coach' => [
        'shortname' => 'lmslabs_coach',
        'functions' => array_merge(
            ['core_webservice_get_site_info'],
            // The in-Moodle chat and its reports work on the browser session only.
            array_values(array_filter(array_keys($functions), fn($f) => !in_array($f, [
                'local_lmslabs_coach_coach_chat', 'local_lmslabs_coach_report_reply', 'local_lmslabs_coach_get_coach_view',
            ], true)))
        ),
        'restrictedusers' => 0,
        'enabled' => 1,
        'downloadfiles' => 0,
        'uploadfiles' => 0,
    ],
];
