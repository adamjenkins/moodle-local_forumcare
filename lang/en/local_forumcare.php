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

/**
 * Language strings for local_forumcare.
 *
 * @package    local_forumcare
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['action:deletepost'] = 'Delete post content';
$string['action:hidepost'] = 'Hide post';
$string['action:hideposts'] = 'Hide posts';
$string['action:markfrivolous'] = 'Mark as frivolous';
$string['action:markok'] = 'Mark as OK';
$string['action:removepost'] = 'Remove post';
$string['action:removeposts'] = 'Remove posts';
$string['action:suspendcourse'] = 'Suspend user in this course';
$string['action:suspendsite'] = 'Suspend user site-wide';
$string['action:undo'] = 'Undo this judgment';
$string['actiondone'] = 'Action completed';
$string['actions'] = 'Actions';
$string['addreason'] = 'Add reason';
$string['allforums'] = 'All forums';
$string['allusers'] = 'All users';
$string['applyfilter'] = 'Apply filter';
$string['autoreport'] = 'AutoReport';
$string['autoreport_help'] = 'When on, a scheduled task scans new posts in forums that use forum care and files a report under this reason for any post containing one of the strings below. Automatic reports appear in the review queue with "AutoReport" as the reporter and count towards the hide and suspend thresholds like any other report. Only enabled reasons are used, and each post is scanned once, after the forum editing time has passed.';
$string['autoreport_label'] = 'Report posts containing these strings automatically';
$string['autoreportcomment'] = 'AutoReport found: {$a}';
$string['autoreportcount'] = 'On ({$a} strings)';
$string['autoreportreporter'] = 'AutoReport';
$string['autoreportstrings'] = 'AutoReport strings';
$string['autoreportstrings_help'] = 'One string per line, for example a word or a phrase such as "As an AI". A post is reported when its subject or text contains any of them. Matching ignores upper and lower case and extra spaces, and also finds the string inside longer words. Up to 200 strings.';
$string['confirmaction'] = 'Are you sure you want to perform this action?';
$string['courseoverridereasons'] = 'Override the site-wide default report reasons for this course';
$string['courseoverridereasons_desc'] = 'When enabled, students reporting a post in any forum in this course will only see the reasons listed below, instead of the site-wide default reasons.';
$string['courseoverridereasonsoff'] = 'This course is currently using the site-wide default reasons. Any reasons added below will not be offered to reporters until the override is enabled above.';
$string['coursesettings'] = 'Forum care settings';
$string['coursesettings_desc'] = 'Repeated short replies in this course. Change a value to override the site default for this course only; a value equal to the site default follows later changes to it.';
$string['coursesettings_sitedefaults'] = 'Site defaults: detection {$a->enabled}, fewer than {$a->words} words, fewer than {$a->chars} characters, {$a->count} short replies within {$a->window}.';
$string['coursesettingssaved'] = 'Forum care settings saved';
$string['decision'] = 'Decision: {$a}';
$string['deletereason'] = 'Delete reason';
$string['deletereasonconfirm'] = 'Are you sure you want to delete the reason "{$a}"?';
$string['editreason'] = 'Edit reason';
$string['enabled'] = 'Enabled';
$string['enableforumcare'] = 'Enable "Report this post" for this forum';
$string['erroralreadyreported'] = 'You have already reported this post.';
$string['errorautoreportnostrings'] = 'Enter at least one string, or turn AutoReport off.';
$string['errorautoreporttoomany'] = 'Enter at most {$a} strings.';
$string['errorcannotremovepost'] = 'You need permission to delete any post in this forum to remove a post.';
$string['errorcannotreportownpost'] = 'You cannot report your own post.';
$string['errorcannotrestorepost'] = 'This post cannot be restored: its discussion or forum has been deleted since it was removed.';
$string['errorcannotsuspendprivileged'] = 'This user moderates this course or is a site administrator, so they cannot be suspended from here.';
$string['errorcannotsuspendsitewideprivileged'] = 'This user moderates a course or holds a site or category role, so their account cannot be suspended site-wide.';
$string['errorforumcaredisabled'] = 'Reporting is not enabled for this forum.';
$string['errorinvalidflagaction'] = 'That action is not available for a repeated short replies flag.';
$string['errorpostnotavailable'] = 'This post is not available to you.';
$string['errorpostremoved'] = 'This post has been removed. Undo the removal first to make another decision on this report.';
$string['errorreasoninuse'] = 'The reason "{$a}" cannot be deleted because reports have been filed under it. Disable it instead to stop it being offered for new reports.';
$string['errorreasonrequired'] = 'Please select a reason for this report.';
$string['errorremovallocked'] = 'Another moderator is removing or restoring this post. Try again in a moment.';
$string['errorreportothergroup'] = 'This report is about a post in a group you do not have access to.';
$string['errorshortreplycount'] = 'Enter at least {$a}: a single short reply never raises a flag.';
$string['errorshortreplyminone'] = 'Enter a number of 1 or more.';
$string['errorshortreplywindow'] = 'Enter a time window longer than zero.';
$string['eventposthidden'] = 'Forum post hidden';
$string['eventpostreported'] = 'Forum post reported';
$string['eventreportactioned'] = 'Forum report actioned';
$string['eventusersuspended'] = 'User suspended for forum reports';
$string['filterforum'] = 'Forum';
$string['filterreportee'] = 'Reportee';
$string['filterreporter'] = 'Reporter';
$string['filtersource'] = 'Report type';
$string['filtersource:all'] = 'All reports';
$string['filtersource:auto'] = 'AutoReport only';
$string['filtersource:human'] = 'Reports by people only';
$string['filtersource:shortreplies'] = 'Repeated short replies only';
$string['flagpostempty'] = '(no text)';
$string['flagshortrepliesdetail'] = '{$a->count} short replies, {$a->from} to {$a->to}';
$string['flagtype:shortreplies'] = 'Repeated short replies';
$string['forum'] = 'Forum';
$string['forumcare:managecoursereasons'] = 'Manage course-level forum report reasons';
$string['forumcare:managecoursesettings'] = 'Manage a course\'s forum care settings';
$string['forumcare:managereasons'] = 'Manage forum report reasons';
$string['forumcare:report'] = 'Report a forum post';
$string['forumcare:reviewreports'] = 'Review forum post reports';
$string['forumcare:suspendsitewide'] = 'Suspend a user site-wide from the forum report review page';
$string['forumthresholdoverride'] = 'Per-forum threshold override';
$string['forumthresholdoverride_help'] = 'Pre-filled with the current site-wide default (configured in Site administration). Change it to set a different threshold for this forum only, or set it to 0 to disable this protection entirely for this forum.';
$string['groupautomatic'] = 'Automatic: AutoReport';
$string['groupby'] = 'Group by';
$string['groupby:none'] = 'None';
$string['groupby:reportee'] = 'Reportee';
$string['groupby:reporter'] = 'Reporter';
$string['grouplatest'] = 'Most recent: {$a}';
$string['groupreportcount'] = '{$a} reports';
$string['groupreportcountone'] = '1 report';
$string['groupshortreplies'] = 'Automatic: short replies';
$string['hiddenpostplaceholder'] = 'This post has been hidden pending review by a moderator.';
$string['hiddenpostplaceholdermanual'] = 'This post has been hidden by a moderator.';
$string['navcoursesettings'] = 'Forum care settings';
$string['navmanagereasons'] = 'Forum care report reasons';
$string['navreviewreports'] = 'Forum care';
$string['outcome:deleted'] = 'Deleted';
$string['outcome:frivolous'] = 'Frivolous';
$string['outcome:ok'] = 'OK';
$string['outcome:removed'] = 'Removed';
$string['outcome:suspendedcourse'] = 'Suspended in this course';
$string['outcome:suspendedsite'] = 'Suspended site-wide';
$string['pluginname'] = 'Forum care';
$string['post'] = 'Post';
$string['posthiddenbadge'] = 'Hidden pending review';
$string['postremovedsubject'] = 'Removed by a moderator';
$string['postreported'] = 'Post reported';
$string['privacy:metadata:local_forumcare_flagpost'] = 'The replies that make up a repeated short replies flag.';
$string['privacy:metadata:local_forumcare_flagpost:postid'] = 'The ID of a short reply in the flag.';
$string['privacy:metadata:local_forumcare_flagpost:reportid'] = 'The ID of the flag the reply belongs to.';
$string['privacy:metadata:local_forumcare_hidden'] = 'Backup of original content for posts hidden pending review.';
$string['privacy:metadata:local_forumcare_hidden:hiddenby'] = 'The ID of the user who hid the post, or 0 if hidden automatically.';
$string['privacy:metadata:local_forumcare_hidden:originalmessage'] = 'The original message content of the hidden post.';
$string['privacy:metadata:local_forumcare_removed'] = 'Posts removed by a moderator, kept so that the removal can be undone. They are deleted when the forum or course is deleted.';
$string['privacy:metadata:local_forumcare_removed:created'] = 'When the removed post was written.';
$string['privacy:metadata:local_forumcare_removed:hiddenby'] = 'The ID of the moderator who hid the post pending review before it was removed, or 0.';
$string['privacy:metadata:local_forumcare_removed:message'] = 'The text of the removed post.';
$string['privacy:metadata:local_forumcare_removed:privatereplyto'] = 'The ID of the user a private reply was addressed to.';
$string['privacy:metadata:local_forumcare_removed:removedby'] = 'The ID of the moderator who removed the post.';
$string['privacy:metadata:local_forumcare_removed:subject'] = 'The subject of the removed post.';
$string['privacy:metadata:local_forumcare_removed:timeremoved'] = 'When the post was removed.';
$string['privacy:metadata:local_forumcare_removed:userid'] = 'The ID of the author of the removed post.';
$string['privacy:metadata:local_forumcare_report'] = 'Information about reports filed against forum posts.';
$string['privacy:metadata:local_forumcare_report:comment'] = 'Additional details provided by the reporter.';
$string['privacy:metadata:local_forumcare_report:outcome'] = 'The outcome decided by the reviewer.';
$string['privacy:metadata:local_forumcare_report:reasonid'] = 'The reason selected for the report.';
$string['privacy:metadata:local_forumcare_report:reporterid'] = 'The ID of the user who filed the report.';
$string['privacy:metadata:local_forumcare_report:reviewedby'] = 'The ID of the user who reviewed the report.';
$string['privacy:metadata:local_forumcare_report:type'] = 'Whether the row is a report against one post or a repeated short replies flag on its author\'s replies.';
$string['privacy:metadata:local_forumcare_rmrating'] = 'Ratings given to a post removed by a moderator, kept so that undoing the removal puts them back.';
$string['privacy:metadata:local_forumcare_rmrating:rating'] = 'The rating given.';
$string['privacy:metadata:local_forumcare_rmrating:timecreated'] = 'When the rating was given.';
$string['privacy:metadata:local_forumcare_rmrating:timemodified'] = 'When the rating was last changed.';
$string['privacy:metadata:local_forumcare_rmrating:userid'] = 'The ID of the user who gave the rating.';
$string['privacy:metadata:local_forumcare_rmsub'] = 'Subscriptions to the discussion of a removed first post, kept so that undoing the removal puts them back.';
$string['privacy:metadata:local_forumcare_rmsub:preference'] = 'The subscriber\'s discussion subscription preference.';
$string['privacy:metadata:local_forumcare_rmsub:userid'] = 'The ID of the subscribed user.';
$string['privacy:metadata:preference:groupby'] = 'How the user last chose to group the forum care review queue:';
$string['privacy:removedposts'] = 'Removed posts';
$string['reason'] = 'Reason';
$string['reasondeleted'] = 'Reason deleted';
$string['reasonname'] = 'Reason name';
$string['reasons'] = 'Report reasons';
$string['reasonsaved'] = 'Reason saved';
$string['removedauthor'] = 'Unknown (post removed)';
$string['removepostconfirm'] = 'Remove this post? It is taken out of the forum and no longer counts as the student\'s post (post counts, ratings, completion). If anyone has replied to it, "Removed by a moderator" stays in its place; otherwise it disappears completely. Every open report on it is closed. Forum care keeps the post, so "Undo this judgment" can put it back.';
$string['removepostsconfirm'] = 'Remove all of these posts? They are taken out of the forum and no longer count as the student\'s posts (post counts, ratings, completion). Where anyone has replied to one, "Removed by a moderator" stays in its place; the others disappear completely. Every open report on them is closed. Forum care keeps the posts, so "Undo this judgment" can put them back.';
$string['removepoststitle'] = 'Remove these posts?';
$string['removeposttitle'] = 'Remove this post?';
$string['reportcomment'] = 'Additional details (optional)';
$string['reportcount'] = 'Reports';
$string['reportee'] = 'Reportee';
$string['reporter'] = 'Reporter';
$string['reportnotice'] = 'Your report goes privately to the forum moderators. It is not a reply and will not appear in the forum. To reply instead, close this window and use the Reply link.';
$string['reportnoticeheading'] = 'You are reporting this post';
$string['reportpost'] = 'Report post';
$string['reportreason'] = 'Reason for reporting';
$string['reportsubmitted'] = 'Your report has been submitted. Thank you for helping keep this forum safe.';
$string['reportthispost'] = 'Report this post';
$string['reviewreports'] = 'Forum reports';
$string['settings:enabled'] = 'Enable forum care';
$string['settings:enabled_desc'] = 'Master switch for the whole plugin. When disabled, reporting is unavailable everywhere regardless of any per-forum setting. Each forum must still be individually enabled in its own "Forum care" section (in the forum\'s edit-settings page) before students can report posts in it.';
$string['settings:managereasons'] = 'Manage report reasons';
$string['settings:managereasons_desc'] = 'Add, edit, enable, disable, or remove the reasons students can select when reporting a post.';
$string['settings:shortreplies'] = 'Repeated short replies';
$string['settings:shortreplies_desc'] = 'Flag students who keep replying with only a word or two. These are the site-wide defaults; teachers can override them for their course on the course\'s "Forum care settings" page. Short replies are counted across all the forums of a course where forum care is enabled, so spreading them over several forums does not avoid a flag. Only replies count (not the first post of a discussion), a reply is judged on its current text, and users who review reports in the course are never flagged. Flags appear only in the review queue, as "Repeated short replies": nobody is notified, students never see them, and they do not count towards the hide or suspend thresholds.';
$string['settings:shortreplychars'] = 'Short reply: fewer characters than';
$string['settings:shortreplychars_desc'] = 'For Japanese, Chinese, Thai and other languages written without spaces between words, a reply is short when it has fewer of those characters than this. A reply must be short by both measures to count.';
$string['settings:shortreplychars_help'] = 'For Japanese, Chinese, Thai and other languages written without spaces between words, a reply is short when it has fewer of those characters than this. A reply must be short by both measures (words and characters) to count.';
$string['settings:shortreplycount'] = 'Short replies before a flag';
$string['settings:shortreplycount_desc'] = 'Number of short replies a student must write across the course\'s forums within the time window before they are flagged (at least 2: a single short reply never raises a flag). Further short replies within the window are added to the same flag while it is pending.';
$string['settings:shortreplycount_help'] = 'How many short replies a student must write across this course\'s forums (those with forum care enabled) within the time window before they are flagged. At least 2.';
$string['settings:shortreplyenabled'] = 'Detect repeated short replies';
$string['settings:shortreplyenabled_desc'] = 'When on, a student who writes several short replies in a course\'s forums within the time window is flagged for review.';
$string['settings:shortreplyenabled_help'] = 'When on, a student who keeps writing short replies in this course\'s forums is flagged in the Forum care review queue. Nobody is notified and students never see the flag. Teachers and others who review reports are never flagged.';
$string['settings:shortreplywindow'] = 'Short replies time window';
$string['settings:shortreplywindow_desc'] = 'The short replies must all fall within this period, ending at the newest of them.';
$string['settings:shortreplywindow_help'] = 'The short replies must all fall within this period, ending at the newest of them.';
$string['settings:shortreplywords'] = 'Short reply: fewer words than';
$string['settings:shortreplywords_desc'] = 'A reply with fewer words than this is short. Quoted text and attachments are not counted, and a reply of only emoji or punctuation has no words.';
$string['settings:shortreplywords_help'] = 'A reply with fewer words than this is short. Quoted text and attachments are not counted, and a reply of only emoji or punctuation has no words.';
$string['settings:thresholdfrivolous'] = 'Frivolous reports before reporting is blocked';
$string['settings:thresholdfrivolous_desc'] = 'Number of a user\'s reports marked as frivolous by a reviewer before that user is blocked from submitting further reports.';
$string['settings:thresholdhide'] = 'Reports before auto-hide';
$string['settings:thresholdhide_desc'] = 'Number of open reports a single post must receive before it is automatically hidden pending review.';
$string['settings:thresholds'] = 'Moderation thresholds';
$string['settings:thresholds_desc'] = 'These are the site-wide defaults. Each forum has its own "Forum care" section (in its edit-settings page) where these can be overridden, or set to 0 to disable that protection for that forum only.';
$string['settings:thresholdsuspend'] = 'Reports before course suspension';
$string['settings:thresholdsuspend_desc'] = 'Number of open reports against a user\'s posts within a single course before their enrolment in that course is automatically suspended.';
$string['settings:thresholdsuspendsitewide'] = 'Reports before site-wide suspension';
$string['settings:thresholdsuspendsitewide_desc'] = 'Total open reports against a user across the whole site before their account is automatically suspended site-wide. Set to 0 to disable this admin-only feature; teachers cannot configure or trigger it. Users who review reports or edit any course, or hold a site or category role, are never suspended this way.';
$string['showall'] = 'Show all reports';
$string['showallaboutperson'] = 'Show all reports about this person';
$string['showallbyreporter'] = 'Show all reports by this reporter';
$string['showingrecent'] = 'Showing pending reports and reports reviewed in the last 7 days.';
$string['showrecent'] = 'Show pending and recent only';
$string['showwholepost'] = 'Show the whole post';
$string['sortorder'] = 'Sort order';
$string['status'] = 'Status';
$string['status:ignored'] = 'Ignored (frivolous reporter)';
$string['status:pending'] = 'Pending';
$string['status:reviewed'] = 'Reviewed';
$string['taskautoreport'] = 'AutoReport: queue scans of new forum posts';
$string['timereported'] = 'Reported';
