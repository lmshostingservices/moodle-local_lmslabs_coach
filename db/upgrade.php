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
 * Upgrade steps.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrade.
 *
 * @param int $oldversion
 * @return bool
 */
function xmldb_local_lmslabs_coach_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026112301) {
        // OAuth clients: who registered them, for rate limiting, and when they were last used, for clean-up.
        $table = new xmldb_table('local_lmslabs_coach_oclient');
        $field = new xmldb_field('ip', XMLDB_TYPE_CHAR, '45', null, null, null, null, 'redirecturis');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $field = new xmldb_field('lastused', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'ip');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $index = new xmldb_index('iptime', XMLDB_INDEX_NOTUNIQUE, ['ip', 'timecreated']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        // Monthly active learners, for licence seat counts.
        $table = new xmldb_table('local_lmslabs_coach_active');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('month', XMLDB_TYPE_INTEGER, '6', null, XMLDB_NOTNULL);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_index('monthuser', XMLDB_INDEX_UNIQUE, ['month', 'userid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        // Seed this month from the coaching log, so the count doesn't drop on upgrade.
        $monthstart = mktime(0, 0, 0, (int) date('n'), 1, (int) date('Y'));
        $users = $DB->get_fieldset_sql(
            'SELECT DISTINCT userid FROM {local_lmslabs_coach_log} WHERE timecreated >= ?',
            [$monthstart]
        );
        foreach ($users as $userid) {
            \local_lmslabs_coach\licensing\seats::touch((int) $userid);
        }

        // App connections now use a dedicated role holding webservice/rest:use, assigned when someone connects.
        \local_lmslabs_coach\local\setup::ensure_ws_role();

        upgrade_plugin_savepoint(true, 2026112301, 'local', 'lmslabs_coach');
    }

    if ($oldversion < 2026112302) {
        // The registering address may be unknown (CLI, some proxies), so it is nullable, as in install.xml.
        $table = new xmldb_table('local_lmslabs_coach_oclient');
        $field = new xmldb_field('ip', XMLDB_TYPE_CHAR, '45', null, null, null, null, 'redirecturis');
        if ($dbman->field_exists($table, $field)) {
            $index = new xmldb_index('iptime', XMLDB_INDEX_NOTUNIQUE, ['ip', 'timecreated']);
            $hasindex = $dbman->index_exists($table, $index);
            if ($hasindex) {
                $dbman->drop_index($table, $index);
            }
            $dbman->change_field_notnull($table, $field);
            $dbman->change_field_default($table, $field);
            if ($hasindex) {
                $dbman->add_index($table, $index);
            }
        }
        upgrade_plugin_savepoint(true, 2026112302, 'local', 'lmslabs_coach');
    }
    if ($oldversion < 2026112401) {
        // EU AI Act: learners can report a coach reply for human review.
        $table = new xmldb_table('local_lmslabs_coach_report');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('question', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
        $table->add_field('reply', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
        $table->add_field('reason', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, null);
        $table->add_field('comment', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('model', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL, null, null);
        $table->add_field('source', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, null);
        $table->add_field('status', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'open');
        $table->add_field('resolvedby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('resolution', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_index('coursestatus', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'status']);
        $table->add_index('statustime', XMLDB_INDEX_NOTUNIQUE, ['status', 'timecreated']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026112401, 'local', 'lmslabs_coach');
    }

    if ($oldversion < 2026112410) {
        // Learn with AI: learning habits and lessons done, private to the learner.
        $table = new xmldb_table('local_lmslabs_coach_habit');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('habit', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL);
        $table->add_field('ref', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_index('usercoursehabitref', XMLDB_INDEX_UNIQUE, ['userid', 'courseid', 'habit', 'ref']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026112410, 'local', 'lmslabs_coach');
    }
    if ($oldversion < 2026112420) {
        // Choice cards: how many messages were tapped and how many typed, counts only.
        $table = new xmldb_table('local_lmslabs_coach_log');
        $field = new xmldb_field('taps', XMLDB_TYPE_INTEGER, '5', null, XMLDB_NOTNULL, null, '0', 'source');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $field = new xmldb_field('typed', XMLDB_TYPE_INTEGER, '5', null, XMLDB_NOTNULL, null, '0', 'taps');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        // Practice rounds on answer cards: topic and right out of total only.
        $field = new xmldb_field('practice', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'typed');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026112420, 'local', 'lmslabs_coach');
    }
    if ($oldversion < 2026112610) {
        // Per-activity help: a ceiling on the help ladder and whether the material may be shown in the learner's AI tool.
        $table = new xmldb_table('local_lmslabs_coach_policy');
        $field = new xmldb_field('maxrung', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '0', 'policy');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $field = new xmldb_field('material', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1', 'maxrung');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026112610, 'local', 'lmslabs_coach');
    }
    if ($oldversion < 2026112800) {
        // The licence server moved into lms-labs.com. Sites still on the old default follow it; a custom address stays.
        $url = (string) get_config('local_lmslabs_coach', 'licenceurl');
        if ($url === '' || in_array($url, \local_lmslabs_coach\licensing\subscription::OLD_URLS, true)) {
            set_config('licenceurl', \local_lmslabs_coach\licensing\subscription::DEFAULT_URL, 'local_lmslabs_coach');
        }
        upgrade_plugin_savepoint(true, 2026112800, 'local', 'lmslabs_coach');
    }
    if ($oldversion < 2026120200) {
        // The coach services moved into lms-labs.com/coach (coach.lms-labs.com was never deployed). Addresses still on
        // the old defaults follow them; custom addresses stay.
        $old = \local_lmslabs_coach\local\cloud::OLD_HOST;
        $moves = [
            'gatewayurl' => [$old . '/gateway', \local_lmslabs_coach\local\cloud::gateway_url()],
            'usageurl' => [$old . '/v1/licence/usage', \local_lmslabs_coach\local\cloud::usage_url()],
        ];
        foreach ($moves as $name => [$from, $to]) {
            $url = (string) get_config('local_lmslabs_coach', $name);
            if ($url === '' || rtrim($url, '/') === $from) {
                set_config($name, $to, 'local_lmslabs_coach');
            }
        }
        $connector = (string) get_config('local_lmslabs_coach', 'connectorurl');
        if (str_starts_with($connector, $old . '/')) {
            set_config(
                'connectorurl',
                \local_lmslabs_coach\local\cloud::BASE . substr($connector, strlen($old)),
                'local_lmslabs_coach'
            );
        }
        upgrade_plugin_savepoint(true, 2026120200, 'local', 'lmslabs_coach');
    }
    return true;
}
