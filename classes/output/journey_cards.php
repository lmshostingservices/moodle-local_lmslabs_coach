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
use local_lmslabs_coach\local\outcomes;
use local_lmslabs_coach\local\snapshot;

/**
 * The visual learner journey's cards: practice on answer cards, the wrap-up, and the two side doors (progress and
 * find a skill). Everything is rendered from Moodle's own data or from text cleaned in {@see choices}.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class journey_cards {
    /** @var string[] Outcome status => [icon, tone]. */
    const STATUS = [
        outcomes::MET => ['award', 'is-success'],
        outcomes::COVERED => ['circlecheck', 'is-success'],
        outcomes::AWAITING => ['hourglass', 'is-warning'],
        outcomes::NOTYET => ['undo', 'is-warning'],
        outcomes::INPROGRESS => ['halfcircle', 'is-accent'],
        outcomes::NOTSTARTED => ['circle', ''],
    ];

    /**
     * Practice questions as answer cards. The learner answers in the browser and sees right or not straight away;
     * it is practice, never graded, so the right answer may travel with the card.
     *
     * @param array $practice From {@see choices::practice()}.
     * @return string
     */
    public static function practice(array $practice): string {
        global $OUTPUT;
        $total = count($practice['questions']);
        $questions = [];
        foreach ($practice['questions'] as $i => $q) {
            $options = [];
            foreach ($q['options'] as $j => $text) {
                $options[] = ['index' => $j, 'letter' => chr(65 + $j), 'text' => $text, 'right' => $j === $q['answer']];
            }
            $questions[] = ['n' => $i + 1, 'question' => $q['question'], 'options' => $options, 'why' => $q['why'],
                'first' => $i === 0, 'counter' => get_string(
                    'practice_counter',
                    'local_lmslabs_coach',
                    ['n' => $i + 1, 'total' => $total]
                )];
        }
        return $OUTPUT->render_from_template('local_lmslabs_coach/practice_card', [
            'topic' => $practice['topic'],
            'total' => $total,
            'questions' => $questions,
            'icons' => ['dumbbell' => icons::icon('dumbbell', 16), 'check' => icons::icon('check', 16),
                'x' => icons::icon('x', 16), 'arrow' => icons::icon('arrow', 16)],
        ]);
    }

    /**
     * The wrap-up card.
     *
     * @param array $data From {@see \local_lmslabs_coach\local\journey::wrapup()}.
     * @return string
     */
    public static function wrapup(array $data): string {
        global $OUTPUT;
        $next = $data['next'];
        return $OUTPUT->render_from_template('local_lmslabs_coach/wrapup_card', [
            'minutes' => $data['minutes'],
            'donetoday' => $data['donetoday'],
            'percent' => $data['percent'],
            'milestone' => $data['milestone'],
            'hasnext' => (bool) $next,
            'next' => $next ? ['name' => $next['title'], 'url' => $next['url'], 'why' => $next['reason']] : null,
            'icons' => ['award' => icons::icon('award', 24), 'clock' => icons::icon('clock', 16),
                'check' => icons::icon('circlecheck', 16), 'trend' => icons::icon('trendup', 16),
                'arrow' => icons::icon('arrow', 16)],
        ]);
    }

    /**
     * The progress side door: the ring, outcomes as tiles, and what next.
     *
     * @param \stdClass $course
     * @param int $userid
     * @return string
     */
    public static function progress(\stdClass $course, int $userid): string {
        global $OUTPUT;
        $s = (new snapshot($course, $userid))->build();
        $percent = (int) $s['progress']['percent'];
        $circumference = 2 * M_PI * 34;
        $o = outcomes::for_user($course, $userid);
        $tiles = [];
        foreach (array_merge($o['outcomes'], $o['competencies']) as $item) {
            [$icon, $tone] = self::STATUS[$item['status']] ?? ['circle', ''];
            $next = $item['nextactivity'] ?? null;
            $tiles[] = [
                'name' => $item['name'] ?? $item['shortname'],
                'label' => $item['label'],
                'tone' => $tone,
                'iconhtml' => icons::icon($icon, 16),
                'done' => (int) ($item['done'] ?? 0),
                'total' => (int) ($item['total'] ?? 0),
                'width' => ($item['total'] ?? 0) ? (int) round(100 * $item['done'] / $item['total']) : 0,
                'nextname' => $next['name'] ?? '',
                'nexturl' => $next['url'] ?? '',
            ];
        }
        return $OUTPUT->render_from_template('local_lmslabs_coach/coach_view_progress', [
            'percent' => $percent,
            'donelabel' => get_string(
                'view_progress_done',
                'local_lmslabs_coach',
                ['done' => $s['progress']['done'], 'total' => $s['progress']['total']]
            ),
            'dasharray' => round($circumference, 2),
            'dashoffset' => round($circumference * (1 - $percent / 100), 2),
            'distance' => $s['distance']['label'],
            'tiles' => $tiles,
            'hastiles' => (bool) $tiles,
            'pageurl' => $o['pageurl'],
            'next' => ($n = $s['nextsteps'][0] ?? null) ? ['name' => $n['title'], 'url' => $n['url'], 'why' => $n['reason']] : null,
            'icons' => ['back' => icons::icon('undo', 16), 'arrow' => icons::icon('arrow', 16)],
        ]);
    }

    /**
     * The find-a-skill side door: a search, and courses that teach the skill.
     *
     * @param int $userid
     * @param string $query
     * @return string
     */
    public static function skills(int $userid, string $query): string {
        global $OUTPUT;
        $result = \local_lmslabs_coach\local\skills::search($userid, $query);
        $courses = array_map(fn($c) => [
            'fullname' => $c['fullname'],
            'url' => $c['url'],
            'percent' => $c['percent'],
            'enrolled' => $c['enrolled'],
            'action' => get_string('skills_action_' . $c['action'], 'local_lmslabs_coach'),
            'unlocks' => array_map(fn($u) => ['name' => $u['name']], array_slice($c['unlocks'] ?? $c['covers'] ?? [], 0, 3)),
            'reason' => $c['reason'] ?? '',
            'hasunlocks' => !empty($c['unlocks'] ?? $c['covers'] ?? []),
        ], $result['results'] ?: $result['suggestions']);
        $skills = array_map(fn($k) => ['name' => (string) $k], array_slice($result['skills'], 0, 8));
        return $OUTPUT->render_from_template('local_lmslabs_coach/coach_view_skills', [
            'query' => $result['query'],
            'courses' => array_values($courses),
            'hascourses' => (bool) $courses,
            'skills' => array_values($skills),
            'hasskills' => (bool) $skills,
            'searched' => $result['query'] !== '',
            'noresults' => $result['query'] !== '' && !$result['results'],
            'noresultstext' => get_string(
                $courses ? 'view_skills_none' : 'view_skills_nothing',
                'local_lmslabs_coach',
                $result['query']
            ),
            'suggested' => !$result['results'] && $courses,
            'icons' => ['back' => icons::icon('undo', 16), 'search' => icons::icon('search', 16),
                'course' => icons::icon('graduation', 20), 'arrow' => icons::icon('arrow', 16)],
        ]);
    }
}
