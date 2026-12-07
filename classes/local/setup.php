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

namespace local_lmslabs_coach\local;

/**
 * Site checks for the setup page, and their one-click fixes.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class setup {
    /** Role that holds webservice/rest:use, given only to people who connect an app to the coach. */
    const WS_ROLE = 'lmslabscoachapp';

    /**
     * Create (or repair) the app connection role: system level, webservice/rest:use only.
     *
     * @return int Role id.
     */
    public static function ensure_ws_role(): int {
        global $DB;
        $system = \context_system::instance();
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => self::WS_ROLE]);
        if (!$roleid) {
            $roleid = create_role(
                get_string('wsrole', 'local_lmslabs_coach'),
                self::WS_ROLE,
                get_string('wsrole_desc', 'local_lmslabs_coach')
            );
            set_role_contextlevels($roleid, [CONTEXT_SYSTEM]);
        }
        assign_capability('webservice/rest:use', CAP_ALLOW, $roleid, $system->id, true);
        return $roleid;
    }

    /**
     * Give a person the app connection role, so their coach token works over REST.
     *
     * @param int $userid
     * @return void
     */
    public static function grant_ws(int $userid): void {
        $system = \context_system::instance();
        // Assign the role even if some other role allows web services today, so access survives that grant going.
        $roleid = self::ensure_ws_role();
        if (!user_has_role_assignment($userid, $roleid, $system->id)) {
            role_assign($roleid, $userid, $system->id, 'local_lmslabs_coach');
        }
    }

    /**
     * Take the role back once a person has no coach tokens left.
     *
     * @param int $userid
     * @return void
     */
    public static function revoke_ws(int $userid): void {
        global $DB;
        if ($DB->record_exists('local_lmslabs_coach_otoken', ['userid' => $userid, 'revoked' => 0])) {
            return;
        }
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => self::WS_ROLE]);
        if ($roleid) {
            role_unassign($roleid, $userid, \context_system::instance()->id, 'local_lmslabs_coach');
        }
    }

    /**
     * Roles everyone holds (authenticated user, guest, default frontpage role) that allow webservice/rest:use at
     * system level. Earlier versions of this plugin's setup granted it to all users; this finds that grant.
     *
     * @return \stdClass[] Role records.
     */
    public static function broad_rest_roles(): array {
        global $CFG, $DB;
        $ids = array_unique(array_filter([(int) ($CFG->defaultuserroleid ?? 0), (int) ($CFG->guestroleid ?? 0),
            (int) ($CFG->defaultfrontpageroleid ?? 0)]));
        if (!$ids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($ids);
        return $DB->get_records_sql(
            "SELECT r.* FROM {role} r JOIN {role_capabilities} rc ON rc.roleid = r.id
                WHERE r.id $in AND rc.capability = ? AND rc.permission = ? AND rc.contextid = ?",
            array_merge($params, ['webservice/rest:use', CAP_ALLOW, \context_system::instance()->id])
        );
    }

    /**
     * Remove that grant, and give the app role to everyone who has a coach token now so nobody is cut off.
     *
     * @return int Roles changed.
     */
    public static function remove_broad_rest(): int {
        global $DB;
        $system = \context_system::instance();
        $roles = self::broad_rest_roles();
        foreach ($roles as $role) {
            unassign_capability('webservice/rest:use', $role->id, $system->id);
        }
        if ($roles) {
            $system->mark_dirty();
            $roleid = self::ensure_ws_role();
            $users = $DB->get_fieldset_sql('SELECT DISTINCT userid FROM {local_lmslabs_coach_otoken} WHERE revoked = 0');
            foreach ($users as $userid) {
                if (!user_has_role_assignment((int) $userid, $roleid, $system->id)) {
                    role_assign($roleid, (int) $userid, $system->id, 'local_lmslabs_coach');
                }
            }
        }
        return count($roles);
    }

    /**
     * Run the checks.
     *
     * @return array List of title, detail, ok, fix.
     */
    public static function checks(): array {
        global $CFG, $DB;
        $protocols = array_filter(explode(',', (string) get_config('core', 'webserviceprotocols')));
        $wsrole = $DB->get_record('role', ['shortname' => self::WS_ROLE]);
        $restuse = $wsrole && $DB->record_exists('role_capabilities', ['roleid' => $wsrole->id,
            'capability' => 'webservice/rest:use', 'permission' => CAP_ALLOW, 'contextid' => \context_system::instance()->id]);
        $service = $DB->get_record('external_services', ['shortname' => 'lmslabs_coach']);
        $broad = self::broad_rest_roles();
        $https = strpos($CFG->wwwroot, 'https://') === 0;
        $logs = compat::standard_log_enabled();
        $status = \local_lmslabs_coach\licensing\licence::status();
        $pilot = $status['valid'] && $status['courses'] > 0;
        $str = fn($k, $a = null) => get_string($k, 'local_lmslabs_coach', $a);
        return [
            ['title' => $str('check_ws'), 'detail' => $str('check_ws_desc'), 'ok' => !empty($CFG->enablewebservices),
                'fix' => 'ws'],
            ['title' => $str('check_rest'), 'detail' => $str('check_rest_desc'), 'ok' => in_array('rest', $protocols, true),
                'fix' => 'rest'],
            ['title' => $str('check_restuse'), 'detail' => $str('check_restuse_desc'), 'ok' => $restuse, 'fix' => 'restuse'],
            ['title' => $str('check_broadrest'), 'detail' => $broad ? $str(
                'check_broadrest_desc',
                implode(', ', array_map(fn($r) => role_get_name($r), $broad))
            ) : $str('check_broadrest_ok'),
                'ok' => !$broad, 'fix' => 'broadrest'],
            ['title' => $str('check_service'), 'detail' => $str('check_service_desc'), 'ok' => $service && $service->enabled,
                'fix' => 'service'],
            // Only a pilot is limited to one course, so paid plans don't see this check.
            ...($pilot ? [['title' => $str('check_pilotcourse'), 'detail' => $str('check_pilotcourse_desc'),
                'ok' => (int) get_config('local_lmslabs_coach', 'pilotcourseid') > 0, 'fix' => 'pilotcourse']] : []),
            ['title' => $str('check_https'), 'detail' => $str('check_https_desc'), 'ok' => $https, 'fix' => ''],
            ['title' => $str('check_logs'), 'detail' => $str('check_logs_desc'), 'ok' => $logs, 'fix' => ''],
            ['title' => $str('check_sodium'), 'detail' => $str('check_sodium_desc'),
                'ok' => function_exists('sodium_crypto_sign_verify_detached'), 'fix' => ''],
        ];
    }

    /**
     * Apply a fix.
     *
     * @param string $fix
     * @return void
     */
    public static function fix(string $fix): void {
        global $DB;
        require_capability('moodle/site:config', \context_system::instance());
        switch ($fix) {
            case 'ws':
                set_config('enablewebservices', 1);
                break;
            case 'rest':
                $protocols = array_filter(explode(',', (string) get_config('core', 'webserviceprotocols')));
                $protocols[] = 'rest';
                set_config('webserviceprotocols', implode(',', array_unique($protocols)));
                break;
            case 'restuse':
                self::ensure_ws_role();
                break;
            case 'broadrest':
                self::remove_broad_rest();
                break;
            case 'pilotcourse':
                redirect(new \moodle_url('/admin/settings.php', ['section' => 'local_lmslabs_coach'], 'admin-pilotcourseid'));
                break;
            case 'service':
                $DB->set_field('external_services', 'enabled', 1, ['shortname' => 'lmslabs_coach']);
                break;
        }
    }
}
