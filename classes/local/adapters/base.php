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

namespace local_lmslabs_coach\local\adapters;

/**
 * Shared helpers for activity adapters.
 *
 * An adapter reads one activity type's own tables for one learner and reports, in one shape, what Moodle's
 * completion and gradebook APIs cannot: attempts used and open, progress inside the activity, work waiting for a
 * trainer, a result that needs action, and dates. Every key is optional:
 *
 * - started (bool), lastactive (int), resumeurl (string), minutes (int)
 * - attempts: ['used' => int, 'allowed' => int (0 = unlimited), 'open' => bool]
 * - progress: ['done' => int, 'total' => int, 'unit' => string (lang key suffix, e.g. slides)]
 * - waiting: marking, assessor, supervisor, verification, review
 * - result: a result key (satisfactory, notyetsatisfactory, competent, notyetcompetent, verified, rejected, issued)
 * - action: submit, resubmit, retry, finish, assess, talk
 * - failed (bool): below the score the activity asks for, when Moodle completion cannot say so itself
 * - cleardates (bool): drop the generic activity dates (the adapter's own dates replace them)
 * - feedback: plain text feedback the learner can already see
 * - dates: list of ['kind' => due|closes|starts|opens|expires|exam, 'time' => int]
 * - facts: list of ['label' => string, 'value' => string]
 *
 * Grades always come from the gradebook, never from a plugin's own score columns, so hidden grades stay hidden.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class base {
    /**
     * Attempts in a plugin attempts table: how many are used, whether one is open, and when the learner last worked.
     *
     * @param string $table Attempts table.
     * @param string $instancefield Column holding the activity instance id.
     * @param int $instance
     * @param int $userid
     * @param string $statefield Column holding the attempt state.
     * @param array $finished State values that mean finished.
     * @param array $ignore State values that do not count at all (e.g. abandoned).
     * @param array $extra Extra equality conditions, e.g. ['mode' => 'test'].
     * @param string $timefield Column for last activity.
     * @return array used, finished, open, lastactive, openrecord, last (latest record)
     */
    protected static function attempt_rows(
        string $table,
        string $instancefield,
        int $instance,
        int $userid,
        string $statefield,
        array $finished,
        array $ignore = [],
        array $extra = [],
        string $timefield = 'timemodified'
    ): array {
        global $DB;
        $rows = $DB->get_records($table, [$instancefield => $instance, 'userid' => $userid] + $extra, 'id ASC');
        $result = ['used' => 0, 'finished' => 0, 'open' => false, 'lastactive' => 0, 'openrecord' => null, 'last' => null];
        foreach ($rows as $row) {
            $state = (string) $row->$statefield;
            if (in_array($state, array_map('strval', $ignore), true)) {
                continue;
            }
            $result['used']++;
            $result['last'] = $row;
            $result['lastactive'] = max($result['lastactive'], (int) ($row->$timefield ?? 0));
            if (in_array($state, array_map('strval', $finished), true)) {
                $result['finished']++;
            } else {
                $result['open'] = true;
                $result['openrecord'] = $row;
            }
        }
        return $result;
    }

    /**
     * Standard shape for an attempts-based activity.
     *
     * @param array $rows From attempt_rows().
     * @param int $allowed 0 for unlimited.
     * @return array
     */
    protected static function from_attempts(array $rows, int $allowed): array {
        $result = [
            'started' => $rows['used'] > 0,
            'lastactive' => $rows['lastactive'],
            'attempts' => ['used' => $rows['used'], 'allowed' => max(0, $allowed), 'open' => $rows['open']],
        ];
        if ($rows['open']) {
            $result['action'] = 'finish';
        }
        return $result;
    }

    /**
     * One field from the activity's own table.
     *
     * @param \cm_info $cm
     * @param string $fields
     * @return \stdClass|null
     */
    protected static function instance(\cm_info $cm, string $fields = '*'): ?\stdClass {
        global $DB;
        return $DB->get_record($cm->modname, ['id' => $cm->instance], $fields) ?: null;
    }

    /**
     * A date entry, or nothing when the time is unset.
     *
     * @param string $kind
     * @param mixed $time
     * @return array
     */
    protected static function date(string $kind, $time): array {
        $time = (int) $time;
        return $time > 0 ? [['kind' => $kind, 'time' => $time]] : [];
    }

    /**
     * Plain text trimmed for the snapshot.
     *
     * @param string|null $text
     * @return string
     */
    protected static function text(?string $text): string {
        return \local_lmslabs_coach\local\compat::text((string) $text, 400);
    }
}
