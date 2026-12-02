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
use local_lmslabs_coach\licensing\plans;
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
        $tier = optional_param('tier', 'pro', PARAM_ALPHA);
        $product = optional_param('product', 'coach', PARAM_ALPHA);
        redirect(subscription::checkout_url($tier, $product));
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

\local_lmslabs_coach\output\panel::appearance();
echo $OUTPUT->header();
echo html_writer::start_tag('div', \local_lmslabs_coach\output\panel::root_attributes()) . html_writer::start_div('lmc-page');
echo html_writer::tag('header', html_writer::div(
    html_writer::tag('p', get_string('pluginname', $plugin), ['class' => 'lmc-eyebrow']) .
    html_writer::tag('h1', get_string('byok_title', $plugin), ['class' => 'lmc-h1']) .
    html_writer::tag('p', get_string('byok_sub', $plugin), ['class' => 'lmc-sub'])
), ['class' => 'lmc-hero']);

// Warnings that need the admin, above everything else.
if ($subscribed && $status['grace']) {
    echo $OUTPUT->notification(
        get_string('byok_notice_grace', $plugin, userdate($status['byokuntil'], $datefmt)),
        \core\output\notification::NOTIFY_WARNING,
        false
    );
} else if ($subscribed && ($remote['state'] ?? '') === 'past_due') {
    echo $OUTPUT->notification(get_string('byok_notice_pastdue', $plugin), \core\output\notification::NOTIFY_WARNING, false);
} else if ($status['reason'] === 'revoked') {
    echo $OUTPUT->notification(get_string('byok_notice_revoked', $plugin), \core\output\notification::NOTIFY_ERROR, false);
}

// Status tiles.
$when = '';
if ($subscribed) {
    $renews = !empty($remote['renews_at']) && empty($remote['cancel_at_period_end']);
    $when = get_string($renews ? 'byok_renews' : 'byok_ends', $plugin, userdate($renews ? (int) $remote['renews_at']
        : $status['byokuntil'], $datefmt));
} else if ($status['pilot'] && $status['valid']) {
    $when = get_string('byok_pilotuntil', $plugin, userdate($status['expires'], $datefmt));
}
$tiles = html_writer::div(html_writer::div(get_string('byok_tile_status', $plugin), 'lmc-label') .
    html_writer::div(ui::badge(get_string($statelabel, $plugin), $variant), 'lmc-figure lmc-figure-sm') .
    html_writer::div(s($when), 'lmc-small lmc-muted'), 'lmc-card');
$tiles .= html_writer::div(html_writer::div(get_string('tile_plan', $plugin), 'lmc-label') .
    html_writer::div(s(get_string('plan_' . $status['plan'], $plugin)), 'lmc-figure lmc-figure-sm') .
    html_writer::div(s(($status['learners'] ? get_string('byok_learners', $plugin, $status['learners'])
        : get_string('byok_learners_unlimited', $plugin))), 'lmc-small lmc-muted'), 'lmc-card');
$tiles .= html_writer::div(html_writer::div(get_string('tile_ai', $plugin), 'lmc-label') .
    html_writer::div(
        s($client ? get_string('aisource_' . $client->source(), $plugin) : get_string('aisource_none', $plugin)),
        'lmc-figure lmc-figure-sm'
    ) .
    html_writer::div(s(!empty($remote['checked']) ? get_string('byok_checked', $plugin, userdate(
        (int) $remote['checked'],
        get_string('strftimedatetimeshort', 'langconfig')
    )) : ''), 'lmc-small lmc-muted'), 'lmc-card');
echo html_writer::div($tiles, 'lmc-grid lmc-grid-3 lmc-mb-16');

