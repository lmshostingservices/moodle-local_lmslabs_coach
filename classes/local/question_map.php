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
 * Links quiz questions to the course content that teaches them.
 *
 * Sources, in order: trainer-approved map entries, then question tags that match a section or activity name.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class question_map {
    /**
     * Resources for each wrong or partial question in an attempt, keyed by slot.
     *
     * @param int $attemptid
     * @param bool $wrongonly
     * @return array slot => list of resources (label, url, cmid, minutes, source)
     */
    public static function for_attempt(int $attemptid, bool $wrongonly = true): array {
        $attemptobj = compat::quiz_attempt($attemptid);
        $courseid = (int) $attemptobj->get_courseid();
        $result = [];
        foreach ($attemptobj->get_slots() as $slot) {
            $qa = $attemptobj->get_question_attempt($slot);
            if ($wrongonly && !in_array($qa->get_state()->get_feedback_class(), ['incorrect', 'partiallycorrect'], true)) {
                continue;
            }
            $resources = self::for_question($courseid, (int) $qa->get_question_id());
            if ($resources) {
                $result[$slot] = $resources;
            }
        }
        return $result;
    }

    /**
     * Resources for one question.
     *
     * @param int $courseid
     * @param int $questionid
     * @return array
     */
    public static function for_question(int $courseid, int $questionid): array {
        global $DB;
        $course = get_course($courseid);
        $modinfo = get_fast_modinfo($course);
        $resources = [];
        $records = $DB->get_records(
            'local_lmslabs_coach_qmap',
            ['courseid' => $courseid, 'questionid' => $questionid, 'approved' => 1]
        );
        foreach ($records as $map) {
            $resource = self::resolve($course, $modinfo, $map);
            if ($resource) {
                $resource['source'] = 'map';
                $resources[] = $resource;
            }
        }
        if ($resources) {
            return $resources;
        }
        // Fallback: question tags that name a section or an activity.
        $tags = \core_tag_tag::get_item_tags_array('core_question', 'question', $questionid);
        if (!$tags) {
            return [];
        }
        $needles = array_map(fn($t) => \core_text::strtolower(trim($t)), $tags);
        foreach ($modinfo->get_section_info_all() as $section) {
            // Only what this person can see: no names or links of hidden or restricted sections and activities.
            if (!$section->uservisible || !$section->visible) {
                continue;
            }
            $name = \core_text::strtolower(get_section_name($course, $section));
            foreach ($needles as $needle) {
                if ($needle !== '' && strpos($name, $needle) !== false) {
                    $resources[] = [
                        'label' => get_section_name($course, $section),
                        'url' => (new \moodle_url(
                            '/course/view.php',
                            ['id' => $courseid],
                            'section-' . $section->section
                        ))->out(false),
                        'cmid' => 0, 'minutes' => 0, 'source' => 'tag',
                    ];
                    break;
                }
            }
        }
        foreach ($modinfo->get_cms() as $cm) {
            if (!$cm->uservisible) {
                continue;
            }
            $name = \core_text::strtolower($cm->name);
            foreach ($needles as $needle) {
                if ($needle !== '' && strpos($name, $needle) !== false && $cm->modname !== 'quiz') {
                    $resources[] = [
                        'label' => $cm->get_formatted_name(),
                        'url' => $cm->url ? $cm->url->out(false) : '',
                        'cmid' => (int) $cm->id,
                        'minutes' => activity::estimate_minutes($cm),
                        'source' => 'tag',
                    ];
                    break;
                }
            }
        }
        return array_slice($resources, 0, 3);
    }

    /**
     * Save a map entry.
     *
     * @param int $courseid
     * @param int $questionid
     * @param int $targetcmid
     * @param int $targetsection
     * @param string $label
     * @param string $url
     * @param int $minutes
     * @return int
     */
    public static function add(
        int $courseid,
        int $questionid,
        int $targetcmid,
        int $targetsection = 0,
        string $label = '',
        string $url = '',
        int $minutes = 0
    ): int {
        global $DB, $USER;
        return (int) $DB->insert_record('local_lmslabs_coach_qmap', (object) [
            'courseid' => $courseid, 'questionid' => $questionid, 'targetcmid' => $targetcmid,
            'targetsection' => $targetsection, 'label' => $label, 'url' => $url, 'minutes' => $minutes,
            'approved' => 1, 'usermodified' => $USER->id ?? 0, 'timemodified' => time(),
        ]);
    }

    /**
     * Turn a map record into a resource the learner can open.
     *
     * @param \stdClass $course
     * @param \course_modinfo $modinfo
     * @param \stdClass $map
     * @return array|null
     */
    protected static function resolve(\stdClass $course, \course_modinfo $modinfo, \stdClass $map): ?array {
        if ($map->targetcmid) {
            $cms = $modinfo->get_cms();
            if (!isset($cms[$map->targetcmid]) || !$cms[$map->targetcmid]->uservisible) {
                return null;
            }
            $cm = $cms[$map->targetcmid];
            return [
                'label' => $map->label ?: $cm->get_formatted_name(),
                'url' => $map->url ?: ($cm->url ? $cm->url->out(false) : ''),
                'cmid' => (int) $cm->id,
                'minutes' => (int) ($map->minutes ?: activity::estimate_minutes($cm)),
            ];
        }
        if ($map->targetsection) {
            $section = $modinfo->get_section_info($map->targetsection);
            if (!$section || !$section->uservisible) {
                return null;
            }
            return [
                'label' => $map->label ?: get_section_name($course, $section),
                'url' => $map->url ?: (new \moodle_url(
                    '/course/view.php',
                    ['id' => $course->id],
                    'section-' . $section->section
                ))->out(false),
                'cmid' => 0,
                'minutes' => (int) $map->minutes,
            ];
        }
        return $map->url ? ['label' => $map->label, 'url' => $map->url, 'cmid' => 0, 'minutes' => (int) $map->minutes]
            : null;
    }
}
