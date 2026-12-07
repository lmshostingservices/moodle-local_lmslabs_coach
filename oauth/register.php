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
 * OAuth dynamic client registration (RFC 7591).
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.RequireLogin.Missing,moodle.Commenting.InlineComment.NotCapital
define('NO_MOODLE_COOKIES', true);
define('AJAX_SCRIPT', true);
// pipeline-no-login: OAuth dynamic client registration called by AI apps before any user signs in.
require(__DIR__ . '/../../../config.php');

use local_lmslabs_coach\oauth\server;
use local_lmslabs_coach\oauth\oauth_exception;

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');
header('Content-Type: application/json');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit;
}
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new oauth_exception('invalid_request', 'POST required');
    }
    $request = json_decode(file_get_contents('php://input'), true);
    if (!is_array($request)) {
        throw new oauth_exception('invalid_client_metadata', 'JSON body required');
    }
    http_response_code(201);
    echo json_encode(server::register_client($request));
} catch (oauth_exception $e) {
    http_response_code($e->status);
    echo json_encode($e->to_array());
}
