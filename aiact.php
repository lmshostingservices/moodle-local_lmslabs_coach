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
 * EU AI Act overview for admins: how each feature is classified, the controls built in, and the deployer's duties.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_lmslabs_coach\local\aiact;
use local_lmslabs_coach\local\reports;
use local_lmslabs_coach\output\aiact_ui as ui;

require_login();
admin_externalpage_setup('local_lmslabs_coach_aiact');
$plugin = 'local_lmslabs_coach';
$PAGE->add_body_class('lmc-body');

\local_lmslabs_coach\output\panel::appearance();
echo $OUTPUT->header();
echo ui::start();
echo ui::hero(
    get_string('aiact_eyebrow', $plugin),
    get_string('aiact_title', $plugin),
    get_string('aiact_sub', $plugin),
    ui::pill(get_string('aiact_aligned', $plugin), 'is-success') . (aiact::paused()
        ? ui::pill(get_string('ai_paused_title', $plugin), 'is-warning') : '')
);

// Headline tiles.
$open = reports::count_open();
$reportsurl = new moodle_url('/local/lmslabs_coach/reports.php');
$tiles = ui::tile(
    get_string('aiact_tile_class', $plugin),
    get_string('aiact_tile_class_value', $plugin),
    s(get_string('aiact_tile_class_foot', $plugin))
);
$tiles .= ui::tile(
    get_string('aiact_tile_transparency', $plugin),
    get_string(aiact::paused() ? 'aiact_tile_paused' : 'aiact_tile_on', $plugin),
    s(get_string('aiact_tile_transparency_foot', $plugin))
);
$tiles .= ui::tile(
    get_string('aiact_tile_reports', $plugin),
    (string) $open,
    html_writer::link($reportsurl, s(get_string('aiact_tile_reports_foot', $plugin)))
);
echo ui::grid($tiles, 'lmc-grid-3 lmc-mb-16');

// Classification table.
$rows = [];
foreach (aiact::features() as $f) {
    $rows[] = [
        'name' => $f['name'],
        'aihtml' => $f['ai'] ? ui::pill(get_string('aiact_yes', $plugin), 'is-accent') : ui::pill(get_string('aiact_no', $plugin)),
        'tierhtml' => ui::pill(
            get_string('aiact_tier_' . $f['tier'], $plugin),
            $f['tier'] === 'transparency' ? 'is-warning' : 'is-success'
        ),
        'why' => $f['why'],
    ];
}
$table = $OUTPUT->render_from_template('local_lmslabs_coach/aiact_features', ['rows' => $rows]);
echo ui::card(get_string('aiact_class_title', $plugin), $table, get_string('aiact_class_intro', $plugin));

// Prohibited practices and out-of-scope uses.
$never = '';
foreach (['emotion', 'manipulate', 'score', 'biometric'] as $k) {
    $never .= ui::strrow('x', 'is-success', 'aiact_never_' . $k);
}
$scope = '';
foreach (['admission', 'grading', 'progression', 'proctoring', 'employment'] as $k) {
    $scope .= ui::strrow('alert', 'is-warning', 'aiact_scope_' . $k);
}
echo ui::grid(
    ui::card(get_string('aiact_never_title', $plugin), $never, get_string('aiact_never_intro', $plugin)) .
    ui::card(get_string('aiact_scope_title', $plugin), $scope, get_string('aiact_scope_intro', $plugin)),
    'lmc-grid-auto lmc-mt-16'
);

// Controls built in, with live status.
$controls = '';
foreach (aiact::controls() as $c) {
    $controls .= ui::row($c['ok'] ? 'check' : 'alert', $c['ok'] ? 'is-success' : 'is-warning', $c['title'], $c['detail']);
}
$settingsurl = new moodle_url('/admin/settings.php', ['section' => 'local_lmslabs_coach'], 'admin-aiactheading');
$controls .= ui::button_link($settingsurl, get_string('aiact_open_settings', $plugin));
echo ui::block(ui::card(
    get_string('aiact_controls_title', $plugin),
    $controls,
    get_string('aiact_controls_intro', $plugin)
));

// Deployer duties.
$duties = '';
foreach (['literacy', 'inform', 'oversight', 'purpose', 'reports', 'gdpr', 'incidents'] as $k) {
    $duties .= ui::strrow('target', 'is-accent', 'aiact_duty_' . $k);
}
$guideurl = new moodle_url('/local/lmslabs_coach/about.php', [], 'staff');
$duties .= ui::button_link($guideurl, get_string('aiact_open_guide', $plugin));
echo ui::block(ui::card(
    get_string('aiact_duties_title', $plugin),
    $duties,
    get_string('aiact_duties_intro', $plugin)
));

// Roles and timeline.
$roles = '';
foreach (['provider', 'deployer', 'model'] as $k) {
    $roles .= ui::row('users', '', get_string('aiact_role_' . $k, $plugin), get_string('aiact_role_' . $k . '_desc', $plugin));
}
$dates = '';
$now = time();
foreach (['20240801', '20250202', '20250802', '20260802', '20261202', '20271202', '20280802'] as $d) {
    $ts = make_timestamp((int) substr($d, 0, 4), (int) substr($d, 4, 2), (int) substr($d, 6, 2), 0, 0, 0, 'UTC');
    $past = $ts <= $now;
    $dates .= ui::row(
        $past ? 'check' : 'calendar',
        $past ? 'is-success' : '',
        userdate($ts, get_string('strftimedate', 'langconfig'), 'UTC'),
        get_string('aiact_date_' . $d, $plugin)
    );
}
echo ui::grid(
    ui::card(get_string('aiact_roles_title', $plugin), $roles) .
    ui::card(get_string('aiact_dates_title', $plugin), $dates, get_string('aiact_dates_intro', $plugin)),
    'lmc-grid-auto lmc-mt-16'
);

echo ui::block(s(get_string('aiact_footer', $plugin)), 'lmc-small lmc-muted lmc-mt-16');
echo ui::end();
echo $OUTPUT->footer();
