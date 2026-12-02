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

use local_lmslabs_coach\local\choices;
use local_lmslabs_coach\local\journey;
use local_lmslabs_coach\local\learning_skills;

/**
 * Template context for the learner's coach page.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class panel {
    /** @var array Icon for each learning habit. */
    const HABIT_ICONS = ['tried' => 'lightbulb', 'explained' => 'messagetext', 'quizzed' => 'helpcircle', 'reflected' => 'pen'];

    /**
     * Apply the site's appearance setting: "device" adds a body class so the coach follows the system dark mode.
     * Every coach page calls this just before printing the header.
     *
     * @return void
     */
    public static function appearance(): void {
        global $PAGE;
        if (get_config('local_lmslabs_coach', 'appearance') === 'device' && $PAGE->state < \moodle_page::STATE_PRINTING_HEADER) {
            $PAGE->add_body_class('lmc-follow-device');
        }
    }

    /**
     * The coach's own accent colour, sanitised for inline CSS. Empty means "use the theme's brand colour",
     * which styles.css reads from Moodle's design system tokens.
     *
     * @return string
     */
    public static function accent(): string {
        $accent = (string) get_config('local_lmslabs_coach', 'accent');
        return preg_match('/^#[0-9a-fA-F]{3,8}$/', $accent) ? $accent : '';
    }

    /**
     * Attributes for a coach page's root element: the lmc class, plus the accent override when one is set.
     *
     * @param string $class Extra classes.
     * @return array
     */
    public static function root_attributes(string $class = ''): array {
        $accent = self::accent();
        return ['class' => trim('lmc ' . $class)] + ($accent ? ['style' => "--lmc-accent: {$accent};"] : []);
    }

    /**
     * Build the context.
     *
     * @param array $s Snapshot.
     * @param bool $chatavailable
     * @param string $source
     * @return array
     */
    public static function context(array $s, bool $chatavailable, string $source): array {
        global $USER, $SESSION;
        $paused = \local_lmslabs_coach\local\aiact::paused();
        $chatavailable = $chatavailable && !$paused;
        $percent = $s['progress']['percent'];
        $circumference = 2 * M_PI * 58;
        $grade = $s['grade'];
        $below = $grade['percent'] !== null && $grade['passmark'] !== null && $grade['percent'] < $grade['passmark'];

        $steps = [];
        foreach ($s['nextsteps'] as $i => $step) {
            [$icon, $tone] = icons::for_step($step['kind']);
            $steps[] = $step + [
                'icon' => icons::icon($icon), 'tone' => $tone, 'first' => $i === 0,
                'minuteslabel' => $step['minutes'] ? get_string('minutes_short', 'local_lmslabs_coach', $step['minutes']) : '',
            ];
        }
        $first = array_shift($steps);

        // Two-week due strip, today first.
        $strip = [];
        $today = usergetmidnight(time());
        for ($d = 0; $d < 14; $d++) {
            $start = $today + $d * DAYSECS;
            $items = array_filter($s['due'], fn($i) => $i['due'] >= $start && $i['due'] < $start + DAYSECS);
            $overdue = $d === 0 && array_filter($s['due'], fn($i) => $i['overdue']);
            $strip[] = [
                'weekday' => \core_text::substr(userdate($start, '%a'), 0, 1),
                'date' => userdate($start, '%e'),
                'class' => ($overdue ? 'has-overdue ' : '') . ($items ? 'has-due ' : '') . ($d === 0 ? 'is-today' : ''),
                'title' => userdate($start, get_string('strftimedaydate', 'langconfig')) .
                    ($items ? ': ' . implode(', ', array_map(fn($i) => $i['name'], $items)) : ''),
            ];
        }
        $due = array_map(fn($i) => $i + [
            'when' => userdate($i['due'], get_string('strftimedaydatetime', 'langconfig')),
            'tone' => $i['overdue'] ? 'is-warning' : 'is-accent',
            'label' => $i['overdue'] ? get_string('overdue', 'local_lmslabs_coach')
                : get_string('due_' . $i['kind'], 'local_lmslabs_coach'),
        ], array_slice($s['due'], 0, 4));

        return [
            'course' => $s['course'],
            'headline' => $s['headline'],
            'percent' => $percent,
            'done' => $s['progress']['done'],
            'total' => $s['progress']['total'],
            'dasharray' => round($circumference, 2),
            'dashoffset' => round($circumference * (1 - $percent / 100), 2),
            'hasgrade' => $grade['percent'] !== null,
            'grade' => $grade['percent'] !== null ? round($grade['percent']) : null,
            'passmark' => $grade['passmark'] !== null ? round($grade['passmark']) : null,
            'haspassmark' => $grade['passmark'] !== null,
            'gradewidth' => $grade['percent'] !== null ? min(100, max(0, $grade['percent'])) : 0,
            'below' => $below,
            'neededtext' => $grade['needed'] ? get_string('grade_needed', 'local_lmslabs_coach', (object) $grade['needed']) : '',
            'accent' => self::accent(),
            'distance' => $s['distance']['label'],
            'activitiesleft' => $s['distance']['activitiesleft'],
            'streak' => $s['howgoing']['streak'],
            'minutesthisweek' => $s['howgoing']['minutesthisweek'],
            'first' => $first,
            'steps' => array_values($steps),
            'hassteps' => !empty($steps),
            'strip' => $strip,
            'greeting' => get_string('coach_greeting', 'local_lmslabs_coach', $USER->firstname),
            'due' => array_values($due),
            'hasdue' => !empty($due),
            'chatavailable' => $chatavailable,
            'ownaiurl' => \local_lmslabs_coach\local\ai_apps::enabled()
                ? (new \moodle_url('/local/lmslabs_coach/ownai.php'))->out(false) : '',
            'history' => $chatavailable ? self::history((int) $s['course']['id']) : [],
            'source' => $source,
            'aipaused' => $paused,
            'canreport' => $chatavailable && \local_lmslabs_coach\local\aiact::reports_enabled(),
            'abouturl' => (new \moodle_url('/local/lmslabs_coach/about.php', ['courseid' => $s['course']['id']]))->out(false),
            'aiprovider' => \local_lmslabs_coach\local\aiact::MODEL_PROVIDER,
            'icons' => [
                'flame' => icons::icon('flame', 16), 'clock' => icons::icon('clock', 16), 'send' => icons::icon('send', 18),
                'zap' => icons::icon('zap', 18), 'calendar' => icons::icon('calendar', 18), 'check' => icons::icon('check', 22),
                'shield' => icons::icon('shield', 16), 'alert' => icons::icon('alert', 12),
            ],
            'suggestions' => [
                ['text' => get_string('suggest_where', 'local_lmslabs_coach')],
                ['text' => get_string('suggest_wrong', 'local_lmslabs_coach')],
                ['text' => get_string('suggest_plan', 'local_lmslabs_coach')],
            ],
            'learn' => self::learn((int) $s['course']['id'], (int) $USER->id),
            'hashistory' => $chatavailable && !empty($SESSION->{'local_lmslabs_coach_chat_' . $s['course']['id']}),
        ] + ($chatavailable ? self::journey((int) $s['course']['id'], (int) $USER->id) : ['journey' => null,
            'hello' => get_string('coach_hello', 'local_lmslabs_coach'), 'starthtml' => '']);
    }

    /**
     * The visual journey in the chat: the path strip, the side doors, and the cards a fresh conversation opens with
     * (the welcome on a first visit, then the time picker).
     *
     * @param int $courseid
     * @param int $userid
     * @return array journey, hello, starthtml
     */
    public static function journey(int $courseid, int $userid): array {
        global $SESSION;
        $stage = journey::stage($courseid, $userid);
        $fresh = empty($SESSION->{'local_lmslabs_coach_chat_' . $courseid});
        $starthtml = '';
        $hello = get_string('coach_hello', 'local_lmslabs_coach');
        if ($stage === 'welcome') {
            $hello = get_string('coach_welcome_hello', 'local_lmslabs_coach');
            $set = choices::welcome((new \moodle_url('/local/lmslabs_coach/about.php', ['courseid' => $courseid]))->out(false));
            $starthtml = choices::render($set, choices::remember($courseid, $set, 'welcome'));
        } else if ($fresh) {
            $hello = get_string('coach_today_hello', 'local_lmslabs_coach');
            $set = choices::time_picker();
            $starthtml = choices::render($set, choices::remember($courseid, $set, 'time'));
        }
        return [
            'journey' => journey::strip($stage) + [
                'progressicon' => icons::icon('trendup', 16),
                'skillsicon' => icons::icon('compass', 16),
                'wrapupicon' => icons::icon('circlecheck', 16),
            ],
            'hello' => $hello,
            'starthtml' => $starthtml,
        ];
    }

    /**
     * Learn with AI: the learning modes for the coach, and the learner's lessons and habits card.
     *
     * @param int $courseid
     * @param int $userid
     * @return array|null Null when Learn with AI is off.
     */
    public static function learn(int $courseid, int $userid): ?array {
        if (!learning_skills::enabled()) {
            return null;
        }
        $current = learning_skills::session_mode($courseid);
        $modes = [];
        foreach (learning_skills::MODES as $mode => [$icon, $habit]) {
            $modes[] = [
                'mode' => $mode,
                'icon' => icons::icon($icon, 16),
                'iconlg' => icons::icon($icon, 20),
                'title' => get_string("ls_mode_{$mode}", 'local_lmslabs_coach'),
                'short' => get_string("ls_modeshort_{$mode}", 'local_lmslabs_coach'),
                'summary' => get_string("ls_mode_{$mode}_sum", 'local_lmslabs_coach'),
                'start' => get_string("ls_mode_{$mode}_start", 'local_lmslabs_coach'),
                'selected' => $mode === $current,
                'iscoach' => $mode === learning_skills::MODE_COACH,
            ];
        }
        $o = learning_skills::overview($userid, $courseid);
        $habits = [];
        foreach (learning_skills::HABITS as $habit) {
            $days = $o['habits']['week'][$habit];
            $dots = array_map(fn($d) => ['on' => in_array($habit, $d['habits'], true)], $o['habits']['days']);
            $habits[] = [
                'habit' => $habit,
                'icon' => icons::icon(self::HABIT_ICONS[$habit], 16),
                'label' => get_string("ls_habit_{$habit}", 'local_lmslabs_coach'),
                'desc' => get_string("ls_habit_{$habit}_desc", 'local_lmslabs_coach'),
                'value' => $days,
                'unit' => get_string($days === 1 ? 'ls_day' : 'ls_daysunit', 'local_lmslabs_coach'),
                'dots' => $dots,
                'ison' => $days > 0,
            ];
        }
        $next = null;
        foreach ($o['lessons'] as $lesson) {
            if ($lesson['key'] === $o['nextlesson']) {
                $next = $lesson + [
                    'icon' => icons::icon(learning_skills::LESSONS[$lesson['key']][0], 20),
                    'url' => (new \moodle_url('/local/lmslabs_coach/learnskills.php', ['courseid' => $courseid,
                        'lesson' => $lesson['key']]))->out(false),
                    'minuteslabel' => get_string('ls_minutes', 'local_lmslabs_coach', $lesson['minutes']),
                ];
            }
        }
        $current = array_values(array_filter($modes, fn($m) => $m['selected']))[0];
        return [
            'modes' => $modes,
            'tiles' => array_values(array_filter($modes, fn($m) => !$m['iscoach'])),
            'current' => $current,
            'currentiscoach' => $current['iscoach'],
            'habits' => $habits,
            'activedays' => get_string('ls_activedays', 'local_lmslabs_coach', $o['habits']['activedays']),
            'hashabits' => $o['habits']['activedays'] > 0,
            'next' => $next,
            'lessonsdone' => $o['lessonsdone'],
            'lessonstotal' => $o['lessonstotal'],
            'lessonspercent' => (int) round(100 * $o['lessonsdone'] / max(1, $o['lessonstotal'])),
            'lessonsprogress' => get_string(
                'ls_lessons_progress',
                'local_lmslabs_coach',
                (object) ['done' => $o['lessonsdone'], 'total' => $o['lessonstotal']]
            ),
            'url' => (new \moodle_url('/local/lmslabs_coach/learnskills.php', ['courseid' => $courseid]))->out(false),
            'icons' => ['sparkles' => icons::icon('sparkles', 18), 'shield' => icons::icon('shield', 12),
                'check' => icons::icon('check', 20), 'arrow' => icons::icon('arrow', 16)],
        ];
    }

    /**
     * This session's conversation, so it survives moving between pages.
     *
     * @param int $courseid
     * @return array
     */
    protected static function history(int $courseid): array {
        global $SESSION;
        $key = 'local_lmslabs_coach_chat_' . $courseid;
        $context = \context_course::instance($courseid);
        $reported = $SESSION->local_lmslabs_coach_reported ?? [];
        $history = $SESSION->$key ?? [];
        $last = count($history) - 1;
        $sets = $SESSION->{'local_lmslabs_coach_sets_' . $courseid} ?? [];
        $out = [];
        foreach (array_values($history) as $i => $turn) {
            // Only the latest reply keeps its cards live; a set is shown again only while it is still remembered.
            $extras = $turn[5] ?? [];
            $cards = '';
            if ($i === $last && !empty($extras['practice'])) {
                $cards .= journey_cards::practice($extras['practice']);
            }
            if ($i === $last && !empty($extras['setid']) && isset($sets[$extras['setid']])) {
                $cards .= choices::render($sets[$extras['setid']], $extras['setid']);
            }
            $out[] = ['user' => $turn[0],
                'html' => format_text($turn[1], FORMAT_MARKDOWN, ['context' => $context]),
                'turnid' => (string) ($turn[2] ?? ''),
                'reported' => isset($turn[2]) && !empty($reported[$turn[2]]),
                'cardhtml' => $cards];
        }
        return $out;
    }
}
