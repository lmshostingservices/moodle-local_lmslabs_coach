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
 * Reported coach replies: review queue for trainers (one course) and admins (whole site).
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_lmslabs_coach\local\reports;
use local_lmslabs_coach\output\aiact_ui as ui;

$courseid = optional_param('courseid', 0, PARAM_INT);
$status = optional_param('status', 'open', PARAM_ALPHA);
$status = in_array($status, ['open', 'resolved', 'all'], true) ? $status : 'open';
$highlight = optional_param('id', 0, PARAM_INT);
$plugin = 'local_lmslabs_coach';

if ($courseid) {
    $course = get_course($courseid);
    require_login($course);
    $context = context_course::instance($courseid);
    require_capability('local/lmslabs_coach:reviewreports', $context);
    $PAGE->set_url(new moodle_url('/local/lmslabs_coach/reports.php', ['courseid' => $courseid, 'status' => $status]));
    $PAGE->set_context($context);
    $PAGE->set_pagelayout('incourse');
    $PAGE->set_title(get_string('reports_title', $plugin));
    $PAGE->set_heading(format_string($course->fullname));
} else {
    admin_externalpage_setup('local_lmslabs_coach_reports', '', ['status' => $status]);
    $context = context_system::instance();
}
$PAGE->add_body_class('lmc-body');

// Resolve or reopen. The report must belong to this page's scope.
$action = optional_param('action', '', PARAM_ALPHA);
if ($action) {
    require_sesskey();
    $id = required_param('reportid', PARAM_INT);
    $report = $DB->get_record('local_lmslabs_coach_report', ['id' => $id], '*', MUST_EXIST);
    if ($courseid && (int) $report->courseid !== $courseid) {
        throw new moodle_exception('invalidrecord', 'error');
    }
    if ($action === 'resolve') {
        reports::resolve($id, optional_param('resolution', '', PARAM_TEXT), (int) $USER->id);
    } else if ($action === 'reopen') {
        reports::reopen($id);
    }
    redirect($PAGE->url, get_string('changessaved'), null, \core\output\notification::NOTIFY_SUCCESS);
}

\local_lmslabs_coach\output\panel::appearance();
echo $OUTPUT->header();
echo ui::start();
echo ui::hero(
    get_string('aiact_eyebrow', $plugin),
    get_string('reports_title', $plugin),
    get_string('reports_sub', $plugin),
    ui::pill(get_string('reports_open_count', $plugin, reports::count_open($courseid)), 'is-warning')
);

// Status tabs.
$tabs = '';
foreach (['open', 'resolved', 'all'] as $s) {
    $tabs .= html_writer::link(
        new moodle_url($PAGE->url, ['status' => $s]),
        get_string('reports_status_' . $s, $plugin),
        ['class' => 'lmc-btn lmc-btn-sm' . ($s === $status ? ' lmc-btn-primary' : ''),
            'aria-current' => $s === $status ? 'page' : null]
    );
}
echo html_writer::div($tabs, 'd-flex', ['style' => 'gap:8px;margin-bottom:16px']);

