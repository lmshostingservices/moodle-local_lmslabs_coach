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
 * EU AI Act alignment: the pause switch, transparency wording, the feature classification and live control status.
 *
 * The coach is designed to align with Regulation (EU) 2024/1689 as amended by Regulation (EU) 2026/1744. Nothing
 * here certifies compliance: the deploying organisation keeps its own duties (see docs/eu-ai-act.md).
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class aiact {
    /** @var string The general-purpose model family behind every AI feature. */
    const MODEL_PROVIDER = 'Anthropic';

    /** @var string[] Features, in the order the overview lists them. */
    const FEATURES = ['chat', 'connector', 'nudges', 'practice', 'insights', 'nextstep', 'riskflags', 'compliance', 'examlock'];

    /** @var string[] Features that use AI. The rest are fixed, published rules. */
    const AI_FEATURES = ['chat', 'connector', 'nudges', 'practice', 'insights'];

    /**
     * Whether an admin has paused every AI feature.
     *
     * @return bool
     */
    public static function paused(): bool {
        return (bool) get_config('local_lmslabs_coach', 'aipaused');
    }

    /**
     * Stop here when AI is paused.
     *
     * @return void
     * @throws \moodle_exception
     */
    public static function require_not_paused(): void {
        if (self::paused()) {
            throw new \moodle_exception('aiact_paused_error', 'local_lmslabs_coach');
        }
    }

    /**
     * Whether learners can report coach replies.
     *
     * @return bool
     */
    public static function reports_enabled(): bool {
        return get_config('local_lmslabs_coach', 'reportsenabled') !== '0';
    }

    /**
     * Days to keep reported replies. At least 30.
     *
     * @return int
     */
    public static function retention_days(): int {
        $days = (int) get_config('local_lmslabs_coach', 'reportretentiondays');
        return $days > 0 ? max(30, $days) : 365;
    }

    /**
     * Who learners contact about the AI, as plain text. Falls back to the support contact.
     *
     * @return string
     */
    public static function contact(): string {
        global $CFG;
        $contact = trim((string) get_config('local_lmslabs_coach', 'aiactcontact'));
        if ($contact !== '') {
            return $contact;
        }
        return trim((string) ($CFG->supportemail ?? ''));
    }

    /**
     * The organisation's own AI policy page, if set.
     *
     * @return \moodle_url|null
     */
    public static function policy_url(): ?\moodle_url {
        $url = clean_param((string) get_config('local_lmslabs_coach', 'aipolicyurl'), PARAM_URL);
        return preg_match('~^https?://~i', $url) ? new \moodle_url($url) : null;
    }

    /**
     * The model the in-Moodle coach asks for (a fallback model may answer if it is busy).
     *
     * @return string
     */
    public static function model(): string {
        return (string) get_config('local_lmslabs_coach', 'model') ?: 'claude-opus-5-5';
    }

    /**
     * How each feature is classified, for the overview and the compliance statement.
     *
     * @return array[] code, ai (bool), tier (string code), name, what, why
     */
    public static function features(): array {
        $out = [];
        foreach (self::FEATURES as $code) {
            $ai = in_array($code, self::AI_FEATURES, true);
            $out[] = [
                'code' => $code,
                'ai' => $ai,
                'tier' => $ai ? 'transparency' : 'notai',
                'name' => get_string('aiact_f_' . $code, 'local_lmslabs_coach'),
                'why' => get_string('aiact_f_' . $code . '_why', 'local_lmslabs_coach'),
            ];
        }
        return $out;
    }

    /**
     * Live status of the controls the plugin builds in.
     *
     * @return array[] code, ok (bool), title, detail, settingsurl (optional)
     */
    public static function controls(): array {
        $settings = new \moodle_url('/admin/settings.php', ['section' => 'local_lmslabs_coach'], 'admin-aipaused');
        $open = reports::count_open();
        $contact = self::contact();
        $controls = [
            ['code' => 'disclosure', 'ok' => true],
            ['code' => 'nudgelabel', 'ok' => true],
            ['code' => 'oversight', 'ok' => true],
            ['code' => 'reports', 'ok' => self::reports_enabled() && $open === 0, 'a' => $open,
                'variant' => !self::reports_enabled() ? 'off' : ($open ? 'open' : 'on')],
            ['code' => 'pause', 'ok' => !self::paused(), 'variant' => self::paused() ? 'paused' : 'live'],
            ['code' => 'contact', 'ok' => $contact !== '', 'a' => $contact, 'variant' => $contact !== '' ? 'set' : 'missing'],
            ['code' => 'literacy', 'ok' => true, 'variant' => self::policy_url() ? 'policy' : 'guide'],
        ];
        foreach ($controls as &$c) {
            $key = 'aiact_c_' . $c['code'] . (isset($c['variant']) ? '_' . $c['variant'] : '');
            $c['title'] = get_string('aiact_c_' . $c['code'], 'local_lmslabs_coach');
            $c['detail'] = get_string($key . '_desc', 'local_lmslabs_coach', $c['a'] ?? null);
            $c['settingsurl'] = $settings;
        }
        return $controls;
    }

    /**
     * Short disclosure line for anything an AI wrote, naming the model provider.
     *
     * @return string
     */
    public static function disclosure(): string {
        return get_string('ai_disclosure', 'local_lmslabs_coach', self::MODEL_PROVIDER);
    }
}
