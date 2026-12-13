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
 * Shared moderation logic used by both the automatic threshold checks
 * (triggered from report submission) and the manual moderator actions
 * on the review page, so the two paths can't drift apart.
 *
 * @package    local_forumcare
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class helper {
    /** @var string Placeholder message shown when a post was auto-hidden by the report threshold. */
    const HIDDEN_PLACEHOLDER_LANGKEY = 'hiddenpostplaceholder';

    /** @var string Placeholder message shown when a moderator manually hid the post. */
    const HIDDEN_PLACEHOLDER_MANUAL_LANGKEY = 'hiddenpostplaceholdermanual';

    /** @var string[] Threshold names that can be overridden per-forum. */
    const PER_FORUM_THRESHOLDS = ['threshold_hide', 'threshold_suspend', 'threshold_frivolous'];

    /** @var string[] Short-reply detection settings a course may override (NULL = the site default). */
    const COURSE_SHORTREPLY = [
        'shortreply_enabled', 'shortreply_words', 'shortreply_chars', 'shortreply_count', 'shortreply_window',
    ];

    /**
     * Whether forum care is enabled site-wide. This is a master switch:
     * when off, no forum can report regardless of its own opt-in setting.
     *
     * @return bool
     */
    public static function is_site_enabled(): bool {
        return (bool) get_config('local_forumcare', 'enabled');
    }

    /**
     * Whether forum care reporting is enabled for a given forum instance.
     * Disabled by default unless a teacher/manager has explicitly opted in.
     *
     * @param int $forumid
     * @return bool
     */
    public static function is_enabled_for_forum(int $forumid): bool {
        global $DB;
        return (bool) $DB->get_field('local_forumcare_forum', 'enabled', ['forumid' => $forumid]);
    }

    /**
     * Whether reporting can currently be used in a given forum: requires
     * both the site-wide switch and the per-forum opt-in to be enabled.
     *
     * @param int $forumid
     * @return bool
     */
    public static function can_report_in_forum(int $forumid): bool {
        return self::is_site_enabled() && self::is_enabled_for_forum($forumid);
    }

    /**
     * Enable or disable forum care reporting for a given forum instance.
     *
     * @param int $forumid
     * @param bool $enabled
     * @return void
     */
    public static function set_forum_enabled(int $forumid, bool $enabled): void {
        self::save_forum_record($forumid, ['enabled' => $enabled ? 1 : 0]);
    }

    /**
     * Set per-forum threshold overrides. A value of 0 disables that
     * protection for this forum; pass null to fall back to the site default.
     *
     * @param int $forumid
     * @param array $thresholds Map of threshold name (self::PER_FORUM_THRESHOLDS) to int|null.
     * @return void
     */
    public static function set_forum_thresholds(int $forumid, array $thresholds): void {
        $values = [];
        foreach (self::PER_FORUM_THRESHOLDS as $name) {
            if (array_key_exists($name, $thresholds)) {
                $values[$name] = $thresholds[$name] === null ? null : (int) $thresholds[$name];
            }
        }
        self::save_forum_record($forumid, $values);
    }

    /**
     * Resolve the effective threshold value for a forum: the per-forum
     * override if set, otherwise the site-wide default.
     *
     * @param int $forumid
     * @param string $name One of self::PER_FORUM_THRESHOLDS.
     * @return int
     */
    public static function get_threshold(int $forumid, string $name): int {
        global $DB;

        if (in_array($name, self::PER_FORUM_THRESHOLDS, true)) {
            $override = $DB->get_field('local_forumcare_forum', $name, ['forumid' => $forumid]);
            if ($override !== false && $override !== null) {
                return (int) $override;
            }
        }

        return (int) get_config('local_forumcare', $name);
    }

    /**
     * Insert or update the per-forum settings row with the given field values.
     *
     * @param int $forumid
     * @param array $values
     * @return void
     */
    private static function save_forum_record(int $forumid, array $values): void {
        global $DB;

        $record = $DB->get_record('local_forumcare_forum', ['forumid' => $forumid]);
        if ($record) {
            foreach ($values as $key => $value) {
                $record->$key = $value;
            }
            $record->timemodified = time();
            $DB->update_record('local_forumcare_forum', $record);
        } else {
            $record = (object) array_merge([
                'forumid' => $forumid,
                'enabled' => 0,
                'threshold_hide' => null,
                'threshold_suspend' => null,
                'threshold_frivolous' => null,
            ], $values);
            $record->timemodified = time();
            $DB->insert_record('local_forumcare_forum', $record);
        }
    }

    /**
     * Whether a course has opted to override the site-wide default report
     * reasons with its own course-specific list.
     *
     * @param int $courseid
     * @return bool
     */
    public static function is_course_overriding_reasons(int $courseid): bool {
        global $DB;
        return (bool) $DB->get_field('local_forumcare_course', 'override_reasons', ['courseid' => $courseid]);
    }

    /**
     * Set whether a course overrides the site-wide default report reasons.
     *
     * @param int $courseid
     * @param bool $override
     * @return void
     */
    public static function set_course_override_reasons(int $courseid, bool $override): void {
        global $DB;

        $record = $DB->get_record('local_forumcare_course', ['courseid' => $courseid]);
        if ($record) {
            $record->override_reasons = $override ? 1 : 0;
            $record->timemodified = time();
            $DB->update_record('local_forumcare_course', $record);
        } else {
            $DB->insert_record('local_forumcare_course', (object) [
                'courseid' => $courseid,
                'override_reasons' => $override ? 1 : 0,
                'timemodified' => time(),
            ]);
        }
    }

    /**
     * The effective value of a short-reply setting in a course: the course's
     * override if it has one, otherwise the site default.
     *
     * @param int $courseid
     * @param string $name One of self::COURSE_SHORTREPLY.
     * @return int
     */
    public static function get_course_shortreply_setting(int $courseid, string $name): int {
        global $DB;

        if (!in_array($name, self::COURSE_SHORTREPLY, true)) {
            throw new \coding_exception('Unknown short-reply setting: ' . $name);
        }
        $override = $DB->get_field('local_forumcare_course', $name, ['courseid' => $courseid]);
        if ($override !== false && $override !== null) {
            return (int) $override;
        }
        return (int) get_config('local_forumcare', $name);
    }

    /**
     * Set a course's short-reply overrides. A value equal to the site default is
     * stored as NULL, so the course follows later changes to the default.
     *
     * @param int $courseid
     * @param array $values Map of setting name (self::COURSE_SHORTREPLY) to int|null.
     * @return void
     */
    public static function set_course_shortreply_settings(int $courseid, array $values): void {
        global $DB;

        $changes = [];
        foreach (self::COURSE_SHORTREPLY as $name) {
            if (!array_key_exists($name, $values)) {
                continue;
            }
            $value = $values[$name] === null ? null : max(0, (int) $values[$name]);
            if ($name === 'shortreply_enabled' && $value !== null) {
                $value = $value ? 1 : 0;
            }
            if ($value !== null && $value === (int) get_config('local_forumcare', $name)) {
                $value = null;
            }
            $changes[$name] = $value;
        }

        $record = $DB->get_record('local_forumcare_course', ['courseid' => $courseid]);
        if ($record) {
            foreach ($changes as $name => $value) {
                $record->$name = $value;
            }
            $record->timemodified = time();
            $DB->update_record('local_forumcare_course', $record);
        } else {
            $DB->insert_record('local_forumcare_course', (object) array_merge(
                ['courseid' => $courseid, 'override_reasons' => 0, 'timemodified' => time()],
                array_fill_keys(self::COURSE_SHORTREPLY, null),
                $changes
            ));
        }
    }

    /**
     * Get the enabled report reasons that should be offered to a reporter in
     * a given course: the course's own reasons if it overrides the site
     * defaults, otherwise the site-wide default reasons.
     *
     * @param int $courseid
     * @return \stdClass[]
     */
    public static function get_reasons_for_course(int $courseid): array {
        global $DB;

        if (self::is_course_overriding_reasons($courseid)) {
            return array_values($DB->get_records(
                'local_forumcare_reason',
                ['courseid' => $courseid, 'enabled' => 1],
                'sortorder ASC, id ASC'
            ));
        }

        $sql = "SELECT * FROM {local_forumcare_reason} WHERE courseid IS NULL AND enabled = 1
                 ORDER BY sortorder ASC, id ASC";
        return array_values($DB->get_records_sql($sql));
    }

    /**
     * Whether any report references the given reason. Used to prevent a reason
     * from being hard-deleted while reports still point at it, which would drop
     * those reports from the review queue's inner join to the reason table.
     *
     * @param int $reasonid
     * @return bool
     */
    public static function reason_has_reports(int $reasonid): bool {
        global $DB;
        return $DB->record_exists('local_forumcare_report', ['reasonid' => $reasonid]);
    }

    /**
     * Count open (status=pending) reports filed against a single post.
     *
     * @param int $postid
     * @return int
     */
    public static function count_open_reports_for_post(int $postid): int {
        global $DB;
        // Short-reply flags are not reports against the post: they never hide it.
        return $DB->count_records('local_forumcare_report', [
            'postid' => $postid,
            'status' => 'pending',
            'type' => shortreplies::TYPE_POST,
        ]);
    }

    /**
     * Count the distinct reporters who have open reports against a user's posts
     * within a single course. Counting reporters (not raw reports) means the
     * suspend threshold reflects how many different people complained, so one
     * person reporting many of the author's posts cannot reach it alone.
     *
     * @param int $userid The post author (reportee).
     * @param int $courseid
     * @return int
     */
    public static function count_open_reports_against_user_in_course(int $userid, int $courseid): int {
        global $DB;
        $sql = "SELECT COUNT(DISTINCT r.reporterid)
                  FROM {local_forumcare_report} r
                  JOIN {forum_posts} p ON p.id = r.postid
                 WHERE p.userid = :userid AND r.courseid = :courseid AND r.status = :status AND r.type = :type";
        return (int) $DB->count_records_sql($sql, [
            'userid' => $userid,
            'courseid' => $courseid,
            'status' => 'pending',
            'type' => shortreplies::TYPE_POST,
        ]);
    }

    /**
     * Count the distinct reporters who have open reports against a user's posts
     * across the whole site. As with the per-course counter, counting reporters
     * rather than reports stops a single person from reaching the threshold alone.
     *
     * @param int $userid The post author (reportee).
     * @return int
     */
    public static function count_open_reports_against_user_sitewide(int $userid): int {
        global $DB;
        $sql = "SELECT COUNT(DISTINCT r.reporterid)
                  FROM {local_forumcare_report} r
                  JOIN {forum_posts} p ON p.id = r.postid
                 WHERE p.userid = :userid AND r.status = :status AND r.type = :type";
        return (int) $DB->count_records_sql($sql, [
            'userid' => $userid,
            'status' => 'pending',
            'type' => shortreplies::TYPE_POST,
        ]);
    }

    /**
     * Count reports a user has filed that have been marked frivolous.
     *
     * @param int $reporterid
     * @return int
     */
    public static function count_frivolous_reports_by_user(int $reporterid): int {
        global $DB;
        return $DB->count_records('local_forumcare_report', [
            'reporterid' => $reporterid,
            'outcome' => 'frivolous',
        ]);
    }

    /**
     * Whether a user is currently blocked from submitting new reports
     * because they have reached the configured frivolous-report threshold.
     *
     * @param int $reporterid
     * @param int $forumid The forum they're trying to report in, used to resolve
     *                      a per-forum threshold override if one is set.
     * @return bool
     */
    public static function is_reporter_blocked(int $reporterid, int $forumid): bool {
        $threshold = self::get_threshold($forumid, 'threshold_frivolous');
        if ($threshold <= 0) {
            return false;
        }
        return self::count_frivolous_reports_by_user($reporterid) >= $threshold;
    }

    /**
     * Check report thresholds against the post and its author, and apply
     * automatic enforcement (hide post / suspend enrolment) if reached.
     *
     * @param \stdClass $post
     * @param \stdClass $discussion
     * @return void
     */
    public static function enforce_thresholds(\stdClass $post, \stdClass $discussion): void {
        $hidethreshold = self::get_threshold($discussion->forum, 'threshold_hide');
        if ($hidethreshold > 0 && self::count_open_reports_for_post($post->id) >= $hidethreshold) {
            self::hide_post($post->id, 0, true);
        }

        // Course moderators and site admins are never suspension targets, so
        // reporters cannot use the thresholds to lock out the people reviewing them.
        if (self::is_protected_from_suspension((int) $post->userid, (int) $discussion->course)) {
            return;
        }

        $coursesuspendthreshold = self::get_threshold($discussion->forum, 'threshold_suspend');
        if ($coursesuspendthreshold > 0) {
            $count = self::count_open_reports_against_user_in_course($post->userid, $discussion->course);
            if ($count >= $coursesuspendthreshold) {
                self::suspend_course($post->userid, $discussion->course, 0, true);
            }
        }

        // Site-wide auto-suspension is deliberately admin-only and not overridable per-forum.
        // It locks the whole account, so it also spares anyone who moderates anywhere on the
        // site, not only in this course.
        $sitewidethreshold = (int) get_config('local_forumcare', 'threshold_suspend_sitewide');
        if ($sitewidethreshold > 0) {
            $count = self::count_open_reports_against_user_sitewide($post->userid);
            if ($count >= $sitewidethreshold && !self::is_protected_from_sitewide_suspension((int) $post->userid)) {
                self::suspend_sitewide($post->userid, 0, true);
            }
        }
    }

    /**
     * Hide a post: back up its original content and overwrite it with a placeholder.
     * No-op if the post is already hidden.
     *
     * @param int $postid
     * @param int $hiddenby 0 for automatic/system, otherwise the acting userid.
     * @param bool $automatic
     * @return void
     */
    public static function hide_post(int $postid, int $hiddenby, bool $automatic): void {
        global $DB;

        if ($DB->record_exists('local_forumcare_hidden', ['postid' => $postid])) {
            return;
        }

        $post = $DB->get_record('forum_posts', ['id' => $postid], '*', MUST_EXIST);

        $langkey = $automatic ? self::HIDDEN_PLACEHOLDER_LANGKEY : self::HIDDEN_PLACEHOLDER_MANUAL_LANGKEY;
        $placeholder = self::render_placeholder($langkey);

        $backup = new \stdClass();
        $backup->postid = $postid;
        $backup->originalmessage = $post->message;
        $backup->originalmessageformat = $post->messageformat;
        $backup->originalmessagetrust = $post->messagetrust;
        $backup->hiddenby = $hiddenby;
        $backup->timehidden = time();
        $backup->placeholder = $placeholder;
        $backupid = $DB->insert_record('local_forumcare_hidden', $backup);

        $update = new \stdClass();
        $update->id = $postid;
        $update->message = $placeholder;
        $update->messageformat = FORMAT_HTML;
        $update->messagetrust = 0;
        $DB->update_record('forum_posts', $update);

        $event = \local_forumcare\event\post_hidden::create([
            'context' => \context_system::instance(),
            'objectid' => $backupid,
            'other' => ['postid' => $postid, 'automatic' => $automatic],
        ]);
        $event->trigger();
    }

    /**
     * Restore a previously hidden post's original content.
     *
     * @param int $postid
     * @return void
     */
    public static function unhide_post(int $postid): void {
        global $DB;

        $backup = $DB->get_record('local_forumcare_hidden', ['postid' => $postid]);
        if (!$backup) {
            return;
        }

        // Core has deleted (or privacy-erased) the post: its content must not
        // come back, so drop the backup instead of writing it into the post.
        if ($DB->get_field('forum_posts', 'deleted', ['id' => $postid])) {
            $DB->delete_records('local_forumcare_hidden', ['postid' => $postid]);
            return;
        }

        $update = new \stdClass();
        $update->id = $postid;
        $update->message = $backup->originalmessage;
        $update->messageformat = $backup->originalmessageformat;
        $update->messagetrust = $backup->originalmessagetrust;
        $DB->update_record('forum_posts', $update);

        $DB->delete_records('local_forumcare_hidden', ['postid' => $postid]);
    }

    /**
     * The placeholder HTML written over a hidden post's message.
     *
     * @param string $langkey One of the HIDDEN_PLACEHOLDER_* lang keys.
     * @return string
     */
    protected static function render_placeholder(string $langkey): string {
        return \html_writer::div(get_string($langkey, 'local_forumcare'), 'alert alert-info');
    }

    /**
     * Reduce a post message to whitespace-normalised plain text, so an editor
     * round trip of the same placeholder (reformatted markup) compares equal.
     *
     * @param string $message
     * @return string
     */
    protected static function normalise_message_text(string $message): string {
        return trim(preg_replace('/\s+/u', ' ', html_to_text($message, 0, false)));
    }

    /**
     * Whether a saved post message is (an editor round trip of) the placeholder
     * this plugin wrote over the hidden post.
     *
     * The message is compared with the exact placeholder stored when it was
     * written, not with the lang string re-derived now: the post may have been
     * hidden in another user's language, or the string may have been customised
     * since. Rows hidden before that text was stored (null) fall back to the
     * lang strings in the current and the English language.
     *
     * @param string $message The saved post message.
     * @param string|null $storedplaceholder The placeholder recorded in the backup row.
     * @return bool
     */
    protected static function is_placeholder_message(string $message, ?string $storedplaceholder): bool {
        $text = self::normalise_message_text($message);
        if ($storedplaceholder !== null && $storedplaceholder !== '') {
            if ($text === self::normalise_message_text($storedplaceholder)) {
                return true;
            }
        }
        $manager = get_string_manager();
        foreach ([self::HIDDEN_PLACEHOLDER_LANGKEY, self::HIDDEN_PLACEHOLDER_MANUAL_LANGKEY] as $key) {
            if (
                $text === trim(get_string($key, 'local_forumcare'))
                    || $text === trim($manager->get_string($key, 'local_forumcare', null, 'en'))
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Keep a hidden post hidden after its content was edited through mod_forum.
     *
     * The author (inside the edit window) or anyone with mod/forum:editanypost
     * can save over the placeholder. The newly saved text becomes the backed-up
     * original, so "Mark as OK" later restores the latest version rather than a
     * stale one, and the placeholder is put back on the live post. An edit that
     * leaves the placeholder itself unchanged (e.g. a subject-only edit) keeps
     * the existing backup.
     *
     * @param int $postid
     * @return void
     */
    public static function rehide_edited_post(int $postid): void {
        global $DB;

        $backup = $DB->get_record('local_forumcare_hidden', ['postid' => $postid]);
        if (!$backup) {
            return;
        }
        $post = $DB->get_record('forum_posts', ['id' => $postid]);
        if (!$post || !empty($post->deleted)) {
            return;
        }

        if (!self::is_placeholder_message((string) $post->message, $backup->placeholder ?? null)) {
            $backup->originalmessage = $post->message;
            $backup->originalmessageformat = $post->messageformat;
            $backup->originalmessagetrust = $post->messagetrust;
        }

        // Record the placeholder actually written, so the next edit is
        // recognised whatever the editor's language or later string changes.
        $langkey = empty($backup->hiddenby) ? self::HIDDEN_PLACEHOLDER_LANGKEY : self::HIDDEN_PLACEHOLDER_MANUAL_LANGKEY;
        $placeholder = self::render_placeholder($langkey);
        $backup->placeholder = $placeholder;
        $DB->update_record('local_forumcare_hidden', $backup);

        $DB->update_record('forum_posts', (object) [
            'id' => $postid,
            'message' => $placeholder,
            'messageformat' => FORMAT_HTML,
            'messagetrust' => 0,
        ]);
    }

    /**
     * Whether a user can see a forum post, using mod_forum's own rules (groups,
     * private replies, deleted posts, timed discussions).
     *
     * @param \stdClass $post forum_posts record
     * @param \stdClass $discussion forum_discussions record
     * @param \stdClass $forum forum record
     * @param \stdClass|\cm_info $cm
     * @param \stdClass $user
     * @return bool
     */
    public static function user_can_see_post(\stdClass $post, \stdClass $discussion, \stdClass $forum, $cm, \stdClass $user): bool {
        global $CFG;
        require_once($CFG->dirroot . '/mod/forum/lib.php');

        if (!empty($post->deleted)) {
            return false;
        }
        return (bool) forum_user_can_see_post($forum, $discussion, $post, $user, $cm);
    }

    /**
     * Whether a user must never be suspended by this plugin in a course: site
     * admins, and anyone who moderates the course (reviews reports or can edit
     * the course). This stops students using the thresholds, or a non-editing
     * teacher using the manual action, to lock out a higher role.
     *
     * @param int $userid
     * @param int $courseid
     * @return bool
     */
    public static function is_protected_from_suspension(int $userid, int $courseid): bool {
        if (is_siteadmin($userid)) {
            return true;
        }
        $coursecontext = \context_course::instance($courseid);
        return has_capability('local/forumcare:reviewreports', $coursecontext, $userid)
            || has_capability('moodle/course:update', $coursecontext, $userid)
            || has_capability('local/forumcare:suspendsitewide', \context_system::instance(), $userid);
    }

    /**
     * Whether a user must never be suspended site-wide by this plugin. A site-wide
     * suspension locks the whole account, so a role held in the reporting course is
     * not enough to decide: this protects site admins, holders of
     * local/forumcare:suspendsitewide, anyone who reviews reports or can edit any
     * course (course or category role), and anyone with a role assigned at system
     * or category level.
     *
     * @param int $userid
     * @return bool
     */
    public static function is_protected_from_sitewide_suspension(int $userid): bool {
        global $DB;

        if (is_siteadmin($userid)) {
            return true;
        }
        if (has_capability('local/forumcare:suspendsitewide', \context_system::instance(), $userid)) {
            return true;
        }
        foreach (['local/forumcare:reviewreports', 'moodle/course:update'] as $capability) {
            if (!empty(get_user_capability_course($capability, $userid, true, '', '', 1))) {
                return true;
            }
        }

        $sql = "SELECT 1
                  FROM {role_assignments} ra
                  JOIN {context} ctx ON ctx.id = ra.contextid
                 WHERE ra.userid = :userid AND ctx.contextlevel IN (:system, :category)";
        return $DB->record_exists_sql($sql, [
            'userid' => $userid,
            'system' => CONTEXT_SYSTEM,
            'category' => CONTEXT_COURSECAT,
        ]);
    }

    /**
     * Forums in a course where a moderator may only see reports on their own
     * groups' discussions: those in separate groups mode, when the user lacks
     * moodle/site:accessallgroups in the forum. Mirrors mod_forum's own rule
     * (forum_user_can_see_group_discussion): a discussion with groupid > 0 needs
     * membership of that group, and "all participants" discussions are open.
     *
     * @param int $courseid
     * @param int $userid
     * @return array [int[] restricted forum ids, int[] ids of the user's groups in the course]
     */
    public static function get_group_restricted_forums(int $courseid, int $userid): array {
        $modinfo = get_fast_modinfo($courseid, $userid);
        $forumids = [];
        foreach ($modinfo->get_instances_of('forum') as $forumid => $cm) {
            if ($cm->effectivegroupmode != SEPARATEGROUPS) {
                continue;
            }
            if (has_capability('moodle/site:accessallgroups', $cm->context, $userid)) {
                continue;
            }
            $forumids[] = (int) $forumid;
        }

        $groupids = [];
        if ($forumids) {
            $groupids = array_map('intval', array_keys(groups_get_all_groups($courseid, $userid)));
        }
        return [$forumids, $groupids];
    }

    /**
     * Whether a discussion is one a moderator may see under separate groups.
     *
     * @param array $restricted get_group_restricted_forums() for the moderator in the course.
     * @param int $forumid The discussion's forum.
     * @param int|null $groupid The discussion's group; null when the discussion no longer exists.
     * @return bool
     */
    public static function can_see_in_groups(array $restricted, int $forumid, ?int $groupid): bool {
        [$forumids, $groupids] = $restricted;
        if (!in_array($forumid, $forumids, true)) {
            return true;
        }
        if ($groupid === null) {
            return false;
        }
        return $groupid <= 0 || in_array($groupid, $groupids, true);
    }

    /**
     * SQL condition limiting report rows to the discussions a moderator may see
     * under separate groups (see get_group_restricted_forums()).
     *
     * @param int $courseid
     * @param int $userid
     * @param string $forumfield SQL expression holding the report's forum id.
     * @param string $groupfield SQL expression holding the discussion's group id.
     * @return array [string sql, array named params]
     */
    public static function get_group_restriction_sql(int $courseid, int $userid, string $forumfield, string $groupfield): array {
        global $DB;

        [$forumids, $groupids] = self::get_group_restricted_forums($courseid, $userid);
        if (!$forumids) {
            return ['1 = 1', []];
        }

        [$notinsql, $params] = $DB->get_in_or_equal($forumids, SQL_PARAMS_NAMED, 'fcgrpforum', false);
        $conditions = ["$forumfield $notinsql", "$groupfield <= 0"];
        if ($groupids) {
            [$insql, $groupparams] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'fcgrpgroup');
            $conditions[] = "$groupfield $insql";
            $params += $groupparams;
        }
        return ['(' . implode(' OR ', $conditions) . ')', $params];
    }

    /**
     * Whether a moderator may see and act on a report, given the group mode of
     * its forum (see get_group_restricted_forums()).
     *
     * @param \stdClass $report local_forumcare_report record
     * @param int $userid
     * @return bool
     */
    public static function can_moderate_report_group(\stdClass $report, int $userid): bool {
        global $DB;

        if ($report->type === shortreplies::TYPE) {
            // A flag spans the course: the moderator sees, and acts on, the replies in their groups.
            return (bool) shortreplies::get_flag_posts([(int) $report->id], $userid)[(int) $report->id];
        }

        [$forumids, $groupids] = self::get_group_restricted_forums((int) $report->courseid, $userid);
        if (!in_array((int) $report->forumid, $forumids, true)) {
            return true;
        }

        $groupid = $DB->get_field('forum_discussions', 'groupid', ['id' => $report->discussionid]);
        if ($groupid === false) {
            return false;
        }
        return (int) $groupid <= 0 || in_array((int) $groupid, $groupids, true);
    }

    /**
     * Throw unless a moderator may act on a report under its forum's group mode.
     *
     * @param \stdClass $report local_forumcare_report record
     * @param int $userid
     * @return void
     * @throws \moodle_exception errorreportothergroup
     */
    public static function require_can_moderate_report_group(\stdClass $report, int $userid): void {
        if (!self::can_moderate_report_group($report, $userid)) {
            throw new \moodle_exception('errorreportothergroup', 'local_forumcare');
        }
    }

    /**
     * Suspend a user's enrolment in a single course, across all of their
     * enrolment instances in that course.
     *
     * @param int $userid
     * @param int $courseid
     * @param int $actorid The user performing/triggering the suspension (0 = automatic).
     * @param bool $automatic
     * @return void
     */
    public static function suspend_course(int $userid, int $courseid, int $actorid, bool $automatic): void {
        global $DB;

        $sql = "SELECT e.*
                  FROM {enrol} e
                  JOIN {user_enrolments} ue ON ue.enrolid = e.id
                 WHERE e.courseid = :courseid AND ue.userid = :userid AND ue.status = :active";
        $instances = $DB->get_records_sql($sql, [
            'courseid' => $courseid,
            'userid' => $userid,
            'active' => ENROL_USER_ACTIVE,
        ]);

        foreach ($instances as $instance) {
            $plugin = enrol_get_plugin($instance->enrol);
            if ($plugin) {
                $plugin->update_user_enrol($instance, $userid, ENROL_USER_SUSPENDED);
            }
        }

        $event = \local_forumcare\event\user_suspended::create([
            'context' => \context_system::instance(),
            'userid' => $actorid,
            'relateduserid' => $userid,
            'other' => ['scope' => 'course', 'courseid' => $courseid, 'automatic' => $automatic],
        ]);
        $event->trigger();
    }

    /** @var string[] Valid moderator action values for apply_moderation(). */
    const VALID_MODERATION_ACTIONS = ['ok', 'suspend_course', 'suspend_site', 'frivolous', 'hide', 'remove', 'undo'];

    /**
     * Apply a moderator action to a report and fire the report_actioned event.
     *
     * Callers (the webservice and the review page) are responsible for their
     * own capability checks before calling this - including the extra
     * local/forumcare:suspendsitewide check for the suspend_site action.
     *
     * @param int $reportid
     * @param string $action One of self::VALID_MODERATION_ACTIONS.
     * @param int $actorid The reviewing user.
     * @return void
     */
    public static function apply_moderation(int $reportid, string $action, int $actorid): void {
        global $DB;

        if (!in_array($action, self::VALID_MODERATION_ACTIONS, true)) {
            throw new \coding_exception('Invalid forumcare moderation action: ' . $action);
        }

        $report = $DB->get_record('local_forumcare_report', ['id' => $reportid], '*', MUST_EXIST);

        if ($report->type === shortreplies::TYPE) {
            self::apply_flag_moderation($report, $action, $actorid);
            return;
        }
        // A removed post's report can only have the removal undone, which restores the post.
        $undoremoval = $report->outcome === 'removed' && $action === 'undo';
        if ($report->outcome === 'removed' && !$undoremoval) {
            throw new \moodle_exception('errorpostremoved', 'local_forumcare');
        }
        if (
            ($action === 'remove' || $undoremoval)
                && !self::can_remove_post_in_forum((int) $report->forumid, $actorid)
        ) {
            throw new \moodle_exception('errorcannotremovepost', 'local_forumcare');
        }
        if ($undoremoval) {
            // Reopens every report the removal closed, this one included.
            if (!removal::restore((int) $report->postid, $actorid)) {
                self::reopen_report($report);
            }
            self::trigger_report_actioned($report, $action, $actorid);
            return;
        }

        // A post forum care has removed (a sibling report reopened since) can only be judged again:
        // hiding or suspending would act on the placeholder and its guest author.
        if (removal::is_removed((int) $report->postid) && !in_array($action, ['ok', 'frivolous', 'undo'], true)) {
            throw new \moodle_exception('errorpostremoved', 'local_forumcare');
        }

        // Core may have deleted the post since it was reported: only closing the report is left then.
        $post = $DB->get_record('forum_posts', ['id' => $report->postid], '*', IGNORE_MISSING);
        if (!$post && !in_array($action, ['ok', 'frivolous', 'undo'], true)) {
            throw new \moodle_exception('errorpostremoved', 'local_forumcare');
        }

        if (
            ($action === 'suspend_course' || $action === 'suspend_site')
                && self::is_protected_from_suspension((int) $post->userid, (int) $report->courseid)
        ) {
            throw new \moodle_exception('errorcannotsuspendprivileged', 'local_forumcare');
        }
        if ($action === 'suspend_site' && self::is_protected_from_sitewide_suspension((int) $post->userid)) {
            throw new \moodle_exception('errorcannotsuspendsitewideprivileged', 'local_forumcare');
        }

        switch ($action) {
            case 'ok':
                self::unhide_post($report->postid);
                // Resolve every other open report against this same post too, not just the one actioned.
                $openreports = $DB->get_records('local_forumcare_report', [
                    'postid' => $report->postid,
                    'status' => 'pending',
                    'type' => shortreplies::TYPE_POST,
                ]);
                foreach ($openreports as $openreport) {
                    $openreport->status = 'reviewed';
                    $openreport->outcome = 'ok';
                    $openreport->reviewedby = $actorid;
                    $openreport->timereviewed = time();
                    $DB->update_record('local_forumcare_report', $openreport);
                }
                break;

            case 'suspend_course':
                self::suspend_course($post->userid, $report->courseid, $actorid, false);
                $report->outcome = 'suspendedcourse';
                $report->status = 'reviewed';
                $report->reviewedby = $actorid;
                $report->timereviewed = time();
                $DB->update_record('local_forumcare_report', $report);
                break;

            case 'suspend_site':
                self::suspend_sitewide($post->userid, $actorid, false);
                $report->outcome = 'suspendedsite';
                $report->status = 'reviewed';
                $report->reviewedby = $actorid;
                $report->timereviewed = time();
                $DB->update_record('local_forumcare_report', $report);
                break;

            case 'frivolous':
                $report->outcome = 'frivolous';
                $report->status = 'reviewed';
                $report->reviewedby = $actorid;
                $report->timereviewed = time();
                $DB->update_record('local_forumcare_report', $report);
                break;

            case 'hide':
                // Manual hide: lets a teacher hide a post immediately without
                // waiting for the auto-hide threshold to be reached. Does not
                // resolve the report itself - it stays pending for further action.
                self::hide_post($report->postid, $actorid, false);
                break;

            case 'remove':
                // The final decision: the post leaves the forum (a placeholder stays if it has
                // replies) and is kept in forum care's own table until the removal is undone.
                removal::remove($report, $actorid);
                break;

            case 'undo':
                // Put a reviewed report back into the pending queue. This does not
                // reverse any side effect already taken (e.g. an enrolment
                // suspension), only the report's own status/outcome.
                self::reopen_report($report);
                break;
        }

        self::trigger_report_actioned($report, $action, $actorid);
    }

    /**
     * Put a report back into the pending queue.
     *
     * @param \stdClass $report
     * @return void
     */
    protected static function reopen_report(\stdClass $report): void {
        global $DB;
        $report->status = 'pending';
        $report->outcome = null;
        $report->reviewedby = null;
        $report->timereviewed = null;
        $DB->update_record('local_forumcare_report', $report);
    }

    /**
     * Log a moderator's action on a report.
     *
     * @param \stdClass $report
     * @param string $action
     * @param int $actorid
     * @return void
     */
    protected static function trigger_report_actioned(\stdClass $report, string $action, int $actorid): void {
        \local_forumcare\event\report_actioned::create([
            'context' => \context_course::instance($report->courseid),
            'userid' => $actorid,
            'objectid' => $report->id,
            'other' => ['reportid' => $report->id, 'action' => $action],
        ])->trigger();
    }

    /**
     * Whether a user may remove reported posts in a forum for good: they need core's
     * "delete any post" in the forum as well as the right to review reports.
     *
     * @param int $forumid
     * @param int $userid
     * @return bool
     */
    public static function can_remove_post_in_forum(int $forumid, int $userid): bool {
        $cm = get_coursemodule_from_instance('forum', $forumid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            return false;
        }
        return has_capability('mod/forum:deleteanypost', \context_module::instance($cm->id), $userid);
    }

    /** @var string[] The moderation actions a short-replies flag accepts. */
    const FLAG_MODERATION_ACTIONS = ['ok', 'hide', 'remove', 'suspend_course', 'suspend_site', 'undo'];

    /**
     * Moderate a short-replies flag. The actions work on all of the flag's posts and on its student.
     *
     * - "Mark as OK" closes the flag and shows again the posts it hid that no other report holds hidden.
     * - "Hide posts" hides the posts pending review; the flag stays open.
     * - "Remove posts" removes every post on the flag (see removal) and closes it.
     * - "Suspend" suspends the student, in the course or site-wide, and closes the flag.
     * - "Undo this judgment" reopens the flag, putting back the posts it removed.
     *
     * It never touches the other reports against the flag's posts, apart from those a removal closes.
     *
     * @param \stdClass $report The flag (local_forumcare_report row of type shortreplies::TYPE).
     * @param string $action
     * @param int $actorid
     * @return void
     */
    protected static function apply_flag_moderation(\stdClass $report, string $action, int $actorid): void {
        global $DB;

        if (!in_array($action, self::FLAG_MODERATION_ACTIONS, true)) {
            throw new \moodle_exception('errorinvalidflagaction', 'local_forumcare');
        }
        if ($report->outcome === 'removed' && $action !== 'undo') {
            throw new \moodle_exception('errorpostremoved', 'local_forumcare');
        }
        // Only the replies the moderator may see under separate groups: the flag is shared across groups.
        $posts = shortreplies::get_flag_posts([(int) $report->id], $actorid)[(int) $report->id];
        // The posts still in the forum as the student's.
        $live = array_filter($posts, fn($post) => !$post->removed && !$post->deleted);

        switch ($action) {
            case 'ok':
                foreach ($live as $post) {
                    $otherreports = $DB->record_exists('local_forumcare_report', [
                        'postid' => $post->id,
                        'status' => 'pending',
                        'type' => shortreplies::TYPE_POST,
                    ]);
                    if ($post->hidden && !$otherreports) {
                        self::unhide_post($post->id);
                    }
                }
                self::close_report($report, 'ok', $actorid);
                break;

            case 'hide':
                foreach ($live as $post) {
                    self::hide_post($post->id, $actorid, false);
                }
                break;

            case 'remove':
                foreach ($live as $post) {
                    if (!self::can_remove_post_in_forum($post->forumid, $actorid)) {
                        throw new \moodle_exception('errorcannotremovepost', 'local_forumcare');
                    }
                }
                // Closed first: a pending flag would drop each post as core deletes it.
                self::close_report($report, 'removed', $actorid);
                foreach ($live as $post) {
                    try {
                        removal::remove_post($post->id, $actorid);
                    } catch (\moodle_exception $e) {
                        // Removed by someone else meanwhile: nothing left to do for this one.
                        if ($e->errorcode !== 'errorpostremoved') {
                            throw $e;
                        }
                    }
                }
                break;

            case 'suspend_course':
            case 'suspend_site':
                $userid = shortreplies::get_flag_userid($report);
                if (!$userid || self::is_protected_from_suspension($userid, (int) $report->courseid)) {
                    throw new \moodle_exception('errorcannotsuspendprivileged', 'local_forumcare');
                }
                if ($action === 'suspend_site') {
                    if (self::is_protected_from_sitewide_suspension($userid)) {
                        throw new \moodle_exception('errorcannotsuspendsitewideprivileged', 'local_forumcare');
                    }
                    self::suspend_sitewide($userid, $actorid, false);
                    self::close_report($report, 'suspendedsite', $actorid);
                } else {
                    self::suspend_course($userid, (int) $report->courseid, $actorid, false);
                    self::close_report($report, 'suspendedcourse', $actorid);
                }
                break;

            case 'undo':
                if ($report->outcome === 'removed') {
                    $removed = array_filter($posts, fn($post) => $post->removed);
                    foreach ($removed as $post) {
                        if (!self::can_remove_post_in_forum($post->forumid, $actorid)) {
                            throw new \moodle_exception('errorcannotremovepost', 'local_forumcare');
                        }
                    }
                    $failed = false;
                    foreach ($removed as $post) {
                        try {
                            removal::restore($post->id, $actorid);
                        } catch (\moodle_exception $e) {
                            if ($e->errorcode !== 'errorcannotrestorepost') {
                                throw $e;
                            }
                            $failed = true;
                        }
                    }
                    if ($failed) {
                        // The flag stays closed while a post it removed cannot go back, so the undo can be tried again.
                        throw new \moodle_exception('errorcannotrestorepost', 'local_forumcare');
                    }
                }
                self::reopen_report($report);
                break;
        }

        self::trigger_report_actioned($report, $action, $actorid);
    }

    /**
     * Close a report with a decision.
     *
     * @param \stdClass $report
     * @param string $outcome
     * @param int $actorid
     * @return void
     */
    protected static function close_report(\stdClass $report, string $outcome, int $actorid): void {
        global $DB;
        $report->status = 'reviewed';
        $report->outcome = $outcome;
        $report->reviewedby = $actorid;
        $report->timereviewed = time();
        $DB->update_record('local_forumcare_report', $report);
    }

    /**
     * Suspend a user's account site-wide.
     *
     * @param int $userid
     * @param int $actorid The user performing/triggering the suspension (0 = automatic).
     * @param bool $automatic
     * @return void
     */
    public static function suspend_sitewide(int $userid, int $actorid, bool $automatic): void {
        global $CFG;
        require_once($CFG->dirroot . '/user/lib.php');

        $user = \core_user::get_user($userid, '*', MUST_EXIST);
        $user->suspended = 1;
        if (method_exists(\core\user::class, 'update_user')) {
            // Moodle 5.3+: user_update_user() is deprecated (MDL-82650).
            \core\user::update_user($user, false, false);
        } else {
            user_update_user($user, false, false);
        }

        $event = \local_forumcare\event\user_suspended::create([
            'context' => \context_system::instance(),
            'userid' => $actorid,
            'relateduserid' => $userid,
            'other' => ['scope' => 'site', 'automatic' => $automatic],
        ]);
        $event->trigger();
    }
}
