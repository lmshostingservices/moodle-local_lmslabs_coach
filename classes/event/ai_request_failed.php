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

namespace local_lmslabs_coach\event;

/**
 * The coach could not get an answer from the AI service. Logged so admins can see outages and key problems in
 * Moodle's logs; the learner only sees a friendly message.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ai_request_failed extends \core\event\base {
    /**
     * Init.
     *
     * @return void
     */
    protected function init() {
        $this->data['crud'] = 'r';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    /**
     * Name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_ai_request_failed', 'local_lmslabs_coach');
    }

    /**
     * Description, for the log report.
     *
     * @return string
     */
    public function get_description() {
        return "The coach could not get an AI reply for the user with id '{$this->userid}' in the course with id "
            . "'{$this->courseid}'. AI source: " . s($this->other['source'] ?? '') . ', HTTP status: '
            . (int) ($this->other['status'] ?? 0) . ', message: ' . s($this->other['message'] ?? '');
    }

    /**
     * Validate.
     *
     * @return void
     */
    protected function validate_data() {
        parent::validate_data();
        if (!isset($this->other['status'])) {
            throw new \coding_exception('The \'status\' value must be set in other.');
        }
    }

    /**
     * Mapping for backup and restore of logs: nothing to map in other.
     *
     * @return bool
     */
    public static function get_other_mapping() {
        return false;
    }
}
