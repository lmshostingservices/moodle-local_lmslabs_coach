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
 * Direct calls to Anthropic with a site key: the coach plugin's own key, or the key from Moodle 5.3's
 * core Anthropic AI provider.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class anthropic_client extends client {
    /** @var string */
    protected $apikey;
    /** @var string */
    protected $url;
    /** @var string */
    protected $sourcename;

    /**
     * Constructor.
     *
     * @param string $apikey
     * @param string $sourcename sitekey or core
     * @param string $url Messages endpoint.
     */
    public function __construct(
        string $apikey,
        string $sourcename = 'sitekey',
        string $url = 'https://api.anthropic.com/v1/messages'
    ) {
        $this->apikey = $apikey;
        $this->sourcename = $sourcename;
        $this->url = $url ?: 'https://api.anthropic.com/v1/messages';
    }

    /**
     * Endpoint.
     *
     * @return string
     */
    protected function endpoint(): string {
        return $this->url;
    }

    /**
     * Headers.
     *
     * @param int $userid
     * @return string[]
     */
    protected function headers(int $userid): array {
        return ['x-api-key: ' . $this->apikey];
    }

    /**
     * Source.
     *
     * @return string
     */
    public function source(): string {
        return $this->sourcename;
    }
}
