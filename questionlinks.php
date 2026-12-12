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

/**
 * Trainers link each quiz question to the course section or activity that teaches it. The coach uses these links
 * when a learner gets the question wrong ("Section 2.3 Hierarchy of controls, 4 min read"); question tags are only
 * the fallback.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_lmslabs_coach\local\question_map;
use local_lmslabs_coach\output\icons;
use local_lmslabs_coach\output\ui;

$cmid = required_param('cmid', PARAM_INT);
[$course, $cm] = get_course_and_cm_from_cmid($cmid, 'quiz');
require_login($course, false, $cm);
$context = context_course::instance($course->id);
require_capability('local/lmslabs_coach:managepolicy', $context);

$url = new moodle_url('/local/lmslabs_coach/questionlinks.php', ['cmid' => $cmid]);
$PAGE->set_url($url);
$PAGE->set_context(context_module::instance($cm->id));
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('qlinks_title', 'local_lmslabs_coach'));
$PAGE->set_heading(format_string($course->fullname));

// Everything a question can be linked to: visible sections and non-quiz activities.
$modinfo = get_fast_modinfo($course);
$targets = [];
$grouped = []; // Section name => [key => label]: one optgroup per section, the section itself first.
foreach ($modinfo->get_section_info_all() as $section) {
    if (!$section->visible) {
        continue;
    }
    $sectionname = get_section_name($course, $section);
    $targets['s' . $section->section] = $sectionname;
    $group = ['s' . $section->section => get_string('qlinks_wholesection', 'local_lmslabs_coach', $sectionname)];
    foreach ($modinfo->sections[$section->section] ?? [] as $id) {
        $target = $modinfo->get_cm($id);
        if ($target->visible && $target->modname !== 'quiz' && $target->has_view()) {
            $targets['c' . $target->id] = $target->get_formatted_name();
            $group['c' . $target->id] = html_entity_decode($target->get_formatted_name(), ENT_QUOTES, 'UTF-8');
        }
    }
    $grouped[html_entity_decode($sectionname, ENT_QUOTES, 'UTF-8')] = $group;
}

// Fixed questions in the quiz, in slot order (random slots draw from a category and can't be linked one by one).
$questions = $DB->get_records_sql("SELECT qv.questionid, s.slot, q.name, q.questiontext, q.questiontextformat
        FROM {quiz_slots} s
        JOIN {question_references} qr ON qr.itemid = s.id AND qr.component = 'mod_quiz' AND qr.questionarea = 'slot'
        JOIN {question_versions} qv ON qv.questionbankentryid = qr.questionbankentryid
        JOIN {question} q ON q.id = qv.questionid
       WHERE s.quizid = :quizid
             AND qv.version = COALESCE(qr.version, (SELECT MAX(v2.version) FROM {question_versions} v2
                                                     WHERE v2.questionbankentryid = qr.questionbankentryid))
    ORDER BY s.slot", ['quizid' => $cm->instance]);

$current = [];
$detailed = [];
foreach ($DB->get_records('local_lmslabs_coach_qmap', ['courseid' => $course->id, 'approved' => 1]) as $map) {
    if ($map->label !== '' || $map->url !== '') {
        // Links made with a label or a deep URL (a book chapter) are kept as their own choice.
        $current[$map->questionid] = 'keep';
        $detailed[$map->questionid] = $map->label ?: $map->url;
    } else {
        $current[$map->questionid] = $map->targetcmid ? 'c' . $map->targetcmid : 's' . (int) $map->targetsection;
    }
}
if (data_submitted() && confirm_sesskey()) {
    $links = optional_param_array('link', [], PARAM_ALPHANUM);
    foreach ($questions as $question) {
        $choice = $links[$question->questionid] ?? '';
        if ($choice === 'keep' || $choice === ($current[$question->questionid] ?? '')) {
            continue; // Unchanged, including detailed links (a book chapter) the trainer left as they are.
        }
        $DB->delete_records('local_lmslabs_coach_qmap', ['courseid' => $course->id, 'questionid' => $question->questionid]);
        if ($choice !== '' && isset($targets[$choice])) {
            $iscm = $choice[0] === 'c';
            question_map::add(
                (int) $course->id,
                (int) $question->questionid,
                $iscm ? (int) substr($choice, 1) : 0,
                $iscm ? 0 : (int) substr($choice, 1)
            );
        }
    }
    redirect($url, get_string('qlinks_saved', 'local_lmslabs_coach'), null, \core\output\notification::NOTIFY_SUCCESS);
}

$difficulty = [];
foreach (\local_lmslabs_coach\local\cohort::question_difficulty($course, $cm->id, null)[0]['questions'] ?? [] as $q) {
    $difficulty[$q['questionid']] = $q;
}

\local_lmslabs_coach\output\panel::appearance();
echo $OUTPUT->header();
if (!\local_lmslabs_coach\licensing\licence::has('trainer')) {
    echo $OUTPUT->notification(get_string(
        'featurenotinplan',
        'local_lmslabs_coach',
        \local_lmslabs_coach\licensing\licence::feature_name('trainer')
    ), 'info');
    echo $OUTPUT->footer();
    exit;
}

$rows = [];
foreach ($questions as $question) {
    $options = ['' => get_string('qlinks_none', 'local_lmslabs_coach')];
    if (isset($detailed[$question->questionid])) {
        $options['keep'] = $detailed[$question->questionid];
    }
    $options += $grouped;
    $stats = $difficulty[$question->questionid] ?? null;
    $preview = shorten_text(html_to_text(format_text(
        $question->questiontext,
        $question->questiontextformat,
        ['context' => $context]
    ), 0, false), 140);
    $suggested = !isset($current[$question->questionid])
        ? (question_map::for_question((int) $course->id, (int) $question->questionid)[0]['label'] ?? '') : '';
    $rows[] = [
        'id' => (int) $question->questionid,
        'slot' => (int) $question->slot,
        'name' => format_string($question->name, true, ['context' => $context]),
        'preview' => $preview,
        'suggestion' => $suggested ? get_string('qlinks_fromtags', 'local_lmslabs_coach', $suggested) : '',
        'bookicon' => icons::icon('book', 12),
        'badgehtml' => $stats ? ui::badge(
            get_string('qlinks_wrong', 'local_lmslabs_coach', $stats['wrongpercent']),
            $stats['wrongpercent'] >= 40 ? 'warning' : 'secondary'
        ) : '',
        'selecthtml' => ui::select(
            'link[' . $question->questionid . ']',
            $options,
            $current[$question->questionid] ?? '',
            ['aria-label' => get_string('qlinks_selectlabel', 'local_lmslabs_coach', $question->slot)]
        ),
    ];
}
$root = \local_lmslabs_coach\output\panel::root_attributes();
echo $OUTPUT->render_from_template('local_lmslabs_coach/questionlinks', [
    'rootclass' => $root['class'],
    'rootstyle' => $root['style'] ?? '',
    'quizname' => $cm->get_formatted_name(),
    'hasquestions' => !empty($rows),
    'actionurl' => $url->out(false),
    'sesskey' => sesskey(),
    'backurl' => (new moodle_url('/local/lmslabs_coach/cohort.php', ['courseid' => $course->id]))->out(false),
    'questions' => $rows,
]);
echo $OUTPUT->footer();
