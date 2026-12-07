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
 * Connects the site to the LMS Labs coach services at lms-labs.com/coach after the one-time unlock.
 *
 *   POST https://lms-labs.com/coach/v1/register
 *        {siteId, apiKey, host, name, accent, timezone, nudgeToken?}
 *        → {ok, slug, connectorUrl, eventsUrl, webhookSecret, licenceKey}
 *        401 {error: "bad_credentials"}, 402 {error: "not_unlocked"}
 *
 * The answer sets the plan key, the "Use your own AI" connector address and the nudge worker's address and secret.
 * Nudges also need a web service token for a service account with local/lmslabs_coach:nudge, which the admin makes
 * and enters as "Nudge service token"; it is sent only when set.
 * Registering again while the unlock stands renews the key (same licence id), so the daily task calls it when the
 * key has less than 30 days left. The Site ID and API key go only to the fixed lms-labs.com host.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class cloud {
    /** @var string The coach services, on the fixed LMS Labs host. */
    public const BASE = 'https://lms-labs.com/coach';

    /** @var string Registration route. */
    public const REGISTER = '/v1/register';

    /** @var int Renew the key when fewer days than this are left. */
    public const RENEW_DAYS = 30;

    /** @var string Host earlier releases used for the services (never deployed), moved on upgrade. */
    public const OLD_HOST = 'https://coach.lms-labs.com';

    /**
     * Default AI credits gateway.
     *
     * @return string
     */
    public static function gateway_url(): string {
        return self::BASE . '/gateway';
    }

    /**
     * Default usage reporting address.
     *
     * @return string
     */
    public static function usage_url(): string {
        return self::BASE . '/v1/licence/usage';
    }

    /**
     * The last registration result for the settings page: time, slug, error.
     *
     * @return array
     */
    public static function state(): array {
        $s = json_decode((string) get_config('local_lmslabs_coach', 'cloudstate'), true);
        return is_array($s) ? $s : [];
    }

    /**
     * Registers (or renews) the site with the coach services.
     *
     * @return array ['ok' => bool, 'error' => string] error: nocredentials, notunlocked, badcredentials, badkey,
     *               or an HTTP description
     */
    public static function register(): array {
        global $CFG, $SITE;
        $creds = unlock::creds();
        if (!$creds) {
            return self::fail('nocredentials');
        }
        $host = strtolower((string) parse_url($CFG->wwwroot, PHP_URL_HOST));
        $accent = (string) get_config('local_lmslabs_coach', 'accent');
        [$status, $data] = unlock::request('POST', self::BASE . self::REGISTER, [
            'siteId' => $creds['siteid'], 'apiKey' => $creds['apikey'], 'host' => $host,
            'name' => \core_text::substr(format_string($SITE->fullname), 0, 120),
            'accent' => preg_match('/^#[0-9a-fA-F]{6}$/', $accent) ? $accent : '#4f46e5',
            'timezone' => \core_date::get_server_timezone(),
        ] + (($t = trim((string) get_config('local_lmslabs_coach', 'nudgetoken'))) !== '' ? ['nudgeToken' => $t] : []), 30);
        $code = strtolower((string) ($data['error'] ?? ''));
        if ($status === 402 || $code === 'not_unlocked') {
            return self::fail('notunlocked');
        }
        if ($status === 401 || $code === 'bad_credentials') {
            return self::fail('badcredentials');
        }
        if ($status !== 200 || empty($data['ok']) || empty($data['licenceKey'])) {
            return self::fail(unlock::error($status, $data));
        }
        if (!\local_lmslabs_coach\licensing\subscription::install((string) $data['licenceKey'])) {
            return self::fail('badkey');
        }
        $connector = clean_param((string) ($data['connectorUrl'] ?? ''), PARAM_URL);
        if (str_starts_with($connector, 'https://')) {
            set_config('connectorurl', $connector, 'local_lmslabs_coach');
        }
        $events = clean_param((string) ($data['eventsUrl'] ?? ''), PARAM_URL);
        if (!empty($data['webhookSecret']) && str_starts_with($events, self::BASE . '/')) {
            set_config(
                'webhooksecret',
                clean_param((string) $data['webhookSecret'], PARAM_ALPHANUMEXT),
                'local_lmslabs_coach'
            );
            set_config('webhookurl', $events, 'local_lmslabs_coach');
        }
        set_config(
            'cloudstate',
            json_encode(['time' => time(),
            'slug' => clean_param((string) ($data['slug'] ?? ''), PARAM_ALPHANUMEXT), 'error' => '']),
            'local_lmslabs_coach'
        );
        \local_lmslabs_coach\licensing\licence::reset_cache();
        return ['ok' => true, 'error' => ''];
    }

    /**
     * Whether the installed key came from the coach services and is due for renewal.
     *
     * @param int|null $now
     * @return bool
     */
    public static function renewal_due(?int $now = null): bool {
        $now = $now ?? time();
        if (empty(self::state()['slug'])) {
            return false;
        }
        $key = trim((string) get_config('local_lmslabs_coach', 'licencekey'));
        $payload = $key !== '' ? \local_lmslabs_coach\licensing\licence::verify($key) : null;
        return !$payload || (int) ($payload['exp'] ?? 0) < $now + self::RENEW_DAYS * DAYSECS;
    }

    /**
     * Records a failed registration and returns it.
     *
     * @param string $error
     * @return array
     */
    protected static function fail(string $error): array {
        $state = self::state();
        $state['error'] = $error;
        $state['errortime'] = time();
        set_config('cloudstate', json_encode($state), 'local_lmslabs_coach');
        return ['ok' => false, 'error' => $error];
    }
}
