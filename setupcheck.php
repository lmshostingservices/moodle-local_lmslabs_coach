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
 * Setup check: everything the coach needs, with one-click fixes.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_lmslabs_coach\output\icons;
use local_lmslabs_coach\output\ui;

require_login();
admin_externalpage_setup('local_lmslabs_coach_setup');
$context = context_system::instance();

$fix = optional_param('fix', '', PARAM_ALPHA);
if ($fix && confirm_sesskey()) {
    \local_lmslabs_coach\local\setup::fix($fix);
    redirect($PAGE->url, get_string('changessaved'), null, \core\output\notification::NOTIFY_SUCCESS);
}

$checks = \local_lmslabs_coach\local\setup::checks();
$status = \local_lmslabs_coach\licensing\licence::status();
$sources = \local_lmslabs_coach\ai\factory::describe();
$client = \local_lmslabs_coach\ai\factory::client();

\local_lmslabs_coach\output\panel::appearance();
echo $OUTPUT->header();
echo html_writer::start_tag('div', \local_lmslabs_coach\output\panel::root_attributes()) . html_writer::start_div('lmc-page');
echo html_writer::tag('header', html_writer::div(
    html_writer::tag('p', get_string('pluginname', 'local_lmslabs_coach'), ['class' => 'lmc-eyebrow']) .
    html_writer::tag('h1', get_string('setup_title', 'local_lmslabs_coach'), ['class' => 'lmc-h1']) .
    html_writer::tag('p', get_string('setup_sub', 'local_lmslabs_coach'), ['class' => 'lmc-sub'])
), ['class' => 'lmc-hero']);

$planlabel = get_string('plan_' . $status['plan'], 'local_lmslabs_coach');
$tiles = html_writer::div(html_writer::div(get_string('tile_plan', 'local_lmslabs_coach'), 'lmc-label') .
    html_writer::div(s($planlabel), 'lmc-figure') . html_writer::div(
        $status['valid']
        ? ($status['expires'] ? get_string('until', 'local_lmslabs_coach', userdate(
            $status['expires'],
            get_string('strftimedate', 'langconfig')
        )) : '')
        : ui::badge(get_string('licence_' . ($status['reason'] ?: 'invalid'), 'local_lmslabs_coach'), 'danger'),
        'lmc-small lmc-muted'
    ), 'lmc-card');
$tiles .= html_writer::div(html_writer::div(get_string('tile_active', 'local_lmslabs_coach'), 'lmc-label') .
    html_writer::div($status['active'] . html_writer::tag('small', '/ ' . ($status['learners'] ?: '∞')), 'lmc-figure') .
    ($status['overage'] ? ui::badge(get_string('overage', 'local_lmslabs_coach', $status['overage']), 'warning') : ''), 'lmc-card');
$tiles .= html_writer::div(html_writer::div(get_string('tile_ai', 'local_lmslabs_coach'), 'lmc-label') .
    html_writer::div(s($client ? get_string('aisource_' . $client->source(), 'local_lmslabs_coach')
        : get_string('aisource_none', 'local_lmslabs_coach')), 'lmc-figure lmc-figure-sm'), 'lmc-card');
echo html_writer::div($tiles, 'lmc-grid lmc-grid-3 lmc-mb-16');

$list = '';
foreach ($checks as $check) {
    $action = '';
    if (!$check['ok'] && $check['fix']) {
        $action = html_writer::link(
            new moodle_url($PAGE->url, ['fix' => $check['fix'], 'sesskey' => sesskey()]),
            get_string('fixit', 'local_lmslabs_coach'),
            ['class' => 'lmc-btn lmc-btn-primary lmc-btn-sm']
        );
    }
    $list .= html_writer::div(html_writer::span(
        icons::icon($check['ok'] ? 'check' : 'alert'),
        'lmc-item-icon ' . ($check['ok'] ? 'is-success' : 'is-warning')
    ) .
        html_writer::div(html_writer::div(s($check['title']), 'lmc-item-title') .
        html_writer::div(s($check['detail']), 'lmc-item-meta'), 'lmc-item-body') . $action, 'lmc-check');
}
echo html_writer::div(html_writer::tag(
    'h2',
    get_string('setup_checks', 'local_lmslabs_coach'),
    ['class' => 'lmc-h2 lmc-mb-8']
) . $list, 'lmc-card');

$slist = '';
foreach ($sources as $source => [$ok, $detail]) {
    $slist .= html_writer::div(html_writer::span(icons::icon($ok ? 'check' : 'x'), 'lmc-item-icon ' . ($ok ? 'is-success' : '')) .
        html_writer::div(html_writer::div(get_string('aisource_' . $source, 'local_lmslabs_coach'), 'lmc-item-title') .
        html_writer::div(s($detail), 'lmc-item-meta'), 'lmc-item-body'), 'lmc-check');
}
$byokcta = '';
if (!\local_lmslabs_coach\licensing\licence::byok_allowed()) {
    $byokcta = html_writer::link(
        new moodle_url('/local/lmslabs_coach/byok.php'),
        icons::icon('lock') . get_string('setup_byok_cta', 'local_lmslabs_coach'),
        ['class' => 'lmc-btn lmc-btn-sm']
    );
}
echo html_writer::div(html_writer::div(html_writer::tag(
    'h2',
    get_string('setup_ai', 'local_lmslabs_coach'),
    ['class' => 'lmc-h2']
) . $byokcta, 'lmc-card-head') . $slist, 'lmc-card');

echo html_writer::div(
    html_writer::tag('h2', get_string('setup_connect', 'local_lmslabs_coach'), ['class' => 'lmc-h2']) .
    html_writer::tag('p', get_string('setup_connect_desc', 'local_lmslabs_coach'), ['class' => 'lmc-muted lmc-small']) .
    html_writer::tag(
        'pre',
        s(json_encode(['moodle' => $CFG->wwwroot, 'webhookSecret' => '(see settings)',
        'issuer' => \local_lmslabs_coach\oauth\server::metadata()['issuer']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)),
        ['class' => 'lmc-card lmc-inset', 'tabindex' => 0, 'aria-label' => get_string('setup_connect', 'local_lmslabs_coach')]
    ),
    'lmc-card'
);
echo html_writer::end_div() . html_writer::end_div();
echo $OUTPUT->footer();
