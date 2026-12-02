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

namespace local_lmslabs_coach;

use local_lmslabs_coach\oauth\server;
use local_lmslabs_coach\oauth\oauth_exception;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\oauth\server::class)]
/**
 * OAuth for the Claude connector: registration, PKCE, single-use codes and refresh rotation.
 *
 * @package    local_lmslabs_coach
 * @category   test
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_lmslabs_coach\oauth\server
 */
final class oauth_test extends \advanced_testcase {
    /** @var string */
    const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('oauthredirecthosts', 'claude.ai,*.claude.com', 'local_lmslabs_coach');
        set_config('oauthloopback', 0, 'local_lmslabs_coach');
    }

    /**
     * Register a client and get a code for a new user.
     *
     * @return array [client id, code, verifier, user]
     */
    protected function code(): array {
        $client = server::register_client(['redirect_uris' => [self::REDIRECT], 'client_name' => 'Claude']);
        $verifier = str_repeat('v', 50);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $params = ['response_type' => 'code', 'client_id' => $client['client_id'], 'redirect_uri' => self::REDIRECT,
            'code_challenge' => $challenge, 'code_challenge_method' => 'S256'];
        server::validate_authorize($params);
        $user = $this->getDataGenerator()->create_user();
        return [$client['client_id'], server::create_code($params, $user->id), $verifier, $user];
    }

    public function test_redirects(): void {
        $this->assertTrue(server::redirect_allowed(self::REDIRECT));
        $this->assertTrue(server::redirect_allowed('https://app.claude.com/cb'));
        $this->assertFalse(server::redirect_allowed('http://claude.ai/cb'));
        $this->assertFalse(server::redirect_allowed('https://claude.ai.evil.com/cb'));
        $this->assertFalse(server::redirect_allowed('https://evilclaude.com/cb'));
        $this->assertFalse(server::redirect_allowed('http://127.0.0.1:3000/cb'));
        set_config('oauthloopback', 1, 'local_lmslabs_coach');
        $this->assertTrue(server::redirect_allowed('http://127.0.0.1:3000/cb'));
    }

    public function test_pkce(): void {
        $verifier = str_repeat('a', 43);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $this->assertTrue(server::verify_pkce($verifier, $challenge));
        $this->assertFalse(server::verify_pkce(str_repeat('b', 43), $challenge));
        $this->assertFalse(server::verify_pkce('short', $challenge));
    }

    public function test_plain_pkce_is_refused(): void {
        $client = server::register_client(['redirect_uris' => [self::REDIRECT]]);
        $this->expectException(oauth_exception::class);
        server::validate_authorize(['response_type' => 'code', 'client_id' => $client['client_id'],
            'redirect_uri' => self::REDIRECT, 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'plain']);
    }

    public function test_code_is_single_use_and_refresh_rotates(): void {
        [$clientid, $code, $verifier] = $this->code();
        $request = ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $clientid,
            'redirect_uri' => self::REDIRECT, 'code_verifier' => $verifier];
        $tokens = server::token($request);
        $this->assertSame('Bearer', $tokens['token_type']);
        try {
            server::token($request);
            $this->fail('A code worked twice');
        } catch (oauth_exception $e) {
            $this->assertSame('invalid_grant', $e->error);
        }

        $refresh = ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $clientid];
        $next = server::token($refresh);
        $this->assertNotSame($tokens['refresh_token'], $next['refresh_token']);
        $this->expectException(oauth_exception::class);
        server::token($refresh);
    }

    public function test_wrong_verifier_burns_the_code(): void {
        [$clientid, $code, $verifier] = $this->code();
        $request = ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $clientid,
            'redirect_uri' => self::REDIRECT, 'code_verifier' => str_repeat('x', 50)];
        try {
            server::token($request);
            $this->fail('Wrong verifier accepted');
        } catch (oauth_exception $e) {
            $this->assertSame('invalid_grant', $e->error);
        }
        $this->expectException(oauth_exception::class);
        server::token(['code_verifier' => $verifier] + $request);
    }

    public function test_revoke_user(): void {
        [$clientid, $code, $verifier, $user] = $this->code();
        $tokens = server::token(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $clientid,
            'redirect_uri' => self::REDIRECT, 'code_verifier' => $verifier]);
        $this->assertSame(1, server::revoke_user($user->id));
        $this->expectException(oauth_exception::class);
        server::token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']]);
    }

    public function test_registration_is_rate_limited(): void {
        for ($i = 0; $i < server::REGISTER_PER_IP_HOUR; $i++) {
            server::register_client(['redirect_uris' => [self::REDIRECT]]);
        }
        try {
            server::register_client(['redirect_uris' => [self::REDIRECT]]);
            $this->fail('No limit');
        } catch (oauth_exception $e) {
            $this->assertSame(429, $e->status);
        }
    }
}
