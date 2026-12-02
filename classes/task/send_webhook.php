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

namespace local_lmslabs_coach\task;

/**
 * Post one signed webhook to the nudge worker.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class send_webhook extends \core\task\adhoc_task {
    /**
     * Run.
     *
     * @return void
     */
    public function execute() {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $url = (string) get_config('local_lmslabs_coach', 'webhookurl');
        $secret = (string) get_config('local_lmslabs_coach', 'webhooksecret');
        if ($url === '' || $secret === '') {
            return;
        }
        $body = json_encode($this->get_custom_data());
        $timestamp = time();
        $curl = new \curl(['ignoresecurity' => false]);
        $curl->setHeader([
            'Content-Type: application/json',
            'X-LMSLabs-Timestamp: ' . $timestamp,
            'X-LMSLabs-Signature: ' . \local_lmslabs_coach\observer::sign($body, $timestamp, $secret),
        ]);
        $curl->post($url, $body, ['CURLOPT_TIMEOUT' => 10]);
        $code = $curl->get_info()['http_code'] ?? 0;
        if ($code >= 500 || $code === 0) {
            // Throwing makes the task manager retry with back-off.
            throw new \moodle_exception('webhookfailed', 'local_lmslabs_coach', '', $code);
        }
    }
}
