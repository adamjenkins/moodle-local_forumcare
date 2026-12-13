<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_forumcare\local;

/**
 * Repeated short replies: flag a student who keeps replying with only a word or two.
 *
 * A reply is short when its own text (HTML, quoted text and attachments left out)
 * has fewer words than the word threshold and fewer unspaced-script characters
 * (Japanese, Chinese, Thai...) than the character threshold. A flag is raised when
 * a student's short replies across the course's forums (those with forum care on)
 * reach the count threshold within the time window that ends at the newest of them.
 * The settings are the site defaults, which a course may override. A flag is a row
 * in local_forumcare_report of type TYPE, filed by the automatic reporter, anchored
 * on its oldest post, with every post that made it listed in local_forumcare_flagpost.
 * While a flag is pending, a later short reply within the window of its newest post
 * joins it instead of raising another one. Posts already in a flag never count again.
 *
 * @package    local_forumcare
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class shortreplies {
    /** @var string The report type of a short-replies flag (local_forumcare_report.type). */
    const TYPE = 'shortreplies';

    /** @var string The report type of an ordinary report against one post. */
    const TYPE_POST = 'post';

    /** @var int The reporter id recorded on flags: the automatic reporter, as for AutoReport. */
    const REPORTER_ID = autoreport::REPORTER_ID;

    /** @var int The reporter-grouping key of flags, kept apart from AutoReport's REPORTER_ID. */
    const GROUP_KEY = -11;

    /** @var int The smallest count that can raise a flag: one short reply never does. */
    const MIN_COUNT = 2;

    /** @var array Site defaults of the settings, by config name. */
    const DEFAULTS = [
        'shortreply_enabled' => 1,
        'shortreply_words' => 3,
        'shortreply_chars' => 6,
        'shortreply_count' => 3,
        'shortreply_window' => DAYSECS,
    ];

    /** @var string Scripts written without spaces between words, counted by character. */
    const UNSPACED_SCRIPTS = '\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}\x{30FC}';

    /**
     * The reply's own plain text: tags, quoted text and entities removed.
     *
     * Attachments are separate files, never part of the message, so they never count.
     *
     * @param string $message
     * @return string
     */
    public static function plain_text(string $message): string {
        // Quoted text: drop blockquotes, innermost first, so nested quotes go too.
        do {
            $message = preg_replace('~<blockquote\b[^>]*>(?:(?!<blockquote\b).)*?</blockquote>~isu', ' ', $message, -1, $count);
        } while ($count && $message !== null);
        $message = (string) $message;
        // Tags become spaces so "<p>Yes</p><p>indeed</p>" stays two words.
        $text = html_entity_decode(preg_replace('/<[^>]*>/u', ' ', $message), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Plain-text and Markdown quoting: lines starting with ">".
        $text = preg_replace('/^\h*>.*$/mu', ' ', $text);
        return trim(preg_replace('/\s+/u', ' ', (string) $text));
    }

    /**
     * Measure a reply: its words, and its characters in unspaced scripts.
     *
     * A word is a run of non-space characters holding at least one letter or digit,
     * so emoji and punctuation on their own count as nothing. Characters of unspaced
     * scripts are counted separately and are not words.
     *
     * @param string $message The post message (HTML or plain text).
     * @return array ['words' => int, 'chars' => int]
     */
    public static function measure(string $message): array {
        $text = self::plain_text($message);
        // Letters and digits only: PCRE2 10.40+ matches scripts by Script_Extensions, so
        // without the lookahead "。" and "、" would count as Japanese characters.
        $chars = (int) preg_match_all('/(?=[\p{L}\p{N}])[' . self::UNSPACED_SCRIPTS . ']/u', $text);
        $spaced = preg_replace('/[' . self::UNSPACED_SCRIPTS . ']+/u', ' ', $text);
        $words = 0;
        foreach (preg_split('/\s+/u', (string) $spaced, -1, PREG_SPLIT_NO_EMPTY) as $token) {
            if (preg_match('/[\p{L}\p{N}]/u', $token)) {
                $words++;
            }
        }
        return ['words' => $words, 'chars' => $chars];
    }

    /**
     * Whether a reply is short: below both the word and the character threshold.
     *
     * @param string $message
     * @param int $wordthreshold Fewer words than this is short.
     * @param int $charthreshold Fewer unspaced-script characters than this is short.
     * @return bool
     */
    public static function is_short(string $message, int $wordthreshold, int $charthreshold): bool {
        $measure = self::measure($message);
        return $measure['words'] < $wordthreshold && $measure['chars'] < $charthreshold;
    }

    /**
     * The effective short-reply settings of a course (the course's override, else the site default).
     *
     * The count is at least 2, so a single short reply never raises a flag, whatever is configured.
     *
     * @param int $courseid
     * @return \stdClass enabled, words, chars, count, window
     */
    public static function get_settings(int $courseid): \stdClass {
        return (object) [
            'enabled' => (bool) helper::get_course_shortreply_setting($courseid, 'shortreply_enabled'),
            'words' => helper::get_course_shortreply_setting($courseid, 'shortreply_words'),
            'chars' => helper::get_course_shortreply_setting($courseid, 'shortreply_chars'),
            'count' => max(self::MIN_COUNT, helper::get_course_shortreply_setting($courseid, 'shortreply_count')),
            'window' => helper::get_course_shortreply_setting($courseid, 'shortreply_window'),
        ];
    }

    /**
     * Check a reply that was just written or edited, and flag, extend or shrink a flag if needed.
     *
     * The reply is judged on its current text. A short reply counts with its author's
     * other short replies in every forum of the course where forum care is on, created
     * no earlier than its own creation time minus the window. A reply edited so that it
     * is no longer short leaves its flag while the flag is pending.
     *
     * @param int $postid
     * @return int|null The id of the flag the reply is now in, or null.
     */
    public static function check_post(int $postid): ?int {
        global $DB;

        if (!helper::is_site_enabled()) {
            return null;
        }
        $post = $DB->get_record_sql(
            "SELECT p.id, p.discussion, p.parent, p.userid, p.created, p.message, p.deleted, d.forum, d.course
               FROM {forum_posts} p
               JOIN {forum_discussions} d ON d.id = p.discussion
              WHERE p.id = :postid",
            ['postid' => $postid]
        );
        // Only replies count: a discussion's first post is not a reply.
        if (!$post || empty($post->parent) || empty($post->userid)) {
            return null;
        }
        $courseid = (int) $post->course;
        $settings = self::get_settings($courseid);
        $flagid = (int) $DB->get_field('local_forumcare_flagpost', 'reportid', ['postid' => $post->id]);
        $short = !$post->deleted && self::is_short((string) $post->message, $settings->words, $settings->chars);

        if ($flagid) {
            if ($short) {
                return $flagid;
            }
            self::remove_post((int) $post->id);
            return null;
        }
        if (!$short || !$settings->enabled || $settings->window < 1) {
            return null;
        }
        if (!helper::is_enabled_for_forum((int) $post->forum)) {
            return null;
        }
        // Teachers and the other people who review flags are never counted.
        if (helper::is_protected_from_suspension((int) $post->userid, $courseid)) {
            return null;
        }

        $lock = self::get_lock((int) $post->userid, $courseid);
        if (!$lock) {
            return null;
        }
        try {
            return self::flag_if_needed($post, $settings);
        } finally {
            $lock->release();
        }
    }

    /**
     * Take a reply out of its flag, when the flag is still pending.
     *
     * Used when a reply is edited so it is no longer short, or deleted. A reviewed flag is
     * left as the teacher saw it. A pending flag left with fewer replies than the course's
     * count is removed; otherwise it moves to its oldest remaining reply if it lost that one.
     *
     * @param int $postid
     * @return void
     */
    public static function remove_post(int $postid): void {
        global $DB;

        $flag = $DB->get_record_sql(
            "SELECT r.*
               FROM {local_forumcare_flagpost} fp
               JOIN {local_forumcare_report} r ON r.id = fp.reportid
              WHERE fp.postid = :postid AND r.type = :type",
            ['postid' => $postid, 'type' => self::TYPE]
        );
        if (!$flag || $flag->status !== 'pending') {
            return;
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            $DB->delete_records('local_forumcare_flagpost', ['postid' => $postid]);
            $remaining = $DB->get_records_sql(
                "SELECT p.id, p.discussion, d.forum
                   FROM {local_forumcare_flagpost} fp
                   JOIN {forum_posts} p ON p.id = fp.postid
                   JOIN {forum_discussions} d ON d.id = p.discussion
                  WHERE fp.reportid = :flagid
               ORDER BY p.created, p.id",
                ['flagid' => $flag->id]
            );
            if (count($remaining) < self::get_settings((int) $flag->courseid)->count) {
                $DB->delete_records('local_forumcare_flagpost', ['reportid' => $flag->id]);
                $DB->delete_records('local_forumcare_report', ['id' => $flag->id]);
            } else if (!isset($remaining[$flag->postid])) {
                $anchor = reset($remaining);
                $DB->update_record('local_forumcare_report', (object) [
                    'id' => $flag->id,
                    'postid' => $anchor->id,
                    'discussionid' => $anchor->discussion,
                    'forumid' => $anchor->forum,
                ]);
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }
    }

    /**
     * The lock that serialises flagging for one student in one course.
     *
     * @param int $userid
     * @param int $courseid
     * @return \core\lock\lock|false
     */
    protected static function get_lock(int $userid, int $courseid) {
        $lockfactory = \core\lock\lock_config::get_lock_factory('local_forumcare_shortreplies');
        return $lockfactory->get_lock('u' . $userid . 'c' . $courseid, 10);
    }

    /**
     * The flagging step of check_post(), run under the student-and-course lock.
     *
     * @param \stdClass $post Short reply, with forum and course.
     * @param \stdClass $settings From get_settings().
     * @return int|null
     */
    protected static function flag_if_needed(\stdClass $post, \stdClass $settings): ?int {
        global $DB;

        $existing = $DB->get_field('local_forumcare_flagpost', 'reportid', ['postid' => $post->id]);
        if ($existing) {
            return (int) $existing;
        }

        $since = (int) $post->created - $settings->window;

        // A pending flag for this student in this course whose newest reply is inside the window:
        // the reply joins it, so a student is never flagged twice for the same period.
        $openflag = $DB->get_record_sql(
            "SELECT r.id, MAX(p.created) AS latest
               FROM {local_forumcare_report} r
               JOIN {local_forumcare_flagpost} fp ON fp.reportid = r.id
               JOIN {forum_posts} p ON p.id = fp.postid
              WHERE r.type = :type AND r.courseid = :courseid AND r.status = :status AND p.userid = :userid
           GROUP BY r.id
             HAVING MAX(p.created) >= :since
           ORDER BY MAX(p.created) DESC",
            [
                'type' => self::TYPE,
                'courseid' => $post->course,
                'status' => 'pending',
                'userid' => $post->userid,
                'since' => $since,
            ],
            IGNORE_MULTIPLE
        );
        if ($openflag) {
            self::add_post((int) $openflag->id, (int) $post->id);
            return (int) $openflag->id;
        }

        // The student's replies in the window, in every forum of the course where forum care
        // is on, that are in no flag yet. Replies written before the feature was installed
        // count too, but never more than one window back.
        $candidates = $DB->get_records_sql(
            "SELECT p.id, p.discussion, p.created, p.message, d.forum
               FROM {forum_posts} p
               JOIN {forum_discussions} d ON d.id = p.discussion
               JOIN {local_forumcare_forum} fc ON fc.forumid = d.forum AND fc.enabled = 1
          LEFT JOIN {local_forumcare_flagpost} fp ON fp.postid = p.id
              WHERE d.course = :courseid AND p.userid = :userid AND p.parent <> 0 AND p.deleted = 0
                    AND p.created >= :since AND p.created <= :until AND fp.id IS NULL
           ORDER BY p.created, p.id",
            ['courseid' => $post->course, 'userid' => $post->userid, 'since' => $since, 'until' => $post->created]
        );
        $short = [];
        foreach ($candidates as $candidate) {
            if (
                (int) $candidate->id === (int) $post->id
                || self::is_short((string) $candidate->message, $settings->words, $settings->chars)
            ) {
                $short[] = $candidate;
            }
        }
        if (count($short) < $settings->count) {
            return null;
        }

        return self::create_flag($post, $short);
    }

    /**
     * Record a new flag on its posts and announce it.
     *
     * The flag is anchored on the oldest reply, in that reply's forum.
     *
     * @param \stdClass $post The reply that tipped it, with forum and course.
     * @param \stdClass[] $posts The short replies in the window (with forum), oldest first.
     * @return int|null The new flag's id, or null when the forum has no course module.
     */
    protected static function create_flag(\stdClass $post, array $posts): ?int {
        global $DB;

        $anchor = reset($posts);
        $cm = get_coursemodule_from_instance('forum', $anchor->forum, $post->course, false, IGNORE_MISSING);
        if (!$cm) {
            return null;
        }

        $transaction = $DB->start_delegated_transaction();
        $now = time();
        $flagid = (int) $DB->insert_record('local_forumcare_report', (object) [
            'postid' => $anchor->id,
            'discussionid' => $anchor->discussion,
            'forumid' => $anchor->forum,
            'courseid' => $post->course,
            'reporterid' => self::REPORTER_ID,
            // Flags have no report reason.
            'reasonid' => 0,
            'type' => self::TYPE,
            'comment' => null,
            'status' => 'pending',
            'timecreated' => $now,
        ]);
        foreach ($posts as $flagged) {
            self::add_post($flagid, (int) $flagged->id);
        }

        \local_forumcare\event\post_reported::create([
            'context' => \context_module::instance($cm->id),
            'userid' => 0,
            'objectid' => $flagid,
            'relateduserid' => (int) $post->userid,
            'other' => ['postid' => (int) $anchor->id, 'autoreport' => 1, 'type' => self::TYPE],
        ])->trigger();

        $transaction->allow_commit();
        return $flagid;
    }

    /**
     * List a post on a flag.
     *
     * @param int $flagid
     * @param int $postid
     * @return void
     */
    protected static function add_post(int $flagid, int $postid): void {
        global $DB;
        if (!$DB->record_exists('local_forumcare_flagpost', ['postid' => $postid])) {
            $DB->insert_record('local_forumcare_flagpost', (object) [
                'reportid' => $flagid,
                'postid' => $postid,
                'timecreated' => time(),
            ]);
        }
    }

    /**
     * The posts of each flag, oldest first.
     *
     * Each has id, discussion, forumid, groupid (of its discussion, null when the discussion is gone),
     * created, deleted and message (the original text when the post is hidden pending review or removed
     * by a moderator), with hidden and removed flags, and userid (the author, also of a removed post).
     *
     * A flag collects a student's short replies from the whole course. Given a viewer, only the replies
     * in discussions the viewer may see under separate groups are returned.
     *
     * @param int[] $flagids
     * @param int $viewerid The moderator looking, or 0 for every post.
     * @return array flag id => list of post records
     */
    public static function get_flag_posts(array $flagids, int $viewerid = 0): array {
        global $DB;
        $result = array_fill_keys($flagids, []);
        if (!$flagids) {
            return $result;
        }
        [$insql, $params] = $DB->get_in_or_equal($flagids, SQL_PARAMS_NAMED);
        $rows = $DB->get_records_sql(
            "SELECT fp.id AS fpid, fp.reportid, r.courseid, fp.postid AS id, p.discussion, d.forum, d.groupid, p.message,
                    p.created, p.deleted, p.userid, h.id AS hiddenid, h.originalmessage, rm.id AS removedid,
                    rm.discussionid AS removeddiscussion, rm.forumid AS removedforum, rm.message AS removedmessage,
                    rm.created AS removedcreated, rm.userid AS removeduserid
               FROM {local_forumcare_flagpost} fp
               JOIN {local_forumcare_report} r ON r.id = fp.reportid
          LEFT JOIN {forum_posts} p ON p.id = fp.postid
          LEFT JOIN {local_forumcare_hidden} h ON h.postid = fp.postid
          LEFT JOIN {" . removal::TABLE . "} rm ON rm.postid = fp.postid
          LEFT JOIN {forum_discussions} d ON d.id = COALESCE(rm.discussionid, p.discussion)
              WHERE fp.reportid $insql AND (p.id IS NOT NULL OR rm.id IS NOT NULL)
           ORDER BY COALESCE(rm.created, p.created), fp.postid",
            $params
        );
        $restricted = [];
        foreach ($rows as $row) {
            $post = (object) [
                'id' => (int) $row->id,
                'removed' => !empty($row->removedid),
                'hidden' => !empty($row->hiddenid),
                'groupid' => $row->groupid === null ? null : (int) $row->groupid,
            ];
            if ($post->removed) {
                $post->discussion = (int) $row->removeddiscussion;
                $post->forumid = (int) $row->removedforum;
                $post->message = (string) $row->removedmessage;
                $post->created = (int) $row->removedcreated;
                $post->userid = (int) $row->removeduserid;
                $post->deleted = 0;
            } else {
                $post->discussion = (int) $row->discussion;
                $post->forumid = (int) $row->forum;
                $post->message = $post->hidden ? (string) $row->originalmessage : (string) $row->message;
                $post->created = (int) $row->created;
                $post->userid = (int) $row->userid;
                $post->deleted = (int) $row->deleted;
            }
            if ($viewerid) {
                $courseid = (int) $row->courseid;
                $restricted[$courseid] ??= helper::get_group_restricted_forums($courseid, $viewerid);
                if (!helper::can_see_in_groups($restricted[$courseid], $post->forumid, $post->groupid)) {
                    continue;
                }
            }
            $result[(int) $row->reportid][] = $post;
        }
        return $result;
    }

    /**
     * The student a flag is about.
     *
     * @param \stdClass $flag The flag (local_forumcare_report row).
     * @return int
     */
    public static function get_flag_userid(\stdClass $flag): int {
        $posts = self::get_flag_posts([(int) $flag->id])[(int) $flag->id];
        foreach ($posts as $post) {
            if ($post->removed || !$post->deleted) {
                return $post->userid;
            }
        }
        return 0;
    }

    /**
     * Remove flag-post rows whose flag or post no longer exists, and flags left with no posts.
     *
     * @return void
     */
    public static function sweep_orphans(): void {
        global $DB;
        $DB->delete_records_select(
            'local_forumcare_flagpost',
            'reportid NOT IN (SELECT id FROM {local_forumcare_report})
             OR (postid NOT IN (SELECT id FROM {forum_posts}) AND postid NOT IN (SELECT postid FROM {' . removal::TABLE . '}))'
        );
        // A flag whose posts are all gone has nothing left to show.
        $DB->delete_records_select(
            'local_forumcare_report',
            'type = :type AND id NOT IN (SELECT reportid FROM {local_forumcare_flagpost})',
            ['type' => self::TYPE]
        );
    }
}
