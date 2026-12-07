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

use local_lmslabs_coach\licensing\licence;
use local_lmslabs_coach\licensing\subscription;
use local_lmslabs_coach\local\cloud;
use local_lmslabs_coach\local\unlock;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\local\cloud::class)]
/**
 * Connecting to the LMS Labs coach services, with a mocked lms-labs.com: nothing goes to the network.
 *
 * @package    local_lmslabs_coach
 * @category   test
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_lmslabs_coach\local\cloud
 */
final class cloud_test extends \advanced_testcase {
    /** @var string Signing key pair for test keys. */
    private $keypair;
    /** @var array Requests sent. */
    private $sent = [];
    /** @var array Queued answers: [status, body]. */
    private $answers = [];

    /**
     * Credentials, a test signing key and a fake transport.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('lmslabssiteid', 'My Site', 'local_lmslabs_coach');
        set_config('lmslabsapikey', 'secret-key', 'local_lmslabs_coach');
        \local_lmslabs_coach\local\credentials::$central = fn() => null;
        $this->keypair = sodium_crypto_sign_keypair();
        licence::set_test_public_key(base64_encode(sodium_crypto_sign_publickey($this->keypair)));
        unlock::$transport = function (array $req) {
            $this->assertStringStartsWith('https://lms-labs.com/coach/', $req['url']);
            $this->assertStringNotContainsString('secret-key', $req['url'], 'The key never goes in a URL.');
            $this->sent[] = json_decode((string) $req['body'], true);
            [$status, $body] = array_shift($this->answers);
            return [$status, json_encode($body)];
        };
    }

    /**
     * Resets the seams.
     */
    protected function tearDown(): void {
        unlock::$transport = null;
        \local_lmslabs_coach\local\credentials::$central = null;
        licence::set_test_public_key(null);
        parent::tearDown();
    }

    /**
     * A plan key signed for this site.
     *
     * @param array $fields
     * @return string
     */
    private function key(array $fields = []): string {
        $json = json_encode($fields + ['v' => 1, 'id' => 'lic_cloud', 'site' => subscription::site(), 'plan' => 'pro',
            'learners' => 0, 'aicredits' => true, 'byok' => false, 'products' => ['local_lmslabs_coach'],
            'exp' => time() + 365 * DAYSECS, 'iat' => time()]);
        $sig = sodium_crypto_sign_detached($json, sodium_crypto_sign_secretkey($this->keypair));
        $b64 = fn($s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        return $b64($json) . '.' . $b64($sig);
    }

    /**
     * A successful registration installs the key and sets the connector and nudge addresses.
     */
    public function test_register_installs_key_and_addresses(): void {
        $this->answers[] = [200, ['ok' => true, 'slug' => 'example', 'licenceKey' => $this->key(),
            'connectorUrl' => 'https://lms-labs.com/coach/t/example/mcp',
            'eventsUrl' => 'https://lms-labs.com/coach/t/example/events', 'webhookSecret' => 'abc123']];
        $result = cloud::register();
        $this->assertTrue($result['ok']);
        $this->assertSame('My Site', $this->sent[0]['siteId']);
        $this->assertSame(subscription::site(), $this->sent[0]['host']);
        $this->assertArrayNotHasKey('nudgeToken', $this->sent[0]);
        $this->assertSame('pro', licence::status()['plan']);
        $this->assertSame('https://lms-labs.com/coach/t/example/mcp', get_config('local_lmslabs_coach', 'connectorurl'));
        $this->assertSame('https://lms-labs.com/coach/t/example/events', get_config('local_lmslabs_coach', 'webhookurl'));
        $this->assertSame('abc123', get_config('local_lmslabs_coach', 'webhooksecret'));
        $this->assertSame('example', cloud::state()['slug']);
        $this->assertFalse(cloud::renewal_due());
        $this->assertTrue(cloud::renewal_due(time() + 340 * DAYSECS));
    }

    /**
     * A site that has not unlocked the coach is told so, and nothing changes.
     */
    public function test_register_not_unlocked(): void {
        $this->answers[] = [402, ['error' => 'not_unlocked']];
        $result = cloud::register();
        $this->assertSame(['ok' => false, 'error' => 'notunlocked'], $result);
        $this->assertSame('', (string) get_config('local_lmslabs_coach', 'licencekey'));
        $this->assertSame('notunlocked', cloud::state()['error']);
        $this->assertFalse(cloud::renewal_due(), 'Never registered, so nothing to renew.');
    }

    /**
     * A key for another site, or addresses outside lms-labs.com/coach, are refused.
     */
    public function test_register_refuses_foreign_key_and_addresses(): void {
        $this->answers[] = [200, ['ok' => true, 'slug' => 'x', 'licenceKey' => $this->key(['site' => 'other.example.com'])]];
        $this->assertSame('badkey', cloud::register()['error']);
        $this->answers[] = [200, ['ok' => true, 'slug' => 'x', 'licenceKey' => $this->key(),
            'eventsUrl' => 'https://evil.example.com/t/x/events', 'webhookSecret' => 'abc']];
        $this->assertTrue(cloud::register()['ok']);
        $this->assertSame('', (string) get_config('local_lmslabs_coach', 'webhookurl'));
    }

    /**
     * The optional nudge service token is sent when set; without credentials nothing is sent.
     */
    public function test_nudge_token_and_missing_credentials(): void {
        set_config('nudgetoken', 'tok123', 'local_lmslabs_coach');
        $this->answers[] = [401, ['error' => 'bad_credentials']];
        $this->assertSame('badcredentials', cloud::register()['error']);
        $this->assertSame('tok123', $this->sent[0]['nudgeToken']);
        unset_config('lmslabssiteid', 'local_lmslabs_coach');
        $this->assertSame('nocredentials', cloud::register()['error']);
        $this->assertCount(1, $this->sent);
    }
}
