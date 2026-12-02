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
 * Backup of the coach settings that belong to a course: each activity's coach policy and the question links.
 * Learners' coach data (notes, logs, practice) is personal and is never backed up.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_local_lmslabs_coach_plugin extends backup_local_plugin {
    /**
     * The coach help level of one activity (full, hints, off or default), its help ceiling and material sharing.
     *
     * @return backup_plugin_element
     */
    protected function define_module_plugin_structure() {
        $plugin = $this->get_plugin_element();
        $wrapper = new backup_nested_element($this->get_recommended_name());
        $policy = new backup_nested_element('coachpolicy', ['id'], ['policy', 'maxrung', 'material', 'timemodified']);
        $plugin->add_child($wrapper);
        $wrapper->add_child($policy);
        $policy->set_source_table('local_lmslabs_coach_policy', ['cmid' => backup::VAR_MODID]);
        return $plugin;
    }

    /**
     * The course's question links: which section or activity teaches each question.
     *
     * @return backup_plugin_element
     */
    protected function define_course_plugin_structure() {
        $plugin = $this->get_plugin_element();
        $wrapper = new backup_nested_element($this->get_recommended_name());
        $links = new backup_nested_element('coachqmaps');
        $link = new backup_nested_element('coachqmap', ['id'], ['questionid', 'targetcmid', 'targetsection', 'label', 'url',
            'minutes', 'approved', 'timemodified']);
        $plugin->add_child($wrapper);
        $wrapper->add_child($links);
        $links->add_child($link);
        $link->set_source_table('local_lmslabs_coach_qmap', ['courseid' => backup::VAR_COURSEID]);
        return $plugin;
    }
}
