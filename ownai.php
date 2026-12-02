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
 * Use your own AI: a learner connects the AI app they already use (Claude, ChatGPT or another MCP app) to their
 * courses, chooses how they like material shown, and sees and disconnects their connected apps.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_lmslabs_coach\local\ai_apps;
use local_lmslabs_coach\local\learning_style;
use local_lmslabs_coach\output\icons;
use local_lmslabs_coach\output\ui;

require_login(null, false);
if (isguestuser()) {
    throw new require_login_exception('Guests cannot connect an AI app');
}
$context = context_user::instance($USER->id);
$url = new moodle_url('/local/lmslabs_coach/ownai.php');
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('standard');
$PAGE->set_title(get_string('ownai_title', 'local_lmslabs_coach'));
$PAGE->set_heading(fullname($USER));

$action = optional_param('action', '', PARAM_ALPHA);
if ($action && confirm_sesskey()) {
    if ($action === 'style') {
        learning_style::set((int) $USER->id, [
            'chunk' => optional_param('chunk', 'standard', PARAM_ALPHA),
            'format' => optional_param('format', 'steps', PARAM_ALPHA),
            'plain' => optional_param('plain', 0, PARAM_BOOL),
            'checks' => optional_param('checks', 0, PARAM_BOOL),
            'focus' => optional_param('focus', 0, PARAM_BOOL),
            'examples' => optional_param('examples', 0, PARAM_BOOL),
        ]);
        redirect(
            new moodle_url($url, [], 'style'),
            get_string('ownai_style_saved', 'local_lmslabs_coach'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    } else if ($action === 'disconnect') {
        ai_apps::disconnect_app((int) $USER->id, required_param('app', PARAM_ALPHANUM));
        redirect(
            new moodle_url($url, [], 'apps'),
            get_string('ownai_disconnected', 'local_lmslabs_coach'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }
}

$enabled = ai_apps::enabled();
$allowed = ai_apps::allowed();
$connector = ai_apps::connector_url();
$connections = ai_apps::connections((int) $USER->id);
$style = learning_style::get((int) $USER->id);

\local_lmslabs_coach\output\panel::appearance();
$PAGE->requires->js_amd_inline("
require([], function() {
    document.querySelectorAll('[data-lmc-copy]').forEach(function(button) {
        button.addEventListener('click', function() {
            var target = document.getElementById(button.getAttribute('data-lmc-copy'));
            if (!target || !navigator.clipboard) {
                return;
            }
            navigator.clipboard.writeText(target.value || target.textContent).then(function() {
                var label = button.querySelector('.lmc-copy-label');
                var was = label.textContent;
                label.textContent = button.getAttribute('data-lmc-copied');
                setTimeout(function() { label.textContent = was; }, 1800);
            });
        });
    });
});");
echo $OUTPUT->header();

$html = html_writer::start_tag('div', \local_lmslabs_coach\output\panel::root_attributes());
$html .= html_writer::start_div('lmc-page lmc-ownai');
$html .= html_writer::tag('header', html_writer::div(
    html_writer::tag('p', get_string('pluginname', 'local_lmslabs_coach'), ['class' => 'lmc-eyebrow']) .
    html_writer::tag('h1', get_string('ownai_title', 'local_lmslabs_coach'), ['class' => 'lmc-h1']) .
    html_writer::tag('p', get_string('ownai_sub', 'local_lmslabs_coach'), ['class' => 'lmc-sub'])
), ['class' => 'lmc-hero']);

if (!$enabled) {
    $html .= html_writer::div(html_writer::div(
        html_writer::span(icons::icon('lock', 16), 'lmc-item-icon') .
        html_writer::div(
            html_writer::div(get_string('ownai_off_title', 'local_lmslabs_coach'), 'lmc-item-title') .
            html_writer::div(get_string('ownai_off', 'local_lmslabs_coach'), 'lmc-item-meta'),
            'lmc-item-body'
        ),
        'lmc-item'
    ), 'lmc-card lmc-mb-16');
} else {
    // Step 1: the connector address.
    $address = $connector !== '' ?
        html_writer::div(
            html_writer::empty_tag('input', ['type' => 'text', 'readonly' => 'readonly', 'value' => $connector,
                'id' => 'lmc-ownai-url', 'class' => 'lmc-input lmc-ownai-url',
                'aria-label' => get_string('ownai_address', 'local_lmslabs_coach')]) .
            html_writer::tag('button', icons::icon('copy', 16) . html_writer::span(get_string(
                'ownai_copy',
                'local_lmslabs_coach'
            ), 'lmc-copy-label'), ['type' => 'button', 'class' => 'lmc-btn',
                'data-lmc-copy' => 'lmc-ownai-url', 'data-lmc-copied' => get_string('ownai_copied', 'local_lmslabs_coach')]),
            'lmc-ownai-copyrow'
        ) :
        html_writer::div(get_string('ownai_noaddress', 'local_lmslabs_coach'), 'lmc-small lmc-muted');

    // The apps the organisation allows, each with its own steps.
    $apps = '';
    foreach (['claude' => 'sparkles', 'chatgpt' => 'messagetext', 'other' => 'plug'] as $app => $icon) {
        if (!in_array($app, $allowed, true)) {
            continue;
        }
        $steps = '';
        foreach ([1, 2, 3] as $n) {
            $steps .= html_writer::tag('li', get_string('ownai_' . $app . '_step' . $n, 'local_lmslabs_coach'));
        }
        $apps .= html_writer::div(
            html_writer::div(
                html_writer::span(icons::icon($icon, 20), 'lmc-ownai-appicon') .
                html_writer::div(
                    html_writer::tag('h3', $app === 'other' ? get_string('ownai_otherapps', 'local_lmslabs_coach')
                        : ai_apps::name($app), ['class' => 'lmc-item-title']) .
                    html_writer::div(get_string('ownai_' . $app . '_plan', 'local_lmslabs_coach'), 'lmc-item-meta'),
                    'lmc-item-body'
                ),
                'lmc-ownai-apphead'
            ) .
            html_writer::tag('ol', $steps, ['class' => 'lmc-ownai-steps']),
            'lmc-card lmc-ownai-app'
        );
    }
    $html .= html_writer::tag(
        'section',
        html_writer::div(
            html_writer::span('1', 'lmc-ownai-num', ['aria-hidden' => 'true']) .
            html_writer::div(
                html_writer::tag('h2', get_string('ownai_step_address', 'local_lmslabs_coach'), ['class' => 'lmc-h2']) .
                html_writer::tag(
                    'p',
                    get_string('ownai_step_address_desc', 'local_lmslabs_coach'),
                    ['class' => 'lmc-small lmc-muted lmc-mb-8']
                ) . $address,
                'lmc-flex-1'
            ),
            'lmc-ownai-stephead'
        ),
        ['class' => 'lmc-card lmc-mb-16']
    );
    $html .= html_writer::tag(
        'section',
        html_writer::div(
            html_writer::span('2', 'lmc-ownai-num', ['aria-hidden' => 'true']) .
            html_writer::div(
                html_writer::tag('h2', get_string('ownai_step_app', 'local_lmslabs_coach'), ['class' => 'lmc-h2']) .
                html_writer::tag(
                    'p',
                    get_string('ownai_step_app_desc', 'local_lmslabs_coach'),
                    ['class' => 'lmc-small lmc-muted lmc-mb-0']
                ),
                'lmc-flex-1'
            ),
            'lmc-ownai-stephead lmc-mb-16'
        ) .
        ($apps !== '' ? html_writer::div($apps, 'lmc-ownai-apps') :
            html_writer::div(get_string('ownai_noapps', 'local_lmslabs_coach'), 'lmc-small lmc-muted')),
        ['class' => 'lmc-mb-16']
    );
}

// What the AI can and can't do.
$cans = '';
foreach (['own', 'material', 'style', 'yes'] as $key) {
    $cans .= html_writer::tag(
        'li',
        html_writer::span(icons::icon('check', 16), 'lmc-item-icon is-success') .
        html_writer::div(get_string('ownai_can_' . $key, 'local_lmslabs_coach'), 'lmc-item-body lmc-small'),
        ['class' => 'lmc-item']
    );
}
$cants = '';
foreach (['others', 'exam', 'submit', 'grade'] as $key) {
    $cants .= html_writer::tag(
        'li',
        html_writer::span(icons::icon('x', 16), 'lmc-item-icon is-danger') .
        html_writer::div(get_string('ownai_cant_' . $key, 'local_lmslabs_coach'), 'lmc-item-body lmc-small'),
        ['class' => 'lmc-item']
    );
}
$html .= html_writer::div(
    html_writer::div(html_writer::tag('h2', get_string('ownai_can', 'local_lmslabs_coach'), ['class' => 'lmc-h2']) .
        html_writer::tag('ul', $cans, ['class' => 'lmc-list']), 'lmc-card') .
    html_writer::div(html_writer::tag('h2', get_string('ownai_cant', 'local_lmslabs_coach'), ['class' => 'lmc-h2']) .
        html_writer::tag('ul', $cants, ['class' => 'lmc-list']), 'lmc-card'),
    'lmc-grid lmc-cols-2 lmc-mb-16'
);

// How I like to learn: chunk size and format as choice cards, then switches.
$choice = function (string $name, string $value, bool $checked, string $icon, string $label, string $hint): string {
    $id = html_writer::random_id('lmc-st-');
    return html_writer::empty_tag('input', ['type' => 'radio', 'name' => $name, 'value' => $value, 'id' => $id,
            'class' => 'lmc-choice-input'] + ($checked ? ['checked' => 'checked'] : [])) .
        html_writer::tag('label', html_writer::span(icons::icon($icon, 20), 'lmc-choice-icon') .
            html_writer::span(
                html_writer::span(s($label), 'lmc-choice-label') . html_writer::span(s($hint), 'lmc-choice-hint'),
                'lmc-choice-text'
            ), ['for' => $id, 'class' => 'lmc-choice']);
};
$chunks = '';
foreach (['short' => 'stopwatch', 'standard' => 'hourglass', 'long' => 'bookopen'] as $value => $icon) {
    $chunks .= $choice(
        'chunk',
        $value,
        $style['chunk'] === $value,
        $icon,
        get_string('style_chunk_' . $value, 'local_lmslabs_coach'),
        get_string(
            'style_chunk_' . $value . '_hint',
            'local_lmslabs_coach'
        )
    );
}
$formats = '';
foreach (['steps' => 'listcheck', 'summary' => 'eye', 'story' => 'comments', 'questions' => 'helpcircle'] as $value => $icon) {
    $formats .= $choice(
        'format',
        $value,
        $style['format'] === $value,
        $icon,
        get_string('style_format_' . $value, 'local_lmslabs_coach'),
        get_string(
            'style_format_' . $value . '_hint',
            'local_lmslabs_coach'
        )
    );
}
$switches = '';
foreach (['plain', 'checks', 'focus', 'examples'] as $flag) {
    $switches .= html_writer::div(ui::switch(
        $flag,
        $style[$flag],
        get_string('style_' . $flag, 'local_lmslabs_coach'),
        get_string('style_' . $flag . '_hint', 'local_lmslabs_coach')
    ), 'lmc-check');
}
$html .= html_writer::tag(
    'section',
    html_writer::tag('h2', get_string('style_heading', 'local_lmslabs_coach'), ['class' => 'lmc-h2']) .
    html_writer::tag('p', get_string('style_desc', 'local_lmslabs_coach'), ['class' => 'lmc-small lmc-muted']) .
    html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false)]) .
    html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]) .
    html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'style']) .
    html_writer::tag(
        'fieldset',
        html_writer::tag(
            'legend',
            get_string('style_chunk', 'local_lmslabs_coach'),
            ['class' => 'lmc-label']
        ) . html_writer::div($chunks, 'lmc-choices lmc-choices-tiles lmc-ownai-choices'),
        ['class' => 'lmc-ls-fieldset']
    ) .
    html_writer::tag(
        'fieldset',
        html_writer::tag(
            'legend',
            get_string('style_format', 'local_lmslabs_coach'),
            ['class' => 'lmc-label']
        ) . html_writer::div($formats, 'lmc-choices lmc-choices-tiles lmc-ownai-choices'),
        ['class' => 'lmc-ls-fieldset lmc-mt-16']
    ) .
    html_writer::div($switches, 'lmc-mt-16') .
    html_writer::div(
        html_writer::span(
            icons::icon('userlock', 12) . ' ' . get_string('style_private', 'local_lmslabs_coach'),
            'lmc-small lmc-muted lmc-flex-1'
        ) .
        html_writer::tag('button', get_string('savechanges'), ['type' => 'submit', 'class' => 'lmc-btn lmc-btn-primary']),
        'lmc-actions lmc-mt-16'
    ) .
    html_writer::end_tag('form'),
    ['class' => 'lmc-card lmc-mb-16', 'id' => 'style']
);

