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
 * Coach help levels: every activity in the course on one page. Trainers pick the help level (Full, Hints only, Off
 * during attempt), the most help the coach may give, and whether the activity's material may be shown in the
 * learner's own AI tool. The same settings are on each activity's settings form.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_lmslabs_coach\local\policy;
use local_lmslabs_coach\output\icons;
use local_lmslabs_coach\output\ui;

$courseid = required_param('courseid', PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
$context = context_course::instance($course->id);
require_capability('local/lmslabs_coach:managepolicy', $context);

$url = new moodle_url('/local/lmslabs_coach/helplevels.php', ['courseid' => $course->id]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('hl_title', 'local_lmslabs_coach'));
$PAGE->set_heading(format_string($course->fullname));

$modinfo = get_fast_modinfo($course);
// Activities that can have a help level: everything with a page of its own.
$cms = [];
foreach ($modinfo->get_cms() as $cm) {
    if ($cm->deletioninprogress || in_array($cm->modname, ['label', 'subsection', 'qbank'], true)) {
        continue;
    }
    $cms[$cm->id] = $cm;
}

$levels = ['default', policy::FULL, policy::HINTS, policy::OFF];
$ceilings = [0 => get_string('hl_ceiling_none', 'local_lmslabs_coach')];
foreach ([1 => 'ask', 2 => 'nudge', 3 => 'point', 4 => 'explain', 5 => 'practise'] as $rung => $name) {
    $ceilings[$rung] = get_string('hl_ceiling_' . $name, 'local_lmslabs_coach');
}

if (data_submitted() && confirm_sesskey()) {
    $action = optional_param('action', 'save', PARAM_ALPHA);
    $changed = 0;
    if ($action === 'bulk') {
        $selected = optional_param_array('sel', [], PARAM_INT);
        $level = optional_param('bulklevel', 'keep', PARAM_ALPHA);
        $ceiling = optional_param('bulkceiling', -1, PARAM_INT);
        $material = optional_param('bulkmaterial', -1, PARAM_INT);
        foreach ($selected as $cmid => $on) {
            if (!$on || !isset($cms[$cmid])) {
                continue;
            }
            $now = policy::settings_for_cm($cms[$cmid]);
            policy::save_settings(
                $cms[$cmid],
                $level === 'keep' ? ($now['custom'] ? $now['policy'] : 'default')
                    : (in_array($level, $levels, true) ? $level : 'default'),
                array_key_exists($ceiling, $ceilings) ? $ceiling : $now['maxrung'],
                $material === -1 ? $now['material'] : (bool) $material
            );
            $changed++;
        }
    } else {
        $levelin = optional_param_array('level', [], PARAM_ALPHA);
        $ceilingin = optional_param_array('ceiling', [], PARAM_INT);
        $materialin = optional_param_array('material', [], PARAM_INT);
        foreach ($cms as $cmid => $cm) {
            if (!isset($levelin[$cmid])) {
                continue;
            }
            $now = policy::settings_for_cm($cm);
            $level = in_array($levelin[$cmid], $levels, true) ? $levelin[$cmid] : 'default';
            $ceiling = array_key_exists((int) ($ceilingin[$cmid] ?? 0), $ceilings) ? (int) $ceilingin[$cmid] : 0;
            $material = !empty($materialin[$cmid]);
            $was = $now['custom'] ? $now['policy'] : 'default';
            if ($level === $was && $ceiling === $now['maxrung'] && $material === $now['material']) {
                continue;
            }
            policy::save_settings($cm, $level, $ceiling, $material);
            $changed++;
        }
    }
    redirect(
        $url,
        $changed === 0 ? get_string('hl_saved_none', 'local_lmslabs_coach')
            : ($changed === 1 ? get_string('hl_saved_one', 'local_lmslabs_coach')
            : get_string('hl_saved', 'local_lmslabs_coach', $changed)),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$settings = policy::settings_for_course($modinfo);
$counts = [policy::FULL => 0, policy::HINTS => 0, policy::OFF => 0];
$capped = 0;
$private = 0;
foreach ($cms as $cmid => $cm) {
    $counts[$settings[$cmid]['policy']]++;
    $capped += $settings[$cmid]['maxrung'] ? 1 : 0;
    $private += $settings[$cmid]['material'] ? 0 : 1;
}

\local_lmslabs_coach\output\panel::appearance();
echo $OUTPUT->header();

$html = html_writer::start_tag('div', \local_lmslabs_coach\output\panel::root_attributes());
$html .= html_writer::start_div('lmc-page lmc-hl');
$html .= html_writer::tag('header', html_writer::div(
    html_writer::tag('p', format_string($course->fullname), ['class' => 'lmc-eyebrow']) .
    html_writer::tag('h1', get_string('hl_title', 'local_lmslabs_coach'), ['class' => 'lmc-h1']) .
    html_writer::tag('p', get_string('hl_sub', 'local_lmslabs_coach'), ['class' => 'lmc-sub'])
), ['class' => 'lmc-hero']);

// What each level means, as three cards with the rungs they allow.
$rungnames = [];
foreach (policy::RUNGS as $rung => $name) {
    $rungnames[$rung] = get_string('rung_' . $name, 'local_lmslabs_coach');
}
$explain = '';
foreach (
    [policy::FULL => ['unlock', 'success'], policy::HINTS => ['lightbulb', 'warning'],
        policy::OFF => ['lock', 'danger']] as $level => [$icon, $variant]
) {
    $explain .= html_writer::div(
        html_writer::div(
            html_writer::span(icons::icon($icon, 16), 'lmc-hl-levelicon is-' . $variant) .
            html_writer::div(
                html_writer::div(policy::label($level), 'lmc-item-title') .
                html_writer::div($counts[$level] === 1 ? get_string('hl_count_one', 'local_lmslabs_coach')
                    : get_string('hl_count', 'local_lmslabs_coach', $counts[$level]), 'lmc-item-meta'),
                'lmc-item-body'
            ),
            'lmc-hl-levelhead'
        ) .
        html_writer::tag('p', get_string('hl_level_' . $level, 'local_lmslabs_coach'), ['class' => 'lmc-small lmc-muted lmc-mb-0']),
        'lmc-card lmc-hl-level'
    );
}
$html .= html_writer::div($explain, 'lmc-grid lmc-grid-3 lmc-mb-16');

$html .= html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false), 'id' => 'lmc-hl-form']);
$html .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
// Pressing Enter in the form saves the table, not the bulk change below.
$html .= html_writer::tag('button', get_string('savechanges'), ['type' => 'submit', 'name' => 'action', 'value' => 'save',
    'class' => 'lmc-visually-hidden', 'tabindex' => '-1', 'aria-hidden' => 'true']);