$list = reports::list($courseid, $status);
if (!$list) {
    echo html_writer::div(
        html_writer::div(\local_lmslabs_coach\output\icons::icon('check', 22), 'lmc-item-icon is-success') .
        html_writer::tag('h2', get_string('reports_none', $plugin), ['class' => 'lmc-h2']) .
        html_writer::tag('p', get_string('reports_none_desc', $plugin)),
        'lmc-card lmc-empty'
    );
}
$users = $list ? $DB->get_records_list('user', 'id', array_unique(array_map(fn($r) => (int) $r->userid, $list))) : [];
foreach ($list as $r) {
    $learner = isset($users[$r->userid]) ? fullname($users[$r->userid]) : get_string('reports_unknownuser', $plugin);
    $coursename = format_string(get_course($r->courseid)->shortname);
    $meta = ui::pill(get_string('report_reason_' . $r->reason, $plugin), 'is-warning') . ' ' .
        ui::pill(
            $r->status === 'open' ? get_string('reports_status_open', $plugin) : get_string('reports_status_resolved', $plugin),
            $r->status === 'open' ? 'is-danger' : 'is-success'
        ) . ' ' .
        html_writer::span(s(get_string('reports_meta', $plugin, (object) [
            'learner' => $learner,
            'course' => $coursename,
            'time' => userdate($r->timecreated, get_string('strftimedatetimeshort', 'langconfig')),
            'model' => $r->model ?: '?',
            'source' => $r->source ?: '?',
        ])), 'lmc-small lmc-muted lmc-report-meta');
    $body = html_writer::div($meta, '', ['style' => 'display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:12px']);
    $body .= html_writer::div(get_string('reports_question', $plugin), 'lmc-label');
    $body .= html_writer::div(s($r->question), 'lmc-msg lmc-msg-user', ['style' => 'max-width:none;margin:4px 0 12px']);
    $body .= html_writer::div(get_string('reports_reply', $plugin), 'lmc-label');
    $body .= html_writer::div(\local_lmslabs_coach\output\reply::html(
        (string) $r->reply,
        context_course::instance($r->courseid)
    ), 'lmc-msg lmc-msg-coach', ['style' => 'max-width:none;margin:4px 0 12px',
        'data-ai-generated' => 'true']);
    if ((string) $r->comment !== '') {
        $body .= html_writer::div(get_string('reports_comment', $plugin), 'lmc-label');
        $body .= html_writer::tag('p', s($r->comment), ['class' => 'lmc-report-comment', 'style' => 'margin:4px 0 12px']);
    }
    $formurl = new moodle_url($PAGE->url);
    if ($r->status === 'open') {
        $body .= html_writer::start_tag('form', ['method' => 'post', 'action' => $formurl->out(false)]) .
            html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]) .
            html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'reportid', 'value' => $r->id]) .
            html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'resolve']) .
            html_writer::label(get_string('reports_resolution', $plugin), 'lmc-res-' . $r->id, false, ['class' => 'lmc-label']) .
            html_writer::tag('textarea', '', ['name' => 'resolution', 'id' => 'lmc-res-' . $r->id, 'rows' => 2,
                'maxlength' => 1000, 'class' => 'form-control', 'style' => 'margin:4px 0 8px',
                'placeholder' => get_string('reports_resolution_hint', $plugin)]) .
            html_writer::tag('button', get_string('reports_resolve', $plugin), ['type' => 'submit',
                'class' => 'lmc-btn lmc-btn-primary lmc-btn-sm']) .
            html_writer::end_tag('form');
    } else {
        $by = $r->resolvedby ? core_user::get_user($r->resolvedby) : null;
        $body .= html_writer::div(get_string('reports_resolved_by', $plugin, (object) [
            'who' => $by ? fullname($by) : '?',
            'time' => userdate($r->timemodified, get_string('strftimedatetimeshort', 'langconfig')),
        ]), 'lmc-label');
        $body .= html_writer::tag('p', s((string) $r->resolution), ['class' => 'lmc-report-comment',
            'style' => 'margin:4px 0 12px']);
        $body .= html_writer::start_tag('form', ['method' => 'post', 'action' => $formurl->out(false)]) .
            html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]) .
            html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'reportid', 'value' => $r->id]) .
            html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'reopen']) .
            html_writer::tag('button', get_string('reports_reopen', $plugin), ['type' => 'submit',
                'class' => 'lmc-btn lmc-btn-sm']) .
            html_writer::end_tag('form');
    }
    echo html_writer::tag('section', $body, ['class' => 'lmc-card' . ((int) $r->id === $highlight ? ' lmc-report-focus' : ''),
        'id' => 'report-' . $r->id, 'style' => 'margin-bottom:16px']);
}
echo html_writer::tag(
    'p',
    s(get_string('reports_retention', $plugin, \local_lmslabs_coach\local\aiact::retention_days())),
    ['class' => 'lmc-small lmc-muted']
);
echo ui::end();
echo $OUTPUT->footer();
