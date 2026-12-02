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
 * Daily cap on in-Moodle coach use, per learner: messages and Claude tokens. Stored as a user preference.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class usage {
    /** @var string Preference name. */
    const PREF = 'local_lmslabs_coach_usage';
    /** @var int Default messages a day. */
    const DEFAULT_MESSAGES = 40;
    /** @var int Default tokens a day. */
    const DEFAULT_TOKENS = 400000;

    /**
     * Today's usage.
     *
     * @param int $userid
     * @return array [messages, tokens]
     */
    public static function today(int $userid): array {
        $raw = (string) get_user_preferences(self::PREF, '', $userid);
        $parts = explode(':', $raw);
        if (count($parts) !== 3 || $parts[0] !== date('Ymd')) {
            return [0, 0];
        }
        return [(int) $parts[1], (int) $parts[2]];
    }

    /**
     * Has the learner reached today's cap?
     *
     * @param int $userid
     * @return bool
     */
    public static function capped(int $userid): bool {
        [$messages, $tokens] = self::today($userid);
        $maxmessages = (int) (get_config('local_lmslabs_coach', 'dailymessages') ?: self::DEFAULT_MESSAGES);
        $maxtokens = (int) (get_config('local_lmslabs_coach', 'dailytokens') ?: self::DEFAULT_TOKENS);
        return $messages >= $maxmessages || $tokens >= $maxtokens;
    }

    /**
     * Add tokens to today's count without counting another message.
     *
     * @param int $userid
     * @param int $tokens
     * @return void
     */
    public static function add_tokens(int $userid, int $tokens): void {
        [$messages, $used] = self::today($userid);
        set_user_preference(self::PREF, date('Ymd') . ':' . $messages . ':' . ($used + $tokens), $userid);
    }

    /**
     * Count one message and its tokens.
     *
     * @param int $userid
     * @param int $tokens
     * @return void
     */
    public static function record(int $userid, int $tokens): void {
        [$messages, $used] = self::today($userid);
        set_user_preference(self::PREF, date('Ymd') . ':' . ($messages + 1) . ':' . ($used + $tokens), $userid);
    }

    /**
     * Give back a reserved message when the chat failed before the learner got a reply.
     *
     * @param int $userid
     * @return void
     */
    public static function refund(int $userid): void {
        [$messages, $used] = self::today($userid);
        if ($messages > 0) {
            set_user_preference(self::PREF, date('Ymd') . ':' . ($messages - 1) . ':' . $used, $userid);
        }
    }
}
