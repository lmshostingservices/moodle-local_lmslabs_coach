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

namespace local_lmslabs_coach\ai;

/**
 * A Claude Messages API client.
 *
 * Moodle plugins cannot bundle Composer packages through the Plugins directory, so the in-Moodle coach talks to the
 * Messages API over Moodle's own curl class (as Moodle 5.3's core Anthropic provider does).
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class client {
    /** @var string API version header. */
    const API_VERSION = '2023-06-01';

    /**
     * Where requests go.
     *
     * @return string
     */
    abstract protected function endpoint(): string;

    /**
     * Auth and routing headers.
     *
     * @param int $userid
     * @return string[]
     */
    abstract protected function headers(int $userid): array;

    /**
     * Short name of the AI source, for the admin status page.
     *
     * @return string
     */
    abstract public function source(): string;

    /**
     * Send one Messages API request.
     *
     * @param array $body
     * @param int $userid The learner, for metering. Never sent to Anthropic.
     * @return array Decoded response.
     * @throws \moodle_exception
     */
    public function send(array $body, int $userid): array {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $headers = array_merge([
            'Content-Type: application/json',
            'anthropic-version: ' . self::API_VERSION,
        ], $this->headers($userid));
        if (!empty($body['fallbacks'])) {
            $headers[] = 'anthropic-beta: server-side-fallback-2026-07-01';
        }
        $curl = new \curl();
        $curl->setHeader($headers);
        $raw = $curl->post($this->endpoint(), json_encode($body), ['CURLOPT_TIMEOUT' => 120]);
        $status = (int) ($curl->get_info()['http_code'] ?? 0);
        $data = json_decode((string) $raw, true);
        if ($status !== 200 || !is_array($data)) {
            $message = is_array($data) ? ($data['error']['message'] ?? 'Unknown error') : 'No response';
            throw new \moodle_exception('aierror', 'local_lmslabs_coach', '', (object) ['status' => $status,
                'message' => s($message)]);
        }
        return $data;
    }
}
