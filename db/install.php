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
 * Post-install: start the pilot clock and generate a webhook secret.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Install hook.
 *
 * @return bool
 */
function xmldb_local_lmslabs_coach_install() {
    set_config('pilotstart', time(), 'local_lmslabs_coach');
    set_config('webhooksecret', bin2hex(random_bytes(24)), 'local_lmslabs_coach');
    \local_lmslabs_coach\local\setup::ensure_ws_role();
    return true;
}
