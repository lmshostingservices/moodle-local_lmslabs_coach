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
 * Callbacks: navigation, the coach policy field on activity forms, and the learner's profile.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Add Coach and Coach insights to course navigation.
 *
 * @param navigation_node $navigation
 * @param stdClass $course
 * @param context_course $context
 * @return void
 */
function local_lmslabs_coach_extend_navigation_course($navigation, $course, $context) {
    // Only link to the coach where it can run: a valid plan, and on a pilot only the chosen pilot course.
    if (!\local_lmslabs_coach\licensing\licence::course_allowed((int) $course->id)) {
        return;
    }
    if (has_capability('local/lmslabs_coach:usecoach', $context) && is_enrolled($context, null, '', true)) {
        $navigation->add(
            get_string('nav_coach', 'local_lmslabs_coach'),
            new moodle_url('/local/lmslabs_coach/index.php', ['courseid' => $course->id]),
            navigation_node::TYPE_CUSTOM,
            null,
            'lmslabscoach',
            new pix_icon('i/completion-auto-y', '')
        );
    }
    if (has_capability('local/lmslabs_coach:managepolicy', $context)) {
        $navigation->add(
            get_string('hl_title', 'local_lmslabs_coach'),
            new moodle_url('/local/lmslabs_coach/helplevels.php', ['courseid' => $course->id]),
            navigation_node::TYPE_CUSTOM,
            null,
            'lmslabscoachhelplevels',
            new pix_icon('i/settings', '')
        );
    }
    if (has_capability('local/lmslabs_coach:viewcohort', $context) && \local_lmslabs_coach\licensing\licence::has('trainer')) {
        $navigation->add(
            get_string('nav_insights', 'local_lmslabs_coach'),
            new moodle_url('/local/lmslabs_coach/cohort.php', ['courseid' => $course->id]),
            navigation_node::TYPE_CUSTOM,
            null,
            'lmslabscoachinsights',
            new pix_icon('i/report', '')
        );
    }
}

/**
 * Add "Coach notes and nudges" to the learner's own profile.
 *
 * @param \core_user\output\myprofile\tree $tree
 * @param stdClass $user
 * @param bool $iscurrentuser
 * @param stdClass|null $course
 * @return void
 */
function local_lmslabs_coach_myprofile_navigation(\core_user\output\myprofile\tree $tree, $user, $iscurrentuser, $course) {
    if (!$iscurrentuser) {
        return;
    }
    $node = new \core_user\output\myprofile\node(
        'miscellaneous',
        'lmslabscoach',
        get_string('mycoach', 'local_lmslabs_coach'),
        null,
        new moodle_url('/local/lmslabs_coach/mycoach.php')
    );
    $tree->add_node($node);
    if (\local_lmslabs_coach\local\ai_apps::enabled()) {
        $tree->add_node(new \core_user\output\myprofile\node(
            'miscellaneous',
            'lmslabscoachownai',
            get_string('ownai_title', 'local_lmslabs_coach'),
            null,
            new moodle_url('/local/lmslabs_coach/ownai.php')
        ));
    }
}

/**
 * Coach policy select on every activity's settings form.
 *
 * @param moodleform_mod $formwrapper
 * @param MoodleQuickForm $mform
 * @return void
 */
function local_lmslabs_coach_coursemodule_standard_elements($formwrapper, $mform) {
    $context = $formwrapper->get_context();
    if (!has_capability('local/lmslabs_coach:managepolicy', $context)) {
        return;
    }
    $current = $formwrapper->get_current();
    $modname = $current->modulename ?? '';
    if ($modname === 'label') {
        return;
    }
    $mform->addElement('header', 'lmslabscoachheader', get_string('policy_header', 'local_lmslabs_coach'));
    $options = [
        'default' => get_string('policy_default', 'local_lmslabs_coach'),
        'full' => get_string('policy_full', 'local_lmslabs_coach'),
        'hints' => get_string('policy_hints', 'local_lmslabs_coach'),
        'off' => get_string('policy_off', 'local_lmslabs_coach'),
    ];
    $mform->addElement('select', 'lmslabscoachpolicy', get_string('policy_field', 'local_lmslabs_coach'), $options);
    $mform->addHelpButton('lmslabscoachpolicy', 'policy_field', 'local_lmslabs_coach');
    $ceilings = [0 => get_string('hl_ceiling_none', 'local_lmslabs_coach')];
    foreach ([1 => 'ask', 2 => 'nudge', 3 => 'point', 4 => 'explain', 5 => 'practise'] as $rung => $name) {
        $ceilings[$rung] = get_string('hl_ceiling_' . $name, 'local_lmslabs_coach');
    }
    $mform->addElement('select', 'lmslabscoachmaxrung', get_string('hl_ceiling', 'local_lmslabs_coach'), $ceilings);
    $mform->addHelpButton('lmslabscoachmaxrung', 'hl_ceiling', 'local_lmslabs_coach');
    $mform->addElement(
        'advcheckbox',
        'lmslabscoachmaterial',
        get_string('hl_material', 'local_lmslabs_coach'),
        get_string('hl_material_label', 'local_lmslabs_coach')
    );
    $mform->addHelpButton('lmslabscoachmaterial', 'hl_material', 'local_lmslabs_coach');
    $value = 'default';
    $maxrung = 0;
    $material = 1;
    if (!empty($current->coursemodule)) {
        global $DB;
        $record = $DB->get_record('local_lmslabs_coach_policy', ['cmid' => $current->coursemodule]);
        if ($record) {
            $value = in_array($record->policy, \local_lmslabs_coach\local\policy::ALL, true) ? $record->policy : 'default';
            $maxrung = (int) $record->maxrung;
            $material = (int) $record->material;
        }
        $mform->addElement('static', 'lmslabscoachall', '', html_writer::link(
            new moodle_url('/local/lmslabs_coach/helplevels.php', ['courseid' => $formwrapper->get_course()->id]),
            get_string('hl_alllink', 'local_lmslabs_coach')
        ));
    }
    $mform->setDefault('lmslabscoachpolicy', $value);
    $mform->setDefault('lmslabscoachmaxrung', $maxrung);
    $mform->setDefault('lmslabscoachmaterial', $material);
}

