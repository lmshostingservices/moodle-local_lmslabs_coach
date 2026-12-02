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

namespace local_lmslabs_coach\coach;

/**
 * Discovers provider callbacks in installed plugins and gathers what they contribute.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class registry {
    /** @var string[] LMS Labs course-level plugins the coach can read without their help. */
    const BUILTIN = ['block_trainingplan', 'local_recertify', 'local_trainingmatrix', 'local_trainingpathways', 'local_workshops'];

    /**
     * All provider classes found, keyed by component.
     *
     * @return array component => class name
     */
    public static function discover(): array {
        $result = [];
        foreach (\core_component::get_component_classes_in_namespace(null, 'coach') as $classname => $path) {
            $classname = ltrim($classname, '\\');
            if (substr($classname, -strlen('\\coach\\provider')) !== '\\coach\\provider') {
                continue;
            }
            $component = substr($classname, 0, strpos($classname, '\\'));
            if ($component === 'local_lmslabs_coach' || !in_array(provider::class, class_implements($classname) ?: [], true)) {
                continue;
            }
            $result[$component] = $classname;
        }
        // Built-in providers for LMS Labs plugins that do not ship their own, when the plugin is installed.
        foreach (self::BUILTIN as $component) {
            if (
                !isset($result[$component]) && \core_component::get_component_directory($component)
                    && class_exists('\\local_lmslabs_coach\\coach\\builtin\\' . $component)
            ) {
                $result[$component] = 'local_lmslabs_coach\\coach\\builtin\\' . $component;
            }
        }
        ksort($result);
        return $result;
    }

    /**
     * Providers the admin has switched on (all discovered ones when the setting is empty) and the plan allows.
     *
     * @return provider[] component => instance
     */
    public static function enabled(): array {
        if (!\local_lmslabs_coach\licensing\licence::has('providers')) {
            return [];
        }
        $setting = trim((string) get_config('local_lmslabs_coach', 'providers'));
        $allowed = $setting === '' ? null : array_map('trim', explode(',', $setting));
        $result = [];
        foreach (self::discover() as $component => $classname) {
            if ($allowed !== null && !in_array($component, $allowed, true)) {
                continue;
            }
            $result[$component] = new $classname();
        }
        return $result;
    }

    /**
     * Gather contributions for one learner and course. A failing provider never breaks the snapshot.
     *
     * @param int $courseid
     * @param int $userid
     * @return array facts, helptopics, links, nextsteps
     */
    public static function collect(int $courseid, int $userid): array {
        $result = ['facts' => [], 'helptopics' => [], 'links' => [], 'nextsteps' => []];
        foreach (self::enabled() as $component => $provider) {
            try {
                $name = get_string('pluginname', $component);
                $facts = array_values($provider->get_snapshot_facts($courseid, $userid));
                if ($facts) {
                    $result['facts'][] = ['component' => $component, 'name' => $name, 'facts' => $facts];
                }
                foreach ($provider->get_help_topics() as $topic) {
                    $result['helptopics'][] = ['component' => $component] + $topic;
                }
                foreach ($provider->get_deep_links($courseid, $userid) as $link) {
                    $result['links'][] = ['component' => $component] + $link;
                }
                foreach ($provider->get_next_steps($courseid, $userid) as $step) {
                    $result['nextsteps'][] = $step + ['component' => $component];
                }
            } catch (\Throwable $e) {
                debugging("Completion Coach provider {$component} failed: " . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        return $result;
    }
}
