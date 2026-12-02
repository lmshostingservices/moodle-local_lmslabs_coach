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

namespace local_lmslabs_coach\coach\builtin;

/**
 * Shared defaults for the coach's built-in providers for LMS Labs course-level plugins.
 *
 * These read a plugin's tables directly, so the plugin needs no changes. A plugin that ships its own
 * {component}\coach\provider class replaces the built-in one.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class base implements \local_lmslabs_coach\coach\provider {
    /**
     * Help topics: none by default.
     *
     * @return array
     */
    public function get_help_topics(): array {
        return [];
    }

    /**
     * Deep links: none by default.
     *
     * @param int $courseid
     * @param int $userid
     * @return array
     */
    public function get_deep_links(int $courseid, int $userid): array {
        return [];
    }

    /**
     * Next steps: none by default.
     *
     * @param int $courseid
     * @param int $userid
     * @return array
     */
    public function get_next_steps(int $courseid, int $userid): array {
        return [];
    }

    /**
     * A date the learner can read, in their own time zone.
     *
     * @param int $time
     * @return string
     */
    protected static function day(int $time): string {
        return userdate($time, get_string('strftimedate', 'langconfig'));
    }

    /**
     * A fact row.
     *
     * @param string $key Language string key (fact_...).
     * @param string $value
     * @param string $url
     * @return array
     */
    protected static function fact(string $key, string $value, string $url = ''): array {
        return ['label' => get_string('fact_' . $key, 'local_lmslabs_coach'), 'value' => $value, 'url' => $url];
    }
}
