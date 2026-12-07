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
 * OAuth token revocation (RFC 7009). Revoking a refresh token also deletes its web service token.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.RequireLogin.Missing,moodle.Commenting.InlineComment.NotCapital
define('NO_MOODLE_COOKIES', true);
define('AJAX_SCRIPT', true);
// pipeline-no-login: OAuth token revocation; the client authenticates with the token it revokes.
require(__DIR__ . '/../../../config.php');

header('Access-Control-Allow-Origin: *');
header('Content-Type: application/json');
$token = optional_param('token', '', PARAM_TEXT);
if ($token !== '') {
    $record = $DB->get_record('local_lmslabs_coach_otoken', ['refreshhash' => hash('sha256', $token)]);
    if ($record) {
        $DB->set_field('local_lmslabs_coach_otoken', 'revoked', 1, ['id' => $record->id]);
        $DB->delete_records('external_tokens', ['id' => $record->externaltokenid]);
    } else {
        // An access token: delete it if it belongs to the coach service.
        $serviceid = $DB->get_field('external_services', 'id', ['shortname' => 'lmslabs_coach']);
        $DB->delete_records('external_tokens', ['token' => $token, 'externalserviceid' => $serviceid]);
    }
}
echo '{}';
