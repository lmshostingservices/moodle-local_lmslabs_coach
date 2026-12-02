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

use local_lmslabs_coach\output\icons;

/**
 * Choice cards: the coach asks a question and the learner taps an answer instead of typing it.
 *
 * A choice set comes from the model (the offer_choices tool) or from the coach itself (the time picker, the
 * confidence check, reminders). Everything the model sends is cleaned here before it reaches a page: plain text
 * with length caps, icons only from a fixed list of names, no links of its own (an activity link is resolved from
 * a cmid the learner can see), at most one Suggested card, and help-ladder rungs the trainer's policy does not
 * allow are always shown locked, whatever the model asked for.
 *
 * Offered sets are remembered in the learner's session, so a tap is checked against what was really offered and
 * the text sent on is the coach's own, never text from the browser.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class choices {
    /** @var string[] Kinds of set: single choice, multi choice, a scale in one row, tiles in a grid. */
    const KINDS = ['single', 'multi', 'scale', 'tiles'];
    /** @var string[] Journey stages a set can belong to. */
    const STAGES = ['today', 'doit', 'unstuck', 'wrapup', 'progress', 'skills'];
    /** @var int Most choices in one set. */
    const MAX = 6;
    /** @var int Sets remembered per course in the session. */
    const KEEP = 8;
    /** @var array<string, int> Length caps, in characters. */
    const CAPS = ['question' => 160, 'label' => 48, 'hint' => 90, 'badge' => 16, 'reply' => 240, 'reason' => 120,
        'practice' => 400, 'why' => 300];

    /** @var array<string, string> Icon names the model may use => icon in {@see icons::MAP}. */
    const ICONS = [
        'time10' => 'stopwatch', 'time20' => 'clock', 'time45' => 'hourglass', 'time' => 'clock',
        'unsure' => 'helpcircle', 'start' => 'play', 'resume' => 'play', 'fix' => 'undo', 'revise' => 'bookopen',
        'read' => 'bookopen', 'hint' => 'lightbulb', 'reading' => 'bookmark', 'explain' => 'messagetext',
        'practise' => 'dumbbell', 'quiz' => 'helpcircle', 'reveal' => 'eye', 'see' => 'eye', 'outcome' => 'award',
        'progress' => 'trendup', 'waiting' => 'hourglass', 'covered' => 'halfcircle', 'explore' => 'compass',
        'confident' => 'circlecheck', 'gettingthere' => 'trendup', 'lost' => 'compass', 'tomorrow' => 'sun',
        'later' => 'calendardays', 'noreminder' => 'bellslash', 'remind' => 'bell', 'different' => 'shuffle',
        'due' => 'calendar', 'course' => 'graduation', 'skill' => 'target', 'target' => 'target', 'firstaid' => 'medkit',
        'machinery' => 'truck', 'people' => 'comments', 'chemicals' => 'flask', 'tools' => 'wrench', 'safety' => 'alert',
        'map' => 'map', 'trainer' => 'users', 'notes' => 'pen', 'reflect' => 'pen', 'search' => 'search',
        'yes' => 'check', 'no' => 'x', 'connect' => 'link', 'submit' => 'send', 'other' => 'arrow',
        'speed' => 'zap', 'streak' => 'flame', 'locked' => 'lock', 'layers' => 'layers',
    ];

    /** @var int[] Help-ladder rungs that need the trainer's policy and Moodle's review options to allow them. */
    const GATED_RUNGS = [6];

    /**
     * Clean a choice set the model offered.
     *
     * @param array $in The offer_choices tool input.
     * @param array|null $allowedrungs Rungs allowed for the attempt the set is about; null when no attempt was reviewed.
     * @param \stdClass|null $course Course, to turn cmids into links the learner can open.
     * @param int $userid
     * @return array|null The clean set, or null when fewer than two choices survive.
     */
    public static function clean(array $in, ?array $allowedrungs = null, ?\stdClass $course = null, int $userid = 0): ?array {
        $kind = in_array($in['kind'] ?? '', self::KINDS, true) ? $in['kind'] : 'single';
        $stage = in_array($in['stage'] ?? '', self::STAGES, true) ? $in['stage'] : '';
        $modinfo = $course && $userid ? get_fast_modinfo($course, $userid) : null;
        $out = [];
        $ids = [];
        $recommended = false;
        foreach (array_slice(array_values((array) ($in['choices'] ?? [])), 0, self::MAX) as $i => $c) {
            if (!is_array($c)) {
                continue;
            }
            $label = self::text($c['label'] ?? '', 'label');
            if ($label === '') {
                continue;
            }
            $id = self::slug((string) ($c['id'] ?? ''), 'c' . ($i + 1));
            while (isset($ids[$id])) {
                $id = self::slug($id . 'x', 'c' . ($i + 1));
            }
            $ids[$id] = true;
            $choice = [
                'id' => $id,
                'label' => $label,
                'hint' => self::text($c['hint'] ?? '', 'hint'),
                'icon' => self::icon((string) ($c['icon'] ?? '')),
                'badge' => self::text($c['badge'] ?? '', 'badge'),
                'reply' => self::text(($c['reply'] ?? '') ?: $label, 'reply'),
                'recommended' => false,
                'locked' => !empty($c['locked']),
                'reason' => self::text($c['reason'] ?? '', 'reason'),
                'rung' => 0,
                'url' => '',
                'action' => 'send',
            ];
            $rung = (int) ($c['rung'] ?? 0);
            if ($rung >= 1 && $rung <= 6) {
                $choice['rung'] = $rung;
                $allowed = $allowedrungs === null ? !in_array($rung, self::GATED_RUNGS, true)
                    : in_array($rung, array_map('intval', $allowedrungs), true);
                if (!$allowed) {
                    // The policy wins over the model: the card stays visible so the learner learns the rule, but locked.
                    $choice['locked'] = true;
                    $choice['reason'] = get_string(
                        $rung === 6 ? 'choice_locked_reveal' : 'choice_locked_policy',
                        'local_lmslabs_coach'
                    );
                }
            }
            if ($choice['locked']) {
                $choice['icon'] = 'lock';
                $choice['reason'] = $choice['reason'] ?: get_string('choice_locked', 'local_lmslabs_coach');
            }
            $cmid = (int) ($c['cmid'] ?? 0);
            if ($cmid && $modinfo && !$choice['locked']) {
                try {
                    $cm = $modinfo->get_cm($cmid);
                    if ($cm->uservisible && $cm->url) {
                        $choice['url'] = $cm->url->out(false);
                        $choice['cmid'] = $cmid;
                    }
                } catch (\Throwable $e) {
                    // Not an activity in this course: no link.
                    unset($e);
                }
            }
            if (!empty($c['recommended']) && !$recommended && !$choice['locked']) {
                $choice['recommended'] = true;
                $recommended = true;
            }
            $out[] = $choice;
        }
        $open = array_filter($out, fn($c) => !$c['locked']);
        if (count($out) < 2 || !$open) {
            return null;
        }
        return [
            'question' => self::text($in['question'] ?? '', 'question'),
            'kind' => $kind === 'multi' && count($open) < 2 ? 'single' : $kind,
            'stage' => $stage,
            'choices' => $out,
        ];
    }

    /**
     * Clean practice questions the model wrote (the show_practice tool): fresh questions, never a live quiz's own.
     *
     * @param array $in
     * @return array|null topic and questions, or null when no question survives.
     */
    public static function practice(array $in): ?array {
        $questions = [];
        foreach (array_slice(array_values((array) ($in['questions'] ?? [])), 0, 5) as $q) {
            if (!is_array($q)) {
                continue;
            }
            $options = [];
            foreach (array_slice(array_values((array) ($q['options'] ?? [])), 0, 5) as $o) {
                $text = self::text($o, 'reply');
                if ($text !== '') {
                    $options[] = $text;
                }
            }
            $answer = (int) ($q['answer'] ?? -1);
            $question = self::text($q['question'] ?? '', 'practice');
            if (
                $question === '' || count($options) < 2 || $answer < 0 || $answer >= count($options)
                    || count(array_unique($options)) !== count($options)
            ) {
                continue;
            }
            $questions[] = ['question' => $question, 'options' => $options, 'answer' => $answer,
                'why' => self::text($q['why'] ?? '', 'why')];
        }
        if (!$questions) {
            return null;
        }
        return ['topic' => self::text($in['topic'] ?? '', 'label'), 'questions' => $questions];
    }

    /**
     * The time picker that opens a session.
     *
     * @return array
     */
    public static function time_picker(): array {
        $c = fn($id, $icon) => self::builtin($id, $icon, "choice_{$id}", "choice_{$id}_hint", "choice_{$id}_reply");
        return ['question' => get_string('choice_time_q', 'local_lmslabs_coach'), 'kind' => 'single', 'stage' => 'today',
            'choices' => [$c('time10', 'stopwatch'), $c('time20', 'clock'), $c('time45', 'hourglass'),
                $c('timeunsure', 'helpcircle')]];
    }

    /**
     * The welcome choices, first visit only.
     *
     * @param string $abouturl
     * @return array
     */
    public static function welcome(string $abouturl): array {
        $start = self::builtin('start', 'play', 'choice_welcome_start', 'choice_welcome_start_hint', '');
        $start['recommended'] = true;
        $start['action'] = 'welcome';
        $about = self::builtin('about', 'eye', 'choice_welcome_about', 'choice_welcome_about_hint', '');
        $about['action'] = 'link';
        $about['url'] = $abouturl;
        $later = self::builtin('notnow', 'clock', 'choice_welcome_later', 'choice_welcome_later_hint', '');
        $later['action'] = 'dismiss';
        return ['question' => get_string('choice_welcome_q', 'local_lmslabs_coach'), 'kind' => 'single', 'stage' => '',
            'choices' => [$start, $about, $later]];
    }

    /**
     * The confidence check at wrap-up. The answer goes to the coach only; it is never stored or shown to anyone.
     *
     * @return array
     */
    public static function confidence(): array {
        $c = fn($id, $icon) => self::builtin($id, $icon, "choice_{$id}", '', "choice_{$id}_reply");
        return ['question' => get_string('choice_confidence_q', 'local_lmslabs_coach'), 'kind' => 'scale', 'stage' => 'wrapup',
            'choices' => [$c('confident', 'circlecheck'), $c('gettingthere', 'trendup'), $c('stillunsure', 'helpcircle'),
                $c('lost', 'compass')]];
    }

    /**
     * When to check in next. Times are in the learner's own time zone; the nudge still waits for their quiet hours.
     *
     * @param int $userid
     * @param int|null $now
     * @return array
     */
    public static function reminders(int $userid, ?int $now = null): array {
        $now = $now ?? time();
        $format = get_string('strftimedaytime', 'langconfig');
        $tomorrow = self::builtin('checkin1', 'sun', 'choice_checkin1', '', '');
        $tz = \core_date::get_user_timezone(\core_user::get_user($userid));
        $tomorrow['hint'] = userdate(self::checkin_time(1, $userid, $now), $format, $tz);
        $tomorrow['recommended'] = true;
        $later = self::builtin('checkin2', 'calendardays', 'choice_checkin2', '', '');
        $later['hint'] = userdate(self::checkin_time(2, $userid, $now), $format, $tz);
        $none = self::builtin('checkin0', 'bellslash', 'choice_checkin0', 'choice_checkin0_hint', '');
        $tomorrow['action'] = $later['action'] = $none['action'] = 'checkin';
        return ['question' => get_string('choice_checkin_q', 'local_lmslabs_coach'), 'kind' => 'single', 'stage' => 'wrapup',
            'choices' => [$tomorrow, $later, $none]];
    }

    /**
     * 6:30 pm in the learner's time zone, some days from now.
     *
     * @param int $days
     * @param int $userid
     * @param int $now
     * @return int
     */
    public static function checkin_time(int $days, int $userid, int $now): int {
        $tz = new \DateTimeZone(\core_date::get_user_timezone(\core_user::get_user($userid)));
        $date = (new \DateTimeImmutable('@' . $now))->setTimezone($tz)->modify("+{$days} day")->setTime(18, 30);
        return $date->getTimestamp();
    }

    /**
     * Remember an offered set in the session, so a tap can be checked against it.
     *
     * @param int $courseid
     * @param array $set
     * @param string $setid Fixed id for the coach's own sets; empty makes one.
     * @return string The set id.
     */
    public static function remember(int $courseid, array $set, string $setid = ''): string {
        global $SESSION;
        $key = 'local_lmslabs_coach_sets_' . $courseid;
        $sets = $SESSION->$key ?? [];
        $setid = $setid !== '' ? $setid : 's' . random_string(10);
        unset($sets[$setid]);
        $sets[$setid] = $set;
        $SESSION->$key = array_slice($sets, -self::KEEP, null, true);
        return $setid;
    }

    /**
     * Turn a tap into what the learner says: the offered text of the picked choices, never text from the browser.
     *
     * @param int $courseid
     * @param string $setid
     * @param string[] $choiceids
     * @return array|null [set, picked choices, message], or null when the tap does not match an offered, open choice.
     */
    public static function resolve(int $courseid, string $setid, array $choiceids): ?array {
        global $SESSION;
        $set = ($SESSION->{'local_lmslabs_coach_sets_' . $courseid} ?? [])[$setid] ?? null;
        if (!$set || !$choiceids) {
            return null;
        }
        $picked = [];
        foreach ($set['choices'] as $choice) {
            if (in_array($choice['id'], $choiceids, true) && !$choice['locked']) {
                $picked[] = $choice;
            }
        }
        if (count($picked) !== count(array_unique($choiceids)) || ($set['kind'] !== 'multi' && count($picked) !== 1)) {
            return null;
        }
        $message = count($picked) === 1 ? $picked[0]['reply'] : get_string(
            'choice_multi_reply',
            'local_lmslabs_coach',
            implode(', ', array_map(fn($c) => $c['reply'], $picked))
        );
        return [$set, $picked, $message];
    }

    /**
     * Template context for a set.
     *
     * @param array $set
     * @param string $setid
     * @return array
     */
    public static function export(array $set, string $setid): array {
        $choices = [];
        $n = 0;
        foreach ($set['choices'] as $c) {
            $n++;
            $parts = array_filter([$c['label'], $c['locked'] ? $c['reason'] : $c['hint'], $c['badge'],
                $c['recommended'] ? get_string('choice_suggested', 'local_lmslabs_coach') : '']);
            $choices[] = $c + [
                'iconhtml' => icons::icon($c['icon'], 20),
                'checkhtml' => icons::icon('check', 12),
                'gohtml' => icons::icon('arrow', 16),
                'number' => $n,
                'arialabel' => implode(', ', $parts),
                'islink' => $c['action'] === 'link',
                'showhint' => $c['locked'] ? $c['reason'] : $c['hint'],
            ];
        }
        return [
            'setid' => $setid,
            'question' => $set['question'],
            'kind' => $set['kind'],
            'ismulti' => $set['kind'] === 'multi',
            'stage' => $set['stage'],
            'choices' => $choices,
            'columns' => $set['kind'] === 'scale' ? 4 : ($set['kind'] === 'tiles' ? 3 : (count($choices) === 4
                && !array_filter($choices, fn($c) => mb_strlen($c['label']) > 18) ? 2 : 1)),
        ];
    }

    /**
     * Render a set as HTML.
     *
     * @param array $set
     * @param string $setid
     * @return string
     */
    public static function render(array $set, string $setid): string {
        global $OUTPUT;
        return $OUTPUT->render_from_template('local_lmslabs_coach/choice_set', self::export($set, $setid));
    }

    /**
     * One of the coach's own choices, from language strings.
     *
     * @param string $id
     * @param string $icon
     * @param string $label String key.
     * @param string $hint String key, or empty.
     * @param string $reply String key, or empty for the label.
     * @return array
     */
    protected static function builtin(string $id, string $icon, string $label, string $hint, string $reply): array {
        $text = get_string($label, 'local_lmslabs_coach');
        return ['id' => $id, 'label' => $text, 'hint' => $hint ? get_string($hint, 'local_lmslabs_coach') : '',
            'icon' => $icon, 'badge' => '', 'reply' => $reply ? get_string($reply, 'local_lmslabs_coach') : $text,
            'recommended' => false, 'locked' => false, 'reason' => '', 'rung' => 0, 'url' => '', 'action' => 'send'];
    }

    /**
     * Plain, single-line text with a length cap.
     *
     * @param mixed $value
     * @param string $cap Key of {@see CAPS}.
     * @return string
     */
    public static function text($value, string $cap): string {
        $value = is_scalar($value) ? (string) $value : '';
        $value = strip_tags(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $value = trim(preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $value) ?? '');
        if (\core_text::strlen($value) > self::CAPS[$cap]) {
            $value = rtrim(\core_text::substr($value, 0, self::CAPS[$cap] - 1)) . '…';
        }
        return $value;
    }

    /**
     * A safe id: lower case letters, digits, dash and underscore.
     *
     * @param string $id
     * @param string $default
     * @return string
     */
    protected static function slug(string $id, string $default): string {
        $id = substr(preg_replace('/[^a-z0-9_-]/', '', strtolower($id)) ?? '', 0, 32);
        return $id !== '' ? $id : $default;
    }

    /**
     * The icon for a name from {@see ICONS}; anything else gets the arrow.
     *
     * @param string $name
     * @return string
     */
    protected static function icon(string $name): string {
        return self::ICONS[strtolower($name)] ?? 'arrow';
    }
}