// Connected apps.
$list = '';
foreach ($connections as $connection) {
    $disconnect = new moodle_url($url, ['action' => 'disconnect', 'app' => $connection['key'],
        'sesskey' => sesskey()]);
    $meta = get_string('ownai_since', 'local_lmslabs_coach', userdate(
        $connection['since'],
        get_string('strftimedate', 'langconfig')
    ));
    if ($connection['lastused']) {
        $meta .= ' · ' . get_string('ownai_lastused', 'local_lmslabs_coach', userdate(
            $connection['lastused'],
            get_string('strftimedatetimeshort', 'langconfig')
        ));
    }
    $list .= html_writer::tag(
        'li',
        html_writer::span(icons::icon($connection['app'] === 'chatgpt' ? 'messagetext' :
            ($connection['app'] === 'claude' ? 'sparkles' : 'plug'), 16), 'lmc-item-icon') .
        html_writer::div(html_writer::div(s($connection['name']), 'lmc-item-title') . html_writer::div(
            s($meta),
            'lmc-item-meta'
        ), 'lmc-item-body') .
        html_writer::link(
            $disconnect,
            get_string('ownai_disconnect', 'local_lmslabs_coach'),
            ['class' => 'lmc-btn lmc-btn-sm lmc-btn-danger',
            'aria-label' => get_string(
                'ownai_disconnect_app',
                'local_lmslabs_coach',
                $connection['name']
            )]
        ),
        ['class' => 'lmc-item']
    );
}
$html .= html_writer::tag(
    'section',
    html_writer::tag('h2', get_string('ownai_connected', 'local_lmslabs_coach'), ['class' => 'lmc-h2']) .
    ($list !== '' ? html_writer::tag('ul', $list, ['class' => 'lmc-list']) :
        html_writer::div(get_string('ownai_none', 'local_lmslabs_coach'), 'lmc-small lmc-muted')),
    ['class' => 'lmc-card', 'id' => 'apps']
);

$html .= html_writer::end_div() . html_writer::end_div();
echo $html;
echo $OUTPUT->footer();
