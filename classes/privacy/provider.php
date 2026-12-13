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

namespace local_forumcare\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy subsystem implementation for local_forumcare.
 *
 * Reports are shared data (reporter, reportee, reviewer are all different
 * users), so deleting a user's data anonymises that user's own identifying
 * fields on the row rather than deleting the row outright, since the row
 * is still needed as moderation history for the other parties involved.
 *
 * @package    local_forumcare
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\user_preference_provider {
    /**
     * Returns meta data about this system.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('local_forumcare_report', [
            'reporterid' => 'privacy:metadata:local_forumcare_report:reporterid',
            'reasonid' => 'privacy:metadata:local_forumcare_report:reasonid',
            'comment' => 'privacy:metadata:local_forumcare_report:comment',
            'outcome' => 'privacy:metadata:local_forumcare_report:outcome',
            'reviewedby' => 'privacy:metadata:local_forumcare_report:reviewedby',
            'type' => 'privacy:metadata:local_forumcare_report:type',
        ], 'privacy:metadata:local_forumcare_report');

        $collection->add_database_table('local_forumcare_flagpost', [
            'reportid' => 'privacy:metadata:local_forumcare_flagpost:reportid',
            'postid' => 'privacy:metadata:local_forumcare_flagpost:postid',
        ], 'privacy:metadata:local_forumcare_flagpost');

        $collection->add_user_preference(
            \local_forumcare\output\report_table::GROUPBY_PREFERENCE,
            'privacy:metadata:preference:groupby'
        );

        $collection->add_database_table('local_forumcare_hidden', [
            'originalmessage' => 'privacy:metadata:local_forumcare_hidden:originalmessage',
            'hiddenby' => 'privacy:metadata:local_forumcare_hidden:hiddenby',
        ], 'privacy:metadata:local_forumcare_hidden');

        $collection->add_database_table('local_forumcare_removed', [
            'userid' => 'privacy:metadata:local_forumcare_removed:userid',
            'subject' => 'privacy:metadata:local_forumcare_removed:subject',
            'message' => 'privacy:metadata:local_forumcare_removed:message',
            'created' => 'privacy:metadata:local_forumcare_removed:created',
            'removedby' => 'privacy:metadata:local_forumcare_removed:removedby',
            'timeremoved' => 'privacy:metadata:local_forumcare_removed:timeremoved',
            'hiddenby' => 'privacy:metadata:local_forumcare_removed:hiddenby',
            'privatereplyto' => 'privacy:metadata:local_forumcare_removed:privatereplyto',
        ], 'privacy:metadata:local_forumcare_removed');
        $collection->add_database_table('local_forumcare_rmrating', [
            'userid' => 'privacy:metadata:local_forumcare_rmrating:userid',
            'rating' => 'privacy:metadata:local_forumcare_rmrating:rating',
            'timecreated' => 'privacy:metadata:local_forumcare_rmrating:timecreated',
            'timemodified' => 'privacy:metadata:local_forumcare_rmrating:timemodified',
        ], 'privacy:metadata:local_forumcare_rmrating');
        $collection->add_database_table('local_forumcare_rmsub', [
            'userid' => 'privacy:metadata:local_forumcare_rmsub:userid',
            'preference' => 'privacy:metadata:local_forumcare_rmsub:preference',
        ], 'privacy:metadata:local_forumcare_rmsub');

        return $collection;
    }

    /**
     * Get the list of module contexts where a user has reported a post,
     * had their own post reported, or reviewed a report.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();

        $sql = "SELECT ctx.id
                  FROM {local_forumcare_report} r
             LEFT JOIN {forum_posts} p ON p.id = r.postid
             LEFT JOIN {local_forumcare_removed} rm ON rm.postid = r.postid
                  JOIN {course_modules} cm ON cm.instance = r.forumid AND cm.course = r.courseid
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'forum'
                  JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :contextlevel
                 WHERE r.reporterid = :userid1 OR COALESCE(rm.userid, p.userid) = :userid2 OR r.reviewedby = :userid3";

        $params = [
            'contextlevel' => CONTEXT_MODULE,
            'userid1' => $userid,
            'userid2' => $userid,
            'userid3' => $userid,
        ];

        $contextlist->add_from_sql($sql, $params);

        // Hidden-post backups: the user may be the moderator who hid a post
        // (hiddenby) or the author whose content is stored (post.userid).
        $hiddensql = "SELECT ctx.id
                        FROM {local_forumcare_hidden} h
                        JOIN {forum_posts} p ON p.id = h.postid
                        JOIN {forum_discussions} d ON d.id = p.discussion
                        JOIN {course_modules} cm ON cm.instance = d.forum AND cm.course = d.course
                        JOIN {modules} m ON m.id = cm.module AND m.name = 'forum'
                        JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :contextlevel
                       WHERE h.hiddenby = :userid1 OR p.userid = :userid2";
        $contextlist->add_from_sql($hiddensql, [
            'contextlevel' => CONTEXT_MODULE,
            'userid1' => $userid,
            'userid2' => $userid,
        ]);

        // Replies listed on a short-replies flag, in the forum each reply was written in.
        $flagsql = "SELECT ctx.id
                      FROM {local_forumcare_flagpost} fp
                      JOIN {forum_posts} p ON p.id = fp.postid
                      JOIN {forum_discussions} d ON d.id = p.discussion
                      JOIN {course_modules} cm ON cm.instance = d.forum AND cm.course = d.course
                      JOIN {modules} m ON m.id = cm.module AND m.name = 'forum'
                      JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :contextlevel
                     WHERE p.userid = :userid";
        $contextlist->add_from_sql($flagsql, ['contextlevel' => CONTEXT_MODULE, 'userid' => $userid]);

        // Removed posts kept for undoing: their authors, the moderators who removed or hid them, a private
        // reply's recipient, and the users whose ratings and subscriptions are kept with them.
        $removedsql = "SELECT ctx.id
                         FROM {local_forumcare_removed} rm
                         JOIN {course_modules} cm ON cm.instance = rm.forumid AND cm.course = rm.courseid
                         JOIN {modules} m ON m.id = cm.module AND m.name = 'forum'
                         JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :contextlevel
                        WHERE rm.userid = :userid1 OR rm.removedby = :userid2 OR rm.hiddenby = :userid3
                              OR rm.privatereplyto = :userid4
                              OR EXISTS (SELECT 1 FROM {local_forumcare_rmrating} rr
                                          WHERE rr.removedid = rm.id AND rr.userid = :userid5)
                              OR EXISTS (SELECT 1 FROM {local_forumcare_rmsub} rs
                                          WHERE rs.removedid = rm.id AND rs.userid = :userid6)";
        $contextlist->add_from_sql($removedsql, [
            'contextlevel' => CONTEXT_MODULE,
            'userid1' => $userid,
            'userid2' => $userid,
            'userid3' => $userid,
            'userid4' => $userid,
            'userid5' => $userid,
            'userid6' => $userid,
        ]);

        return $contextlist;
    }

    /**
     * Export all user data for the given approved contextlist.
     *
     * @param approved_contextlist $contextlist
     * @return void
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;

        $userid = $contextlist->get_user()->id;

        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel !== CONTEXT_MODULE) {
                continue;
            }

            $cm = get_coursemodule_from_id('forum', $context->instanceid);
            if (!$cm) {
                continue;
            }

            // Reports the user filed or reviewed, and reports filed against the
            // user's own posts.
            $reportsql = "SELECT r.*, COALESCE(rm.userid, p.userid) AS authorid, rs.name AS reasonname
                            FROM {local_forumcare_report} r
                       LEFT JOIN {forum_posts} p ON p.id = r.postid
                       LEFT JOIN {local_forumcare_removed} rm ON rm.postid = r.postid
                       LEFT JOIN {local_forumcare_reason} rs ON rs.id = r.reasonid
                           WHERE r.forumid = :forumid
                                 AND (r.reporterid = :userid1 OR r.reviewedby = :userid2
                                      OR COALESCE(rm.userid, p.userid) = :userid3)";
            $reports = $DB->get_records_sql($reportsql, [
                'forumid' => $cm->instance,
                'userid1' => $userid,
                'userid2' => $userid,
                'userid3' => $userid,
            ]);
            $exportdata = [];
            foreach ($reports as $report) {
                if ($report->reporterid == $userid || $report->reviewedby == $userid) {
                    $exportdata[] = [
                        'postid' => $report->postid,
                        'role' => $report->reporterid == $userid ? 'reporter' : 'reviewer',
                        'comment' => $report->comment,
                        'status' => $report->status,
                        'outcome' => $report->outcome,
                        'timecreated' => \core_privacy\local\request\transform::datetime($report->timecreated),
                    ];
                }
                if ($report->authorid == $userid && $report->type === \local_forumcare\local\shortreplies::TYPE) {
                    // A repeated short replies flag on the user's own replies.
                    $exportdata[] = [
                        'postid' => $report->postid,
                        'role' => 'reportee',
                        'type' => get_string('flagtype:shortreplies', 'local_forumcare'),
                        'postids' => array_map(
                            'intval',
                            $DB->get_fieldset_select('local_forumcare_flagpost', 'postid', 'reportid = ?', [$report->id])
                        ),
                        'status' => $report->status,
                        'outcome' => $report->outcome,
                        'timecreated' => \core_privacy\local\request\transform::datetime($report->timecreated),
                    ];
                } else if ($report->authorid == $userid) {
                    // A report against the user's own post. Who filed it and their
                    // comment are the reporter's data, so they are left out.
                    $exportdata[] = [
                        'postid' => $report->postid,
                        'role' => 'reportee',
                        'reason' => $report->reasonname === null ? '' : format_string($report->reasonname, true, [
                            'context' => $context,
                        ]),
                        'status' => $report->status,
                        'outcome' => $report->outcome,
                        'timecreated' => \core_privacy\local\request\transform::datetime($report->timecreated),
                    ];
                }
            }

            // Hidden-post backups for this forum where the user is the author of
            // the hidden post or the moderator who hid it. The author gets their
            // original content back (the live post now shows a placeholder); the
            // moderator gets a record of the action without the author's content.
            $hiddensql = "SELECT h.*, p.userid AS authorid
                            FROM {local_forumcare_hidden} h
                            JOIN {forum_posts} p ON p.id = h.postid
                            JOIN {forum_discussions} d ON d.id = p.discussion
                           WHERE d.forum = :forumid AND (h.hiddenby = :userid1 OR p.userid = :userid2)";
            $hiddenrows = $DB->get_records_sql($hiddensql, [
                'forumid' => $cm->instance,
                'userid1' => $userid,
                'userid2' => $userid,
            ]);
            $hiddendata = [];
            foreach ($hiddenrows as $hidden) {
                $isauthor = ($hidden->authorid == $userid);
                $entry = [
                    'postid' => $hidden->postid,
                    'role' => $isauthor ? 'author' : 'moderator',
                    'timehidden' => \core_privacy\local\request\transform::datetime($hidden->timehidden),
                ];
                if ($isauthor) {
                    $entry['originalmessage'] = $hidden->originalmessage;
                }
                $hiddendata[] = $entry;
            }

            // Removed posts kept for undoing. The author, and a private reply's recipient, get the post with its
            // files; the moderators who removed or hid it a record of that; raters their rating; subscribers
            // their subscription to the discussion.
            $removedrows = $DB->get_records_sql(
                "SELECT rm.*, rr.rating AS myrating, rr.timemodified AS myratingtime, rs.preference AS mysubscription,
                        rs.id AS mysubscriptionid
                   FROM {local_forumcare_removed} rm
              LEFT JOIN {local_forumcare_rmrating} rr ON rr.removedid = rm.id AND rr.userid = :userid5
              LEFT JOIN {local_forumcare_rmsub} rs ON rs.removedid = rm.id AND rs.userid = :userid6
                  WHERE rm.forumid = :forumid
                        AND (rm.userid = :userid1 OR rm.removedby = :userid2 OR rm.hiddenby = :userid3
                             OR rm.privatereplyto = :userid4 OR rr.id IS NOT NULL OR rs.id IS NOT NULL)
               ORDER BY rm.id",
                ['forumid' => $cm->instance] + array_fill_keys(
                    ['userid1', 'userid2', 'userid3', 'userid4', 'userid5', 'userid6'],
                    $userid
                )
            );
            $removeddata = [];
            $subcontext = [get_string('pluginname', 'local_forumcare'), get_string('privacy:removedposts', 'local_forumcare')];
            foreach ($removedrows as $removed) {
                $isauthor = ((int) $removed->userid === (int) $userid);
                $roles = [];
                foreach (
                    [
                        'author' => $isauthor,
                        'recipient' => (int) $removed->privatereplyto === (int) $userid,
                        'moderator' => (int) $removed->removedby === (int) $userid,
                        'hiddenby' => (int) $removed->hiddenby === (int) $userid,
                        'rater' => $removed->myrating !== null,
                        'subscriber' => $removed->mysubscriptionid !== null,
                    ] as $role => $has
                ) {
                    if ($has) {
                        $roles[] = $role;
                    }
                }
                $entry = [
                    'postid' => $removed->postid,
                    'role' => implode(', ', $roles),
                    'timeremoved' => \core_privacy\local\request\transform::datetime($removed->timeremoved),
                ];
                if ($isauthor || in_array('recipient', $roles, true)) {
                    $postcontext = array_merge($subcontext, [(string) $removed->postid]);
                    $entry['subject'] = format_string((string) $removed->subject, true, ['context' => $context]);
                    $entry['message'] = writer::with_context($context)->rewrite_pluginfile_urls(
                        $postcontext,
                        'local_forumcare',
                        'removedpost',
                        $removed->id,
                        (string) $removed->message
                    );
                    $entry['created'] = \core_privacy\local\request\transform::datetime($removed->created);
                    foreach (\local_forumcare\local\removal::FILEAREAS as $ownarea) {
                        writer::with_context($context)->export_area_files($postcontext, 'local_forumcare', $ownarea, $removed->id);
                    }
                }
                if ($removed->myrating !== null) {
                    $entry['yourrating'] = (int) $removed->myrating;
                    $entry['yourratingtime'] = \core_privacy\local\request\transform::datetime($removed->myratingtime);
                }
                if ($removed->mysubscriptionid !== null) {
                    $entry['yoursubscription'] = (int) $removed->mysubscription;
                }
                $removeddata[] = $entry;
            }

            if (!empty($exportdata) || !empty($hiddendata) || !empty($removeddata)) {
                writer::with_context($context)->export_data(
                    [get_string('pluginname', 'local_forumcare')],
                    (object) ['reports' => $exportdata, 'hiddenposts' => $hiddendata, 'removedposts' => $removeddata]
                );
            }
        }
    }

    /**
     * Delete all data for all users in the specified context.
     *
     * @param \context $context
     * @return void
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB;

        if ($context->contextlevel !== CONTEXT_MODULE) {
            return;
        }

        $cm = get_coursemodule_from_id('forum', $context->instanceid);
        if (!$cm) {
            return;
        }

        $DB->delete_records_select(
            'local_forumcare_flagpost',
            'reportid IN (SELECT id FROM {local_forumcare_report} WHERE forumid = :forumid)',
            ['forumid' => $cm->instance]
        );
        $DB->delete_records('local_forumcare_report', ['forumid' => $cm->instance]);
        // This forum's replies listed on flags that sit in another forum of the course.
        $DB->delete_records_select(
            'local_forumcare_flagpost',
            'postid IN (SELECT p.id
                          FROM {forum_posts} p
                          JOIN {forum_discussions} d ON d.id = p.discussion
                         WHERE d.forum = :forumid)',
            ['forumid' => $cm->instance]
        );
        \local_forumcare\local\shortreplies::sweep_orphans();

        // Remove hidden-post backups belonging to this forum's posts.
        $DB->delete_records_select(
            'local_forumcare_hidden',
            'postid IN (SELECT p.id
                          FROM {forum_posts} p
                          JOIN {forum_discussions} d ON d.id = p.discussion
                         WHERE d.forum = :forumid)',
            ['forumid' => $cm->instance]
        );

        // And the removed posts kept for undoing, with their files.
        \local_forumcare\local\removal::delete_where('forumid = :forumid', ['forumid' => $cm->instance]);
    }

    /**
     * Delete all user data for the specified user, in the specified contexts.
     *
     * Reports are shared data, so this anonymises the user's own identifying
     * fields rather than deleting rows that other users still need as
     * moderation history.
     *
     * @param approved_contextlist $contextlist
     * @return void
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        global $DB;

        $userid = $contextlist->get_user()->id;

        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel !== CONTEXT_MODULE) {
                continue;
            }

            $cm = get_coursemodule_from_id('forum', $context->instanceid);
            if (!$cm) {
                continue;
            }

            self::delete_users_data_in_forum((int) $cm->instance, [(int) $userid]);
        }
    }

    /**
     * Get the list of users who have data within a context.
     *
     * @param userlist $userlist
     * @return void
     */
    public static function get_users_in_context(userlist $userlist): void {
        $context = $userlist->get_context();
        if ($context->contextlevel !== CONTEXT_MODULE) {
            return;
        }
        $cm = get_coursemodule_from_id('forum', $context->instanceid);
        if (!$cm) {
            return;
        }
        $params = ['forumid' => $cm->instance];

        // Reporters, reviewers and the authors of reported posts.
        $userlist->add_from_sql(
            'reporterid',
            "SELECT reporterid FROM {local_forumcare_report} WHERE forumid = :forumid AND reporterid > 0",
            $params
        );
        $userlist->add_from_sql(
            'reviewedby',
            "SELECT reviewedby FROM {local_forumcare_report} WHERE forumid = :forumid AND reviewedby > 0",
            $params
        );
        $userlist->add_from_sql(
            'userid',
            "SELECT COALESCE(rm.userid, p.userid) AS userid
               FROM {local_forumcare_report} r
          LEFT JOIN {forum_posts} p ON p.id = r.postid
          LEFT JOIN {local_forumcare_removed} rm ON rm.postid = r.postid
              WHERE r.forumid = :forumid",
            $params
        );

        // Authors of removed posts kept for undoing, and the moderators who removed them.
        $userlist->add_from_sql('userid', "SELECT userid FROM {local_forumcare_removed} WHERE forumid = :forumid", $params);
        $userlist->add_from_sql(
            'removedby',
            "SELECT removedby FROM {local_forumcare_removed} WHERE forumid = :forumid AND removedby > 0",
            $params
        );
        $userlist->add_from_sql(
            'hiddenby',
            "SELECT hiddenby FROM {local_forumcare_removed} WHERE forumid = :forumid AND hiddenby > 0",
            $params
        );
        $userlist->add_from_sql(
            'privatereplyto',
            "SELECT privatereplyto FROM {local_forumcare_removed} WHERE forumid = :forumid AND privatereplyto > 0",
            $params
        );
        foreach (['local_forumcare_rmrating', 'local_forumcare_rmsub'] as $table) {
            $userlist->add_from_sql(
                'userid',
                "SELECT k.userid FROM {" . $table . "} k
                   JOIN {local_forumcare_removed} rm ON rm.id = k.removedid
                  WHERE rm.forumid = :forumid",
                $params
            );
        }

        // Moderators who hid a post and the authors whose content is backed up.
        $hiddenfrom = "FROM {local_forumcare_hidden} h
                       JOIN {forum_posts} p ON p.id = h.postid
                       JOIN {forum_discussions} d ON d.id = p.discussion
                      WHERE d.forum = :forumid";
        $userlist->add_from_sql('hiddenby', "SELECT h.hiddenby $hiddenfrom AND h.hiddenby > 0", $params);
        $userlist->add_from_sql('userid', "SELECT p.userid $hiddenfrom", $params);

        // Authors of replies in this forum listed on a short-replies flag (the flag may sit in another forum).
        $userlist->add_from_sql(
            'userid',
            "SELECT p.userid
               FROM {local_forumcare_flagpost} fp
               JOIN {forum_posts} p ON p.id = fp.postid
               JOIN {forum_discussions} d ON d.id = p.discussion
              WHERE d.forum = :forumid",
            $params
        );
    }

    /**
     * Delete data for multiple users within a single context.
     *
     * @param approved_userlist $userlist
     * @return void
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        $context = $userlist->get_context();
        if ($context->contextlevel !== CONTEXT_MODULE) {
            return;
        }
        $cm = get_coursemodule_from_id('forum', $context->instanceid);
        if (!$cm) {
            return;
        }
        $userids = array_map('intval', $userlist->get_userids());
        if ($userids) {
            self::delete_users_data_in_forum((int) $cm->instance, $userids);
        }
    }

    /**
     * Remove the given users' personal data from one forum's forum care rows.
     *
     * Reports are shared moderation history, so the users' ids are anonymised
     * and a reporter's own free-text comment is blanked. A hidden-post backup
     * holds the post author's original content: it is deleted when its author
     * is erased (core forum keeps the post row but blanks it, and the backup
     * must not survive or be written back by "Mark as OK"). The moderator id
     * on other backups is anonymised.
     *
     * @param int $forumid
     * @param int[] $userids
     * @return void
     */
    protected static function delete_users_data_in_forum(int $forumid, array $userids): void {
        global $DB;

        [$insql, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $params = $inparams + ['forumid' => $forumid];

        // A short-replies flag is wholly about its author's replies, so it goes with them.
        [$flagusersql, $flaguserparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'flaguser');
        $flagsql = "SELECT r.id
                      FROM {local_forumcare_report} r
                      JOIN {forum_posts} p ON p.id = r.postid
                     WHERE r.forumid = :flagforumid AND r.type = :flagtype AND p.userid $flagusersql";
        $flagparams = ['flagforumid' => $forumid, 'flagtype' => \local_forumcare\local\shortreplies::TYPE] + $flaguserparams;
        $DB->delete_records_select('local_forumcare_flagpost', "reportid IN ($flagsql)", $flagparams);
        $DB->delete_records_select('local_forumcare_report', "id IN (SELECT id FROM ($flagsql) flags)", $flagparams);
        // Their replies in this forum listed on flags that sit in another forum of the course.
        [$replyusersql, $replyuserparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'replyuser');
        $DB->delete_records_select(
            'local_forumcare_flagpost',
            "postid IN (SELECT p.id
                          FROM {forum_posts} p
                          JOIN {forum_discussions} d ON d.id = p.discussion
                         WHERE d.forum = :replyforumid AND p.userid $replyusersql)",
            ['replyforumid' => $forumid] + $replyuserparams
        );
        \local_forumcare\local\shortreplies::sweep_orphans();

        // Blank the comment first: the reporterid condition stops matching once it is zeroed.
        $DB->set_field_select(
            'local_forumcare_report',
            'comment',
            '',
            "forumid = :forumid AND reporterid $insql",
            $params
        );
        $DB->set_field_select(
            'local_forumcare_report',
            'reporterid',
            0,
            "forumid = :forumid AND reporterid $insql",
            $params
        );
        $DB->set_field_select(
            'local_forumcare_report',
            'reviewedby',
            0,
            "forumid = :forumid AND reviewedby $insql",
            $params
        );

        $forumposts = "SELECT p.id
                         FROM {forum_posts} p
                         JOIN {forum_discussions} d ON d.id = p.discussion
                        WHERE d.forum = :forumid";

        // The erased authors' own content.
        [$authorsql, $authorparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'author');
        $DB->delete_records_select(
            'local_forumcare_hidden',
            "postid IN ($forumposts AND p.userid $authorsql)",
            ['forumid' => $forumid] + $authorparams
        );

        $DB->set_field_select(
            'local_forumcare_hidden',
            'hiddenby',
            0,
            "hiddenby $insql AND postid IN ($forumposts)",
            $params
        );

        // A removed post kept for undoing is its author's content: it goes, and can no longer be
        // restored (the placeholder, if any, stays anonymous). The moderator id is anonymised.
        [$removedsql, $removedparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'rmauthor');
        \local_forumcare\local\removal::delete_where(
            "forumid = :rmforumid AND userid $removedsql",
            ['rmforumid' => $forumid] + $removedparams
        );
        $DB->set_field_select('local_forumcare_removed', 'removedby', 0, "forumid = :forumid AND removedby $insql", $params);
        $DB->set_field_select('local_forumcare_removed', 'hiddenby', 0, "forumid = :forumid AND hiddenby $insql", $params);
        // Their ratings and subscriptions kept with other people's removed posts go, so a restore cannot bring
        // them back. A private reply's recipient keeps no data of their own here (the post is its author's).
        foreach (['local_forumcare_rmrating', 'local_forumcare_rmsub'] as $table) {
            $DB->delete_records_select(
                $table,
                "userid $insql AND removedid IN (SELECT id FROM {local_forumcare_removed} WHERE forumid = :forumid)",
                $params
            );
        }
    }

    /**
     * Export the user's remembered grouping of the review queue.
     *
     * @param int $userid
     * @return void
     */
    public static function export_user_preferences(int $userid): void {
        $name = \local_forumcare\output\report_table::GROUPBY_PREFERENCE;
        $value = get_user_preferences($name, null, $userid);
        if ($value === null) {
            return;
        }
        $label = in_array($value, \local_forumcare\output\report_table::GROUPBYS, true)
            ? get_string('groupby:' . $value, 'local_forumcare')
            : $value;
        writer::export_user_preference(
            'local_forumcare',
            $name,
            $value,
            get_string('privacy:metadata:preference:groupby', 'local_forumcare') . ' ' . $label
        );
    }
}
