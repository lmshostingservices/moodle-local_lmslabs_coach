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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/completionlib.php');

/**
 * Skill search: which courses unlock a skill, and which courses to suggest from a learner's gaps.
 *
 * A "skill" is matched against what the site already describes: learning outcomes (site-wide and course),
 * competencies, course tags, course names and summaries. Only courses the learner may see in the course catalogue
 * are returned, the same as Moodle's own course search.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class skills {
    /** @var int Results returned. */
    const LIMIT = 10;
    /** @var int Candidate courses scored before ranking. */
    const CANDIDATES = 200;
    /** @var int Words used from a query. */
    const MAXTERMS = 6;

    /** @var string[] Words that never decide a match. */
    const STOPWORDS = ['a', 'an', 'and', 'or', 'not', 'the', 'to', 'of', 'in', 'on', 'for', 'with', 'how', 'i', 'my', 'me', 'need',
        'want', 'learn', 'learning', 'skill', 'skills', 'course', 'courses', 'about', 'get', 'be', 'do', 'can', 'is', 'what'];

    /**
     * Words to match, lower case, without stop words.
     *
     * @param string $query
     * @return string[]
     */
    public static function terms(string $query): array {
        $query = \core_text::strtolower(trim($query));
        $words = preg_split('/[^\p{L}\p{N}]+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_filter($words, fn($w) => \core_text::strlen($w) >= 2 && !in_array($w, self::STOPWORDS, true));
        return array_slice(array_values(array_unique($words)), 0, self::MAXTERMS);
    }

    /**
     * Score text against the query: whole phrase beats every word beats some words.
     *
     * @param string $text
     * @param string[] $terms
     * @param string $phrase
     * @return float 0 to 1
     */
    public static function score_text(string $text, array $terms, string $phrase): float {
        if (!$terms || $text === '') {
            return 0.0;
        }
        $text = \core_text::strtolower($text);
        $wordstart = fn(string $needle): bool =>
            (bool) preg_match('/(?<![\p{L}\p{N}])' . preg_quote($needle, '/') . '/u', $text);
        if ($phrase !== '' && \core_text::strlen($phrase) >= 3 && $wordstart($phrase)) {
            return 1.0;
        }
        $hits = 0;
        foreach ($terms as $term) {
            // Word start match, so "fork" finds "forklift" but "lift" does not match "forklift".
            if ($wordstart($term)) {
                $hits++;
            }
        }
        return $hits === count($terms) ? 0.8 : 0.6 * $hits / count($terms);
    }

    /**
     * Courses that unlock a skill, best first, with what each one covers and the learner's status in it.
     *
     * @param int $userid
     * @param string $query
     * @param int $limit
     * @return array query, terms, results, suggestions (when the query found nothing), skills (to pick from)
     */
    public static function search(int $userid, string $query, int $limit = self::LIMIT): array {
        $query = \core_text::substr(trim($query), 0, 120);
        $terms = self::terms($query);
        $phrase = \core_text::strtolower(trim(preg_replace('/\s+/u', ' ', $query)));
        $result = ['query' => $query, 'terms' => $terms, 'results' => [], 'suggestions' => [], 'skills' => []];
        if (!$terms) {
            $result['suggestions'] = self::suggest($userid, $limit)['suggestions'];
            $result['skills'] = self::catalogue_skills($userid);
            return $result;
        }
        $candidates = self::candidates($terms);
        $scored = [];
        foreach ($candidates as $courseid => $facts) {
            $course = self::visible_course((int) $courseid, $userid);
            if (!$course) {
                continue;
            }
            $unlocks = [];
            $best = 0.0;
            foreach ($facts['skills'] as $skill) {
                $s = max(
                    self::score_text($skill['name'], $terms, $phrase),
                    0.7 * self::score_text($skill['description'], $terms, $phrase)
                );
                if ($s > 0) {
                    $unlocks[] = ['kind' => $skill['kind'], 'name' => $skill['name'], 'score' => round($s, 2)];
                    $best = max($best, $s);
                }
            }
            $context = \context_course::instance($course->id);
            $name = format_string($course->fullname, true, ['context' => $context]);
            $tags = self::course_tags((int) $course->id);
            $coursescore = max(
                0.9 * self::score_text($name, $terms, $phrase),
                0.8 * self::score_text(implode(' ', $tags), $terms, $phrase),
                0.5 * self::score_text(compat::text($course->summary ?? '', 2000), $terms, $phrase)
            );
            // Outcomes and competencies are the strongest evidence a course builds the skill.
            $score = max($best, $coursescore) + 0.1 * min(3, count($unlocks));
            if ($score <= 0.15) {
                continue;
            }
            usort($unlocks, fn($a, $b) => $b['score'] <=> $a['score']);
            $scored[] = self::course_row($course, $userid) + [
                'score' => round($score, 2),
                'unlocks' => array_slice($unlocks, 0, 5),
                'tags' => array_slice($tags, 0, 6),
            ];
        }
        usort($scored, fn($a, $b) => [$a['status'] === 'complete' ? 1 : 0, -$a['score'], $a['fullname']]
            <=> [$b['status'] === 'complete' ? 1 : 0, -$b['score'], $b['fullname']]);
        $result['results'] = array_slice($scored, 0, $limit);
        if (!$result['results']) {
            $result['suggestions'] = self::suggest($userid, $limit)['suggestions'];
            $result['skills'] = self::catalogue_skills($userid);
        }
        return $result;
    }

    /**
     * Suggested courses from the learner's gaps: competencies in their learning plans or rated "not yet", and
     * learning outcomes they have not met in their own courses.
     *
     * @param int $userid
     * @param int $limit
     * @return array gaps, suggestions
     */
    public static function suggest(int $userid, int $limit = self::LIMIT): array {
        global $DB;
        $gaps = [];
        $support = outcomes::support();

        // Competency gaps: in a learning plan or rated, and not yet proficient.
        if ($support['competencies']) {
            $rows = $DB->get_records_sql(
                "SELECT c.id, c.shortname
                   FROM {competency} c
                   JOIN {competency_usercomp} uc ON uc.competencyid = c.id
                  WHERE uc.userid = :userid AND (uc.proficiency IS NULL OR uc.proficiency = 0)",
                ['userid' => $userid],
                0,
                50
            );
            foreach ($rows as $row) {
                $gaps['c' . $row->id] = ['kind' => 'competency', 'id' => (int) $row->id,
                    'name' => format_string($row->shortname), 'from' => get_string('skills_gap_plan', 'local_lmslabs_coach')];
            }
            $planrows = $DB->get_records_sql(
                "SELECT DISTINCT c.id, c.shortname
                   FROM {competency_plan} p
                   JOIN {competency_templatecomp} tc ON tc.templateid = p.templateid
                   JOIN {competency} c ON c.id = tc.competencyid
              LEFT JOIN {competency_usercomp} uc ON uc.competencyid = c.id AND uc.userid = p.userid
                  WHERE p.userid = :userid AND p.status = 1 AND (uc.id IS NULL OR uc.proficiency IS NULL OR uc.proficiency = 0)
                  UNION
                 SELECT DISTINCT c.id, c.shortname
                   FROM {competency_plan} p
                   JOIN {competency_plancomp} pc ON pc.planid = p.id
                   JOIN {competency} c ON c.id = pc.competencyid
              LEFT JOIN {competency_usercomp} uc ON uc.competencyid = c.id AND uc.userid = p.userid
                  WHERE p.userid = :userid2 AND p.status = 1 AND (uc.id IS NULL OR uc.proficiency IS NULL OR uc.proficiency = 0)",
                ['userid' => $userid, 'userid2' => $userid],
                0,
                50
            );
            foreach ($planrows as $row) {
                $gaps['c' . $row->id] = ['kind' => 'competency', 'id' => (int) $row->id,
                    'name' => format_string($row->shortname), 'from' => get_string('skills_gap_plan', 'local_lmslabs_coach')];
            }
        }

        // Outcome gaps: site-wide outcomes rated below the bar, or not started, in the learner's own coached courses.
        if ($support['enabled']) {
            $courses = enrol_get_users_courses($userid, true, 'id, fullname, visible', 'visible DESC, sortorder ASC');
            $checked = 0;
            foreach ($courses as $c) {
                if ($checked >= 10 || !nudges::course_enabled((int) $c->id)) {
                    continue;
                }
                $checked++;
                try {
                    $data = outcomes::for_user(get_course($c->id), $userid);
                } catch (\Throwable $e) {
                    continue;
                }
                foreach ($data['outcomes'] as $o) {
                    if ($o['scope'] === 'site' && in_array($o['status'], [outcomes::NOTYET, outcomes::NOTSTARTED], true)) {
                        $gaps['o' . $o['id']] = ['kind' => 'outcome', 'id' => $o['id'], 'name' => $o['name'],
                            'from' => $data['course']['fullname']];
                    }
                }
            }
        }

        // Courses that cover a gap, which the learner has not finished.
        $bycourse = [];
        $competencyids = array_column(array_filter($gaps, fn($g) => $g['kind'] === 'competency'), 'id');
        if ($competencyids) {
            [$in, $params] = $DB->get_in_or_equal($competencyids, SQL_PARAMS_NAMED);
            $rows = $DB->get_records_select('competency_coursecomp', "competencyid $in", $params, '', 'id, courseid, competencyid');
            foreach ($rows as $r) {
                $bycourse[(int) $r->courseid][] = $gaps['c' . $r->competencyid];
            }
        }
        $outcomeids = array_column(array_filter($gaps, fn($g) => $g['kind'] === 'outcome'), 'id');
        if ($outcomeids) {
            [$in, $params] = $DB->get_in_or_equal($outcomeids, SQL_PARAMS_NAMED);
            $rows = $DB->get_records_select('grade_outcomes_courses', "outcomeid $in", $params, '', 'id, courseid, outcomeid');
            foreach ($rows as $r) {
                $bycourse[(int) $r->courseid][] = $gaps['o' . $r->outcomeid];
            }
        }
        $suggestions = [];
        foreach ($bycourse as $courseid => $covers) {
            $course = self::visible_course($courseid, $userid);
            if (!$course) {
                continue;
            }
            $row = self::course_row($course, $userid);
            // A course they are already doing is where to close the gap, but a new course is what "suggested" means.
            if ($row['status'] === 'complete') {
                continue;
            }
            $covers = array_values(array_unique($covers, SORT_REGULAR));
            $suggestions[] = $row + [
                'covers' => array_slice($covers, 0, 5),
                'reason' => get_string('skills_reason', 'local_lmslabs_coach', (object) [
                    'count' => count($covers), 'first' => $covers[0]['name']]),
            ];
        }
        usort($suggestions, fn($a, $b) => [$a['enrolled'] ? 1 : 0, -count($a['covers']), $a['fullname']]
            <=> [$b['enrolled'] ? 1 : 0, -count($b['covers']), $b['fullname']]);
        return ['gaps' => array_values($gaps), 'suggestions' => array_slice($suggestions, 0, $limit)];
    }

    /**
     * Skill names the catalogue offers (outcome and competency names in courses the learner can see), to pick from.
     *
     * @param int $userid
     * @param int $max
     * @return string[]
     */
    public static function catalogue_skills(int $userid, int $max = 12): array {
        global $DB;
        $support = outcomes::support();
        $counts = [];
        if ($support['enabled']) {
            $rows = $DB->get_records_sql(
                "SELECT goc.id, goc.courseid, go.fullname AS name
                   FROM {grade_outcomes_courses} goc
                   JOIN {grade_outcomes} go ON go.id = goc.outcomeid",
                [],
                0,
                2000
            );
            foreach ($rows as $r) {
                $counts[(int) $r->courseid][] = format_string($r->name);
            }
        }
        if ($support['competencies']) {
            $rows = $DB->get_records_sql(
                "SELECT cc.id, cc.courseid, c.shortname AS name
                   FROM {competency_coursecomp} cc
                   JOIN {competency} c ON c.id = cc.competencyid",
                [],
                0,
                2000
            );
            foreach ($rows as $r) {
                $counts[(int) $r->courseid][] = format_string($r->name);
            }
        }
        $names = [];
        foreach ($counts as $courseid => $list) {
            if (!self::visible_course($courseid, $userid)) {
                continue;
            }
            foreach (array_unique($list) as $name) {
                $names[$name] = ($names[$name] ?? 0) + 1;
            }
        }
        arsort($names);
        return array_slice(array_keys($names), 0, $max);
    }

    /**
     * Courses whose outcomes, competencies, tags, name or summary contain any term.
     *
     * @param string[] $terms
     * @return array courseid => ['skills' => [kind, name, description]]
     */
    protected static function candidates(array $terms): array {
        global $DB;
        $support = outcomes::support();
        $result = [];
        $like = function (array $fields) use ($DB, $terms): array {
            $where = [];
            $params = [];
            $i = 0;
            foreach ($terms as $term) {
                foreach ($fields as $field) {
                    $name = 'lk' . $i++;
                    $where[] = $DB->sql_like($field, ':' . $name, false, false);
                    $params[$name] = '%' . $DB->sql_like_escape($term) . '%';
                }
            }
            return ['(' . implode(' OR ', $where) . ')', $params];
        };

        if ($support['enabled']) {
            [$where, $params] = $like(['go.fullname', 'go.shortname', 'go.description']);
            $rows = $DB->get_records_sql(
                "SELECT goc.id, goc.courseid, go.fullname AS name, go.description
                   FROM {grade_outcomes} go
                   JOIN {grade_outcomes_courses} goc ON goc.outcomeid = go.id
                  WHERE $where",
                $params,
                0,
                self::CANDIDATES * 4
            );
            foreach ($rows as $r) {
                $result[(int) $r->courseid]['skills'][] = ['kind' => 'outcome', 'name' => format_string($r->name),
                    'description' => compat::text($r->description ?? '', 600)];
            }
        }
        if ($support['competencies']) {
            [$where, $params] = $like(['c.shortname', 'c.idnumber', 'c.description']);
            $rows = $DB->get_records_sql(
                "SELECT cc.id, cc.courseid, c.shortname AS name, c.description
                   FROM {competency} c
                   JOIN {competency_coursecomp} cc ON cc.competencyid = c.id
                  WHERE $where",
                $params,
                0,
                self::CANDIDATES * 4
            );
            foreach ($rows as $r) {
                $result[(int) $r->courseid]['skills'][] = ['kind' => 'competency', 'name' => format_string($r->name),
                    'description' => compat::text($r->description ?? '', 600)];
            }
        }
        [$where, $params] = $like(['c.fullname', 'c.shortname', 'c.summary']);
        $rows = $DB->get_records_sql(
            "SELECT c.id FROM {course} c WHERE c.id <> :site AND $where",
            $params + ['site' => SITEID],
            0,
            self::CANDIDATES
        );
        foreach ($rows as $r) {
            $result[(int) $r->id] = $result[(int) $r->id] ?? ['skills' => []];
        }
        [$where, $params] = $like(['t.rawname']);
        $rows = $DB->get_records_sql(
            "SELECT ti.id, ti.itemid
               FROM {tag_instance} ti
               JOIN {tag} t ON t.id = ti.tagid
              WHERE ti.itemtype = 'course' AND ti.component = 'core' AND $where",
            $params,
            0,
            self::CANDIDATES
        );
        foreach ($rows as $r) {
            $result[(int) $r->itemid] = $result[(int) $r->itemid] ?? ['skills' => []];
        }
        foreach ($result as $id => $facts) {
            $result[$id]['skills'] = $facts['skills'] ?? [];
        }
        unset($result[SITEID]);
        return array_slice($result, 0, self::CANDIDATES, true);
    }

    /**
     * The course, if the learner may see it in the catalogue (or is enrolled), else null.
     *
     * @param int $courseid
     * @param int $userid
     * @return \stdClass|null
     */
    protected static function visible_course(int $courseid, int $userid): ?\stdClass {
        global $DB;
        if ($courseid == SITEID) {
            return null;
        }
        $course = $DB->get_record('course', ['id' => $courseid]);
        if (!$course) {
            return null;
        }
        $context = \context_course::instance($course->id, IGNORE_MISSING);
        if (!$context) {
            return null;
        }
        if (is_enrolled($context, $userid, '', true)) {
            return $course->visible || has_capability('moodle/course:viewhiddencourses', $context, $userid) ? $course : null;
        }
        $user = \core_user::get_user($userid);
        if (!$user) {
            return null;
        }
        return \core_course_category::can_view_course_info($course, $user) ? $course : null;
    }

    /**
     * Course tag names.
     *
     * @param int $courseid
     * @return string[]
     */
    protected static function course_tags(int $courseid): array {
        if (!class_exists('\core_tag_tag')) {
            return [];
        }
        return array_values(array_map(
            fn($t) => $t->get_display_name(false),
            \core_tag_tag::get_item_tags('core', 'course', $courseid)
        ));
    }

    /**
     * A course as a result row, with the learner's status and the way in.
     *
     * @param \stdClass $course
     * @param int $userid
     * @return array
     */
    protected static function course_row(\stdClass $course, int $userid): array {
        global $DB;
        $context = \context_course::instance($course->id);
        $enrolled = is_enrolled($context, $userid, '', true);
        $status = 'available';
        $percent = null;
        if ($enrolled) {
            $completion = new \completion_info($course);
            if ($completion->is_enabled() && $completion->is_course_complete($userid)) {
                $status = 'complete';
                $percent = 100;
            } else {
                $status = 'enrolled';
                $p = \core_completion\progress::get_course_progress_percentage($course, $userid);
                $percent = $p === null ? null : (int) round($p);
            }
        }
        $selfenrol = false;
        if (!$enrolled) {
            $selfenrol = $DB->record_exists_select(
                'enrol',
                "courseid = :courseid AND enrol = 'self' AND status = 0
                 AND (enrolstartdate = 0 OR enrolstartdate <= :now1) AND (enrolenddate = 0 OR enrolenddate > :now2)",
                ['courseid' => $course->id, 'now1' => time(), 'now2' => time()]
            ) && enrol_is_enabled('self');
        }
        $url = $enrolled
            ? new \moodle_url('/course/view.php', ['id' => $course->id])
            : new \moodle_url('/enrol/index.php', ['id' => $course->id]);
        return [
            'id' => (int) $course->id,
            'fullname' => format_string($course->fullname, true, ['context' => $context]),
            'summary' => compat::text(format_text(
                $course->summary ?? '',
                $course->summaryformat ?? FORMAT_HTML,
                ['context' => $context]
            ), 240),
            'url' => $url->out(false),
            'enrolled' => $enrolled,
            'status' => $status,
            'percent' => $percent,
            'selfenrol' => $selfenrol,
            'action' => $enrolled ? 'continue' : ($selfenrol ? 'enrol' : 'request'),
        ];
    }
}
