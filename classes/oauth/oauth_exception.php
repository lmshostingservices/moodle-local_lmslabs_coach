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

namespace local_lmslabs_coach\oauth;

/**
 * OAuth error with an RFC 6749 error code.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class oauth_exception extends \Exception {
    /** @var string */
    public $error;
    /** @var int HTTP status. */
    public $status;

    /**
     * Constructor.
     *
     * @param string $error
     * @param string $description
     * @param int $status HTTP status to send
     */
    public function __construct(string $error, string $description, int $status = 400) {
        $this->error = $error;
        $this->status = $status;
        parent::__construct($description);
    }

    /**
     * JSON body.
     *
     * @return array
     */
    public function to_array(): array {
        return ['error' => $this->error, 'error_description' => $this->getMessage()];
    }
}
