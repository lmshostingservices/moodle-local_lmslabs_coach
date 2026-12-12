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
$tabs = [];
foreach (['open', 'resolved', 'all'] as $s) {
    $tabs[] = ['url' => (new moodle_url($PAGE->url, ['status' => $s]))->out(false),
        'text' => get_string('reports_status_' . $s, $plugin), 'current' => $s === $status];
}

$list = reports::list($courseid, $status);
// Learners, resolvers and courses for every report, loaded once.
$userids = [];
$courseids = [];
foreach ($list as $r) {
    $userids[] = (int) $r->userid;
    if ($r->resolvedby) {
        $userids[] = (int) $r->resolvedby;
    }
    $courseids[] = (int) $r->courseid;
}
$users = $userids ? $DB->get_records_list('user', 'id', array_unique($userids)) : [];
$courses = $courseids ? $DB->get_records_list('course', 'id', array_unique($courseids), '', 'id, shortname') : [];
$cards = [];
foreach ($list as $r) {
    $learner = isset($users[$r->userid]) ? fullname($users[$r->userid]) : get_string('reports_unknownuser', $plugin);
    $coursecontext = context_course::instance($r->courseid);
    $coursename = isset($courses[$r->courseid])
        ? format_string($courses[$r->courseid]->shortname, true, ['context' => $coursecontext]) : '?';
    $open = $r->status === 'open';
    $by = $r->resolvedby && isset($users[$r->resolvedby]) ? $users[$r->resolvedby] : null;
    $cards[] = [
        'id' => (int) $r->id,
        'focus' => (int) $r->id === $highlight,
        'reasonhtml' => ui::pill(get_string('report_reason_' . $r->reason, $plugin), 'is-warning'),
        'statushtml' => ui::pill(
            get_string($open ? 'reports_status_open' : 'reports_status_resolved', $plugin),
            $open ? 'is-danger' : 'is-success'
        ),
        'meta' => get_string('reports_meta', $plugin, (object) [
            'learner' => $learner,
            'course' => $coursename,
            'time' => userdate($r->timecreated, get_string('strftimedatetimeshort', 'langconfig')),
            'model' => $r->model ?: '?',
            'source' => $r->source ?: '?',
        ]),
        'question' => $r->question,
        'replyhtml' => \local_lmslabs_coach\output\reply::html((string) $r->reply, $coursecontext),
        'comment' => (string) $r->comment,
        'hascomment' => (string) $r->comment !== '',
        'open' => $open,
        'resolvedby' => $open ? '' : get_string('reports_resolved_by', $plugin, (object) [
            'who' => $by ? fullname($by) : '?',
            'time' => userdate($r->timemodified, get_string('strftimedatetimeshort', 'langconfig')),
        ]),
        'resolution' => (string) $r->resolution,
    ];
}
echo $OUTPUT->render_from_template('local_lmslabs_coach/reports', [
    'tabs' => $tabs,
    'empty' => empty($list),
    'checkicon' => \local_lmslabs_coach\output\icons::icon('check', 22),
    'actionurl' => (new moodle_url($PAGE->url))->out(false),
    'sesskey' => sesskey(),
    'reports' => $cards,
    'retention' => get_string('reports_retention', $plugin, \local_lmslabs_coach\local\aiact::retention_days()),
]);
echo ui::end();
echo $OUTPUT->footer();
