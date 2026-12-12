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
$PAGE->requires->js_call_amd('local_lmslabs_coach/copy_button', 'init');

$plugin = 'local_lmslabs_coach';
$apps = [];
foreach (['claude' => 'sparkles', 'chatgpt' => 'messagetext', 'other' => 'plug'] as $app => $icon) {
    if (!in_array($app, $allowed, true)) {
        continue;
    }
    $apps[] = [
        'title' => $app === 'other' ? get_string('ownai_otherapps', $plugin) : ai_apps::name($app),
        'plan' => get_string('ownai_' . $app . '_plan', $plugin),
        'iconhtml' => icons::icon($icon, 20),
        'steps' => array_map(fn($n) => ['text' => get_string('ownai_' . $app . '_step' . $n, $plugin)], [1, 2, 3]),
    ];
}
$items = fn(string $prefix, array $keys, string $icon) => array_map(
    fn($key) => ['text' => get_string($prefix . $key, $plugin), 'iconhtml' => icons::icon($icon, 16)],
    $keys
);
$choices = function (string $name, array $options) use ($style, $plugin): array {
    $result = [];
    foreach ($options as $value => $icon) {
        $result[] = [
            'name' => $name,
            'value' => $value,
            'id' => html_writer::random_id('lmc-st-'),
            'checked' => $style[$name] === $value,
            'iconhtml' => icons::icon($icon, 20),
            'label' => get_string('style_' . $name . '_' . $value, $plugin),
            'hint' => get_string('style_' . $name . '_' . $value . '_hint', $plugin),
        ];
    }
    return $result;
};
$switches = array_map(fn($flag) => [
    'name' => $flag,
    'id' => html_writer::random_id('lmc-sw-'),
    'checked' => (bool) $style[$flag],
    'label' => get_string('style_' . $flag, $plugin),
    'help' => get_string('style_' . $flag . '_hint', $plugin),
], ['plain', 'checks', 'focus', 'examples']);
$list = [];
foreach ($connections as $connection) {
    $meta = get_string('ownai_since', $plugin, userdate($connection['since'], get_string('strftimedate', 'langconfig')));
    if ($connection['lastused']) {
        $meta .= ' · ' . get_string('ownai_lastused', $plugin, userdate(
            $connection['lastused'],
            get_string('strftimedatetimeshort', 'langconfig')
        ));
    }
    $list[] = [
        'name' => $connection['name'],
        'meta' => $meta,
        'iconhtml' => icons::icon($connection['app'] === 'chatgpt' ? 'messagetext' :
            ($connection['app'] === 'claude' ? 'sparkles' : 'plug'), 16),
        'disconnecturl' => (new moodle_url($url, ['action' => 'disconnect', 'app' => $connection['key'],
            'sesskey' => sesskey()]))->out(false),
        'arialabel' => get_string('ownai_disconnect_app', $plugin, $connection['name']),
    ];
}
$root = \local_lmslabs_coach\output\panel::root_attributes();

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_lmslabs_coach/ownai', [
    'rootclass' => $root['class'],
    'rootstyle' => $root['style'] ?? '',
    'enabled' => $enabled,
    'connector' => $connector,
    'hasconnector' => $connector !== '',
    'copyicon' => icons::icon('copy', 16),
    'lockicon' => icons::icon('lock', 16),
    'apps' => $apps,
    'hasapps' => !empty($apps),
    'cans' => $items('ownai_can_', ['own', 'material', 'style', 'yes'], 'check'),
    'cants' => $items('ownai_cant_', ['others', 'exam', 'submit', 'grade'], 'x'),
    'actionurl' => $url->out(false),
    'sesskey' => sesskey(),
    'chunks' => $choices('chunk', ['short' => 'stopwatch', 'standard' => 'hourglass', 'long' => 'bookopen']),
    'formats' => $choices('format', ['steps' => 'listcheck', 'summary' => 'eye', 'story' => 'comments',
        'questions' => 'helpcircle']),
    'switches' => $switches,
    'privateicon' => icons::icon('userlock', 12),
    'connections' => $list,
    'hasconnections' => !empty($list),
]);
echo $OUTPUT->footer();
