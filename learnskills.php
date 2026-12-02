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
$meta = fn(int $n, int $minutes) => s(get_string('ls_lessonof', 'local_lmslabs_coach', (object) ['n' => $n,
    'total' => count(learning_skills::LESSONS)])) . ' · ' . s(get_string('ls_minutes', 'local_lmslabs_coach', $minutes));
$iconchip = fn(string $icon) => html_writer::span(icons::icon($icon, 20), 'lmc-ls-tile-icon', ['aria-hidden' => 'true']);
$lessonurl = fn(string $key) => new moodle_url('/local/lmslabs_coach/learnskills.php', ['courseid' => $courseid, 'lesson' => $key]);

panel::appearance();
echo $OUTPUT->header();
echo html_writer::start_tag('div', panel::root_attributes()) . html_writer::start_div('lmc-page');
echo html_writer::tag('header', html_writer::div(
    html_writer::tag('p', get_string('pluginname', 'local_lmslabs_coach'), ['class' => 'lmc-eyebrow']) .
    html_writer::tag('h1', get_string('ls_page_title', 'local_lmslabs_coach'), ['class' => 'lmc-h1']) .
    html_writer::tag('p', get_string('ls_page_sub', 'local_lmslabs_coach'), ['class' => 'lmc-sub'])
) . html_writer::div(
    html_writer::span(icons::icon('graduation', 16) . ' ' . s(get_string(
        'ls_lessons_progress',
        'local_lmslabs_coach',
        (object) ['done' => $o['lessonsdone'], 'total' => $o['lessonstotal']]
    )), 'lmc-pill is-accent') .
    html_writer::link(
        new moodle_url('/local/lmslabs_coach/index.php', ['courseid' => $courseid]),
        get_string('ls_backcoach', 'local_lmslabs_coach'),
        ['class' => 'lmc-btn lmc-btn-sm']
    ),
    'lmc-toolbar'
), ['class' => 'lmc-hero']);

