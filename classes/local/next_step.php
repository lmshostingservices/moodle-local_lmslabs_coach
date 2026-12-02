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
 * Ranks candidate next steps, in the order the coach design sets out, and says why.
 *
 * 1. Overdue, or due within 48 hours.
 * 2. Finish what you started: an unfinished quiz attempt or half-read activity.
 * 3. Wrong answers on a quiz that can still be re-attempted.
 * 4. A resubmission the trainer asked for.
 * 5. The next incomplete activity in course order.
 * 6. Revision on a weak topic before the final assessment.
 * Plugin providers slot in by their own priority (1 to 6).
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class next_step {
    /** @var int Due soon window in seconds. */
    const DUE_SOON = 48 * HOURSECS;

    /**
     * Build and rank candidates.
     *
     * @param array $input Keys: due (list), resume (array|null), quizzes (list), assessments (list),
     *                     nextactivity (array|null), weak (array|null), providers (list), activities (list of
     *                     activity statuses), now (int).
     * @return array Ranked list of steps: kind, priority, title, reason, url, minutes, cmid, due.
     */
    public static function rank(array $input): array {
        $now = $input['now'] ?? time();
        $steps = [];

        foreach ($input['due'] ?? [] as $item) {
            if (!empty($item['complete']) || ($item['kind'] ?? '') === 'starts') {
                continue;
            }
            if ($item['due'] < $now) {
                $steps[] = self::step(1, 'overdue', $item, get_string(
                    'reason_overdue',
                    'local_lmslabs_coach',
                    userdate($item['due'], get_string('strftimedaydatetime', 'langconfig'))
                ), 0);
            } else if ($item['due'] - $now <= self::DUE_SOON) {
                $steps[] = self::step(1, 'duesoon', $item, get_string(
                    'reason_duesoon',
                    'local_lmslabs_coach',
                    userdate($item['due'], get_string('strftimedaydatetime', 'langconfig'))
                ), 1);
            }
        }

        if (!empty($input['resume'])) {
            $resume = $input['resume'];
            $reason = !empty($resume['attemptid'])
                ? get_string('reason_resume_attempt', 'local_lmslabs_coach', (object) [
                    'question' => $resume['question'] ?? 1, 'name' => $resume['name']])
                : get_string('reason_resume_activity', 'local_lmslabs_coach', $resume['name']);
            $steps[] = self::step(2, 'resume', $resume, $reason, 0);
        }

        foreach ($input['quizzes'] ?? [] as $quiz) {
            if (
                !empty($quiz['wrong']) && ($quiz['attemptsleft'] === null || $quiz['attemptsleft'] > 0)
                    && empty($quiz['passed']) && empty($quiz['attemptopen'])
            ) {
                $steps[] = self::step(3, 'fixmistakes', $quiz, get_string(
                    'reason_fixmistakes',
                    'local_lmslabs_coach',
                    (object) ['wrong' => $quiz['wrong'], 'name' => $quiz['name']]
                ), 0);
            }
        }

        foreach ($input['assessments'] ?? [] as $assess) {
            if (($assess['status'] ?? '') === 'reopened') {
                $steps[] = self::step(4, 'resubmit', $assess, get_string(
                    'reason_resubmit',
                    'local_lmslabs_coach',
                    $assess['name']
                ), 0);
            }
        }

        foreach ($input['activities'] ?? [] as $act) {
            if (in_array($act['state'], ['complete', 'locked', 'waiting'], true)) {
                continue;
            }
            $item = ['name' => $act['name'], 'url' => $act['url'], 'cmid' => $act['cmid'], 'due' => $act['due'],
                'minutes' => 0];
            if ($act['state'] === 'actionneeded' || ($act['action'] === 'resubmit' && $act['modname'] !== 'assign')) {
                $steps[] = self::step(4, 'resubmit', $item, get_string(
                    'reason_action_' . $act['action'],
                    'local_lmslabs_coach',
                    $act['name']
                ), 0);
            } else if ($act['state'] === 'outofattempts') {
                $steps[] = self::step(4, 'talktotrainer', $item, get_string(
                    'reason_outofattempts',
                    'local_lmslabs_coach',
                    $act['name']
                ), 1);
            } else if ($act['action'] === 'finish' && $act['modname'] !== 'quiz') {
                $steps[] = self::step(2, 'resume', $item, get_string('reason_finish', 'local_lmslabs_coach', $act['name']), 1);
            } else if ($act['action'] === 'submit' && $act['started']) {
                $steps[] = self::step(2, 'submitdraft', $item, get_string(
                    'reason_submitdraft',
                    'local_lmslabs_coach',
                    $act['name']
                ), 0);
            } else if ($act['state'] === 'failed' && $act['modname'] !== 'quiz') {
                $steps[] = self::step(3, 'retry', $item, get_string('reason_retry', 'local_lmslabs_coach', $act['name']), 0);
            }
            if ($act['starts'] && $act['starts'] > $now && $act['starts'] - $now <= self::DUE_SOON) {
                $steps[] = self::step(1, 'session', ['due' => $act['starts']] + $item, get_string(
                    'reason_session',
                    'local_lmslabs_coach',
                    userdate($act['starts'], get_string('strftimedaydatetime', 'langconfig'))
                ), 2);
            }
        }

        if (!empty($input['nextactivity'])) {
            $steps[] = self::step(5, 'next', $input['nextactivity'], get_string(
                'reason_next',
                'local_lmslabs_coach',
                $input['nextactivity']['name']
            ), 0);
        }

        if (!empty($input['weak'])) {
            $steps[] = self::step(6, 'revise', ['name' => $input['weak']['topic']] + $input['weak'], get_string(
                'reason_revise',
                'local_lmslabs_coach',
                (object) ['topic' => $input['weak']['topic'], 'name' => $input['weak']['name']]
            ), 0);
        }

        foreach ($input['providers'] ?? [] as $p) {
            $priority = max(1, min(6, (int) ($p['priority'] ?? 5)));
            $steps[] = self::step($priority, 'provider', $p, $p['reason'] ?? $p['name'], 2);
        }

        // De-duplicate by cmid, keeping the highest priority reason.
        usort($steps, [self::class, 'compare']);
        $seen = [];
        $result = [];
        foreach ($steps as $step) {
            $key = $step['cmid'] ? 'cm' . $step['cmid'] : $step['kind'] . $step['title'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            unset($step['tiebreak']);
            $result[] = $step;
        }
        return $result;
    }

    /**
     * Compare two steps: priority, then due date, then tiebreak.
     *
     * @param array $a
     * @param array $b
     * @return int
     */
    protected static function compare(array $a, array $b): int {
        return [$a['priority'], $a['due'] ?: PHP_INT_MAX, $a['tiebreak']]
            <=> [$b['priority'], $b['due'] ?: PHP_INT_MAX, $b['tiebreak']];
    }

    /**
     * Shape a step.
     *
     * @param int $priority
     * @param string $kind
     * @param array $item
     * @param string $reason
     * @param int $tiebreak
     * @return array
     */
    protected static function step(int $priority, string $kind, array $item, string $reason, int $tiebreak): array {
        return [
            'priority' => $priority,
            'kind' => $kind,
            'title' => $item['name'] ?? '',
            'reason' => $reason,
            'url' => $item['url'] ?? '',
            'minutes' => (int) ($item['minutes'] ?? 0),
            'cmid' => (int) ($item['cmid'] ?? 0),
            'due' => (int) ($item['due'] ?? 0),
            'tiebreak' => $tiebreak,
        ];
    }
}
