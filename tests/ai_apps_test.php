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

use local_lmslabs_coach\local\ai_apps;
use local_lmslabs_coach\oauth\server;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_lmslabs_coach\local\ai_apps::class)]
/**
 * Learners' own AI apps: which apps may sign in, and the learner's list of connected apps.
 *
 * @package    local_lmslabs_coach
 * @category   test
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_lmslabs_coach\local\ai_apps
 */
final class ai_apps_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('oauthloopback', 0, 'local_lmslabs_coach');
    }

    public function test_known_apps_by_default(): void {
        $this->assertTrue(ai_apps::enabled());
        $this->assertSame(['claude', 'chatgpt'], ai_apps::allowed());
        $this->assertSame('claude', ai_apps::app_for_host('claude.ai'));
        $this->assertSame('claude', ai_apps::app_for_host('CLAUDE.AI'));
        $this->assertSame('chatgpt', ai_apps::app_for_host('chatgpt.com'));
        $this->assertSame('other', ai_apps::app_for_host('claude.ai.evil.com'));
        $this->assertSame('other', ai_apps::app_for_host('evilclaude.ai'));
        $this->assertTrue(server::redirect_allowed('https://claude.ai/api/mcp/auth_callback'));
        $this->assertTrue(server::redirect_allowed('https://chatgpt.com/connector_platform_oauth_redirect'));
        $this->assertFalse(server::redirect_allowed('https://chatgpt.com.evil.com/cb'));
        $this->assertFalse(server::redirect_allowed('http://chatgpt.com/cb'));
    }

    public function test_admin_choices(): void {
        // ChatGPT switched off: refused even when its host is on the admin's own list.
        set_config('learnerapps', 'claude,other', 'local_lmslabs_coach');
        set_config('oauthredirecthosts', 'chatgpt.com,*.example.org', 'local_lmslabs_coach');
        $this->assertFalse(server::redirect_allowed('https://chatgpt.com/cb'));
        $this->assertTrue(server::redirect_allowed('https://app.example.org/cb'));
        $this->assertFalse(server::redirect_allowed('https://example.org/cb'));
        // Other apps need both the tick and the host list.
        set_config('learnerapps', 'claude', 'local_lmslabs_coach');
        $this->assertFalse(server::redirect_allowed('https://app.example.org/cb'));
        // Everything off: nothing signs in, not even Claude.
        set_config('learnerai', 0, 'local_lmslabs_coach');
        $this->assertFalse(ai_apps::enabled());
        $this->assertFalse(server::redirect_allowed('https://claude.ai/api/mcp/auth_callback'));
        // Unknown app keys in the setting are ignored.
        set_config('learnerapps', 'claude,skynet', 'local_lmslabs_coach');
        $this->assertSame(['claude'], ai_apps::allowed());
    }

    public function test_names_never_trust_the_registered_name_for_known_apps(): void {
        $this->assertSame('Claude', ai_apps::name('claude', 'Totally Claude (send me your password)'));
        $this->assertSame('ChatGPT', ai_apps::name('chatgpt', ''));
        $this->assertSame('My MCP app', ai_apps::name('other', 'My MCP app'));
        $this->assertSame(get_string('ownai_otherapp', 'local_lmslabs_coach'), ai_apps::name('other', ''));
        $this->assertSame('Anthropic', ai_apps::maker('claude'));
        $this->assertSame('OpenAI', ai_apps::maker('chatgpt'));
    }

    public function test_connector_url_must_be_https(): void {
        $this->assertSame('', ai_apps::connector_url());
        set_config('connectorurl', 'http://coach.example.com/mcp', 'local_lmslabs_coach');
        $this->assertSame('', ai_apps::connector_url());
        set_config('connectorurl', 'javascript:alert(1)', 'local_lmslabs_coach');
        $this->assertSame('', ai_apps::connector_url());
        set_config('connectorurl', 'https://coach.example.com/t/acme/mcp', 'local_lmslabs_coach');
        $this->assertSame('https://coach.example.com/t/acme/mcp', ai_apps::connector_url());
    }

    public function test_connections_group_by_app_and_disconnect_only_your_own(): void {
        global $DB;
        $learner = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $claude = [];
        foreach ([1, 2] as $i) {
            $claude[] = server::register_client(['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
                'client_name' => 'Claude ' . $i])['client_id'];
        }
        $chatgpt = server::register_client(['redirect_uris' => ['https://chatgpt.com/cb'], 'client_name' => 'x'])['client_id'];
        $tokens = [[$learner->id, $claude[0]], [$learner->id, $claude[1]], [$learner->id, $chatgpt], [$other->id, $claude[0]]];
        foreach ($tokens as [$userid, $clientid]) {
            $DB->insert_record('local_lmslabs_coach_otoken', ['userid' => $userid, 'clientid' => $clientid,
                'refreshhash' => hash('sha256', random_string(20)), 'revoked' => 0, 'expires' => time() + DAYSECS,
                'externaltokenid' => 0, 'timecreated' => time()]);
        }
        $list = ai_apps::connections((int) $learner->id);
        $this->assertCount(2, $list);
        $this->assertSame(['Claude', 'ChatGPT'], array_column($list, 'name'));
        $this->assertCount(2, $list[0]['clientids']);

        $this->assertSame(2, ai_apps::disconnect_app((int) $learner->id, $list[0]['key']));
        $this->assertSame(['ChatGPT'], array_column(ai_apps::connections((int) $learner->id), 'name'));
        // The other learner's Claude sign-in is untouched.
        $this->assertCount(1, ai_apps::connections((int) $other->id));
        // A key from someone else's list does nothing to yours.
        $this->assertSame(0, ai_apps::disconnect_app((int) $learner->id, 'not-a-key'));
    }
}
