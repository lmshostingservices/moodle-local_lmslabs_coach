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

namespace local_lmslabs_coach\oauth;

use local_lmslabs_coach\local\compat;

/**
 * A small OAuth 2.1 authorisation server so each learner signs in to Moodle from Claude once.
 *
 * Public clients with PKCE (S256) only. The access token is a short-lived Moodle web service token for the
 * Completion Coach service, so every call runs with the learner's own permissions. Refresh tokens rotate.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class server {
    /** @var int Authorisation code lifetime. */
    const CODE_TTL = 300;
    /** @var int Access token lifetime. */
    const ACCESS_TTL = HOURSECS;
    /** @var int Refresh token lifetime. */
    const REFRESH_TTL = 30 * DAYSECS;
    /** Client registrations allowed per address per hour. */
    const REGISTER_PER_IP_HOUR = 10;
    /** Client registrations allowed site-wide per hour. */
    const REGISTER_PER_SITE_HOUR = 200;
    /** Clients with no token issued for this long are removed. */
    const CLIENT_IDLE = 30 * DAYSECS;

    /**
     * Dynamic client registration (RFC 7591).
     *
     * @param array $request
     * @return array
     * @throws oauth_exception
     */
    public static function register_client(array $request): array {
        global $DB;
        $uris = $request['redirect_uris'] ?? [];
        if (!is_array($uris) || !$uris) {
            throw new oauth_exception('invalid_redirect_uri', 'redirect_uris is required');
        }
        foreach ($uris as $uri) {
            if (!self::redirect_allowed((string) $uri)) {
                throw new oauth_exception('invalid_redirect_uri', 'Redirect URI not allowed: ' . $uri);
            }
        }
        // Registration is open by design (RFC 7591), so limit it per address and site-wide.
        $ip = \core_text::substr(getremoteaddr(), 0, 45);
        $hour = time() - HOURSECS;
        if (
            $DB->count_records_select('local_lmslabs_coach_oclient', 'ip = ? AND timecreated > ?', [$ip, $hour])
                    >= self::REGISTER_PER_IP_HOUR
                || $DB->count_records_select('local_lmslabs_coach_oclient', 'timecreated > ?', [$hour])
                    >= self::REGISTER_PER_SITE_HOUR
        ) {
            throw new oauth_exception('temporarily_unavailable', 'Too many registrations, try again later', 429);
        }
        $clientid = 'lmc_' . bin2hex(random_bytes(16));
        $name = clean_param($request['client_name'] ?? 'MCP client', PARAM_TEXT) ?: 'MCP client';
        $DB->insert_record('local_lmslabs_coach_oclient', (object) [
            'clientid' => $clientid,
            'name' => \core_text::substr($name, 0, 255),
            'redirecturis' => json_encode(array_values($uris)),
            'ip' => $ip,
            'lastused' => 0,
            'timecreated' => time(),
        ]);
        return [
            'client_id' => $clientid,
            'client_name' => $name,
            'redirect_uris' => array_values($uris),
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'client_id_issued_at' => time(),
        ];
    }

    /**
     * Validate an authorisation request before showing consent.
     *
     * @param array $params
     * @return \stdClass The client.
     * @throws oauth_exception
     */
    public static function validate_authorize(array $params): \stdClass {
        global $DB;
        if (($params['response_type'] ?? '') !== 'code') {
            throw new oauth_exception('unsupported_response_type', 'Only the code flow is supported');
        }
        $client = $DB->get_record('local_lmslabs_coach_oclient', ['clientid' => (string) ($params['client_id'] ?? '')]);
        if (!$client) {
            throw new oauth_exception('invalid_client', 'Unknown client');
        }
        if (!in_array((string) ($params['redirect_uri'] ?? ''), json_decode($client->redirecturis, true), true)) {
            throw new oauth_exception('invalid_request', 'redirect_uri does not match the registered value');
        }
        // Checked again here, not only at registration: the admin may have switched this app off since.
        if (!self::redirect_allowed((string) $params['redirect_uri'])) {
            throw new oauth_exception('access_denied', 'Your organisation does not allow this AI app');
        }
        if (
            ($params['code_challenge_method'] ?? '') !== 'S256' || !preg_match(
                '/^[A-Za-z0-9_-]{43,128}$/',
                (string) ($params['code_challenge'] ?? '')
            )
        ) {
            throw new oauth_exception('invalid_request', 'PKCE with S256 is required');
        }
        return $client;
    }

    /**
     * Issue an authorisation code once the learner has agreed.
     *
     * @param array $params Validated authorise params.
     * @param int $userid
     * @return string The code.
     */
    public static function create_code(array $params, int $userid): string {
        global $DB;
        $code = bin2hex(random_bytes(32));
        $DB->insert_record('local_lmslabs_coach_ocode', (object) [
            'codehash' => hash('sha256', $code),
            'clientid' => $params['client_id'],
            'userid' => $userid,
            'redirecturi' => $params['redirect_uri'],
            'codechallenge' => $params['code_challenge'],
            'resourceuri' => \core_text::substr((string) ($params['resource'] ?? ''), 0, 1333),
            'expires' => time() + self::CODE_TTL,
        ]);
        return $code;
    }

    /**
     * Token endpoint.
     *
     * @param array $request
     * @return array
     * @throws oauth_exception
     */
    public static function token(array $request): array {
        $grant = $request['grant_type'] ?? '';
        if ($grant === 'authorization_code') {
            return self::exchange_code($request);
        }
        if ($grant === 'refresh_token') {
            return self::refresh($request);
        }
        throw new oauth_exception('unsupported_grant_type', 'Unsupported grant type');
    }

    /**
     * Exchange a code (with the PKCE verifier) for tokens. Codes are single use.
     *
     * @param array $request
     * @return array
     * @throws oauth_exception
     */
    protected static function exchange_code(array $request): array {
        global $DB;
        $code = (string) ($request['code'] ?? '');
        $record = $DB->get_record('local_lmslabs_coach_ocode', ['codehash' => hash('sha256', $code)]);
        if (!$record) {
            throw new oauth_exception('invalid_grant', 'Unknown or used code');
        }
        // Single use, even under parallel requests: claim the code with a conditional update before deleting it.
        $marker = 'used:' . bin2hex(random_bytes(16));
        $DB->execute(
            'UPDATE {local_lmslabs_coach_ocode} SET codehash = ? WHERE id = ? AND codehash = ?',
            [$marker, $record->id, $record->codehash]
        );
        $claimed = $DB->get_field('local_lmslabs_coach_ocode', 'codehash', ['id' => $record->id]) === $marker;
        $DB->delete_records('local_lmslabs_coach_ocode', ['id' => $record->id]);
        if (!$claimed) {
            throw new oauth_exception('invalid_grant', 'Unknown or used code');
        }
        if ($record->expires < time()) {
            throw new oauth_exception('invalid_grant', 'Code expired');
        }
        if ($record->clientid !== ($request['client_id'] ?? '') || $record->redirecturi !== ($request['redirect_uri'] ?? '')) {
            throw new oauth_exception('invalid_grant', 'Client or redirect_uri mismatch');
        }
        if (!self::verify_pkce((string) ($request['code_verifier'] ?? ''), $record->codechallenge)) {
            throw new oauth_exception('invalid_grant', 'PKCE verification failed');
        }
        return self::issue((int) $record->userid, $record->clientid);
    }

    /**
     * Rotate a refresh token.
     *
     * @param array $request
     * @return array
     * @throws oauth_exception
     */
    protected static function refresh(array $request): array {
        global $DB;
        $record = $DB->get_record(
            'local_lmslabs_coach_otoken',
            ['refreshhash' => hash('sha256', (string) ($request['refresh_token'] ?? ''))]
        );
        if (!$record || $record->revoked || $record->expires < time()) {
            throw new oauth_exception('invalid_grant', 'Refresh token invalid or expired');
        }
        if (!empty($request['client_id']) && $request['client_id'] !== $record->clientid) {
            throw new oauth_exception('invalid_grant', 'Client mismatch');
        }
        // An app the admin has switched off since it connected can't renew its access.
        $client = $DB->get_record('local_lmslabs_coach_oclient', ['clientid' => $record->clientid]);
        $uris = $client ? (json_decode($client->redirecturis, true) ?: []) : [];
        if (!$uris || !self::redirect_allowed((string) $uris[0])) {
            throw new oauth_exception('invalid_grant', 'Your organisation no longer allows this AI app');
        }
        // Claim the refresh token atomically: only one of two parallel refreshes can swap in its own marker.
        $marker = 'used:' . bin2hex(random_bytes(16));
        $DB->execute('UPDATE {local_lmslabs_coach_otoken} SET revoked = 1, refreshhash = ? WHERE id = ? AND revoked = 0
            AND refreshhash = ?', [$marker, $record->id, $record->refreshhash]);
        if ($DB->get_field('local_lmslabs_coach_otoken', 'refreshhash', ['id' => $record->id]) !== $marker) {
            throw new oauth_exception('invalid_grant', 'Refresh token already used');
        }
        if ($record->externaltokenid) {
            $DB->delete_records('external_tokens', ['id' => $record->externaltokenid]);
        }
        return self::issue((int) $record->userid, $record->clientid);
    }

    /**
     * Mint an access token (web service token) and a refresh token.
     *
     * @param int $userid
     * @param string $clientid
     * @return array
     * @throws oauth_exception
     */
    protected static function issue(int $userid, string $clientid): array {
        global $DB;
        $user = \core_user::get_user($userid);
        if (!$user || $user->deleted || $user->suspended) {
            throw new oauth_exception('invalid_grant', 'User is not active');
        }
        $token = compat::generate_token($userid, time() + self::ACCESS_TTL);
        \local_lmslabs_coach\local\setup::grant_ws($userid);
        $DB->set_field('local_lmslabs_coach_oclient', 'lastused', time(), ['clientid' => $clientid]);
        $refresh = bin2hex(random_bytes(32));
        $DB->insert_record('local_lmslabs_coach_otoken', (object) [
            'refreshhash' => hash('sha256', $refresh),
            'clientid' => $clientid,
            'userid' => $userid,
            'externaltokenid' => $token->id,
            'expires' => time() + self::REFRESH_TTL,
            'revoked' => 0,
            'timecreated' => time(),
        ]);
        return [
            'access_token' => $token->token,
            'token_type' => 'Bearer',
            'expires_in' => self::ACCESS_TTL,
            'refresh_token' => $refresh,
            'scope' => 'coach',
        ];
    }

    /**
     * Revoke every coach token a user holds (from their profile, or by an admin).
     *
     * @param int $userid
     * @return int Number revoked.
     */
    public static function revoke_user(int $userid): int {
        global $DB;
        $tokens = $DB->get_records('local_lmslabs_coach_otoken', ['userid' => $userid, 'revoked' => 0]);
        foreach ($tokens as $token) {
            $DB->set_field('local_lmslabs_coach_otoken', 'revoked', 1, ['id' => $token->id]);
            if ($token->externaltokenid) {
                $DB->delete_records('external_tokens', ['id' => $token->externaltokenid]);
            }
        }
        \local_lmslabs_coach\local\setup::revoke_ws($userid);
        return count($tokens);
    }

    /**
     * PKCE S256 check.
     *
     * @param string $verifier
     * @param string $challenge
     * @return bool
     */
    public static function verify_pkce(string $verifier, string $challenge): bool {
        if (!preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier)) {
            return false;
        }
        $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        return hash_equals($challenge, $computed);
    }

    /**
     * Redirect URIs must be https on an allowed host, or loopback for desktop clients.
     *
     * @param string $uri
     * @return bool
     */
    public static function redirect_allowed(string $uri): bool {
        $parts = parse_url($uri);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        $host = strtolower($parts['host']);
        if (!\local_lmslabs_coach\local\ai_apps::enabled()) {
            return false;
        }
        if (in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true)) {
            // Desktop apps listen on loopback; any local program could too, so this is an admin opt-in.
            return get_config('local_lmslabs_coach', 'oauthloopback') && in_array($parts['scheme'], ['http', 'https'], true);
        }
        if ($parts['scheme'] !== 'https') {
            return false;
        }
        // Claude and ChatGPT when the admin allows them; any other MCP app only on the admin's own host list.
        return \local_lmslabs_coach\local\ai_apps::host_allowed($host);
    }

    /**
     * Authorisation server metadata (RFC 8414). The connector serves this at its well-known path.
     *
     * @return array
     */
    public static function metadata(): array {
        global $CFG;
        $base = $CFG->wwwroot . '/local/lmslabs_coach/oauth';
        return [
            'issuer' => $base,
            'authorization_endpoint' => $base . '/authorize.php',
            'token_endpoint' => $base . '/token.php',
            'registration_endpoint' => $base . '/register.php',
            'revocation_endpoint' => $base . '/revoke.php',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => ['coach'],
        ];
    }
}
