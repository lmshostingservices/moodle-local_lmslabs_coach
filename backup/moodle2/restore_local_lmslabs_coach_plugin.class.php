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
 * Restore of the coach policy for each activity and the course's question links.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_local_lmslabs_coach_plugin extends restore_local_plugin {
    /** @var array Question links, kept until the end of the restore, when questions and activities have new ids. */
    protected $qmaps = [];

    /**
     * Paths for an activity.
     *
     * @return restore_path_element[]
     */
    protected function define_module_plugin_structure() {
        return [new restore_path_element('coachpolicy', $this->get_pathfor('/coachpolicy'))];
    }

    /**
     * Restore an activity's coach policy, so an assessment set to "Off" stays off in the copy.
     *
     * @param array|stdClass $data
     * @return void
     */
    public function process_coachpolicy($data) {
        global $DB, $USER;
        $data = (object) $data;
        if (!in_array($data->policy, ['full', 'hints', 'off', 'default'], true)) {
            return;
        }
        $cmid = (int) $this->task->get_moduleid();
        // Backups from before 0.5.0 have no ceiling or material flag: no ceiling, material shared.
        $maxrung = isset($data->maxrung) ? max(0, min(5, (int) $data->maxrung)) : 0;
        $material = isset($data->material) ? (int) (bool) $data->material : 1;
        $record = (object) ['cmid' => $cmid, 'courseid' => (int) $this->task->get_courseid(), 'policy' => $data->policy,
            'maxrung' => $maxrung, 'material' => $material, 'usermodified' => (int) $USER->id, 'timemodified' => time()];
        if ($id = $DB->get_field('local_lmslabs_coach_policy', 'id', ['cmid' => $cmid])) {
            $record->id = $id;
            $DB->update_record('local_lmslabs_coach_policy', $record);
        } else {
            $DB->insert_record('local_lmslabs_coach_policy', $record);
        }
    }

    /**
     * Paths for the course.
     *
     * @return restore_path_element[]
     */
    protected function define_course_plugin_structure() {
        return [new restore_path_element('coachqmap', $this->get_pathfor('/coachqmaps/coachqmap'))];
    }

    /**
     * Keep a question link until questions and activities are restored.
     *
     * @param array|stdClass $data
     * @return void
     */
    public function process_coachqmap($data) {
        $this->qmaps[] = (object) $data;
    }

    /**
     * Add the question links with the new question and activity ids. Links to questions that were not restored are
     * skipped.
     *
     * @return void
     */
    public function after_restore_course() {
        global $DB, $USER;
        $courseid = (int) $this->task->get_courseid();
        foreach ($this->qmaps as $data) {
            $questionid = (int) $this->get_mappingid('question', $data->questionid);
            if (!$questionid) {
                continue;
            }
            $targetcmid = 0;
            if (!empty($data->targetcmid)) {
                $targetcmid = (int) $this->get_mappingid('course_module', $data->targetcmid);
                if (!$targetcmid) {
                    continue;
                }
            }
            $exists = $DB->record_exists('local_lmslabs_coach_qmap', ['courseid' => $courseid, 'questionid' => $questionid,
                'targetcmid' => $targetcmid, 'targetsection' => (int) $data->targetsection]);
            if ($exists) {
                continue;
            }
            $DB->insert_record('local_lmslabs_coach_qmap', (object) ['courseid' => $courseid, 'questionid' => $questionid,
                'targetcmid' => $targetcmid, 'targetsection' => (int) $data->targetsection, 'label' => $data->label,
                'url' => $data->url, 'minutes' => (int) $data->minutes, 'approved' => (int) $data->approved,
                'usermodified' => (int) $USER->id, 'timemodified' => time()]);
        }
    }
}
