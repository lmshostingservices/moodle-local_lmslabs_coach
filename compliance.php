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
 * Compliance by team for managers: completion across the coach-enabled courses in a category.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_lmslabs_coach\local\cohort;
use local_lmslabs_coach\local\nudges;
use local_lmslabs_coach\output\ui;

$categoryid = optional_param('categoryid', 0, PARAM_INT);
require_login();
$categories = core_course_category::make_categories_list('local/lmslabs_coach:viewcompliance');
if (!$categoryid) {
    // The first category the manager oversees.
    foreach ($categories as $id => $unused) {
        $categoryid = $id;
        break;
    }
}
if (!$categoryid) {
    throw new required_capability_exception(context_system::instance(), 'local/lmslabs_coach:viewcompliance', 'nopermissions', '');
}
$category = core_course_category::get($categoryid);
$context = context_coursecat::instance($categoryid);
require_capability('local/lmslabs_coach:viewcompliance', $context);

$PAGE->set_url(new moodle_url('/local/lmslabs_coach/compliance.php', ['categoryid' => $categoryid]));
$PAGE->set_context($context);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('compliance_title', 'local_lmslabs_coach'));
$PAGE->set_heading($category->get_formatted_name());

\local_lmslabs_coach\output\panel::appearance();
echo $OUTPUT->header();
if (!\local_lmslabs_coach\licensing\licence::has('manager')) {
    echo $OUTPUT->notification(get_string(
        'featurenotinplan',
        'local_lmslabs_coach',
        \local_lmslabs_coach\licensing\licence::feature_name('manager')
    ), 'info');
    echo $OUTPUT->footer();
    exit;
}

$courseids = array_values(array_filter(array_map(
    fn($c) => (int) $c->id,
    $category->get_courses(['recursive' => true])
), fn($id) => nudges::course_enabled($id)));
$data = $courseids ? cohort::compliance($courseids) : [];
$validity = (int) get_config('local_lmslabs_coach', 'compliancevaliditymonths');

$totals = ['complete' => 0, 'inprogress' => 0, 'notstarted' => 0, 'expiring' => 0];
foreach ($data as $course) {
    foreach ($totals as $k => $unused) {
        $totals[$k] += $course['totals'][$k];
    }
}
$all = max(1, $totals['complete'] + $totals['inprogress'] + $totals['notstarted']);
$plugin = 'local_lmslabs_coach';
$tile = fn(string $label, string $value, string $sub = '') => ['label' => $label, 'figure' => $value, 'foothtml' => s($sub)];
$bar = function (array $row) use ($plugin): array {
    $total = max(1, $row['complete'] + $row['inprogress'] + $row['notstarted']);
    $parts = [];
    $labels = [];
    foreach (['complete' => 'is-complete', 'inprogress' => 'is-progress', 'notstarted' => 'is-none'] as $key => $class) {
        $label = get_string('compliance_' . $key, $plugin) . ': ' . $row[$key];
        $labels[] = $label;
        if ($row[$key]) {
            $parts[] = ['class' => $class, 'width' => round(100 * $row[$key] / $total, 1), 'title' => $label];
        }
    }
    return ['barlabel' => implode(', ', $labels), 'parts' => $parts];
};

// Managers who oversee several categories switch between them with an MDS dropdown.
$switcher = count($categories) > 1 ? ui::dropdown(
    get_string('category'),
    new moodle_url('/local/lmslabs_coach/compliance.php'),
    'categoryid',
    array_map(fn($name) => html_entity_decode($name, ENT_QUOTES, 'UTF-8'), $categories),
    (string) $categoryid
) : '';
$courses = [];
foreach ($data as $course) {
    $teams = [];
    foreach ($course['teams'] as $team) {
        $total = $team['complete'] + $team['inprogress'] + $team['notstarted'];
        $teams[] = $bar($team) + [
            'team' => $team['team'],
            'rate' => ($total ? round(100 * $team['complete'] / $total) : 0) . '%',
            'complete' => $team['complete'],
            'inprogress' => $team['inprogress'],
            'notstarted' => $team['notstarted'],
            'expiringhtml' => $team['expiring'] ? ui::badge((string) $team['expiring'], 'warning') : '–',
        ];
    }
    $courses[] = [
        'url' => (new moodle_url('/course/view.php', ['id' => $course['courseid']]))->out(false),
        'name' => $course['fullname'],
        'hasteams' => !empty($teams),
        'teams' => $teams,
    ];
}
$root = \local_lmslabs_coach\output\panel::root_attributes();
echo $OUTPUT->render_from_template('local_lmslabs_coach/compliance', [
    'rootclass' => $root['class'],
    'rootstyle' => $root['style'] ?? '',
    'sub' => get_string('compliance_sub', $plugin, $category->get_formatted_name()),
    'switcherhtml' => $switcher,
    'tiles' => [
        $tile(
            get_string('compliance_rate', $plugin),
            round(100 * $totals['complete'] / $all) . '%',
            get_string('compliance_rate_sub', $plugin, (object) ['done' => $totals['complete'], 'total' => $all])
        ),
        $tile(get_string('compliance_inprogress', $plugin), (string) $totals['inprogress']),
        $tile(get_string('compliance_notstarted', $plugin), (string) $totals['notstarted']),
        $tile(
            get_string('compliance_expiring', $plugin),
            (string) $totals['expiring'],
            $validity ? get_string('compliance_expiring_sub', $plugin) : get_string('compliance_noexpiry', $plugin)
        ),
    ],
    'empty' => empty($data),
    'courses' => $courses,
]);
echo $OUTPUT->footer();
