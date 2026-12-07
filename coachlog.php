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
 * Assessor view: a learner's coaching log, to support the authenticity judgement. Never conversation content.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_lmslabs_coach\output\icons;
use local_lmslabs_coach\output\ui;

$courseid = required_param('courseid', PARAM_INT);
$userid = required_param('userid', PARAM_INT);
$course = get_course($courseid);
require_login($course);
$context = context_course::instance($courseid);
require_capability('local/lmslabs_coach:viewcoachlog', $context);
$user = core_user::get_user($userid, '*', MUST_EXIST);
\local_lmslabs_coach\local\access::require_learner($course, (int) $user->id);

$PAGE->set_url(new moodle_url('/local/lmslabs_coach/coachlog.php', ['courseid' => $courseid, 'userid' => $userid]));
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('coachlog_title', 'local_lmslabs_coach', fullname($user)));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->navbar->add(
    get_string('insights_title', 'local_lmslabs_coach'),
    new moodle_url('/local/lmslabs_coach/cohort.php', ['courseid' => $courseid])
);

\local_lmslabs_coach\output\panel::appearance();
echo $OUTPUT->header();
if (!\local_lmslabs_coach\licensing\licence::has('assessorlog')) {
    echo $OUTPUT->notification(get_string(
        'featurenotinplan',
        'local_lmslabs_coach',
        \local_lmslabs_coach\licensing\licence::feature_name('assessorlog')
    ), 'info');
    echo $OUTPUT->footer();
    exit;
}
$entries = \local_lmslabs_coach\local\coach_log::for_learner($userid, $courseid);
$minutes = array_sum(array_column($entries, 'minutes'));
$reveals = count(array_filter($entries, fn($e) => $e['reveal']));

$rows = '';
foreach ($entries as $e) {
    $reveal = get_string('rung_reveal', 'local_lmslabs_coach');
    $rungs = implode(' ', array_map(fn($n) => ui::badge($n, $n === $reveal ? 'warning' : 'secondary'), $e['rungnames']));
    $rows .= html_writer::tag(
        'tr',
        html_writer::tag('td', userdate($e['time'], get_string('strftimedatetimeshort', 'langconfig'))) .
        html_writer::tag('td', s(implode(', ', $e['activities'])) ?: '–') .
        html_writer::tag('td', $rungs ?: '–') .
        html_writer::tag('td', $e['minutes'] ? $e['minutes'] . ' min' : '–', ['class' => 'num']) .
        html_writer::tag('td', ui::badge(get_string('source_' . $e['source'], 'local_lmslabs_coach')))
    );
}
echo html_writer::start_tag('div', \local_lmslabs_coach\output\panel::root_attributes()) . html_writer::start_div('lmc-page');
echo html_writer::tag('header', html_writer::div(
    html_writer::tag('p', get_string('coachlog_eyebrow', 'local_lmslabs_coach'), ['class' => 'lmc-eyebrow']) .
    html_writer::tag('h1', s(fullname($user)), ['class' => 'lmc-h1']) .
    html_writer::tag('p', get_string('coachlog_sub', 'local_lmslabs_coach'), ['class' => 'lmc-sub'])
), ['class' => 'lmc-hero']);
echo html_writer::div(
    html_writer::div(html_writer::div(get_string('tile_sessions', 'local_lmslabs_coach'), 'lmc-label') .
        html_writer::div(count($entries), 'lmc-figure'), 'lmc-card') .
    html_writer::div(html_writer::div(get_string('tile_minutes', 'local_lmslabs_coach'), 'lmc-label') .
        html_writer::div($minutes, 'lmc-figure'), 'lmc-card') .
    html_writer::div(html_writer::div(get_string('tile_reveals', 'local_lmslabs_coach'), 'lmc-label') .
        html_writer::div($reveals, 'lmc-figure'), 'lmc-card'),
    'lmc-grid lmc-grid-3 lmc-mb-16'
);
echo html_writer::div($rows ? html_writer::div(html_writer::tag(
    'table',
    html_writer::tag('thead', html_writer::tag(
        'tr',
        html_writer::tag('th', get_string('when', 'local_lmslabs_coach')) .
        html_writer::tag('th', get_string('activities', 'local_lmslabs_coach')) .
        html_writer::tag('th', get_string('rungs_used', 'local_lmslabs_coach')) .
        html_writer::tag('th', get_string('time', 'local_lmslabs_coach'), ['class' => 'num']) .
        html_writer::tag('th', get_string('where', 'local_lmslabs_coach'))
    )) . html_writer::tag('tbody', $rows),
    ['class' => 'lmc-table']
), 'lmc-scroll', ['tabindex' => 0, 'role' => 'region',
    'aria-label' => get_string('coachlog_title', 'local_lmslabs_coach', fullname($user))])
    : html_writer::div(html_writer::div(icons::icon('message', 22), 'lmc-item-icon') .
        get_string('coachlog_empty', 'local_lmslabs_coach'), 'lmc-empty'), 'lmc-card');
echo html_writer::tag(
    'p',
    icons::icon('shield', 12) . ' ' . get_string('coachlog_privacy', 'local_lmslabs_coach'),
    ['class' => 'lmc-small lmc-muted lmc-mt-24']
);
echo html_writer::end_div() . html_writer::end_div();
echo $OUTPUT->footer();
