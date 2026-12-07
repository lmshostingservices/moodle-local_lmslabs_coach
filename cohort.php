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
 * Coach insights for trainers: who is at risk, what everyone gets wrong, and what is waiting to be marked.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_lmslabs_coach\local\cohort;
use local_lmslabs_coach\output\icons;
use local_lmslabs_coach\output\ui;

$courseid = required_param('courseid', PARAM_INT);
$groupid = optional_param('group', 0, PARAM_INT);
$sort = optional_param('sort', 'risk', PARAM_ALPHA);
$course = get_course($courseid);
require_login($course);
$context = context_course::instance($courseid);
require_capability('local/lmslabs_coach:viewcohort', $context);

$PAGE->set_url(new moodle_url('/local/lmslabs_coach/cohort.php', ['courseid' => $courseid, 'group' => $groupid, 'sort' => $sort]));
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('insights_title', 'local_lmslabs_coach'));
$PAGE->set_heading(format_string($course->fullname));

\local_lmslabs_coach\output\panel::appearance();
echo $OUTPUT->header();
if (!\local_lmslabs_coach\licensing\licence::has('trainer')) {
    echo $OUTPUT->notification(get_string(
        'featurenotinplan',
        'local_lmslabs_coach',
        \local_lmslabs_coach\licensing\licence::feature_name('trainer')
    ), 'info');
    echo $OUTPUT->footer();
    exit;
}

$visible = \local_lmslabs_coach\local\access::visible_userids($course, $groupid);
$data = cohort::progress($course, $groupid, null, $visible);
$sorts = [
    'risk' => fn($a, $b) => 0, // The order cohort::progress returns: most flags first, then least progress.
    'name' => fn($a, $b) => strcasecmp($a['fullname'], $b['fullname']),
    'progress' => fn($a, $b) => $a['percent'] <=> $b['percent'],
    'lastvisit' => fn($a, $b) => $a['lastaccess'] <=> $b['lastaccess'],
];
$sort = isset($sorts[$sort]) ? $sort : 'risk';
if ($sort !== 'risk') {
    usort($data['learners'], $sorts[$sort]);
}
$everyone = $groupid ? $visible : \local_lmslabs_coach\local\access::visible_userids($course);
$difficulty = cohort::question_difficulty($course, 0, $everyone);
$queue = cohort::marking_queue($course, (int) $USER->id);
$canlog = has_capability('local/lmslabs_coach:viewcoachlog', $context)
    && \local_lmslabs_coach\licensing\licence::has('assessorlog');

$tile = function (string $label, string $value, string $sub = '') {
    return html_writer::div(html_writer::div(s($label), 'lmc-label') . html_writer::div($value, 'lmc-figure') .
        ($sub ? html_writer::div(s($sub), 'lmc-small lmc-muted') : ''), 'lmc-card');
};

$html = html_writer::start_tag('div', \local_lmslabs_coach\output\panel::root_attributes());
$html .= html_writer::start_div('lmc-page');
$html .= html_writer::tag('header', html_writer::div(
    html_writer::tag('p', get_string('insights_eyebrow', 'local_lmslabs_coach'), ['class' => 'lmc-eyebrow']) .
    html_writer::tag('h1', get_string('insights_title', 'local_lmslabs_coach'), ['class' => 'lmc-h1']) .
    html_writer::tag('p', get_string('insights_sub', 'local_lmslabs_coach'), ['class' => 'lmc-sub'])
), ['class' => 'lmc-hero']);

$html .= html_writer::div(
    $tile(get_string('tile_learners', 'local_lmslabs_coach'), (string) $data['summary']['total']) .
    $tile(get_string('tile_average', 'local_lmslabs_coach'), $data['summary']['averageprogress'] . '%') .
    $tile(
        get_string('tile_atrisk', 'local_lmslabs_coach'),
        (string) $data['summary']['atrisk'],
        get_string('tile_atrisk_sub', 'local_lmslabs_coach')
    ) .
    $tile(get_string('tile_tomark', 'local_lmslabs_coach'), (string) count($queue)),
    'lmc-grid lmc-grid-4 lmc-mb-16'
);

