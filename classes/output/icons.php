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

namespace local_lmslabs_coach\output;

/**
 * The coach's icons: Font Awesome, drawn through Moodle's own icon system.
 *
 * Every icon is a pix icon of this plugin (for example local_lmslabs_coach:check), mapped to a Font Awesome icon
 * in {@see local_lmslabs_coach_get_fontawesome_icon_map()}. Moodle 4.4 and later ship Font Awesome 6 Free (the
 * Moodle design system's icon set); Moodle 4.1 to 4.3 ship Font Awesome 4.7, so each icon names its 4.7 equivalent
 * too. Themes can remap any of them, like core icons.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class icons {
    /** @var array Icon name => [Font Awesome 6 class, Font Awesome 4.7 class]. Solid by default, regular for subtle UI. */
    const MAP = [
        'alert' => ['fa-triangle-exclamation', 'fa-exclamation-triangle'],
        'arrow' => ['fa-arrow-right', 'fa-arrow-right'],
        'book' => ['fa-book', 'fa-book'],
        'calendar' => ['fa-regular fa-calendar', 'fa-calendar'],
        'check' => ['fa-check', 'fa-check'],
        'circle' => ['fa-regular fa-circle', 'fa-circle-o'],
        'clock' => ['fa-regular fa-clock', 'fa-clock-o'],
        'flame' => ['fa-fire', 'fa-fire'],
        'lock' => ['fa-lock', 'fa-lock'],
        'message' => ['fa-regular fa-comment', 'fa-comment-o'],
        'play' => ['fa-play', 'fa-play'],
        'refresh' => ['fa-rotate-right', 'fa-refresh'],
        'send' => ['fa-paper-plane', 'fa-paper-plane'],
        'shield' => ['fa-shield-halved', 'fa-shield'],
        'target' => ['fa-bullseye', 'fa-bullseye'],
        'trash' => ['fa-trash-can', 'fa-trash'],
        'users' => ['fa-users', 'fa-users'],
        'x' => ['fa-xmark', 'fa-times'],
        'zap' => ['fa-bolt', 'fa-bolt'],
        'graduation' => ['fa-graduation-cap', 'fa-graduation-cap'],
        'helpcircle' => ['fa-regular fa-circle-question', 'fa-question-circle-o'],
        'lightbulb' => ['fa-regular fa-lightbulb', 'fa-lightbulb-o'],
        'messagetext' => ['fa-regular fa-message', 'fa-commenting-o'],
        'pen' => ['fa-pen', 'fa-pencil'],
        'search' => ['fa-magnifying-glass', 'fa-search'],
        'sparkles' => ['fa-wand-magic-sparkles', 'fa-magic'],
        // Choice cards and the learner journey.
        'stopwatch' => ['fa-stopwatch', 'fa-hourglass-start'],
        'hourglass' => ['fa-hourglass-half', 'fa-hourglass-half'],
        'bookopen' => ['fa-book-open', 'fa-book'],
        'bookmark' => ['fa-regular fa-bookmark', 'fa-bookmark-o'],
        'dumbbell' => ['fa-dumbbell', 'fa-heartbeat'],
        'eye' => ['fa-regular fa-eye', 'fa-eye'],
        'award' => ['fa-award', 'fa-trophy'],
        'trendup' => ['fa-arrow-trend-up', 'fa-line-chart'],
        'halfcircle' => ['fa-circle-half-stroke', 'fa-adjust'],
        'compass' => ['fa-regular fa-compass', 'fa-compass'],
        'circlecheck' => ['fa-regular fa-circle-check', 'fa-check-circle-o'],
        'sun' => ['fa-regular fa-sun', 'fa-sun-o'],
        'calendardays' => ['fa-regular fa-calendar-days', 'fa-calendar'],
        'bell' => ['fa-regular fa-bell', 'fa-bell-o'],
        'bellslash' => ['fa-regular fa-bell-slash', 'fa-bell-slash-o'],
        'link' => ['fa-link', 'fa-link'],
        'shuffle' => ['fa-shuffle', 'fa-random'],
        'undo' => ['fa-rotate-left', 'fa-undo'],
        'medkit' => ['fa-kit-medical', 'fa-medkit'],
        'truck' => ['fa-dolly', 'fa-truck'],
        'comments' => ['fa-regular fa-comments', 'fa-comments-o'],
        'flask' => ['fa-flask', 'fa-flask'],
        'wrench' => ['fa-screwdriver-wrench', 'fa-wrench'],
        'map' => ['fa-regular fa-map', 'fa-map-o'],
        'layers' => ['fa-layer-group', 'fa-clone'],
        // Help levels, the learner's own AI and course material in the AI tool.
        'unlock' => ['fa-lock-open', 'fa-unlock'],
        'plug' => ['fa-plug', 'fa-plug'],
        'copy' => ['fa-regular fa-copy', 'fa-files-o'],
        'listcheck' => ['fa-list-check', 'fa-tasks'],
        'brain' => ['fa-brain', 'fa-lightbulb-o'],
        'robot' => ['fa-robot', 'fa-android'],
        'userlock' => ['fa-user-lock', 'fa-user-secret'],
    ];

    /** @var int[] MDS icon sizes in px: sm 12, md 16 (default), lg 20, xl 24. */
    const SIZES = [12 => 'sm', 16 => 'md', 20 => 'lg', 24 => 'xl'];

    /**
     * The Font Awesome icon map for this Moodle: Font Awesome 6 from Moodle 4.4, 4.7 before.
     *
     * @return array local_lmslabs_coach:name => Font Awesome classes.
     */
    public static function fontawesome_map(): array {
        global $CFG;
        $column = (int) $CFG->branch >= 404 ? 0 : 1;
        $map = [];
        foreach (self::MAP as $name => $classes) {
            $map['local_lmslabs_coach:' . $name] = $classes[$column];
        }
        return $map;
    }

    /**
     * One decorative icon (hidden from screen readers; the text next to it carries the meaning).
     *
     * @param string $name A key of {@see MAP}; unknown names fall back to the arrow.
     * @param int $size Pixel size, snapped to the nearest MDS icon size.
     * @return string
     */
    public static function icon(string $name, int $size = 16): string {
        global $OUTPUT;
        $name = isset(self::MAP[$name]) ? $name : 'arrow';
        $step = 16;
        foreach (array_keys(self::SIZES) as $candidate) {
            if (abs($candidate - $size) < abs($step - $size)) {
                $step = $candidate;
            }
        }
        return $OUTPUT->pix_icon($name, '', 'local_lmslabs_coach', ['class' => 'lmc-icon lmc-icon-' . self::SIZES[$step]]);
    }

    /**
     * Icon for a next-step kind.
     *
     * @param string $kind
     * @return array [icon, tone]
     */
    public static function for_step(string $kind): array {
        switch ($kind) {
            case 'overdue':
                return ['alert', 'is-danger'];
            case 'duesoon':
                return ['clock', 'is-warning'];
            case 'resume':
                return ['play', ''];
            case 'fixmistakes':
                return ['target', ''];
            case 'resubmit':
                return ['refresh', 'is-warning'];
            case 'revise':
                return ['book', ''];
            case 'submitdraft':
                return ['send', 'is-warning'];
            case 'retry':
                return ['refresh', ''];
            case 'talktotrainer':
                return ['alert', 'is-warning'];
            case 'session':
                return ['calendar', 'is-warning'];
            default:
                return ['arrow', ''];
        }
    }
}