// Main column: one lesson, or all of them.
$main = '';
if ($lesson !== '') {
    $l = learning_skills::lesson($lesson);
    $keys = array_keys(learning_skills::LESSONS);
    $index = array_search($lesson, $keys, true);
    $done = in_array($lesson, array_column(array_filter($o['lessons'], fn($x) => $x['done']), 'key'), true);
    $nextkey = $keys[$index + 1] ?? null;

    $head = html_writer::div(
        html_writer::span(icons::icon($l['icon'], 22), 'lmc-ls-lesson-icon', ['aria-hidden' => 'true']) .
        html_writer::div(
            html_writer::div($meta($index + 1, $l['minutes']), 'lmc-label') .
            html_writer::tag('h2', s($l['title']), ['class' => 'lmc-ls-lesson-title']) .
            html_writer::tag('p', s($l['summary']), ['class' => 'lmc-muted lmc-mt-4 lmc-mb-0']),
            'lmc-flex-1'
        ) . ($done ? ui::status('complete', get_string('ls_done', 'local_lmslabs_coach')) : ''),
        'lmc-ls-lesson-head'
    );
    $why = html_writer::div(
        html_writer::div(get_string('ls_why', 'local_lmslabs_coach'), 'lmc-label') .
        html_writer::tag('p', s($l['why']), ['class' => 'lmc-ls-why']),
        'lmc-ls-block'
    );
    $say = '';
    foreach ($l['try'] as $line) {
        $say .= html_writer::tag('li', html_writer::span(icons::icon('check', 12), 'lmc-ls-say-icon', ['aria-hidden' => 'true']) .
            html_writer::tag('q', s($line)), ['class' => 'lmc-ls-say is-good']);
    }
    $say .= html_writer::tag('li', html_writer::span(icons::icon('x', 12), 'lmc-ls-say-icon', ['aria-hidden' => 'true']) .
        html_writer::span(get_string('ls_avoid', 'local_lmslabs_coach') . ':', 'lmc-visually-hidden') .
        html_writer::tag('q', s($l['avoid'])), ['class' => 'lmc-ls-say is-bad']);
    $try = html_writer::div(
        html_writer::div(
            html_writer::span(get_string('ls_try', 'local_lmslabs_coach'), 'lmc-label') .
            html_writer::span(
                get_string('ls_avoid', 'local_lmslabs_coach'),
                'lmc-label lmc-ls-avoid-label',
                ['aria-hidden' => 'true']
            ),
            'lmc-ls-say-head'
        ) . html_writer::tag('ul', $say, ['class' => 'lmc-ls-says']),
        'lmc-ls-block'
    );

    // Quick check.
    $choices = '';
    foreach ($l['options'] as $i => $option) {
        $state = '';
        if ($result && $picked === $i) {
            $state = $result['correct'] ? ' is-right' : ' is-wrong';
        }
        $attrs = ['type' => 'radio', 'name' => 'answer', 'value' => $i, 'class' => 'lmc-choice-input', 'id' => 'lmc-ls-o' . $i,
            'required' => 'required'];
        if ($picked === $i) {
            $attrs['checked'] = 'checked';
        }
        $choices .= html_writer::empty_tag('input', $attrs) . html_writer::tag(
            'label',
            html_writer::span(chr(65 + $i), 'lmc-choice-key', ['aria-hidden' => 'true']) . html_writer::span(s($option)),
            ['class' => 'lmc-choice' . $state, 'for' => 'lmc-ls-o' . $i]
        );
    }
    $feedback = '';
    if ($result) {
        $feedback = html_writer::div(
            html_writer::span(
                icons::icon($result['correct'] ? 'check' : 'lightbulb', 18),
                'lmc-ls-feedback-icon',
                ['aria-hidden' => 'true']
            ) .
            html_writer::div(html_writer::tag('strong', get_string(
                $result['correct'] ? 'ls_correct' : 'ls_notquite',
                'local_lmslabs_coach'
            )) . html_writer::tag('p', s($result['feedback']), ['class' => 'lmc-mb-0'])),
            'lmc-ls-feedback ' . ($result['correct'] ? 'is-success' : 'is-warning'),
            ['role' => 'status']
        );
    }
    $correct = $result && $result['correct'];
    $actions = $correct
        ? html_writer::link(
            $coachurl($l['mode']),
            get_string('ls_tryit', 'local_lmslabs_coach') . ' ' . icons::icon('arrow', 16),
            ['class' => 'lmc-btn lmc-btn-primary']
        ) .
          ($nextkey ? html_writer::link(
              $lessonurl($nextkey),
              get_string('ls_nextlessonbtn', 'local_lmslabs_coach'),
              ['class' => 'lmc-btn']
          ) : '')
        : html_writer::tag(
            'button',
            get_string($result ? 'ls_tryagain' : 'ls_check_submit', 'local_lmslabs_coach'),
            ['type' => 'submit', 'class' => 'lmc-btn lmc-btn-primary']
        ) .
          html_writer::link($coachurl($l['mode']), get_string('ls_tryit', 'local_lmslabs_coach'), ['class' => 'lmc-btn']);
    $check = html_writer::tag(
        'form',
        html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]) .
        html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'check']) .
        html_writer::tag(
            'fieldset',
            html_writer::tag('legend', html_writer::div(get_string('ls_check', 'local_lmslabs_coach') . ' · ' .
                get_string('ls_check_desc', 'local_lmslabs_coach'), 'lmc-label') .
                html_writer::div(s($l['question']), 'lmc-ls-question')) .
            html_writer::div($choices, 'lmc-choices', ['role' => 'radiogroup']),
            ['class' => 'lmc-ls-fieldset']
        ) .
        $feedback . html_writer::div($actions, 'lmc-ls-actions'),
        ['method' => 'post', 'action' => $url->out(false), 'class' => 'lmc-ls-block lmc-ls-check']
    );

    $main = html_writer::link(
        new moodle_url('/local/lmslabs_coach/learnskills.php', ['courseid' => $courseid]),
        icons::icon('arrow', 12) . ' ' . get_string('ls_back', 'local_lmslabs_coach'),
        ['class' => 'lmc-ls-backlink']
    ) .
        html_writer::tag('article', $head . $why . $try . $check, ['class' => 'lmc-card lmc-ls-lesson']);
} else {
    $cards = '';
    foreach ($o['lessons'] as $i => $item) {
        $isnext = $item['key'] === $o['nextlesson'];
        $cards .= html_writer::link(
            $lessonurl($item['key']),
            html_writer::div(
                $iconchip(learning_skills::LESSONS[$item['key']][0]) .
                ($item['done'] ? ui::status('complete', get_string('ls_done', 'local_lmslabs_coach'))
                    : ($isnext ? ui::badge(get_string('ls_suggested', 'local_lmslabs_coach'), 'primary') : '')),
                'lmc-ls-card-top'
            ) .
            html_writer::div(s($item['title']), 'lmc-ls-card-title') .
            html_writer::div(s($item['summary']), 'lmc-item-meta') .
            html_writer::div(
                html_writer::span(
                    $meta($i + 1, $item['minutes']),
                    'lmc-small lmc-muted'
                ) .
                html_writer::span(get_string($item['done'] ? 'ls_review' : 'ls_start', 'local_lmslabs_coach') . ' ' .
                    icons::icon('arrow', 12), 'lmc-ls-card-go'),
                'lmc-ls-card-foot'
            ),
            ['class' => 'lmc-card lmc-ls-card' . ($item['done'] ? ' is-done' : '') . ($isnext ? ' is-next' : '')]
        );
    }
    $main = html_writer::div($cards, 'lmc-ls-cards');
}