/**
 * Save the coach policy.
 *
 * @param stdClass $data
 * @param stdClass $course
 * @return stdClass
 */
function local_lmslabs_coach_coursemodule_edit_post_actions($data, $course) {
    if (!isset($data->lmslabscoachpolicy) || empty($data->coursemodule)) {
        return $data;
    }
    $cm = get_coursemodule_from_id('', $data->coursemodule, 0, false, MUST_EXIST);
    \local_lmslabs_coach\local\policy::save_settings(
        $cm,
        in_array($data->lmslabscoachpolicy, \local_lmslabs_coach\local\policy::ALL, true) ? $data->lmslabscoachpolicy : 'default',
        (int) ($data->lmslabscoachmaxrung ?? 0),
        !isset($data->lmslabscoachmaterial) || !empty($data->lmslabscoachmaterial)
    );
    return $data;
}

/**
 * Clean up when a course module is deleted.
 *
 * @param stdClass $cm
 * @return void
 */
function local_lmslabs_coach_pre_course_module_delete($cm) {
    global $DB;
    $DB->delete_records('local_lmslabs_coach_policy', ['cmid' => $cm->id]);
    $DB->delete_records('local_lmslabs_coach_qmap', ['targetcmid' => $cm->id]);
}

/**
 * Clean up when a course is deleted: learners' coach data in the course, policies and question links.
 *
 * @param stdClass $course
 * @return void
 */
function local_lmslabs_coach_pre_course_delete($course) {
    global $DB;
    \local_lmslabs_coach\privacy\provider::delete_data_for_all_users_in_context(\context_course::instance($course->id));
    foreach (['local_lmslabs_coach_policy', 'local_lmslabs_coach_qmap'] as $table) {
        $DB->delete_records($table, ['courseid' => $course->id]);
    }
}

/**
 * Clean up when a user is deleted: the same data a privacy deletion request removes, so nothing personal is left.
 *
 * @param stdClass $user
 * @return void
 */
function local_lmslabs_coach_pre_user_delete($user) {
    $contexts = \local_lmslabs_coach\privacy\provider::get_contexts_for_userid((int) $user->id);
    \local_lmslabs_coach\privacy\provider::delete_data_for_user(new \core_privacy\local\request\approved_contextlist(
        $user,
        'local_lmslabs_coach',
        $contexts->get_contextids()
    ));
}

/**
 * Add "Coach compliance" to category navigation for managers.
 *
 * @param navigation_node $navigation
 * @param context_coursecat $context
 * @return void
 */
function local_lmslabs_coach_extend_navigation_category_settings(navigation_node $navigation, context_coursecat $context) {
    if (
        !has_capability('local/lmslabs_coach:viewcompliance', $context)
            || !\local_lmslabs_coach\licensing\licence::has('manager')
    ) {
        return;
    }
    $navigation->add(
        get_string('nav_compliance', 'local_lmslabs_coach'),
        new moodle_url('/local/lmslabs_coach/compliance.php', ['categoryid' => $context->instanceid]),
        navigation_node::TYPE_SETTING,
        null,
        'lmslabscoachcompliance',
        new pix_icon('i/report', '')
    );
}

/**
 * Font Awesome icons for this plugin's pix icons (Moodle's icon system calls this and caches the result).
 *
 * @return array
 */
function local_lmslabs_coach_get_fontawesome_icon_map(): array {
    return \local_lmslabs_coach\output\icons::fontawesome_map();
}
