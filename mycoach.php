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
 * The learner's own coach settings: notes, nudges and connected apps.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_lmslabs_coach\local\notes;
use local_lmslabs_coach\local\prefs;
use local_lmslabs_coach\output\icons;
use local_lmslabs_coach\output\ui;

require_login(null, false);
$context = context_user::instance($USER->id);
$PAGE->set_url(new moodle_url('/local/lmslabs_coach/mycoach.php'));
$PAGE->set_context($context);
$PAGE->set_pagelayout('standard');
$PAGE->set_title(get_string('mycoach', 'local_lmslabs_coach'));
$PAGE->set_heading(fullname($USER));

$action = optional_param('action', '', PARAM_ALPHA);
if ($action && confirm_sesskey()) {
    if ($action === 'deletenote') {
        notes::delete((int) $USER->id, required_param('id', PARAM_INT));
    } else if ($action === 'prefs') {
        prefs::set((int) $USER->id, [
            'enabled' => optional_param('enabled', 0, PARAM_BOOL),
            'weekly' => optional_param('weekly', 0, PARAM_BOOL),
            'quietstart' => optional_param('quietstart', 20, PARAM_INT),
            'quietend' => optional_param('quietend', 8, PARAM_INT),
            'maxperday' => optional_param('maxperday', 1, PARAM_INT),
        ]);
    } else if ($action === 'disconnect') {
        \local_lmslabs_coach\oauth\server::revoke_user((int) $USER->id);
    }
    redirect($PAGE->url, get_string('changessaved'), null, \core\output\notification::NOTIFY_SUCCESS);
}

$p = prefs::get((int) $USER->id);
$connected = $DB->count_records_select(
    'local_lmslabs_coach_otoken',
    'userid = ? AND revoked = 0 AND expires > ?',
    [$USER->id, time()]
);

\local_lmslabs_coach\output\panel::appearance();
echo $OUTPUT->header();
echo html_writer::start_tag('div', \local_lmslabs_coach\output\panel::root_attributes()) . html_writer::start_div('lmc-page');
echo html_writer::tag('header', html_writer::div(
    html_writer::tag('p', get_string('pluginname', 'local_lmslabs_coach'), ['class' => 'lmc-eyebrow']) .
    html_writer::tag('h1', get_string('mycoach', 'local_lmslabs_coach'), ['class' => 'lmc-h1']) .
    html_writer::tag('p', get_string('mycoach_sub', 'local_lmslabs_coach'), ['class' => 'lmc-sub'])
), ['class' => 'lmc-hero']);

// Nudges.
$hours = [];
for ($h = 0; $h < 24; $h++) {
    $hours[$h] = sprintf('%02d:00', $h);
}
$form = html_writer::start_tag('form', ['method' => 'post', 'action' => $PAGE->url->out(false)]) .
    html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]) .
    html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'prefs']) .
    html_writer::div(ui::switch('enabled', (bool) $p['enabled'], get_string('pref_enabled', 'local_lmslabs_coach')), 'lmc-check') .
    html_writer::div(ui::switch('weekly', (bool) $p['weekly'], get_string('pref_weekly', 'local_lmslabs_coach')), 'lmc-check') .
    html_writer::div(html_writer::div(
        html_writer::span(get_string('pref_quiet', 'local_lmslabs_coach')) .
        ui::select('quietstart', $hours, $p['quietstart'], ['class' => 'lmc-select-sm',
            'aria-label' => get_string('pref_quiet_start', 'local_lmslabs_coach')]) .
        html_writer::span(get_string('pref_quiet_to', 'local_lmslabs_coach')) .
        ui::select('quietend', $hours, $p['quietend'], ['class' => 'lmc-select-sm',
            'aria-label' => get_string('pref_quiet_end', 'local_lmslabs_coach')]),
        'lmc-field lmc-field-stack'
    ), 'lmc-check') .
    html_writer::div(html_writer::div(
        html_writer::span(get_string('pref_max', 'local_lmslabs_coach')) .
        ui::select('maxperday', [1 => 1, 2 => 2, 3 => 3], max(1, $p['maxperday']), ['class' => 'lmc-select-sm',
            'aria-label' => get_string('pref_max', 'local_lmslabs_coach')]),
        'lmc-field'
    ), 'lmc-check') .
    html_writer::tag('button', get_string('savechanges'), ['type' => 'submit', 'class' => 'lmc-btn lmc-btn-primary lmc-mt-8']) .
    html_writer::end_tag('form');

// Notes.
$list = '';
foreach (notes::list((int) $USER->id) as $note) {
    $delete = new moodle_url($PAGE->url, ['action' => 'deletenote', 'id' => $note['id'], 'sesskey' => sesskey()]);
    $list .= html_writer::tag('li', html_writer::span(icons::icon('book'), 'lmc-item-icon') .
        html_writer::div(html_writer::div(s($note['topic'] ?: get_string('note', 'local_lmslabs_coach')), 'lmc-item-title') .
        html_writer::div(s($note['note']), 'lmc-item-meta'), 'lmc-item-body') .
        html_writer::link(
            $delete,
            icons::icon('trash', 16),
            ['class' => 'lmc-btn lmc-btn-sm lmc-btn-ghost lmc-btn-icon lmc-btn-danger',
                'title' => get_string('delete'), 'aria-label' => get_string('notes_delete', 'local_lmslabs_coach', $note['topic']
                    ?: get_string('note', 'local_lmslabs_coach'))]
        ), ['class' => 'lmc-item']);
}

echo html_writer::div(
    html_writer::div(
        html_writer::tag('h2', get_string('nudges_heading', 'local_lmslabs_coach'), ['class' => 'lmc-h2']) .
        html_writer::tag('p', get_string('nudges_desc', 'local_lmslabs_coach'), ['class' => 'lmc-muted lmc-small']) . $form,
        'lmc-card'
    ) .
    html_writer::div(html_writer::tag('h2', get_string('notes_heading', 'local_lmslabs_coach'), ['class' => 'lmc-h2']) .
        html_writer::tag('p', get_string('notes_desc', 'local_lmslabs_coach'), ['class' => 'lmc-muted lmc-small']) .
        ($list ? html_writer::tag('ul', $list, ['class' => 'lmc-list']) :
            html_writer::div(get_string('notes_empty', 'local_lmslabs_coach'), 'lmc-muted lmc-small')), 'lmc-card'),
    'lmc-grid lmc-grid-auto'
);

$disconnect = new moodle_url($PAGE->url, ['action' => 'disconnect', 'sesskey' => sesskey()]);
echo html_writer::div(html_writer::div(
    html_writer::div(
        html_writer::tag('h2', get_string('connections_heading', 'local_lmslabs_coach'), ['class' => 'lmc-h2']) .
        html_writer::tag(
            'p',
            get_string($connected ? 'connections_on' : 'connections_off', 'local_lmslabs_coach'),
            ['class' => 'lmc-muted lmc-small lmc-mt-4 lmc-mb-0']
        )
    ) .
    html_writer::div(
        html_writer::link(
            new moodle_url('/local/lmslabs_coach/ownai.php'),
            get_string('ownai_manage', 'local_lmslabs_coach'),
            ['class' => 'lmc-btn']
        ) .
        ($connected ? html_writer::link(
            $disconnect,
            get_string('disconnect', 'local_lmslabs_coach'),
            ['class' => 'lmc-btn lmc-btn-danger']
        ) : ''),
        'lmc-actions'
    ),
    'lmc-card-head lmc-mb-0'
), 'lmc-card lmc-mt-16');
echo html_writer::end_div() . html_writer::end_div();
echo $OUTPUT->footer();
