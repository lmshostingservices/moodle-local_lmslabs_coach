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
 * How a learner likes course material shown to them, in Moodle or in their own AI tool.
 *
 * Chosen by the learner, private to them, never shown to trainers and never used for grading or risk. Stored as one
 * user preference so a learner's export and deletion cover it with the rest of their preferences.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class learning_style {
    /** @var string User preference name. */
    const PREF = 'local_lmslabs_coach_style';

    /** @var array Chunk size => target words per part (about 200 words a minute, plus time to think). */
    const CHUNKS = ['short' => 150, 'standard' => 350, 'long' => 700];

    /** @var string[] How each part is presented. */
    const FORMATS = ['steps', 'summary', 'story', 'questions'];

    /** @var array Defaults: a standard chunk, step by step, plain English and a quick check after each part. */
    const DEFAULTS = ['chunk' => 'standard', 'format' => 'steps', 'plain' => true, 'checks' => true, 'focus' => false,
        'examples' => true];

    /**
     * The learner's style, with defaults for anything not chosen.
     *
     * @param int $userid
     * @return array
     */
    public static function get(int $userid): array {
        $raw = get_user_preferences(self::PREF, '', $userid);
        $saved = $raw ? json_decode($raw, true) : [];
        return self::clean(is_array($saved) ? $saved : []);
    }

    /**
     * Save some or all of the style. Unknown keys and values are dropped.
     *
     * @param int $userid
     * @param array $style
     * @return array The saved style.
     */
    public static function set(int $userid, array $style): array {
        $merged = self::clean(array_merge(self::get($userid), $style));
        set_user_preference(self::PREF, json_encode($merged), $userid);
        return $merged;
    }

    /**
     * Valid values only.
     *
     * @param array $style
     * @return array
     */
    public static function clean(array $style): array {
        $result = self::DEFAULTS;
        if (isset($style['chunk']) && isset(self::CHUNKS[$style['chunk']])) {
            $result['chunk'] = $style['chunk'];
        }
        if (isset($style['format']) && in_array($style['format'], self::FORMATS, true)) {
            $result['format'] = $style['format'];
        }
        foreach (['plain', 'checks', 'focus', 'examples'] as $flag) {
            if (array_key_exists($flag, $style)) {
                $result[$flag] = (bool) $style[$flag];
            }
        }
        return $result;
    }

    /**
     * Target words per part for a chunk size.
     *
     * @param string $chunk
     * @return int
     */
    public static function words(string $chunk): int {
        return self::CHUNKS[$chunk] ?? self::CHUNKS['standard'];
    }

    /**
     * Plain instructions for the AI on how to present material to this learner. Fixed text from the learner's own
     * choices, never free text, so it can't carry instructions of its own.
     *
     * @param array $style
     * @return string
     */
    public static function guidance(array $style): string {
        $style = self::clean($style);
        $lines = [get_string('style_g_format_' . $style['format'], 'local_lmslabs_coach')];
        $lines[] = get_string('style_g_chunk_' . $style['chunk'], 'local_lmslabs_coach');
        foreach (['plain', 'checks', 'focus', 'examples'] as $flag) {
            if ($style[$flag]) {
                $lines[] = get_string('style_g_' . $flag, 'local_lmslabs_coach');
            }
        }
        return implode(' ', $lines);
    }
}
