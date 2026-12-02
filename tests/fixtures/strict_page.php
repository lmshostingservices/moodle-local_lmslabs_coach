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
 * A page that behaves like $PAGE in an AJAX request on a developer-debug site: reading the context before anything
 * set it throws, instead of quietly falling back to the system context as it does in CLI and PHPUnit.
 *
 * @package    local_lmslabs_coach
 * @category   test
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Strict page for tests.
 */
class local_lmslabs_coach_strict_page extends moodle_page {
    /**
     * Throw when the context was never set, as AJAX_SCRIPT with debugdeveloper does.
     *
     * @return context
     */
    protected function magic_get_context() {
        if (is_null($this->_context)) {
            throw new coding_exception('$PAGE->context was not set. You may have forgotten '
                . 'to call require_login() or $PAGE->set_context()');
        }
        return $this->_context;
    }
}