// Bulk change bar.
$bulklevels = ['keep' => get_string('hl_bulk_keep', 'local_lmslabs_coach'),
    'default' => get_string('policy_default', 'local_lmslabs_coach'),
    policy::FULL => policy::label(policy::FULL), policy::HINTS => policy::label(policy::HINTS),
    policy::OFF => policy::label(policy::OFF)];
$bulkceilings = [-1 => get_string('hl_bulk_keep', 'local_lmslabs_coach')] + $ceilings;
$bulkmaterial = [-1 => get_string('hl_bulk_keep', 'local_lmslabs_coach'),
    1 => get_string('hl_material_on', 'local_lmslabs_coach'), 0 => get_string('hl_material_off', 'local_lmslabs_coach')];
$html .= html_writer::div(
    html_writer::div(
        html_writer::span(icons::icon('layers', 16), 'lmc-item-icon') .
        html_writer::div(
            html_writer::div(get_string('hl_bulk', 'local_lmslabs_coach'), 'lmc-item-title') .
            html_writer::div(get_string('hl_bulk_desc', 'local_lmslabs_coach'), 'lmc-item-meta'),
            'lmc-item-body'
        ),
        'lmc-hl-bulkhead'
    ) .
    html_writer::div(
        html_writer::label(get_string('hl_level', 'local_lmslabs_coach'), 'lmc-hl-bulklevel', true, ['class' => 'lmc-label']) .
        ui::select('bulklevel', $bulklevels, 'keep', ['id' => 'lmc-hl-bulklevel', 'class' => 'lmc-select-sm']) .
        html_writer::label(get_string('hl_ceiling', 'local_lmslabs_coach'), 'lmc-hl-bulkceiling', true, ['class' => 'lmc-label']) .
        ui::select('bulkceiling', $bulkceilings, -1, ['id' => 'lmc-hl-bulkceiling', 'class' => 'lmc-select-sm']) .
        html_writer::label(
            get_string('hl_material', 'local_lmslabs_coach'),
            'lmc-hl-bulkmaterial',
            true,
            ['class' => 'lmc-label']
        ) .
        ui::select('bulkmaterial', $bulkmaterial, -1, ['id' => 'lmc-hl-bulkmaterial', 'class' => 'lmc-select-sm']) .
        html_writer::tag('button', get_string('hl_bulk_apply', 'local_lmslabs_coach'), ['type' => 'submit',
            'name' => 'action', 'value' => 'bulk', 'class' => 'lmc-btn lmc-btn-sm']),
        'lmc-hl-bulkcontrols'
    ),
    'lmc-card lmc-hl-bulk lmc-mb-16'
);

