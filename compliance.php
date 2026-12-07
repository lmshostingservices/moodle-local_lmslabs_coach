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
$tile = fn(string $label, string $value, string $sub = '') => html_writer::div(html_writer::div(s($label), 'lmc-label') .
    html_writer::div($value, 'lmc-figure') . ($sub ? html_writer::div(s($sub), 'lmc-small lmc-muted') : ''), 'lmc-card');
$bar = function (array $row): string {
    $total = max(1, $row['complete'] + $row['inprogress'] + $row['notstarted']);
    $parts = '';
    $labels = [];
    foreach (['complete' => 'is-complete', 'inprogress' => 'is-progress', 'notstarted' => 'is-none'] as $key => $class) {
        $labels[] = get_string('compliance_' . $key, 'local_lmslabs_coach') . ': ' . $row[$key];
        if ($row[$key]) {
            $parts .= html_writer::span('', "lmc-stack-part {$class}", ['style' => 'width:' . round(100 * $row[$key] / $total, 1) .
                '%', 'title' => get_string('compliance_' . $key, 'local_lmslabs_coach') . ': ' . $row[$key]]);
        }
    }
    return html_writer::span($parts, 'lmc-stack', ['role' => 'img', 'aria-label' => implode(', ', $labels)]);
};

$html = html_writer::start_tag('div', \local_lmslabs_coach\output\panel::root_attributes());
$html .= html_writer::start_div('lmc-page');
// Managers who oversee several categories switch between them with an MDS dropdown.
$switcher = count($categories) > 1 ? ui::dropdown(
    get_string('category'),
    new moodle_url('/local/lmslabs_coach/compliance.php'),
    'categoryid',
    array_map(fn($name) => html_entity_decode($name, ENT_QUOTES, 'UTF-8'), $categories),
    (string) $categoryid
) : '';
$html .= html_writer::tag('header', html_writer::div(
    html_writer::tag('p', get_string('compliance_eyebrow', 'local_lmslabs_coach'), ['class' => 'lmc-eyebrow']) .
    html_writer::tag('h1', get_string('compliance_title', 'local_lmslabs_coach'), ['class' => 'lmc-h1']) .
    html_writer::tag(
        'p',
        get_string('compliance_sub', 'local_lmslabs_coach', $category->get_formatted_name()),
        ['class' => 'lmc-sub']
    )
) . $switcher, ['class' => 'lmc-hero']);
$html .= html_writer::div(
    $tile(
        get_string('compliance_rate', 'local_lmslabs_coach'),
        round(100 * $totals['complete'] / $all) . '%',
        get_string('compliance_rate_sub', 'local_lmslabs_coach', (object) ['done' => $totals['complete'], 'total' => $all])
    ) .
    $tile(get_string('compliance_inprogress', 'local_lmslabs_coach'), (string) $totals['inprogress']) .
    $tile(get_string('compliance_notstarted', 'local_lmslabs_coach'), (string) $totals['notstarted']) .
    $tile(
        get_string('compliance_expiring', 'local_lmslabs_coach'),
        (string) $totals['expiring'],
        $validity ? get_string('compliance_expiring_sub', 'local_lmslabs_coach')
            : get_string('compliance_noexpiry', 'local_lmslabs_coach')
    ),
    'lmc-grid lmc-grid-4 lmc-mb-16'
);

if (!$data) {
    $html .= html_writer::div(html_writer::div(get_string('compliance_empty', 'local_lmslabs_coach'), 'lmc-empty'), 'lmc-card');
}
foreach ($data as $course) {
    $rows = '';
    foreach ($course['teams'] as $team) {
        $total = $team['complete'] + $team['inprogress'] + $team['notstarted'];
        $rows .= html_writer::tag(
            'tr',
            html_writer::tag('td', s($team['team'])) .
            html_writer::tag('td', $bar($team)) .
            html_writer::tag('td', ($total ? round(100 * $team['complete'] / $total) : 0) . '%', ['class' => 'num']) .
            html_writer::tag('td', (string) $team['complete'], ['class' => 'num']) .
            html_writer::tag('td', (string) $team['inprogress'], ['class' => 'num']) .
            html_writer::tag('td', (string) $team['notstarted'], ['class' => 'num']) .
            html_writer::tag(
                'td',
                $team['expiring'] ? ui::badge((string) $team['expiring'], 'warning') : '–',
                ['class' => 'num']
            )
        );
    }
    $table = $rows ? html_writer::div(html_writer::tag(
        'table',
        html_writer::tag('thead', html_writer::tag(
            'tr',
            html_writer::tag('th', get_string('compliance_team', 'local_lmslabs_coach')) .
            html_writer::tag('th', get_string('progress', 'local_lmslabs_coach')) .
            html_writer::tag('th', get_string('compliance_ratecol', 'local_lmslabs_coach'), ['class' => 'num']) .
            html_writer::tag('th', get_string('compliance_complete', 'local_lmslabs_coach'), ['class' => 'num']) .
            html_writer::tag('th', get_string('compliance_inprogress', 'local_lmslabs_coach'), ['class' => 'num']) .
            html_writer::tag('th', get_string('compliance_notstarted', 'local_lmslabs_coach'), ['class' => 'num']) .
            html_writer::tag('th', get_string('compliance_expiring', 'local_lmslabs_coach'), ['class' => 'num'])
        )) .
        html_writer::tag('tbody', $rows),
        ['class' => 'lmc-table']
    ), 'lmc-scroll', ['tabindex' => 0, 'role' => 'region', 'aria-label' => get_string('compliance_title', 'local_lmslabs_coach')])
        : html_writer::div(get_string('nolearners', 'local_lmslabs_coach'), 'lmc-empty');
    $legend = html_writer::div(
        html_writer::span(html_writer::span('', 'lmc-dot is-complete') . get_string('compliance_complete', 'local_lmslabs_coach')) .
        html_writer::span(html_writer::span('', 'lmc-dot is-progress') .
            get_string('compliance_inprogress', 'local_lmslabs_coach')) .
        html_writer::span(html_writer::span('', 'lmc-dot is-none') . get_string('compliance_notstarted', 'local_lmslabs_coach')),
        'lmc-legend lmc-small lmc-muted'
    );
    $html .= html_writer::div(html_writer::div(html_writer::tag('h2', html_writer::link(
        new moodle_url('/course/view.php', ['id' => $course['courseid']]),
        s($course['fullname'])
    ), ['class' => 'lmc-h2']) .
        $legend, 'lmc-card-head') . $table, 'lmc-card lmc-mb-16');
}
$html .= html_writer::tag('p', get_string('compliance_privacy', 'local_lmslabs_coach'), ['class' => 'lmc-small lmc-muted']);
$html .= html_writer::end_div() . html_writer::end_div();
echo $html;
echo $OUTPUT->footer();