// Side column: the learner's habits, and a way into each learning mode.
$learn = panel::learn($courseid, (int) $USER->id);
$habits = '';
foreach ($learn['habits'] as $h) {
    $dots = implode('', array_map(fn($d) => html_writer::tag('i', '', $d['on'] ? ['class' => 'is-on'] : []), $h['dots']));
    $habits .= html_writer::tag(
        'li',
        html_writer::span($h['icon'], 'lmc-ls-habit-icon', ['aria-hidden' => 'true']) .
        html_writer::div(
            html_writer::div(s($h['label']), 'lmc-item-title') . html_writer::div(s($h['desc']), 'lmc-item-meta'),
            'lmc-item-body'
        ) .
        html_writer::div(
            html_writer::span(
                html_writer::tag('strong', $h['value']) . ' ' . html_writer::tag('small', s($h['unit'])),
                'lmc-ls-habit-figure'
            ) .
            html_writer::span($dots, 'lmc-ls-dots', ['aria-hidden' => 'true']),
            'lmc-ls-habit-side'
        ),
        ['class' => 'lmc-item lmc-ls-habit-row' . ($h['ison'] ? ' is-on' : '')]
    );
}
$modes = '';
foreach ($learn['tiles'] as $m) {
    $modes .= html_writer::link(
        $coachurl($m['mode']),
        html_writer::span($m['iconlg'], 'lmc-ls-tile-icon', ['aria-hidden' => 'true']) .
        html_writer::span(html_writer::tag('strong', s($m['title'])) . html_writer::span(s($m['summary'])), 'lmc-ls-tile-text'),
        ['class' => 'lmc-ls-tile']
    );
}
$side = html_writer::tag(
    'section',
    html_writer::div(html_writer::tag('h2', get_string('ls_habits', 'local_lmslabs_coach'), ['class' => 'lmc-h2']) .
        html_writer::span(get_string('ls_thisweek', 'local_lmslabs_coach'), 'lmc-label'), 'lmc-card-head') .
    html_writer::tag('ul', $habits, ['class' => 'lmc-list']) .
    html_writer::tag(
        'p',
        $learn['hashabits'] ? s($learn['activedays']) : get_string('ls_nohabits', 'local_lmslabs_coach'),
        ['class' => 'lmc-small lmc-muted lmc-mt-16 lmc-mb-0']
    ),
    ['class' => 'lmc-card']
) .
    html_writer::tag(
        'section',
        html_writer::tag('h2', get_string('ls_practise', 'local_lmslabs_coach'), ['class' => 'lmc-h2']) .
        html_writer::tag('p', get_string('ls_practise_desc', 'local_lmslabs_coach'), ['class' => 'lmc-small lmc-muted lmc-mt-4']) .
        html_writer::div($modes, 'lmc-ls-tiles lmc-ls-tiles-stack') .
        html_writer::tag(
            'p',
            icons::icon('shield', 12) . ' ' . get_string('ls_private', 'local_lmslabs_coach'),
            ['class' => 'lmc-ls-private']
        ),
        ['class' => 'lmc-card']
    );

echo html_writer::div(html_writer::div($main) . html_writer::tag('aside', $side), 'lmc-grid lmc-grid-main');
echo html_writer::end_div() . html_writer::end_tag('div');
echo $OUTPUT->footer();