if ($status['subscription']) {
    // Subscribed: manage it.
    $buttons = html_writer::link(
        new moodle_url($PAGE->url, ['action' => 'manage', 'sesskey' => sesskey()]),
        get_string('byok_manage', $plugin),
        ['class' => 'lmc-btn lmc-btn-primary']
    ) .
        html_writer::link(
            new moodle_url($PAGE->url, ['action' => 'refresh', 'sesskey' => sesskey()]),
            icons::icon('refresh') . get_string('byok_refresh', $plugin),
            ['class' => 'lmc-btn']
        );
    echo html_writer::div(
        html_writer::tag('h2', get_string('byok_manage_title', $plugin), ['class' => 'lmc-h2']) .
        html_writer::tag('p', get_string('byok_manage_desc', $plugin), ['class' => 'lmc-muted']) .
        html_writer::div($buttons, 'lmc-actions lmc-byok-actions'),
        'lmc-card'
    );
} else {
    // Not subscribed: choose a plan.
    $products = '';
    foreach (['coach', 'all'] as $i => $product) {
        $id = 'lmc-byok-product-' . $product;
        $products .= html_writer::div(
            html_writer::empty_tag('input', ['type' => 'radio', 'name' => 'product', 'value' => $product, 'id' => $id] +
                ($i === 0 ? ['checked' => 'checked'] : [])) .
            html_writer::tag('label', html_writer::span(get_string('byok_product_' . $product, $plugin), 'lmc-item-title') .
                html_writer::span(get_string('byok_product_' . $product . '_desc', $plugin), 'lmc-item-meta'), ['for' => $id]),
            'lmc-byok-product'
        );
    }
    $cards = '';
    foreach (plans::BYOK_TIERS as $tier) {
        $plan = plans::PLANS[$tier];
        $recommended = $tier === 'pro';
        $cards .= html_writer::div(
            html_writer::div(html_writer::tag('h3', get_string('plan_' . $tier, $plugin), ['class' => 'lmc-h2']) .
                ($recommended ? ui::badge(get_string('byok_popular', $plugin), 'primary') : ''), 'lmc-card-head') .
            html_writer::div(s($plan['learners'] ? get_string('byok_learners', $plugin, $plan['learners'])
                : get_string('byok_learners_unlimited', $plugin)), 'lmc-figure lmc-figure-sm') .
            html_writer::tag('p', get_string('byok_tier_' . $tier, $plugin), ['class' => 'lmc-small lmc-muted']) .
            html_writer::tag('button', get_string('byok_subscribe', $plugin), ['type' => 'submit', 'name' => 'tier',
                'value' => $tier, 'class' => 'lmc-btn' . ($recommended ? ' lmc-btn-primary' : '')]),
            'lmc-card lmc-byok-tier' . ($recommended ? ' is-recommended' : '')
        );
    }
    $form = html_writer::start_tag('form', ['method' => 'post', 'action' => $PAGE->url->out(false)]) .
        html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'subscribe']) .
        html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]) .
        html_writer::tag('fieldset', html_writer::tag('legend', get_string('byok_product', $plugin), ['class' => 'lmc-label']) .
            html_writer::div($products, 'lmc-byok-products'), ['class' => 'lmc-byok-fieldset']) .
        html_writer::div($cards, 'lmc-grid lmc-grid-4') .
        html_writer::end_tag('form');
    echo html_writer::div(
        html_writer::tag('h2', get_string('byok_choose', $plugin), ['class' => 'lmc-h2']) .
        html_writer::tag('p', get_string('byok_choose_desc', $plugin), ['class' => 'lmc-muted lmc-mb-16']) . $form .
        html_writer::tag('p', get_string('byok_pricenote', $plugin), ['class' => 'lmc-small lmc-muted lmc-byok-note']),
        'lmc-card'
    );
    if ((string) get_config($plugin, 'byokclaim') !== '') {
        echo html_writer::div(
            html_writer::tag('p', get_string('byok_paidalready', $plugin), ['class' => 'lmc-muted']) .
            html_writer::link(
                new moodle_url($PAGE->url, ['action' => 'claim', 'sesskey' => sesskey()]),
                get_string('byok_claimnow', $plugin),
                ['class' => 'lmc-btn']
            ),
            'lmc-card'
        );
    }
}

// Own AI or LMS Labs credits: what each means.
$compare = '';
foreach (['byok', 'credits'] as $option) {
    $points = '';
    foreach ([1, 2, 3] as $n) {
        $points .= html_writer::tag('li', html_writer::span(icons::icon('check'), 'lmc-item-icon is-success') .
            html_writer::span(get_string("byok_compare_{$option}_{$n}", $plugin), 'lmc-item-body'), ['class' => 'lmc-check']);
    }
    $title = html_writer::tag('h3', get_string("byok_compare_{$option}", $plugin), ['class' => 'lmc-h2 lmc-mb-8']);
    $compare .= html_writer::div($title . html_writer::tag('ul', $points, ['class' => 'lmc-list']), 'lmc-card');
}
echo html_writer::div($compare, 'lmc-grid lmc-byok-compare lmc-mt-16');

echo html_writer::end_div() . html_writer::end_div();
echo $OUTPUT->footer();
