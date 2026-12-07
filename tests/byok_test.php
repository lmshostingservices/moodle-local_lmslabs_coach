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

use local_lmslabs_coach\ai\factory;
use local_lmslabs_coach\licensing\licence;
use local_lmslabs_coach\licensing\plans;
use local_lmslabs_coach\licensing\subscription;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\licensing\licence::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\licensing\subscription::class)]
/**
 * Bring your own AI: the yearly subscription that unlocks the site's own AI provider.
 *
 * @package    local_lmslabs_coach
 * @category   test
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_lmslabs_coach\licensing\licence
 * @covers     \local_lmslabs_coach\licensing\subscription
 */
final class byok_test extends \advanced_testcase {
    /** @var string Signing key pair for this test. */
    private $keypair;

    /**
     * A fresh signing key, a site key for the coach, and no licence server answer.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->keypair = sodium_crypto_sign_keypair();
        licence::set_test_public_key(base64_encode(sodium_crypto_sign_publickey($this->keypair)));
        set_config('apikey', 'sk-ant-test', 'local_lmslabs_coach');
        set_config('aisource', 'sitekey', 'local_lmslabs_coach');
        unset_config('byokremote', 'local_lmslabs_coach');
    }

    /**
     * Back to the real public key.
     *
     * @return void
     */
    protected function tearDown(): void {
        licence::set_test_public_key(null);
        parent::tearDown();
    }

