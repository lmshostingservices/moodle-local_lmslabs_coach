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
 * Learn with AI: short lessons on using AI to build real knowledge and skills, the learner's own habits, and a way
 * into each learning mode with the coach. Private to the learner; nothing here is graded or seen by trainers.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_lmslabs_coach\local\learning_skills;
use local_lmslabs_coach\output\icons;
use local_lmslabs_coach\output\panel;
use local_lmslabs_coach\output\ui;

$courseid = required_param('courseid', PARAM_INT);
$lesson = optional_param('lesson', '', PARAM_ALPHA);
$course = get_course($courseid);
require_login($course);
$context = context_course::instance($courseid);
require_capability('local/lmslabs_coach:usecoach', $context);

$params = ['courseid' => $courseid] + ($lesson !== '' ? ['lesson' => $lesson] : []);
$url = new moodle_url('/local/lmslabs_coach/learnskills.php', $params);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('ls_page_title', 'local_lmslabs_coach') . ': ' . format_string($course->shortname));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->add_body_class('lmc-body');

$status = \local_lmslabs_coach\licensing\licence::status();
$available = $status['valid'] && \local_lmslabs_coach\licensing\licence::course_allowed($courseid)
    && \local_lmslabs_coach\local\nudges::course_enabled($courseid);
if (!$available || !learning_skills::enabled()) {
    panel::appearance();
    echo $OUTPUT->header();
    echo $OUTPUT->notification(get_string($available ? 'ls_off' : 'coursenotenabled', 'local_lmslabs_coach'), 'info');
    echo $OUTPUT->footer();
    exit;
}
if ($lesson !== '' && !learning_skills::valid_lesson($lesson)) {
    throw new moodle_exception('invalidparameter', 'debug');
}

// The quick check: fixed answers, checked by Moodle (never by the AI), never graded.
$result = null;
$picked = null;
if ($lesson !== '' && optional_param('action', '', PARAM_ALPHA) === 'check' && data_submitted() && confirm_sesskey()) {
    $picked = optional_param('answer', -1, PARAM_INT);
    if ($picked >= 0) {
        $result = learning_skills::check((int) $USER->id, $courseid, $lesson, $picked);
    }
}

$o = learning_skills::overview((int) $USER->id, $courseid);
$coachurl = fn(string $mode) => new moodle_url(
    '/local/lmslabs_coach/index.php',
    ['courseid' => $courseid, 'mode' => $mode],
    'lmc-chat-h'
);
$plugin = 'local_lmslabs_coach';
$meta = fn(int $n, int $minutes) => get_string('ls_lessonof', $plugin, (object) ['n' => $n,
    'total' => count(learning_skills::LESSONS)]) . ' · ' . get_string('ls_minutes', $plugin, $minutes);
$lessonurl = fn(string $key) => (new moodle_url('/local/lmslabs_coach/learnskills.php', ['courseid' => $courseid,
    'lesson' => $key]))->out(false);

// Main column: one lesson, or all of them.
$cards = [];
$lessondata = null;
if ($lesson !== '') {
    $l = learning_skills::lesson($lesson);
    $keys = array_keys(learning_skills::LESSONS);
    $index = array_search($lesson, $keys, true);
    $done = in_array($lesson, array_column(array_filter($o['lessons'], fn($x) => $x['done']), 'key'), true);
    $nextkey = $keys[$index + 1] ?? null;
    $options = [];
    foreach ($l['options'] as $i => $option) {
        $state = '';
        if ($result && $picked === $i) {
            $state = $result['correct'] ? ' is-right' : ' is-wrong';
        }
        $options[] = ['value' => $i, 'key' => chr(65 + $i), 'text' => $option, 'checked' => $picked === $i, 'state' => $state];
    }
    $lessondata = [
        'backurl' => (new moodle_url('/local/lmslabs_coach/learnskills.php', ['courseid' => $courseid]))->out(false),
        'backicon' => icons::icon('arrow', 12),
        'iconhtml' => icons::icon($l['icon'], 22),
        'meta' => $meta($index + 1, $l['minutes']),
        'title' => $l['title'],
        'summary' => $l['summary'],
        'donehtml' => $done ? ui::status('complete', get_string('ls_done', $plugin)) : '',
        'why' => $l['why'],
        'try' => array_map(fn($line) => ['text' => $line], $l['try']),
        'checkicon' => icons::icon('check', 12),
        'xicon' => icons::icon('x', 12),
        'avoid' => $l['avoid'],
        'actionurl' => $url->out(false),
        'sesskey' => sesskey(),
        'question' => $l['question'],
        'options' => $options,
        'hasresult' => (bool) $result,
        'correct' => $result && $result['correct'],
        'feedbackicon' => $result ? icons::icon($result['correct'] ? 'check' : 'lightbulb', 18) : '',
        'feedback' => $result ? $result['feedback'] : '',
        'tryurl' => $coachurl($l['mode'])->out(false),
        'arrowicon' => icons::icon('arrow', 16),
        'nexturl' => $nextkey ? $lessonurl($nextkey) : '',
    ];
} else {
    foreach ($o['lessons'] as $i => $item) {
        $isnext = $item['key'] === $o['nextlesson'];
        $cards[] = [
            'url' => $lessonurl($item['key']),
            'iconhtml' => icons::icon(learning_skills::LESSONS[$item['key']][0], 20),
            'statushtml' => $item['done'] ? ui::status('complete', get_string('ls_done', $plugin))
                : ($isnext ? ui::badge(get_string('ls_suggested', $plugin), 'primary') : ''),
            'title' => $item['title'],
            'summary' => $item['summary'],
            'meta' => $meta($i + 1, $item['minutes']),
            'go' => get_string($item['done'] ? 'ls_review' : 'ls_start', $plugin),
            'arrowicon' => icons::icon('arrow', 12),
            'done' => (bool) $item['done'],
            'next' => $isnext,
        ];
    }
}

// Side column: the learner's habits, and a way into each learning mode.
$learn = panel::learn($courseid, (int) $USER->id);
$habits = array_map(fn($h) => [
    'icon' => $h['icon'],
    'label' => $h['label'],
    'desc' => $h['desc'],
    'value' => $h['value'],
    'unit' => $h['unit'],
    'ison' => (bool) $h['ison'],
    'dots' => array_map(fn($d) => ['on' => (bool) $d['on']], $h['dots']),
], $learn['habits']);
$modes = array_map(fn($m) => [
    'url' => $coachurl($m['mode'])->out(false),
    'iconlg' => $m['iconlg'],
    'title' => $m['title'],
    'summary' => $m['summary'],
], $learn['tiles']);
$root = panel::root_attributes();

panel::appearance();
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_lmslabs_coach/learnskills', [
    'rootclass' => $root['class'],
    'rootstyle' => $root['style'] ?? '',
    'capicon' => icons::icon('graduation', 16),
    'progress' => get_string('ls_lessons_progress', $plugin, (object) ['done' => $o['lessonsdone'],
        'total' => $o['lessonstotal']]),
    'coachurl' => (new moodle_url('/local/lmslabs_coach/index.php', ['courseid' => $courseid]))->out(false),
    'islesson' => $lessondata !== null,
    'cards' => $cards,
    'lesson' => $lessondata,
    'habits' => $habits,
    'hashabits' => (bool) $learn['hashabits'],
    'activedays' => (string) ($learn['activedays'] ?? ''),
    'modes' => $modes,
    'shieldicon' => icons::icon('shield', 12),
]);
echo $OUTPUT->footer();
