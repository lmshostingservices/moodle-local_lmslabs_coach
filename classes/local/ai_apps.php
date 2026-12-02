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
 * Learners bring their own AI: the AI apps a learner may connect to their courses through the coach connector.
 *
 * The learner signs in to Moodle from their own AI app (OAuth 2.1 with PKCE), so the site needs no AI key and no
 * enterprise AI licence for them. Every call runs as the learner, with their own Moodle permissions, the trainer's
 * help levels and the exam lock. Admins choose which apps are allowed.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ai_apps {
    /** @var array Known apps: sign-in return hosts and who makes them. "other" is any MCP app on the admin's host list. */
    const APPS = [
        'claude' => ['name' => 'Claude', 'maker' => 'Anthropic',
            'hosts' => ['claude.ai', 'claude.com', '*.claude.ai', '*.claude.com']],
        'chatgpt' => ['name' => 'ChatGPT', 'maker' => 'OpenAI', 'hosts' => ['chatgpt.com', 'chat.openai.com']],
        'other' => ['name' => '', 'maker' => '', 'hosts' => []],
    ];

    /** @var string Default for the learnerapps setting. */
    const DEFAULT_APPS = 'claude,chatgpt';

    /**
     * Whether learners may connect their own AI app at all.
     *
     * @return bool
     */
    public static function enabled(): bool {
        $value = get_config('local_lmslabs_coach', 'learnerai');
        return $value === false || (bool) $value;
    }

    /**
     * The apps the admin allows.
     *
     * @return string[]
     */
    public static function allowed(): array {
        $value = get_config('local_lmslabs_coach', 'learnerapps');
        $value = $value === false ? self::DEFAULT_APPS : (string) $value;
        return array_values(array_intersect(array_keys(self::APPS), array_filter(array_map('trim', explode(',', $value)))));
    }

    /**
     * The app a sign-in return host belongs to.
     *
     * @param string $host
     * @return string claude, chatgpt or other.
     */
    public static function app_for_host(string $host): string {
        $host = strtolower($host);
        foreach (self::APPS as $key => $app) {
            foreach ($app['hosts'] as $pattern) {
                if (self::host_matches($host, $pattern)) {
                    return $key;
                }
            }
        }
        return 'other';
    }

    /**
     * The app a registered OAuth client belongs to, from its first redirect URI.
     *
     * @param \stdClass $client Row from local_lmslabs_coach_oclient.
     * @return string
     */
    public static function app_for_client(\stdClass $client): string {
        $uris = json_decode((string) $client->redirecturis, true) ?: [];
        $host = $uris ? (string) parse_url((string) $uris[0], PHP_URL_HOST) : '';
        return self::app_for_host($host);
    }

    /**
     * Whether a sign-in may return to this host: known apps when the admin allows them, and the admin's own host list
     * for other MCP apps. A known app the admin switched off is refused even if its host is on the list.
     *
     * @param string $host
     * @return bool
     */
    public static function host_allowed(string $host): bool {
        if (!self::enabled()) {
            return false;
        }
        $app = self::app_for_host($host);
        $allowed = self::allowed();
        if ($app !== 'other') {
            return in_array($app, $allowed, true);
        }
        if (!in_array('other', $allowed, true)) {
            return false;
        }
        foreach (self::extra_hosts() as $pattern) {
            if (self::host_matches($host, $pattern)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The admin's own redirect host list, for other MCP apps.
     *
     * @return string[]
     */
    public static function extra_hosts(): array {
        return array_values(array_filter(array_map('trim', explode(',', strtolower((string) get_config(
            'local_lmslabs_coach',
            'oauthredirecthosts'
        ))))));
    }

    /**
     * Exact host, or a "*.example.com" pattern for any subdomain (not the bare domain).
     *
     * @param string $host
     * @param string $pattern
     * @return bool
     */
    public static function host_matches(string $host, string $pattern): bool {
        if ($pattern === '') {
            return false;
        }
        if (strpos($pattern, '*.') === 0) {
            $suffix = substr($pattern, 1);
            return strlen($host) > strlen($suffix) && substr($host, -strlen($suffix)) === $suffix;
        }
        return $host === $pattern;
    }

    /**
     * Display name of an app, for the consent screen and the learner's list of connected apps.
     *
     * @param string $app
     * @param string $clientname The name the app registered with, used for "other".
     * @return string
     */
    public static function name(string $app, string $clientname = ''): string {
        if ($app !== 'other' && isset(self::APPS[$app])) {
            return self::APPS[$app]['name'];
        }
        return $clientname !== '' ? $clientname : get_string('ownai_otherapp', 'local_lmslabs_coach');
    }

    /**
     * Who makes the AI behind an app, for the "this is an AI" point on the consent screen.
     *
     * @param string $app
     * @return string
     */
    public static function maker(string $app): string {
        return self::APPS[$app]['maker'] ?? '';
    }

    /**
     * The connector address learners paste into their AI app.
     *
     * @return string Empty until the admin sets it.
     */
    public static function connector_url(): string {
        $url = trim((string) get_config('local_lmslabs_coach', 'connectorurl'));
        return clean_param($url, PARAM_URL) === $url && strpos($url, 'https://') === 0 ? $url : '';
    }

    /**
     * The learner's connected apps: one row per app (an app that signed in several times shows once), with when it
     * was first connected and last used.
     *
     * @param int $userid
     * @return array Rows with key, app, name, clientids, since and lastused.
     */
    public static function connections(int $userid): array {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT t.id, t.clientid, t.timecreated, c.name, c.redirecturis, c.lastused
               FROM {local_lmslabs_coach_otoken} t
          LEFT JOIN {local_lmslabs_coach_oclient} c ON c.clientid = t.clientid
              WHERE t.userid = ? AND t.revoked = 0 AND t.expires > ?
           ORDER BY t.timecreated ASC",
            [$userid, time()]
        );
        $byapp = [];
        foreach ($rows as $row) {
            $app = $row->redirecturis !== null ? self::app_for_client($row) : 'other';
            $name = self::name($app, (string) $row->name);
            $key = substr(sha1($app . '|' . $name), 0, 16);
            if (!isset($byapp[$key])) {
                $byapp[$key] = ['key' => $key, 'app' => $app, 'name' => $name, 'clientids' => [],
                    'since' => (int) $row->timecreated, 'lastused' => 0];
            }
            if (!in_array($row->clientid, $byapp[$key]['clientids'], true)) {
                $byapp[$key]['clientids'][] = $row->clientid;
            }
            $byapp[$key]['lastused'] = max($byapp[$key]['lastused'], (int) $row->lastused);
        }
        return array_values($byapp);
    }

    /**
     * Disconnect one app as the learner sees it in their list, however many times it signed in.
     *
     * @param int $userid
     * @param string $key The row key from connections().
     * @return int Tokens revoked.
     */
    public static function disconnect_app(int $userid, string $key): int {
        $count = 0;
        foreach (self::connections($userid) as $connection) {
            if ($connection['key'] === $key) {
                foreach ($connection['clientids'] as $clientid) {
                    $count += self::disconnect($userid, $clientid);
                }
            }
        }
        return $count;
    }

    /**
     * Disconnect one app: revoke its refresh tokens and delete the access tokens it minted.
     *
     * @param int $userid
     * @param string $clientid
     * @return int Tokens revoked.
     */
    public static function disconnect(int $userid, string $clientid): int {
        global $DB;
        $tokens = $DB->get_records('local_lmslabs_coach_otoken', ['userid' => $userid, 'clientid' => $clientid,
            'revoked' => 0]);
        foreach ($tokens as $token) {
            $DB->set_field('local_lmslabs_coach_otoken', 'revoked', 1, ['id' => $token->id]);
            if ($token->externaltokenid) {
                $DB->delete_records('external_tokens', ['id' => $token->externaltokenid, 'userid' => $userid]);
            }
        }
        return count($tokens);
    }
}
