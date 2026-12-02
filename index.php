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
 * The learner's coach page in Moodle: progress, next step, due dates and the in-Moodle coach.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_lmslabs_coach\local\learning_skills;

$courseid = required_param('courseid', PARAM_INT);
$course = get_course($courseid);
require_login($course);
$context = context_course::instance($courseid);
require_capability('local/lmslabs_coach:usecoach', $context);

$PAGE->set_url(new moodle_url('/local/lmslabs_coach/index.php', ['courseid' => $courseid]));
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('coach_title', 'local_lmslabs_coach', format_string($course->shortname)));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->add_body_class('lmc-body');

\local_lmslabs_coach\output\panel::appearance();
echo $OUTPUT->header();
$status = \local_lmslabs_coach\licensing\licence::status();
if (
    !$status['valid'] || !\local_lmslabs_coach\licensing\licence::course_allowed($courseid)
        || !\local_lmslabs_coach\local\nudges::course_enabled($courseid)
) {
    echo $OUTPUT->notification(get_string('coursenotenabled', 'local_lmslabs_coach'), 'info');
    echo $OUTPUT->footer();
    exit;
}

// Arriving from a Learn with AI lesson ("Try it with your coach") picks that learning mode for the conversation.
$mode = optional_param('mode', '', PARAM_ALPHA);
if ($mode !== '' && learning_skills::enabled() && learning_skills::valid_mode($mode)) {
    learning_skills::set_session_mode($courseid, $mode);
}
$snapshot = (new \local_lmslabs_coach\local\snapshot($course, (int) $USER->id))->build();
$client = \local_lmslabs_coach\ai\factory::client();
echo $OUTPUT->render_from_template(
    'local_lmslabs_coach/coach_panel',
    \local_lmslabs_coach\output\panel::context($snapshot, (bool) $client, $client ? $client->source() : 'none')
);
echo $OUTPUT->footer();
