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

$plugin = 'local_lmslabs_coach';
$tile = fn(string $label, string $value, string $sub = '') => ['label' => $label, 'figure' => $value, 'foothtml' => s($sub)];

// Learners.
$learners = [];
foreach ($data['learners'] as $l) {
    $initials = core_text::strtoupper(core_text::substr($l['fullname'], 0, 1) .
        core_text::substr(strrchr(' ' . $l['fullname'], ' '), 1, 1));
    $heat = [];
    $heatlabels = [];
    foreach ($l['sections'] as $i => $ratio) {
        $label = $data['sections'][$i]['name'] . ': ' . round($ratio * 100) . '%';
        $heatlabels[] = $label;
        $alpha = $ratio > 0 ? 0.18 + 0.82 * $ratio : 0;
        $heat[] = ['title' => $label, 'style' => $ratio > 0
            ? 'background: color-mix(in srgb, var(--lmc-accent) ' . round($alpha * 100) . '%, transparent)' : ''];
    }
    $flags = '';
    foreach ($l['flags'] as $flag) {
        $tone = in_array($flag['code'], ['overdue', 'belowpass'], true) ? 'danger' : 'warning';
        $flags .= ui::badge($flag['label'], $tone, null, ['class' => 'lmc-flag', 'title' => $flag['rule']]) . ' ';
    }
    if (!$flags) {
        $flags = ui::badge(get_string('ontrack', $plugin), 'success', 'check');
    }
    $learners[] = [
        'initials' => $initials,
        'fullname' => $l['fullname'],
        'logurl' => $canlog ? (new moodle_url('/local/lmslabs_coach/coachlog.php', ['courseid' => $courseid,
            'userid' => $l['userid']]))->out(false) : '',
        'percent' => $l['percent'],
        'grade' => $l['grade'] !== null ? round($l['grade']) . '%' : '–',
        'heat' => $heat,
        'heatlabel' => implode(', ', $heatlabels),
        'lastvisit' => $l['lastaccess'] ? format_time(time() - $l['lastaccess']) : get_string('never'),
        'flagshtml' => $flags,
        'suggestion' => (string) $l['suggestion'],
    ];
}

// Filters: MDS dropdowns with single-select items, one consistent pattern for the group and the sort order.
$base = new moodle_url('/local/lmslabs_coach/cohort.php', ['courseid' => $courseid, 'group' => $groupid, 'sort' => $sort]);
$toolbar = '';
if (groups_get_course_groupmode($course) != NOGROUPS) {
    $limited = \local_lmslabs_coach\local\access::viewer_groups($course);
    $groupoptions = [0 => get_string($limited === null ? 'allparticipants' : 'group_all_mine', $limited === null ? 'moodle'
        : $plugin)];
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
    'risk' => ['label' => get_string('sort_risk', $plugin), 'description' => get_string('sort_risk_desc', $plugin)],
    'name' => get_string('sort_name', $plugin),
    'progress' => get_string('sort_progress', $plugin),
    'lastvisit' => get_string('sort_lastvisit', $plugin),
], $sort);

// Question difficulty and marking queue.
$questions = [];
$quizlinks = [];
$canlink = has_capability('local/lmslabs_coach:managepolicy', $context);
foreach ($difficulty as $quiz) {
    if ($canlink) {
        $quizlinks[] = ['url' => (new moodle_url('/local/lmslabs_coach/questionlinks.php', ['cmid' => $quiz['cmid']]))->out(false),
            'name' => $quiz['name'], 'bookicon' => icons::icon('book', 12)];
    }
    foreach (array_slice($quiz['questions'], 0, 5) as $q) {
        if ($q['wrongpercent'] < 1) {
            continue;
        }
        $questions[] = [
            'title' => $quiz['name'] . ' · Q' . $q['slot'] . ' ' . $q['name'],
            'meta' => get_string('difficulty_meta', $plugin, (object) $q),
            'section' => (string) $q['section'],
            'sectionurl' => $q['section'] ? (string) $q['sectionurl'] : '',
            'badgehtml' => ui::badge($q['wrongpercent'] . '%', 'warning'),
        ];
    }
}
$marking = [];
foreach (array_slice($queue, 0, 8) as $m) {
    $marking[] = [
        'url' => (string) $m['url'],
        'fullname' => $m['fullname'],
        'activity' => $m['activity'] . (($m['kind'] ?? 'mark') !== 'mark'
            ? ' · ' . get_string('marking_kind_' . $m['kind'], $plugin) : ''),
        'badgehtml' => ui::badge(
            get_string(
                $m['waitingdays'] > 1 ? 'waiting_days' : ($m['waitingdays'] == 1 ? 'waiting_oneday' : 'waiting_today'),
                $plugin,
                $m['waitingdays']
            ),
            $m['waitingdays'] > 7 ? 'warning' : 'secondary'
        ),
    ];
}
$root = \local_lmslabs_coach\output\panel::root_attributes();
echo $OUTPUT->render_from_template('local_lmslabs_coach/cohort', [
    'rootclass' => $root['class'],
    'rootstyle' => $root['style'] ?? '',
    'tiles' => [
        $tile(get_string('tile_learners', $plugin), (string) $data['summary']['total']),
        $tile(get_string('tile_average', $plugin), $data['summary']['averageprogress'] . '%'),
        $tile(get_string('tile_atrisk', $plugin), (string) $data['summary']['atrisk'], get_string('tile_atrisk_sub', $plugin)),
        $tile(get_string('tile_tomark', $plugin), (string) count($queue)),
    ],
    'toolbarhtml' => $toolbar,
    'haslearners' => !empty($learners),
    'learners' => $learners,
    'sectionnames' => implode(' · ', array_map(fn($s) => $s['name'], $data['sections'])),
    'questions' => $questions,
    'hasquestions' => !empty($questions),
    'quizlinks' => $quizlinks,
    'hasquizlinks' => !empty($quizlinks),
    'marking' => $marking,
    'hasmarking' => !empty($marking),
    'targeticon' => icons::icon('target'),
    'clockicon' => icons::icon('clock'),
    'shieldicon' => icons::icon('shield', 12),
]);
echo $OUTPUT->footer();