$sections = '';
foreach ($modinfo->get_section_info_all() as $section) {
    $rows = '';
    foreach ($modinfo->sections[$section->section] ?? [] as $cmid) {
        if (!isset($cms[$cmid])) {
            continue;
        }
        $cm = $cms[$cmid];
        $s = $settings[$cmid];
        [$graded, $attempts] = policy::grading_info($cm);
        $default = policy::default_for($cm->modname, $graded, $attempts);
        $meta = [get_string('modulename', $cm->modname)];
        if ($graded) {
            $meta[] = get_string('hl_graded', 'local_lmslabs_coach');
        }
        if ($cm->modname === 'quiz') {
            $meta[] = $attempts ? get_string($attempts == 1 ? 'hl_attempts_one' : 'hl_attempts', 'local_lmslabs_coach', $attempts)
                : get_string('hl_attempts_unlimited', 'local_lmslabs_coach');
        }
        $name = $cm->get_formatted_name();
        $options = ['default' => get_string('hl_default_is', 'local_lmslabs_coach', policy::label($default)),
            policy::FULL => policy::label(policy::FULL), policy::HINTS => policy::label(policy::HINTS),
            policy::OFF => policy::label(policy::OFF)];
        $level = $s['custom'] ? $s['policy'] : 'default';
        $allowed = policy::allowed_rungs($s['policy'], false, null, false, true, $s['maxrung']);
        $ladder = '';
        foreach ($rungnames as $rung => $label) {
            $ladder .= html_writer::span(
                '',
                'lmc-hl-rung' . (in_array($rung, $allowed, true) ? ' is-on' : ''),
                ['title' => $label]
            );
        }
        $rows .= html_writer::tag(
            'tr',
            html_writer::tag(
                'td',
                html_writer::empty_tag('input', ['type' => 'checkbox', 'name' => 'sel[' . $cmid . ']',
                'value' => 1, 'class' => 'lmc-hl-sel', 'aria-label' => get_string('hl_select', 'local_lmslabs_coach', $name)]),
                ['class' => 'lmc-hl-check']
            ) .
            html_writer::tag('td', html_writer::div(
                html_writer::empty_tag('img', ['src' => $cm->get_icon_url()->out(false), 'alt' => '',
                    'class' => 'lmc-hl-acticon']) .
                html_writer::div(
                    html_writer::div(
                        $name . (!$cm->visible ? ' ' . ui::badge(get_string('hidden', 'grades'), 'secondary') : ''),
                        'lmc-item-title'
                    ) .
                    html_writer::div(s(implode(' · ', $meta)), 'lmc-item-meta'),
                    'lmc-item-body'
                ),
                'lmc-hl-activity'
            )) .
            html_writer::tag('td', ui::select('level[' . $cmid . ']', $options, $level, ['class' => 'lmc-select-sm',
                'aria-label' => get_string('hl_level_for', 'local_lmslabs_coach', $name)])) .
            html_writer::tag('td', ui::select('ceiling[' . $cmid . ']', $ceilings, $s['maxrung'], ['class' => 'lmc-select-sm',
                'aria-label' => get_string('hl_ceiling_for', 'local_lmslabs_coach', $name)]) .
                html_writer::div($ladder, 'lmc-hl-ladder', ['aria-hidden' => 'true'])) .
            html_writer::tag('td', ui::switch(
                'material[' . $cmid . ']',
                $s['material'],
                get_string('hl_material_short', 'local_lmslabs_coach')
            )),
            ['id' => 'cm' . $cmid]
        );
    }
    if ($rows === '') {
        continue;
    }
    $head = html_writer::tag(
        'tr',
        html_writer::tag('th', '', ['class' => 'lmc-hl-check']) .
        html_writer::tag('th', get_string('activity')) .
        html_writer::tag('th', get_string('hl_level', 'local_lmslabs_coach')) .
        html_writer::tag('th', get_string('hl_ceiling', 'local_lmslabs_coach')) .
        html_writer::tag('th', get_string('hl_material', 'local_lmslabs_coach'))
    );
    $sections .= html_writer::tag(
        'section',
        html_writer::tag('h2', get_section_name($course, $section), ['class' => 'lmc-h2 lmc-mb-8']) .
        html_writer::div(html_writer::tag(
            'table',
            html_writer::tag('thead', $head) . html_writer::tag('tbody', $rows),
            ['class' => 'lmc-table lmc-hl-table']
        ), 'lmc-scroll'),
        ['class' => 'lmc-card lmc-mb-16']
    );
}
if ($sections === '') {
    $html .= html_writer::div(
        html_writer::tag('p', get_string('hl_empty', 'local_lmslabs_coach'), ['class' => 'lmc-sub']),
        'lmc-card'
    );
} else {
    $html .= $sections;
    $html .= html_writer::div(
        html_writer::div(
            get_string('hl_summary', 'local_lmslabs_coach', ['capped' => $capped, 'private' => $private]),
            'lmc-small lmc-muted lmc-flex-1'
        ) .
        html_writer::tag('button', get_string('savechanges'), ['type' => 'submit', 'name' => 'action', 'value' => 'save',
            'class' => 'lmc-btn lmc-btn-primary']),
        'lmc-actions lmc-hl-save'
    );
}
$html .= html_writer::end_tag('form');
$html .= html_writer::end_div() . html_writer::end_div();
echo $html;
echo $OUTPUT->footer();