// Learners.
$rows = '';
foreach ($data['learners'] as $l) {
    $initials = core_text::strtoupper(core_text::substr($l['fullname'], 0, 1) .
        core_text::substr(strrchr(' ' . $l['fullname'], ' '), 1, 1));
    $heat = '';
    $heatlabels = [];
    foreach ($l['sections'] as $i => $ratio) {
        $heatlabels[] = $data['sections'][$i]['name'] . ': ' . round($ratio * 100) . '%';
        $alpha = $ratio > 0 ? 0.18 + 0.82 * $ratio : 0;
        $style = $ratio > 0 ? "background: color-mix(in srgb, var(--lmc-accent) " . round($alpha * 100) . "%, transparent)" : '';
        $heat .= html_writer::span('', '', ['style' => $style, 'title' => $data['sections'][$i]['name'] . ': ' .
            round($ratio * 100) . '%']);
    }
    $flags = '';
    foreach ($l['flags'] as $flag) {
        $tone = in_array($flag['code'], ['overdue', 'belowpass'], true) ? 'danger' : 'warning';
        $flags .= ui::badge($flag['label'], $tone, null, ['class' => 'lmc-flag', 'title' => $flag['rule']]) . ' ';
    }
    if (!$flags) {
        $flags = ui::badge(get_string('ontrack', 'local_lmslabs_coach'), 'success', 'check');
    }
    $name = html_writer::span($initials, 'lmc-avatar') . s($l['fullname']);
    if ($canlog) {
        $name = html_writer::link(new moodle_url('/local/lmslabs_coach/coachlog.php', ['courseid' => $courseid,
            'userid' => $l['userid']]), $name);
    }
    $rows .= html_writer::tag(
        'tr',
        html_writer::tag('td', $name) .
        html_writer::tag('td', html_writer::span(
            html_writer::span('', '', ['style' => "width: {$l['percent']}%"]),
            'lmc-mini-bar'
        ) . $l['percent'] . '%') .
        html_writer::tag('td', $l['grade'] !== null ? round($l['grade']) . '%' : '–', ['class' => 'num']) .
        html_writer::tag('td', html_writer::div($heat, 'lmc-heat', ['role' => 'img',
            'aria-label' => implode(', ', $heatlabels)])) .
        html_writer::tag('td', $l['lastaccess'] ? s(format_time(time() - $l['lastaccess'])) : get_string('never')) .
        html_writer::tag('td', $flags . ($l['suggestion'] ? html_writer::div(
            s($l['suggestion']),
            'lmc-small lmc-muted lmc-mt-4'
        ) : ''))
    );
}
$sectionnames = implode(' · ', array_map(fn($s) => s($s['name']), $data['sections']));
$table = $rows ? html_writer::div(html_writer::tag(
    'table',
    html_writer::tag('thead', html_writer::tag(
        'tr',
        html_writer::tag('th', get_string('learner', 'local_lmslabs_coach')) .
        html_writer::tag('th', get_string('progress', 'local_lmslabs_coach')) .
        html_writer::tag('th', get_string('stat_grade', 'local_lmslabs_coach'), ['class' => 'num']) .
        html_writer::tag('th', get_string('sections', 'local_lmslabs_coach'), ['title' => $sectionnames]) .
        html_writer::tag('th', get_string('lastvisit', 'local_lmslabs_coach')) .
        html_writer::tag('th', get_string('flags', 'local_lmslabs_coach'))
    )) .
    html_writer::tag('tbody', $rows),
    ['class' => 'lmc-table']
), 'lmc-scroll', ['tabindex' => 0, 'role' => 'region', 'aria-label' => get_string('insights_title', 'local_lmslabs_coach')])
    : html_writer::div(get_string('nolearners', 'local_lmslabs_coach'), 'lmc-empty');
// Filters: MDS dropdowns with single-select items, one consistent pattern for the group and the sort order.
$base = new moodle_url('/local/lmslabs_coach/cohort.php', ['courseid' => $courseid, 'group' => $groupid, 'sort' => $sort]);
$toolbar = '';
if (groups_get_course_groupmode($course) != NOGROUPS) {
    $limited = \local_lmslabs_coach\local\access::viewer_groups($course);
    $groupoptions = [0 => get_string($limited === null ? 'allparticipants' : 'group_all_mine', $limited === null ? 'moodle'
        : 'local_lmslabs_coach')];
    foreach (groups_get_all_groups($course->id) as $group) {
        if ($limited === null || in_array((int) $group->id, $limited, true)) {
            $groupoptions[$group->id] = html_entity_decode(
                format_string($group->name, true, ['context' => $context]),
                ENT_QUOTES,
                'UTF-8'
            );
        }
    }
    if (count($groupoptions) > 1) {
        $toolbar .= ui::dropdown(get_string('group'), $base, 'group', $groupoptions, (string) $groupid);
    }
}
$toolbar .= ui::dropdown(get_string('sortby'), $base, 'sort', [
    'risk' => ['label' => get_string('sort_risk', 'local_lmslabs_coach'),
        'description' => get_string('sort_risk_desc', 'local_lmslabs_coach')],
    'name' => get_string('sort_name', 'local_lmslabs_coach'),
    'progress' => get_string('sort_progress', 'local_lmslabs_coach'),
    'lastvisit' => get_string('sort_lastvisit', 'local_lmslabs_coach'),
], $sort);
$html .= html_writer::div(html_writer::div(
    html_writer::div(html_writer::tag(
        'h2',
        get_string('cohort_heading', 'local_lmslabs_coach'),
        ['class' => 'lmc-h2']
    ) . html_writer::div(
        get_string('risk_rules_note', 'local_lmslabs_coach'),
        'lmc-small lmc-muted lmc-mt-4'
    )) .
    html_writer::div($toolbar, 'lmc-toolbar'),
    'lmc-card-head'
) . $table, 'lmc-card');

