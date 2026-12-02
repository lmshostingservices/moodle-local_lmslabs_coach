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

namespace local_lmslabs_coach\licensing;

/**
 * Talks to the LMS Labs licence server about the site's Bring your own AI subscription: the daily check (which
 * also installs renewed keys), Stripe checkout with an automatic key claim, and the Stripe billing portal.
 * Sends the site's host, plugin and Moodle versions, the AI source and this month's active learner count. Never
 * any personal data. The contract is docs/licensing-api.md.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class subscription {
    /** @var string Default licence server. */
    const DEFAULT_URL = 'https://lms-labs.com/licence';

    /** Licence server addresses from earlier releases, moved to DEFAULT_URL on upgrade. */
    const OLD_URLS = ['https://licence.lms-labs.com', 'https://licence.lms-labs.com/'];

    /** @var string[] States the licence server reports. */
    const STATES = ['pending', 'active', 'past_due', 'grace', 'cancelled', 'expired', 'revoked'];

    /**
     * The licence server's base URL, no trailing slash.
     *
     * @return string
     */
    public static function server(): string {
        return rtrim((string) get_config('local_lmslabs_coach', 'licenceurl') ?: self::DEFAULT_URL, '/');
    }

    /**
     * The site's host, as licences name it.
     *
     * @return string
     */
    public static function site(): string {
        global $CFG;
        return strtolower((string) parse_url($CFG->wwwroot, PHP_URL_HOST));
    }

    /**
     * The licence server's last answer, if any: id, state, exp, graceuntil, renews_at, cancel_at_period_end, checked.
     *
     * @return array|null
     */
    public static function remote(): ?array {
        $json = (string) get_config('local_lmslabs_coach', 'byokremote');
        $data = $json !== '' ? json_decode($json, true) : null;
        return is_array($data) ? $data : null;
    }

    /**
     * The licence server's last answer, only if it was about the key installed now.
     *
     * @return array|null
     */
    public static function remote_for_current_key(): ?array {
        $remote = self::remote();
        $key = trim((string) get_config('local_lmslabs_coach', 'licencekey'));
        $payload = $key !== '' ? licence::verify($key) : null;
        return ($remote && $payload && ($remote['id'] ?? '') === ($payload['id'] ?? null)) ? $remote : null;
    }

    /**
     * Ask the licence server how the subscription stands, store the answer, and install a renewed key if it sends one.
     * A server that can't be reached changes nothing: the key's own expiry and grace period still apply.
     *
     * @param \curl|null $curl For tests.
     * @return array|null The answer, or null when there is no key or no answer.
     */
    public static function check(?\curl $curl = null): ?array {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $key = trim((string) get_config('local_lmslabs_coach', 'licencekey'));
        $payload = $key !== '' ? licence::verify($key) : null;
        if (!$payload || empty($payload['id'])) {
            return null;
        }
        $status = licence::status();
        $client = \local_lmslabs_coach\ai\factory::client();
        $body = [
            'site' => self::site(),
            'component' => licence::COMPONENT,
            'version' => (string) get_config('local_lmslabs_coach', 'release'),
            'moodle' => (string) $CFG->release,
            'activelearners' => (int) $status['active'],
            'aisource' => $client ? $client->source() : 'none',
        ];
        $answer = self::call('/v1/licence/check', $body, $key, $curl);
        if (!$answer || !in_array($answer['state'] ?? '', self::STATES, true)) {
            return null;
        }
        $stored = ['id' => (string) $payload['id'], 'checked' => time()];
        foreach (['state', 'exp', 'graceuntil', 'renews_at', 'cancel_at_period_end'] as $field) {
            $stored[$field] = $answer[$field] ?? null;
        }
        set_config('byokremote', json_encode($stored), 'local_lmslabs_coach');
        if (!empty($answer['key']) && is_string($answer['key'])) {
            self::install((string) $answer['key']);
        }
        licence::reset_cache();
        return $stored;
    }

    /**
     * Install a key the licence server sent, if it is genuinely for this site.
     *
     * @param string $key
     * @return bool Whether it was installed.
     */
    public static function install(string $key): bool {
        $payload = licence::verify($key);
        if (!$payload || strcasecmp((string) ($payload['site'] ?? ''), self::site()) !== 0) {
            return false;
        }
        set_config('licencekey', trim($key), 'local_lmslabs_coach');
        licence::reset_cache();
        return true;
    }

    /**
     * Where to send an admin to subscribe. Makes a fresh claim secret, so the key can be fetched without pasting.
     *
     * @param string $tier One of plans::BYOK_TIERS.
     * @param string $product coach, or all for every LMS Labs plugin.
     * @return \moodle_url
     */
    public static function checkout_url(string $tier, string $product = 'coach'): \moodle_url {
        $secret = bin2hex(random_bytes(32));
        set_config('byokclaim', $secret, 'local_lmslabs_coach');
        return new \moodle_url(self::server() . '/v1/checkout', [
            'site' => self::site(),
            'product' => $product === 'all' ? 'all' : 'coach',
            'tier' => in_array($tier, plans::BYOK_TIERS, true) ? $tier : 'pro',
            'claim' => hash('sha256', $secret),
            'return' => (new \moodle_url('/local/lmslabs_coach/byok.php', ['action' => 'return']))->out(false),
        ]);
    }

    /**
     * After checkout: fetch the new key with the claim secret and install it. The secret is used up on success.
     *
     * @param \curl|null $curl For tests.
     * @return bool Whether a key was installed.
     */
    public static function claim(?\curl $curl = null): bool {
        $secret = (string) get_config('local_lmslabs_coach', 'byokclaim');
        if ($secret === '') {
            return false;
        }
        $answer = self::call('/v1/licence/claim', ['site' => self::site(), 'secret' => $secret], null, $curl);
        if (!$answer || empty($answer['key']) || !self::install((string) $answer['key'])) {
            return false;
        }
        unset_config('byokclaim', 'local_lmslabs_coach');
        self::check($curl);
        return true;
    }

    /**
     * A Stripe billing portal link for the subscription (change card, download invoices, cancel).
     *
     * @param \curl|null $curl For tests.
     * @return string|null
     */
    public static function portal_url(?\curl $curl = null): ?string {
        $key = trim((string) get_config('local_lmslabs_coach', 'licencekey'));
        if ($key === '') {
            return null;
        }
        $return = (new \moodle_url('/local/lmslabs_coach/byok.php'))->out(false);
        $answer = self::call('/v1/licence/portal', ['return' => $return], $key, $curl);
        $url = $answer['url'] ?? '';
        return is_string($url) && strpos($url, 'https://') === 0 ? $url : null;
    }

    /**
     * POST JSON to the licence server.
     *
     * @param string $path
     * @param array $body
     * @param string|null $key Licence key to authenticate with.
     * @param \curl|null $curl
     * @return array|null Decoded answer on a 2xx, else null.
     */
    protected static function call(string $path, array $body, ?string $key, ?\curl $curl): ?array {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $curl = $curl ?? new \curl();
        $headers = ['Content-Type: application/json', 'Accept: application/json', 'X-LMSLabs-Site: ' . self::site()];
        if ($key !== null) {
            $headers[] = 'Authorization: Bearer ' . $key;
        }
        $curl->setHeader($headers);
        $response = $curl->post(self::server() . $path, json_encode($body), ['CURLOPT_TIMEOUT' => 10]);
        // Mocked responses in unit tests carry no HTTP code; real ones always do.
        $code = (int) ($curl->get_info()['http_code'] ?? 0);
        if ($curl->get_errno() || ($code !== 0 && ($code < 200 || $code >= 300))) {
            return null;
        }
        $data = json_decode((string) $response, true);
        return is_array($data) ? $data : null;
    }
}
