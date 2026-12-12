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

$plugin = 'local_lmslabs_coach';
$hours = [];
for ($h = 0; $h < 24; $h++) {
    $hours[$h] = sprintf('%02d:00', $h);
}
$notes = [];
foreach (notes::list((int) $USER->id) as $note) {
    $title = $note['topic'] ?: get_string('note', $plugin);
    $notes[] = [
        'title' => $title,
        'note' => $note['note'],
        'iconhtml' => icons::icon('book'),
        'deleteicon' => icons::icon('trash', 16),
        'deleteurl' => (new moodle_url($PAGE->url, ['action' => 'deletenote', 'id' => $note['id'],
            'sesskey' => sesskey()]))->out(false),
        'arialabel' => get_string('notes_delete', $plugin, $title),
    ];
}
$switch = fn(string $name, string $label) => ['name' => $name, 'id' => html_writer::random_id('lmc-sw-'),
    'checked' => (bool) $p[$name], 'label' => get_string($label, $plugin), 'help' => ''];
$root = \local_lmslabs_coach\output\panel::root_attributes();

\local_lmslabs_coach\output\panel::appearance();
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_lmslabs_coach/mycoach', [
    'rootclass' => $root['class'],
    'rootstyle' => $root['style'] ?? '',
    'actionurl' => $PAGE->url->out(false),
    'sesskey' => sesskey(),
    'switches' => [$switch('enabled', 'pref_enabled'), $switch('weekly', 'pref_weekly')],
    'quietstarthtml' => ui::select('quietstart', $hours, $p['quietstart'], ['class' => 'lmc-select-sm',
        'aria-label' => get_string('pref_quiet_start', $plugin)]),
    'quietendhtml' => ui::select('quietend', $hours, $p['quietend'], ['class' => 'lmc-select-sm',
        'aria-label' => get_string('pref_quiet_end', $plugin)]),
    'maxhtml' => ui::select('maxperday', [1 => 1, 2 => 2, 3 => 3], max(1, $p['maxperday']), ['class' => 'lmc-select-sm',
        'aria-label' => get_string('pref_max', $plugin)]),
    'notes' => $notes,
    'hasnotes' => !empty($notes),
    'connected' => (bool) $connected,
    'ownaiurl' => (new moodle_url('/local/lmslabs_coach/ownai.php'))->out(false),
    'disconnecturl' => (new moodle_url($PAGE->url, ['action' => 'disconnect', 'sesskey' => sesskey()]))->out(false),
]);
echo $OUTPUT->footer();
