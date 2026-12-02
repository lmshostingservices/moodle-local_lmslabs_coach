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

namespace local_lmslabs_coach\ai;

use local_lmslabs_coach\licensing\licence;

/**
 * Chooses how the in-Moodle coach reaches Claude.
 *
 * - core: Moodle 5.3+ with the core Anthropic provider enabled. Uses that provider's key and endpoint, so the site
 *   manages one Claude account. Core AI actions cannot carry tool calls, so the coach makes its own tool-calling
 *   requests with that configuration.
 * - sitekey: the site's own Anthropic key, set in this plugin (any Moodle from 4.1).
 * - credits: LMS Labs AI credits through the LMS Labs gateway (any Moodle, licence must include AI credits).
 * - auto (default): core if available, else sitekey if a key is set, else credits if the licence includes them.
 *
 * core and sitekey are "Bring your own AI": they need the free pilot or a licence with a Bring your own AI yearly
 * subscription (licence::byok_allowed). Without one, the coach uses LMS Labs AI credits if the licence has them,
 * or shows only the views that need no AI.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class factory {
    /**
     * Get a client, or null when no source is configured.
     *
     * @return client|null
     */
    public static function client(): ?client {
        $choice = (string) get_config('local_lmslabs_coach', 'aisource') ?: 'auto';
        $order = $choice === 'auto' ? ['core', 'sitekey', 'credits'] : [$choice];
        foreach ($order as $source) {
            $client = self::make($source);
            if ($client) {
                return $client;
            }
        }
        return null;
    }

    /**
     * Describe each source's availability, for the setup page.
     *
     * @return array source => [available bool, detail string]
     */
    public static function describe(): array {
        $core = self::core_provider();
        $byok = licence::byok_allowed();
        $locked = get_string('aisource_byok_locked', 'local_lmslabs_coach');
        $coredetail = $core ? get_string('aisource_core_found', 'local_lmslabs_coach', $core['name'])
            : get_string('aisource_core_missing', 'local_lmslabs_coach');
        return [
            'core' => [$byok && $core, $byok ? $coredetail : $locked],
            'sitekey' => [$byok && (string) get_config('local_lmslabs_coach', 'apikey') !== '',
                $byok ? get_string('aisource_sitekey_detail', 'local_lmslabs_coach') : $locked],
            'credits' => [licence::status()['aicredits'], get_string('aisource_credits_detail', 'local_lmslabs_coach')],
        ];
    }

    /**
     * Build one source.
     *
     * @param string $source
     * @return client|null
     */
    protected static function make(string $source): ?client {
        switch ($source) {
            case 'core':
                if (!licence::byok_allowed()) {
                    return null;
                }
                $core = self::core_provider();
                return $core ? new anthropic_client($core['apikey'], 'core', $core['endpoint']) : null;
            case 'sitekey':
                if (!licence::byok_allowed()) {
                    return null;
                }
                $key = (string) get_config('local_lmslabs_coach', 'apikey');
                return $key !== '' ? new anthropic_client($key, 'sitekey') : null;
            case 'credits':
                $status = licence::status();
                $gateway = (string) get_config('local_lmslabs_coach', 'gatewayurl');
                $key = (string) get_config('local_lmslabs_coach', 'licencekey');
                return ($status['valid'] && $status['aicredits'] && $gateway !== '' && $key !== '')
                    ? new gateway_client($key, $gateway) : null;
        }
        return null;
    }

    /**
     * The enabled core Anthropic provider instance on Moodle 5.3+, if any.
     *
     * @return array|null name, apikey, endpoint
     */
    public static function core_provider(): ?array {
        if (!class_exists('\core_ai\manager') || !class_exists('\aiprovider_anthropic\provider')) {
            return null;
        }
        try {
            $manager = \core\di::get(\core_ai\manager::class);
            foreach ($manager->get_provider_instances(['provider' => 'aiprovider_anthropic\provider']) as $instance) {
                if (!$instance->enabled || empty($instance->config['apikey'])) {
                    continue;
                }
                $endpoint = 'https://api.anthropic.com/v1/messages';
                $actions = $instance->actionconfig ?? [];
                $generate = $actions['core_ai\aiactions\generate_text']['settings']['endpoint'] ?? '';
                if ($generate !== '') {
                    $endpoint = $generate;
                }
                return ['name' => $instance->name, 'apikey' => $instance->config['apikey'], 'endpoint' => $endpoint];
            }
        } catch (\Throwable $e) {
            debugging('Completion Coach could not read the core Anthropic provider: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
        return null;
    }
}
