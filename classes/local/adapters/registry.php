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

namespace local_lmslabs_coach\local\adapters;

/**
 * Finds the adapter for an activity type.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class registry {
    /** @var string[] Core activities with an adapter. */
    const CORE = ['assign', 'bigbluebuttonbn', 'book', 'data', 'forum', 'glossary', 'h5pactivity', 'lesson', 'quiz', 'scorm',
        'workshop'];

    /** @var string[] LMS Labs activities with an adapter. */
    const LMSLABS = ['aiactivities', 'aianatomy', 'aibranchedscenario', 'aiinteractivevideo', 'aiknowledgecheck',
        'ailanguageteacher', 'aiquiz', 'aisafetyhazards', 'aiscience', 'aisoftskills', 'aispeakwrite', 'aitrainingsim',
        'aivideoactivity', 'aivideoconf', 'aivirtualclassroom', 'certificatepro', 'contentcreator', 'courseinfo',
        'evidencechecklist', 'labeldiagram', 'practicalassessment', 'productexplainer', 'slides', 'slideshow', 'smartworkbook',
        'verifyid', 'visuallearning', 'vocabmastery', 'workplacetask'];

    /** @var string[] Activities that hold no learner progress (trainer tools, recording lists), so they need no adapter. */
    const NOPROGRESS = ['folder', 'imscp', 'label', 'learningmapping', 'lti', 'page', 'qbank', 'recordingsbn', 'resource',
        'subsection', 'url', 'choice', 'feedback', 'wiki'];

    /**
     * What the activity's own tables say about this learner. Empty when the type has no adapter.
     *
     * @param \cm_info $cm
     * @param int $userid
     * @return array See base for the keys.
     */
    public static function read(\cm_info $cm, int $userid): array {
        $modname = $cm->modname;
        if (in_array($modname, self::CORE, true)) {
            return core_mods::$modname($cm, $userid);
        }
        if (in_array($modname, self::LMSLABS, true)) {
            return lmslabs_mods::$modname($cm, $userid);
        }
        return [];
    }

    /**
     * Whether the coach knows this activity type.
     *
     * @param string $modname
     * @return bool
     */
    public static function known(string $modname): bool {
        return in_array($modname, array_merge(self::CORE, self::LMSLABS, self::NOPROGRESS), true);
    }
}