    /**
     * Sign a key for this site.
     *
     * @param array $fields
     * @return string
     */
    private function key(array $fields = []): string {
        $payload = json_encode($fields + ['v' => 1, 'id' => 'lic_test', 'site' => subscription::site(), 'plan' => 'pro',
            'learners' => 0, 'aicredits' => false, 'byok' => true, 'products' => ['local_lmslabs_coach'], 'sub' => 'sub_1',
            'term' => 'year', 'exp' => time() + 30 * DAYSECS, 'iat' => time()]);
        $sig = sodium_crypto_sign_detached($payload, sodium_crypto_sign_secretkey($this->keypair));
        $b64 = fn($s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        return $b64($payload) . '.' . $b64($sig);
    }

    /**
     * Install a key.
     *
     * @param string $key
     * @return void
     */
    private function use_key(string $key): void {
        set_config('licencekey', $key, 'local_lmslabs_coach');
        licence::reset_cache();
    }

    public function test_pilot_includes_bring_your_own_ai(): void {
        set_config('licencekey', '', 'local_lmslabs_coach');
        set_config('pilotstart', time(), 'local_lmslabs_coach');
        $this->assertTrue(licence::byok_allowed());
        $this->assertSame('sitekey', factory::client()->source());

        set_config('pilotstart', time() - (plans::PILOT_DAYS + 1) * DAYSECS, 'local_lmslabs_coach');
        $this->assertFalse(licence::byok_allowed());
        $this->assertNull(factory::client());
    }

    public function test_subscription_key_unlocks_own_ai(): void {
        $this->use_key($this->key());
        $status = licence::status();
        $this->assertTrue($status['valid']);
        $this->assertTrue($status['byok']);
        $this->assertTrue($status['subscription']);
        $this->assertFalse($status['grace']);
        $this->assertSame('sitekey', factory::client()->source());
    }

    public function test_plan_without_byok_falls_back_to_credits_or_nothing(): void {
        $this->use_key($this->key(['byok' => false, 'sub' => null]));
        $this->assertTrue(licence::status()['valid']);
        $this->assertFalse(licence::byok_allowed());
        $this->assertNull(factory::client());
        [$ok, $detail] = factory::describe()['sitekey'];
        $this->assertFalse($ok);
        $this->assertSame(get_string('aisource_byok_locked', 'local_lmslabs_coach'), $detail);

        set_config('aisource', 'auto', 'local_lmslabs_coach');
        set_config('gatewayurl', 'https://gateway.example.com', 'local_lmslabs_coach');
        $this->use_key($this->key(['byok' => false, 'aicredits' => true, 'sub' => null]));
        $this->assertSame('credits', factory::client()->source());
    }

    public function test_key_for_other_plugins_only_does_not_unlock_the_coach(): void {
        $this->use_key($this->key(['products' => ['mod_aiknowledgecheck']]));
        $this->assertFalse(licence::byok_allowed());
        $this->use_key($this->key(['products' => ['*']]));
        $this->assertTrue(licence::byok_allowed());
        // Keys from before products existed cover the coach.
        $this->use_key($this->key(['products' => null]));
        $this->assertTrue(licence::byok_allowed());
    }

    public function test_keys_from_before_byok_keep_their_own_ai(): void {
        $payload = ['v' => 1, 'id' => 'lic_legacy', 'site' => subscription::site(), 'plan' => 'rto', 'learners' => 0,
            'aicredits' => false, 'exp' => time() + DAYSECS, 'iat' => time()];
        $json = json_encode($payload);
        $sig = sodium_crypto_sign_detached($json, sodium_crypto_sign_secretkey($this->keypair));
        $b64 = fn($s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $this->use_key($b64($json) . '.' . $b64($sig));
        $this->assertTrue(licence::byok_allowed());
        $this->assertFalse(licence::status()['subscription']);
    }

    public function test_grace_period_after_a_subscription_period_ends(): void {
        $this->use_key($this->key(['exp' => time() - 3 * DAYSECS]));
        $status = licence::status();
        $this->assertTrue($status['valid']);
        $this->assertTrue($status['grace']);
        $this->assertTrue($status['byok']);
        $this->assertSame(time() - 3 * DAYSECS + plans::BYOK_GRACE_DAYS * DAYSECS, $status['byokuntil']);

        $this->use_key($this->key(['exp' => time() - (plans::BYOK_GRACE_DAYS + 1) * DAYSECS]));
        $status = licence::status();
        $this->assertFalse($status['valid']);
        $this->assertSame('expired', $status['reason']);
        $this->assertNull(factory::client());

        // Keys sold without a subscription get no grace.
        $this->use_key($this->key(['exp' => time() - 60, 'sub' => null]));
        $this->assertSame('expired', licence::status()['reason']);
    }

    public function test_licence_server_revocation_and_cancellation_apply_to_this_key_only(): void {
        $this->use_key($this->key());
        set_config(
            'byokremote',
            json_encode(['id' => 'lic_test', 'state' => 'revoked', 'graceuntil' => time()]),
            'local_lmslabs_coach'
        );
        licence::reset_cache();
        $this->assertSame('revoked', licence::status()['reason']);
        $this->assertFalse(licence::byok_allowed());

        // An answer about another key is ignored.
        set_config('byokremote', json_encode(['id' => 'lic_old', 'state' => 'revoked']), 'local_lmslabs_coach');
        licence::reset_cache();
        $this->assertTrue(licence::byok_allowed());

        // Cancelled straight away: the server's grace date wins over the key's longer one.
        set_config(
            'byokremote',
            json_encode(['id' => 'lic_test', 'state' => 'cancelled', 'graceuntil' => time() - 1]),
            'local_lmslabs_coach'
        );
        licence::reset_cache();
        $this->assertFalse(licence::byok_allowed());
    }

    public function test_daily_check_stores_the_answer_and_installs_a_renewed_key(): void {
        $this->use_key($this->key(['exp' => time() - DAYSECS]));
        $renewed = $this->key(['exp' => time() + 365 * DAYSECS]);
        \curl::mock_response(json_encode(['state' => 'active', 'exp' => time() + 365 * DAYSECS,
            'graceuntil' => time() + 379 * DAYSECS, 'renews_at' => time() + 365 * DAYSECS, 'cancel_at_period_end' => false,
            'key' => $renewed]));
        $answer = subscription::check();
        $this->assertSame('active', $answer['state']);
        $this->assertSame('lic_test', subscription::remote()['id']);
        $this->assertSame($renewed, get_config('local_lmslabs_coach', 'licencekey'));
        $this->assertFalse(licence::status()['grace']);
    }

    public function test_keys_for_another_site_are_never_installed(): void {
        $this->use_key($this->key());
        $this->assertFalse(subscription::install($this->key(['site' => 'other.example.org'])));
        $this->assertFalse(subscription::install('junk.junk'));
        $this->assertTrue(subscription::install($this->key(['id' => 'lic_new'])));
    }

    /**
     * The single-plugin Bring your own AI key (plan "plugin") is a valid plan with Pro features.
     */
    public function test_single_plugin_subscription_key(): void {
        $this->use_key($this->key(['plan' => 'plugin']));
        $status = licence::status();
        $this->assertTrue($status['valid']);
        $this->assertSame('plugin', $status['plan']);
        $this->assertSame(250, $status['learners']);
        $this->assertTrue(licence::has('nudges'));
        $this->assertTrue(licence::byok_allowed());
    }

    public function test_checkout_then_claim(): void {
        set_config('licencekey', '', 'local_lmslabs_coach');
        $url = subscription::checkout_url();
        $secret = get_config('local_lmslabs_coach', 'byokclaim');
        $this->assertSame(64, strlen($secret));
        $this->assertSame(hash('sha256', $secret), $url->get_param('claim'));
        $this->assertSame('local_lmslabs_coach', $url->get_param('product'));
        $this->assertNull($url->get_param('tier'));
        $this->assertSame(subscription::site(), $url->get_param('site'));
        $this->assertStringStartsWith(subscription::DEFAULT_URL . '/v1/checkout', $url->out(false));

        $key = $this->key();
        \curl::mock_response(json_encode(['state' => 'active', 'exp' => time() + 365 * DAYSECS]));
        \curl::mock_response(json_encode(['key' => $key, 'state' => 'active']));
        $this->assertTrue(subscription::claim());
        $this->assertSame($key, get_config('local_lmslabs_coach', 'licencekey'));
        $this->assertFalse(get_config('local_lmslabs_coach', 'byokclaim'));
        $this->assertTrue(licence::byok_allowed());
    }

    public function test_alert_goes_to_admins_once_per_state(): void {
        $sink = $this->redirectMessages();
        \local_lmslabs_coach\task\licence_check::notify_admins(['state' => 'grace', 'graceuntil' => time() + DAYSECS]);
        \local_lmslabs_coach\task\licence_check::notify_admins(['state' => 'grace', 'graceuntil' => time() + DAYSECS]);
        \local_lmslabs_coach\task\licence_check::notify_admins(['state' => 'active']);
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertSame('licence', $messages[0]->eventtype);
    }
}
