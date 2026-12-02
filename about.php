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
 * About this AI coach: what it is, what it never does, and how to reach a person (EU AI Act transparency).
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_lmslabs_coach\local\aiact;
use local_lmslabs_coach\output\aiact_ui as ui;

$courseid = optional_param('courseid', 0, PARAM_INT);
$params = [];
if ($courseid) {
    $course = get_course($courseid);
    require_login($course);
    $context = context_course::instance($courseid);
    $params['courseid'] = $courseid;
    $PAGE->set_pagelayout('incourse');
    $PAGE->set_heading(format_string($course->fullname));
} else {
    require_login(null, false);
    $context = context_system::instance();
    $PAGE->set_pagelayout('standard');
    $PAGE->set_heading(format_string($SITE->fullname));
}
$PAGE->set_url(new moodle_url('/local/lmslabs_coach/about.php', $params));
$PAGE->set_context($context);
$PAGE->set_title(get_string('about_title', 'local_lmslabs_coach'));
$PAGE->add_body_class('lmc-body');

$plugin = 'local_lmslabs_coach';
$provider = aiact::MODEL_PROVIDER;
$site = format_string($SITE->fullname);
// Staff get the AI literacy guide (EU AI Act Art. 4): anyone who can see cohorts or review reports here.
$isstaff = has_capability('local/lmslabs_coach:viewcohort', $context)
    || has_capability('local/lmslabs_coach:reviewreports', $context)
    || has_capability('moodle/site:config', context_system::instance());

\local_lmslabs_coach\output\panel::appearance();
echo $OUTPUT->header();
echo ui::start();
$aside = ui::pill(get_string('ai_badge', $plugin), 'is-accent lmc-ai-badge') .
    (aiact::paused() ? ui::pill(get_string('ai_paused_title', $plugin), 'is-warning') : '');
echo ui::hero(
    get_string('pluginname', $plugin),
    get_string('about_title', $plugin),
    get_string('about_sub', $plugin, $provider),
    $aside
);

// What it is.
$what = html_writer::tag('p', s(get_string('about_what', $plugin, (object) ['provider' => $provider, 'site' => $site])), [
    'class' => 'lmc-muted', 'style' => 'margin:0']);
echo ui::card(get_string('about_what_title', $plugin), $what);

// Does and never does.
$does = '';
foreach (['explain', 'next', 'nudges', 'practice'] as $k) {
    $does .= ui::strrow('check', 'is-success', 'about_does_' . $k);
}
$never = '';
foreach (['grade', 'decide', 'watch', 'emotions', 'share'] as $k) {
    $never .= ui::strrow('x', 'is-danger', 'about_never_' . $k);
}
echo html_writer::div(
    ui::card(get_string('about_does_title', $plugin), $does) . ui::card(get_string('about_never_title', $plugin), $never),
    'lmc-grid',
    ['style' => 'grid-template-columns:repeat(auto-fit,minmax(300px,1fr));margin-top:16px']
);

// Your choices.
$choices = ui::strrow('alert', 'is-accent', 'about_choice_report');
$mycoach = new moodle_url('/local/lmslabs_coach/mycoach.php');
$choices .= ui::row(
    'clock',
    'is-accent',
    get_string('about_choice_nudges', $plugin),
    html_writer::link($mycoach, get_string('about_choice_nudges_desc', $plugin)),
    '',
    true
);
$contact = aiact::contact();
$choices .= ui::row(
    'users',
    'is-accent',
    get_string('about_choice_person', $plugin),
    $contact !== '' ? get_string('about_choice_person_desc', $plugin, $contact) : get_string('about_choice_person_trainer', $plugin)
);
echo html_writer::div(ui::card(get_string('about_choices_title', $plugin), $choices), '', ['style' => 'margin-top:16px']);

// Behind it.
$behind = ui::row('zap', '', get_string('about_model', $plugin), get_string(
    'about_model_desc',
    $plugin,
    (object) ['provider' => $provider, 'model' => aiact::model()]
));
$behind .= ui::row('shield', '', get_string('about_act', $plugin), get_string('about_act_desc', $plugin));
if ($policy = aiact::policy_url()) {
    $policylink = html_writer::link($policy, s($policy->out(false)));
    $behind .= ui::row('book', '', get_string('about_policy', $plugin), $policylink, '', true);
}
echo html_writer::div(ui::card(get_string('about_behind_title', $plugin), $behind), '', ['style' => 'margin-top:16px']);

// AI literacy for staff.
if ($isstaff) {
    $guide = '';
    foreach (['limits', 'verify', 'decide', 'flags', 'privacy', 'reports'] as $k) {
        $guide .= ui::strrow('target', 'is-accent', 'literacy_' . $k);
    }
    echo html_writer::div(
        ui::card(get_string('literacy_title', $plugin), $guide, get_string('literacy_intro', $plugin)),
        '',
        ['style' => 'margin-top:16px', 'id' => 'staff']
    );
}

if ($courseid) {
    echo html_writer::div(html_writer::link(
        new moodle_url('/local/lmslabs_coach/index.php', ['courseid' => $courseid]),
        '← ' . get_string('about_back', $plugin),
        ['class' => 'lmc-btn']
    ), '', ['style' => 'margin-top:16px']);
}
echo ui::end();
echo $OUTPUT->footer();
