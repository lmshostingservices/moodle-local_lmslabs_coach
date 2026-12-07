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
 * Completion Coach plans. Kept in step with services/src/shared/plans.ts.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class plans {
    /** @var array Features by plan. Each plan includes the features of the plans before it. */
    const PLANS = [
        'pilot' => ['learners' => 25, 'courses' => 1, 'price' => 0,
            'features' => ['coach', 'cards']],
        'starter' => ['learners' => 50, 'courses' => 0, 'price' => 99,
            'features' => ['coach', 'cards']],
        'pro' => ['learners' => 250, 'courses' => 0, 'price' => 299,
            'features' => ['coach', 'cards', 'nudges', 'practice', 'trainer', 'providers']],
        'rto' => ['learners' => 500, 'courses' => 0, 'price' => 599,
            'features' => ['coach', 'cards', 'nudges', 'practice', 'trainer', 'providers', 'manager', 'assessorlog',
                'evidence']],
        // Single-plugin Bring your own AI subscription (US$500 a year): Pro features and seats.
        'plugin' => ['learners' => 250, 'courses' => 0, 'price' => 0,
            'features' => ['coach', 'cards', 'nudges', 'practice', 'trainer', 'providers']],
        'enterprise' => ['learners' => 0, 'courses' => 0, 'price' => 1200,
            'features' => ['coach', 'cards', 'nudges', 'practice', 'trainer', 'providers', 'manager', 'assessorlog',
                'evidence', 'sso', 'multisite']],
    ];

    /** @var int Days a Bring your own AI subscription key keeps working after its period ends. */
    const BYOK_GRACE_DAYS = 14;

    /** @var string The Bring your own AI product the licence server sells for this plugin. */
    const BYOK_PRODUCT = 'local_lmslabs_coach';

    /** @var int Pilot length in days. */
    const PILOT_DAYS = 30;

    /** @var float Price per active learner above the plan limit, USD. */
    const EXTRA_LEARNER = 0.75;

    /** @var float AI credits add-on per active learner, USD. */
    const AI_CREDITS_PER_LEARNER = 4.0;

    /**
     * Features for a plan.
     *
     * @param string $plan
     * @return string[]
     */
    public static function features(string $plan): array {
        return self::PLANS[$plan]['features'] ?? [];
    }
}