// Question difficulty and marking queue.
$qhtml = '';
$canlink = has_capability('local/lmslabs_coach:managepolicy', $context);
$linkhtml = '';
foreach ($difficulty as $quiz) {
    if ($canlink) {
        $linkhtml .= html_writer::link(
            new moodle_url('/local/lmslabs_coach/questionlinks.php', ['cmid' => $quiz['cmid']]),
            icons::icon('book', 12) . ' ' . s($quiz['name']),
            ['class' => 'lmc-chip']
        );
    }
    foreach (array_slice($quiz['questions'], 0, 5) as $q) {
        if ($q['wrongpercent'] < 1) {
            continue;
        }
        $qhtml .= html_writer::tag('li', html_writer::span(icons::icon('target'), 'lmc-item-icon is-warning') .
            html_writer::div(
                html_writer::div(s($quiz['name']) . ' · Q' . $q['slot'] . ' ' . s($q['name']), 'lmc-item-title') .
                html_writer::div(get_string('difficulty_meta', 'local_lmslabs_coach', (object) $q) .
                ($q['section'] ? ' · ' . html_writer::link($q['sectionurl'], s($q['section'])) : ''), 'lmc-item-meta'),
                'lmc-item-body'
            ) . ui::badge($q['wrongpercent'] . '%', 'warning'), ['class' => 'lmc-item']);
    }
}
$mhtml = '';
foreach (array_slice($queue, 0, 8) as $m) {
    $mhtml .= html_writer::tag('li', html_writer::span(icons::icon('clock'), 'lmc-item-icon') .
        html_writer::div(html_writer::div(html_writer::link($m['url'], s($m['fullname'])), 'lmc-item-title') .
        html_writer::div(s($m['activity']) . (($m['kind'] ?? 'mark') !== 'mark'
            ? ' · ' . get_string('marking_kind_' . $m['kind'], 'local_lmslabs_coach') : ''), 'lmc-item-meta'), 'lmc-item-body') .
        ui::badge(
            get_string(
                $m['waitingdays'] > 1 ? 'waiting_days' : ($m['waitingdays'] == 1 ? 'waiting_oneday' : 'waiting_today'),
                'local_lmslabs_coach',
                $m['waitingdays']
            ),
            $m['waitingdays'] > 7 ? 'warning' : 'secondary'
        ), ['class' => 'lmc-item']);
}
$html .= html_writer::div(
    html_writer::div(html_writer::tag(
        'h2',
        get_string('difficulty_heading', 'local_lmslabs_coach'),
        ['class' => 'lmc-h2 lmc-mb-16']
    ) .
        ($qhtml ? html_writer::tag('ul', $qhtml, ['class' => 'lmc-list'])
            : html_writer::div(get_string('nodifficulty', 'local_lmslabs_coach'), 'lmc-muted lmc-small')) .
        ($linkhtml ? html_writer::div(
            html_writer::div(get_string('qlinks_link', 'local_lmslabs_coach'), 'lmc-label') .
            html_writer::div($linkhtml, 'lmc-suggestions lmc-suggestions-flush'),
            'lmc-section'
        ) : ''), 'lmc-card') .
    html_writer::div(html_writer::tag(
        'h2',
        get_string('marking_heading', 'local_lmslabs_coach'),
        ['class' => 'lmc-h2 lmc-mb-16']
    ) .
        ($mhtml ? html_writer::tag('ul', $mhtml, ['class' => 'lmc-list'])
            : html_writer::div(get_string('nomarking', 'local_lmslabs_coach'), 'lmc-muted lmc-small')), 'lmc-card'),
    'lmc-grid lmc-grid-auto lmc-mt-16'
);

$html .= html_writer::tag(
    'p',
    icons::icon('shield', 12) . ' ' . get_string('insights_privacy', 'local_lmslabs_coach'),
    ['class' => 'lmc-small lmc-muted lmc-mt-24']
);
$html .= html_writer::end_div() . html_writer::end_div();
echo $html;
echo $OUTPUT->footer();
