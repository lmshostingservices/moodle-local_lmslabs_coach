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

namespace local_lmslabs_coach\coach;

/**
 * How an LMS Labs plugin teaches the coach about itself.
 *
 * A plugin adds classes/coach/provider.php implementing this interface (class name {component}\coach\provider).
 * The companion plugin discovers it automatically. Admins choose which providers are on.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface provider {
    /**
     * Facts for the learner snapshot, e.g. hours logged or an observation pending.
     *
     * @param int $courseid
     * @param int $userid
     * @return array List of ['label' => string, 'value' => string, 'url' => string]
     */
    public function get_snapshot_facts(int $courseid, int $userid): array;

    /**
     * Short help topics about the plugin itself, in plain language.
     *
     * @return array List of ['topic' => string, 'text' => string, 'url' => string]
     */
    public function get_help_topics(): array;

    /**
     * Deep links into the plugin's screens for this learner.
     *
     * @param int $courseid
     * @param int $userid
     * @return array List of ['label' => string, 'url' => string]
     */
    public function get_deep_links(int $courseid, int $userid): array;

    /**
     * Items the plugin thinks the learner should do next.
     *
     * @param int $courseid
     * @param int $userid
     * @return array List of ['name' => string, 'reason' => string, 'url' => string, 'priority' => 1..6,
     *               'due' => int, 'minutes' => int, 'cmid' => int]
     */
    public function get_next_steps(int $courseid, int $userid): array;
}
