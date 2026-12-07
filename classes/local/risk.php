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
 * Risk flags: simple, published rules, never a hidden model. Trainers see the rule behind each flag.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class risk {
    /** @var int Days without a visit before the inactive flag. */
    const INACTIVE_DAYS = 14;
    /** @var int Days an unfinished attempt can sit before the stuck flag. */
    const STUCK_DAYS = 3;

    /**
     * Evaluate the rules for one learner.
     *
     * @param array $l Keys: overdue (int count), grade (float|null percent), passmark (float|null percent),
     *                 attemptsleftmin (int|null), lastaccess (int), oldestopenattempt (int|null timestamp),
     *                 quiztrend (float[] most recent last), complete (bool), now (int).
     * @return array List of [code, label, rule].
     */
    public static function flags(array $l): array {
        $now = $l['now'] ?? time();
        if (!empty($l['complete'])) {
            return [];
        }
        $flags = [];
        if (!empty($l['overdue'])) {
            $flags[] = self::flag('overdue', $l['overdue']);
        }
        if (
            $l['grade'] !== null && $l['passmark'] !== null && $l['grade'] < $l['passmark']
                && $l['attemptsleftmin'] !== null && $l['attemptsleftmin'] <= 1
        ) {
            $flags[] = self::flag('belowpass', null);
        }
        if (empty($l['lastaccess']) || $now - $l['lastaccess'] > self::INACTIVE_DAYS * DAYSECS) {
            if (empty($l['lastaccess'])) {
                $flags[] = self::flag('inactive', null, 'inactive_never');
            } else {
                $flags[] = self::flag('inactive', (int) floor(($now - $l['lastaccess']) / DAYSECS));
            }
        }
        if (!empty($l['oldestopenattempt']) && $now - $l['oldestopenattempt'] > self::STUCK_DAYS * DAYSECS) {
            $flags[] = self::flag('stuck', null);
        }
        if (self::falling($l['quiztrend'] ?? [])) {
            $flags[] = self::flag('falling', null);
        }
        return $flags;
    }

    /**
     * Three or more recent quiz results each lower than the one before.
     *
     * @param float[] $trend
     * @return bool
     */
    public static function falling(array $trend): bool {
        $trend = array_values(array_slice($trend, -3));
        if (count($trend) < 3) {
            return false;
        }
        return $trend[0] > $trend[1] && $trend[1] > $trend[2];
    }

    /**
     * Shape one flag with its published rule.
     *
     * @param string $code
     * @param mixed $a
     * @param string|null $label String to use for the label instead of the one named after the code.
     * @return array
     */
    protected static function flag(string $code, $a, ?string $label = null): array {
        return [
            'code' => $code,
            'label' => get_string('risk_' . ($label ?? $code), 'local_lmslabs_coach', $a),
            'rule' => get_string('risk_' . $code . '_rule', 'local_lmslabs_coach'),
        ];
    }
}
