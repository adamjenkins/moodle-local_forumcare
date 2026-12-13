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
 * Removing a reported post ("Removed by a moderator") and undoing that.
 *
 * Removing moves the post out of the forum into {local_forumcare_removed}: its row, its
 * discussion row when it was the first post, its ratings, tags, hidden-post backup, and
 * its files (copied into this plugin's file areas in the forum's context).
 *
 * - No replies: the post is deleted with core's forum functions (a first post takes its
 *   discussion with it), which also update read tracking, completion and the last post.
 * - Replies: the forum_posts row stays as a placeholder so the replies keep their place.
 *   It is marked deleted (core then offers no reply, rating, edit or export on it and shows
 *   no content) and is given to the guest user, so no count by author (completion, the
 *   summary report, whole-forum grading, forum_count_user_posts()) includes it. A first
 *   post's discussion is given to the guest user too, for the "discussions" completion rule.
 *
 * Restoring puts everything back under the post's original id, so reports, flags and links
 * keep pointing at it.
 *
 * @package    local_forumcare
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class removal {
    /** @var string Table holding the removed posts. */
    const TABLE = 'local_forumcare_removed';

    /** @var string[] mod_forum file area => this plugin's file area holding a removed post's files. */
    const FILEAREAS = ['attachment' => 'removedattachment', 'post' => 'removedpost'];

    /**
     * Whether a post is currently removed by a moderator.
     *
     * @param int $postid
     * @return bool
     */
    public static function is_removed(int $postid): bool {
        global $DB;
        return $DB->record_exists(self::TABLE, ['postid' => $postid]);
    }

    /**
     * Remove a reported post: keep its copy here, then delete it or leave the placeholder.
     *
     * Every pending report on the post, and the one acted on, is closed as "removed".
     *
     * @param \stdClass $report The report the moderator acted on.
     * @param int $actorid
     * @return void
     * @throws \moodle_exception errorpostremoved when the post is already removed or gone
     */
    public static function remove(\stdClass $report, int $actorid): void {
        self::remove_post((int) $report->postid, $actorid, (int) $report->id);
    }

    /**
     * Remove a post: keep its copy here, then delete it or leave the placeholder.
     *
     * Every pending report on the post, and the given one, is closed as "removed". The
     * moderator needs mod/forum:deleteanypost in the forum the post is in now.
     *
     * @param int $postid
     * @param int $actorid
     * @param int $reportid The report acted on, if any.
     * @return void
     * @throws \moodle_exception errorpostremoved when the post is already removed or gone,
     *     errorcannotremovepost when the moderator may not delete posts in its forum
     */
    public static function remove_post(int $postid, int $actorid, int $reportid = 0): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/forum/lib.php');
        require_once($CFG->dirroot . '/rating/lib.php');
        require_once($CFG->libdir . '/completionlib.php');

        $lock = self::get_lock($postid);
        try {
            $post = $DB->get_record('forum_posts', ['id' => $postid]);
            if (!$post || self::is_removed((int) $post->id)) {
                throw new \moodle_exception('errorpostremoved', 'local_forumcare');
            }
            $discussion = $DB->get_record('forum_discussions', ['id' => $post->discussion], '*', MUST_EXIST);
            $forum = $DB->get_record('forum', ['id' => $discussion->forum], '*', MUST_EXIST);
            $course = get_course($discussion->course);
            $cm = get_coursemodule_from_instance('forum', $forum->id, $course->id, false, MUST_EXIST);
            $context = \context_module::instance($cm->id);
            if (!has_capability('mod/forum:deleteanypost', $context, $actorid)) {
                throw new \moodle_exception('errorcannotremovepost', 'local_forumcare');
            }

            $transaction = $DB->start_delegated_transaction();
            try {
                self::remove_in_transaction($reportid, $post, $discussion, $forum, $course, $cm, $context, $actorid);
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
        } finally {
            $lock->release();
        }

        self::after_change($forum, $cm, $context, (int) $post->userid);
    }

    /**
     * The database part of remove(), run inside its transaction.
     *
     * @param int $reportid The report acted on, or 0.
     * @param \stdClass $post
     * @param \stdClass $discussion
     * @param \stdClass $forum
     * @param \stdClass $course
     * @param \stdClass|\cm_info $cm
     * @param \context_module $context
     * @param int $actorid
     * @return void
     */
    protected static function remove_in_transaction(
        int $reportid,
        \stdClass $post,
        \stdClass $discussion,
        \stdClass $forum,
        \stdClass $course,
        $cm,
        \context_module $context,
        int $actorid
    ): void {
        global $DB;

        $authorid = (int) $post->userid;
        $hasreplies = $DB->record_exists('forum_posts', ['parent' => $post->id]);
        $isfirst = empty($post->parent);
        $now = time();

        // Close every open report on the post, and the one acted on, as removed.
        $reports = $DB->get_records_select(
            'local_forumcare_report',
            'postid = :postid AND type = :type AND (status = :pending OR id = :reportid)',
            ['postid' => $post->id, 'type' => shortreplies::TYPE_POST, 'pending' => 'pending', 'reportid' => $reportid]
        );
        foreach ($reports as $row) {
            $row->status = 'reviewed';
            $row->outcome = 'removed';
            $row->reviewedby = $actorid;
            $row->timereviewed = $now;
            $DB->update_record('local_forumcare_report', $row);
        }

        // A post hidden pending review: its original text is in the hidden backup.
        $hidden = $DB->get_record('local_forumcare_hidden', ['postid' => $post->id]);
        // Other users' data goes into fields and tables of its own, for the privacy API: the discussion's
        // last poster is recalculated on restore, its subscribers are in local_forumcare_rmsub, the post's
        // raters in local_forumcare_rmrating, who hid it and a private reply's recipient in fields.
        $discussiondata = null;
        $subscriptions = [];
        if ($isfirst) {
            $discussiondata = clone $discussion;
            $discussiondata->usermodified = 0;
            $subscriptions = $DB->get_records('forum_discussion_subs', ['discussion' => $discussion->id]);
        }
        $postdata = clone $post;
        $postdata->privatereplyto = 0;
        $hiddendata = $hidden ? clone $hidden : null;
        if ($hiddendata) {
            unset($hiddendata->hiddenby);
        }
        $ratings = $DB->get_records('rating', [
            'contextid' => $context->id,
            'component' => 'mod_forum',
            'ratingarea' => 'post',
            'itemid' => $post->id,
        ]);
        $tags = \core_tag_tag::get_item_tags_array('mod_forum', 'forum_posts', $post->id);

        $removedid = $DB->insert_record(self::TABLE, (object) [
            'postid' => $post->id,
            'discussionid' => $discussion->id,
            'forumid' => $forum->id,
            'courseid' => $course->id,
            'userid' => $authorid,
            'subject' => \core_text::substr((string) $post->subject, 0, 255),
            'message' => $hidden ? $hidden->originalmessage : $post->message,
            'messageformat' => $hidden ? $hidden->originalmessageformat : $post->messageformat,
            'created' => $post->created,
            'placeholder' => $hasreplies ? 1 : 0,
            'postdata' => json_encode($postdata),
            'discussiondata' => $discussiondata ? json_encode($discussiondata) : null,
            'tagsdata' => json_encode(array_values($tags)),
            'hiddendata' => $hiddendata ? json_encode($hiddendata) : null,
            'hiddenby' => $hidden ? (int) $hidden->hiddenby : 0,
            'privatereplyto' => (int) ($post->privatereplyto ?? 0),
            'reportids' => json_encode(array_map('intval', array_keys($reports))),
            'removedby' => $actorid,
            'timeremoved' => $now,
        ]);

        foreach ($ratings as $rating) {
            $DB->insert_record('local_forumcare_rmrating', (object) [
                'removedid' => $removedid,
                'userid' => $rating->userid,
                'scaleid' => $rating->scaleid,
                'rating' => $rating->rating,
                'timecreated' => $rating->timecreated,
                'timemodified' => $rating->timemodified,
            ]);
        }
        foreach ($subscriptions as $subscription) {
            $DB->insert_record('local_forumcare_rmsub', (object) [
                'removedid' => $removedid,
                'userid' => $subscription->userid,
                'preference' => $subscription->preference,
            ]);
        }

        // The files are copied before core deletes them with the post.
        $fs = get_file_storage();
        foreach (self::FILEAREAS as $forumarea => $ownarea) {
            foreach ($fs->get_area_files($context->id, 'mod_forum', $forumarea, $post->id, 'id', false) as $file) {
                $fs->create_file_from_storedfile(
                    ['component' => 'local_forumcare', 'filearea' => $ownarea, 'itemid' => $removedid],
                    $file
                );
            }
        }

        $DB->delete_records('local_forumcare_hidden', ['postid' => $post->id]);
        shortreplies::remove_post((int) $post->id);

        if (!$hasreplies) {
            if ($isfirst) {
                forum_delete_discussion($discussion, false, $course, $cm, $forum);
            } else {
                forum_delete_post($post, false, $course, $cm, $forum);
            }
        } else {
            self::make_placeholder($post, $discussion, $context);
            $completion = new \completion_info($course);
            if (
                $completion->is_enabled($cm) == COMPLETION_TRACKING_AUTOMATIC
                    && ($forum->completiondiscussions || $forum->completionreplies || $forum->completionposts)
            ) {
                $completion->update_state($cm, COMPLETION_INCOMPLETE, $authorid);
            }
        }
    }

    /**
     * Turn a removed post that has replies into the anonymous placeholder.
     *
     * @param \stdClass $post
     * @param \stdClass $discussion
     * @param \context_module $context
     * @return void
     */
    protected static function make_placeholder(\stdClass $post, \stdClass $discussion, \context_module $context): void {
        global $CFG, $DB;

        $guestid = (int) $CFG->siteguest;
        $fs = get_file_storage();
        $fs->delete_area_files($context->id, 'mod_forum', 'attachment', $post->id);
        $fs->delete_area_files($context->id, 'mod_forum', 'post', $post->id);
        $rm = new \rating_manager();
        $rm->delete_ratings((object) [
            'contextid' => $context->id,
            'component' => 'mod_forum',
            'ratingarea' => 'post',
            'itemid' => $post->id,
        ]);
        \core_tag_tag::remove_all_item_tags('mod_forum', 'forum_posts', $post->id);
        forum_tp_delete_read_records(-1, $post->id);

        // The modified time is kept: the discussion must not jump to the top of the list.
        // Subject and message are emptied as core empties an erased post: a deleted post is shown with
        // core's language strings, which the discussion page relabels with forum care's (hook_callbacks).
        $DB->update_record('forum_posts', (object) [
            'id' => $post->id,
            'userid' => $guestid,
            'subject' => '',
            'message' => '',
            'messageformat' => FORMAT_PLAIN,
            'messagetrust' => 0,
            'attachment' => '',
            'totalscore' => 0,
            'wordcount' => null,
            'charcount' => null,
            'deleted' => 1,
        ]);
        if (empty($post->parent)) {
            // The discussion list shows the first post's subject and author. A discussion needs a name
            // (breadcrumbs, the app, search), so it takes the language pack's text in the site's language;
            // the discussion list relabels it in each viewer's language.
            $DB->update_record('forum_discussions', (object) [
                'id' => $discussion->id,
                'name' => (new \lang_string('postremovedsubject', 'local_forumcare'))->out($CFG->lang),
                'userid' => $guestid,
            ]);
        }
        // The discussion list's "Last post by" follows the last post's author.
        forum_discussion_update_last_post($discussion->id);
    }

    /**
     * Undo a removal: put the post back where it was, with its author, times, files,
     * ratings, tags and hidden state, and reopen the reports the removal closed.
     *
     * Restoring a post that is not removed (undone already) does nothing.
     *
     * @param int $postid
     * @param int|null $actorid The moderator restoring it, who needs mod/forum:deleteanypost in its forum;
     *     null when the plugin itself restores (uninstalling).
     * @return bool Whether a post was restored.
     * @throws \moodle_exception errorcannotrestorepost when its forum or discussion is gone,
     *     errorcannotremovepost when the moderator may not delete posts in its forum
     */
    public static function restore(int $postid, ?int $actorid = null): bool {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/forum/lib.php');
        require_once($CFG->libdir . '/completionlib.php');

        $lock = self::get_lock($postid);
        try {
            $removed = $DB->get_record(self::TABLE, ['postid' => $postid]);
            if (!$removed) {
                return false;
            }
            $forum = $DB->get_record('forum', ['id' => $removed->forumid]);
            $cm = $forum ? get_coursemodule_from_instance('forum', $forum->id, $removed->courseid, false, IGNORE_MISSING) : false;
            if (!$cm) {
                throw new \moodle_exception('errorcannotrestorepost', 'local_forumcare');
            }
            $context = \context_module::instance($cm->id);
            if ($actorid !== null && !has_capability('mod/forum:deleteanypost', $context, $actorid)) {
                throw new \moodle_exception('errorcannotremovepost', 'local_forumcare');
            }
            $post = (object) json_decode($removed->postdata, true);
            $post->privatereplyto = (int) $removed->privatereplyto;
            $discussiondata = $removed->discussiondata ? json_decode($removed->discussiondata, true) : null;

            $live = $DB->get_record('forum_posts', ['id' => $postid]);
            if ($live) {
                // Only the placeholder this removal left may be written over.
                if (!$removed->placeholder || empty($live->deleted) || (int) $live->userid !== (int) $CFG->siteguest) {
                    throw new \moodle_exception('errorcannotrestorepost', 'local_forumcare');
                }
            } else if (!$discussiondata && !$DB->record_exists('forum_discussions', ['id' => $post->discussion])) {
                // The discussion this reply was in has been deleted since.
                throw new \moodle_exception('errorcannotrestorepost', 'local_forumcare');
            }

            $transaction = $DB->start_delegated_transaction();
            try {
                self::restore_in_transaction($removed, $post, $live, $discussiondata, $context);
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
        } finally {
            $lock->release();
        }

        $course = get_course($removed->courseid);
        $completion = new \completion_info($course);
        if (
            $completion->is_enabled($cm) == COMPLETION_TRACKING_AUTOMATIC
                && ($forum->completiondiscussions || $forum->completionreplies || $forum->completionposts)
        ) {
            $completion->update_state($cm, COMPLETION_UNKNOWN, (int) $post->userid);
        }
        self::after_change($forum, $cm, $context, (int) $post->userid);
        // A short reply goes back into the count for a flag.
        shortreplies::check_post($postid);
        return true;
    }

    /**
     * The database part of restore(), run inside its transaction.
     *
     * @param \stdClass $removed The local_forumcare_removed row.
     * @param \stdClass $post The post row as it was.
     * @param \stdClass|false $live The placeholder row still in the forum, if any.
     * @param array|null $discussiondata The discussion row, for a first post.
     * @param \context_module $context
     * @return void
     */
    protected static function restore_in_transaction(
        \stdClass $removed,
        \stdClass $post,
        $live,
        ?array $discussiondata,
        \context_module $context
    ): void {
        global $DB;
        $postid = (int) $removed->postid;

        if ($live) {
            $DB->update_record('forum_posts', $post);
            if ($discussiondata && $DB->record_exists('forum_discussions', ['id' => $post->discussion])) {
                $original = (object) $discussiondata;
                $DB->update_record('forum_discussions', (object) [
                    'id' => $original->id,
                    'name' => $original->name,
                    'userid' => $original->userid,
                ]);
            }
        } else {
            if (!$DB->record_exists('forum_discussions', ['id' => $post->discussion])) {
                // Its last poster is set again by forum_discussion_update_last_post() below.
                $DB->insert_record_raw('forum_discussions', $discussiondata, false, false, true);
                foreach (self::kept_rows('local_forumcare_rmsub', (int) $removed->id) as $subscription) {
                    $DB->insert_record('forum_discussion_subs', (object) [
                        'forum' => $removed->forumid,
                        'userid' => $subscription->userid,
                        'discussion' => $post->discussion,
                        'preference' => $subscription->preference,
                    ]);
                }
            }
            if (!empty($post->parent) && !$DB->record_exists('forum_posts', ['id' => $post->parent])) {
                // Its parent has been deleted since: it becomes a reply to the first post.
                $post->parent = (int) $DB->get_field('forum_discussions', 'firstpost', ['id' => $post->discussion]);
            }
            $DB->insert_record_raw('forum_posts', (array) $post, false, false, true);
        }

        $fs = get_file_storage();
        foreach (self::FILEAREAS as $forumarea => $ownarea) {
            $fs->delete_area_files($context->id, 'mod_forum', $forumarea, $postid);
            foreach ($fs->get_area_files($context->id, 'local_forumcare', $ownarea, $removed->id, 'id', false) as $file) {
                $fs->create_file_from_storedfile(
                    ['component' => 'mod_forum', 'filearea' => $forumarea, 'itemid' => $postid],
                    $file
                );
            }
            $fs->delete_area_files($context->id, 'local_forumcare', $ownarea, $removed->id);
        }

        foreach (self::kept_rows('local_forumcare_rmrating', (int) $removed->id) as $rating) {
            $DB->insert_record('rating', (object) [
                'contextid' => $context->id,
                'component' => 'mod_forum',
                'ratingarea' => 'post',
                'itemid' => $postid,
                'scaleid' => $rating->scaleid,
                'rating' => $rating->rating,
                'userid' => $rating->userid,
                'timecreated' => $rating->timecreated,
                'timemodified' => $rating->timemodified,
            ]);
        }
        $tags = json_decode((string) $removed->tagsdata, true) ?: [];
        if ($tags) {
            \core_tag_tag::set_item_tags('mod_forum', 'forum_posts', $postid, $context, $tags);
        }
        if ($removed->hiddendata && !$DB->record_exists('local_forumcare_hidden', ['postid' => $postid])) {
            $hidden = json_decode($removed->hiddendata, true);
            unset($hidden['id']);
            $hidden['hiddenby'] = (int) $removed->hiddenby;
            $DB->insert_record('local_forumcare_hidden', (object) $hidden);
        }

        $reportids = json_decode((string) $removed->reportids, true) ?: [];
        if ($reportids) {
            [$insql, $params] = $DB->get_in_or_equal($reportids, SQL_PARAMS_NAMED);
            $DB->execute(
                "UPDATE {local_forumcare_report}
                    SET status = :pending, outcome = NULL, reviewedby = NULL, timereviewed = NULL
                  WHERE id $insql AND outcome = :removed",
                $params + ['pending' => 'pending', 'removed' => 'removed']
            );
        }

        self::delete_children([(int) $removed->id]);
        $DB->delete_records(self::TABLE, ['id' => $removed->id]);
        forum_discussion_update_last_post($post->discussion);
    }

    /**
     * Bring the author's rating grade and the search index up to date after a removal or restore.
     *
     * @param \stdClass $forum
     * @param \stdClass|\cm_info $cm
     * @param \context_module $context
     * @param int $authorid
     * @return void
     */
    protected static function after_change(\stdClass $forum, $cm, \context_module $context, int $authorid): void {
        global $CFG;

        if (!empty($forum->assessed)) {
            // Ratings of the post count towards the author's grade only while it is theirs.
            $forum->cmidnumber = $cm->idnumber;
            forum_update_grades($forum, $authorid);
            // Before Moodle 5.1, rating_manager::get_user_grades() returns nothing for a user left with no
            // ratings, so forum_update_grades() keeps the old grade: clear it as 5.1 and later do.
            require_once($CFG->dirroot . '/rating/lib.php');
            $grades = (new \rating_manager())->get_user_grades((object) [
                'component' => 'mod_forum',
                'ratingarea' => 'post',
                'contextid' => $context->id,
                'modulename' => 'forum',
                'moduleid' => $forum->id,
                'userid' => $authorid,
                'aggregationmethod' => $forum->assessed,
                'scaleid' => $forum->scale,
                'itemtable' => 'forum_posts',
                'itemtableusercolumn' => 'userid',
            ]);
            if (empty($grades[$authorid])) {
                require_once($CFG->libdir . '/gradelib.php');
                grade_update('mod/forum', $forum->course, 'mod', 'forum', $forum->id, 0, [
                    $authorid => (object) ['userid' => $authorid, 'rawgrade' => null],
                ]);
            }
        }
        // Global search must drop, or pick up again, the post's text.
        if (!empty($CFG->enableglobalsearch) && method_exists(\core_search\manager::class, 'request_index_requeue')) {
            \core_search\manager::request_index_requeue($context);
        }
    }

    /**
     * Ids of the posts in a discussion that are removed placeholders.
     *
     * @param int $discussionid
     * @return int[]
     */
    public static function get_placeholder_postids(int $discussionid): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset_select(
            self::TABLE,
            'postid',
            'discussionid = :discussionid AND placeholder = 1',
            ['discussionid' => $discussionid]
        ));
    }

    /**
     * The discussions of a forum headed by the placeholder of a removed first post.
     *
     * @param int $forumid
     * @return int[]
     */
    public static function get_placeholder_discussionids(int $forumid): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset_select(
            self::TABLE,
            'discussionid',
            'forumid = :forumid AND placeholder = 1 AND discussiondata IS NOT NULL',
            ['forumid' => $forumid]
        ));
    }

    /**
     * Delete stored removed posts and their files.
     *
     * @param string $select SQL condition on {local_forumcare_removed}.
     * @param array $params
     * @return void
     */
    public static function delete_where(string $select, array $params = []): void {
        global $DB;

        $fs = get_file_storage();
        $rows = $DB->get_records_select(self::TABLE, $select, $params, '', 'id, forumid, courseid');
        foreach ($rows as $row) {
            $cm = get_coursemodule_from_instance('forum', $row->forumid, $row->courseid, false, IGNORE_MISSING);
            $context = $cm ? \context_module::instance($cm->id, IGNORE_MISSING) : false;
            if ($context) {
                foreach (self::FILEAREAS as $ownarea) {
                    $fs->delete_area_files($context->id, 'local_forumcare', $ownarea, $row->id);
                }
            }
            // Otherwise the files went with the forum's context.
        }
        if ($rows) {
            self::delete_children(array_keys($rows));
            $DB->delete_records_list(self::TABLE, 'id', array_keys($rows));
        }
    }

    /**
     * The ratings or subscriptions kept with a removed post whose users still exist: an account deleted
     * since gets nothing back.
     *
     * @param string $table local_forumcare_rmrating or local_forumcare_rmsub.
     * @param int $removedid
     * @return \stdClass[]
     */
    protected static function kept_rows(string $table, int $removedid): array {
        global $DB;
        return $DB->get_records_sql(
            "SELECT k.*
               FROM {" . $table . "} k
               JOIN {user} u ON u.id = k.userid AND u.deleted = 0
              WHERE k.removedid = :removedid
           ORDER BY k.id",
            ['removedid' => $removedid]
        );
    }

    /**
     * Delete the ratings and subscriptions kept with removed posts.
     *
     * @param int[] $removedids
     * @return void
     */
    protected static function delete_children(array $removedids): void {
        global $DB;
        $DB->delete_records_list('local_forumcare_rmrating', 'removedid', $removedids);
        $DB->delete_records_list('local_forumcare_rmsub', 'removedid', $removedids);
    }

    /**
     * The lock that serialises removing and restoring one post.
     *
     * @param int $postid
     * @return \core\lock\lock
     * @throws \moodle_exception errorremovallocked
     */
    protected static function get_lock(int $postid): \core\lock\lock {
        $factory = \core\lock\lock_config::get_lock_factory('local_forumcare_removal');
        $lock = $factory->get_lock('post' . $postid, 10);
        if (!$lock) {
            throw new \moodle_exception('errorremovallocked', 'local_forumcare');
        }
        return $lock;
    }
}
