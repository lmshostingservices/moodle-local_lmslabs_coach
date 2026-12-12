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
 * Bring your own AI: the yearly LMS Labs subscription that lets the site use its own AI provider with the coach.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_lmslabs_coach\licensing\licence;
use local_lmslabs_coach\licensing\subscription;
use local_lmslabs_coach\output\icons;
use local_lmslabs_coach\output\ui;

require_login();
admin_externalpage_setup('local_lmslabs_coach_byok');
$plugin = 'local_lmslabs_coach';
$action = optional_param('action', '', PARAM_ALPHA);

switch ($action) {
    case 'subscribe':
        require_sesskey();
        redirect(subscription::checkout_url());
        break;
    case 'return':
        // Back from Stripe Checkout. No sesskey: Stripe sends the browser here. Claiming only fetches a key for this
        // site with a secret this site made, so a forged visit can do no more than install the site's own key.
        if (subscription::claim()) {
            redirect($PAGE->url, get_string('byok_claimed', $plugin), null, \core\output\notification::NOTIFY_SUCCESS);
        }
        $pending = (string) get_config($plugin, 'byokclaim') !== '';
        redirect(
            $PAGE->url,
            get_string($pending ? 'byok_claimpending' : 'byok_checkoutcancelled', $plugin),
            null,
            $pending ? \core\output\notification::NOTIFY_INFO : \core\output\notification::NOTIFY_WARNING
        );
        break;
    case 'claim':
        require_sesskey();
        $ok = subscription::claim();
        redirect(
            $PAGE->url,
            get_string($ok ? 'byok_claimed' : 'byok_claimpending', $plugin),
            null,
            $ok ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_INFO
        );
        break;
    case 'manage':
        require_sesskey();
        $url = subscription::portal_url();
        if ($url) {
            redirect(new moodle_url($url));
        }
        redirect($PAGE->url, get_string('byok_portalfailed', $plugin), null, \core\output\notification::NOTIFY_ERROR);
        break;
    case 'refresh':
        require_sesskey();
        $ok = subscription::check() !== null;
        redirect(
            $PAGE->url,
            get_string($ok ? 'byok_refreshed' : 'byok_refreshfailed', $plugin),
            null,
            $ok ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING
        );
        break;
}

$status = licence::status();
$remote = subscription::remote_for_current_key();
$client = \local_lmslabs_coach\ai\factory::client();
$subscribed = $status['subscription'] && $status['byok'];
$datefmt = get_string('strftimedate', 'langconfig');

// What to call the site's position, and how it looks.
if ($status['pilot']) {
    $statelabel = $status['valid'] ? 'byok_state_pilot' : 'byok_state_pilotended';
    $variant = $status['valid'] ? 'info' : 'warning';
} else if ($status['reason'] === 'revoked') {
    [$statelabel, $variant] = ['byok_state_revoked', 'danger'];
} else if ($subscribed && $status['grace']) {
    [$statelabel, $variant] = ['byok_state_grace', 'warning'];
} else if ($subscribed && ($remote['state'] ?? '') === 'past_due') {
    [$statelabel, $variant] = ['byok_state_past_due', 'warning'];
} else if ($subscribed && !empty($remote['cancel_at_period_end'])) {
    [$statelabel, $variant] = ['byok_state_ending', 'warning'];
} else if ($subscribed) {
    [$statelabel, $variant] = ['byok_state_active', 'success'];
} else if ($status['subscription']) {
    [$statelabel, $variant] = ['byok_state_lapsed', 'danger'];
} else {
    [$statelabel, $variant] = ['byok_state_none', 'secondary'];
}

// Warnings that need the admin, above everything else.
$notice = '';
if ($subscribed && $status['grace']) {
    $notice = $OUTPUT->notification(
        get_string('byok_notice_grace', $plugin, userdate($status['byokuntil'], $datefmt)),
        \core\output\notification::NOTIFY_WARNING,
        false
    );
} else if ($subscribed && ($remote['state'] ?? '') === 'past_due') {
    $notice = $OUTPUT->notification(get_string('byok_notice_pastdue', $plugin), \core\output\notification::NOTIFY_WARNING, false);
} else if ($status['reason'] === 'revoked') {
    $notice = $OUTPUT->notification(get_string('byok_notice_revoked', $plugin), \core\output\notification::NOTIFY_ERROR, false);
}

$when = '';
if ($subscribed) {
    $renews = !empty($remote['renews_at']) && empty($remote['cancel_at_period_end']);
    $when = get_string($renews ? 'byok_renews' : 'byok_ends', $plugin, userdate($renews ? (int) $remote['renews_at']
        : $status['byokuntil'], $datefmt));
} else if ($status['pilot'] && $status['valid']) {
    $when = get_string('byok_pilotuntil', $plugin, userdate($status['expires'], $datefmt));
}
$compare = [];
foreach (['byok', 'credits'] as $option) {
    $compare[] = [
        'title' => get_string("byok_compare_{$option}", $plugin),
        'points' => array_map(fn($n) => ['text' => get_string("byok_compare_{$option}_{$n}", $plugin),
            'iconhtml' => icons::icon('check')], [1, 2, 3]),
    ];
}
$root = \local_lmslabs_coach\output\panel::root_attributes();

\local_lmslabs_coach\output\panel::appearance();
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_lmslabs_coach/byok', [
    'rootclass' => $root['class'],
    'rootstyle' => $root['style'] ?? '',
    'noticehtml' => $notice,
    'statehtml' => ui::badge(get_string($statelabel, $plugin), $variant),
    'when' => $when,
    'plan' => get_string('plan_' . $status['plan'], $plugin),
    'learners' => $status['learners'] ? get_string('byok_learners', $plugin, $status['learners'])
        : get_string('byok_learners_unlimited', $plugin),
    'aisource' => $client ? get_string('aisource_' . $client->source(), $plugin) : get_string('aisource_none', $plugin),
    'checked' => !empty($remote['checked']) ? get_string('byok_checked', $plugin, userdate(
        (int) $remote['checked'],
        get_string('strftimedatetimeshort', 'langconfig')
    )) : '',
    'subscription' => (bool) $status['subscription'],
    'manageurl' => (new moodle_url($PAGE->url, ['action' => 'manage', 'sesskey' => sesskey()]))->out(false),
    'refreshurl' => (new moodle_url($PAGE->url, ['action' => 'refresh', 'sesskey' => sesskey()]))->out(false),
    'refreshicon' => icons::icon('refresh'),
    'actionurl' => $PAGE->url->out(false),
    'sesskey' => sesskey(),
    'claimurl' => (string) get_config($plugin, 'byokclaim') !== ''
        ? (new moodle_url($PAGE->url, ['action' => 'claim', 'sesskey' => sesskey()]))->out(false) : '',
    'compare' => $compare,
]);
echo $OUTPUT->footer();
