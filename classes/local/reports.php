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
 * Reported coach replies: a learner flags one AI reply, a trainer or admin reviews it.
 *
 * Conversations are never stored. A report is the one exception the learner chooses: it copies only the reported
 * question and reply from the learner's session, so nobody can file a report about words the coach never wrote.
 *
 * @package    local_lmslabs_coach
 * @copyright  2026 LMS Labs <support@lmshostingservices.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reports {
    /** @var string[] Why a learner reports a reply. */
    const REASONS = ['wrong', 'answers', 'unsafe', 'unfair', 'other'];

    /** @var int Reports one learner can file a day. */
    const DAILY_LIMIT = 20;

    /** @var int Longest comment kept. */
    const MAX_COMMENT = 1000;

    /**
     * File a report about one reply in the learner's current conversation.
     *
     * @param int $userid
     * @param int $courseid
     * @param string $turnid Turn id from the coach reply.
     * @param string $reason One of REASONS.
     * @param string $comment Optional words from the learner.
     * @return int Report id.
     */
    public static function create(int $userid, int $courseid, string $turnid, string $reason, string $comment = ''): int {
        global $DB, $SESSION;
        if (!aiact::reports_enabled()) {
            throw new \moodle_exception('report_disabled', 'local_lmslabs_coach');
        }
        if (!in_array($reason, self::REASONS, true)) {
            throw new \invalid_parameter_exception('Unknown reason');
        }
        $key = 'local_lmslabs_coach_chat_' . $courseid;
        $turn = null;
        foreach ($SESSION->$key ?? [] as $entry) {
            if (isset($entry[2]) && $turnid !== '' && hash_equals((string) $entry[2], $turnid)) {
                $turn = $entry;
                break;
            }
        }
        if (!$turn) {
            throw new \moodle_exception('report_notfound', 'local_lmslabs_coach');
        }
        // One report per reply: the same turn reported twice returns the first report.
        $reported = $SESSION->local_lmslabs_coach_reported ?? [];
        if (!empty($reported[$turnid])) {
            return (int) $reported[$turnid];
        }
        $today = $DB->count_records_select(
            'local_lmslabs_coach_report',
            'userid = ? AND timecreated > ?',
            [$userid, time() - DAYSECS]
        );
        if ($today >= self::DAILY_LIMIT) {
            throw new \moodle_exception('report_toomany', 'local_lmslabs_coach');
        }
        $now = time();
        $id = (int) $DB->insert_record('local_lmslabs_coach_report', (object) [
            'userid' => $userid,
            'courseid' => $courseid,
            'question' => \core_text::substr((string) $turn[0], 0, 4000),
            'reply' => \core_text::substr((string) $turn[1], 0, 20000),
            'reason' => $reason,
            'comment' => \core_text::substr(trim(clean_param($comment, PARAM_TEXT)), 0, self::MAX_COMMENT),
            'model' => \core_text::substr(clean_param((string) ($turn[3] ?? ''), PARAM_TEXT), 0, 100),
            'source' => clean_param((string) ($turn[4] ?? ''), PARAM_ALPHA),
            'status' => 'open',
            'resolvedby' => 0,
            'resolution' => null,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        $reported[$turnid] = $id;
        $SESSION->local_lmslabs_coach_reported = $reported;
        self::notify($courseid, $id);
        return $id;
    }

    /**
     * Tell the course's reviewers. Admins see every report on the review page.
     *
     * @param int $courseid
     * @param int $id
     * @return void
     */
    protected static function notify(int $courseid, int $id): void {
        $context = \context_course::instance($courseid);
        $reviewers = get_enrolled_users($context, 'local/lmslabs_coach:reviewreports', 0, 'u.*', null, 0, 20, true);
        $course = get_course($courseid);
        $url = new \moodle_url('/local/lmslabs_coach/reports.php', ['courseid' => $courseid, 'id' => $id]);
        foreach ($reviewers as $reviewer) {
            $message = new \core\message\message();
            $message->component = 'local_lmslabs_coach';
            $message->name = 'aireport';
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = $reviewer;
            $message->subject = get_string('report_notify_subject', 'local_lmslabs_coach', format_string($course->shortname));
            $message->fullmessage = get_string('report_notify_body', 'local_lmslabs_coach') . "\n\n" . $url->out(false);
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = \html_writer::tag('p', get_string('report_notify_body', 'local_lmslabs_coach')) .
                \html_writer::tag('p', \html_writer::link($url, get_string('report_review', 'local_lmslabs_coach')));
            $message->smallmessage = $message->subject;
            $message->notification = 1;
            $message->contexturl = $url->out(false);
            $message->contexturlname = get_string('reports_title', 'local_lmslabs_coach');
            $message->courseid = $courseid;
            message_send($message);
        }
    }

    /**
     * Reports, newest first.
     *
     * @param int $courseid 0 for every course (site reviewers only).
     * @param string $status open, resolved or all.
     * @param int $limit
     * @return \stdClass[]
     */
    public static function list(int $courseid, string $status = 'open', int $limit = 200): array {
        global $DB;
        $where = [];
        $params = [];
        if ($courseid) {
            $where[] = 'courseid = ?';
            $params[] = $courseid;
        }
        if ($status !== 'all') {
            $where[] = 'status = ?';
            $params[] = $status === 'resolved' ? 'resolved' : 'open';
        }
        return $DB->get_records_select(
            'local_lmslabs_coach_report',
            $where ? implode(' AND ', $where) : '',
            $params,
            'timecreated DESC, id DESC',
            '*',
            0,
            $limit
        );
    }

    /**
     * Open reports, for one course or the whole site.
     *
     * @param int $courseid
     * @return int
     */
    public static function count_open(int $courseid = 0): int {
        global $DB;
        $params = ['status' => 'open'];
        if ($courseid) {
            $params['courseid'] = $courseid;
        }
        return $DB->count_records('local_lmslabs_coach_report', $params);
    }

    /**
     * Mark a report reviewed, with what was done.
     *
     * @param int $id
     * @param string $resolution
     * @param int $by
     * @return void
     */
    public static function resolve(int $id, string $resolution, int $by): void {
        global $DB;
        $DB->update_record('local_lmslabs_coach_report', (object) [
            'id' => $id,
            'status' => 'resolved',
            'resolvedby' => $by,
            'resolution' => \core_text::substr(trim(clean_param($resolution, PARAM_TEXT)), 0, self::MAX_COMMENT),
            'timemodified' => time(),
        ]);
    }

    /**
     * Open a resolved report again.
     *
     * @param int $id
     * @return void
     */
    public static function reopen(int $id): void {
        global $DB;
        $DB->update_record('local_lmslabs_coach_report', (object) ['id' => $id, 'status' => 'open', 'resolvedby' => 0,
            'timemodified' => time()]);
    }

    /**
     * Delete reports older than the retention period.
     *
     * @param int|null $now
     * @return int Rows deleted.
     */
    public static function cleanup(?int $now = null): int {
        global $DB;
        $cutoff = ($now ?? time()) - aiact::retention_days() * DAYSECS;
        $count = $DB->count_records_select('local_lmslabs_coach_report', 'timecreated < ?', [$cutoff]);
        $DB->delete_records_select('local_lmslabs_coach_report', 'timecreated < ?', [$cutoff]);
        return $count;
    }
}
