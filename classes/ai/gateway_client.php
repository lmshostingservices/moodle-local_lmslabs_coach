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
 * LMS Labs AI credits: requests go through the LMS Labs gateway, which holds the Anthropic key, meters use per
 * active learner and applies the plan's fair-use cap. The learner is identified by a one-way hash only.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class gateway_client extends client {
    /** @var string */
    protected $licencekey;
    /** @var string */
    protected $url;

    /**
     * Constructor.
     *
     * @param string $licencekey
     * @param string $url Gateway base URL.
     */
    public function __construct(string $licencekey, string $url) {
        $this->licencekey = $licencekey;
        $this->url = rtrim($url, '/');
    }

    /**
     * Endpoint.
     *
     * @return string
     */
    protected function endpoint(): string {
        return $this->url . '/v1/messages';
    }

    /**
     * Headers.
     *
     * @param int $userid
     * @return string[]
     */
    protected function headers(int $userid): array {
        global $CFG;
        return [
            'Authorization: Bearer ' . $this->licencekey,
            'X-LMSLabs-Site: ' . parse_url($CFG->wwwroot, PHP_URL_HOST),
            'X-LMSLabs-Learner: ' . hash('sha256', $CFG->wwwroot . '|' . $userid . '|' . get_site_identifier()),
        ];
    }

    /**
     * Source.
     *
     * @return string
     */
    public function source(): string {
        return 'credits';
    }
}
