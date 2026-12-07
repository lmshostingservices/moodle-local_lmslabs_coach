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
 * Licence keys: signed by LMS Labs (Ed25519), bound to the site's host, verified offline.
 *
 * A key is base64url(json payload) + "." + base64url(signature). Payload fields:
 * v, id, site (host), plan, learners (0 = plan default), aicredits (bool), exp (unix time), iat, and for
 * Bring your own AI subscriptions: byok (bool), products (Frankenstyle components, or "*"), sub (Stripe
 * subscription id) and term ("year"). Subscription keys keep working for plans::BYOK_GRACE_DAYS after exp, so a
 * late renewal never cuts learners off; the daily check (subscription::check) installs the renewed key.
 * With no key, a site runs the free 30-day pilot (25 learners, one course), which includes Bring your own AI.
 * The contract is docs/licensing-api.md.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class licence {
    /**
     * Licence signing public key (raw Ed25519, base64): the LMS Labs production key, shared with AI Grader
     * Central Config. The licence server at lms-labs.com/licence made it and keeps the private half; it never
     * enters a repo.
     */
    const PUBLIC_KEY = 'rgpoCOfDQ8FVFOSbs4yeq5U1L4krYixb4Q/8FHinTIw=';

    /** @var string This plugin, as named in a key's products list. */
    const COMPONENT = 'local_lmslabs_coach';

    /** @var array|null Status for this request. */
    protected static $cache = null;

    /** @var string|null Public key used instead of PUBLIC_KEY, in unit tests only. */
    protected static $testkey = null;

    /**
     * Verify keys with another public key. Unit tests only, so they can sign their own keys.
     *
     * @param string|null $publickey Raw Ed25519 public key, base64; null to go back to PUBLIC_KEY.
     * @return void
     */
    public static function set_test_public_key(?string $publickey): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('Test keys are for unit tests only.');
        }
        self::$testkey = $publickey;
        self::$cache = null;
    }

    /**
     * Decode and verify a key.
     *
     * @param string $key
     * @param string|null $publickey Override, for tests.
     * @return array|null Payload, or null if the signature does not verify.
     */
    public static function verify(string $key, ?string $publickey = null): ?array {
        $key = trim($key);
        if (substr_count($key, '.') !== 1 || !function_exists('sodium_crypto_sign_verify_detached')) {
            return null;
        }
        [$body, $sig] = explode('.', $key);
        $payload = self::b64decode($body);
        $signature = self::b64decode($sig);
        $pk = base64_decode($publickey ?? self::$testkey ?? self::PUBLIC_KEY, true);
        if (
            $payload === false || $signature === false || $pk === false
                || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES || strlen($pk) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
        ) {
            return null;
        }
        if (!sodium_crypto_sign_verify_detached($signature, $payload, $pk)) {
            return null;
        }
        $data = json_decode($payload, true);
        return is_array($data) ? $data : null;
    }

    /**
     * The site's licence status.
     *
     * @param int|null $now
     * @return array plan, valid, reason, features, learners, courses, aicredits, expires, active, overage, pilot,
     *     byok (may use its own AI), byokuntil, subscription, grace (past exp, inside the grace period), remote (state)
     */
    public static function status(?int $now = null): array {
        if ($now === null && self::$cache !== null && (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST)) {
            return self::$cache;
        }
        $result = self::compute_status($now);
        if ($now === null) {
            self::$cache = $result;
        }
        return $result;
    }

    /**
     * Work out the status.
     *
     * @param int|null $now
     * @return array
     */
    protected static function compute_status(?int $now = null): array {
        global $CFG;
        $now = $now ?? time();
        $key = (string) get_config('local_lmslabs_coach', 'licencekey');
        $host = parse_url($CFG->wwwroot, PHP_URL_HOST);
        $active = self::active_learners($now);

        if ($key === '') {
            $installed = (int) get_config('local_lmslabs_coach', 'pilotstart') ?: $now;
            $expires = $installed + plans::PILOT_DAYS * DAYSECS;
            $plan = plans::PLANS['pilot'];
            return self::shape(
                'pilot',
                $expires > $now,
                $expires > $now ? '' : 'pilotended',
                $plan['learners'],
                $plan['courses'],
                false,
                $expires,
                $active,
                true,
                // The pilot is a free trial of everything the coach does with AI, so it includes Bring your own AI.
                ['byok' => $expires > $now, 'byokuntil' => $expires]
            );
        }

        $payload = self::verify($key);
        if (!$payload || empty($payload['plan']) || !isset(plans::PLANS[$payload['plan']])) {
            return self::shape('none', false, 'invalid', 0, 0, false, 0, $active, false);
        }
        $plan = plans::PLANS[$payload['plan']];
        $learners = !empty($payload['learners']) ? (int) $payload['learners'] : $plan['learners'];
        $exp = (int) ($payload['exp'] ?? 0);
        $subscription = !empty($payload['sub']);
        // Subscription keys carry on through the grace period; the licence server may end it sooner.
        $until = $exp ? ($subscription ? $exp + plans::BYOK_GRACE_DAYS * DAYSECS : $exp) : 0;
        $remote = subscription::remote_for_current_key();
        if (
            $remote && $exp && in_array($remote['state'] ?? '', ['cancelled', 'expired', 'revoked'], true)
                && !empty($remote['graceuntil'])
        ) {
            $until = min($until, (int) $remote['graceuntil']);
        }
        $reason = '';
        if (!empty($payload['site']) && strcasecmp($payload['site'], (string) $host) !== 0) {
            $reason = 'wrongsite';
        } else if ($remote && ($remote['state'] ?? '') === 'revoked') {
            $reason = 'revoked';
        } else if ($until && $until <= $now) {
            $reason = 'expired';
        }
        $products = $payload['products'] ?? [self::COMPONENT];
        // Keys from before Bring your own AI (no byok field at all) keep the own-AI access they always had. Every key
        // issued since states byok explicitly.
        $byokflag = array_key_exists('byok', $payload) ? !empty($payload['byok']) : true;
        $byok = $reason === '' && $byokflag && is_array($products)
            && (in_array('*', $products, true) || in_array(self::COMPONENT, $products, true));
        return self::shape(
            $payload['plan'],
            $reason === '',
            $reason,
            $learners,
            $plan['courses'],
            !empty($payload['aicredits']),
            $exp,
            $active,
            false,
            [
                'byok' => $byok,
                'byokuntil' => $byok ? $until : 0,
                'subscription' => $subscription,
                'grace' => $reason === '' && $exp && $exp < $now,
                'remote' => $remote['state'] ?? '',
            ]
        );
    }

    /**
     * May the site use its own AI provider (Moodle's AI subsystem, or a key set in this plugin)? Needs the free pilot
     * or a licence with a Bring your own AI subscription. Without it the coach falls back to LMS Labs AI credits, if
     * the licence has them, or to its views that need no AI.
     *
     * @return bool
     */
    public static function byok_allowed(): bool {
        $status = self::status();
        return $status['valid'] && $status['byok'];
    }

    /**
     * Forget the cached status, after the key or the licence server's answer changes.
     *
     * @return void
     */
    public static function reset_cache(): void {
        self::$cache = null;
    }

    /**
     * Does the site's plan include a feature? Invalid or expired licences fall back to nothing.
     *
     * @param string $feature
     * @return bool
     */
    public static function has(string $feature): bool {
        $status = self::status();
        return $status['valid'] && in_array($feature, $status['features'], true);
    }

    /**
     * Throw if the plan lacks a feature.
     *
     * @param string $feature
     * @return void
     */
    public static function require_feature(string $feature): void {
        if (!self::has($feature)) {
            throw new \moodle_exception('featurenotinplan', 'local_lmslabs_coach', '', self::feature_name($feature));
        }
    }

    /**
     * A plan feature in words people understand, for "your plan doesn't include" messages.
     *
     * @param string $feature
     * @return string
     */
    public static function feature_name(string $feature): string {
        $sm = get_string_manager();
        return $sm->string_exists('feature_' . $feature, 'local_lmslabs_coach')
            ? get_string('feature_' . $feature, 'local_lmslabs_coach') : $feature;
    }

    /**
     * Pilot sites are limited to one course: the first one the coach is used in.
     *
     * @param int $courseid
     * @return bool
     */
    public static function course_allowed(int $courseid): bool {
        $status = self::status();
        if (!$status['valid']) {
            return false;
        }
        if ($status['courses'] === 0) {
            return true;
        }
        // The pilot course is chosen by an admin on the settings page, never by whichever learner arrives first.
        return (int) get_config('local_lmslabs_coach', 'pilotcourseid') === $courseid;
    }

    /**
     * Active learners this calendar month: anyone who used the coach. Customers pay for use, not enrolments.
     *
     * @param int $now
     * @return int
     */
    public static function active_learners(int $now): int {
        global $DB;
        $monthstart = mktime(0, 0, 0, (int) date('n', $now), 1, (int) date('Y', $now));
        $cache = \cache::make_from_params(\cache_store::MODE_APPLICATION, 'local_lmslabs_coach', 'activelearners');
        $cached = $cache->get('count');
        if ($cached && $cached['month'] === $monthstart && $cached['time'] > $now - HOURSECS) {
            return (int) $cached['count'];
        }
        $count = seats::count($now);
        $cache->set('count', ['month' => $monthstart, 'time' => $now, 'count' => $count]);
        return $count;
    }

    /**
     * Shape a status array.
     *
     * @param string $plan Plan id.
     * @param bool $valid Whether the licence is usable.
     * @param string $reason Why not, when it isn't.
     * @param int $learners Seats on the licence.
     * @param int $courses Course limit, 0 for none.
     * @param bool $aicredits Whether AI credits are included.
     * @param int $expires Expiry time, 0 for none.
     * @param int $active Active learners this month.
     * @param bool $pilot Whether this is the free pilot.
     * @param array $byok byok, byokuntil, subscription, grace, remote.
     * @return array
     */
    protected static function shape(
        string $plan,
        bool $valid,
        string $reason,
        int $learners,
        int $courses,
        bool $aicredits,
        int $expires,
        int $active,
        bool $pilot,
        array $byok = []
    ): array {
        return $byok + ['byok' => false, 'byokuntil' => 0, 'subscription' => false, 'grace' => false, 'remote' => ''] + [
            'plan' => $plan,
            'valid' => $valid,
            'reason' => $reason,
            'features' => $valid ? plans::features($plan) : [],
            'learners' => $learners,
            'courses' => $courses,
            'aicredits' => $aicredits,
            'expires' => $expires,
            'active' => $active,
            'overage' => $learners > 0 ? max(0, $active - $learners) : 0,
            'pilot' => $pilot,
        ];
    }

    /**
     * Base64url decode.
     *
     * @param string $s
     * @return string|false
     */
    protected static function b64decode(string $s) {
        $s = strtr($s, '-_', '+/');
        $pad = strlen($s) % 4;
        if ($pad) {
            $s .= str_repeat('=', 4 - $pad);
        }
        return base64_decode($s, true);
    }
}
