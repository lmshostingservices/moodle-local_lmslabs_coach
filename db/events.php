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
 * Event observers: signed webhooks to the nudge worker.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observers = [];
foreach (
    [
    '\core\event\course_module_completion_updated',
    '\core\event\course_completed',
    '\core\event\user_graded',
    '\mod_quiz\event\attempt_submitted',
    '\mod_quiz\event\attempt_abandoned',
    '\mod_assign\event\assessable_submitted',
    '\mod_assign\event\submission_graded',
    ] as $eventname
) {
    $observers[] = [
        'eventname' => $eventname,
        'callback' => '\local_lmslabs_coach\observer::queue_webhook',
        'internal' => false,
    ];
}
