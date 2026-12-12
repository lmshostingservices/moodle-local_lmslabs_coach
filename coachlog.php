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

$rows = [];
$reveal = get_string('rung_reveal', 'local_lmslabs_coach');
foreach ($entries as $e) {
    $rungs = implode(' ', array_map(fn($n) => ui::badge($n, $n === $reveal ? 'warning' : 'secondary'), $e['rungnames']));
    $rows[] = [
        'when' => userdate($e['time'], get_string('strftimedatetimeshort', 'langconfig')),
        'activities' => implode(', ', $e['activities']) ?: '–',
        'rungshtml' => $rungs ?: '–',
        'minutes' => $e['minutes'] ? $e['minutes'] . ' min' : '–',
        'sourcehtml' => ui::badge(get_string('source_' . $e['source'], 'local_lmslabs_coach')),
    ];
}
$root = \local_lmslabs_coach\output\panel::root_attributes();
echo $OUTPUT->render_from_template('local_lmslabs_coach/coachlog', [
    'rootclass' => $root['class'],
    'rootstyle' => $root['style'] ?? '',
    'learner' => fullname($user),
    'sessions' => count($entries),
    'minutes' => $minutes,
    'reveals' => $reveals,
    'tablelabel' => get_string('coachlog_title', 'local_lmslabs_coach', fullname($user)),
    'hasrows' => !empty($rows),
    'rows' => $rows,
    'emptyicon' => icons::icon('message', 22),
    'shieldicon' => icons::icon('shield', 12),
]);
echo $OUTPUT->footer();
