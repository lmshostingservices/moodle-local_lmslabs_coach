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
 * OAuth authorisation: the learner signs in to Moodle and agrees to connect Claude.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../../config.php');

use local_lmslabs_coach\oauth\server;
use local_lmslabs_coach\oauth\oauth_exception;

$keys = ['response_type', 'client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'state', 'resource',
    'scope'];
$params = [];
foreach ($keys as $key) {
    $params[$key] = trim(optional_param($key, '', PARAM_TEXT));
}
$url = new moodle_url('/local/lmslabs_coach/oauth/authorize.php', array_filter($params, fn($v) => $v !== ''));
$PAGE->set_url($url);
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('login');
$PAGE->set_title(get_string('oauth_title', 'local_lmslabs_coach'));

try {
    $client = server::validate_authorize($params);
} catch (oauth_exception $e) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification(s($e->getMessage()), 'error');
    echo $OUTPUT->footer();
    exit;
}

require_login(null, false);
if (isguestuser()) {
    throw new require_login_exception('Guests cannot connect the coach');
}

$decision = optional_param('decision', '', PARAM_ALPHA);
if ($decision !== '' && confirm_sesskey()) {
    $redirect = new moodle_url($params['redirect_uri']);
    if ($decision === 'allow') {
        $redirect->param('code', server::create_code($params, (int) $USER->id));
    } else {
        $redirect->param('error', 'access_denied');
    }
    if ($params['state'] !== '') {
        $redirect->param('state', $params['state']);
    }
    redirect($redirect);
}

\local_lmslabs_coach\output\panel::appearance();
$app = \local_lmslabs_coach\local\ai_apps::app_for_host((string) parse_url($params['redirect_uri'], PHP_URL_HOST));
// Known apps are named by their sign-in host, never by the name a client chose to register with.
$appname = \local_lmslabs_coach\local\ai_apps::name($app, clean_param($client->name, PARAM_TEXT));
$appmaker = \local_lmslabs_coach\local\ai_apps::maker($app);
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_lmslabs_coach/consent', [
    'clientname' => $appname,
    'verified' => $app !== 'other',
    'returnhost' => s(parse_url($params['redirect_uri'], PHP_URL_HOST)),
    'shield' => \local_lmslabs_coach\output\icons::icon('shield', 12),
    'sitename' => format_string($SITE->fullname),
    'username' => fullname($USER),
    'actionurl' => $url->out(false),
    'sesskey' => sesskey(),
    'accent' => \local_lmslabs_coach\output\panel::accent(),
    'icon' => \local_lmslabs_coach\output\icons::icon('zap', 22),
    'check' => \local_lmslabs_coach\output\icons::icon('check', 16),
    'points' => [
        ['text' => get_string('oauth_point_read', 'local_lmslabs_coach')],
        ['text' => get_string('oauth_point_write', 'local_lmslabs_coach')],
        ['text' => get_string('oauth_point_private', 'local_lmslabs_coach')],
        ['text' => $appmaker !== '' ? get_string('oauth_point_ai', 'local_lmslabs_coach', ['app' => $appname, 'maker' => $appmaker])
            : get_string('oauth_point_ai_other', 'local_lmslabs_coach', $appname)],
        ['text' => get_string('oauth_point_rules', 'local_lmslabs_coach')],
    ],
]);
echo $OUTPUT->footer();
