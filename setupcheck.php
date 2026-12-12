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

// Connect to LMS Labs (POST only): register, or show the unlock review, or buy the confirmed unlock and register.
$cloud = optional_param('cloud', '', PARAM_ALPHA);
$review = null;
if ($cloud !== '' && data_submitted() && confirm_sesskey()) {
    if ($cloud === 'unlock' && optional_param('confirm', 0, PARAM_BOOL)) {
        $r = \local_lmslabs_coach\local\unlock::buy(required_param('expected', PARAM_INT), required_param('sha', PARAM_ALPHANUM));
        if (!in_array($r['outcome'], ['unlocked', 'restored', 'already'], true)) {
            redirect($PAGE->url, get_string('cloud_unlock_failed', 'local_lmslabs_coach', s($r['outcome'] .
                ($r['error'] ? ': ' . $r['error'] : ''))), null, \core\output\notification::NOTIFY_ERROR);
        }
        $cloud = 'connect';
    }
    if ($cloud === 'connect') {
        $result = \local_lmslabs_coach\local\cloud::register();
        if ($result['ok']) {
            redirect(
                $PAGE->url,
                get_string('cloud_connected_now', 'local_lmslabs_coach'),
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        }
        if ($result['error'] === 'notunlocked') {
            $review = \local_lmslabs_coach\local\unlock::review();
        } else {
            redirect($PAGE->url);
        }
    }
}

$checks = \local_lmslabs_coach\local\setup::checks();
$status = \local_lmslabs_coach\licensing\licence::status();
$sources = \local_lmslabs_coach\ai\factory::describe();
$client = \local_lmslabs_coach\ai\factory::client();

$str = fn(string $id, $a = null) => get_string($id, 'local_lmslabs_coach', $a);
$checklist = [];
foreach ($checks as $check) {
    $checklist[] = [
        'ok' => (bool) $check['ok'],
        'iconhtml' => icons::icon($check['ok'] ? 'check' : 'alert'),
        'title' => $check['title'],
        'detail' => $check['detail'],
        'fixurl' => !$check['ok'] && $check['fix']
            ? (new moodle_url($PAGE->url, ['fix' => $check['fix'], 'sesskey' => sesskey()]))->out(false) : '',
    ];
}
$sourcelist = [];
foreach ($sources as $source => [$ok, $detail]) {
    $sourcelist[] = ['ok' => (bool) $ok, 'iconhtml' => icons::icon($ok ? 'check' : 'x'),
        'title' => $str('aisource_' . $source), 'detail' => $detail];
}

// Connect to the LMS Labs coach services: one-time unlock, then registration issues the plan key.
$cloudstate = \local_lmslabs_coach\local\cloud::state();
$price = (int) ($review['release']['price'] ?? 0);
$errorhtml = '';
if (!empty($cloudstate['error'])) {
    $errorhtml = ui::badge($str('cloud_error'), 'danger') . ' ' .
        s(get_string_manager()->string_exists('cloud_err_' . $cloudstate['error'], 'local_lmslabs_coach')
            ? $str('cloud_err_' . $cloudstate['error']) : $cloudstate['error']);
}
$root = \local_lmslabs_coach\output\panel::root_attributes();

\local_lmslabs_coach\output\panel::appearance();
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_lmslabs_coach/setupcheck', [
    'rootclass' => $root['class'],
    'rootstyle' => $root['style'] ?? '',
    'plan' => $str('plan_' . $status['plan']),
    'planfoothtml' => $status['valid']
        ? ($status['expires'] ? s($str('until', userdate($status['expires'], get_string('strftimedate', 'langconfig')))) : '')
        : ui::badge($str('licence_' . ($status['reason'] ?: 'invalid')), 'danger'),
    'active' => $status['active'],
    'learners' => $status['learners'] ?: '∞',
    'overagehtml' => $status['overage'] ? ui::badge($str('overage', $status['overage']), 'warning') : '',
    'aisource' => $client ? $str('aisource_' . $client->source()) : $str('aisource_none'),
    'checks' => $checklist,
    'sources' => $sourcelist,
    'byokurl' => \local_lmslabs_coach\licensing\licence::byok_allowed() ? ''
        : (new moodle_url('/local/lmslabs_coach/byok.php'))->out(false),
    'lockicon' => icons::icon('lock'),
    'actionurl' => $PAGE->url->out(false),
    'sesskey' => sesskey(),
    'nocredentials' => !\local_lmslabs_coach\local\unlock::creds(),
    'connectedhtml' => !empty($cloudstate['slug']) ? ui::badge($str('cloud_connected'), 'success') . ' ' .
        s($str('cloud_connected_desc', userdate($cloudstate['time'], get_string('strftimedatetime', 'langconfig')))) : '',
    'errorhtml' => $errorhtml,
    'review' => (bool) $review,
    'canbuy' => !empty($review['canbuy']),
    'confirm' => $review ? $str('cloud_unlock_confirm', $price) .
        (($review['warning'] ?? '') === 'insufficient' ? ' ' . $str('cloud_unlock_low') : '') : '',
    'price' => $price,
    'sha' => (string) ($review['release']['sha'] ?? ''),
    'buylabel' => $str('cloud_unlock_button', $price),
    'blocked' => $review && empty($review['canbuy']) ? $str('cloud_unlock_blocked_' . $review['blocked']) : '',
    'connectlabel' => $str(!empty($cloudstate['slug']) ? 'cloud_renew' : 'cloud_connect'),
]);
echo $OUTPUT->footer();
