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

namespace local_lmslabs_coach\local;

/**
 * Smooths differences between Moodle 4.1 and 5.3.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class compat {
    /**
     * Load a quiz attempt object (mod_quiz\quiz_attempt from 4.2, quiz_attempt before).
     *
     * @param int $attemptid
     * @return object
     */
    public static function quiz_attempt(int $attemptid) {
        global $CFG;
        if (class_exists('\mod_quiz\quiz_attempt')) {
            return \mod_quiz\quiz_attempt::create($attemptid);
        }
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        return \quiz_attempt::create($attemptid);
    }

    /**
     * Mint a web service token for the coach service.
     *
     * @param int $userid
     * @param int $validuntil
     * @return \stdClass The external_tokens record.
     */
    public static function generate_token(int $userid, int $validuntil): \stdClass {
        global $CFG, $DB;
        $service = $DB->get_record('external_services', ['shortname' => 'lmslabs_coach', 'enabled' => 1], '*', MUST_EXIST);
        $context = \context_system::instance();
        if (class_exists('\core_external\util')) {
            $token = \core_external\util::generate_token(
                EXTERNAL_TOKEN_PERMANENT,
                $service,
                $userid,
                $context,
                $validuntil,
                '',
                'LMS Labs Completion Coach'
            );
        } else {
            require_once($CFG->libdir . '/externallib.php');
            $token = external_generate_token(EXTERNAL_TOKEN_PERMANENT, $service, $userid, $context, $validuntil);
        }
        return $DB->get_record('external_tokens', ['token' => $token], '*', MUST_EXIST);
    }

    /**
     * Moodle major version as an integer, e.g. 503.
     *
     * @return int
     */
    public static function moodle_branch(): int {
        global $CFG;
        return (int) ($CFG->branch ?? 0);
    }

    /**
     * The site's log reader, through the log manager: the standard log store when it is on, otherwise any enabled
     * store that can be queried (for example the external database store). Null when no such store is enabled.
     *
     * The coach never reads a log table directly, so it keeps working when the standard store is replaced.
     *
     * @return \core\log\sql_reader|null
     */
    public static function log_reader(): ?\core\log\sql_reader {
        $readers = get_log_manager()->get_readers('\core\log\sql_reader');
        if (!$readers) {
            return null;
        }
        return $readers['logstore_standard'] ?? reset($readers);
    }

    /**
     * Is there a log store the coach can read (see {@see log_reader()})?
     *
     * @return bool
     */
    public static function standard_log_enabled(): bool {
        return self::log_reader() !== null;
    }

    /**
     * Plain text from HTML, trimmed to a length.
     *
     * @param string|null $html
     * @param int $max
     * @return string
     */
    public static function text(?string $html, int $max = 600): string {
        $text = trim(preg_replace('/\s+/u', ' ', html_to_text((string) $html, 0, false)));
        return \core_text::strlen($text) > $max ? \core_text::substr($text, 0, $max - 1) . '…' : $text;
    }
}
